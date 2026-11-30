<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SesionYCategoriasSinMayusculasTest extends TestCase
{
    use RefreshDatabase;

    // sin "Accept: application/json", logout y /api/user sin token valido respondian 500 (no hay ruta "login")
    public function test_sin_token_valido_responde_401_en_json_aunque_no_se_pida_json(): void
    {
        $this->post('/api/auth/logout')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
        $this->get('/api/user')->assertUnauthorized();

        // Cerrar sesion dos veces con el mismo token (p. ej. un reintento desde curl)
        $token = User::factory()->create()->createToken('api')->plainTextToken;
        $this->withToken($token)->post('/api/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->post('/api/auth/logout')->assertUnauthorized();
    }

    // el login distinguia mayusculas del email en SQLite y usuario:crear aceptaba duplicados que solo difieren en ellas
    public function test_login_y_alta_de_usuario_sin_distinguir_mayusculas_del_email(): void
    {
        $this->artisan('usuario:crear', ['nombre' => 'Admin', 'email' => 'Admin@Tienda.com', '--password' => 'secreto123'])
            ->assertSuccessful();
        $this->assertSame('admin@tienda.com', User::sole()->email);

        $this->postJson('/api/auth/login', ['email' => 'admin@tienda.com', 'password' => 'secreto123'])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'ADMIN@tienda.com', 'password' => 'secreto123'])->assertOk();

        $this->artisan('usuario:crear', ['nombre' => 'Otro', 'email' => 'ADMIN@TIENDA.COM', '--password' => 'secreto123'])
            ->assertFailed();
        $this->assertSame(1, User::count());

        // Usuarios creados antes con mayusculas en el email tambien pueden entrar
        User::factory()->create(['email' => 'Vendedor@Tienda.com']);
        $this->postJson('/api/auth/login', ['email' => 'vendedor@tienda.com', 'password' => 'password'])->assertOk();
    }

    // LOWER de SQLite no convierte letras con tilde ni la Ñ: "NIÑOS" y "Niños" quedaban como categorias distintas
    public function test_nombre_de_categoria_unico_con_mayusculas_acentuadas(): void
    {
        $this->postJson('/api/categorias', ['nombre' => 'NIÑOS', 'descripcion' => 'x'])->assertCreated();
        $this->postJson('/api/categorias', ['nombre' => 'Bebé', 'descripcion' => 'x'])->assertCreated();

        $this->postJson('/api/categorias', ['nombre' => 'Niños', 'descripcion' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nombre' => 'El nombre ya esta registrado.']);
        $this->postJson('/api/categorias', ['nombre' => 'BEBÉ', 'descripcion' => 'x'])->assertUnprocessable();
        $this->assertSame(2, Categoria::count());

        // La propia categoria puede cambiar las mayusculas de su nombre
        $id = Categoria::where('nombre', 'NIÑOS')->value('id');
        $this->putJson("/api/categorias/{$id}", ['nombre' => 'Niños', 'descripcion' => 'x'])->assertOk();
    }
}
