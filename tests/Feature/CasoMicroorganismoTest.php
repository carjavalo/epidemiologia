<?php

namespace Tests\Feature;

use App\Models\CasoMicroorganismo;
use App\Models\EpidemiologiaRegistro;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Agrupar y guardar un caso no puede borrar lo que ya se había diligenciado en
 * otra de sus muestras ni los datos del paciente en sus otros microorganismos.
 */
class CasoMicroorganismoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('seguimiento_microbiologico')) {
            Schema::create('seguimiento_microbiologico', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('paciente_id')->nullable();
                $t->unsignedBigInteger('caso_id')->nullable();
                $t->string('nombre')->nullable();
                $t->string('sede')->nullable();
                $t->string('ubicacion')->nullable();
                $t->date('fecha_toma_muestra')->nullable();
                $t->string('microorganismo')->nullable();
                $t->integer('dias_entre_qx_e_infeccion')->nullable();
                foreach (CasoMicroorganismo::CAMPOS_COMPLEMENTARIOS as $campo) {
                    $t->string($campo)->nullable();
                }
                $t->boolean('registrado')->default(false);
                $t->boolean('edicion_bloqueada')->default(false);
                $t->timestamps();
            });
            Schema::create('casos_microorganismo', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('paciente_id')->nullable();
                $t->string('microorganismo')->nullable();
                $t->string('microorganismo_norm')->nullable();
                $t->string('origen')->nullable();
                foreach (CasoMicroorganismo::CAMPOS_COMPLEMENTARIOS as $campo) {
                    $t->string($campo)->nullable();
                }
                $t->boolean('edicion_bloqueada')->default(false);
                $t->unsignedBigInteger('creado_por')->nullable();
                $t->timestamps();
            });
            Schema::create('plantillas_observaciones', function (Blueprint $t) {
                $t->id();
                $t->text('descripcion');
                $t->timestamps();
            });
        }

        $this->artisan('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_05_27_000002_create_pacientes_table.php',
            'database/migrations/2026_06_30_000001_create_actividades_table.php',
        ]])->assertSuccessful();

        Schema::table('users', function (Blueprint $t) {
            if (! Schema::hasColumn('users', 'rol')) {
                $t->string('rol', 30)->nullable();
            }
            if (! Schema::hasColumn('users', 'puede_editar_epidemiologia')) {
                $t->boolean('puede_editar_epidemiologia')->default(false);
            }
        });

        $id = DB::table('users')->insertGetId([
            'name' => 'Prueba', 'email' => uniqid() . '@example.test', 'password' => 'x', 'rol' => User::ROL_ADMIN,
        ]);
        $this->actingAs(User::find($id));
    }

    private function muestra(string $fecha, array $datos = []): EpidemiologiaRegistro
    {
        $id = DB::table('seguimiento_microbiologico')->insertGetId($datos + [
            'paciente_id' => 7, 'microorganismo' => 'KLEBSIELLA', 'ubicacion' => 'CIPAF', 'fecha_toma_muestra' => $fecha,
        ]);

        return EpidemiologiaRegistro::find($id);
    }

    /** Lo que envía la pantalla: los datos que muestra el bloque, con sus cambios. */
    private function guardarBloque(array $muestras, array $cambios = [])
    {
        $datos = CasoMicroorganismo::consolidar($muestras);
        unset($datos['clasificacion_texto'], $datos['egreso_fuente'], $datos['dias_estancia_previos_infeccion']);

        return $this->postJson(route('epidemiologia.guardar'), $cambios + $datos + [
            'id' => $muestras[0]->id,
            'registros' => collect($muestras)->mapWithKeys(fn ($m) => [$m->id => ['sede' => 'HUV']])->all(),
        ]);
    }

    public function test_agrupar_y_guardar_conserva_lo_diligenciado_en_la_muestra_antigua(): void
    {
        $vieja = $this->muestra('2026-10-01', [
            'registrado' => 1, 'tipo' => '1', 'clasificacion' => '3', 'clasificacion_texto' => 'Infección',
            'sitio' => '10. Sangre', 'fecha_dx_infeccion' => '2026-10-02', 'comentarios' => 'Comentario escrito antes',
        ]);
        $nueva = $this->muestra('2026-10-09');
        // Con catálogo de plantillas, el comentario anterior se sigue aceptando.
        DB::table('plantillas_observaciones')->insert(['descripcion' => 'Plantilla']);

        $this->postJson(route('epidemiologia.casos.agrupar'), ['muestra_ids' => [$nueva->id, $vieja->id]])->assertOk();

        $caso = CasoMicroorganismo::firstOrFail();
        $this->assertSame('3', $caso->clasificacion);
        $this->assertSame('Comentario escrito antes', $caso->comentarios);

        $this->guardarBloque([$nueva->fresh(), $vieja->fresh()])->assertOk();

        foreach ([$vieja->fresh(), $nueva->fresh()] as $m) {
            $this->assertSame('Infección', $m->clasificacion_texto);
            $this->assertSame('10. Sangre', $m->sitio);
            $this->assertSame('2026-10-02', $m->fecha_dx_infeccion->format('Y-m-d'));
            $this->assertSame('Comentario escrito antes', $m->comentarios);
            $this->assertTrue($m->registrado);
        }
    }

    public function test_sin_plantillas_cargadas_el_comentario_es_texto_libre(): void
    {
        $a = $this->muestra('2026-10-09');
        $texto = "Se habla con el servicio tratante.\nPendiente control de cultivo; ajustar según función renal.";

        $this->guardarBloque([$a], ['comentarios' => $texto])->assertOk();

        $this->assertSame($texto, $a->fresh()->comentarios);
    }

    public function test_un_comentario_que_no_es_plantilla_ni_estaba_en_el_caso_se_rechaza(): void
    {
        DB::table('plantillas_observaciones')->insert(['descripcion' => 'Plantilla']);
        $a = $this->muestra('2026-10-09');
        $this->muestra('2026-10-01', ['comentarios' => 'De otro caso', 'microorganismo' => 'E COLI']);

        $this->guardarBloque([$a], ['comentarios' => 'De otro caso'])->assertStatus(422);
    }

    public function test_lo_diligenciado_manda_y_no_se_mezclan_clasificaciones(): void
    {
        $nueva = $this->muestra('2026-10-09', ['sitio' => 'Importado', 'clasificacion' => '1', 'peso' => '70']);
        $vieja = $this->muestra('2026-10-01', ['registrado' => 1, 'sitio' => '10. Sangre', 'tipo' => '2', 'clasificacion' => '3']);

        $datos = CasoMicroorganismo::consolidar([$nueva, $vieja]);

        $this->assertSame(['10. Sangre', '2', '3'], [$datos['sitio'], $datos['tipo'], $datos['clasificacion']]);
        $this->assertSame('70', $datos['peso']);

        // Una contradicción no se completa con partes de la otra muestra.
        $a = $this->muestra('2026-10-09', ['registrado' => 1, 'clasificacion' => '1']);
        $datos = CasoMicroorganismo::consolidar([$a, $vieja]);
        $this->assertSame(['1', null], [$datos['clasificacion'], $datos['tipo']]);
    }

    public function test_avisa_solo_si_dos_muestras_diligenciadas_no_coinciden(): void
    {
        $a = $this->muestra('2026-10-09', ['registrado' => 1, 'sitio' => 'Orina', 'fecha_dx_infeccion' => '2026-10-09']);
        $b = $this->muestra('2026-10-01', ['registrado' => 1, 'sitio' => 'Sangre', 'fecha_dx_infeccion' => '2026-10-02', 'peso' => '70']);
        $c = $this->muestra('2026-10-01', ['sitio' => 'Importado']);

        $this->assertSame([
            'Sitio' => ['Orina', 'Sangre'],
            'Fecha de diagnóstico de la infección' => ['09/10/2026', '02/10/2026'],
        ], CasoMicroorganismo::diferencias([$a, $b, $c]));
        $this->assertSame([], CasoMicroorganismo::diferencias([$a, $c]));
    }

    public function test_guardar_otro_microorganismo_vacio_no_borra_los_datos_del_paciente(): void
    {
        $otro = $this->muestra('2026-10-01', [
            'microorganismo' => 'E COLI', 'registrado' => 1, 'peso' => '70', 'asegurador' => 'EPS', 'municipio' => 'Cali',
        ]);
        $nuevo = $this->muestra('2026-10-09');

        $this->guardarBloque([$nuevo], ['asegurador' => 'EPS nueva'])->assertOk();
        $this->assertSame(['70', 'Cali', 'EPS nueva'], [$otro->fresh()->peso, $otro->fresh()->municipio, $otro->fresh()->asegurador]);

        // Si el dato estaba y se borra a propósito, sí se borra en todos.
        $this->guardarBloque([$nuevo->fresh()], ['asegurador' => null])->assertOk();
        $this->assertNull($otro->fresh()->asegurador);
        $this->assertSame('70', $otro->fresh()->peso);
    }
}
