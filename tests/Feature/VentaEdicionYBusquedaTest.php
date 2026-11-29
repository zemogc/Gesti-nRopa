<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VentaEdicionYBusquedaTest extends TestCase
{
    use RefreshDatabase;

    public function test_editar_solo_el_cliente_conserva_el_total_registrado(): void
    {
        // Venta anterior a precio_unitario: el total lo mando el cliente (100 por 3 unidades)
        // y el backfill dejo un precio redondeado (33,33). Recalcular daba 99,99.
        $producto = Producto::factory()->create(['precio' => 40, 'stock' => 10]);
        $venta = Venta::factory()->create(['producto_id' => $producto->id, 'cantidad' => 3, 'total' => 100]);
        $venta->forceFill(['precio_unitario' => '33.33'])->save();

        $this->patchJson("/api/ventas/{$venta->id}", ['cliente_id' => Cliente::factory()->create()->id])
            ->assertOk()
            ->assertJsonPath('venta.total', '100.00');
    }

    public function test_cambiar_la_cantidad_si_recalcula_el_total(): void
    {
        $producto = Producto::factory()->create(['precio' => 40, 'stock' => 10]);
        $venta = Venta::factory()->create(['producto_id' => $producto->id, 'cantidad' => 3, 'total' => 100]);
        $venta->forceFill(['precio_unitario' => '33.33'])->save();

        $this->patchJson("/api/ventas/{$venta->id}", ['cantidad' => 2])
            ->assertOk()
            ->assertJsonPath('venta.total', '66.66');
    }

    public function test_buscar_como_arreglo_es_422_y_no_500(): void
    {
        $this->getJson('/api/productos?buscar[]=jean')->assertStatus(422);
        $this->getJson('/api/clientes?buscar[]=ana')->assertStatus(422);
    }
}
