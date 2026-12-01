<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Proveedor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Con LIMIT/OFFSET, MySQL puede devolver en cualquier orden las filas que empatan en el ORDER BY
 * y hacerlo distinto en cada pagina. Las variantes de una prenda comparten nombre ("Camiseta
 * basica" en S, M y L), asi que sin un desempate unico una variante salia en dos paginas y otra
 * en ninguna. SQLite ordena los empates por id y no reproduce el fallo: se comprueba el ORDER BY
 * de la consulta paginada y el recorrido completo de las paginas.
 */
class PaginacionEstableTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Recorre todas las paginas del listado y devuelve los ids y el ORDER BY de la consulta paginada.
     *
     * @return array{0: list<int>, 1: string}
     */
    private function recorrer(string $ruta, string $clave, string $tabla): array
    {
        $ordenes = [];
        DB::listen(function (QueryExecuted $consulta) use (&$ordenes, $tabla) {
            if (preg_match('/^select \* from "'.$tabla.'".* order by (.+) limit/', $consulta->sql, $partes)) {
                $ordenes[] = $partes[1];
            }
        });

        $ids = [];
        for ($pagina = 1; $pagina <= 3; $pagina++) {
            $ids = [...$ids, ...array_column($this->getJson("{$ruta}?por_pagina=2&pagina={$pagina}")->assertOk()->json($clave), 'id')];
        }

        $this->assertNotEmpty($ordenes);

        return [$ids, end($ordenes)];
    }

    public function test_variantes_con_el_mismo_nombre_se_paginan_con_desempate_por_id(): void
    {
        foreach (['S', 'M', 'L', 'XL', 'XS'] as $talla) {
            Producto::factory()->create(['nombre' => 'Camiseta basica', 'talla' => $talla]);
        }

        [$ids, $orden] = $this->recorrer('/api/productos', 'productos', 'productos');

        $this->assertSame([1, 2, 3, 4, 5], $ids);
        $this->assertSame('"nombre" asc, "id" asc', $orden);
    }

    public function test_clientes_homonimos_se_paginan_con_desempate_por_id(): void
    {
        Cliente::factory()->count(5)->create(['nombre' => 'Ana', 'apellido' => 'Gomez']);

        [$ids, $orden] = $this->recorrer('/api/clientes', 'clientes', 'clientes');

        $this->assertSame([1, 2, 3, 4, 5], $ids);
        $this->assertSame('"apellido" asc, "nombre" asc, "id" asc', $orden);
    }

    public function test_proveedores_con_el_mismo_nombre_se_paginan_con_desempate_por_id(): void
    {
        Proveedor::factory()->count(5)->create(['nombre' => 'Textiles']);

        [$ids, $orden] = $this->recorrer('/api/proveedores', 'proveedores', 'proveedores');

        $this->assertSame([1, 2, 3, 4, 5], $ids);
        $this->assertSame('"nombre" asc, "id" asc', $orden);
    }
}
