<?php

namespace Tests\Feature;

use App\Http\Controllers\api\ProductosController;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Venta;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Borrar un producto, cliente o categoria comprueba primero que no tenga ventas/productos.
 * Sin bloqueo, en MySQL una venta (o un producto) confirmada entre esa comprobacion y el
 * DELETE se borraria en cascada. SQLite no tiene FOR UPDATE ni permite reproducir la carrera,
 * asi que se comprueba el orden de las consultas: lectura bloqueada de la fila, comprobacion y
 * borrado, todo dentro de una transaccion propia.
 */
class BorradoBloqueadoTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{sql: string, nivel: int}> */
    private array $consultas = [];

    private int $nivelBase;

    protected function setUp(): void
    {
        parent::setUp();

        // La gramatica de SQLite omite el bloqueo; esta lo deja como comentario para poder verlo
        $conexion = DB::connection();
        $conexion->setQueryGrammar(new class($conexion) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value)
            {
                return $value === true ? '/* for update */' : '';
            }
        });
    }

    private function registrarConsultas(): void
    {
        // RefreshDatabase ya envuelve cada prueba en una transaccion
        $this->nivelBase = DB::transactionLevel();

        DB::listen(function (QueryExecuted $consulta) {
            $this->consultas[] = ['sql' => $consulta->sql, 'nivel' => $consulta->connection->transactionLevel()];
        });
    }

    /**
     * Devuelve la posicion de la primera consulta que cumple el patron, exigiendo que se haya
     * ejecutado dentro de una transaccion abierta por el controlador.
     */
    private function posicion(string $patron): int
    {
        foreach ($this->consultas as $i => $consulta) {
            if (preg_match($patron, $consulta['sql'])) {
                $this->assertGreaterThan($this->nivelBase, $consulta['nivel'], "Fuera de transaccion: {$consulta['sql']}");

                return $i;
            }
        }

        $this->fail("No se ejecuto ninguna consulta que coincida con {$patron}");
    }

    private function assertBloqueaCompruebaYBorra(string $tabla, string $hijos): void
    {
        $bloqueo = $this->posicion("/^select .* from \"{$tabla}\" where .*for update/i");
        $comprobacion = $this->posicion("/^select exists\\(select \\* from \"{$hijos}\"/i");
        $borrado = $this->posicion("/^delete from \"{$tabla}\"/i");

        $this->assertLessThan($comprobacion, $bloqueo, 'La fila se debe bloquear antes de comprobar');
        $this->assertLessThan($borrado, $comprobacion);
    }

    public function test_borrar_un_producto_bloquea_la_fila_antes_de_comprobar_y_borrar(): void
    {
        $producto = Producto::factory()->create();
        $this->registrarConsultas();

        $this->deleteJson("/api/productos/{$producto->id}")->assertOk();

        $this->assertModelMissing($producto);
        $this->assertBloqueaCompruebaYBorra('productos', 'ventas');
    }

    public function test_borrar_un_cliente_bloquea_la_fila_antes_de_comprobar_y_borrar(): void
    {
        $cliente = Cliente::factory()->create();
        $this->registrarConsultas();

        $this->deleteJson("/api/clientes/{$cliente->id}")->assertOk();

        $this->assertModelMissing($cliente);
        $this->assertBloqueaCompruebaYBorra('clientes', 'ventas');
    }

    public function test_borrar_una_categoria_bloquea_la_fila_antes_de_comprobar_y_borrar(): void
    {
        $categoria = Categoria::factory()->create();
        $this->registrarConsultas();

        $this->deleteJson("/api/categorias/{$categoria->id}")->assertOk();

        $this->assertModelMissing($categoria);
        $this->assertBloqueaCompruebaYBorra('categorias', 'productos');
    }

    public function test_con_ventas_o_productos_sigue_siendo_409_y_no_borra_nada(): void
    {
        $venta = Venta::factory()->create();
        $this->registrarConsultas();

        $this->deleteJson("/api/productos/{$venta->producto_id}")->assertStatus(409);
        $this->deleteJson("/api/clientes/{$venta->cliente_id}")->assertStatus(409);
        $this->deleteJson("/api/categorias/{$venta->producto->categoria_id}")->assertStatus(409);

        $this->assertModelExists($venta);
        $this->assertSame([], array_values(array_filter(
            $this->consultas,
            fn ($consulta) => str_starts_with(strtolower($consulta['sql']), 'delete'),
        )));
        // La comprobacion tambien se hizo con la fila bloqueada
        $this->posicion('/^select .* from "productos" where .*for update/i');
        $this->posicion('/^select .* from "clientes" where .*for update/i');
        $this->posicion('/^select .* from "categorias" where .*for update/i');
    }

    /**
     * Un borrado simultaneo que ya elimino la fila: el segundo no la encuentra al releerla
     * bloqueada y responde 404 en vez de "borrar" de nuevo.
     */
    public function test_si_otro_borrado_gano_la_carrera_responde_404(): void
    {
        $producto = Producto::factory()->create();
        $cargado = Producto::findOrFail($producto->id);
        Producto::whereKey($producto->id)->delete();

        $this->expectException(ModelNotFoundException::class);
        app(ProductosController::class)->destroy($cargado);
    }
}
