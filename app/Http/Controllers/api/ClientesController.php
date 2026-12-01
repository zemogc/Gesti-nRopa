<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClienteRequest;
use App\Models\Cliente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClientesController extends Controller
{
    /**
     * Filtro opcional: ?buscar= (nombre, apellido o email)
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['buscar' => ['nullable', 'string', 'max:100']]); // ?buscar[]=x daba 500

        $clientes = Cliente::query()
            ->when($request->query('buscar'), function ($query, $buscar) {
                $query->where(function ($query) use ($buscar) {
                    $this->contiene($query, 'nombre', $buscar);
                    $this->contiene($query, 'apellido', $buscar, 'or');
                    $this->contiene($query, 'email', $buscar, 'or');
                });
            })
            ->orderBy('apellido')
            ->orderBy('nombre');

        return $this->listar($request, $clientes, 'clientes');
    }

    public function store(ClienteRequest $request): JsonResponse
    {
        $cliente = $this->guardarUnico('email', fn () => Cliente::create($request->validated()));

        return response()->json(['cliente' => $cliente], 201);
    }

    public function show(Cliente $cliente): JsonResponse
    {
        return response()->json(['cliente' => $cliente]);
    }

    public function update(ClienteRequest $request, Cliente $cliente): JsonResponse
    {
        $this->guardarUnico('email', fn () => $cliente->update($request->validated()));

        return response()->json(['cliente' => $cliente]);
    }

    public function destroy(Cliente $cliente): JsonResponse
    {
        // La llave foranea borra en cascada: se impide para no perder el historial de ventas.
        // Se comprueba y se borra con el cliente bloqueado: una venta nueva bloquea la fila del
        // cliente al insertarse (chequeo de la llave foranea), asi que o el borrado la espera y
        // la ve, o la venta espera y falla por la llave en vez de borrarse en cascada.
        $borrado = DB::transaction(function () use ($cliente) {
            $cliente = Cliente::lockForUpdate()->findOrFail($cliente->getKey());

            if ($cliente->ventas()->exists()) {
                return false;
            }

            return $cliente->delete();
        });

        if (! $borrado) {
            return response()->json([
                'message' => 'No se puede eliminar el cliente porque tiene ventas registradas.',
            ], 409);
        }

        return response()->json([
            'success' => true,
            'clientes' => Cliente::orderBy('apellido')->orderBy('nombre')->get(),
        ]);
    }
}
