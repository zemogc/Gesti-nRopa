<?php

namespace App\Http\Requests;

use App\Models\Categoria;
use Closure;

class CategoriaRequest extends ApiRequest
{
    protected function reglas(): array
    {
        return [
            'nombre' => [
                'required', 'string', 'max:50',
                // Sin distinguir mayusculas: en SQLite "=" si las distingue y "camisas" pasaba junto a "Camisas"
                function (string $atributo, mixed $valor, Closure $fail) {
                    $existe = is_string($valor) && Categoria::query()
                        ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($valor)])
                        ->when($this->route('categoria'), fn ($query, $categoria) => $query->whereKeyNot($categoria->getKey()))
                        ->exists();

                    if ($existe) {
                        $fail(__('validation.unique'));
                    }
                },
            ],
            'descripcion' => ['required', 'string', 'max:1000'],
        ];
    }
}
