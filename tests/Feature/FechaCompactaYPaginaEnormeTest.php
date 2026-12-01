<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FechaCompactaYPaginaEnormeTest extends TestCase
{
    use RefreshDatabase;

    private function venta(Producto $producto, int $cantidad, array $extra = [])
    {
        return $this->postJson('/api/ventas', [
            'producto_id' => $producto->id,
            'cliente_id' => Cliente::factory()->create()->id,
            'cantidad' => $cantidad,
        ] + $extra);
    }

    public function test_una_fecha_de_venta_sin_guiones_se_guarda_como_ese_dia_y_no_en_1970(): void
    {
        $producto = Producto::factory()->create(['stock' => 10]);

        // La regla "date" la valida como el 30 de noviembre, pero el modelo la tomaba como una marca Unix
        $this->venta($producto, 1, ['fecha_venta' => '20261130'])
            ->assertCreated()
            ->assertJsonPath('venta.fecha_venta', '2026-11-30');

        $this->venta($producto, 1, ['fecha_venta' => 20261129])
            ->assertCreated()
            ->assertJsonPath('venta.fecha_venta', '2026-11-29');

        $venta = Venta::query()->latest('id')->first();
        $this->patchJson("/api/ventas/{$venta->id}", ['fecha_venta' => '20261115'])
            ->assertOk()
            ->assertJsonPath('venta.fecha_venta', '2026-11-15');

        // El filtro por fecha ya entendia ese formato: ahora encuentra las ventas
        $this->getJson('/api/ventas?desde=20261101&hasta=20261130')->assertOk()->assertJsonCount(2, 'ventas');
    }

    public function test_una_pagina_que_desborda_el_desplazamiento_da_422_y_no_repite_la_primera(): void
    {
        Cliente::factory()->create();

        // (pagina - 1) * por_pagina pasaba de PHP_INT_MAX, el desplazamiento quedaba en 0 y se
        // devolvia la primera pagina con "pagina_actual" enorme
        $this->getJson('/api/clientes?por_pagina=100&pagina='.PHP_INT_MAX)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pagina');

        $this->getJson('/api/clientes?por_pagina=100&pagina=1000')
            ->assertOk()
            ->assertJsonCount(0, 'clientes');
    }
}
