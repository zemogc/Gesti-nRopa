<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Venta;
use App\Services\VentaService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EdicionConcurrenteYFechasTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Cada movimiento del kardex debe dejar como saldo el anterior mas su cantidad, y el ultimo
     * saldo debe ser el stock real del producto.
     */
    private function assertKardexCuadra(Producto $producto): void
    {
        $saldo = 0;

        foreach ($producto->movimientos()->orderBy('id')->get() as $movimiento) {
            $saldo += $movimiento->cantidad;
            $this->assertSame($saldo, $movimiento->stock_resultante, "Saldo descuadrado en el movimiento {$movimiento->tipo}");
        }

        $this->assertSame($producto->fresh()->stock, $saldo);
    }

    /**
     * Producto con 10 unidades creado por la API, para que el kardex tenga su movimiento inicial.
     */
    private function crearProducto(): Producto
    {
        return Producto::findOrFail($this->postJson('/api/productos', [
            'nombre' => 'Camisa',
            'descripcion' => 'Algodon',
            'precio' => 10,
            'categoria_id' => Categoria::factory()->create()->id,
            'stock' => 10,
        ])->assertCreated()->json('producto.id'));
    }

    /**
     * Ejecuta $concurrente una sola vez, justo despues de que la peticion cargue el modelo por
     * route binding: simula otra peticion que se confirma en ese intervalo.
     *
     * @param  class-string<Model>  $modelo
     */
    private function enParaleloAlCargar(string $modelo, callable $concurrente): void
    {
        $hecho = false;

        $modelo::retrieved(function () use (&$hecho, $concurrente) {
            if (! $hecho) {
                $hecho = true;
                $concurrente();
            }
        });
    }

    public function test_cambiar_el_stock_mientras_se_vende_no_descuadra_el_kardex(): void
    {
        $producto = $this->crearProducto();
        $cliente = Cliente::factory()->create();

        // Se vende una unidad entre la carga del producto y la actualizacion
        $this->enParaleloAlCargar(Producto::class, fn () => app(VentaService::class)->registrar([
            'producto_id' => $producto->id,
            'cliente_id' => $cliente->id,
            'cantidad' => 1,
        ]));

        $this->patchJson("/api/productos/{$producto->id}", ['stock' => 20])
            ->assertOk()
            ->assertJsonPath('producto.stock', 20);

        // El ajuste fue de 9 a 20, no de 10 a 20
        $this->assertSame(11, $producto->movimientos()->where('tipo', MovimientoStock::AJUSTE)->value('cantidad'));
        $this->assertKardexCuadra($producto);
    }

    public function test_editar_solo_el_cliente_no_revierte_la_cantidad_cambiada_en_paralelo(): void
    {
        $producto = $this->crearProducto();
        $cliente = Cliente::factory()->create();
        $otroCliente = Cliente::factory()->create();

        $id = $this->postJson('/api/ventas', [
            'producto_id' => $producto->id,
            'cliente_id' => $cliente->id,
            'cantidad' => 3,
        ])->assertCreated()->json('venta.id');

        // Otra persona cambia la cantidad de 3 a 5 mientras esta peticion ya cargo la venta
        $this->enParaleloAlCargar(Venta::class, fn () => app(VentaService::class)->actualizar(
            Venta::findOrFail($id),
            ['producto_id' => $producto->id, 'cliente_id' => $cliente->id, 'cantidad' => 5],
        ));

        $this->patchJson("/api/ventas/{$id}", ['cliente_id' => $otroCliente->id])
            ->assertOk()
            ->assertJsonPath('venta.cliente_id', $otroCliente->id)
            ->assertJsonPath('venta.cantidad', 5);

        $this->assertSame(5, Venta::findOrFail($id)->cantidad);
        $this->assertSame(5, $producto->fresh()->stock);
        $this->assertKardexCuadra($producto);
    }

    public function test_el_filtro_de_ventas_entiende_fechas_en_otros_formatos(): void
    {
        $this->travelTo('2026-11-30 12:00:00');
        $buscada = Venta::factory()->create(['fecha_venta' => '2026-11-20']);
        Venta::factory()->create(['fecha_venta' => '2026-11-19']);
        Venta::factory()->create(['fecha_venta' => '2026-11-21']);

        foreach (['20-11-2026', '2026/11/20', '2026-11-20T00:00:00', '2026-11-20T18:30:00-05:00', '20 November 2026'] as $fecha) {
            $consulta = http_build_query(['desde' => $fecha, 'hasta' => $fecha]);

            $this->getJson("/api/ventas?{$consulta}")
                ->assertOk()
                ->assertJsonCount(1, 'ventas')
                ->assertJsonPath('ventas.0.id', $buscada->id);

            $csv = $this->get("/api/ventas/exportar?{$consulta}")->assertOk()->streamedContent();
            $this->assertCount(2, array_filter(explode("\n", $csv)), "CSV con {$fecha}");
        }

        // Una marca del ano 3.170.843 no se convierte en otro ano anterior que incluya las ventas
        $this->getJson('/api/ventas?desde=@99999999999999')->assertOk()->assertJsonCount(0, 'ventas');
    }

    public function test_el_reporte_con_desfase_horario_no_pierde_el_ultimo_dia(): void
    {
        $this->travelTo('2026-11-10 12:00:00');
        Venta::factory()->create(['fecha_venta' => '2026-11-03', 'cantidad' => 2, 'total' => 100]);
        Venta::factory()->create(['fecha_venta' => '2026-11-10', 'cantidad' => 1, 'total' => 50]);

        $this->getJson('/api/resumen/ventas?'.http_build_query(['desde' => '2026-11-01T00:00:00-05:00', 'hasta' => '2026-11-03']))
            ->assertOk()
            ->assertJsonCount(3, 'periodos')
            ->assertJsonPath('periodos.2.periodo', '2026-11-03')
            ->assertJsonPath('totales.ventas', 1);

        // Sin ?hasta (hoy): la venta de hoy tambien cuenta
        $this->getJson('/api/resumen/ventas?'.http_build_query(['desde' => '2026-11-01T00:00:00-05:00']))
            ->assertOk()
            ->assertJsonCount(10, 'periodos')
            ->assertJsonPath('totales.ventas', 2)
            ->assertJsonPath('totales.ingresos', 150);

        $this->getJson('/api/resumen/ventas?'.http_build_query(['desde' => '2026-11-01', 'hasta' => '2026-11-03T00:00:00+05:00']))
            ->assertOk()
            ->assertJsonPath('hasta', '2026-11-03')
            ->assertJsonCount(3, 'periodos')
            ->assertJsonPath('totales.ventas', 1);
    }
}
