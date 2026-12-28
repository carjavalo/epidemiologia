<?php

namespace Tests\Feature;

use App\Models\CasoMicroorganismo;
use App\Models\EpidemiologiaRegistro;
use App\Models\Paciente;
use App\Models\Procedimiento;
use App\Support\MaestroPacientes;
use App\Support\ComplementosServinte;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\ConDosBases;
use Tests\TestCase;

/**
 * La base única de pacientes: cualquiera de los dos archivos puede llegar
 * primero, o solo, y el resultado es el mismo.
 */
class CruceDosBasesTest extends TestCase
{
    use ConDosBases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBases();
    }

    public function test_proa_sola_crea_al_paciente_con_cada_dato_en_su_sitio(): void
    {
        $this->importar(proa: $this->proa(['nombre' => 'ÁNGELA', 'ap1' => 'NÚÑEZ']))
            ->assertSessionHas('success')->assertSessionHasNoErrors();

        $p = Paciente::sole();
        $this->assertSame(['ÁNGELA NÚÑEZ UNO', '1000001', 'CC', '9000001', 'F', '1980-01-01', 'EPS PRUEBA', 'proa'], [
            $p->nombre, $p->identificador_unico, $p->tipo_identificacion, (string) $p->id_historia, $p->sexo,
            $p->fecha_nacimiento->format('Y-m-d'), $p->asegurador, $p->origen,
        ]);

        $d = Procedimiento::sole();
        $this->assertSame($p->id, $d->paciente_id);
        $this->assertSame(['MEROPENEM', '1 GRAMOS', 'Venoso', 'Cada 8 horas', 'por 24 HORAS', 'A419', 'SEPSIS', 'J01X', 'SALA PRUEBA A'], [
            $d->Antimicrobiano, $d->Cantidad, $d->Via_Aplicacion, $d->Tiem_Horas, $d->Dias_Antibioticos,
            $d->CIE10, $d->Diagnostico, $d->Cod_Medicamento, $d->Nom_Sala,
        ]);
        $this->assertSame('2025-08-03', $d->Fec_Sumistro->format('Y-m-d'));
        $this->assertNull($d->Cod_Episodio);
        $this->assertSame(0, EpidemiologiaRegistro::count());
    }

    public function test_el_resultado_es_el_mismo_en_cualquier_orden(): void
    {
        $micro = fn () => $this->micro([], ['doc' => '1000002', 'nombre' => 'LUIS DOS', 'reporte' => 'R2'],
            ['reporte' => 'R3', 'fecha' => '10/02/2024']);
        $proa = fn () => $this->proa([], ['doc' => '1000003', 'nombre' => 'EVA', 'historia' => '9000003'],
            ['fecha' => '2025-08-04 08:00:00', 'eps' => 'EPS NUEVA']);

        $this->importar($micro());
        $this->importar(proa: $proa());
        $microPrimero = $this->foto();

        $this->vaciarTodo();
        $this->importar(proa: $proa());
        $this->importar($micro());
        $this->assertEquals($microPrimero, $this->foto());

        $this->vaciarTodo();
        $this->importar($micro(), $proa())->assertSessionHas('resultado_cruce', fn ($c) => $c['relacionadas'] === 1 && $c['pacientes'] === 1);
        $this->assertEquals($microPrimero, $this->foto());
        $this->assertSame(3, Paciente::count());
    }

    /**
     * La muestra del 15/08 cabe en las dos hospitalizaciones (la primera terminó
     * el 03/08) y es de la segunda, llegue cuando llegue su archivo.
     */
    public function test_en_un_reingreso_la_muestra_termina_en_su_hospitalizacion_en_cualquier_orden(): void
    {
        $primera = fn () => $this->importar(proa: $this->proa(['ingreso' => '2025-07-20 08:00:00', 'eps' => 'EPS A']));
        $segunda = fn () => $this->importar(proa: $this->proa(['ingreso' => '2025-08-15 08:00:00', 'fecha' => '2025-08-16 08:00:00', 'eps' => 'EPS B']));
        $micro = fn () => $this->importar($this->micro(['fecha' => '15/08/2025']));

        $fotos = [];
        foreach ([[$primera, $segunda, $micro], [$primera, $micro, $segunda], [$segunda, $primera, $micro],
            [$segunda, $micro, $primera], [$micro, $primera, $segunda], [$micro, $segunda, $primera]] as $orden) {
            $this->vaciarTodo();
            array_map(fn ($paso) => $paso(), $orden);
            $m = EpidemiologiaRegistro::sole();
            $this->assertSame(['2025-08-15', 'EPS B'], [$m->fecha_ingreso_hosp->format('Y-m-d'), $m->asegurador]);
            $fotos[] = $this->foto();
        }

        foreach ($fotos as $foto) {
            $this->assertEquals($fotos[0], $foto);
        }
    }

    public function test_el_cruce_corrige_lo_suyo_pero_no_lo_que_escribio_una_persona(): void
    {
        $this->importar($this->micro(['fecha' => '15/08/2025'], ['fecha' => '15/08/2025', 'reporte' => 'R2', 'germen' => 'Klebsiella']),
            $this->proa(['ingreso' => '2025-07-20 08:00:00', 'eps' => 'EPS A']));
        [$una, $digitada] = EpidemiologiaRegistro::orderBy('n_reporte')->get();
        $una->update(['fecha_dx_infeccion' => '2025-08-18', 'dias_estancia_previos_infeccion' => 29]);
        $digitada->update(['fecha_ingreso_hosp' => '2025-08-10', 'asegurador' => 'EPS DIGITADA']);

        $this->importar(proa: $this->proa(['ingreso' => '2025-08-15 08:00:00', 'fecha' => '2025-08-16 08:00:00', 'eps' => 'EPS B']));

        $datos = fn ($m) => [$m->fecha_ingreso_hosp->format('Y-m-d'), $m->asegurador, $m->dias_estancia_previos_infeccion];
        $this->assertSame(['2025-08-15', 'EPS B', 3], $datos($una->refresh()));
        $this->assertSame(['2025-08-10', 'EPS DIGITADA', null], $datos($digitada->refresh()));
    }

    /** Lo que manda el formulario al pulsar «Registrar» sin cambiar nada de lo que muestra. */
    private function registrar(EpidemiologiaRegistro $m, array $campos = [], array $bloque = []): void
    {
        $registros = collect([$m, ...$bloque])->mapWithKeys(fn ($f) => [$f->id => ['n_reporte' => $f->n_reporte]])->all();

        $this->postJson(route('epidemiologia.guardar'), $campos + [
            'id' => $m->id, 'registros' => $registros, 'asegurador' => $m->asegurador,
            'fecha_ingreso_hosp' => $m->fecha_ingreso_hosp?->format('Y-m-d'), 'comentarios' => 'Nota', 'fecha_dx_infeccion' => '2025-08-18',
        ])->assertOk();
    }

    private function muestra(string $reporte): EpidemiologiaRegistro
    {
        return EpidemiologiaRegistro::where('n_reporte', $reporte)->sole();
    }

    private function datosDe(string $reporte): array
    {
        $m = $this->muestra($reporte);

        return [$m->fecha_ingreso_hosp?->format('Y-m-d'), $m->asegurador, $m->dias_estancia_previos_infeccion];
    }

    public function test_registrar_un_bloque_no_lleva_su_ingreso_a_muestras_de_otra_hospitalizacion(): void
    {
        $this->importar($this->micro(['reporte' => 'VIEJA', 'fecha' => '10/02/2024', 'germen' => 'Klebsiella'], ['reporte' => 'NUEVA', 'fecha' => '15/08/2025']),
            $this->proa(['ingreso' => '2025-08-15 08:00:00', 'fecha' => '2025-08-16 08:00:00', 'eps' => 'EPS B']));

        $this->registrar($this->muestra('NUEVA'));
        $this->assertSame(['2025-08-15', 'EPS B', 3], $this->datosDe('NUEVA'));
        $this->assertSame([null, null, null], $this->datosDe('VIEJA'));

        $this->importar(proa: $this->proa(['ingreso' => '2024-02-08 08:00:00', 'fecha' => '2024-02-09 08:00:00', 'eps' => 'EPS 2024']));
        $this->assertSame(['2024-02-08', 'EPS 2024'], array_slice($this->datosDe('VIEJA'), 0, 2));
    }

    public function test_un_bloque_con_dos_hospitalizaciones_conserva_el_ingreso_de_cada_una(): void
    {
        $this->importar($this->micro(['reporte' => 'UNA', 'fecha' => '21/07/2025'], ['reporte' => 'DOS', 'fecha' => '15/08/2025']),
            $this->proa(['ingreso' => '2025-07-20 08:00:00', 'eps' => 'EPS A', 'fecha' => '2025-07-22 08:00:00'],
                ['ingreso' => '2025-08-15 08:00:00', 'fecha' => '2025-08-16 08:00:00', 'eps' => 'EPS B']));

        $this->registrar($this->muestra('DOS'), bloque: [$this->muestra('UNA')]);
        $this->assertSame(['2025-07-20', 'EPS A', 29], $this->datosDe('UNA'));
        $this->assertSame(['2025-08-15', 'EPS B', 3], $this->datosDe('DOS'));
        $this->assertSame('Nota', $this->muestra('UNA')->comentarios);
        $this->assertSame([], CasoMicroorganismo::diferencias(EpidemiologiaRegistro::all()));

        // Lo que sí cambia la persona es de la hospitalización de la muestra
        // principal: no va encima de lo que ya tiene la otra, esté o no en el bloque.
        foreach ([[], [$this->muestra('UNA')]] as $n => $bloque) {
            $this->registrar($this->muestra('DOS'), ['asegurador' => "DIGITADA {$n}", 'fecha_ingreso_hosp' => "2025-08-1{$n}"], $bloque);
            $this->assertSame(['2025-07-20', 'EPS A', 29], $this->datosDe('UNA'));
            $this->assertSame(["2025-08-1{$n}", "DIGITADA {$n}", 8 - $n], $this->datosDe('DOS'));
        }

        // Borrarlo tampoco lo borra en la otra.
        $this->registrar($this->muestra('DOS'), ['asegurador' => null, 'fecha_ingreso_hosp' => null], [$this->muestra('UNA')]);
        $this->assertSame(['2025-07-20', 'EPS A', 29], $this->datosDe('UNA'));
        $this->assertSame([null, null, null], $this->datosDe('DOS'));
    }

    public function test_corregir_el_ingreso_llega_a_las_muestras_de_la_misma_hospitalizacion(): void
    {
        $this->importar($this->micro(['reporte' => 'UNA'], ['reporte' => 'DOS', 'fecha' => '04/08/2025'], ['reporte' => 'TRES', 'germen' => 'Klebsiella']), $this->proa());

        $this->registrar($this->muestra('DOS'), ['fecha_ingreso_hosp' => '2025-07-31'], [$this->muestra('UNA')]);
        foreach (['UNA', 'DOS', 'TRES'] as $r) {
            $this->assertSame('2025-07-31', $this->datosDe($r)[0], $r);
        }
    }

    /** El formulario muestra lo digitado en una muestra vieja, y la nueva ya trae lo del cruce. */
    public function test_registrar_sin_cambios_no_pone_en_la_nueva_lo_digitado_en_la_vieja(): void
    {
        $this->importar($this->micro(['reporte' => 'FEB', 'fecha' => '10/02/2025']));
        $this->registrar($this->muestra('FEB'), ['asegurador' => 'EPS FEB', 'fecha_ingreso_hosp' => '2025-02-08']);
        $this->importar($this->micro(['reporte' => 'AGO', 'fecha' => '15/08/2025']),
            $this->proa(['ingreso' => '2025-08-15 08:00:00', 'fecha' => '2025-08-16 08:00:00', 'eps' => 'EPS B']));

        $this->registrar($this->muestra('AGO'), ['asegurador' => 'EPS FEB', 'fecha_ingreso_hosp' => '2025-02-08'], [$this->muestra('FEB')]);
        $this->assertSame(['2025-08-15', 'EPS B', 3], $this->datosDe('AGO'));
        $this->assertSame(['2025-02-08', 'EPS FEB'], array_slice($this->datosDe('FEB'), 0, 2));
    }

    public function test_borrar_un_dato_digitado_deja_que_el_cruce_lo_complete(): void
    {
        $this->importar($this->micro());
        $this->registrar($this->muestra('R1'), ['asegurador' => 'EPS DIGITADA', 'fecha_ingreso_hosp' => '2025-01-02']);
        $this->importar(proa: $this->proa(['eps' => 'EPS A']));
        $this->assertSame(['2025-01-02', 'EPS DIGITADA'], array_slice($this->datosDe('R1'), 0, 2));

        $nada = ['asegurador' => null, 'fecha_ingreso_hosp' => null];
        $this->registrar($this->muestra('R1'), $nada);
        $this->assertSame(Procedimiento::sole()->F_Ingreso->format('Y-m-d'), $this->datosDe('R1')[0]);
        $this->assertSame('EPS A', $this->datosDe('R1')[1]);

        // Lo que puso el cruce sí se puede dejar vacío.
        $this->registrar($this->muestra('R1'), $nada);
        $this->assertSame([null, null], array_slice($this->datosDe('R1'), 0, 2));
    }

    public function test_copiar_a_otro_microorganismo_respeta_cada_hospitalizacion_del_bloque(): void
    {
        $this->importar($this->micro(['reporte' => 'UNA', 'fecha' => '21/07/2025'], ['reporte' => 'DOS', 'fecha' => '15/08/2025'],
            ['reporte' => 'OTRO', 'germen' => 'Klebsiella', 'fecha' => '16/08/2025']),
            $this->proa(['ingreso' => '2025-07-20 08:00:00', 'eps' => 'EPS A', 'fecha' => '2025-07-22 08:00:00'],
                ['ingreso' => '2025-08-15 08:00:00', 'fecha' => '2025-08-16 08:00:00', 'eps' => 'EPS B']));

        $this->postJson(route('epidemiologia.paciente.copiar'), ['id' => $this->muestra('DOS')->id,
            'registros' => [$this->muestra('UNA')->id, $this->muestra('DOS')->id], 'modo' => 'vacios',
            'datos' => ['peso' => 70, 'asegurador' => 'EPS B', 'fecha_ingreso_hosp' => '2025-08-15']])->assertOk()->assertJson(['success' => true]);
        $this->assertSame(['2025-07-20', 'EPS A'], array_slice($this->datosDe('UNA'), 0, 2));
        $this->assertEquals(70, $this->muestra('OTRO')->peso);
    }

    public function test_corregir_la_fecha_de_toma_repite_el_cruce(): void
    {
        $this->importar($this->micro(['fecha' => '15/08/2025']), $this->proa(['ingreso' => '2025-07-20 08:00:00', 'eps' => 'EPS A', 'fecha' => '2025-07-22 08:00:00'],
            ['ingreso' => '2025-08-15 08:00:00', 'fecha' => '2025-08-16 08:00:00', 'eps' => 'EPS B']));
        $orden = Procedimiento::where('Nom_Eps', 'EPS B')->sole();
        $this->postJson(route('intervenciones-proa.guardar'), ['id_deta_procedimiento' => $orden->id, 'mortalidad' => 'Si'])->assertOk();

        $m = $this->muestra('R1');
        foreach ([['2025-07-21', '2025-07-20', 'EPS A', 2, false], ['2024-01-05', null, null, null, false], ['2025-08-15', '2025-08-15', 'EPS B', -24, true]] as [$toma, $ingreso, $eps, $dias, $conIntervencion]) {
            $this->registrar($m->refresh(), ['fecha_dx_infeccion' => '2025-07-22', 'registros' => [$m->id => ['fecha_toma_muestra' => $toma]]]);
            $this->assertSame([$ingreso, $eps, $dias], $this->datosDe('R1'), $toma);
            $this->assertSame($conIntervencion, (bool) $this->muestra('R1')->mortalidad, $toma);
        }
    }

    public function test_lo_que_una_persona_borra_no_vuelve_con_el_mismo_archivo(): void
    {
        $this->importar($this->micro(['fecha' => '15/08/2025']), $this->proa(['ingreso' => '2025-07-20 08:00:00', 'eps' => 'EPS A']));
        $this->registrar($this->muestra('R1'), ['asegurador' => null, 'fecha_ingreso_hosp' => null]);

        $this->importar(proa: $this->proa(['ingreso' => '2025-07-20 08:00:00', 'eps' => 'EPS A']));
        $this->assertSame([null, null, null], $this->datosDe('R1'));

        // Un dato distinto sí se pone: es el de la hospitalización correcta.
        $this->importar(proa: $this->proa(['ingreso' => '2025-08-15 08:00:00', 'fecha' => '2025-08-16 08:00:00', 'eps' => 'EPS B']));
        $this->assertSame(['2025-08-15', 'EPS B', 3], $this->datosDe('R1'));
    }

    /** La intervención de la primera hospitalización no se queda en la muestra de la segunda. */
    public function test_la_intervencion_copiada_sigue_a_su_hospitalizacion_en_cualquier_orden(): void
    {
        $pasos = [
            'A' => function () {
                $this->importar(proa: $this->proa(['ingreso' => '2025-07-20 08:00:00', 'eps' => 'EPS A']));
                $orden = Procedimiento::where('Nom_Eps', 'EPS A')->sole();
                $this->postJson(route('intervenciones-proa.guardar'), ['id_deta_procedimiento' => $orden->id, 'mortalidad' => 'Si', 'observacion' => 'De A'])->assertOk();
            },
            'B' => fn () => $this->importar(proa: $this->proa(['ingreso' => '2025-08-15 08:00:00', 'fecha' => '2025-08-16 08:00:00', 'eps' => 'EPS B'])),
            'M' => fn () => $this->importar($this->micro(['fecha' => '15/08/2025', 'reporte' => 'DE B'])),
            'N' => fn () => $this->importar($this->micro(['fecha' => '22/07/2025', 'reporte' => 'DE A'])),
        ];

        foreach (['ABMN', 'AMBN', 'AMNB', 'MANB', 'MNAB', 'BMNA', 'NAMB', 'MBAN'] as $orden) {
            $this->vaciarTodo();
            array_map(fn ($p) => $pasos[$p](), str_split($orden));

            $de = fn ($r) => [(bool) $this->muestra($r)->tiene_intervencion_proa, (bool) $this->muestra($r)->mortalidad, $this->muestra($r)->observacion, $this->muestra($r)->antimicrobiano];
            $this->assertSame([true, true, 'De A', 'MEROPENEM'], $de('DE A'), $orden);
            $this->assertSame([false, false, null, null], $de('DE B'), $orden);
        }
    }

    public function test_borrar_un_lote_deshace_todo_lo_que_puso(): void
    {
        $sinNota = fn () => array_map(fn ($filas) => array_map(fn ($f) => array_diff_key($f, ['observacion' => 1]), $filas), $this->foto());
        $this->importar($this->micro(['fecha' => '15/08/2025']));
        $antes = $sinNota();

        foreach (['lote', 'vaciar'] as $como) {
            $this->importar(proa: $this->proa(['ingreso' => '2025-08-15 08:00:00', 'fecha' => '2025-08-16 08:00:00', 'eps' => 'EPS MALA']));
            $orden = Procedimiento::sole();
            $this->postJson(route('intervenciones-proa.guardar'), ['id_deta_procedimiento' => $orden->id, 'mortalidad' => 'Si'])->assertOk();
            $this->assertTrue((bool) $this->muestra('R1')->mortalidad);

            $this->delete($como === 'lote' ? route('procedimientos.destroy', $orden->id_procedi) : route('proa.vaciar'))->assertSessionHas('success');
            $despues = $sinNota();
            // La historia y el tipo de documento sí son del paciente y se quedan.
            foreach (['id_historia', 'tipo_identificacion', 'tipo_id'] as $campo) {
                foreach (['pacientes', 'seguimiento_microbiologico'] as $t) {
                    unset($antes[$t][0][$campo], $despues[$t][0][$campo]);
                }
            }
            $this->assertEquals($antes, $despues, $como);
        }

        $this->importar(proa: $this->proa(['ingreso' => '2025-08-01 08:00:00', 'eps' => 'EPS BUENA']));
        $this->assertSame('EPS BUENA', Paciente::sole()->asegurador);
        $this->assertSame(['2025-08-01', 'EPS BUENA', null], $this->datosDe('R1'));
    }

    public function test_al_borrar_el_lote_equivocado_vuelve_la_eps_del_que_queda(): void
    {
        $this->importar(proa: $this->proa(['eps' => 'EPS BUENA']));
        $this->importar(proa: $this->proa(['eps' => 'EPS MALA', 'fecha' => '2025-08-20 08:00:00']));

        $this->delete(route('procedimientos.destroy', Procedimiento::where('Nom_Eps', 'EPS MALA')->sole()->id_procedi));
        $this->assertSame(['EPS BUENA', '2025-08-03'], [Paciente::sole()->asegurador, Paciente::sole()->proa_corte->format('Y-m-d')]);
    }

    public function test_la_eps_de_servinte_en_una_muestra_de_otra_fecha_no_depende_del_orden(): void
    {
        $eps = [];
        foreach ([['micro', 'proa'], ['proa', 'micro'], ['ambos']] as $orden) {
            $this->vaciarTodo();
            DB::table('pacientes')->insert(['nombre' => 'ANA PRUEBA UNO', 'identificador_unico' => '1000001',
                'asegurador' => 'EPS SERVINTE', 'servinte_corte' => '2025-07-31', 'origen' => 'servinte']);
            foreach ($orden as $paso) {
                $this->importar($paso !== 'proa' ? $this->micro(['fecha' => '10/02/2024']) : null, $paso !== 'micro' ? $this->proa() : null);
            }
            $eps[] = EpidemiologiaRegistro::sole()->asegurador;
        }

        $this->assertSame([null, null, null], $eps);
    }

    public function test_con_datos_complementarios_la_eps_es_la_misma_en_cualquier_orden(): void
    {
        $pasos = [
            'M' => fn () => $this->importar($this->micro()),
            'P' => fn () => $this->importar(proa: $this->proa()),
            'S' => function () {
                DB::table('servintec_cargas')->insertOrIgnore(['id' => 1, 'archivo' => 'x.xlsx', 'estado' => 'completada',
                    'corte_desde' => '2025-07-01', 'corte_hasta' => '2025-07-31']);
                DB::table('servintec_grupo1')->insertOrIgnore(['id' => 1, 'carga_id' => 1, 'episodio' => 'E1', 'tipo_documento' => 'CC',
                    'numero_documento' => '1000001', 'documento_norm' => '1000001', 'historia' => '9000001', 'eapb' => 'EPS SERVINTE']);
                ComplementosServinte::aplicar();
            },
        ];

        foreach (['MPS', 'MSP', 'PMS', 'PSM', 'SMP', 'SPM'] as $orden) {
            $this->vaciarTodo();
            array_map(fn ($p) => $pasos[$p](), str_split($orden));
            $this->assertSame(['EPS PRUEBA', 'EPS PRUEBA'], [Paciente::sole()->asegurador, EpidemiologiaRegistro::sole()->asegurador], $orden);
        }
    }

    public function test_el_registro_manual_reconoce_la_muestra_aunque_el_documento_venga_distinto(): void
    {
        $this->importar(proa: $this->proa());
        $this->importar($this->micro(['doc' => '01000001']));

        foreach (['01000001', '1000001'] as $documento) {
            $this->post(route('registro-manual.store'), [
                'identificador_unico' => $documento, 'nombre' => 'ANA PRUEBA UNO', 'tipo_identificacion' => 'CC', 'sexo' => 'F',
                'sede' => 'HOSPITAL UNIVERSITARIO DEL VALLE', 'ubicacion' => 'UCI 2', 'fecha_toma_muestra' => '2025-08-02', 'tipo_muestra' => 'Sangre',
                'n_reporte' => 'R1', 'microorganismo' => EpidemiologiaRegistro::sole()->microorganismo,
            ])->assertSessionHasErrors('microorganismo', null, 'manual');
        }
        $this->assertSame(1, EpidemiologiaRegistro::count());
    }

    public function test_la_eps_de_servinte_no_le_gana_a_la_de_la_hospitalizacion(): void
    {
        $eps = [];
        foreach ([['micro', 'proa'], ['proa', 'micro'], ['ambos']] as $orden) {
            $this->vaciarTodo();
            DB::table('pacientes')->insert(['nombre' => 'ANA PRUEBA UNO', 'identificador_unico' => '1000001',
                'asegurador' => 'EPS SERVINTE', 'servinte_corte' => '2025-07-31', 'origen' => 'servinte']);
            foreach ($orden as $paso) {
                $this->importar($paso !== 'proa' ? $this->micro() : null, $paso !== 'micro' ? $this->proa() : null);
            }
            $eps[] = EpidemiologiaRegistro::sole()->asegurador;
        }

        $this->assertSame(['EPS PRUEBA', 'EPS PRUEBA', 'EPS PRUEBA'], $eps);
    }

    public function test_sin_proa_la_muestra_recibe_la_eps_que_dio_servinte(): void
    {
        DB::table('pacientes')->insert(['nombre' => 'ANA PRUEBA UNO', 'identificador_unico' => '1000001', 'asegurador' => 'EPS SERVINTE']);
        $this->importar($this->micro());

        $this->assertSame('EPS SERVINTE', EpidemiologiaRegistro::sole()->asegurador);
    }

    public function test_si_choca_con_otra_escritura_se_repite_completa(): void
    {
        $fallos = 0;
        Procedimiento::creating(function ($orden) use (&$fallos) {
            if ($orden->Num_Ident === '1000002' && $fallos++ === 0) {
                $error = new \PDOException('Deadlock found when trying to get lock');
                $error->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
                throw new QueryException('sqlite', 'insert', [], $error);
            }
        });

        $this->importar(proa: $this->proa([], ['doc' => '1000002', 'historia' => '9000002']))
            ->assertSessionHas('resultado_proa', fn ($r) => $r['procesados'] === 2 && $r['omitidas'] === 0);

        $this->assertSame([2, 2, 1], [Procedimiento::count(), Paciente::count(), DB::table('encabezados_procedimientos')->count()]);
    }

    public function test_una_fecha_futura_mal_digitada_no_congela_la_eps_ni_alarga_la_hospitalizacion(): void
    {
        $futuro = now()->addYears(2)->format('Y-m-d') . ' 08:00:00';
        $this->importar($this->micro(['fecha' => '05/12/2025']), $this->proa(['fecha' => $futuro, 'eps' => 'EPS VIEJA']));
        $this->assertSame([null, null, null], $this->datosDe('R1'));
        $this->assertSame(['EPS VIEJA', '2025-08-01'], [Paciente::sole()->asegurador, Paciente::sole()->proa_corte->format('Y-m-d')]);

        $this->importar(proa: $this->proa());
        $this->assertSame('EPS PRUEBA', Paciente::sole()->asegurador);
        $this->assertSame([null, null, null], $this->datosDe('R1'));
    }

    public function test_repetir_los_archivos_no_duplica_nada(): void
    {
        $this->importar($this->micro(), $this->proa());
        $antes = $this->foto();

        $this->importar($this->micro(), $this->proa())
            ->assertSessionHas('resultado_proa', fn ($r) => $r['repetidas'] === 1 && $r['procesados'] === 0);

        $this->assertEquals($antes, $this->foto());
        $this->assertSame(1, DB::table('encabezados_procedimientos')->count());
    }

    public function test_solo_se_relacionan_las_muestras_de_la_misma_hospitalizacion(): void
    {
        // Ingreso 01/08 y última orden 03/08: vale desde el 31/07 hasta el 02/09.
        $this->importar($this->micro(
            ['reporte' => 'antes', 'fecha' => '30/07/2025'], ['reporte' => 'primero', 'fecha' => '31/07/2025'],
            ['reporte' => 'ultimo', 'fecha' => '02/09/2025'], ['reporte' => 'despues', 'fecha' => '03/09/2025'],
        ), $this->proa());

        $ingreso = EpidemiologiaRegistro::pluck('fecha_ingreso_hosp', 'n_reporte')->map(fn ($f) => $f ? substr((string) $f, 0, 10) : null);
        $this->assertNull($ingreso['antes']);
        $this->assertSame('2025-08-01', $ingreso['primero']);
        $this->assertSame('2025-08-01', $ingreso['ultimo']);
        $this->assertNull($ingreso['despues']);

        $asegurador = EpidemiologiaRegistro::pluck('asegurador', 'n_reporte');
        $this->assertSame('EPS PRUEBA', $asegurador['primero']);
        $this->assertNull($asegurador['antes']);
    }

    public function test_reconoce_el_mismo_documento_escrito_distinto(): void
    {
        $this->importar(proa: $this->proa(['doc' => '1.000.001']));
        $this->importar($this->micro(['doc' => '01000001']));

        $this->assertSame(1, Paciente::count());
        $this->assertSame(Paciente::sole()->id, EpidemiologiaRegistro::sole()->paciente_id);
    }

    public function test_un_archivo_en_el_campo_del_otro_se_importa_como_lo_que_es(): void
    {
        $this->importar($this->micro(), $this->proa());
        $enSuCampo = $this->foto();

        // PROA primero y en el campo de microbiología; después, microbiología en el de PROA.
        $this->vaciarTodo();
        $this->importar($this->proa())->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'El archivo del campo microbiología era de PROA'));
        $this->assertSame([1, 1, 0], [Paciente::count(), Procedimiento::count(), EpidemiologiaRegistro::count()]);
        $this->importar(proa: $this->micro())->assertSessionHasNoErrors();
        $this->assertEquals($enSuCampo, $this->foto());

        $this->vaciarTodo();
        $this->importar($this->proa(), $this->micro())->assertSessionHasNoErrors();
        $this->assertEquals($enSuCampo, $this->foto());
    }

    public function test_un_archivo_que_no_es_ninguno_de_los_dos_no_guarda_nada(): void
    {
        $otro = fn (string $texto) => UploadedFile::fake()->createWithContent('otro.txt', $texto);

        $this->importar($this->micro(), $otro("hola\nmundo"))->assertSessionHasErrors('archivo_proa');
        $this->importar($otro('a|b|c'))->assertSessionHasErrors(['archivo_epidemiologia' => 'Ese archivo no es ninguno de los dos. '
            . 'Para ser el de microbiología le faltan sus columnas (documento, fecha de toma, microorganismo). '
            . 'Para ser el de PROA, la línea 1 trae 3 campos y se esperan 20.']);
        $this->importar($otro(''))->assertSessionHasErrors('archivo_epidemiologia');
        // Con «AM/PM» no se sabe si es 8 de marzo o 3 de agosto: no se adivina.
        $this->importar(proa: $this->proa(['fecha' => '8/3/2025 12:02:56 AM']))->assertSessionHasErrors('archivo_proa');
        $this->importar($this->proa(), $this->proa(['doc' => '1000002']))->assertSessionHasErrors('archivo_proa');
        $this->importar(proa: UploadedFile::fake()->create('servinte.xlsx', 5))->assertSessionHasErrors('archivo_proa');
        $this->importar()->assertSessionHasErrors('archivo_epidemiologia');

        $this->assertSame([0, 0, 0], [Paciente::count(), Procedimiento::count(), EpidemiologiaRegistro::count()]);
    }

    /** Abrirlo y guardarlo en Excel o el Bloc de notas le cambia la forma, no las órdenes. */
    public function test_el_txt_de_proa_guardado_otra_vez_da_las_mismas_ordenes(): void
    {
        $linea = $this->orden(['nombre' => 'ÁNGELA', 'fecha' => '2025-08-03 00:02:56']);
        $this->importar(proa: UploadedFile::fake()->createWithContent('antibiotico.txt', mb_convert_encoding($linea, 'Windows-1252', 'UTF-8')));
        $original = $this->foto();

        $variantes = [
            'tabulaciones'  => str_replace('|', "\t", $linea),
            'punto y coma'  => str_replace('|', ';', $linea),
            'comillas'      => '"' . str_replace('|', '"|"', $linea) . '"',
            'milisegundos'  => str_replace('00:02:56', '00:02:56.000', $linea),
            'ISO'           => str_replace('2025-08-03 00', '2025-08-03T00', $linea),
            'día primero'   => str_replace('2025-08-03', '03-08-2025', $linea),
            'a. m.'         => str_replace('2025-08-03 00:02:56', '3/08/2025 12:02:56 a. m.', $linea),
            'UTF-8'         => "\xEF\xBB\xBF" . $linea,
            'Unicode'       => "\xFF\xFE" . mb_convert_encoding($linea, 'UTF-16LE', 'UTF-8'),
        ];

        foreach ($variantes as $cual => $texto) {
            $archivo = fn () => UploadedFile::fake()->createWithContent('antibiotico.txt', $texto);

            // Encima del original no duplica nada…
            $this->importar(proa: $archivo())->assertSessionHasNoErrors()
                ->assertSessionHas('resultado_proa', fn ($r) => $r['procesados'] === 0 && $r['repetidas'] === 1);

            // …y solo, deja lo mismo.
            $this->vaciarTodo();
            $this->importar(proa: $archivo());
            $this->assertEquals($original, $this->foto(), $cual);
        }
    }

    public function test_una_linea_mala_se_avisa_y_las_demas_entran(): void
    {
        $this->importar(proa: $this->proa([], ['doc' => ''], ['doc' => '1000004', 'fecha' => '2025-02-31 08:00:00'],
            ['cie' => 'N390', 'dx' => 'INFECCION URINARIA']))
            ->assertSessionHas('avisos_importacion', fn ($a) => count($a) === 2)
            ->assertSessionHas('resultado_proa', fn ($r) => $r['procesados'] === 1 && $r['unidas'] === 1 && $r['omitidas'] === 2);

        $this->assertSame('SEPSIS / INFECCION URINARIA', Procedimiento::sole()->Diagnostico);
    }

    public function test_la_migracion_une_lo_que_ya_estaba_y_se_puede_repetir(): void
    {
        $id = DB::table('pacientes')->insertGetId(['nombre' => 'ANA', 'identificador_unico' => '1000001', 'id_historia' => '9000001']);
        $lote = DB::table('encabezados_procedimientos')->insertGetId(['Nom_procedimiento' => 'Viejo', 'fecha_procedimiento' => now()]);
        foreach ([['1000001', null], ['0.1000001', null], ['7777777', 9000001], [null, 9000001]] as [$doc, $hc]) {
            DB::table('deta_procedimientos')->insert(['id_procedi' => $lote, 'Num_Ident' => $doc, 'Hist_Clinica' => $hc, 'Nom_Sala' => 'SALA PRUEBA A', 'Antimicrobiano' => 'MEROPENEM']);
        }

        $migracion = require database_path('migrations/2026_12_23_000002_unir_proa_con_pacientes.php');
        $migracion->up();
        $migracion->up();

        // La historia solo se usa si la orden no trae documento.
        $this->assertSame([$id, $id, null, $id], DB::table('deta_procedimientos')->orderBy('id')->pluck('paciente_id')->all());
        $this->assertSame(4, DB::table('deta_procedimientos')->where('Servicio', 'SALA PRUEBA A')->count());

        $migracion->down();
        $this->assertFalse(Schema::hasColumn('deta_procedimientos', 'paciente_id'));
    }

    public function test_devolver_la_migracion_no_pierde_la_huella_de_las_ordenes(): void
    {
        $this->importar(proa: $this->proa());

        $migracion = require database_path('migrations/2026_12_23_000002_unir_proa_con_pacientes.php');
        $migracion->down();
        $migracion->up();
        $this->importar(proa: $this->proa());

        $this->assertSame([Paciente::sole()->id, 'J01X'], [Procedimiento::sole()->paciente_id, Procedimiento::sole()->Cod_Medicamento]);
    }

    public function test_el_comando_crea_los_pacientes_del_formato_anterior_solo_si_se_aplica(): void
    {
        $lote = DB::table('encabezados_procedimientos')->insertGetId(['Nom_procedimiento' => 'Viejo', 'fecha_procedimiento' => now()]);
        foreach (['2024-01-01' => 'EPS VIEJA', '2025-01-01' => 'EPS ACTUAL'] as $fecha => $eps) {
            DB::table('deta_procedimientos')->insert(['id_procedi' => $lote, 'Num_Ident' => '1000009', 'Medico_Trata' => 'RUTH NUEVE',
                'Nom_Eps' => $eps, 'Fec_Sumistro' => $fecha, 'Antimicrobiano' => 'MEROPENEM', 'es_antimicrobiano' => true]);
        }

        $this->artisan('proa:crear-pacientes')->assertSuccessful();
        $this->assertSame(0, Paciente::count());

        $this->artisan('proa:crear-pacientes', ['--aplicar' => true])->assertSuccessful();
        $p = Paciente::sole();
        $this->assertSame(['RUTH NUEVE', 'EPS ACTUAL', 'proa'], [$p->nombre, $p->asegurador, $p->origen]);
        $this->assertSame(2, Procedimiento::where('paciente_id', $p->id)->count());
        $this->assertSame(0, MaestroPacientes::vincularDosis());
    }

    public function test_el_comando_cruza_lo_que_ya_estaba_cargado(): void
    {
        $this->importar($this->micro(), $this->proa());
        // Como quedó lo que se cargó antes de que existiera el cruce.
        EpidemiologiaRegistro::query()->update(['fecha_ingreso_hosp' => null, 'asegurador' => null, 'cruce_datos' => null]);

        $this->artisan('proa:crear-pacientes')->assertSuccessful();
        $this->assertNull(EpidemiologiaRegistro::sole()->fecha_ingreso_hosp);

        $this->artisan('proa:crear-pacientes', ['--aplicar' => true])->assertSuccessful();
        $m = EpidemiologiaRegistro::sole();
        $this->assertSame(['2025-08-01', 'EPS PRUEBA'], [$m->fecha_ingreso_hosp->format('Y-m-d'), $m->asegurador]);
    }
}
