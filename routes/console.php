<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('usuario:crear {nombre} {email} {--password= : Si se omite, se pide de forma interactiva}', function (string $nombre, string $email) {
    $password = $this->option('password') ?: $this->secret('Contrasena');
    // En minusculas, como el email de los clientes; y el duplicado se busca sin distinguir mayusculas
    // (en SQLite "unique" si las distingue y aceptaba "Admin@x.com" junto a "admin@x.com")
    $email = mb_strtolower($email);

    $validador = Validator::make(
        ['email' => $email, 'password' => $password],
        ['email' => ['required', 'email', function (string $atributo, mixed $valor, Closure $fail) {
            if (User::whereRaw('LOWER(email) = ?', [$valor])->exists()) {
                $fail(__('validation.unique'));
            }
        }], 'password' => ['required', 'string', 'min:8']],
    );

    if ($validador->fails()) {
        foreach ($validador->errors()->all() as $error) {
            $this->error($error);
        }

        return 1;
    }

    User::create(['name' => $nombre, 'email' => $email, 'password' => $password]);
    $this->info("Usuario {$email} creado.");

    return 0;
})->purpose('Crear un usuario que pueda iniciar sesion en la API');
