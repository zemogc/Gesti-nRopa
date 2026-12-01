<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JsonInvalidoRangoDeUnDiaYTokenAntesDeBuscarTest extends TestCase
{
    use RefreshDatabase;

    private function enviarJson(string $metodo, string $uri, string $cuerpo): TestResponse
    {
        return $this->call($metodo, $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $cuerpo);
    }

    // un PATCH con JSON que no se puede decodificar respondia 200 sin cambiar nada
    public function test_patch_con_json_mal_formado_o_en_latin1_es_422_y_no_cambia_nada(): void
    {
        $producto = Producto::factory()->create(['stock' => 3]);
        $cliente = Cliente::factory()->create(['telefono' => '3001112233']);

        // Coma final: el cliente cree que el stock quedo en 5
        $this->enviarJson('PATCH', "/api/productos/{$producto->id}", '{"stock": 5,}')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('entrada');

        // "é" en ISO-8859-1 dentro de un JSON: json_decode falla y la entrada quedaba vacia
        $this->enviarJson('PATCH', "/api/clientes/{$cliente->id}", "{\"nombre\": \"Jos\xE9\", \"telefono\": \"3004445566\"}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('entrada');

        $this->assertSame(3, $producto->fresh()->stock);
        $this->assertSame('3001112233', $cliente->fresh()->telefono);

        // Un cuerpo vacio sigue siendo valido (p. ej. DELETE o PATCH sin cambios)
        $this->enviarJson('PATCH', "/api/productos/{$producto->id}", '')->assertOk();
    }

    // desde/hasta del mismo dia con hora o desfase daban 422 aunque el filtro usa el dia escrito
    public function test_un_rango_de_un_solo_dia_con_hora_o_desfase_se_acepta(): void
    {
        Venta::factory()->create(['fecha_venta' => '2026-11-30']);

        $this->getJson('/api/ventas?desde=2026-11-30T10:00:00&hasta=2026-11-30')
            ->assertOk()
            ->assertJsonCount(1, 'ventas');
        $this->getJson('/api/ventas?desde=2026-11-30&hasta=2026-11-30T00:00:00%2B05:00')
            ->assertOk()
            ->assertJsonCount(1, 'ventas');
        $this->getJson('/api/resumen/ventas?desde=2026-11-30T00:00:00-05:00&hasta=2026-11-30')
            ->assertOk()
            ->assertJsonPath('totales.ventas', 1);

        // Un rango invertido sigue siendo 422 sobre "hasta"
        $this->getJson('/api/ventas?desde=2026-11-30&hasta=2026-11-29T23:00:00')
            ->assertJsonValidationErrors(['hasta' => 'El campo hasta debe ser una fecha posterior o igual a desde.']);
        $this->getJson('/api/resumen/ventas?desde=2026-11-30&hasta=2026-11-29')->assertJsonValidationErrors('hasta');
    }

    // con API_REQUIERE_AUTH=true, sin token un id inexistente daba 404 y uno existente 401
    public function test_sin_token_no_se_revela_si_el_registro_existe(): void
    {
        config(['gestion.requiere_autenticacion' => true]);
        $producto = Producto::factory()->create();

        $this->getJson("/api/productos/{$producto->id}")->assertUnauthorized();
        $this->getJson('/api/productos/999')->assertUnauthorized();
        $this->deleteJson('/api/ventas/999')->assertUnauthorized();
        $this->getJson('/api/clientes/999')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/productos/{$producto->id}")->assertOk();
        $this->getJson('/api/productos/999')->assertNotFound();
    }
}
