<?php

namespace Tests\Feature;

use App\Models\Notificacion;
use App\Models\Paciente;
use App\Models\Servicio;
use App\Models\ServicioGrupo;
use App\Support\TableroRegistros;
use Tests\Concerns\ConDosBases;
use Tests\TestCase;

/** Encontrar a un paciente en Registros: búsqueda, grupos, filtros y ficha. */
class BuscadorRegistrosTest extends TestCase
{
    use ConDosBases;

    private ServicioGrupo $uci;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBases();
        $this->travelTo('2025-08-10 09:00:00');

        $this->importar(
            $this->micro(
                ['nombre' => 'MUÑOZ CAICEDO ROSA', 'doc' => '8310001', 'reporte' => 'R1', 'servicio' => 'UCI PRUEBA', 'fecha' => '02/08/2025'],
                ['nombre' => 'MUÑOZ CAICEDO ROSA', 'doc' => '8310001', 'reporte' => 'R2', 'servicio' => 'SALA PRUEBA B', 'fecha' => '08/08/2025', 'germen' => 'Klebsiella pneumoniae'],
                ['nombre' => 'GARCÍA MOSQUERA LUIS', 'doc' => 'RN8360647', 'reporte' => 'R3', 'servicio' => 'SALA PRUEBA B', 'fecha' => '01/07/2024'],
                ['nombre' => 'PALACIOS HURTADO INÉS', 'doc' => '0044120', 'reporte' => 'R4', 'servicio' => 'SALA PRUEBA B', 'fecha' => '05/08/2025'],
            ),
            $this->proa(
                ['sala' => 'UCI PRUEBA', 'doc' => '8310001', 'nombre' => 'ROSA', 'ap1' => 'MUÑOZ', 'ap2' => 'CAICEDO', 'historia' => '9000001'],
                ['sala' => 'UCI PRUEBA', 'doc' => '5550002', 'nombre' => 'LUCÍA', 'ap1' => 'OCAMPO', 'ap2' => 'VIVAS', 'historia' => '9000002', 'fecha' => '2025-08-09 08:00:00'],
            )
        );

