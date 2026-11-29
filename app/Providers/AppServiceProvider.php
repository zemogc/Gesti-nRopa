<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            // El limitador corre antes que la autenticacion de la ruta: con el guard por defecto
            // (web, sin sesion en la API) el usuario del token nunca se veia y todo se contaba por IP
            return Limit::perMinute(config('gestion.limite_por_minuto'))
                ->by($request->user('sanctum')?->id ?: $request->ip());
        });
    }
}
