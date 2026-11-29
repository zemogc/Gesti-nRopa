<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FiltrosYCategoriasTest extends TestCase
{
    use RefreshDatabase;

    // los filtros no aplican la normalizacion con la que se guardan talla y SKU
    public function test_filtros_talla_y_sku_respetan_la_normalizacion(): void
    {
        $datos = ['nombre' => 'Jean', 'descripcion' => 'x', 'precio' => 10,
            'categoria_id' => Categoria::factory()->create()->id, 'stock' => 1];

        // Se envian en minusculas y la API los guarda en mayusculas
        $this->postJson('/api/productos', ['sku' => 'jean-32', 'talla' => 'm'] + $datos)->assertCreated();

        // El mismo valor que se envio al crear no encuentra el producto
        $this->getJson('/api/productos?talla=m')->assertJsonCount(1, 'productos');
        $this->getJson('/api/productos?buscar=jean-32')->assertJsonCount(1, 'productos');
    }

    // el nombre de categoria unico distingue mayusculas
    public function test_nombre_de_categoria_unico_sin_importar_mayusculas(): void
    {
        $this->postJson('/api/categorias', ['nombre' => 'Camisas', 'descripcion' => 'x'])->assertCreated();

        $this->postJson('/api/categorias', ['nombre' => 'camisas', 'descripcion' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nombre' => 'El nombre ya esta registrado.']);
        $this->assertSame(1, Categoria::count());
        // La propia categoria puede cambiar las mayusculas de su nombre
        $id = Categoria::first()->id;
        $this->putJson("/api/categorias/{$id}", ['nombre' => 'CAMISAS', 'descripcion' => 'x'])->assertOk();
    }

    // "_" y "%" en ?buscar= actuan como comodines de LIKE
    public function test_buscar_trata_guion_bajo_y_porcentaje_como_texto(): void
    {
        Cliente::factory()->create(['email' => 'ana_b@mail.com']);
        Cliente::factory()->create(['email' => 'anaxb@mail.com']);

        $this->getJson('/api/clientes?buscar=ana_b')
            ->assertJsonCount(1, 'clientes')
            ->assertJsonPath('clientes.0.email', 'ana_b@mail.com');

        $this->getJson('/api/clientes?buscar=%25')->assertJsonCount(0, 'clientes');
        $this->getJson('/api/productos?buscar=%25')->assertJsonCount(0, 'productos');
    }
}
