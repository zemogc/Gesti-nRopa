<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FiltroDeColorTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_filtro_de_color_no_distingue_mayusculas(): void
    {
        Producto::factory()->create(['nombre' => 'Jean clasico', 'color' => 'Negro']);
        Producto::factory()->create(['nombre' => 'Camiseta', 'color' => 'Azul oscuro']);

        $this->getJson('/api/productos?color=negro')
            ->assertOk()
            ->assertJsonCount(1, 'productos')
            ->assertJsonPath('productos.0.nombre', 'Jean clasico');

        $this->getJson('/api/productos?color=AZUL%20OSCURO')->assertJsonCount(1, 'productos');
        $this->getJson('/api/productos?color=Negro')->assertJsonCount(1, 'productos');
    }

    public function test_el_filtro_de_color_sigue_siendo_exacto(): void
    {
        Producto::factory()->create(['color' => 'Negro']);
        Producto::factory()->create(['color' => 'Azul oscuro']);

        $this->getJson('/api/productos?color=Negr')->assertJsonCount(0, 'productos');
        $this->getJson('/api/productos?color=Ne_ro')->assertJsonCount(0, 'productos');
        $this->getJson('/api/productos?color=%25')->assertJsonCount(0, 'productos');
        $this->getJson('/api/productos?color=Azul')->assertJsonCount(0, 'productos');
    }

    public function test_color_como_arreglo_responde_422(): void
    {
        $this->getJson('/api/productos?color[]=negro')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('color');
    }
}
