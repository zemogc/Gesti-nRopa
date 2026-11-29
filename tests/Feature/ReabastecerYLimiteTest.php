<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\User;
use App\Services\InventarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReabastecerYLimiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_reabastecer_registra_el_stock_real_aunque_el_producto_cargado_este_desactualizado(): void
    {
        $producto = Producto::factory()->create(['stock' => 10]);
        // El route binding carga el producto antes de la transaccion del reabastecimiento
        $cargado = Producto::find($producto->id);

        // Entretanto se confirma una venta de 3 unidades
        $this->postJson('/api/ventas', [
            'producto_id' => $producto->id,
            'cliente_id' => Cliente::factory()->create()->id,
            'cantidad' => 3,
        ])->assertCreated();

        DB::transaction(fn () => app(InventarioService::class)->reabastecer($cargado, 5));

        $this->assertSame(12, $producto->fresh()->stock);
        $this->assertSame(12, $cargado->stock);
        $this->assertSame(
            12,
            $producto->movimientos()->where('tipo', MovimientoStock::REABASTECIMIENTO)->value('stock_resultante'),
        );
    }

    public function test_el_limite_de_peticiones_es_por_usuario_cuando_se_usa_un_token(): void
    {
        config(['gestion.limite_por_minuto' => 2]);
        $tokenA = User::factory()->create()->createToken('api')->plainTextToken;
        $tokenB = User::factory()->create()->createToken('api')->plainTextToken;

        $this->withToken($tokenA)->getJson('/api/proveedores')->assertOk();
        $this->withToken($tokenA)->getJson('/api/proveedores')->assertOk();
        $this->withToken($tokenA)->getJson('/api/proveedores')->assertTooManyRequests();

        // Otro usuario desde la misma IP conserva su propio cupo
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenB)->getJson('/api/proveedores')->assertOk();
    }
}
