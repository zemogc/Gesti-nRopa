<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Venta;
use App\Services\VentaService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class VentaConcurrenteTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Doble clic en "anular": dos peticiones DELETE /api/ventas/{id} resuelven la venta
     * por route binding antes de que cualquiera de las dos la borre.
     */
    public function test_anular_dos_veces_la_misma_venta_no_devuelve_stock_doble(): void
    {
        $producto = Producto::factory()->create(['stock' => 10]);
        $this->postJson('/api/ventas', [
            'producto_id' => $producto->id,
            'cliente_id' => Cliente::factory()->create()->id,
            'cantidad' => 3,
        ])->assertCreated();
        $this->assertSame(7, $producto->fresh()->stock);

        // Las dos peticiones cargaron la venta antes de que se borrara
        $peticionA = Venta::findOrFail(1);
        $peticionB = Venta::findOrFail(1);

        $servicio = app(VentaService::class);
        $servicio->anular($peticionA);
        try {
            $servicio->anular($peticionB);
        } catch (HttpExceptionInterface|ModelNotFoundException) {
            // rechazar la segunda anulacion es correcto
        }

        $this->assertSame(10, $producto->fresh()->stock);
        $this->assertSame(1, $producto->movimientos()->where('tipo', 'anulacion')->count());
    }

    /**
     * Dos PATCH concurrentes sobre la misma venta (3 -> 5 y 3 -> 4): la segunda devuelve
     * el stock de la cantidad original (3) aunque la primera ya la habia cambiado a 5.
     */
    public function test_dos_ediciones_concurrentes_no_descuadran_el_stock(): void
    {
        $producto = Producto::factory()->create(['stock' => 10]);
        $this->postJson('/api/ventas', [
            'producto_id' => $producto->id,
            'cliente_id' => Cliente::factory()->create()->id,
            'cantidad' => 3,
        ])->assertCreated();

        $peticionA = Venta::findOrFail(1);
        $peticionB = Venta::findOrFail(1);

        $servicio = app(VentaService::class);
        $servicio->actualizar($peticionA, ['cantidad' => 5] + $peticionA->only(['producto_id', 'cliente_id']));
        $servicio->actualizar($peticionB, ['cantidad' => 4] + $peticionB->only(['producto_id', 'cliente_id']));

        $venta = Venta::findOrFail(1);
        $this->assertSame(4, $venta->cantidad);
        // 10 iniciales - 4 vendidas
        $this->assertSame(10 - $venta->cantidad, $producto->fresh()->stock);
    }
}
