<?php

namespace App\Http\Requests;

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
            'fecha_venta' => ['nullable', 'date', 'after_or_equal:1900-01-01', 'before_or_equal:today'],
        ];
    }
}
