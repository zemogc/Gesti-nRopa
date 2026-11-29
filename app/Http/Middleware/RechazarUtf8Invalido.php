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
