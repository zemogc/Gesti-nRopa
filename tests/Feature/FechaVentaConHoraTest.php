<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * La regla "before_or_equal:today" comparaba contra hoy a las 00:00: una fecha de hoy con hora
 * (lo que envia un cliente con new Date().toISOString()) se rechazaba como futura con 422.
 */
class FechaVentaConHoraTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 15:30:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function vender(string $fecha)
    {
        return $this->postJson('/api/ventas', [
            'producto_id' => Producto::factory()->create(['stock' => 10])->id,
            'cliente_id' => Cliente::factory()->create()->id,
            'cantidad' => 1,
            'fecha_venta' => $fecha,
        ]);
    }

    public function test_acepta_la_fecha_de_hoy_con_hora(): void
    {
        $this->vender('2026-12-01T10:00:00')
            ->assertCreated()
            ->assertJsonPath('venta.fecha_venta', '2026-12-01');

        $this->vender(now()->subMinute()->toIso8601ZuluString())
            ->assertCreated()
            ->assertJsonPath('venta.fecha_venta', '2026-12-01');
    }

    public function test_el_dia_que_cuenta_es_el_escrito_con_su_desfase(): void
    {
        // 20:00 en Bogota del 1 de diciembre (01:00 UTC del 2): se guarda como venta del dia 1
        $this->vender('2026-12-01T20:00:00-05:00')
            ->assertCreated()
            ->assertJsonPath('venta.fecha_venta', '2026-12-01');
    }

    public function test_sigue_rechazando_fechas_futuras(): void
    {
        // @253402300800 es el 1 de enero del ano 10000: comparado como texto ("10000-..." < "2026-...") pasaba.
        // "20261202" (sin guiones) el modelo lo toma como marca Unix (1970): tambien pasaba como no futura
        foreach (['2026-12-02', '2026-12-02T00:00:00', '2026-12-02T08:00:00+09:00', '@253402300800', '20261202', 20261202] as $fecha) {
            $this->vender($fecha)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('fecha_venta');
        }

        $this->assertDatabaseCount('ventas', 0);
    }

    public function test_editar_una_venta_con_la_fecha_de_hoy_con_hora(): void
    {
        $venta = Venta::factory()->create(['fecha_venta' => '2026-11-20']);

        $this->patchJson("/api/ventas/{$venta->id}", ['fecha_venta' => '2026-12-01T09:15:00'])
            ->assertOk()
            ->assertJsonPath('venta.fecha_venta', '2026-12-01');
    }
}
