<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EntradaUtf8InvalidaTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_formulario_en_latin1_se_rechaza_y_no_rompe_el_listado(): void
    {
        // "José" codificado en ISO-8859-1, como lo manda un formulario que no usa UTF-8
        $this->post('/api/clientes', [
            'nombre' => "Jos\xE9",
            'apellido' => 'Perez',
            'email' => 'jose@example.com',
            'telefono' => '3001234567',
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('nombre');

        $this->assertDatabaseCount('clientes', 0);
        $this->getJson('/api/clientes')->assertOk();
    }

    public function test_rechaza_utf8_invalido_en_la_nota_del_kardex(): void
    {
        $producto = Producto::factory()->create(['stock' => 1]);

        $this->post("/api/productos/{$producto->id}/reabastecer", ['cantidad' => 2, 'nota' => "Ca\xF1a"], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('nota');

        $this->assertSame(1, $producto->fresh()->stock);
        $this->getJson("/api/productos/{$producto->id}/movimientos")->assertOk();
    }

    public function test_rechaza_utf8_invalido_en_la_consulta(): void
    {
        $this->get('/api/productos?buscar=%E9', ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('buscar');
    }

    public function test_acepta_tildes_en_utf8(): void
    {
        $this->post('/api/clientes', [
            'nombre' => 'José',
            'apellido' => 'Muñoz',
            'email' => 'jose@example.com',
            'telefono' => '3001234567',
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('cliente.nombre', 'José');
    }
}
