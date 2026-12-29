<?php

namespace Tests\Feature;

use App\Models\Equivalencia;
use App\Models\IndicadorSala;
use App\Models\IndicadorServicio;
use App\Models\Servicio;
use App\Models\User;
use App\Support\Estandarizador;
use App\Support\TextosServicio;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\ConTablasDeProa;
use Tests\TestCase;

/**
 * Vincular los textos de los archivos con su servicio desde la pantalla de
 * Servicios, y que los registros ya cargados cambien con el vínculo.
 */
class TextosServicioTest extends TestCase
{
    use ConTablasDeProa;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('seguimiento_microbiologico')) {
            Schema::create('seguimiento_microbiologico', function (Blueprint $t) {
                $t->id();
                $t->string('identificador_unico', 100)->nullable();
                $t->string('ubicacion', 150)->nullable();
                $t->timestamps();
            });
        }

        $this->artisan('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_09_23_000001_create_servicios_table.php',
            'database/migrations/2026_09_23_000002_create_equivalencias_table.php',
            'database/migrations/2026_12_17_000001_create_indicadores_tables.php',
            'database/migrations/2026_12_21_000001_create_servicio_grupos_table.php',
            'database/migrations/2026_12_22_000001_add_ubicacion_cruda_to_seguimiento.php',
        ]])->assertSuccessful();

        $this->crearTablasDeProa();

        Schema::table('users', function (Blueprint $t) {
            if (! Schema::hasColumn('users', 'rol')) {
                $t->string('rol', 30)->nullable();
            }
        });

        DB::table('seguimiento_microbiologico')->delete();
        Estandarizador::olvidarCache();
    }

    private function entrar(bool $admin = true): void
    {
        $this->actingAs(User::find(DB::table('users')->insertGetId([
            'name' => 'Prueba', 'email' => uniqid() . '@example.test', 'password' => 'x',
            'rol' => $admin ? User::ROL_ADMIN : User::ROL_BASICO,
            'created_at' => now(), 'updated_at' => now(),
        ])));
    }

    private function servicio(string $nombre): Servicio
    {
        $s = Servicio::firstOrCreate(['nombre' => $nombre]);
        TextosServicio::reconocerNombres($s);

        return $s;
    }

    private function registros(string $ubicacion, int $n = 1, ?string $cruda = null): void
    {
        for ($i = 0; $i < $n; $i++) {
            DB::table('seguimiento_microbiologico')->insert(['ubicacion' => $ubicacion, 'ubicacion_cruda' => $cruda]);
        }
    }

    private function cuantos(string $ubicacion): int
    {
        return DB::table('seguimiento_microbiologico')->where('ubicacion', $ubicacion)->count();
    }

    private function vincular(array $pares)
    {
        return $this->post(route('servicios.textos.store'), ['vinculos' => array_map(
            fn ($p) => ['texto' => $p[0], 'servicio_id' => $p[1]->id], $pares
        )]);
    }

    public function test_vincular_actualiza_los_registros_ya_cargados_y_guarda_el_original(): void
    {
        $this->entrar();
        $anestesia = $this->servicio('Consulta Externa Anestesiología');
        $this->registros('C. EXT ANESTESIOLOGIA', 5);
        $this->registros('OTRA COSA', 2);

        $this->vincular([['C. EXT ANESTESIOLOGIA', $anestesia]])->assertSessionHas('success');

        $this->assertSame(5, $this->cuantos('Consulta Externa Anestesiología'));
        $this->assertSame(2, $this->cuantos('OTRA COSA'));
        $this->assertSame(5, DB::table('seguimiento_microbiologico')->where('ubicacion_cruda', 'C. EXT ANESTESIOLOGIA')->count());
        $this->assertSame('Consulta Externa Anestesiología', Estandarizador::estandarizar('servicio', 'c ext anestesiologia'));
    }

    public function test_mover_un_texto_a_otro_servicio_se_lleva_solo_sus_registros(): void
    {
        $this->entrar();
        [$a, $b] = [$this->servicio('Servicio A'), $this->servicio('Servicio B')];
        $this->registros('Servicio A', 3);             // ya eran de A
        $this->registros('TEXTO X', 4);
        $this->vincular([['TEXTO X', $a]]);
        $this->assertSame(7, $this->cuantos('Servicio A'));

        // Uno de los traducidos lo corrigió alguien a mano: ese no se toca.
        $id = DB::table('seguimiento_microbiologico')->where('ubicacion_cruda', 'TEXTO X')->value('id');
        DB::table('seguimiento_microbiologico')->where('id', $id)->update(['ubicacion' => 'UCI 2']);

        $this->vincular([['TEXTO X', $b]]);

        $this->assertSame(3, $this->cuantos('Servicio A'));
        $this->assertSame(3, $this->cuantos('Servicio B'));
        $this->assertSame(1, $this->cuantos('UCI 2'));
    }

    public function test_quitar_el_vinculo_devuelve_el_texto_original(): void
    {
        $this->entrar();
        $a = $this->servicio('Servicio A');
        $this->registros('Servicio A', 2);
        $this->registros('TEXTO X', 3);
        $this->vincular([['TEXTO X', $a]]);

        $eq = Equivalencia::where('texto_crudo', 'TEXTO X')->first();
        $this->delete(route('servicios.textos.destroy', $eq))->assertSessionHas('success');

        $this->assertSame(3, $this->cuantos('TEXTO X'));
        $this->assertSame(2, $this->cuantos('Servicio A'));
        $this->assertNull(TextosServicio::todos()->firstWhere('texto', 'TEXTO X')['servicio']);

        // El nombre propio del servicio no se puede quitar.
        $propia = Equivalencia::where('texto_crudo', 'Servicio A')->first();
        $this->delete(route('servicios.textos.destroy', $propia))->assertSessionHas('error');
        $this->assertModelExists($propia);
    }

    public function test_actualizar_aplica_los_vinculos_que_ya_existian(): void
    {
        $this->entrar();
        $this->servicio('Consulta Externa');
        $dermatologia = $this->servicio('Dermatología');
        Equivalencia::create(['catalogo' => 'servicio', 'texto_crudo' => 'CX DERMA', 'valor' => $dermatologia->nombre]);
        $this->registros('CONSULTA EXTERNA', 4);  // mismo nombre, en mayúsculas
        $this->registros('Consulta Externa', 1);
        $this->registros('CX DERMA', 2);
        $this->registros('SIN DUEÑO', 1);

        $textos = TextosServicio::todos();
        $this->assertSame(6, $textos->sum('pendientes'));
        $this->assertSame(1, $textos->whereNull('servicio')->count());

        $this->post(route('servicios.textos.aplicar'))->assertSessionHas('success');

        $this->assertSame(5, $this->cuantos('Consulta Externa'));
        $this->assertSame(2, $this->cuantos('Dermatología'));
        $this->assertSame(1, $this->cuantos('SIN DUEÑO'));
        $this->assertSame(0, TextosServicio::todos()->sum('pendientes'));
        $this->assertSame(2, TextosServicio::todos()->firstWhere('texto', 'CX DERMA')['registros']);
    }

    public function test_el_nombre_de_otro_servicio_no_se_puede_vincular(): void
    {
        $this->entrar();
        $a = $this->servicio('Servicio A');
        $this->servicio('Servicio B');
        $this->registros('Servicio B', 2);
        $this->registros('TEXTO X', 1);

        $this->vincular([['TEXTO X', $a], ['servicio b', $a]])->assertSessionHas('error');

        $this->assertSame(2, $this->cuantos('Servicio B'));
        $this->assertSame(1, $this->cuantos('TEXTO X')); // todo o nada
    }

    public function test_un_servicio_nuevo_recupera_su_nombre_si_era_variante_de_otro(): void
    {
        // La siembra creó «Unidad de Quemados (UCI)» aparte de «Unidad de Quemados».
        $this->entrar();
        Equivalencia::where('clave', Estandarizador::clave('Pabellón Norte'))->delete();
        $viejo = $this->servicio('Pabellones');
        Equivalencia::create(['catalogo' => 'servicio', 'texto_crudo' => 'Pabellón Norte', 'valor' => $viejo->nombre]);

        $this->post(route('servicios.store'), ['nombre' => 'Pabellón Norte'])->assertSessionHas('success');

        $this->assertSame('Pabellón Norte', Estandarizador::estandarizar('servicio', 'PABELLON NORTE'));
        $this->assertSame('Unidad de Quemados (UCI)', Estandarizador::estandarizar('servicio', 'Unidad de Quemados (UCI)'));
    }

    public function test_renombrar_se_lleva_registros_textos_y_sala_de_indicadores(): void
    {
        $this->entrar();
        $a = $this->servicio('Nombre Viejo');
        $this->registros('Nombre Viejo', 3);
        $this->vincular([['TEXTO X', $a]]);
        $sala = IndicadorSala::first() ?? IndicadorSala::create(['nombre' => 'Sala', 'sede' => 'Cali', 'grupo' => 'uci_adulto', 'orden' => 1]);
        IndicadorServicio::create(['servicio' => 'Nombre Viejo', 'clave' => Estandarizador::clave('Nombre Viejo'), 'sala_id' => $sala->id]);

        $this->put(route('servicios.update', $a), ['nombre' => 'Nombre Nuevo'])->assertSessionHas('success');

        $this->assertSame(3, $this->cuantos('Nombre Nuevo'));
        $this->assertSame('Nombre Nuevo', Estandarizador::estandarizar('servicio', 'TEXTO X'));
        $this->assertSame($sala->id, IndicadorServicio::where('clave', 'NOMBRE NUEVO')->value('sala_id'));
    }

    public function test_no_se_elimina_un_servicio_en_uso(): void
    {
        $this->entrar();
        $usado = $this->servicio('Servicio A');
        $this->registros('Servicio A');
        $libre = $this->servicio('Servicio B');

        $this->delete(route('servicios.destroy', $usado))->assertSessionHas('error');
        $this->delete(route('servicios.destroy', $libre))->assertSessionHas('success');

        $this->assertModelExists($usado);
        $this->assertModelMissing($libre);
        $this->assertNull(Estandarizador::estandarizar('servicio', 'Servicio B'));
    }

    public function test_la_sugerencia_no_confunde_numeros_ni_sedes(): void
    {
        $nombres = ['Consulta Externa', 'Consulta Externa Anestesiología', 'UCI 3', 'UCI 4', 'Observacion Hombres CARTAGO', 'Cirugía Hombres'];

        $this->assertSame('Consulta Externa Anestesiología', TextosServicio::sugerir('C. EXT ANESTESIOLOGIA', $nombres));
        $this->assertSame('UCI 3', TextosServicio::sugerir('UCI3 PISO', $nombres));
        $this->assertNull(TextosServicio::sugerir('UCI 7', $nombres));
        $this->assertSame('Observacion Hombres CARTAGO', TextosServicio::sugerir('CARTAGO OBSERV HOMBRES', $nombres));
        $this->assertNull(TextosServicio::sugerir('LAVANDERIA', $nombres));
    }

    public function test_la_pantalla_muestra_las_tres_pestanas_y_equivalencias_lleva_a_ella(): void
    {
        $this->entrar();
        $this->servicio('Consulta Externa Anestesiología');
        $this->registros('C. EXT ANESTESIOLOGIA', 5);

        $this->get(route('servicios.index', ['vista' => 'textos', 'estado' => 'sin']))->assertOk()
            ->assertSee('C. EXT ANESTESIOLOGIA')->assertSee('¿Es Consulta Externa Anestesiología?');
        $this->get(route('servicios.index', ['vista' => 'grupos']))->assertOk()->assertSee('Agregar grupo')
            ->assertSee('Agregar servicios a UCI ADULTO')->assertSee('id="modalGrupo"', false);
        $this->get(route('servicios.index'))->assertOk()->assertDontSee('id="modalGrupo"', false);
        $this->get(route('servicios.index', ['q' => 'anestesi']))->assertOk()->assertSee('Vincular texto');

        $this->get(route('equivalencias.index', ['catalogo' => 'servicio', 'q' => 'x']))
            ->assertRedirect(route('servicios.index', ['vista' => 'textos', 'q' => 'x']));
    }

    public function test_un_usuario_basico_no_vincula(): void
    {
        $this->entrar(admin: false);
        $a = Servicio::first();

        $this->vincular([['TEXTO X', $a]])->assertForbidden();
        $this->post(route('servicios.textos.aplicar'))->assertForbidden();
    }
}
