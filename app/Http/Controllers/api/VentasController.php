<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Requests\VentaRequest;
use App\Http\Resources\VentaResource;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Venta;
use App\Rules\DiaNoAnteriorA;
use App\Services\VentaService;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VentasController extends Controller
{
    public function __construct(private readonly VentaService $ventas) {}

    /**
     * Filtros opcionales: ?cliente_id=, ?producto_id=, ?desde=YYYY-MM-DD, ?hasta=YYYY-MM-DD
     */
    public function index(Request $request): JsonResponse
    {
        return $this->listar($request, $this->filtrar($request), 'ventas', VentaResource::class);
    }

    /**
     * Descarga las ventas filtradas en CSV (separado por ";" y con BOM para que Excel lo abra bien).
     */
    public function exportar(Request $request): StreamedResponse
    {
        $ventas = $this->filtrar($request);

        return response()->streamDownload(function () use ($ventas) {
            $salida = fopen('php://output', 'w');
            fwrite($salida, "\xEF\xBB\xBF");
            // Sin caracter de escape (''): con el de PHP por defecto (la barra invertida) un texto con \"
            // no duplica la comilla, el campo se cierra antes y lo que sigue cae en otra celda (o formula)
            fputcsv($salida, ['id', 'fecha', 'cliente', 'email', 'producto', 'sku', 'cantidad', 'total'], ';', '"', '');

            foreach ($ventas->lazy() as $venta) {
                fputcsv($salida, [
                    $venta->id,
                    $venta->fecha_venta?->format('Y-m-d'),
                    self::celdaSegura(trim("{$venta->cliente?->nombre} {$venta->cliente?->apellido}")),
                    self::celdaSegura($venta->cliente?->email),
                    self::celdaSegura($venta->producto?->nombre),
                    self::celdaSegura($venta->producto?->sku),
                    $venta->cantidad,
                    $venta->total,
                ], ';', '"', '');
            }

            fclose($salida);
        }, 'ventas-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Evita la inyección de fórmulas al abrir el CSV en Excel: un texto que empieza
     * con = + - @ o tabulador se exporta precedido de un apóstrofo.
     */
    private static function celdaSegura(?string $valor): ?string
    {
        if ($valor !== null && $valor !== '' && str_contains("=+-@\t\r", $valor[0])) {
            return "'".$valor;
        }

        return $valor;
    }

    public function store(VentaRequest $request): JsonResponse
    {
        $venta = $this->ventas->registrar($request->validated());

        return response()->json(['venta' => new VentaResource($venta->load('producto', 'cliente'))], 201);
    }

    public function show(Venta $venta): JsonResponse
    {
        return response()->json([
            'venta' => new VentaResource($venta->load('producto', 'cliente')),
            'productos' => Producto::orderBy('nombre')->get(),
            'clientes' => Cliente::orderBy('apellido')->orderBy('nombre')->get(),
        ]);
    }

    public function update(VentaRequest $request, Venta $venta): JsonResponse
    {
        // En PATCH los campos no enviados conservan su valor actual: los completa el servicio con la
        // venta ya bloqueada, no con la cargada aqui (puede haber cambiado en otra peticion)
        $venta = $this->ventas->actualizar($venta, $request->validated());

        return response()->json(['venta' => new VentaResource($venta->load('producto', 'cliente'))]);
    }

    public function destroy(Venta $venta): JsonResponse
    {
        $this->ventas->anular($venta);

        return response()->json([
            'success' => true,
            'ventas' => VentaResource::collection($this->consulta()->get()),
        ]);
    }

    private function filtrar(Request $request): Builder
    {
        $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', new DiaNoAnteriorA('desde')],
        ]);

        // La regla "date" admite "30-11-2026", "2026/11/30" o "2026-11-30T00:00:00": se comparaban como
        // texto contra fecha_venta (YYYY-MM-DD) y el filtro devolvia otras ventas o ninguna. Con DateTime y
        // no Carbon: Carbon trunca los anos de mas de 4 cifras ("@99999999999999" quedaba en el ano 843)
        $dia = fn (string $fecha) => (new DateTimeImmutable($fecha))->format('Y-m-d');

        return $this->consulta()
            ->when($request->query('cliente_id'), fn ($query, $cliente) => $query->where('cliente_id', $cliente))
            ->when($request->query('producto_id'), fn ($query, $producto) => $query->where('producto_id', $producto))
            ->when($request->query('desde'), fn ($query, $desde) => $query->whereDate('fecha_venta', '>=', $dia($desde)))
            ->when($request->query('hasta'), fn ($query, $hasta) => $query->whereDate('fecha_venta', '<=', $dia($hasta)));
    }

    private function consulta(): Builder
    {
        return Venta::with('producto', 'cliente')->latest('fecha_venta')->latest('id');
    }
}
