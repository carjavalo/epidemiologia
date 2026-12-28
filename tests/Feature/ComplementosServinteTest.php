<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ComplementosServinte;
use App\Support\Divipola;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\ConTablasDeProa;
use Tests\TestCase;

/**
 * Pruebas del extracto de SERVINTE como proveedor de los datos
 * complementarios del paciente.
 *
 * Como en ResolucionServinteTest, se migra solo lo necesario (ver alli por
 * que no se usa RefreshDatabase). Las muestras y los casos se crean con las
 * columnas que esta logica toca y nada mas: sus migraciones reales arrastran
 * medio esquema.
 */
class ComplementosServinteTest extends TestCase
{
    use ConTablasDeProa;

    private const CORTE = '2026-10-16';

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', [
            '--path' => [
                'database/migrations/2026_05_27_000002_create_pacientes_table.php',
                'database/migrations/2026_10_22_000001_create_servintec_tables.php',
            ],
        ])->assertSuccessful();

        if (! Schema::hasTable('seguimiento_microbiologico')) {
            Schema::create('seguimiento_microbiologico', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('paciente_id')->nullable();
                $t->string('identificador_unico', 100)->nullable();
                $t->string('id_historia', 50)->nullable();
                $t->string('tipo_id', 50)->nullable();
                $t->string('sexo', 20)->nullable();
                $t->date('fecha_nacimiento')->nullable();
                $t->string('asegurador', 255)->nullable();
                $t->string('departamento', 150)->nullable();
                $t->string('municipio', 150)->nullable();
                // Los lee ProyeccionServinte::proyectarEpidemiologia() al aplicar desde la pagina.
                $t->dateTime('fecha_toma_muestra')->nullable();
                $t->string('ubicacion', 150)->nullable();
                $t->date('fecha_ingreso_hosp')->nullable();
                $t->string('diagnostico_ingreso', 255)->nullable();
                $t->timestamps();
            });

            Schema::create('casos_microorganismo', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('paciente_id')->nullable();
                $t->string('tipo_id', 50)->nullable();
                $t->string('asegurador', 255)->nullable();
                $t->string('departamento', 150)->nullable();
                $t->string('municipio', 150)->nullable();
                $t->timestamps();
            });
        }

        $this->artisan('migrate', [
            '--path' => [
                'database/migrations/2026_10_22_000004_separar_codigo_lis_de_historia_clinica.php',
                'database/migrations/2026_11_30_000001_add_complementarios_servinte_to_pacientes.php',
            ],
        ])->assertSuccessful();

        $this->crearTablasDeProa();

        foreach (['seguimiento_microbiologico', 'casos_microorganismo', 'pacientes',
                  'servintec_grupo1', 'servintec_cargas'] as $tabla) {
            DB::table($tabla)->delete();
        }

        DB::table('servintec_cargas')->insert([
            'id' => 1, 'archivo' => 'prueba.xlsx', 'estado' => 'completada',
            'corte_desde' => '2026-10-01', 'corte_hasta' => self::CORTE,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function atencion(string $episodio, string $doc, array $extra = []): void
    {
        DB::table('servintec_grupo1')->insert(array_merge([
            'carga_id'         => 1,
            'episodio'         => $episodio,
            'tipo_documento'   => 'CC',
            'numero_documento' => $doc,
            'documento_norm'   => $doc,
            'historia'         => '2883824',
            'sexo'             => 'F',
            'fecha_nacimiento' => '1980-05-01',
            'municipio_cod'    => '76001',
            'municipio_nombre' => 'CALI',
            'eapb'             => 'NUEVA EPS',
            'created_at'       => now(),
            'updated_at'       => now(),
        ], $extra));
    }

    private function paciente(string $doc, array $extra = []): int
    {
        return DB::table('pacientes')->insertGetId(array_merge([
            'nombre' => 'PACIENTE DE PRUEBA', 'identificador_unico' => $doc,
            'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    private function muestra(int $pacienteId, array $extra = []): int
    {
        return DB::table('seguimiento_microbiologico')->insertGetId(array_merge([
            'paciente_id' => $pacienteId, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    // ── catalogo ────────────────────────────────────────────────────────

    public function test_divipola_traduce_el_codigo_a_los_nombres_del_formulario(): void
    {
        $this->assertSame(
            ['departamento' => 'VALLE DEL CAUCA', 'municipio' => 'SANTIAGO DE CALI'],
            Divipola::municipio('76001')
        );
        // Un codigo de Antioquia que perdio el cero al pasar por Excel.
        $this->assertSame('ANTIOQUIA', Divipola::municipio(5001)['departamento']);
        $this->assertNull(Divipola::municipio('99999'));
        $this->assertNull(Divipola::municipio(null));
    }

    // ── paciente que ya existe ──────────────────────────────────────────

    public function test_completa_al_paciente_existente_y_a_sus_muestras(): void
    {
        $this->atencion('5000001', '1130625874');
        $id = $this->paciente('1130625874');
        $m = $this->muestra($id);

        $r = ComplementosServinte::aplicar();

        $this->assertTrue($r['ok']);
        $this->assertSame(1, $r['existentes']);
        $this->assertSame(0, $r['nuevos']);

        $p = DB::table('pacientes')->find($id);
        $this->assertSame('2883824', $p->id_historia);
        $this->assertSame('CC', $p->tipo_identificacion);
        $this->assertSame('NUEVA EPS', $p->asegurador);
        $this->assertSame('VALLE DEL CAUCA', $p->departamento);
        $this->assertSame('SANTIAGO DE CALI', $p->municipio);
        $this->assertSame(self::CORTE, substr((string) $p->servinte_corte, 0, 10));
        $this->assertNull($p->origen, 'un paciente que ya existia no cambia de origen');

        $s = DB::table('seguimiento_microbiologico')->find($m);
        $this->assertSame('2883824', $s->id_historia);
        $this->assertSame('CC', $s->tipo_id);
        $this->assertSame('NUEVA EPS', $s->asegurador);
        $this->assertSame('VALLE DEL CAUCA', $s->departamento);
        $this->assertSame('SANTIAGO DE CALI', $s->municipio);
        $this->assertSame('F', $s->sexo);
    }

    public function test_cruza_por_documento_normalizado(): void
    {
        $this->atencion('5000001', '16774150');
        $id = $this->paciente('00016.774.150');

        $r = ComplementosServinte::aplicar();

        $this->assertSame(1, $r['existentes']);
        $this->assertSame(0, $r['nuevos']);
        $this->assertSame('2883824', DB::table('pacientes')->find($id)->id_historia);
    }

    public function test_no_pisa_lo_que_digito_el_equipo_en_la_muestra(): void
    {
        $this->atencion('5000001', '1130625874');
        $id = $this->paciente('1130625874');
        $m = $this->muestra($id, [
            'asegurador' => 'SANITAS', 'tipo_id' => 'TI',
            'departamento' => 'CAUCA', 'municipio' => 'POPAYÁN',
        ]);

        ComplementosServinte::aplicar();

        $s = DB::table('seguimiento_microbiologico')->find($m);
        $this->assertSame('SANITAS', $s->asegurador);
        $this->assertSame('TI', $s->tipo_id);
        $this->assertSame('CAUCA', $s->departamento);
        $this->assertSame('POPAYÁN', $s->municipio);
    }

    public function test_corrige_el_municipio_de_servinte_que_quedo_sin_departamento(): void
    {
        // Lo que dejo la proyeccion anterior: el nombre de Servinte y sin
        // departamento, que el selector de Procedencia no reconoce.
        $this->atencion('5000001', '1130625874');
        $id = $this->paciente('1130625874');
        $viejo = $this->muestra($id, ['municipio' => 'CALI']);
        $otro = $this->muestra($id, ['municipio' => 'PALMIRA']);

        ComplementosServinte::aplicar();

        $s = DB::table('seguimiento_microbiologico')->find($viejo);
        $this->assertSame('VALLE DEL CAUCA', $s->departamento);
        $this->assertSame('SANTIAGO DE CALI', $s->municipio);

        // Un municipio distinto lo escribio una persona: no se toca.
        $s = DB::table('seguimiento_microbiologico')->find($otro);
        $this->assertNull($s->departamento);
        $this->assertSame('PALMIRA', $s->municipio);
    }

    public function test_una_historia_distinta_no_se_pisa(): void
    {
        $this->atencion('5000001', '1130625874');
        $id = $this->paciente('1130625874', ['id_historia' => '2999999']);

        $r = ComplementosServinte::aplicar();

        $this->assertSame(1, $r['conflictos_historia']);
        $this->assertSame('2999999', DB::table('pacientes')->find($id)->id_historia);
    }

    public function test_documento_con_dos_historias_no_elige_ninguna(): void
    {
        $this->atencion('5000001', '31396915', ['historia' => '2680375']);
        $this->atencion('5000002', '31396915', ['historia' => '3125330']);
        $id = $this->paciente('31396915');

        $r = ComplementosServinte::aplicar();

        $this->assertSame(1, $r['historias_ambiguas']);
        $this->assertNull(DB::table('pacientes')->find($id)->id_historia);
    }

    public function test_el_asegurador_es_el_de_la_atencion_mas_reciente(): void
    {
        $this->atencion('5000009', '1130625874', ['eapb' => 'EMSSANAR']);
        $this->atencion('5000001', '1130625874', ['eapb' => 'NUEVA EPS']);
        $id = $this->paciente('1130625874');

        ComplementosServinte::aplicar();

        $this->assertSame('EMSSANAR', DB::table('pacientes')->find($id)->asegurador);
    }

    public function test_un_extracto_mas_viejo_no_cambia_el_asegurador(): void
    {
        $this->atencion('5000001', '1130625874', ['eapb' => 'NUEVA EPS']);
        $id = $this->paciente('1130625874', [
            'asegurador' => 'SANITAS', 'servinte_corte' => '2026-12-31',
        ]);

        ComplementosServinte::aplicar();

        $this->assertSame('SANITAS', DB::table('pacientes')->find($id)->asegurador);
    }

    public function test_sexo_sin_especificar_se_completa(): void
    {
        $this->atencion('5000001', '1130625874', ['sexo' => 'M']);
        $id = $this->paciente('1130625874', ['sexo' => 'SIN ESPECIFICAR']);

        ComplementosServinte::aplicar();

        $this->assertSame('M', DB::table('pacientes')->find($id)->sexo);
    }

    // ── paciente nuevo ──────────────────────────────────────────────────

    public function test_crea_el_paciente_que_no_existe_sin_nombre(): void
    {
        $this->atencion('5000001', '1085549573', ['tipo_documento' => 'TI']);

        $r = ComplementosServinte::aplicar();

        $this->assertSame(1, $r['nuevos']);

        $p = DB::table('pacientes')->where('identificador_unico', '1085549573')->first();
        $this->assertNotNull($p);
        $this->assertNull($p->nombre);
        $this->assertSame('servinte', $p->origen);
        $this->assertSame('TI', $p->tipo_identificacion);
        $this->assertSame('2883824', $p->id_historia);
        $this->assertSame('SANTIAGO DE CALI', $p->municipio);
    }

    public function test_repetir_no_duplica_pacientes(): void
    {
        $this->atencion('5000001', '1085549573');

        ComplementosServinte::aplicar();
        $r = ComplementosServinte::aplicar();

        $this->assertSame(0, $r['nuevos']);
        $this->assertSame(0, $r['complementados']);
        $this->assertSame(1, DB::table('pacientes')->count());
    }

    public function test_la_simulacion_no_escribe_nada(): void
    {
        $this->atencion('5000001', '1130625874');
        $this->atencion('5000002', '1085549573');
        $id = $this->paciente('1130625874');
        $m = $this->muestra($id);

        $r = ComplementosServinte::aplicar(simular: true);

        $this->assertSame(1, $r['nuevos']);
        $this->assertSame(1, $r['complementados']);
        $this->assertSame(1, $r['seguimientos']);
        $this->assertSame(1, DB::table('pacientes')->count());
        $this->assertNull(DB::table('pacientes')->find($id)->asegurador);
        $this->assertNull(DB::table('seguimiento_microbiologico')->find($m)->asegurador);
    }

    public function test_sin_extracto_no_hace_nada(): void
    {
        DB::table('servintec_cargas')->delete();

        $r = ComplementosServinte::aplicar();

        $this->assertFalse($r['ok']);
        $this->assertSame(0, DB::table('pacientes')->count());
    }

    // ── herencia al importar una muestra de Epicenter ──────────────────

    public function test_la_muestra_nueva_hereda_lo_que_sabe_el_maestro(): void
    {
        $paciente = (object) [
            'id_historia' => '2883824', 'tipo_identificacion' => 'CC',
            'asegurador' => 'NUEVA EPS', 'sexo' => 'F',
            'fecha_nacimiento' => new \DateTimeImmutable('1980-05-01'),
            'departamento' => 'VALLE DEL CAUCA', 'municipio' => 'SANTIAGO DE CALI',
        ];
        $registro = (object) [];

        $payload = ComplementosServinte::heredarDelPaciente(
            ['id_historia' => null, 'sexo' => 'M', 'asegurador' => 'SANITAS'],
            $registro,
            $paciente
        );

        $this->assertSame('2883824', $payload['id_historia']);
        $this->assertSame('CC', $payload['tipo_id']);
        $this->assertSame('1980-05-01', $payload['fecha_nacimiento']);
        $this->assertSame('SANTIAGO DE CALI', $payload['municipio']);
        // Lo que trae la fila de Epicenter manda.
        $this->assertSame('M', $payload['sexo']);
        $this->assertSame('SANITAS', $payload['asegurador']);
    }

    // ── pagina: revisar y aplicar ───────────────────────────────────────

    /** Lo que necesita la pagina ademas de lo de setUp: bitacora y episodios. */
    private function prepararPagina(): void
    {
        $this->artisan('migrate', [
            '--path' => [
                'database/migrations/0001_01_01_000000_create_users_table.php',
                'database/migrations/2026_06_30_000001_create_actividades_table.php',
                'database/migrations/2026_10_22_000002_create_servintec_episodios_table.php',
                'database/migrations/2026_10_22_000003_create_servintec_resoluciones_table.php',
            ],
        ])->assertSuccessful();

        // La bitacora guarda el id del usuario con llave foranea.
        $id = DB::table('users')->insertGetId([
            'name' => 'Prueba', 'email' => 'prueba@example.test', 'password' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::find($id));
    }

    public function test_la_pagina_aplica_lo_revisado(): void
    {
        $this->prepararPagina();
        $this->atencion('5000001', '1130625874');
        $id = $this->paciente('1130625874');

        $this->post(route('seguimiento.complementos.aplicar'), ['carga_id' => 1])
            ->assertRedirect(route('seguimiento.importar'))
            ->assertSessionHas('success');

        $this->assertSame('2883824', DB::table('pacientes')->find($id)->id_historia);
        $this->assertSame(1, session('complementos_aplicados')['complementados']);
        $this->assertTrue(session('complementos_aplicados')['bitacora']);
        $this->assertSame(1, DB::table('actividades')->where('referencia_tabla', 'pacientes')->count());
    }

    public function test_la_pagina_no_aplica_si_despues_se_cargo_otro_extracto(): void
    {
        $this->prepararPagina();
        $this->atencion('5000001', '1130625874');
        $id = $this->paciente('1130625874');

        // Lo revisado fue la carga 1, pero entre tanto alguien subio la 2.
        DB::table('servintec_cargas')->insert([
            'id' => 2, 'archivo' => 'otro.xlsx', 'estado' => 'completada',
            'corte_desde' => '2026-10-01', 'corte_hasta' => self::CORTE,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->post(route('seguimiento.complementos.aplicar'), ['carga_id' => 1])
            ->assertRedirect(route('seguimiento.importar'))
            ->assertSessionHas('error');

        $this->assertNull(DB::table('pacientes')->find($id)->id_historia);
    }

    public function test_la_revision_solo_acepta_el_libro_de_excel(): void
    {
        $this->prepararPagina();

        $this->post(route('seguimiento.complementos.revisar'), [
            'archivo_complementos' => UploadedFile::fake()->createWithContent('extracto.csv', "a,b\n1,2\n"),
        ])->assertSessionHasErrors('archivo_complementos');

        $this->assertSame(1, DB::table('servintec_cargas')->count(), 'no debio cargar nada');
    }
}
