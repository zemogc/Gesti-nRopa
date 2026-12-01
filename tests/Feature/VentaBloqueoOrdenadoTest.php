<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Venta;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VentaBloqueoOrdenadoTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ids de producto en el orden en que se leen (y en MySQL se bloquean con FOR UPDATE) durante la peticion.
     */
    private function productosLeidosAlEditar(Venta $venta, Producto $nuevo): array
    {
        $leidos = [];
        DB::listen(function (QueryExecuted $consulta) use (&$leidos) {
            if (preg_match('/^select \* from "productos" where "productos"\."id" = \?/', $consulta->sql)) {
                $leidos[] = (int) $consulta->bindings[0];
            }
        });

        $this->patchJson("/api/ventas/{$venta->id}", ['producto_id' => $nuevo->id])->assertOk();

        return $leidos;
    }

    /**
     * Una venta pasa de A a B mientras otra pasa de B a A: si cada edicion bloquea primero el
     * producto original, cada transaccion espera la fila que tiene la otra (deadlock, 500 en MySQL).
     * Las dos deben bloquear en el mismo orden: el id menor primero.
     */
    public function test_editar_una_venta_a_otro_producto_bloquea_los_productos_por_id_ascendente(): void
    {
        $a = Producto::factory()->create(['stock' => 10]);
        $b = Producto::factory()->create(['stock' => 10]);
        $cliente = Cliente::factory()->create();

        $ventaDeB = Venta::factory()->create(['producto_id' => $b->id, 'cliente_id' => $cliente->id, 'cantidad' => 1]);
        $ventaDeA = Venta::factory()->create(['producto_id' => $a->id, 'cliente_id' => $cliente->id, 'cantidad' => 1]);

        // B -> A: el primer producto bloqueado debe ser A (id menor), no el de la venta original
        $this->assertSame($a->id, $this->productosLeidosAlEditar($ventaDeB, $a)[0] ?? null);
    }

    public function test_de_a_hacia_b_tambien_bloquea_primero_el_id_menor(): void
    {
        $a = Producto::factory()->create(['stock' => 10]);
        $b = Producto::factory()->create(['stock' => 10]);
        $venta = Venta::factory()->create(['producto_id' => $a->id, 'cantidad' => 2]);

        $this->assertSame($a->id, $this->productosLeidosAlEditar($venta, $b)[0] ?? null);

        // El cambio sigue moviendo el stock y el kardex como antes
        $this->assertSame(12, $a->fresh()->stock);
        $this->assertSame(8, $b->fresh()->stock);
        $this->assertSame(1, $a->movimientos()->where('tipo', 'edicion_venta')->where('cantidad', 2)->count());
        $this->assertSame(1, $b->movimientos()->where('tipo', 'edicion_venta')->where('cantidad', -2)->count());
    }
}
