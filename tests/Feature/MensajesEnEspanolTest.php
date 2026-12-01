<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * lang/es/validation.php no traia las reglas alpha_dash ni in: esos errores se respondian en ingles
 * ("The sku field must only contain letters...", "The selected tipo is invalid.").
 */
class MensajesEnEspanolTest extends TestCase
{
    use RefreshDatabase;

    public function test_sku_con_espacios_responde_el_error_en_espanol(): void
    {
        // Un codigo de barras escrito con espacios
        $this->postJson('/api/productos', [
            'sku' => '770 1234 5678',
            'nombre' => 'Jean slim fit',
            'descripcion' => 'Jean azul',
            'precio' => 120000,
            'categoria_id' => Categoria::factory()->create()->id,
            'stock' => 5,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.sku.0', 'El campo SKU solo puede contener letras, numeros, guiones y guiones bajos.');
    }

    public function test_tipo_invalido_del_kardex_responde_en_espanol(): void
    {
        $producto = Producto::factory()->create();

        $this->getJson("/api/productos/{$producto->id}/movimientos?tipo=devolucion")
            ->assertUnprocessable()
            ->assertJsonPath('errors.tipo.0', 'El valor seleccionado en tipo no es valido.');
    }

    public function test_agrupar_invalido_del_reporte_responde_en_espanol(): void
    {
        $this->getJson('/api/resumen/ventas?agrupar=semana')
            ->assertUnprocessable()
            ->assertJsonPath('errors.agrupar.0', 'El valor seleccionado en agrupar no es valido.');
    }
}