        $this->uci = ServicioGrupo::create(['nombre' => 'GRUPO UCI', 'color' => '#FFF2CC', 'orden' => 1]);
        ServicioGrupo::create(['nombre' => 'GRUPO VACÍO', 'color' => '#93C47D', 'orden' => 2]);
        Servicio::forceCreate(['nombre' => 'UCI PRUEBA', 'grupo_id' => $this->uci->id]);
    }

    private function ver(array $filtros = [])
    {
        return $this->get(route('registros.index', $filtros))->assertOk();
    }

    private function tablero(array $filtros = []): TableroRegistros
    {
        return $this->ver($filtros)->viewData('tablero');
    }

    /** Documentos de los pacientes que se ven, en orden. */
    private function docs(array $filtros): array
    {
        return array_map(fn ($p) => $p['doc'], $this->ver($filtros + ['ver' => 'pacientes'])->viewData('pacientesPaginados')->items());
    }

    private function id(string $doc): int
    {
        return Paciente::where('identificador_unico', $doc)->value('id');
    }

    public function test_se_encuentra_por_nombre_documento_servicio_germen_y_antibiotico(): void
    {
        foreach ([
            'munoz'            => ['8310001'],   // sin eñe ni tilde
            'rosa MUÑOZ'       => ['8310001'],   // en otro orden
            '8310'             => ['8310001'],
            '8360647'          => ['RN8360647'], // sin las letras del documento
            '44120'            => ['0044120'],   // sin los ceros
            '0044120'          => ['0044120'],
            '0647'             => ['RN8360647'], // un cero en la mitad
            '9000002'          => ['5550002'],   // la historia que solo trae PROA
            'CC8310001'        => ['8310001'],   // como se copia de otros programas
            "8'310.001"        => ['8310001'],
            'mosquera rn83'    => ['RN8360647'],
            'klebsiella'       => ['8310001'],
            'caicedo klebsi'   => ['8310001'],
            'palasios'         => ['0044120'],   // suena igual
            'caisedo rosa'     => ['8310001'],
            'mosqera'          => ['RN8360647'], // le falta una letra
        ] as $texto => $esperado) {
            $this->assertSame($esperado, $this->docs(['search' => $texto]), "Al buscar «{$texto}»");
        }

        $this->assertEqualsCanonicalizing(['8310001', '5550002'], $this->docs(['search' => 'meropenem']));
        $this->assertEqualsCanonicalizing(['8310001', '5550002'], $this->docs(['search' => 'uci prueba']));
        $this->assertSame([], $this->docs(['search' => 'xqzwvk']));
        $this->ver(['search' => 'mosqera'])->assertSee('Nada aparece como «mosqera»');
        $this->ver(['search' => 'xqzwvk'])->assertSee('Ningún paciente coincide con «xqzwvk»');
    }

    public function test_un_grupo_muestra_solo_sus_servicios(): void
    {
        $this->assertEqualsCanonicalizing(['UCI PRUEBA', 'SALA PRUEBA B'], $this->tablero()->tarjetas()->pluck('servicio')->all());
        $this->assertSame(['UCI PRUEBA'], $this->tablero(['grupo' => $this->uci->id])->tarjetas()->pluck('servicio')->all());
        $this->assertSame(['SALA PRUEBA B'], $this->tablero(['grupo' => 'sin'])->tarjetas()->pluck('servicio')->all());
        $this->assertEqualsCanonicalizing(['8310001', '5550002'], $this->docs(['grupo' => $this->uci->id]));

        // Con un servicio abierto, su grupo queda señalado.
        $activos = array_filter($this->tablero(['servicio' => 'UCI PRUEBA'])->opcionesGrupo(), fn ($g) => $g['activo']);
        $this->assertSame(['GRUPO UCI'], array_values(array_column($activos, 'etiqueta')));
    }

    public function test_buscar_dentro_de_un_grupo_y_si_no_esta_decir_donde_esta(): void
    {
        $this->assertSame(['8310001'], $this->docs(['grupo' => $this->uci->id, 'search' => 'muñoz']));

        $r = $this->ver(['grupo' => $this->uci->id, 'search' => 'palacios'])
            ->assertSee('Nadie coincide en GRUPO UCI')->assertSee('PALACIOS')->assertSee('SALA PRUEBA B');
        $this->assertTrue($r->viewData('tablero')->fuera);
    }

    public function test_cada_numero_es_lo_que_aparece_al_pulsarlo(): void
    {
        // Rosa queda completa en un servicio y pendiente en el otro.
        \App\Models\EpidemiologiaRegistro::where('n_reporte', 'R2')->update(['registrado' => true]);
        foreach (\App\Models\Procedimiento::where('Num_Ident', '8310001')->pluck('id') as $orden) {
            \DB::table('intervenciones_proa')->insert(['id_deta_procedimiento' => $orden]);
        }

        $abrir = function (string $url): TableroRegistros {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $filtros);

            return $this->tablero($filtros);
        };

        foreach ([[], ['search' => 'uci'], ['search' => 'muñoz'], ['anio' => 2025], ['mes' => 8, 'estado' => 'pendientes'],
            ['search' => 'grupo xqzwvk'], ['estado' => 'completos'], ['search' => 'muñoz', 'estado' => 'completos'],
            ['grupo' => $this->uci->id], ['servicio' => 'SALA PRUEBA B'], ['tipo' => 'epidemiologia'], ['dias' => 7]] as $filtros) {
            $t = $this->tablero($filtros);
            $numeros = [
                ...array_filter($t->opcionesGrupo(), fn ($o) => ! $o['activo']),
                ...array_filter($t->opcionesEstado(), fn ($o) => ! $o['activo']),
                ...$t->tarjetas()->map(fn ($s) => (array) $s)->all(),
                ...$t->hermanos(),
                ...$t->ideas(),
            ];
            $this->assertNotEmpty($numeros);
            foreach ($numeros as $n) {
                $al = $abrir($n['url']);
                $this->assertSame($n['pacientes'], $al->fuera ? 0 : $al->total(), json_encode($filtros) . ' → ' . urldecode($n['url']));
            }
        }
    }

    /** Al abrir un servicio cada paciente es un bloque, con lo mismo que dice su ficha. */
    public function test_los_pacientes_de_un_servicio_salen_en_bloques_que_dicen_lo_de_su_ficha(): void
    {
        $lee = function (string $html, string $donde): array {
            $x = new \DOMXPath(tap(new \DOMDocument(), fn ($d) => @$d->loadHTML('<?xml encoding="utf-8"?>' . $html)));
            $texto = fn (string $de) => preg_replace('/\s+/u', ' ', trim((string) $x->evaluate("string({$donde}{$de})")));

            return [$texto('/*[1]'), $texto('/*[contains(@class,"r-resumen")]'), $x->evaluate("boolean({$donde}/*[contains(@class,'r-rail-ok')])"),
                $x->evaluate("count({$donde}//*[contains(@class,'js-chip-paciente')][contains(@class,'r-chip--ok')])")];
        };

        // Dos muestras del mismo germen, otra de otro año, y una orden que no trae cuándo ingresó.
        $this->importar(
            $this->micro(
                ['nombre' => 'CUERO LOAIZA NIDIA', 'doc' => '7770003', 'reporte' => 'R5', 'servicio' => 'SALA PRUEBA B', 'fecha' => '03/08/2025'],
                ['nombre' => 'CUERO LOAIZA NIDIA', 'doc' => '7770003', 'reporte' => 'R6', 'servicio' => 'SALA PRUEBA B', 'fecha' => '04/08/2025'],
                ['nombre' => 'CUERO LOAIZA NIDIA', 'doc' => '7770003', 'reporte' => 'R7', 'servicio' => 'SALA PRUEBA B', 'fecha' => '04/03/2024', 'germen' => 'Proteus mirabilis'],
            ),
            $this->proa(['sala' => 'UCI PRUEBA', 'doc' => '7770003', 'nombre' => 'NIDIA', 'ap1' => 'CUERO', 'ap2' => 'LOAIZA', 'historia' => '9000003'])
        );
        \DB::table('deta_procedimientos')->where('Num_Ident', '7770003')->update(['F_Ingreso' => null]);
        \DB::table('diagnosticos')->insert(['codigo' => 'Z999', 'descripcion' => 'DIAGNOSTICO DE PRUEBA']);

        $vistos = 0;
        $resumenes = [];
        foreach (['UCI PRUEBA', 'SALA PRUEBA B'] as $servicio) {
            foreach ([[], ['anio' => 2025], ['anio' => 2025, 'mes' => 8], ['tipo' => 'proa']] as $filtros) {
                $lista = $this->ver(['servicio' => $servicio] + $filtros)->assertDontSee('class="microorganismo-info-form"', false);
                foreach ($lista->viewData('pacientesPaginados') as $p) {
                    $ficha = $this->get($p['url'] . '&bloque=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
                        ->assertDontSee('id="registros-resultados"', false)->assertDontSee('Z999')->getContent();
                    // Epidemiología y PROA llegan plegados: abiertos taparían a los demás pacientes.
                    $this->assertDoesNotMatchRegularExpression('/-(epi|proa)" class="collapse show/', $ficha);
                    $resumenes[] = $lee($ficha, '//*[@class="rb-ficha"]//*[@class="card patient-card"]')[1];
                    $this->assertSame($lee($ficha, '//*[@class="rb-ficha"]//*[@class="card patient-card"]'),
                        $lee($lista->getContent(), "//*[@id='paciente-{$p['id']}']/.."), "{$servicio} {$p['nombre']}");
                    $vistos++;
                }
            }
        }
        $this->assertGreaterThan(8, $vistos);
        // Los casos que hacen distinta la cabecera sí se compararon.
        $this->assertStringContainsString('Microbiología sin relacionar', implode(' ', $resumenes));
        $this->assertStringContainsString('1 microorganismo ', implode(' ', $resumenes));
        $this->assertStringContainsString('2 microorganismos', implode(' ', $resumenes));

        // Las listas de diagnósticos se piden una sola vez.
        $this->get($p['url'] . '&bloque=1&dx=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertSee('Z999');

        // Sin pedirlo la página, el mismo enlace es una página normal (abrirlo en otra pestaña).
        $this->get($p['url'] . '&bloque=1')->assertOk()->assertSee('id="registros-resultados"', false);
        // Buscando un germen dentro del servicio, el bloque dice por qué aparece.
        $html = $this->ver(['servicio' => 'SALA PRUEBA B', 'search' => 'coli'])->assertSee('<mark class="r-marca">coli</mark>', false)->getContent();
        $this->assertStringContainsString('Escherichia coli, muestra del 05/08/2025', $lee($html, "//*[@id='paciente-{$this->id('0044120')}']/..")[0]);
    }

    /** Se registra sin salir de la lista: al pasar de página no puede quedar nadie sin ver. */
    public function test_completar_pacientes_de_una_pagina_no_esconde_a_los_de_la_siguiente(): void
    {
        $this->importar($this->micro(...array_map(fn ($i) => [
            'nombre' => "PACIENTE PRUEBA {$i}", 'doc' => (string) (6600000 + $i), 'reporte' => "P{$i}",
            'servicio' => 'SALA PRUEBA C', 'fecha' => sprintf('%02d/07/2025', $i % 28 + 1),
        ], range(1, 45))));

        $ids = fn (array $filtros) => array_column($this->ver(['servicio' => 'SALA PRUEBA C'] + $filtros)->viewData('pacientesPaginados')->items(), 'id');
        $registra = fn (array $quienes) => \App\Models\EpidemiologiaRegistro::whereIn('paciente_id', $quienes)->update(['registrado' => true]);

        // Sin filtro nadie cambia de lugar.
        [$una, $dos, $tres] = [$ids([]), $ids(['pag' => 2]), $ids(['pag' => 3])];
        $registra(array_slice($una, 0, 5));
        $this->assertSame([$una, $dos, $tres], [$ids([]), $ids(['pag' => 2]), $ids(['pag' => 3])]);

        // Con el filtro, los que suben llegan en la misma página, que se vuelve a pedir al guardar.
        $filtro = ['estado' => 'pendientes'];
        $antes = $ids($filtro);
        $registra(array_slice($antes, 0, 5));
        $vistos = array_unique(array_merge($antes, $ids($filtro), $ids($filtro + ['pag' => 2]), $ids($filtro + ['pag' => 3])));
        $this->assertCount(40, $vistos);
        $this->assertCount(5, array_diff($ids($filtro), $antes));
    }

    /** La historia que solo viene en PROA se ve igual en la cabecera y adentro. */
    public function test_la_historia_que_solo_trae_proa_se_ve_igual_adentro(): void
    {
        \DB::table('pacientes')->where('identificador_unico', '5550002')->update(['id_historia' => null]);
        $this->ver(['paciente' => $this->id('5550002'), 'en' => 'UCI PRUEBA'])
            ->assertSee('HC 9000002')->assertSee('Según el archivo de PROA')->assertDontSee('Llega con el archivo de PROA');
    }

    public function test_los_filtros_se_combinan_y_se_pueden_quitar(): void
    {
        $this->assertSame(['RN8360647'], $this->docs(['anio' => 2024]));
        $this->assertSame([], $this->docs(['anio' => 2024, 'mes' => 8]));
        $this->assertEqualsCanonicalizing(['8310001', '5550002', '0044120'], $this->docs(['dias' => 7]));
        $this->assertEqualsCanonicalizing(['RN8360647', '0044120'], $this->docs(['tipo' => 'epidemiologia']));
        $this->assertSame(['5550002'], $this->docs(['estado' => 'proa', 'search' => 'ocampo']));

        $r = $this->ver(['search' => 'garcia', 'anio' => 2025])->assertSee('Quitar los filtros');
        $this->assertSame(0, $r->viewData('tablero')->total());
        parse_str((string) parse_url($r->viewData('tablero')->urlSinFiltros(), PHP_URL_QUERY), $sin);
        $this->assertSame(['search' => 'garcia'], $sin);

        // Lo que no existe se ignora, no rompe la página.
        $this->ver(['anio' => 'x', 'mes' => 40, 'estado' => 'otro', 'grupo' => 999, 'tipo' => ['a'], 'search' => ['b'], 'pag' => 'z', 'dias' => 3]);
    }

    public function test_una_muestra_registrada_cambia_el_estado_enseguida(): void
    {
        $this->assertSame([], $this->docs(['estado' => 'completos']));
        \App\Models\EpidemiologiaRegistro::where('n_reporte', 'R4')->update(['registrado' => true]);
        $this->assertSame(['0044120'], $this->docs(['estado' => 'completos']));
    }

    public function test_la_ficha_se_abre_sola_y_deja_pasar_al_siguiente(): void
    {
        $filtros = ['servicio' => 'SALA PRUEBA B'];
        $lista = $this->docs($filtros);
        $this->assertCount(3, $lista);

        $r = $this->ver($filtros + ['paciente' => $this->id($lista[0])])->assertSee('class="microorganismo-info-form"', false);
        $abierto = $r->viewData('abierto');
        $this->assertSame('SALA PRUEBA B', $abierto['servicio']);
        $this->assertNull($abierto['anterior']);
        $this->assertStringContainsString('paciente=' . $this->id($lista[1]), $abierto['siguiente']);
        $this->assertStringEndsWith('#paciente-' . $this->id($lista[0]), $abierto['volver']);

        // Está en dos servicios: la ficha dice en cuál más y lleva allá.
        $rosa = $this->ver(['paciente' => $this->id('8310001'), 'en' => 'UCI PRUEBA'])->assertSee('También en');
        $this->assertSame(['SALA PRUEBA B'], array_column($rosa->viewData('abierto')['otros'], 'servicio'));
        $rosa->assertSee('Escherichia coli');
    }

    public function test_un_enlace_con_filtros_que_ya_no_le_tocan_abre_igual_al_paciente(): void
    {
        $this->ver(['paciente' => $this->id('RN8360647'), 'servicio' => 'UCI PRUEBA', 'anio' => 2025])
            ->assertSee('MOSQUERA')->assertSee('class="microorganismo-info-form"', false);
        $this->ver(['paciente' => 999999])->assertDontSee('class="microorganismo-info-form"', false);
    }

    public function test_los_avisos_abren_al_paciente_y_los_guardados_antes_tambien(): void
    {
        $url = Notificacion::urlRegistroPaciente('8310001');
        $this->assertStringContainsString('paciente=' . $this->id('8310001'), $url);
        $this->assertStringNotContainsString('8310001', $url, 'El documento no debe ir en la dirección');
        $this->get($url)->assertOk()->assertSee('class="microorganismo-info-form"', false);

        $viejo = ['servicio' => 'SALA PRUEBA B', 'search' => '0044120'];
        $this->ver($viejo)->assertSee('class="microorganismo-info-form"', false);
        // Mientras se escribe en el buscador se ve la lista, no la ficha.
        $this->get(route('registros.index', $viejo), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertDontSee('class="microorganismo-info-form"', false);
    }

    public function test_recuerda_los_ultimos_que_abrio_cada_usuario(): void
    {
        $this->ver()->assertDontSee('Los últimos que abriste');
        $this->ver(['paciente' => $this->id('0044120'), 'en' => 'SALA PRUEBA B']);
        $this->ver()->assertSee('Los últimos que abriste')->assertSee('PALACIOS HURTADO');

        $this->actingAs(\App\Models\User::find(\DB::table('users')->insertGetId(['name' => 'Otro', 'email' => 'otro@example.test',
            'password' => 'x', 'rol' => \App\Models\User::ROL_ADMIN, 'created_at' => now(), 'updated_at' => now()])));
        $this->ver()->assertDontSee('Los últimos que abriste');
    }

    public function test_lo_escrito_no_se_interpreta_como_html(): void
    {
        $this->ver(['search' => '<script>alert(1)</script>'])->assertDontSee('<script>alert(1)</script>', false);
        $this->ver(['search' => '"><img src=x>', 'ver' => 'pacientes'])->assertDontSee('<img src=x>', false);
    }

    public function test_un_apellido_no_es_el_final_del_nombre_de_un_servicio(): void
    {
        $this->importar($this->micro(
            ['nombre' => 'RÍOS PRUEBA EVA', 'doc' => '7710001', 'reporte' => 'R7', 'servicio' => 'SALA PRUEBA B'],
            ['nombre' => 'PRUEBA OTRA LUZ', 'doc' => '7720002', 'reporte' => 'R8', 'servicio' => 'CONSULTORIOS PRUEBA'],
            ['nombre' => 'PRUEBA OTRA SOL', 'doc' => '1730003', 'reporte' => 'R9', 'servicio' => 'SALA PRUEBA 7'],
        ), $this->proa(['doc' => '5550002', 'historia' => '9000002', 'sala' => 'UCI PRUEBA']));

        $this->assertSame(['7710001'], $this->docs(['search' => 'rios']));
        $this->assertSame(['7720002'], $this->docs(['search' => 'consultorios']));
        $this->assertSame(['7720002'], $this->docs(['search' => 'nsultorio']));
        // Un número junto a un servicio es del servicio; junto a un nombre puede ser el documento.
        $this->assertSame(['1730003'], $this->docs(['search' => 'sala 7']));
        $this->assertSame([], $this->docs(['search' => 'consultorios 7']));
        $this->assertSame(['7710001'], $this->docs(['search' => 'eva 77']));

        // Igual con el servicio abierto y en el número de su grupo.
        $dentro = $this->tablero(['search' => 'rios', 'servicio' => 'CONSULTORIOS PRUEBA']);
        $this->assertTrue($dentro->fuera);
        $this->assertSame(1, $dentro->total());
    }

    public function test_palabras_cortas_numeros_y_nombres_compuestos(): void
    {
        $this->importar($this->micro(
            ['nombre' => 'PRUEBA MARÍA DEL MAR', 'doc' => '7710001', 'reporte' => 'R20', 'servicio' => 'MÉDICA PRUEBA', 'fecha' => '01/06/2025'],
            ['nombre' => 'PRUEBA MARÍA DEL CARMEN', 'doc' => '7710002', 'reporte' => 'R21', 'servicio' => 'MED. PRUEBA', 'fecha' => '09/08/2025'],
            ['nombre' => 'PRUEBA CAROLINA', 'doc' => '7710003', 'reporte' => 'R22', 'servicio' => 'SALA PRUEBA 3', 'germen' => 'COVID-19'],
            ['nombre' => 'PRUEBA ANA', 'doc' => '7910004', 'reporte' => 'R23', 'servicio' => 'ANA PRUEBA'],
            ['nombre' => 'PRUEBA LUZ', 'doc' => '7910005', 'reporte' => 'R24', 'servicio' => 'ARO PRUEBA'],
        ), $this->proa(['doc' => '5550002', 'historia' => '9000002', 'sala' => 'UCI PRUEBA']));

        // El que se llama justo así va de primero, aunque los demás sean más recientes.
        $this->assertSame('7710001', $this->docs(['search' => 'maria del mar'])[0]);
        $this->assertEqualsCanonicalizing(['7710001', '7710002'], $this->docs(['search' => 'med prueba']));
        $this->assertSame(['7710003'], $this->docs(['search' => 'covid-19']));
        // «aro» es una sala, no parte de «Carolina».
        $this->assertSame([], $this->docs(['search' => 'aro 3']));
        $this->assertSame(['7910004'], $this->docs(['search' => 'ana 79']));
    }

    public function test_el_titulo_dice_que_se_esta_viendo(): void
    {
        $titulo = fn (array $f) => $this->tablero($f)->encabezado();

        // Se busca un servicio y se entra a él: la búsqueda sigue puesta.
        $this->assertSame('2 pacientes con «uci» en UCI PRUEBA', $titulo(['search' => 'uci', 'servicio' => 'UCI PRUEBA'])['titulo']);

        $vacio = ServicioGrupo::where('nombre', 'GRUPO VACÍO')->first();
        $this->assertSame(['Ningún paciente en GRUPO VACÍO', 'Este grupo todavía no tiene servicios'],
            array_values(array_slice($titulo(['grupo' => $vacio->id]), 0, 2)));

        // Lo parecido es la bacteria, no el nombre, y la fila dice cuál.
        $this->assertSame(['Nada aparece como «klebsiela»', '1 paciente con algo parecido'],
            array_values(array_slice($titulo(['search' => 'klebsiela']), 0, 2)));
        $this->ver(['search' => 'klebsiela', 'ver' => 'pacientes'])->assertSee('Klebsiella pneumoniae');

        // Escribir solo signos no es buscar.
        foreach (['-', '*', '??'] as $signos) {
            $this->assertSame('Todos los servicios', $titulo(['search' => $signos])['titulo']);
        }
        // Un enlace con las eñes de Windows.
        $this->get('/registros?ver=pacientes&search=mu%F1oz')->assertOk()->assertSee('1 paciente con «muñoz»')->assertSee('8310001');
    }

    public function test_un_paciente_completo_en_un_servicio_y_pendiente_en_otro_no_se_pierde(): void
    {
        \App\Models\EpidemiologiaRegistro::where('n_reporte', 'R2')->update(['registrado' => true]);
        foreach (\App\Models\Procedimiento::where('Num_Ident', '8310001')->pluck('id') as $orden) {
            \DB::table('intervenciones_proa')->insert(['id_deta_procedimiento' => $orden]);
        }

        $completos = $this->tablero(['search' => 'muñoz', 'estado' => 'completos']);
        $this->assertSame(1, $completos->total());
        $this->assertSame(['SALA PRUEBA B'], $completos->tarjetas()->pluck('servicio')->all());
        $this->assertSame(['UCI PRUEBA'], $this->tablero(['search' => 'muñoz', 'estado' => 'pendientes'])->tarjetas()->pluck('servicio')->all());
        $this->ver(['servicio' => 'SALA PRUEBA B', 'estado' => 'completos'])->assertSee('(1 sin registrar)');
    }

    public function test_con_una_fecha_elegida_la_ficha_dice_que_hay_mas_muestras(): void
    {
        $this->importar($this->micro(
            ['nombre' => 'PALACIOS HURTADO INÉS', 'doc' => '0044120', 'reporte' => 'R5', 'servicio' => 'SALA PRUEBA B', 'fecha' => '03/06/2025', 'germen' => 'Serratia marcescens'],
        ), $this->proa(['doc' => '5550002', 'historia' => '9000002', 'sala' => 'UCI PRUEBA']));
        $ficha = ['paciente' => $this->id('0044120'), 'servicio' => 'SALA PRUEBA B'];

        $r = $this->ver($ficha + ['anio' => 2025, 'mes' => 8])->assertSee('Filtro de fecha: Agosto de 2025')
            ->assertSee('Hay 1 muestra de otra fecha')->assertDontSee('Serratia marcescens');
        $this->get($r->viewData('abierto')['otra_fecha']['url'])->assertOk()->assertSee('Serratia marcescens')->assertDontSee('Filtro de fecha');
        $this->ver($ficha)->assertDontSee('Filtro de fecha');
        // Si en esa fecha no tiene nada se muestra todo, así que no falta avisar.
        $this->ver($ficha + ['anio' => 2023])->assertSee('Serratia marcescens')->assertDontSee('Filtro de fecha');
    }

    public function test_lo_que_ya_se_registra_en_la_ficha_no_se_cuenta_en_otro_servicio(): void
    {
        // Le ordenaron el antibiótico en una sala y la muestra se tomó en otra: se ve en las dos.
        $this->importar(
            $this->micro(['nombre' => 'PRUEBA DOS SALAS', 'doc' => '6660001', 'reporte' => 'R6', 'servicio' => 'SALA PRUEBA B', 'fecha' => '03/08/2025']),
            $this->proa(['doc' => '6660001', 'historia' => '9000006', 'sala' => 'UCI PRUEBA'])
        );
        $abierto = $this->ver(['paciente' => $this->id('6660001'), 'en' => 'UCI PRUEBA'])->viewData('abierto');
        $this->assertSame([['SALA PRUEBA B', 0]], array_map(fn ($o) => [$o['servicio'], $o['micro']], $abierto['otros']));
    }

    public function test_enlaces_que_ya_no_llevan_a_ninguna_parte(): void
    {
        foreach ([50, 999999999999999999] as $pagina) {
            $this->assertCount(4, $this->ver(['ver' => 'pacientes', 'pag' => $pagina])->viewData('pacientesPaginados')->items());
        }
        $this->ver(['paciente' => 999999])->assertSee('Ese paciente ya no está en este enlace');
        $this->ver(['paciente' => $this->id('8310001')])->assertDontSee('Ese paciente ya no está');
    }

    public function test_solo_se_recalculan_los_que_cambiaron_y_da_lo_mismo(): void
    {
        $this->conHuellas();
        $lee = function (): array {
            $r = \App\Support\ResumenRegistros::cargar();

            return [$r->servicios, $r->pacientes];
        };
        $todo = new \ReflectionMethod(\App\Support\ResumenRegistros::class, 'calcular');
        $igual = fn (string $tras) => $this->assertSame($todo->invoke(null), $lee(), $tras);

        $igual('la primera vez');
        $this->assertNotNull(\Cache::get('registros.resumen'));
        $igual('leído de lo guardado');

        $muestra = fn (string $reporte) => \DB::table('seguimiento_microbiologico')->where('n_reporte', $reporte);
        foreach ([
            'registrar una muestra'   => fn () => $muestra('R1')->update(['registrado' => true]),
            'cambiar de servicio'     => fn () => $muestra('R3')->update(['ubicacion' => 'SALA NUEVA']),
            'cambiar el nombre'       => fn () => \DB::table('pacientes')->where('identificador_unico', '0044120')->update(['nombre' => 'OTRO NOMBRE']),
            'registrar el antibiótico' => fn () => \DB::table('intervenciones_proa')->insert(['id_deta_procedimiento' => \DB::table('deta_procedimientos')->min('id')]),
            'una orden con fecha futura' => fn () => \DB::table('deta_procedimientos')->where('Num_Ident', '5550002')->update(['Fec_Sumistro' => '2025-08-11']),
            'llega el día de la orden' => fn () => $this->travelTo('2025-08-11 09:00:00'),
            'borrar una muestra'      => fn () => $muestra('R4')->delete(),
            'borrar un paciente'      => fn () => \DB::table('pacientes')->where('identificador_unico', '5550002')->delete(),
            'perder lo guardado'      => fn () => \Cache::forget('registros.resumen.0'),
            'dañarse el índice'       => fn () => \Cache::put('registros.resumen', ['huella' => 'x', 'datos' => 'y']),
        ] as $que => $cambio) {
            $cambio();
            $igual("tras {$que}");
        }

        // Al vaciar las bases no queda nadie guardado.
        $this->assertNotNull(\Cache::get('registros.resumen.0'));
        \DB::table('seguimiento_microbiologico')->delete();
        \DB::table('deta_procedimientos')->delete();
        $this->assertSame([[], []], $lee());
        $this->assertNull(\Cache::get('registros.resumen.0'));
    }

    /** SQLite no trae las funciones con que MariaDB dice qué cambió: se le prestan las de PHP. */
    private function conHuellas(): void
    {
        $pdo = \DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CRC32', 'crc32', 1);
        $pdo->sqliteCreateFunction('MD5', 'md5', 1);
        $pdo->sqliteCreateFunction('CONCAT_WS', fn ($con, ...$partes) => implode($con, array_filter($partes, fn ($p) => $p !== null)));
    }
}
