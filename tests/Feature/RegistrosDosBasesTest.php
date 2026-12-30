<?php

namespace Tests\Feature;

use App\Models\EpidemiologiaRegistro;
use App\Models\IntervencionProa;
use App\Models\Notificacion;
use App\Models\Paciente;
use App\Models\Procedimiento;
use App\Models\Servicio;
use App\Models\User;
use App\Support\Estandarizador;
use App\Support\ProaCursos;
use App\Support\TextosServicio;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ConDosBases;
use Tests\TestCase;

/** Qué se ve y qué se borra cuando un paciente tiene una sola base o las dos. */
class RegistrosDosBasesTest extends TestCase
{
    use ConDosBases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBases();
    }

    /** La lista de pacientes de un servicio. */
    private function abrir(array $filtros = [])
    {
        return $this->get(route('registros.index', $filtros + ['servicio' => 'SALA PRUEBA A']))->assertOk();
    }

    /** Un paciente abierto en un servicio; si no se dice cuál, el primero. */
    private function ficha(array $filtros = [])
    {
        return $this->abrir($filtros + ['paciente' => Paciente::min('id')]);
    }

    public function test_con_proa_sola_aparece_y_al_llegar_micro_su_bloque_queda_arriba(): void
    {
        $this->importar(proa: $this->proa());
        $this->get(route('registros.index'))->assertOk()->assertSee('SALA PRUEBA A');
        $this->ficha()->assertSee('ANA PRUEBA UNO')->assertSee('Solo PROA')->assertSee('MEROPENEM')
            ->assertSee('Sin muestras de microbiología en esta hospitalización')->assertDontSee('Escherichia coli');

        $this->importar($this->micro());
        $this->ficha()->assertDontSee('Solo PROA')
            ->assertSeeInOrder(['>EPIDEMIOLOGÍA</strong>', 'Escherichia coli', '>PROA</strong>', 'MEROPENEM', 'Microbiología de esta hospitalización'], false);
    }

    public function test_con_microbiologia_sola_se_ve_sin_proa(): void
    {
        $this->importar($this->micro());
        $this->ficha()->assertSee('Escherichia coli')->assertSee('Solo epidemiología')->assertDontSee('Solo PROA');
    }

    public function test_si_se_tomo_en_otro_servicio_se_ve_con_su_servicio(): void
    {
        $this->importar($this->micro(['servicio' => 'SALA PRUEBA B']), $this->proa());

        $this->ficha()->assertSee('Escherichia coli')->assertSee('La muestra se tomó en otro servicio');
        $this->ficha(['servicio' => 'SALA PRUEBA B'])->assertSee('Escherichia coli')->assertSee('MEROPENEM');
    }

    public function test_las_muestras_de_otra_epoca_solo_se_mencionan(): void
    {
        $this->importar($this->micro(['servicio' => 'SALA PRUEBA B', 'fecha' => '10/02/2024']), $this->proa());

        $this->ficha()->assertSee('Sus muestras de microbiología son de otra fecha')->assertSee('SALA PRUEBA B')
            ->assertDontSee('Escherichia coli');
    }

    public function test_una_muestra_vieja_del_mismo_servicio_no_tapa_la_de_ahora(): void
    {
        $this->importar($this->micro(['fecha' => '10/02/2024', 'germen' => 'Klebsiella pneumoniae'],
            ['servicio' => 'SALA PRUEBA B', 'reporte' => 'R2']), $this->proa());

        $this->ficha()->assertSeeInOrder(['Escherichia coli', 'Klebsiella pneumoniae', 'De otra fecha', '>PROA</strong>'], false);
        // Donde solo está la muestra de ahora no hay nada que aclarar.
        $this->ficha(['servicio' => 'SALA PRUEBA B'])->assertSee('Escherichia coli')->assertDontSee('De otra fecha');
    }

    public function test_el_mismo_germen_de_otra_epoca_va_en_otro_formulario(): void
    {
        $this->importar($this->micro(['fecha' => '10/02/2024', 'reporte' => 'VIEJA'], ['servicio' => 'SALA PRUEBA B', 'reporte' => 'NUEVA']), $this->proa());

        $html = $this->ficha()->assertSee('VIEJA')->assertSee('NUEVA')->assertSee('<b>2</b>&nbsp;microorganismos', false)->getContent();
        foreach (EpidemiologiaRegistro::pluck('id') as $id) {
            $this->assertSame(1, preg_match_all('/name="id"\s+value="' . $id . '"/', $html), "formulario de {$id}");
        }
    }

    public function test_en_un_caso_agrupado_la_muestra_de_otro_servicio_va_en_otro_formulario(): void
    {
        $this->importar($this->micro(['fecha' => '10/02/2024', 'reporte' => 'VIEJA'], ['servicio' => 'SALA PRUEBA B', 'reporte' => 'NUEVA']), $this->proa());
        $this->postJson(route('epidemiologia.casos.agrupar'), ['muestra_ids' => EpidemiologiaRegistro::pluck('id')->all()])->assertOk();

        $this->assertSame(2, substr_count($this->ficha()->getContent(), 'class="microorganismo-info-form"'));
    }

    public function test_los_filtros_de_fecha_no_cambian_a_que_hospitalizacion_es_una_muestra(): void
    {
        $this->importar($this->micro(['fecha' => '05/08/2025', 'reporte' => 'H1']), $this->proa(
            ['ingreso' => '2025-07-25 08:00:00', 'fecha' => '2025-07-31 08:00:00'], ['ingreso' => '2025-08-20 08:00:00', 'fecha' => '2025-08-22 08:00:00']));
        $this->ficha(['anio' => 2025, 'mes' => 8])->assertSee('H1')->assertDontSee('De otra fecha');

        // Con el filtro no puede haber más muestras que sin él.
        $this->vaciarTodo();
        $this->importar($this->micro(['fecha' => '30/08/2025', 'reporte' => 'AQUI'], ['fecha' => '01/08/2025', 'servicio' => 'SALA PRUEBA B', 'reporte' => 'ALLA']),
            $this->proa(['fecha' => '2025-08-29 08:00:00'], ['fecha' => '2025-09-02 08:00:00']));
        foreach ([[], ['mes' => 8], ['mes' => 9]] as $filtros) {
            $this->assertSame(['AQUI'], $this->ficha($filtros)->viewData('pacientes')->first()['seguimientos']->pluck('n_reporte')->all());
        }
    }

    public function test_se_encuentra_al_paciente_como_venga_escrito_su_documento(): void
    {
        foreach ([true, false] as $proaPrimero) {
            $this->vaciarTodo();
            $proaPrimero ? $this->importar(proa: $this->proa()) : null;
            $this->importar($this->micro(['doc' => '01.000.001']));
            $proaPrimero ? null : $this->importar(proa: $this->proa());

            foreach (['1000001', '01.000.001', '01000001'] as $documento) {
                $this->get(route('registros.index', ['search' => $documento]))->assertOk()->assertSee('SALA PRUEBA A');
            }
        }
    }

    public function test_los_antibioticos_ya_guardados_quedan_con_el_nombre_de_ahora(): void
    {
        $this->importar(proa: $this->proa(['med' => 'Trimetoprin + sulfametoxazol ampolla x 80 mg/400 mg / 5ml']));
        Procedimiento::sole()->replicate(['huella'])->fill(['Fec_Sumistro' => '2025-08-02', 'Antimicrobiano' => 'TRIMETOPRIN + SULFAMETOXAZOL'])->save();
        (require database_path('migrations/2026_12_23_000002_unir_proa_con_pacientes.php'))->up();

        $this->assertSame(['TRIMETOPRIM/SULFAMETOXAZOL'], Procedimiento::distinct()->pluck('Antimicrobiano')->all());
        $this->assertCount(1, $this->ficha()->viewData('pacientes')->first()['medicamentos']);
    }

    public function test_cada_hospitalizacion_del_servicio_muestra_su_microbiologia(): void
    {
        $this->importar($this->micro(['reporte' => 'H1'], ['servicio' => 'SALA PRUEBA B', 'fecha' => '02/12/2025', 'reporte' => 'H2', 'germen' => 'Klebsiella']),
            $this->proa([], ['ingreso' => '2025-12-01 08:00:00', 'fecha' => '2025-12-03 08:00:00']));

        $this->assertSame(['H2', 'H1'], $this->ficha()->assertDontSee('De otra fecha')
            ->viewData('pacientes')->first()['seguimientos']->pluck('n_reporte')->all());
    }

    public function test_sin_fecha_de_toma_no_afirma_que_es_de_otra_fecha(): void
    {
        $this->importar($this->micro(['fecha' => ''], ['fecha' => '', 'servicio' => 'SALA PRUEBA B', 'doc' => '1000002', 'nombre' => 'LUIS', 'reporte' => 'R2']),
            $this->proa([], ['doc' => '1000002', 'historia' => '9000002', 'nombre' => 'LUIS']));

        foreach (Paciente::pluck('id') as $id) {
            $this->ficha(['paciente' => $id])->assertDontSee('De otra fecha')->assertDontSee('son de otra fecha');
        }
        $this->ficha(['paciente' => Paciente::where('nombre', 'LUIS')->value('id')])->assertSee('sin relacionar');
    }

    public function test_el_filtro_no_se_confunde_con_un_paciente_sin_servicio(): void
    {
        $this->importar(proa: $this->proa([], ['sala' => '', 'fecha' => '2025-08-04 08:00:00']));

        $this->get(route('registros.index', ['search' => '1000001', 'anio' => 2024]))->assertOk()->assertDontSee('Paciente sin servicio');
        $this->get(route('registros.index') . '?tipo=')->assertOk()->assertSee('SALA PRUEBA A');
    }

    public function test_sin_fecha_de_ingreso_no_afirma_que_las_muestras_son_de_otra_fecha(): void
    {
        $this->importar($this->micro(['servicio' => 'SALA PRUEBA B']), $this->proa(['ingreso' => '']));

        $this->ficha()->assertSee('Tiene muestras de microbiología sin relacionar')->assertSee('SALA PRUEBA B')
            ->assertDontSee('son de otra fecha')->assertDontSee('Solo PROA');
    }

    public function test_una_muestra_sin_servicio_tambien_cuenta(): void
    {
        $this->importar($this->micro(['servicio' => '', 'fecha' => '10/02/2024']), $this->proa());

        $this->ficha()->assertSee('No traen el servicio donde se tomaron')->assertDontSee('Solo PROA');
    }

    public function test_una_orden_sin_sala_se_avisa_al_importar_y_al_buscarla(): void
    {
        $this->importar(proa: $this->proa(['sala' => '']))
            ->assertSessionHas('avisos_importacion', fn ($a) => count($a) === 1 && str_contains($a[0], 'no trae la sala'));

        $this->get(route('registros.index', ['search' => '1000001']))->assertSee('Paciente sin servicio')->assertSee('ANA PRUEBA UNO');
    }

    public function test_la_tarjeta_abre_la_lista_con_el_mismo_filtro(): void
    {
        $this->importar($this->micro(['doc' => '3000001', 'nombre' => 'SOLO MICRO']), $this->proa());

        $html = $this->get(route('registros.index', ['tipo' => 'proa', 'anio' => 2025]))->assertSee('1 paciente')->getContent();
        $this->assertStringContainsString(e(route('registros.index', ['servicio' => 'SALA PRUEBA A', 'anio' => 2025, 'tipo' => 'proa'])), $html);
    }

    public function test_filtros_y_paginas_cuentan_a_los_pacientes_de_las_dos_bases(): void
    {
        $ordenes = array_map(fn ($i) => ['doc' => (string) (2000000 + $i), 'historia' => (string) (9100000 + $i), 'nombre' => "PAC{$i}"], range(1, 25));
        $this->importar($this->micro(['doc' => '3000001', 'nombre' => 'SOLO MICRO', 'fecha' => '05/09/2025']), $this->proa(...$ordenes));

        $total = fn (array $f) => $this->abrir($f)->viewData('pacientesPaginados')->total();
        $this->assertSame(26, $total([]));
        $this->assertSame(25, $total(['tipo' => 'proa']));
        $this->assertSame(1, $total(['tipo' => 'epidemiologia']));
        $this->assertSame(25, $total(['anio' => 2025, 'mes' => 8]));
        $this->assertSame(1, $total(['anio' => 2025, 'mes' => 9]));
        $this->assertSame(0, $total(['anio' => 2024]));
        $this->assertSame(1, $total(['search' => '2000007']));
        $this->assertCount(6, $this->abrir(['pag' => 2])->viewData('pacientesPaginados'));
        // Un enlace a una página que ya no existe muestra la última, no una en blanco.
        $this->assertCount(6, $this->abrir(['pag' => 9])->viewData('pacientesPaginados'));
        $this->assertSame(26, $this->get(route('registros.index'))->viewData('tablero')->tarjetas()->first()->pacientes);
        $this->abrir(['servicio' => 'NO EXISTE'])->assertSee('No se encontró el servicio');
    }

    public function test_una_intervencion_no_toca_muestras_ajenas_y_se_copia_cuando_llega_la_suya(): void
    {
        // Las dos personas sin historia clínica: antes se confundían.
        $this->importar($this->micro(['doc' => '1000002', 'nombre' => 'LUIS DOS', 'reporte' => 'AJENA']), $this->proa(['historia' => '']));
        $orden = Procedimiento::sole();

        $this->postJson(route('intervenciones-proa.guardar'), [
            'id_deta_procedimiento' => $orden->id, 'dosis_adecuada' => 'Si', 'observacion' => 'Nota de prueba',
        ])->assertOk();

        $this->assertSame(1, EpidemiologiaRegistro::count());
        $this->assertFalse((bool) EpidemiologiaRegistro::sole()->tiene_intervencion_proa);

        $this->importar($this->micro(['reporte' => 'PROPIA']));
        $propia = EpidemiologiaRegistro::where('n_reporte', 'PROPIA')->sole();
        $this->assertTrue((bool) $propia->tiene_intervencion_proa);
        $this->assertSame('Nota de prueba', $propia->observacion);
        $this->assertFalse((bool) EpidemiologiaRegistro::where('n_reporte', 'AJENA')->sole()->tiene_intervencion_proa);
    }

    public function test_una_intervencion_se_copia_en_una_sola_muestra_y_ahi_se_corrige(): void
    {
        $guardar = fn (string $nota) => $this->postJson(route('intervenciones-proa.guardar'), [
            'id_deta_procedimiento' => Procedimiento::sole()->id, 'dosis_adecuada' => 'Si', 'observacion' => $nota,
        ])->assertOk();
        $notas = fn () => EpidemiologiaRegistro::where('tiene_intervencion_proa', true)->pluck('observacion', 'n_reporte')->all();

        $this->importar($this->micro(['fecha' => '01/08/2025']), $this->proa(['fecha' => '2025-08-10 08:00:00']));
        $guardar('Primera');
        $this->assertSame(['R1' => 'Primera'], $notas());

        // Copiada antes de que existiera la nota de qué orden es.
        EpidemiologiaRegistro::where('n_reporte', 'R1')->update(['cruce_datos' => null]);
        $guardar('Otra vez');
        $this->assertSame(['R1' => 'Otra vez'], $notas());

        $this->importar($this->micro(['fecha' => '10/08/2025', 'reporte' => 'MAS CERCA']));
        $this->assertSame(['MAS CERCA' => 'Otra vez'], $notas());
        $this->assertNull(EpidemiologiaRegistro::where('n_reporte', 'R1')->sole()->antimicrobiano);

        $guardar('Corregida');
        $this->assertSame(['MAS CERCA' => 'Corregida'], $notas());
    }

    public function test_una_copia_sin_su_intervencion_no_se_pisa(): void
    {
        $this->importar($this->micro(), $this->proa());
        EpidemiologiaRegistro::sole()->forceFill(['tiene_intervencion_proa' => true, 'antimicrobiano' => 'OTRO', 'observacion' => 'Unica copia'])->save();
        $notas = fn () => EpidemiologiaRegistro::orderBy('n_reporte')->pluck('observacion')->all();
        $guardar = fn () => $this->postJson(route('intervenciones-proa.guardar'), [
            'id_deta_procedimiento' => Procedimiento::orderBy('id')->first()->id, 'observacion' => 'Nueva',
        ])->assertOk();

        $this->importar($this->micro(), $this->proa([], ['fecha' => '2025-08-04 08:00:00']));
        $guardar();
        $this->assertSame(['Unica copia'], $notas());

        // La nueva va en la siguiente más cercana.
        $this->importar($this->micro(['reporte' => 'R2', 'fecha' => '09/08/2025']));
        $this->assertSame(['Unica copia', 'Nueva'], $notas());
    }

    public function test_una_copia_vieja_de_otra_fecha_se_queda_y_se_corrige_las_veces_que_sea(): void
    {
        $this->importar($this->micro(['fecha' => '10/02/2025']), $this->proa());
        $orden = Procedimiento::sole();
        IntervencionProa::create(['id_deta_procedimiento' => $orden->id, 'observacion' => 'Vieja']);
        EpidemiologiaRegistro::sole()->update(['tiene_intervencion_proa' => true, 'observacion' => 'Vieja', 'antimicrobiano' => $orden->Antimicrobiano,
            'presentacion' => $orden->Presentacion, 'fecha_suministro' => $orden->Fec_Sumistro]);

        foreach ([1, 2] as $vez) {
            $this->importar(proa: $this->proa());
            $this->assertSame($vez === 1 ? 'Vieja' : 'Corregida 1', EpidemiologiaRegistro::sole()->observacion);
            $this->postJson(route('intervenciones-proa.guardar'), ['id_deta_procedimiento' => $orden->id, 'observacion' => "Corregida {$vez}"])->assertOk();
            $this->assertSame("Corregida {$vez}", EpidemiologiaRegistro::sole()->observacion);
        }

        // Cuando llega la de su hospitalización, pasa a ella.
        $this->importar($this->micro(['reporte' => 'R2']));
        $this->assertSame([null, 'Corregida 2'], EpidemiologiaRegistro::orderBy('n_reporte')->pluck('observacion')->all());
    }

    public function test_vaciar_las_dos_bases_no_deja_pacientes_sin_datos(): void
    {
        foreach ([['epidemiologia.vaciar', 'proa.vaciar'], ['proa.vaciar', 'epidemiologia.vaciar']] as $orden) {
            $this->importar($this->micro());
            $this->importar(proa: $this->proa([], ['doc' => '3000002', 'historia' => '9000002']));
            foreach ($orden as $ruta) {
                $this->delete(route($ruta))->assertSessionHas('success');
            }
            $this->assertSame(0, Paciente::count());
        }
    }

    public function test_eliminar_un_lote_es_solo_de_administradores_y_queda_registrado(): void
    {
        $this->importar(proa: $this->proa());
        $lote = Procedimiento::sole()->id_procedi;
        $admin = auth()->user();
        $basico = User::find(DB::table('users')->insertGetId(['name' => 'Basico', 'email' => 'basico@example.test', 'password' => 'x', 'rol' => User::ROL_BASICO]));

        $this->actingAs($basico)->get(route('procedimientos.index'))->assertOk()->assertDontSee('form-eliminar">', false);
        $this->delete(route('procedimientos.destroy', $lote))->assertForbidden();
        $this->assertSame(1, Procedimiento::count());

        $this->actingAs($admin)->get(route('procedimientos.index'))->assertSee('form-eliminar">', false);
        $this->delete(route('procedimientos.destroy', $lote))->assertSessionHas('success');
        $this->assertSame(0, Procedimiento::count());
        $this->assertStringContainsString('1 orden(es)', DB::table('actividades')->where('accion', 'eliminar')->value('descripcion'));
    }

    public function test_un_archivo_rechazado_dice_por_que_dentro_de_la_ventana(): void
    {
        $html = $this->followingRedirects()->post(route('seguimiento.importar.procesar'), ['archivo_proa' => UploadedFile::fake()->createWithContent('otro.txt', 'a|b|c')],
            ['referer' => route('procedimientos.index')])->assertOk()->getContent();

        $ventana = substr($html, strpos($html, 'id="modalImportarBases"'));
        $this->assertStringContainsString('la línea 1 trae 3 campos y se esperan 20.', $ventana);
        $this->assertStringContainsString('No se importó nada.', $ventana);
    }

    public function test_vaciar_una_base_conserva_a_los_pacientes_de_la_otra(): void
    {
        $cargar = function () {
            $this->vaciarTodo();
            $this->importar($this->micro([], ['doc' => '3000001', 'nombre' => 'SOLO MICRO', 'reporte' => 'R2']),
                $this->proa([], ['doc' => '3000002', 'nombre' => 'SOLO PROA', 'historia' => '9000002']));
            $this->assertSame(3, Paciente::count());
        };

        $cargar();
        $this->delete(route('epidemiologia.vaciar'))->assertSessionHas('success');
        $this->assertEqualsCanonicalizing(['1000001', '3000002'], Paciente::pluck('identificador_unico')->all());
        $this->assertSame([0, 2], [EpidemiologiaRegistro::count(), Procedimiento::whereNotNull('paciente_id')->count()]);

        $cargar();
        $this->delete(route('proa.vaciar'))->assertSessionHas('success');
        $this->assertEqualsCanonicalizing(['1000001', '3000001'], Paciente::pluck('identificador_unico')->all());
        $this->assertSame([2, 0], [EpidemiologiaRegistro::count(), Procedimiento::count()]);
    }

    public function test_borrar_un_lote_se_lleva_sus_intervenciones_y_sus_pacientes(): void
    {
        $this->importar(proa: $this->proa());
        $this->importar(proa: $this->proa(['fecha' => '2025-08-04 08:00:00'], ['doc' => '3000002', 'historia' => '9000002']));
        $de = Procedimiento::where('Num_Ident', '3000002')->sole();
        IntervencionProa::create(['id_deta_procedimiento' => $de->id]);

        $this->delete(route('procedimientos.destroy', $de->id_procedi))->assertSessionHas('success');

        $this->assertSame(['1000001'], Paciente::pluck('identificador_unico')->all());
        $this->assertSame([1, 0], [Procedimiento::count(), IntervencionProa::count()]);
    }

    public function test_las_ordenes_diarias_son_un_solo_curso_hasta_que_pasan_7_dias_sin_ellas(): void
    {
        $dias = ['2025-08-01', '2025-08-05', '2025-08-10', '2025-08-16', '2025-08-23'];
        $this->importar(proa: $this->proa(...array_map(fn ($d) => ['fecha' => "{$d} 08:00:00"], $dias)));

        $cursos = ProaCursos::agrupar(Procedimiento::all());
        $this->assertCount(2, $cursos);
        $this->assertSame(['2025-08-01', '2025-08-16', 4], [
            $cursos[0]['inicio']->format('Y-m-d'), $cursos[0]['ultima']->format('Y-m-d'), $cursos[0]['dosis']->count(),
        ]);
        $this->assertSame(16, ProaCursos::diaActual($cursos[0]['inicio'], $cursos[0]['ultima']));
        $this->ficha()->assertSee('última orden 16/08/2025');
    }

    public function test_una_orden_del_formato_anterior_no_parte_ni_acorta_el_curso_diario(): void
    {
        $this->importar(proa: $this->proa(...array_map(fn ($d) => ['fecha' => "2025-08-{$d} 08:00:00"], ['01', '06', '11'])));
        $modelo = Procedimiento::first();
        foreach (['2025-08-09', '2025-08-14'] as $fecha) {
            $modelo->replicate(['huella'])->fill(['Fec_Sumistro' => $fecha])->save();
        }

        $cursos = ProaCursos::agrupar(Procedimiento::all());
        $this->assertCount(1, $cursos);
        $this->assertSame('2025-08-14', $cursos[0]['ultima']->format('Y-m-d'));
    }

    public function test_el_txt_que_continua_filas_del_formato_anterior_deja_un_solo_curso(): void
    {
        $this->importar(proa: $this->proa(...array_map(fn ($d) => ['fecha' => sprintf('2025-08-%02d 08:00:00', $d)], range(9, 15))));
        $modelo = Procedimiento::first();
        foreach (['2025-08-01', '2025-08-05', '2025-08-08'] as $fecha) {
            $modelo->replicate(['huella'])->fill(['Fec_Sumistro' => $fecha])->save();
        }

        $cursos = ProaCursos::agrupar(Procedimiento::all());
        $this->assertCount(1, $cursos);
        $this->assertSame(['2025-08-01', '2025-08-15', 10], [
            $cursos[0]['inicio']->format('Y-m-d'), $cursos[0]['ultima']->format('Y-m-d'), $cursos[0]['dosis']->count(),
        ]);
    }

    public function test_si_dos_cursos_se_juntan_se_ven_las_dos_intervenciones(): void
    {
        $this->importar(proa: $this->proa(['fecha' => '2025-08-01 08:00:00'], ['fecha' => '2025-08-12 08:00:00']));
        foreach (Procedimiento::all() as $i => $orden) {
            IntervencionProa::create(['id_deta_procedimiento' => $orden->id, 'observacion' => "Nota {$i}"]);
        }
        $this->ficha()->assertSee('Nota 0')->assertSee('Nota 1')->assertDontSee('Otra intervención');

        $this->importar(proa: $this->proa(['fecha' => '2025-08-06 08:00:00']));
        $this->ficha()->assertSee('Nota 0')->assertSee('Nota 1')->assertSee('Otra intervención · orden del 12/08/2025');
        $this->assertCount(1, ProaCursos::agrupar(Procedimiento::all()));
    }

    public function test_una_sala_que_solo_trae_proa_se_puede_vincular_al_catalogo(): void
    {
        $this->importar(proa: $this->proa());
        $this->assertArrayHasKey('SALA PRUEBA A', Estandarizador::pendientes(Estandarizador::SERVICIO));

        $servicio = Servicio::create(['nombre' => 'Servicio de Prueba']);
        TextosServicio::reconocerNombres($servicio);
        TextosServicio::vincular('SALA PRUEBA A', $servicio);

        $this->assertSame(['Servicio de Prueba', 'SALA PRUEBA A'], [Procedimiento::sole()->Servicio, Procedimiento::sole()->Nom_Sala]);
        $this->assertSame(1, TextosServicio::registrosDe($servicio));
        $this->deleteJson(route('servicios.destroy', $servicio), [], ['X-Requested-With' => 'XMLHttpRequest'])->assertStatus(422);
        $this->abrir(['servicio' => 'Servicio de Prueba'])->assertSee('ANA PRUEBA UNO');
    }

    public function test_la_notificacion_lleva_al_servicio_aunque_solo_tenga_proa(): void
    {
        $this->importar(proa: $this->proa());
        $this->assertStringContainsString('servicio=SALA', Notificacion::urlRegistroPaciente('1000001'));
        // Escrito distinto que en la ficha, debe encontrarlo igual.
        $this->assertSame(Notificacion::urlRegistroPaciente('1000001'), Notificacion::urlRegistroPaciente('01000001'));
        $this->assertSame(0, DB::table('notificaciones')->count());

        // Una orden que no es antimicrobiana no lo muestra en ese servicio.
        Procedimiento::sole()->replicate(['huella'])->fill(['Servicio' => 'SALA PRUEBA B', 'Fec_Sumistro' => '2025-08-20', 'es_antimicrobiano' => false])->save();
        $this->assertStringContainsString('PRUEBA%20A', str_replace('+', '%20', Notificacion::urlRegistroPaciente('1000001')));
    }
}
