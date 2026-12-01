<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\Venta;
use App\Rules\DiaNoAnteriorA;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class ReporteVentasController extends Controller
{
    /**
     * Ventas agrupadas por dia o por mes, incluyendo los periodos sin ventas (utiles para graficas).
     * Parametros: ?agrupar=dia|mes, ?desde=YYYY-MM-DD, ?hasta=YYYY-MM-DD
     * Por defecto: ultimos 30 dias o ultimos 12 meses.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate([
            'agrupar' => ['nullable', 'in:dia,mes'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', new DiaNoAnteriorA('desde')],
        ]);

        $porMes = $request->query('agrupar') === 'mes';
        // La regla "date" admite fechas con hora: se normalizan al inicio del dia para que
        // los periodos generados cubran el mismo rango que la consulta
        $hasta = self::dia($request->query('hasta', today()));
        $desde = $request->filled('desde')
            ? self::dia($request->query('desde'))
            // startOfMonth antes de restar: desde un día 31, subMonths se desborda y salta un mes
            : ($porMes ? $hasta->copy()->startOfMonth()->subMonths(11) : $hasta->copy()->subDays(29));

        // Sin ?hasta, la regla after_or_equal no se evalua: se valida contra hoy
        if ($desde->gt($hasta)) {
            throw ValidationException::withMessages([
                'desde' => 'La fecha desde no puede ser posterior a la fecha hasta ('.$hasta->toDateString().').',
            ]);
        }

        if ($porMes) {
            $desde->startOfMonth();
        }

        if (! $porMes && $desde->diffInDays($hasta) > 366) {
            throw ValidationException::withMessages([
                'desde' => 'Para agrupar por dia el rango no puede superar un ano.',
            ]);
        }

        // Sin tope, ?desde=0001-01-01 generaba ~24.000 periodos y agotaba la memoria de PHP
        if ($porMes && $desde->diffInMonths($hasta) >= 120) {
            throw ValidationException::withMessages([
                'desde' => 'Para agrupar por mes el rango no puede superar 10 anos.',
            ]);
        }

        $formato = $porMes ? 'Y-m' : 'Y-m-d';

        $ventas = Venta::query()
            ->whereDate('fecha_venta', '>=', $desde->toDateString())
            ->whereDate('fecha_venta', '<=', $hasta->toDateString())
            ->get(['fecha_venta', 'cantidad', 'total'])
            ->groupBy(fn (Venta $venta) => $venta->fecha_venta->format($formato));

        $periodos = collect(CarbonPeriod::create($desde, $porMes ? '1 month' : '1 day', $hasta))
            ->map(function (Carbon $fecha) use ($ventas, $formato) {
                $grupo = $ventas->get($fecha->format($formato), collect());

                return [
                    'periodo' => $fecha->format($formato),
                    'ventas' => $grupo->count(),
                    'unidades' => (int) $grupo->sum('cantidad'),
                    'ingresos' => round((float) $grupo->sum('total'), 2),
                ];
            });

        return response()->json([
            'agrupar' => $porMes ? 'mes' : 'dia',
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'totales' => [
                'ventas' => $periodos->sum('ventas'),
                'unidades' => $periodos->sum('unidades'),
                'ingresos' => round($periodos->sum('ingresos'), 2),
            ],
            'periodos' => $periodos->values(),
        ]);
    }

    /**
     * El dia de calendario escrito en el parametro, a las 00:00 en la zona de la aplicacion. Con un
     * desfase ("2026-11-01T00:00:00-05:00") Carbon conservaba esa zona: CarbonPeriod compara instantes
     * y el ultimo dia quedaba fuera de los periodos y de los totales aunque la consulta lo incluia.
     */
    private static function dia(string|Carbon $fecha): Carbon
    {
        return Carbon::parse($fecha)->shiftTimezone(config('app.timezone'))->startOfDay();
    }
}
