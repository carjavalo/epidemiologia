<?php

namespace Tests\Feature;

use App\Models\CasoMicroorganismo;
use App\Models\EpidemiologiaRegistro;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\ConTablasDeProa;
use Tests\TestCase;

/**
 * Agrupar y guardar un caso no puede borrar lo que ya se había diligenciado en
 * otra de sus muestras ni los datos del paciente en sus otros microorganismos.
 */
class CasoMicroorganismoTest extends TestCase
{
    use ConTablasDeProa;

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
                $t->string('n_reporte')->nullable();
                $t->string('ubicacion')->nullable();
                $t->date('fecha_toma_muestra')->nullable();
                $t->string('microorganismo')->nullable();
                $t->integer('dias_entre_qx_e_infeccion')->nullable();
                foreach (CasoMicroorganismo::CAMPOS_COMPLEMENTARIOS as $campo) {
                    $t->string($campo)->nullable();
                }
                $t->boolean('registrado')->default(false);
                $t->boolean('tiene_intervencion_proa')->default(false);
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
            $this->crearTablasDeProa();
            DB::table('pacientes')->insert(['id' => 7, 'identificador_unico' => '1000007', 'nombre' => 'PACIENTE PRUEBA']);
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

    // ── Copiar los datos del paciente a los otros microorganismos ───────

    private function copiar(EpidemiologiaRegistro $desde, array $datos, array $extra = [])
    {
        return $this->postJson(route('epidemiologia.paciente.copiar'), $extra + ['id' => $desde->id, 'datos' => $datos]);
    }

