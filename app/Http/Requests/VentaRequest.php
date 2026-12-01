<?php

namespace App\Http\Requests;

use App\Models\Venta;
use Closure;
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
            'fecha_venta' => ['nullable', 'date', $this->noFutura(...)],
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
            $guardada = (new Venta)->fromDateTime($valor); // "Y-m-d H:i:s" tal como se guardaria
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
