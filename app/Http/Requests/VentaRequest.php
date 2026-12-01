<?php

namespace App\Http\Requests;

use Closure;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Throwable;

class VentaRequest extends ApiRequest
{
    /**
     * El total no se recibe: se calcula a partir del precio del producto.
     */
    protected function reglas(): array
    {
        return [
            'producto_id' => ['required', 'integer', 'exists:productos,id'],
            'cliente_id' => ['required', 'integer', 'exists:clientes,id'],
            'cantidad' => ['required', 'integer', 'min:1'],
            // "date" admite marcas como "@-99999999999" (ano -1199): sin cota inferior se guardaban
            // fechas fuera del rango de DATE y MySQL respondia 500 en vez de 422
            'fecha_venta' => ['nullable', 'date', 'after_or_equal:1900-01-01', $this->noFutura(...)],
        ];
    }

    /**
     * "before_or_equal:today" comparaba contra hoy a las 00:00, asi que una fecha de hoy con hora
     * ("2026-12-01T10:00:00", o lo que envia new Date().toISOString()) se rechazaba como futura.
     * Se compara el dia que se va a guardar, tal como lo convierte el modelo (con el desfase escrito).
     */
    private function noFutura(string $atributo, mixed $valor, Closure $fail): void
    {
        try {
            // El dia escrito, leido como la regla "date" (no fromDateTime: "20261202" lo toma como marca Unix, 1970)
            $guardada = (new DateTimeImmutable((string) $valor))->format('Y-m-d');
        } catch (Throwable) {
            return; // No es una fecha: ya lo reporta la regla "date"
        }

        // Se compara como fecha y no como texto: el ano puede tener mas de 4 cifras ("@253402300800")
        if (preg_match('/^(-?\d+)-(\d+)-(\d+)/', $guardada, $partes)
            && Carbon::create((int) $partes[1], (int) $partes[2], (int) $partes[3])->gt(today())) {
            $fail('La fecha de venta no puede ser posterior a hoy.');
        }
    }
}
