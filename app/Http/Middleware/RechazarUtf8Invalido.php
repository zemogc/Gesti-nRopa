<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rechaza con 422 la entrada que no es UTF-8 valido (p. ej. un formulario enviado en Latin-1).
 * Si se guardara, ningun listado que la incluya se podria convertir a JSON y responderia 500.
 */
class RechazarUtf8Invalido
{
    public function handle(Request $request, Closure $next): Response
    {
        // Un cuerpo JSON que no se puede decodificar (Latin-1, coma final...) Laravel lo toma como
        // vacio: en PATCH todos los campos son opcionales y se respondia 200 sin cambiar nada
        if ($request->isJson() && trim($request->getContent()) !== '') {
            json_decode($request->getContent());

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw ValidationException::withMessages([
                    'entrada' => json_last_error() === JSON_ERROR_UTF8
                        ? 'El cuerpo contiene caracteres que no son UTF-8 valido.'
                        : 'El cuerpo no es un JSON valido.',
                ]);
            }
        }

        $errores = [];

        foreach (Arr::dot($request->all()) as $campo => $valor) {
            $campo = (string) $campo;

            if (! mb_check_encoding($campo, 'UTF-8') || (is_string($valor) && ! mb_check_encoding($valor, 'UTF-8'))) {
                $errores[mb_check_encoding($campo, 'UTF-8') ? $campo : 'entrada'] = 'El campo contiene caracteres que no son UTF-8 valido.';
            }
        }

        if ($errores) {
            throw ValidationException::withMessages($errores);
        }

        return $next($request);
    }
}
