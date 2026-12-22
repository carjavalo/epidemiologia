<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\MessageBag;
use Tests\TestCase;

/**
 * Registro de usuarios. La tabla se arma con las columnas que usa la cuenta,
 * porque la cadena completa de migraciones no corre en sqlite.
 */
class RegistrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
        ]])->assertSuccessful();

        Schema::table('users', function (Blueprint $t) {
            foreach (['usuario', 'rol', 'perfil', 'foto', 'profile_image', 'apellido1', 'apellido2'] as $columna) {
                if (! Schema::hasColumn('users', $columna)) {
                    $t->string($columna)->nullable();
                }
            }
        });
        DB::table('users')->delete();
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'usuario' => 'Ana Prueba', 'email' => 'ana@example.test', 'perfil' => 'enfermero',
            'password' => 'secreta', 'password_confirmation' => 'secreta',
        ];
    }

    private function errores(): MessageBag
    {
        return session('errors')->getBag('registro');
    }

    public function test_register_abre_en_la_pestana_de_registro_y_login_en_la_de_ingreso(): void
    {
        $activa = '~class="tab-pane fade show active" id="(\w+)"~';

        preg_match_all($activa, $this->get('/register')->assertOk()->getContent(), $m);
        $this->assertSame(['register'], $m[1]);

        preg_match_all($activa, $this->get('/login')->assertOk()->getContent(), $m);
        $this->assertSame(['login'], $m[1]);
    }

    public function test_un_usuario_nuevo_se_registra_y_queda_adentro_como_basico(): void
    {
        // Aunque se envíe un rol, todo registro entra como usuario básico.
        $this->post('/register', $this->datos(['rol' => User::ROL_ADMIN, 'puede_editar_epidemiologia' => 1]))
            ->assertRedirect(route('aplicativos.index', absolute: false));

        $this->assertAuthenticated();
        $usuario = User::firstOrFail();
        $this->assertSame([User::ROL_BASICO, 'enfermero', 'Ana Prueba'], [$usuario->rol, $usuario->perfil, $usuario->name]);
        $this->assertTrue($usuario->esEnfermero());
        $this->assertFalse($usuario->puedeEditarEpidemiologia());

        // Y puede volver a entrar con su correo.
        $this->post('/logout');
        $this->assertGuest();
        $this->post('/login', ['email' => 'ana@example.test', 'password' => 'secreta']);
        $this->assertAuthenticatedAs($usuario);
    }

    public function test_otro_cargo_queda_sin_perfil(): void
    {
        $this->post('/register', $this->datos(['perfil' => 'otro']))->assertSessionHasNoErrors();
        $this->assertNull(User::firstOrFail()->perfil);
    }

    public function test_los_errores_salen_en_espanol_y_no_crean_la_cuenta(): void
    {
        $this->from('/register')->post('/register', [])->assertRedirect('/register');
        $this->assertSame('Escribe un nombre de usuario.', $this->errores()->first('usuario'));
        $this->assertSame('Elige tu cargo.', $this->errores()->first('perfil'));

        $this->post('/register', $this->datos(['password' => 'abc', 'password_confirmation' => 'abc']));
        $this->assertSame('La contraseña debe tener al menos 6 caracteres.', $this->errores()->first('password'));

        $this->post('/register', $this->datos(['password_confirmation' => 'distinta']));
        $this->assertSame('Las dos contraseñas no son iguales.', $this->errores()->first('password'));

        $this->assertGuest();
        $this->assertSame(0, User::count());

        $this->post('/register', $this->datos());
        $this->post('/logout');
        $this->post('/register', $this->datos());
        $this->assertSame('Ya hay una cuenta con ese correo.', $this->errores()->first('email'));
        $this->assertSame(1, User::count());
    }
}
