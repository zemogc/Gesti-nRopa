<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CategoriaRequest;
use App\Models\Categoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CategoriaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->listar($request, Categoria::orderBy('nombre'), 'categorias');
    }

    public function store(CategoriaRequest $request): JsonResponse
    {
        $categoria = Categoria::create($request->validated());

        return response()->json(['categoria' => $categoria], 201);
    }

    public function show(Categoria $categoria): JsonResponse
    {
        return response()->json(['categoria' => $categoria]);
    }

    public function update(CategoriaRequest $request, Categoria $categoria): JsonResponse
    {
        $categoria->update($request->validated());

        return response()->json(['categoria' => $categoria]);
    }

    public function destroy(Categoria $categoria): JsonResponse
    {
        // La llave foranea borra en cascada: se impide para no perder productos ni ventas.
        // Se comprueba y se borra con la categoria bloqueada: crear un producto en ella (o
        // moverlo a ella) bloquea su fila por la llave foranea, asi que o el borrado lo espera
        // y lo ve, o el producto espera y falla por la llave en vez de borrarse en cascada
        // con sus ventas y su kardex.
        $borrado = DB::transaction(function () use ($categoria) {
            $categoria = Categoria::lockForUpdate()->findOrFail($categoria->getKey());

            if ($categoria->productos()->exists()) {
                return false;
            }

            return $categoria->delete();
        });

        if (! $borrado) {
            return response()->json([
                'message' => 'No se puede eliminar la categoria porque tiene productos asociados.',
            ], 409);
        }

        return response()->json([
            'success' => true,
            'categorias' => Categoria::orderBy('nombre')->get(),
        ]);
    }
}
