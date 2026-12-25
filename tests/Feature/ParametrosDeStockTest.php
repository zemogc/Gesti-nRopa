<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ParametrosDeStockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Producto::factory()->create(['nombre' => 'Agotado', 'stock' => 0, 'activo' => true]);
        Producto::factory()->create(['nombre' => 'Pocas unidades', 'stock' => 3, 'activo' => true]);
        Producto::factory()->create(['nombre' => 'Bien surtido', 'stock' => 40, 'activo' => true]);
    }

    public function test_stock_minimo_que_no_es_un_numero_responde_422(): void
    {
        $this->getJson('/api/resumen?stock_minimo=abc')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock_minimo');

        $this->getJson('/api/resumen?stock_minimo=-1')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock_minimo');
    }

    public function test_stock_minimo_vacio_usa_el_valor_por_defecto(): void
    {
        // Por defecto 5: entran el agotado y el de 3 unidades (antes quedaba en 0: solo el agotado)
        $this->getJson('/api/resumen?stock_minimo=')
            ->assertOk()
            ->assertJsonCount(2, 'resumen.productos_stock_bajo');

        $this->getJson('/api/resumen?stock_minimo=0')
            ->assertOk()
            ->assertJsonCount(1, 'resumen.productos_stock_bajo');
    }

    public function test_stock_bajo_que_no_es_un_numero_responde_422(): void
    {
        $this->getJson('/api/productos?stock_bajo=abc')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock_bajo');

        $this->getJson('/api/productos?stock_bajo=3')
            ->assertOk()
            ->assertJsonCount(2, 'productos');
    }
}
