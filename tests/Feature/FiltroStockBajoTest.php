<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ?stock_bajo= y ?stock_minimo= se leian con $request->integer() sin validar: "cinco" o un valor
 * vacio se convertian en 0 y la respuesta 200 traia solo los agotados, como si fuera el dato pedido.
 */
class FiltroStockBajoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Producto::factory()->create(['nombre' => 'Agotado', 'stock' => 0]);
        Producto::factory()->create(['nombre' => 'Quedan tres', 'stock' => 3]);
        Producto::factory()->create(['nombre' => 'Sobra', 'stock' => 50]);
    }

    public function test_un_stock_bajo_que_no_es_numero_responde_422(): void
    {
        foreach (['cinco', '-1', '2.5'] as $valor) {
            $this->getJson('/api/productos?stock_bajo='.$valor)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('stock_bajo');
        }

        $this->getJson('/api/productos?stock_bajo=5')
            ->assertOk()
            ->assertJsonCount(2, 'productos');
    }

    public function test_un_stock_minimo_que_no_es_numero_responde_422(): void
    {
        foreach (['cinco', '-1'] as $valor) {
            $this->getJson('/api/resumen?stock_minimo='.$valor)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('stock_minimo');
        }
    }

    public function test_stock_minimo_vacio_usa_el_valor_por_defecto(): void
    {
        $this->getJson('/api/resumen?stock_minimo=')
            ->assertOk()
            ->assertJsonCount(2, 'resumen.productos_stock_bajo');

        $this->getJson('/api/resumen?stock_minimo=0')
            ->assertOk()
            ->assertJsonCount(1, 'resumen.productos_stock_bajo');
    }
}
