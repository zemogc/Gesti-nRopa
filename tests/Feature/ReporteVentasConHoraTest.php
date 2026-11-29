<?php

namespace Tests\Feature;

use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReporteVentasConHoraTest extends TestCase
{
    use RefreshDatabase;

    public function test_desde_con_hora_no_pierde_el_ultimo_dia(): void
    {
        $this->travelTo('2026-11-10 12:00:00');
        Venta::factory()->create(['fecha_venta' => '2026-11-03', 'cantidad' => 2, 'total' => 100]);

        $this->getJson('/api/resumen/ventas?desde=2026-11-01T12:00&hasta=2026-11-03')
            ->assertOk()
            ->assertJsonPath('totales.ventas', 1)
            ->assertJsonCount(3, 'periodos');
    }
}
