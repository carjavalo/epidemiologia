<?php

namespace App\Http\Controllers;

use App\Models\IndicadorCapacidad;
use App\Models\IndicadorCierre;
use App\Models\IndicadorMensual;
use App\Models\IndicadorRegla;
use App\Models\IndicadorSala;
use App\Models\IndicadorServicio;
use App\Models\Servicio;
use App\Models\Sitio;
use App\Support\Estandarizador;
use App\Support\ImportadorHojasIndicadores;
use App\Support\Indicadores;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Módulo de indicadores por servicio: tablero, captura mensual, configuración,
 * importación de las hojas de Google y exportación a Excel.
 */
class IndicadorController extends Controller
{
    // ── Tablero ─────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $f = $this->filtros($request);
        $calc = new Indicadores();
        $mensual = $calc->mensual($f['sede'], $f['anio']);
        $meses = Indicadores::meses($f['periodo']);

        $anterior = null;
        if (count($meses) === 1 && $meses[0] > 1) {
            $anterior = Indicadores::sumar($mensual, [$meses[0] - 1]) + ['mes' => $meses[0] - 1];
        }

        return view('indicadores.index', [
            'f'        => $f,
            'meses'    => $meses,
            'resumen'  => Indicadores::resumen($mensual, $meses),
            'serie'    => Indicadores::serie($mensual, $f['sala']),
            'alertas'  => $calc->alertas($f['anio'], $meses, $mensual),
            'anterior' => $anterior,
            'salaSel'  => $f['sala'] ? ($mensual[$f['sala']]['sala'] ?? null) : null,
            'anios'    => $this->anios(),
            'reglas'   => Indicadores::reglas(),
        ]);
    }

    // ── Captura mensual ─────────────────────────────────────────────────

    public function captura(Request $request)
    {
        $f = $this->filtros($request);
        $mes = $this->mesCaptura($request, $f);

        $salas = IndicadorSala::with('capacidades')->deSede($f['sede'])->where('activo', true)->get();
        $registros = IndicadorMensual::whereIn('sala_id', $salas->pluck('id'))
            ->where('anio', $f['anio'])->where('mes', $mes)
            ->with('sala')->get()->keyBy('sala_id');
        $infecciones = (new Indicadores())->infecciones($f['anio'])['salas'];
        $cierre = IndicadorCierre::with('usuario')
            ->where(['sede' => $f['sede'], 'anio' => $f['anio'], 'mes' => $mes])->first();

        $filas = $salas->map(fn (IndicadorSala $s) => [
            'sala'     => $s,
            'registro' => $registros[$s->id] ?? null,
            'camas'    => Indicadores::camasVigentes($s->capacidades, Carbon::create($f['anio'], $mes, 1)->endOfMonth()),
            'd_calc'   => Indicadores::diasDisponibles($s->capacidades, $f['anio'], $mes),
            'inf'      => $infecciones[$s->id][$mes] ?? [],
        ]);

        // Para ofrecer «empezar con los datos del mes anterior» cuando el mes
        // está vacío, y «copiar al mes siguiente» cuando tiene datos.
        $anterior = Carbon::create($f['anio'], $mes, 1)->subMonth();
        $siguiente = Carbon::create($f['anio'], $mes, 1)->addMonth();
        $anteriorConDatos = IndicadorMensual::whereIn('sala_id', $salas->pluck('id'))
            ->where('anio', $anterior->year)->where('mes', $anterior->month)->exists();

        return view('indicadores.captura', [
            'f'         => $f,
            'mes'       => $mes,
            'filas'     => $filas,
            'cierre'    => $cierre,
            'anios'     => $this->anios(),
            'anterior'  => ['anio' => $anterior->year, 'mes' => $anterior->month, 'con_datos' => $anteriorConDatos],
            'siguiente' => [
                'anio'    => $siguiente->year,
                'mes'     => $siguiente->month,
                'cerrado' => IndicadorCierre::estaCerrado($f['sede'], $siguiente->year, $siguiente->month),
            ],
        ]);
    }

    public function guardarCaptura(Request $request)
    {
        $datos = $request->validate([
            'sede'      => ['required', Rule::in(Indicadores::SEDES)],
            'anio'      => ['required', 'integer', 'between:2020,2100'],
            'mes'       => ['required', 'integer', 'between:1,12'],
            'filas'     => ['array'],
            'filas.*'   => ['array'],
            'filas.*.*' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ], [
            'filas.*.*.integer' => 'Los días deben ser números enteros.',
            'filas.*.*.min'     => 'Los días no pueden ser negativos.',
        ]);

        $volver = redirect()->route('indicadores.captura', [
            'sede' => $datos['sede'], 'anio' => $datos['anio'], 'mes' => $datos['mes'],
        ]);

        if (IndicadorCierre::estaCerrado($datos['sede'], $datos['anio'], $datos['mes'])) {
            return $volver->with('error', 'El mes está cerrado. Un administrador debe reabrirlo para cambiar datos.');
        }

        $salas = IndicadorSala::where('sede', $datos['sede'])->pluck('id')->flip();
        $guardadas = 0;

        DB::transaction(function () use ($datos, $salas, $request, &$guardadas) {
            foreach ($datos['filas'] ?? [] as $salaId => $campos) {
                if (! isset($salas[$salaId])) {
                    continue;
                }

                $valores = [];
                foreach (IndicadorMensual::CAMPOS as $campo) {
                    $v = $campos[$campo] ?? null;
                    $valores[$campo] = ($v === null || $v === '') ? null : (int) $v;
                }

                $registro = IndicadorMensual::where([
                    'sala_id' => $salaId, 'anio' => $datos['anio'], 'mes' => $datos['mes'],
                ])->first();
                $vacio = count(array_filter($valores, fn ($v) => $v !== null)) === 0;

                if ($vacio) {
                    // Borrar todo deja la sala como «sin captura».
                    $registro?->delete();
                    continue;
                }

                $registro ??= new IndicadorMensual(['sala_id' => $salaId, 'anio' => $datos['anio'], 'mes' => $datos['mes']]);
                $registro->fill($valores);
                if ($registro->isDirty()) {
                    $registro->fuente = 'manual';
                    $registro->actualizado_por = $request->user()?->id;
                    $registro->save();
                    $guardadas++;
                }
            }
        });

        return $volver->with('success', $guardadas === 0
            ? 'No había cambios para guardar.'
            : "Se guardaron los datos de $guardadas " . ($guardadas === 1 ? 'sala.' : 'salas.'));
    }

    /**
     * Copia la captura de un mes al mes siguiente, para que el nuevo arranque
     * con los mismos datos y solo se corrija lo que cambió (como cuando en la
     * hoja se duplicaba la pestaña del mes anterior).
     *
     * Se puede limitar a un grupo de salas. Por defecto no toca las salas que
     * ya tienen datos en el mes de destino; con «reemplazar» las sobrescribe.
     */
    public function copiarMes(Request $request)
    {
        $d = $request->validate([
            'sede'       => ['required', Rule::in(Indicadores::SEDES)],
            'anio'       => ['required', 'integer', 'between:2020,2100'],
            'mes'        => ['required', 'integer', 'between:1,12'],
            'grupo'      => ['nullable', Rule::in(array_keys(Indicadores::GRUPOS))],
            'reemplazar' => ['nullable', 'boolean'],
        ]);

        $destino = Carbon::create($d['anio'], $d['mes'], 1)->addMonth();
        $hacia = ['sede' => $d['sede'], 'anio' => $destino->year, 'mes' => $destino->month];
        $nombreOrigen = Indicadores::MESES[$d['mes']] . ' ' . $d['anio'];
        $nombreDestino = Indicadores::MESES[$hacia['mes']] . ' ' . $hacia['anio'];

        if (IndicadorCierre::estaCerrado($d['sede'], $hacia['anio'], $hacia['mes'])) {
            return back()->with('error', "$nombreDestino está cerrado. Un administrador debe reabrirlo antes de copiar datos.");
        }

        $salas = IndicadorSala::deSede($d['sede'])->where('activo', true)->get()
            ->when($d['grupo'] ?? null, fn ($c, $g) => $c->filter(fn (IndicadorSala $s) => $s->enGrupo($g)));

        $origen = IndicadorMensual::whereIn('sala_id', $salas->pluck('id'))
            ->where('anio', $d['anio'])->where('mes', $d['mes'])->get();

        if ($origen->isEmpty()) {
            return back()->with('error', "$nombreOrigen no tiene datos capturados" . (($d['grupo'] ?? null) ? ' en ese grupo' : '') . ': no hay nada que copiar.');
        }

        $existentes = IndicadorMensual::whereIn('sala_id', $origen->pluck('sala_id'))
            ->where('anio', $hacia['anio'])->where('mes', $hacia['mes'])->get()->keyBy('sala_id');
        $reemplazar = (bool) ($d['reemplazar'] ?? false);
        $copiadas = 0;
        $conservadas = 0;

        DB::transaction(function () use ($origen, $existentes, $hacia, $reemplazar, $request, &$copiadas, &$conservadas) {
            foreach ($origen as $reg) {
                $actual = $existentes[$reg->sala_id] ?? null;

                if ($actual && ! $reemplazar) {
                    $conservadas++;
                    continue;
                }

                $nuevo = $actual ?? new IndicadorMensual([
                    'sala_id' => $reg->sala_id, 'anio' => $hacia['anio'], 'mes' => $hacia['mes'],
                ]);
                foreach (IndicadorMensual::CAMPOS as $campo) {
                    $nuevo->{$campo} = $reg->{$campo};
                }
                $nuevo->fuente = 'copia';
                $nuevo->actualizado_por = $request->user()?->id;
                $nuevo->save();
                $copiadas++;
            }
        });

        $mensaje = $copiadas === 0
            ? "No se copió nada: todas las salas ya tenían datos en $nombreDestino. Marca «Reemplazar» para sobrescribirlas."
            : "Se copiaron los datos de $copiadas " . ($copiadas === 1 ? 'sala' : 'salas') . " de $nombreOrigen a $nombreDestino. Revisa y corrige lo que haya cambiado.";
        if ($copiadas > 0 && $conservadas > 0) {
            $mensaje .= " $conservadas " . ($conservadas === 1 ? 'sala ya tenía datos y se dejó' : 'salas ya tenían datos y se dejaron') . ' como estaban.';
        }

        return redirect()->route('indicadores.captura', $hacia)->with($copiadas === 0 ? 'error' : 'success', $mensaje);
    }

    public function cerrar(Request $request)
    {
        $d = $this->validarMes($request);
        IndicadorCierre::firstOrCreate($d, ['cerrado_por' => $request->user()?->id]);

        return redirect()->route('indicadores.captura', $d)
            ->with('success', 'Mes cerrado: la captura de ' . Indicadores::MESES[$d['mes']] . ' ya no se puede editar.');
    }

    public function reabrir(Request $request)
    {
        $d = $this->validarMes($request);
        IndicadorCierre::where($d)->delete();

        return redirect()->route('indicadores.captura', $d)->with('success', 'Mes reabierto.');
    }

    // ── Configuración (administradores) ─────────────────────────────────

    public function configuracion()
    {
        $salas = IndicadorSala::with('capacidades')->orderBy('sede')->orderBy('orden')->get();
        $mapeo = IndicadorServicio::all()->keyBy('clave');

        // Servicios a mostrar: el catálogo, lo ya mapeado y lo que tiene IAAS sin sala.
        $calc = new Indicadores();
        $anio = (int) now()->year;
        $sinSala = $calc->infecciones($anio)['sin_sala'] + $calc->infecciones($anio - 1)['sin_sala'];

        $servicios = [];
        foreach (Servicio::orderBy('nombre')->pluck('nombre') as $nombre) {
            $servicios[Estandarizador::clave($nombre)] = $nombre;
        }
        foreach ($mapeo as $clave => $m) {
            $servicios[$clave] ??= $m->servicio;
        }
        foreach (array_keys($sinSala) as $texto) {
            $estandar = Estandarizador::aplicar(Estandarizador::SERVICIO, $texto);
            $servicios[Estandarizador::clave($estandar)] ??= $estandar;
        }
        uasort($servicios, fn ($a, $b) => strcasecmp($a, $b));

        $iaasSinSala = [];
        foreach ($sinSala as $texto => $porMes) {
            $clave = Estandarizador::clave(Estandarizador::aplicar(Estandarizador::SERVICIO, $texto));
            $iaasSinSala[$clave] = ($iaasSinSala[$clave] ?? 0) + array_sum($porMes);
        }

        return view('indicadores.configuracion', [
            'salas'       => $salas,
            'servicios'   => $servicios,
            'mapeo'       => $mapeo,
            'iaasSinSala' => $iaasSinSala,
            'reglas'      => Indicadores::reglas(),
            'sitios'      => Sitio::ordenNatural()->pluck('nombre'),
            'anios'       => $this->anios(),
        ]);
    }

    public function guardarReglas(Request $request)
    {
        $d = $request->validate([
            'clasificaciones'   => ['array'],
            'clasificaciones.*' => [Rule::in(array_keys(Indicadores::CLASIFICACIONES))],
            'fecha'             => ['required', Rule::in(['fecha_toma_muestra', 'fecha_dx_infeccion'])],
            'unidad'            => ['required', Rule::in(['registro', 'caso'])],
            'sitios'            => ['array'],
            'sitios.*'          => ['array'],
            'sitios.*.*'        => ['string', 'max:190'],
        ]);

        IndicadorRegla::guardar('clasificaciones', array_values($d['clasificaciones'] ?? []));
        IndicadorRegla::guardar('fecha', $d['fecha']);
        IndicadorRegla::guardar('unidad', $d['unidad']);

        $sitios = [];
        foreach (array_keys(Indicadores::CAMPOS_DISPOSITIVO) as $k) {
            $sitios[$k] = array_values($d['sitios'][$k] ?? []);
        }
        IndicadorRegla::guardar('sitios', $sitios);

        return redirect()->route('indicadores.configuracion')->with('success', 'Reglas de conteo guardadas.');
    }

    public function guardarSalas(Request $request)
    {
        $d = $request->validate([
            'salas'                    => ['array'],
            'salas.*.nombre'           => ['required', 'string', 'max:150'],
            'salas.*.sede'             => ['required', Rule::in(Indicadores::SEDES)],
            'salas.*.orden'            => ['required', 'integer', 'min:0', 'max:999'],
            'salas.*.grupos'           => ['array'],
            'salas.*.grupos.*'         => [Rule::in(array_keys(Indicadores::GRUPOS))],
            'nueva.nombre'             => ['nullable', 'string', 'max:150', 'unique:indicador_salas,nombre'],
            'nueva.sede'               => ['nullable', Rule::in(Indicadores::SEDES)],
            'nueva.orden'              => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $nombres = collect($d['salas'] ?? [])->pluck('nombre')->map(fn ($n) => mb_strtolower(trim($n)));
        if ($nombres->duplicates()->isNotEmpty()) {
            return back()->withInput()->with('error', 'Hay dos salas con el mismo nombre: ' . $nombres->duplicates()->first());
        }

        DB::transaction(function () use ($d, $request) {
            foreach ($d['salas'] ?? [] as $id => $datos) {
                $sala = IndicadorSala::find($id);
                if (! $sala) {
                    continue;
                }
                $sala->update([
                    'nombre'           => trim($datos['nombre']),
                    'sede'             => $datos['sede'],
                    'orden'            => (int) $datos['orden'],
                    'grupos'           => array_values($datos['grupos'] ?? []),
                    'usa_dispositivos' => $request->boolean("salas.$id.usa_dispositivos"),
                    'activo'           => $request->boolean("salas.$id.activo"),
                ]);
                $this->mapearSiLibre($sala);
            }

            if (filled($d['nueva']['nombre'] ?? null)) {
                $sala = IndicadorSala::create([
                    'nombre'           => trim($d['nueva']['nombre']),
                    'sede'             => $d['nueva']['sede'] ?? 'Cali',
                    'orden'            => (int) ($d['nueva']['orden'] ?? 999),
                    'grupos'           => [],
                    'usa_dispositivos' => true,
                    'activo'           => true,
                ]);
                $this->mapearSiLibre($sala);
            }
        });

        return redirect()->route('indicadores.configuracion')->with('success', 'Salas guardadas.');
    }

    public function agregarCamas(Request $request)
    {
        $d = $request->validate([
            'sala_id'       => ['required', 'exists:indicador_salas,id'],
            'camas'         => ['required', 'integer', 'min:0', 'max:999'],
            'vigente_desde' => ['required', 'date'],
        ]);

        IndicadorCapacidad::updateOrCreate(
            ['sala_id' => $d['sala_id'], 'vigente_desde' => Carbon::parse($d['vigente_desde'])->format('Y-m-d')],
            ['camas' => $d['camas']]
        );

        return redirect()->to(route('indicadores.configuracion') . '#camas')->with('success', 'Cambio de camas registrado.');
    }

    public function eliminarCamas(IndicadorCapacidad $capacidad)
    {
        $capacidad->delete();

        return redirect()->to(route('indicadores.configuracion') . '#camas')->with('success', 'Vigencia de camas eliminada.');
    }

    public function guardarServicios(Request $request)
    {
        $d = $request->validate([
            'servicios'            => ['array'],
            'servicios.*.servicio' => ['required', 'string', 'max:190'],
            'servicios.*.sala_id'  => ['nullable', 'exists:indicador_salas,id'],
        ]);

        DB::transaction(function () use ($d) {
            foreach ($d['servicios'] ?? [] as $fila) {
                $clave = Estandarizador::clave($fila['servicio']);
                if ($clave === '') {
                    continue;
                }
                if (filled($fila['sala_id'] ?? null)) {
                    IndicadorServicio::updateOrCreate(['clave' => $clave], [
                        'servicio' => $fila['servicio'], 'sala_id' => (int) $fila['sala_id'],
                    ]);
                } else {
                    IndicadorServicio::where('clave', $clave)->delete();
                }
            }
        });

        return redirect()->to(route('indicadores.configuracion') . '#servicios')->with('success', 'Asignación de servicios guardada.');
    }

    public function importar(Request $request)
    {
        $d = $request->validate([
            'archivo' => ['required', 'file', 'mimes:xlsx', 'max:40960'],
            'anio'    => ['required', 'integer', 'between:2020,2100'],
        ], [
            'archivo.mimes' => 'El archivo debe ser .xlsx (en Google Sheets: Archivo → Descargar → Microsoft Excel).',
        ]);

        @set_time_limit(300);
        $r = (new ImportadorHojasIndicadores())->importar(
            $request->file('archivo')->getRealPath(), (int) $d['anio'], $request->user()?->id
        );

        if ($r['hojas'] === []) {
            return redirect()->to(route('indicadores.configuracion') . '#importar')
                ->with('error', 'El archivo no tiene la pestaña «DIAS CAMA OCUPADA…» ni pestañas de mes (ENERO…DICIEMBRE).');
        }

        $msg = "Importado {$d['anio']}: {$r['filas']} sala-mes actualizados ({$r['campos']} valores) desde "
            . count($r['hojas']) . ' pestaña(s).';
        if ($r['omitidos_cerrados'] > 0) {
            $msg .= " {$r['omitidos_cerrados']} sala-mes no se tocaron porque el mes está cerrado.";
        }
        if ($r['no_encontradas'] !== []) {
            $msg .= ' Filas sin sala: ' . implode(', ', $r['no_encontradas']) . '.';
        }

        return redirect()->to(route('indicadores.configuracion') . '#importar')->with('success', $msg);
    }

    // ── Exportar a Excel ────────────────────────────────────────────────

    public function exportar(Request $request)
    {
        $f = $this->filtros($request);
        $mensual = (new Indicadores())->mensual($f['sede'], $f['anio']);
        $meses = Indicadores::meses($f['periodo']);
        $r = Indicadores::resumen($mensual, $meses);
        $periodo = Indicadores::etiquetaPeriodo($f['periodo'], $f['anio']);

        $negrita = (new Style())->setFontBold();
        $titulo = (new Style())->setFontBold()->setFontSize(13);
        $pct = fn (?float $v) => $v === null ? null : round($v * 100, 1);
        $tasa = fn (?float $v) => $v === null ? null : round($v, 2);

        $ruta = tempnam(sys_get_temp_dir(), 'ind');
        $w = new Writer();
        $w->openToFile($ruta);

        // Hoja 1: días cama.
        $w->getCurrentSheet()->setName('Días cama');
        $w->addRow(Row::fromValues(["Días cama ocupada y disponible · {$f['sede']} · $periodo"], $titulo));
        $w->addRow(Row::fromValues(['Generado el ' . now()->format('d/m/Y H:i') . '. Infecciones contadas desde seguimiento microbiológico.']));
        $w->addRow(Row::fromValues([]));
        $w->addRow(Row::fromValues(['Servicio', 'Días cama ocupada', 'Días cama disponible', 'Ocupación (%)', 'Infecciones IAAS', 'Tasa por 1.000 días cama'], $negrita));
        $fila = fn ($nombre, $t) => [$nombre, $t['o'], $t['d'], $pct($t['ocupacion']), $t['n'], $tasa($t['tasa'])];
        foreach ($r['filas'] as $t) {
            $w->addRow(Row::fromValues($fila($t['sala']->nombre, $t)));
        }
        $w->addRow(Row::fromValues($fila('Total ' . $f['sede'], $r['total']), $negrita));
        foreach ($r['grupos'] as $g) {
            $w->addRow(Row::fromValues($fila($g['nombre'], $g), $negrita));
        }

        // Hoja 2: días dispositivo, con el formato de bloques de la hoja original.
        $w->addNewSheetAndMakeItCurrent()->setName('Días dispositivo');
        $w->addRow(Row::fromValues(["Días dispositivo · {$f['sede']} · $periodo"], $titulo));
        $w->addRow(Row::fromValues([]));
        $cab = ['Servicio', 'Días estancia'];
        foreach (Indicadores::DISPOSITIVOS as $nombre) {
            array_push($cab, "$nombre · días", "$nombre · infecciones", "$nombre · tasa por 1.000", "$nombre · uso (%)");
        }
        $w->addRow(Row::fromValues($cab, $negrita));
        $filaDisp = function ($nombre, $t) use ($pct, $tasa) {
            $v = [$nombre, $t['o']];
            foreach (array_keys(Indicadores::DISPOSITIVOS) as $k) {
                array_push($v, $t[$k], $t['n' . $k], $tasa($t['tasa_' . $k]), $pct($t['uso_' . $k]));
            }

            return $v;
        };
        foreach ($r['filas'] as $t) {
            if ($t['sala']->usa_dispositivos) {
                $w->addRow(Row::fromValues($filaDisp($t['sala']->nombre, $t)));
            }
        }
        $w->addRow(Row::fromValues($filaDisp('Total ' . $f['sede'], $r['total']), $negrita));
        foreach ($r['grupos'] as $g) {
            $w->addRow(Row::fromValues($filaDisp($g['nombre'], $g), $negrita));
        }

        // Hoja 3: la sede mes a mes.
        $w->addNewSheetAndMakeItCurrent()->setName('Mes a mes');
        $w->addRow(Row::fromValues(["{$f['sede']} · {$f['anio']} mes a mes"], $titulo));
        $w->addRow(Row::fromValues([]));
        $w->addRow(Row::fromValues(['Mes', 'Días cama ocupada', 'Días cama disponible', 'Ocupación (%)', 'Infecciones IAAS', 'Tasa por 1.000 días cama',
            'Días central global', 'Días urinario', 'Días ventilador', 'Días PICC', 'Días CVC'], $negrita));
        foreach (Indicadores::serie($mensual) as $m => $t) {
            $w->addRow(Row::fromValues([Indicadores::MESES[$m], $t['o'], $t['d'], $pct($t['ocupacion']), $t['n'], $tasa($t['tasa']),
                $t['g'], $t['u'], $t['v'], $t['p'], $t['c']]));
        }

        $w->close();

        $nombre = 'indicadores_' . mb_strtolower($f['sede']) . '_' . $f['anio'] . '_' . $f['periodo'] . '.xlsx';

        return response()->download($ruta, $nombre)->deleteFileAfterSend();
    }

    // ── Apoyo ───────────────────────────────────────────────────────────

    /** Filtros comunes, con valores por defecto razonables. */
    private function filtros(Request $request): array
    {
        $sede = in_array($request->input('sede'), Indicadores::SEDES, true) ? $request->input('sede') : 'Cali';
        $anio = (int) $request->input('anio', now()->year);
        if ($anio < 2020 || $anio > 2100) {
            $anio = (int) now()->year;
        }

        $periodo = (string) $request->input('periodo', '');
        if (! preg_match('/^(m(1[0-2]|[1-9])|t[1-4]|anual)$/', $periodo)) {
            $periodo = 'm' . $this->ultimoMesConDatos($sede, $anio);
        }

        $vista = $request->input('vista') === 'dispositivo' ? 'dispositivo' : 'cama';
        $disp = array_key_exists((string) $request->input('disp'), Indicadores::DISPOSITIVOS) ? (string) $request->input('disp') : 'g';
        $sala = $request->filled('sala') ? (int) $request->input('sala') : null;

        return compact('sede', 'anio', 'periodo', 'vista', 'disp', 'sala');
    }

    /** Último mes del año con algo digitado en la sede; si no hay, el mes anterior al actual. */
    private function ultimoMesConDatos(string $sede, int $anio): int
    {
        $mes = IndicadorMensual::where('anio', $anio)
            ->whereHas('sala', fn ($q) => $q->where('sede', $sede))
            ->max('mes');

        if ($mes) {
            return (int) $mes;
        }

        return $anio === (int) now()->year ? max(1, (int) now()->month - 1) : 12;
    }

    /** Mes de la pantalla de captura: el pedido o el último cerrado del calendario. */
    private function mesCaptura(Request $request, array $f): int
    {
        $mes = (int) $request->input('mes');
        if ($mes >= 1 && $mes <= 12) {
            return $mes;
        }

        return $f['anio'] === (int) now()->year ? max(1, (int) now()->month - 1) : 12;
    }

    private function validarMes(Request $request): array
    {
        return $request->validate([
            'sede' => ['required', Rule::in(Indicadores::SEDES)],
            'anio' => ['required', 'integer', 'between:2020,2100'],
            'mes'  => ['required', 'integer', 'between:1,12'],
        ]);
    }

    /** Años para los filtros: los que tienen datos y el actual. */
    private function anios(): array
    {
        $anios = IndicadorMensual::distinct()->pluck('anio')->map(fn ($a) => (int) $a)->all();
        $anios[] = (int) now()->year;
        $anios = array_unique($anios);
        rsort($anios);

        return $anios;
    }

    /** Una sala nueva o renombrada recibe el servicio de su mismo nombre si nadie lo tiene. */
    private function mapearSiLibre(IndicadorSala $sala): void
    {
        $clave = Estandarizador::clave($sala->nombre);
        if ($clave !== '' && ! IndicadorServicio::where('clave', $clave)->exists()) {
            IndicadorServicio::create(['clave' => $clave, 'servicio' => $sala->nombre, 'sala_id' => $sala->id]);
        }
    }
}