    private function entrarComoOperador(): void
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Operador', 'email' => uniqid() . '@example.test', 'password' => 'x', 'rol' => 'usuario',
        ]);
        $this->actingAs(User::find($id));
    }

    public function test_copia_los_datos_del_paciente_a_todos_sus_microorganismos(): void
    {
        $primero = $this->muestra('2026-10-01');
        $klebsiella = $this->muestra('2026-10-02', ['microorganismo' => 'E COLI', 'fecha_dx_infeccion' => '2026-09-20']);
        $otroServicio = $this->muestra('2026-10-03', ['microorganismo' => 'CANDIDA', 'ubicacion' => 'UCI 2', 'sitio' => '10. Sangre']);
        $otroPaciente = $this->muestra('2026-10-03', ['paciente_id' => 8, 'microorganismo' => 'E COLI']);

        $datos = [
            'pais_origen' => 'Colombia', 'departamento' => 'VALLE DEL CAUCA', 'municipio' => 'CALI', 'tipo_id' => 'CC',
            'diagnostico_ingreso' => 'A419 - SEPSIS', 'asegurador' => 'EPS', 'peso' => '70.50', 'fecha_ingreso_hosp' => '2026-09-10',
        ];
        $this->copiar($primero, $datos)->assertOk()
            ->assertJson(['success' => true, 'copiados' => ['E COLI', 'CANDIDA'], 'bloqueados' => []])
            ->assertJsonPath("filas.{$klebsiella->id}.peso", '70.5')
            ->assertJsonMissingPath("filas.{$otroPaciente->id}");

        foreach ([$primero, $klebsiella, $otroServicio] as $m) {
            $m = $m->fresh();
            $this->assertSame(['Colombia', 'CALI', 'A419 - SEPSIS', 'EPS'], [$m->pais_origen, $m->municipio, $m->diagnostico_ingreso, $m->asegurador]);
            $this->assertSame('2026-09-10', $m->fecha_ingreso_hosp->format('Y-m-d'));
            $this->assertFalse($m->registrado, 'Copiar no da por diligenciado el microorganismo.');
        }
        $this->assertSame(10, (int) $klebsiella->fresh()->dias_estancia_previos_infeccion);
        $this->assertSame('10. Sangre', $otroServicio->fresh()->sitio);
        $this->assertNull($otroPaciente->fresh()->asegurador);
        $this->assertDatabaseHas('actividades', ['accion' => 'copiar', 'referencia_id' => $primero->id]);

        // Repetirlo no cambia nada ni deja otra actividad.
        $this->copiar($primero, $datos)->assertOk()->assertJson(['copiados' => []]);
        $this->assertSame(1, DB::table('actividades')->where('accion', 'copiar')->count());
    }

    public function test_un_dato_distinto_no_se_reemplaza_sin_preguntar(): void
    {
        $desde = $this->muestra('2026-10-01');
        $otro = $this->muestra('2026-03-01', [
            'microorganismo' => 'E COLI', 'fecha_ingreso_hosp' => '2026-02-20', 'asegurador' => 'eps', 'pais_origen' => 'Colombia',
            'departamento' => 'CAUCA', 'municipio' => 'POPAYÁN', 'ubicacion' => 'UCI 2',
        ]);
        $datos = ['fecha_ingreso_hosp' => '2026-09-10', 'peso' => '70', 'asegurador' => 'EPS',
                  'pais_origen' => 'Colombia', 'departamento' => 'VALLE DEL CAUCA', 'municipio' => ''];

        $this->copiar($desde, $datos)->assertOk()->assertExactJson(['success' => false, 'decidir' => true, 'conflictos' => [
            ['microorganismo' => 'E COLI', 'servicio' => 'UCI 2', 'campo' => 'Departamento', 'tiene' => 'CAUCA', 'nuevo' => 'VALLE DEL CAUCA'],
            ['microorganismo' => 'E COLI', 'servicio' => 'UCI 2', 'campo' => 'Municipio', 'tiene' => 'POPAYÁN', 'nuevo' => null],
            ['microorganismo' => 'E COLI', 'servicio' => 'UCI 2', 'campo' => 'Fecha de ingreso', 'tiene' => '20/02/2026', 'nuevo' => '10/09/2026'],
        ]]);
        $this->assertNull($otro->fresh()->peso, 'Mientras no se decida no se escribe nada.');
        $this->assertNull($desde->fresh()->peso);

        // Llenar solo los vacíos.
        $this->copiar($desde, $datos, ['modo' => 'vacios'])->assertOk()->assertJson(['copiados' => ['E COLI']]);
        $m = $otro->fresh();
        $this->assertSame(['70', 'CAUCA', 'POPAYÁN', '2026-02-20', 'eps'],
            [$m->peso, $m->departamento, $m->municipio, $m->fecha_ingreso_hosp->format('Y-m-d'), $m->asegurador]);

        // Reemplazar: el municipio no se queda con el departamento anterior.
        // La pantalla se entera de que quedó vacío y no vuelve a guardar el viejo.
        $this->copiar($desde, $datos, ['modo' => 'reemplazar'])->assertOk()
            ->assertJsonPath("filas.{$otro->id}.departamento", 'VALLE DEL CAUCA')
            ->assertJsonPath("filas.{$otro->id}.municipio", null);
        $m = $otro->fresh();
        $this->assertSame(['VALLE DEL CAUCA', null, '2026-09-10'], [$m->departamento, $m->municipio, $m->fecha_ingreso_hosp->format('Y-m-d')]);
    }

    public function test_reemplazar_la_procedencia_no_borra_lo_que_el_origen_no_trae(): void
    {
        $procedencia = fn ($m) => array_values($m->fresh()->only(['pais_origen', 'departamento', 'municipio']));
        $guardado = ['pais_origen' => 'Colombia', 'departamento' => 'CAUCA', 'municipio' => 'POPAYÁN'];
        $casos = [
            // El origen no trae país (así llega de Servinte): el del otro se conserva.
            [['departamento' => 'VALLE DEL CAUCA', 'municipio' => 'CALI'], ['Colombia', 'VALLE DEL CAUCA', 'CALI'], ['Departamento', 'Municipio']],
            // Un municipio sin departamento no se mezcla con el departamento del otro.
            [['municipio' => 'CALI', 'peso' => '70'], ['Colombia', 'CAUCA', 'POPAYÁN'], []],
            // Con otro país, el departamento y el municipio de antes ya no aplican.
            [['pais_origen' => 'Venezuela'], ['Venezuela', null, null], ['País de origen', 'Departamento', 'Municipio']],
        ];
        foreach ($casos as $i => [$datos, $esperado, $avisados]) {
            $desde = $this->muestra('2026-10-01', ['paciente_id' => 20 + $i]);
            $otro = $this->muestra('2026-10-02', ['paciente_id' => 20 + $i, 'microorganismo' => 'E COLI'] + $guardado);
            if ($avisados) {
                $campos = array_column($this->copiar($desde, $datos)->assertOk()->json('conflictos'), 'campo');
                $this->assertSame($avisados, $campos, 'Todo lo que se vaya a cambiar o borrar se avisa.');
            }
            $this->copiar($desde, $datos, ['modo' => 'reemplazar'])->assertOk();
            $this->assertSame($esperado, $procedencia($otro));
        }

        // Ni por una muestra vacía del mismo bloque, que después mandaría sobre la otra.
        $desde = $this->muestra('2026-10-01', ['paciente_id' => 29]);
        $llena = $this->muestra('2026-09-01', ['paciente_id' => 29, 'microorganismo' => 'E COLI', 'departamento' => 'CAUCA', 'municipio' => 'POPAYÁN']);
        $vacia = $this->muestra('2026-10-02', ['paciente_id' => 29, 'microorganismo' => 'E COLI']);
        $this->copiar($desde, ['municipio' => 'CALI'])->assertOk()
            ->assertJson(['copiados' => [], 'sin_departamento' => true])
            ->assertJsonPath("filas.{$vacia->id}.municipio", 'POPAYÁN');
        $this->assertSame([null, null, null], $procedencia($vacia));
        $this->assertSame([null, 'CAUCA', 'POPAYÁN'], $procedencia($llena));

        // El país vacío sí se llena aunque el departamento sea otro.
        $this->copiar($desde, ['pais_origen' => 'Colombia', 'departamento' => 'VALLE DEL CAUCA', 'municipio' => 'CALI'], ['modo' => 'vacios'])
            ->assertOk()->assertJson(['copiados' => ['E COLI']]);
        $this->assertSame(['Colombia', 'CAUCA', 'POPAYÁN'], $procedencia($llena));
        $this->assertSame(['Colombia', null, null], $procedencia($vacia));

        // Tampoco se junta un departamento con un municipio que estaba solo.
        $desde = $this->muestra('2026-10-01', ['paciente_id' => 30]);
        $otro = $this->muestra('2026-10-02', ['paciente_id' => 30, 'microorganismo' => 'E COLI', 'municipio' => 'POPAYÁN']);
        $this->copiar($desde, ['departamento' => 'VALLE DEL CAUCA'], ['modo' => 'vacios'])->assertOk();
        $this->assertSame([null, null, 'POPAYÁN'], $procedencia($otro));
        $this->copiar($desde, ['departamento' => 'CAUCA', 'municipio' => 'popayán'])->assertOk()->assertJson(['copiados' => ['E COLI']]);
        $this->assertSame([null, 'CAUCA', 'POPAYÁN'], $procedencia($otro));
    }

    public function test_lo_que_oculta_el_filtro_no_llega_a_la_pantalla_ni_se_guarda_en_los_demas(): void
    {
        $desde = $this->muestra('2026-12-05', ['fecha_ingreso_hosp' => '2026-12-01']);
        $oculta = $this->muestra('2026-10-02', ['microorganismo' => 'E COLI', 'fecha_ingreso_hosp' => '2026-09-28']);
        $visible = $this->muestra('2026-12-06', ['microorganismo' => 'E COLI']);

        $filas = $this->copiar($desde, ['fecha_ingreso_hosp' => '2026-12-01'], [
            'modo' => 'vacios', 'registros' => [$desde->id], 'visibles' => [$desde->id, $visible->id],
        ])->assertOk()->json('filas');
        $this->assertSame([$visible->id], array_keys($filas));
        $this->assertNull($filas[$visible->id]['fecha_ingreso_hosp']);

        // Guardar lo que quedó en pantalla no le quita la fecha a nadie.
        $this->guardarBloque([$visible->fresh()], ['sitio' => '10. Sangre', 'fecha_ingreso_hosp' => ''])->assertOk();
        $this->assertSame('2026-12-01', $desde->fresh()->fecha_ingreso_hosp->format('Y-m-d'));
        $this->assertSame('2026-09-28', $oculta->fresh()->fecha_ingreso_hosp->format('Y-m-d'));
    }

    public function test_las_muestras_de_un_mismo_bloque_no_quedan_contradictorias(): void
    {
        $desde = $this->muestra('2026-10-01');
        $conFecha = $this->muestra('2026-08-02', ['microorganismo' => 'E COLI', 'fecha_ingreso_hosp' => '2026-07-22']);
        $vacia = $this->muestra('2026-08-05', ['microorganismo' => 'e coli ']);
        $datos = ['fecha_ingreso_hosp' => '2026-09-20', 'peso' => '70'];

        // La fecha de ese microorganismo se respeta en sus dos muestras.
        $this->copiar($desde, $datos, ['modo' => 'vacios'])->assertOk()
            ->assertJsonPath("filas.{$vacia->id}.fecha_ingreso_hosp", '2026-07-22')
            ->assertJsonPath("filas.{$conFecha->id}.peso", '70');
        $this->assertNull($vacia->fresh()->fecha_ingreso_hosp);
        $this->assertSame(['70', '70'], [$vacia->fresh()->peso, $conFecha->fresh()->peso]);

        $this->copiar($desde, $datos, ['modo' => 'reemplazar'])->assertOk();
        foreach ([$conFecha, $vacia] as $m) {
            $this->assertSame('2026-09-20', $m->fresh()->fecha_ingreso_hosp->format('Y-m-d'));
        }
    }

    public function test_guardar_el_caso_despues_de_copiar_respeta_lo_que_se_decidio_conservar(): void
    {
        $desde = $this->muestra('2026-10-01');
        $otraEstancia = $this->muestra('2026-08-02', ['microorganismo' => 'E COLI', 'fecha_ingreso_hosp' => '2026-07-22']);
        $datos = ['fecha_ingreso_hosp' => '2026-09-20', 'peso' => '70'];
        $this->copiar($desde, $datos, ['modo' => 'vacios'])->assertOk();
        // Una muestra que llega después, sin datos del paciente.
        $nueva = $this->muestra('2026-10-05', ['microorganismo' => 'CANDIDA']);

        $this->guardarBloque([$desde->fresh()], ['sitio' => '10. Sangre'])->assertOk();
        $this->assertSame('2026-07-22', $otraEstancia->fresh()->fecha_ingreso_hosp->format('Y-m-d'));
        $this->assertSame(['2026-09-20', '70'], [$nueva->fresh()->fecha_ingreso_hosp?->format('Y-m-d'), $nueva->fresh()->peso]);

        // Si al guardar se cambia el dato, sí pasa a todos, como siempre.
        $this->guardarBloque([$desde->fresh()], ['fecha_ingreso_hosp' => '2026-09-21', 'peso' => '71'])->assertOk();
        foreach ([$otraEstancia, $nueva] as $m) {
            $this->assertSame(['2026-09-21', '71'], [$m->fresh()->fecha_ingreso_hosp->format('Y-m-d'), $m->fresh()->peso]);
        }
    }

    public function test_un_campo_vacio_no_borra_el_de_los_otros_microorganismos(): void
    {
        $desde = $this->muestra('2026-10-01');
        $otro = $this->muestra('2026-10-02', ['microorganismo' => 'E COLI', 'peso' => '60', 'municipio' => 'CALI']);

        $this->copiar($desde, ['peso' => '', 'municipio' => null, 'asegurador' => 'EPS'])->assertOk();
        $this->assertSame(['60', 'CALI', 'EPS'], [$otro->fresh()->peso, $otro->fresh()->municipio, $otro->fresh()->asegurador]);

        $this->copiar($desde, ['peso' => ''])->assertStatus(422)->assertJsonFragment(['success' => false]);
        $this->copiar($desde, ['peso' => 'mucho'])->assertStatus(422);
        $this->copiar($this->muestra('2026-10-01', ['paciente_id' => 99]), ['peso' => '60'])->assertStatus(422);
    }

    public function test_las_muestras_del_mismo_microorganismo_no_cuentan_como_otro(): void
    {
        $a = $this->muestra('2026-10-01', ['peso' => '60']);
        $b = $this->muestra('2026-10-02');
        $otro = $this->muestra('2026-10-03', ['microorganismo' => 'E COLI']);

        $this->copiar($b, ['peso' => '70'], ['registros' => [$b->id, $a->id]])->assertOk()->assertJson(['copiados' => ['E COLI']]);
        $this->assertSame(['70', '70', '70'], [$a->fresh()->peso, $b->fresh()->peso, $otro->fresh()->peso]);
    }

    public function test_sin_permiso_no_cambia_lo_ya_registrado_pero_si_lo_puede_copiar(): void
    {
        $registrado = $this->muestra('2026-10-01', ['registrado' => 1, 'edicion_bloqueada' => 1, 'peso' => '60', 'asegurador' => 'EPS']);
        $otroRegistrado = $this->muestra('2026-10-02', ['microorganismo' => 'CANDIDA', 'registrado' => 1, 'edicion_bloqueada' => 1]);
        $nuevo = $this->muestra('2026-10-03', ['microorganismo' => 'E COLI']);
        $this->entrarComoOperador();

        // Aunque mande otro peso, vale el guardado: ese formulario no lo puede editar.
        $this->copiar($registrado, ['peso' => '99'])->assertOk()
            ->assertJson(['copiados' => ['E COLI'], 'bloqueados' => ['CANDIDA']]);
        $this->assertSame(['60', '60', null], [$registrado->fresh()->peso, $nuevo->fresh()->peso, $otroRegistrado->fresh()->peso]);
        $this->assertSame('EPS', $nuevo->fresh()->asegurador);
    }

    public function test_un_dato_distinto_en_una_muestra_bloqueada_no_se_ofrece_reemplazar(): void
    {
        $desde = $this->muestra('2026-10-01');
        $bloqueada = $this->muestra('2026-10-02', ['microorganismo' => 'E COLI', 'registrado' => 1, 'edicion_bloqueada' => 1, 'peso' => '60']);
        $nueva = $this->muestra('2026-10-05', ['microorganismo' => 'E COLI']);
        $this->entrarComoOperador();

        foreach ([null, 'reemplazar'] as $modo) {
            $this->copiar($desde, ['peso' => '70', 'asegurador' => 'EPS'], ['modo' => $modo])->assertOk()
                ->assertJson(['success' => true, 'bloqueados' => ['E COLI']])
                ->assertJsonPath("filas.{$nueva->id}.peso", '60');
            $this->assertSame(['60', null], [$bloqueada->fresh()->peso, $nueva->fresh()->peso]);
        }
        $this->assertSame([null, 'EPS'], [$bloqueada->fresh()->asegurador, $nueva->fresh()->asegurador]);
    }

    public function test_desde_un_bloque_bloqueado_se_copia_lo_que_se_ve_en_pantalla(): void
    {
        $fijo = ['registrado' => 1, 'edicion_bloqueada' => 1];
        $vieja = $this->muestra('2026-10-01', $fijo + ['peso' => '60']);
        $reciente = $this->muestra('2026-10-09', $fijo + ['peso' => '72']);
        $otro = $this->muestra('2026-10-03', ['microorganismo' => 'CANDIDA']);
        $this->entrarComoOperador();

        $this->copiar($reciente, ['peso' => '72'], ['registros' => [$reciente->id, $vieja->id]])->assertOk()
            ->assertJson(['uso_guardado' => false]);
        $this->assertSame('72', $otro->fresh()->peso);

        // Si en pantalla dice otra cosa, vale lo guardado y se avisa.
        $this->copiar($reciente, ['peso' => '80'], ['registros' => [$reciente->id, $vieja->id]])->assertOk()
            ->assertJson(['copiados' => [], 'uso_guardado' => true]);
        $this->assertSame('72', $otro->fresh()->peso);
    }

    public function test_una_muestra_nueva_no_abre_lo_ya_registrado_del_mismo_microorganismo(): void
    {
        $registrada = $this->muestra('2026-10-01', ['registrado' => 1, 'edicion_bloqueada' => 1, 'peso' => '60']);
        $nueva = $this->muestra('2026-10-09');
        $otro = $this->muestra('2026-10-03', ['microorganismo' => 'CANDIDA']);
        $this->entrarComoOperador();

        $this->copiar($nueva, ['peso' => '70', 'asegurador' => 'EPS'], ['registros' => [$nueva->id, $registrada->id]])->assertOk()
            ->assertJson(['copiados' => ['CANDIDA'], 'uso_guardado' => true]);
        $this->assertSame(['60', '60', '60'], [$registrada->fresh()->peso, $nueva->fresh()->peso, $otro->fresh()->peso]);
        $this->assertSame('EPS', $otro->fresh()->asegurador);
    }

    public function test_un_caso_cuenta_como_un_solo_microorganismo(): void
    {
        $a = $this->muestra('2026-10-01', ['caso_id' => 5]);
        $b = $this->muestra('2026-10-02', ['caso_id' => 5, 'microorganismo' => 'KLEBSIELLA PNEUMONIAE']);
        $c = $this->muestra('2026-10-03', ['microorganismo' => ' klebsiella ']);
        $d = $this->muestra('2026-10-04');

        $this->assertSame(CasoMicroorganismo::claveBloque($a), CasoMicroorganismo::claveBloque($b));
        $this->assertNotSame(CasoMicroorganismo::claveBloque($a), CasoMicroorganismo::claveBloque($d));
        $this->assertSame(CasoMicroorganismo::claveBloque($d), CasoMicroorganismo::claveBloque($c));
    }

    public function test_si_no_se_copia_a_nadie_no_se_guarda_nada_sin_dejar_rastro(): void
    {
        $desde = $this->muestra('2026-10-01', ['peso' => '60']);
        $this->muestra('2026-10-02', ['microorganismo' => 'E COLI', 'peso' => '70']);

        $this->copiar($desde, ['peso' => '70'])->assertOk()->assertJson(['copiados' => [], 'bloqueados' => []]);
        $this->assertSame('60', $desde->fresh()->peso);
        $this->assertDatabaseMissing('actividades', ['accion' => 'copiar']);
    }
}
