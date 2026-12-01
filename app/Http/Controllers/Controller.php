<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;

abstract class Controller
{
    /**
     * Responde un listado bajo la clave indicada. Si la peticion trae ?por_pagina=N
     * se pagina (con ?pagina=M) y se agrega la clave "paginacion"; si no, se devuelve todo.
     *
     * @param  class-string<JsonResource>|null  $resource
     */
    protected function listar(Request $request, Builder $consulta, string $clave, ?string $resource = null): JsonResponse
    {
        $request->validate([
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
            'pagina' => ['nullable', 'integer', 'min:1'],
        ]);

        $formatear = fn ($items) => $resource ? $resource::collection($items) : $items;

        if (! $request->filled('por_pagina')) {
            return response()->json([$clave => $formatear($consulta->get())]);
        }

        $pagina = $consulta->paginate($request->integer('por_pagina'), pageName: 'pagina');

        return response()->json([
            $clave => $formatear($pagina->getCollection()),
            'paginacion' => [
                'pagina_actual' => $pagina->currentPage(),
                'por_pagina' => $pagina->perPage(),
                'total' => $pagina->total(),
                'ultima_pagina' => $pagina->lastPage(),
            ],
        ]);
    }

    /**
     * Filtra por las filas cuya columna contiene el texto, tratando "%" y "_" como caracteres
     * normales y no como comodines de LIKE. Se usa "!" como escape porque la barra invertida
     * se interpreta distinto en SQLite y en MySQL.
     */
    protected function contiene(Builder $consulta, string $columna, string $texto, string $boolean = 'and'): Builder
    {
        $patron = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $texto).'%';

        return $consulta->whereRaw("{$consulta->getGrammar()->wrap($columna)} like ? escape '!'", [$patron], $boolean);
    }

    /**
     * Guarda un registro con un campo unico. Dos peticiones simultaneas con el mismo valor (doble
     * clic en "Guardar") pasan las dos la regla unique y la segunda choca con el indice de la base
     * de datos: se responde 422 sobre ese campo, igual que si la regla lo hubiera detectado, y no 500.
     *
     * @template T
     *
     * @param  callable(): T  $guardar
     * @return T
     */
    protected function guardarUnico(string $campo, callable $guardar): mixed
    {
        try {
            return $guardar();
        } catch (UniqueConstraintViolationException) {
            $atributo = Lang::has("validation.attributes.{$campo}") ? __("validation.attributes.{$campo}") : $campo;

            throw ValidationException::withMessages([$campo => __('validation.unique', ['attribute' => $atributo])]);
        }
    }
}
