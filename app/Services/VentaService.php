<?php

namespace App\Services;

use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Venta;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registra, modifica y anula ventas manteniendo consistente el stock de los productos.
 */
class VentaService
{
    /**
     * Maximo de productos.stock (columna INTEGER).
     */
    private const STOCK_MAXIMO = 2147483647;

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
            // En PATCH los campos no enviados se toman de la venta bloqueada: con los de una copia
            // anterior, editar solo el cliente revertia la cantidad que otra peticion acababa de cambiar
            $datos += $venta->only(['producto_id', 'cliente_id', 'cantidad']);
            $cantidadAnterior = $venta->cantidad;

            $anterior = $this->bloquearProducto($venta->producto_id);
            $mismoProducto = $anterior->id === (int) $datos['producto_id'];

            if ($mismoProducto) {
                // Con el mismo producto se aplica solo la diferencia: devolver la venta completa y
                // volver a descontarla pasaba por un stock intermedio que podia desbordar la columna
                $producto = $anterior;
                $this->moverStock($producto, $cantidadAnterior, (int) $datos['cantidad']);
            } else {
                // Primero se devuelve el stock de la venta original y luego se descuenta el nuevo.
                // Una venta existente de un producto ya desactivado se puede corregir,
                // pero no se puede pasar a un producto inactivo
                $this->moverStock($anterior, $cantidadAnterior, 0);
                $producto = $this->bloquearProducto($datos['producto_id']);
                $this->verificarActivo($producto);
                $this->descontarStock($producto, (int) $datos['cantidad']);
            }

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
            $this->moverStock($producto, $venta->cantidad, 0);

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

    private function bloquearProducto(int|string $id): Producto
    {
        return Producto::lockForUpdate()->findOrFail($id);
    }

    /**
     * Devuelve $devolver unidades y descuenta $descontar en un solo cambio de stock. Aplica el mismo
     * tope que ProductoRequest y el reabastecimiento (columna INTEGER): si el stock se subio casi al
     * maximo despues de la venta, devolverla daba 500 en MySQL (fuera de rango) en vez de 422.
     */
    private function moverStock(Producto $producto, int $devolver, int $descontar): void
    {
        $disponible = $producto->stock + $devolver;

        if ($disponible < $descontar) {
            throw ValidationException::withMessages([
                'cantidad' => "Stock insuficiente para {$producto->nombre}. Disponible: {$disponible}.",
            ]);
        }

        if ($disponible - $descontar > self::STOCK_MAXIMO) {
            throw ValidationException::withMessages([
                'cantidad' => "Devolver las unidades de la venta supera el stock maximo de {$producto->nombre}. Stock actual: {$producto->stock}.",
            ]);
        }

        $diferencia = $devolver - $descontar;

        if ($diferencia > 0) {
            $producto->increment('stock', $diferencia);
        } elseif ($diferencia < 0) {
            $producto->decrement('stock', -$diferencia);
        }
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

    /**
     * El dia escrito en la fecha recibida, interpretado como lo hace la regla "date" (y el filtro de
     * ventas). El modelo toma un valor numerico como marca Unix: "20261130" se guardaba en 1970.
     */
    private static function dia(string|int $fecha): string
    {
        return (new DateTimeImmutable((string) $fecha))->format('Y-m-d');
    }

    private function completarDatos(array $datos, Producto $producto, ?string $precioUnitario = null): array
    {
        $precioUnitario ??= $producto->precio;
        $total = round((float) $precioUnitario * (int) $datos['cantidad'], 2);

        // ventas.total es decimal(14, 2): un total mayor daba 500 en MySQL en vez de 422
        if ($total > 999999999999.99) {
            throw ValidationException::withMessages([
                'cantidad' => 'El total de la venta supera el maximo permitido (999.999.999.999,99).',
            ]);
        }

        return [
            'producto_id' => $producto->id,
            'cliente_id' => $datos['cliente_id'],
            'cantidad' => $datos['cantidad'],
            'precio_unitario' => $precioUnitario,
            'fecha_venta' => isset($datos['fecha_venta']) ? self::dia($datos['fecha_venta']) : now()->toDateString(),
            'total' => $total,
        ];
    }
}
