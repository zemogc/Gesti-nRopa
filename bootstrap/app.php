<?php

use App\Http\Middleware\JsonLegible;
use App\Http\Middleware\RechazarUtf8Invalido;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Limitador 'api' definido en AppServiceProvider
        $middleware->throttleApi();
        // Sin ruta "login": el valor por defecto (route('login')) se evaluaba en auth:sanctum cuando el
        // cliente no enviaba "Accept: application/json" y /api/auth/logout o /api/user respondian 500
        // en vez de 401 (p. ej. al cerrar sesion con un token ya revocado). La API responde JSON siempre.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : route('login'));
        $middleware->api(append: [JsonLegible::class, RechazarUtf8Invalido::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // La API siempre responde JSON, aunque el cliente no envie "Accept: application/json"
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Recurso no encontrado.'], 404);
            }
        });
    })->create();
