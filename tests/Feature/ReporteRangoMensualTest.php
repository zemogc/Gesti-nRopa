<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReporteRangoMensualTest extends TestCase
{
    use RefreshDatabase;

    public function test_rechaza_un_rango_mensual_de_siglos(): void
    {
        // Antes generaba ~120.000 periodos (7 MB de JSON y mas de 400 MB de memoria)
        $this->getJson('/api/resumen/ventas?agrupar=mes&desde=0001-01-01&hasta=9999-12-31')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('desde');

        $this->getJson('/api/resumen/ventas?agrupar=mes&desde=2016-11-30&hasta=2026-11-30')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('desde');
    }

    public function test_acepta_hasta_120_meses(): void
    {
        $this->getJson('/api/resumen/ventas?agrupar=mes&desde=2016-12-15&hasta=2026-11-30')
            ->assertOk()
            ->assertJsonPath('desde', '2016-12-01')
            ->assertJsonCount(120, 'periodos');
    }
}
