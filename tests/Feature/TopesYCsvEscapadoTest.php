<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TopesYCsvEscapadoTest extends TestCase
{
    use RefreshDatabase;

    public function test_exportar_no_deja_que_una_barra_invertida_parta_la_celda(): void
    {
        // Con el escape por defecto de fputcsv la comilla tras "\" no se duplicaba: Excel (RFC 4180)
        // cerraba el campo ahi y "=2+3" quedaba en su propia celda, como formula
        $nombre = 'Jean 32\\";=2+3;x';
        $producto = Producto::factory()->create(['nombre' => $nombre, 'sku' => 'SKU-1', 'precio' => 10]);
        Venta::factory()->for(Cliente::factory())->for($producto)->create(['fecha_venta' => '2026-02-01', 'cantidad' => 1]);

        $csv = $this->get('/api/ventas/exportar?hasta=2026-02-28')->assertOk()->streamedContent();
        $filas = array_values(array_filter(explode("\n", substr($csv, 3))));

        // Lectura sin caracter de escape, como la hace Excel
        $venta = str_getcsv($filas[1], ';', '"', '');

        $this->assertCount(8, $venta);
        $this->assertSame($nombre, $venta[4]);
        $this->assertSame('SKU-1', $venta[5]);
    }

    public function test_una_venta_cuyo_total_no_cabe_en_la_columna_es_422(): void
    {
        // ventas.total es decimal(14, 2): MySQL respondia 500 (fuera de rango) con un total mayor
        $producto = Producto::factory()->create(['precio' => '9999999999.99', 'stock' => 200]);
        $cliente = Cliente::factory()->create();

        $this->postJson('/api/ventas', [
            'producto_id' => $producto->id,
            'cliente_id' => $cliente->id,
            'cantidad' => 101,
        ])->assertUnprocessable()->assertJsonValidationErrors('cantidad');

        $this->assertSame(200, $producto->fresh()->stock);
        $this->assertDatabaseCount('ventas', 0);

        // El tope tambien aplica al editar una venta existente
        $venta = $this->postJson('/api/ventas', [
            'producto_id' => $producto->id,
            'cliente_id' => $cliente->id,
            'cantidad' => 100,
        ])->assertCreated()->json('venta');

        $this->assertSame('999999999999.00', $venta['total']);

        $this->patchJson("/api/ventas/{$venta['id']}", ['cantidad' => 101])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cantidad');

        $this->assertSame(100, $producto->fresh()->stock);
        $this->assertSame(100, Venta::find($venta['id'])->cantidad);
    }

    public function test_reabastecer_por_encima_del_tope_de_stock_es_422(): void
    {
        // stock es INTEGER: ProductoRequest ya lo limita, pero reabastecer lo sumaba sin tope y
        // MySQL respondia 500 (fuera de rango) en vez de 422
        $producto = Producto::factory()->create(['stock' => 2147483000]);

        $this->postJson("/api/productos/{$producto->id}/reabastecer", ['cantidad' => 1000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cantidad');

        $this->assertSame(2147483000, $producto->fresh()->stock);
        $this->assertSame(0, MovimientoStock::where('tipo', MovimientoStock::REABASTECIMIENTO)->count());

        $this->postJson("/api/productos/{$producto->id}/reabastecer", ['cantidad' => 647])
            ->assertOk()
            ->assertJsonPath('producto.stock', 2147483647);
    }
}
