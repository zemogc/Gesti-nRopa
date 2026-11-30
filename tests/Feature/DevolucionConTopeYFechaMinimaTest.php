<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DevolucionConTopeYFechaMinimaTest extends TestCase
{
    use RefreshDatabase;

    private const MAXIMO = 2147483647;

    protected function setUp(): void
    {
        parent::setUp();

        // SQLite guarda enteros de 64 bits y nunca desborda: el trigger reproduce el error
        // "Out of range value" que MySQL da al pasar de 2147483647 en la columna INTEGER
        DB::statement(
            'CREATE TRIGGER productos_stock_integer BEFORE UPDATE OF stock ON productos '
            .'WHEN NEW.stock > '.self::MAXIMO." BEGIN SELECT RAISE(ABORT, 'Out of range value for column stock'); END"
        );
    }

    /**
     * Vende 5 unidades y despues sube el stock hasta dejar $libre unidades por debajo del maximo.
     */
    private function ventaConStockCasiAlMaximo(int $libre): array
    {
        $producto = Producto::factory()->create(['precio' => 10, 'stock' => 10]);

        $venta = $this->postJson('/api/ventas', [
            'producto_id' => $producto->id,
            'cliente_id' => Cliente::factory()->create()->id,
            'cantidad' => 5,
        ])->assertCreated()->json('venta');

        $producto->update(['stock' => self::MAXIMO - $libre]);

        return [$producto, Venta::findOrFail($venta['id'])];
    }

    public function test_anular_una_venta_que_desborda_el_stock_es_422(): void
    {
        [$producto, $venta] = $this->ventaConStockCasiAlMaximo(2);

        $this->deleteJson("/api/ventas/{$venta->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cantidad');

        $this->assertModelExists($venta);
        $this->assertSame(self::MAXIMO - 2, $producto->fresh()->stock);
        $this->assertSame(0, MovimientoStock::where('tipo', MovimientoStock::ANULACION)->count());

        // Con espacio suficiente se anula y el stock queda justo en el maximo
        $producto->update(['stock' => self::MAXIMO - 5]);

        $this->deleteJson("/api/ventas/{$venta->id}")->assertOk();

        $this->assertModelMissing($venta);
        $this->assertSame(self::MAXIMO, $producto->fresh()->stock);
    }

    public function test_editar_una_venta_cuya_devolucion_desborda_el_stock_es_422(): void
    {
        [$producto, $venta] = $this->ventaConStockCasiAlMaximo(2);
        $otro = Producto::factory()->create(['precio' => 10, 'stock' => 10]);

        // Pasarla a otro producto devuelve las 5 unidades al original
        $this->patchJson("/api/ventas/{$venta->id}", ['producto_id' => $otro->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cantidad');

        // Bajar la cantidad de 5 a 1 devuelve 4
        $this->patchJson("/api/ventas/{$venta->id}", ['cantidad' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cantidad');

        $this->assertSame(self::MAXIMO - 2, $producto->fresh()->stock);
        $this->assertSame(10, $otro->fresh()->stock);
        $this->assertSame(5, $venta->fresh()->cantidad);
        $this->assertSame($producto->id, $venta->fresh()->producto_id);
        $this->assertSame(0, MovimientoStock::where('tipo', MovimientoStock::EDICION_VENTA)->count());
    }

    public function test_editar_sin_cambiar_el_producto_aplica_solo_la_diferencia(): void
    {
        // Devolver las 5 unidades y volver a descontarlas pasaba por MAXIMO + 3 aunque el
        // resultado cupiera: cambiar solo el cliente daba 500 en MySQL
        [$producto, $venta] = $this->ventaConStockCasiAlMaximo(2);

        $this->patchJson("/api/ventas/{$venta->id}", ['cliente_id' => Cliente::factory()->create()->id])
            ->assertOk()
            ->assertJsonPath('venta.cantidad', 5);

        $this->assertSame(self::MAXIMO - 2, $producto->fresh()->stock);

        // De 5 a 3 devuelve 2: el stock llega justo al maximo
        $this->patchJson("/api/ventas/{$venta->id}", ['cantidad' => 3])
            ->assertOk()
            ->assertJsonPath('venta.cantidad', 3);

        $this->assertSame(self::MAXIMO, $producto->fresh()->stock);
        $this->assertSame(
            ['cantidad' => 2, 'stock_resultante' => self::MAXIMO],
            MovimientoStock::where('tipo', MovimientoStock::EDICION_VENTA)->sole()->only(['cantidad', 'stock_resultante']),
        );

        // Subir la cantidad sigue validando el stock disponible (lo que queda mas lo ya vendido)
        $this->patchJson("/api/ventas/{$venta->id}", ['cantidad' => 4])->assertOk();
        $this->assertSame(self::MAXIMO - 1, $producto->fresh()->stock);
    }

    public function test_subir_la_cantidad_sin_stock_informa_lo_disponible_incluida_la_venta(): void
    {
        $producto = Producto::factory()->create(['precio' => 10, 'stock' => 8]);
        $venta = $this->postJson('/api/ventas', [
            'producto_id' => $producto->id,
            'cliente_id' => Cliente::factory()->create()->id,
            'cantidad' => 5,
        ])->assertCreated()->json('venta');

        $this->patchJson("/api/ventas/{$venta['id']}", ['cantidad' => 9])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cantidad.0', "Stock insuficiente para {$producto->nombre}. Disponible: 8.");

        $this->assertSame(3, $producto->fresh()->stock);
    }

    public function test_fecha_de_venta_anterior_a_1900_es_422(): void
    {
        // "@-99999999999" pasa la regla date (marca de tiempo) y se guardaba el ano -1199
        $producto = Producto::factory()->create(['precio' => 10, 'stock' => 10]);
        $datos = ['producto_id' => $producto->id, 'cliente_id' => Cliente::factory()->create()->id, 'cantidad' => 1];

        foreach (['@-99999999999', '0001-01-01', '1899-12-31'] as $fecha) {
            $this->postJson('/api/ventas', $datos + ['fecha_venta' => $fecha])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('fecha_venta');
        }

        $this->assertDatabaseCount('ventas', 0);

        $venta = $this->postJson('/api/ventas', $datos + ['fecha_venta' => '1900-01-01'])
            ->assertCreated()
            ->assertJsonPath('venta.fecha_venta', '1900-01-01')
            ->json('venta');

        $this->patchJson("/api/ventas/{$venta['id']}", ['fecha_venta' => '@-99999999999'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fecha_venta');

        $this->assertSame('1900-01-01', Venta::find($venta['id'])->fecha_venta->toDateString());
    }
}
