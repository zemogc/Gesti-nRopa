<?php

namespace App\Services;

use App\Models\MovimientoStock;
use App\Models\Producto;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Registra en el historial (kardex) cada cambio de stock de un producto.
 */
class InventarioService
{
    /**
     * Debe llamarse despues de modificar el stock: toma $producto->stock como stock resultante.
     */
    public function registrar(Producto $producto, string $tipo, int $cantidad, array $extra = []): ?MovimientoStock
    {
        if ($cantidad === 0) {
            return null;
        }

        return MovimientoStock::create([
            'producto_id' => $producto->id,
            'tipo' => $tipo,
            'cantidad' => $cantidad,
            'stock_resultante' => $producto->stock,
            'user_id' => Auth::guard('sanctum')->id(),
        ] + $extra);
    }

    /**
     * Debe llamarse dentro de una transaccion: relee el stock con bloqueo de fila, porque el
     * modelo recibido puede estar desactualizado (una venta entre su carga y este punto) y el
     * kardex guardaria un stock resultante que no existe.
     */
    public function reabastecer(Producto $producto, int $cantidad, ?int $proveedorId = null, ?string $nota = null): Producto
    {
        $producto->setRawAttributes(Producto::lockForUpdate()->findOrFail($producto->getKey())->getAttributes(), true);

        // Mismo tope que ProductoRequest (columna INTEGER): por encima MySQL respondia 500 en vez de 422
        if ($producto->stock + $cantidad > 2147483647) {
            throw ValidationException::withMessages([
                'cantidad' => "El stock resultante supera el maximo permitido. Stock actual: {$producto->stock}.",
            ]);
        }

        $producto->increment('stock', $cantidad, array_filter(['proveedor_id' => $proveedorId]));

        $this->registrar($producto, MovimientoStock::REABASTECIMIENTO, $cantidad, [
            'proveedor_id' => $proveedorId,
            'nota' => $nota,
        ]);

        return $producto;
    }
}
