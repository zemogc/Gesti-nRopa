<?php

namespace App\Services;

use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Venta;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registra, modifica y anula ventas manteniendo consistente el stock de los productos.
 */
class VentaService
{
    public function __construct(private readonly InventarioService $inventario) {}

    public function registrar(array $datos): Venta
    {
        return DB::transaction(function () use ($datos) {
            $producto = $this->bloquearProducto($datos['producto_id']);
            $this->verificarActivo($producto);
            $this->descontarStock($producto, (int) $datos['cantidad']);

            $venta = Venta::create($this->completarDatos($datos, $producto));

            $this->inventario->registrar($producto, MovimientoStock::VENTA, -$venta->cantidad, ['venta_id' => $venta->id]);

            return $venta;
        });
    }

    public function actualizar(Venta $venta, array $datos): Venta
    {
        return DB::transaction(function () use ($venta, $datos) {
            $venta = $this->bloquearVenta($venta);
            $cantidadAnterior = $venta->cantidad;
            $this->bloquearEnOrden($venta->producto_id, $datos['producto_id']);

            // Primero se devuelve el stock de la venta original y luego se descuenta el nuevo
            $anterior = $this->bloquearProducto($venta->producto_id);
            $anterior->increment('stock', $cantidadAnterior);

            $mismoProducto = $anterior->id === (int) $datos['producto_id'];
            $producto = $mismoProducto ? $anterior : $this->bloquearProducto($datos['producto_id']);

            // Una venta existente de un producto ya desactivado se puede corregir,
            // pero no se puede pasar a un producto inactivo
            if (! $mismoProducto) {
                $this->verificarActivo($producto);
            }

            $this->descontarStock($producto, (int) $datos['cantidad']);

            // Si el producto no cambia se respeta el precio con el que se vendio originalmente
            $precioUnitario = $mismoProducto ? $venta->precio_unitario : null;

            $datos['fecha_venta'] ??= $venta->fecha_venta?->toDateString();
            $nuevos = $this->completarDatos($datos, $producto, $precioUnitario);
            // Sin cambio de producto ni de cantidad se conserva el total registrado: las ventas
            // anteriores a precio_unitario guardaban el total que mando el cliente (descuentos
            // incluidos) y recalcularlo desde un precio redondeado cambiaba el dinero al editar
            // solo el cliente o la fecha (100,00 -> 99,99).
            if ($mismoProducto && (int) $datos['cantidad'] === (int) $cantidadAnterior) {
                $nuevos['total'] = $venta->total;
            }
            $venta->update($nuevos);

            $referencia = ['venta_id' => $venta->id];

            if ($mismoProducto) {
                $this->inventario->registrar($producto, MovimientoStock::EDICION_VENTA, $cantidadAnterior - $venta->cantidad, $referencia);
            } else {
                $this->inventario->registrar($anterior, MovimientoStock::EDICION_VENTA, $cantidadAnterior, $referencia);
                $this->inventario->registrar($producto, MovimientoStock::EDICION_VENTA, -$venta->cantidad, $referencia);
            }

            return $venta;
        });
    }

    public function anular(Venta $venta): void
    {
        DB::transaction(function () use ($venta) {
            $venta = $this->bloquearVenta($venta);
            $producto = $this->bloquearProducto($venta->producto_id);
            $producto->increment('stock', $venta->cantidad);

            $this->inventario->registrar($producto, MovimientoStock::ANULACION, $venta->cantidad, ['venta_id' => $venta->id]);

            $venta->delete();
        });
    }

    /**
     * Relee la venta bloqueada: dos peticiones simultaneas sobre la misma venta (doble clic)
     * no deben devolver o descontar stock con una cantidad que ya cambio o una venta ya anulada.
     */
    private function bloquearVenta(Venta $venta): Venta
    {
        return Venta::lockForUpdate()->findOrFail($venta->getKey());
    }

    /**
     * Bloquea los productos por id ascendente, el mismo orden en cualquier peticion. Al pasar una
     * venta de A a B se bloqueaba A y luego B; si a la vez otra venta pasaba de B a A, cada
     * transaccion esperaba la fila de la otra y MySQL abortaba una con un deadlock (500).
     */
    private function bloquearEnOrden(int|string ...$ids): void
    {
        foreach (collect($ids)->map(fn ($id) => (int) $id)->unique()->sort() as $id) {
            $this->bloquearProducto($id);
        }
    }

    private function bloquearProducto(int|string $id): Producto
    {
        return Producto::lockForUpdate()->findOrFail($id);
    }

    private function verificarActivo(Producto $producto): void
    {
        if (! $producto->activo) {
            throw ValidationException::withMessages([
                'producto_id' => "El producto {$producto->nombre} esta desactivado y no se puede vender.",
            ]);
        }
    }

    private function descontarStock(Producto $producto, int $cantidad): void
    {
        if ($producto->stock < $cantidad) {
            throw ValidationException::withMessages([
                'cantidad' => "Stock insuficiente para {$producto->nombre}. Disponible: {$producto->stock}.",
            ]);
        }

        $producto->decrement('stock', $cantidad);
    }

    private function completarDatos(array $datos, Producto $producto, ?string $precioUnitario = null): array
    {
        $precioUnitario ??= $producto->precio;

        return [
            'producto_id' => $producto->id,
            'cliente_id' => $datos['cliente_id'],
            'cantidad' => $datos['cantidad'],
            'precio_unitario' => $precioUnitario,
            'fecha_venta' => $datos['fecha_venta'] ?? now()->toDateString(),
            'total' => round((float) $precioUnitario * (int) $datos['cantidad'], 2),
        ];
    }
}
