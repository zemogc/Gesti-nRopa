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
                    if (! is_string($valor)) {
                        return;
                    }

                    $otras = fn () => Categoria::query()
                        ->when($this->route('categoria'), fn ($query, $categoria) => $query->whereKeyNot($categoria->getKey()));
                    $nombre = mb_strtolower($valor);

                    // LOWER de SQLite solo convierte letras ASCII: "NIÑOS" quedaba "niÑos" y pasaba junto a
                    // "Niños". Se compara tambien en PHP; la consulta conserva lo que la intercalacion de
                    // MySQL considera igual (p. ej. sin tildes)
                    $existe = $otras()->whereRaw('LOWER(nombre) = ?', [$nombre])->exists()
                        || $otras()->pluck('nombre')->contains(fn (string $otro) => mb_strtolower($otro) === $nombre);

                    if ($existe) {
                        $fail(__('validation.unique'));
                    }
                },
            ],
            'descripcion' => ['required', 'string', 'max:1000'],
        ];
    }
}
