<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Dos peticiones simultaneas con el mismo email o SKU (doble clic en "Guardar") pasan las dos la
 * regla unique; la segunda chocaba con el indice unico de la base de datos y respondia 500.
 * Aqui la otra peticion se simula insertando el duplicado justo despues de validar.
 */
class AltaDuplicadaSimultaneaTest extends TestCase
{
    use RefreshDatabase;

    private array $cliente = [
        'nombre' => 'Ana',
        'apellido' => 'Gomez',
        'email' => 'ana@example.com',
        'telefono' => '300 123 4567',
    ];

    private function insertarClienteEnParalelo(string $email): void
    {
        $hecho = false;
        $insertar = function () use ($email, &$hecho) {
            if (! $hecho) {
                $hecho = true;
                DB::table('clientes')->insert(['email' => $email] + $this->cliente + ['created_at' => now(), 'updated_at' => now()]);
            }
        };
        Cliente::creating($insertar);
        Cliente::updating($insertar);
    }

    private function insertarProductoEnParalelo(string $sku): void
    {
        $hecho = false;
        $insertar = function () use ($sku, &$hecho) {
            if (! $hecho) {
                $hecho = true;
                $otro = Producto::factory()->make(['sku' => $sku]);
                DB::table('productos')->insert($otro->getAttributes() + ['created_at' => now(), 'updated_at' => now()]);
            }
        };
        Producto::creating($insertar);
        Producto::updating($insertar);
    }

    public function test_alta_de_cliente_con_email_tomado_en_paralelo_responde_422(): void
    {
        $this->insertarClienteEnParalelo('ana@example.com');

        $this->postJson('/api/clientes', $this->cliente)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('clientes', 1);
    }

    public function test_editar_cliente_con_email_tomado_en_paralelo_responde_422(): void
    {
        $cliente = Cliente::factory()->create();
        $this->insertarClienteEnParalelo('nuevo@example.com');

        $this->patchJson("/api/clientes/{$cliente->id}", ['email' => 'nuevo@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertNotSame('nuevo@example.com', $cliente->fresh()->email);
    }

    public function test_alta_de_producto_con_sku_tomado_en_paralelo_responde_422_sin_kardex(): void
    {
        $categoria = Categoria::factory()->create();
        $this->insertarProductoEnParalelo('JEAN-32');

        $this->postJson('/api/productos', [
            'sku' => 'jean-32',
            'nombre' => 'Jean',
            'descripcion' => 'Jean clasico',
            'precio' => 120000,
            'categoria_id' => $categoria->id,
            'stock' => 5,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sku');

        // El duplicado simulado se inserta dentro de la misma transaccion y tambien se revierte
        $this->assertDatabaseMissing('productos', ['nombre' => 'Jean']);
        $this->assertDatabaseCount('movimientos_stock', 0);
    }

    public function test_editar_producto_con_sku_tomado_en_paralelo_responde_422(): void
    {
        $producto = Producto::factory()->create(['sku' => 'CAM-01', 'stock' => 5]);
        $this->insertarProductoEnParalelo('CAM-02');

        $this->patchJson("/api/productos/{$producto->id}", ['sku' => 'cam-02', 'stock' => 9])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sku');

        $this->assertSame('CAM-01', $producto->fresh()->sku);
        $this->assertSame(5, $producto->fresh()->stock);
    }
}
