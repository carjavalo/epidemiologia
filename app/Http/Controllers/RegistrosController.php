<?php

namespace App\Http\Controllers;

use App\Models\CategoriaQuirurgica;
use App\Models\DiagInfeccioso;
use App\Models\Diagnostico;
use App\Models\EpidemiologiaRegistro;
use App\Models\EspTratante;
use App\Models\Frecuencia;
use App\Models\IndicacionTerapia;
use App\Models\IntervencionProa;
use App\Models\Microorganismo;
use App\Models\Pais;
use App\Models\Paciente;
use App\Models\Pantimicrobiano;
use App\Models\Perfil;
use App\Models\Procedimiento;
use App\Models\Resultado;
use App\Models\SisInternacional;
use App\Models\TipMuestra;
use App\Models\Tratamiento;
use App\Support\AlertasProa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RegistrosController extends Controller
{
    /**
     * Listado por servicio de la base de epidemiología (base madre).
     *
     * Flujo:
     *  1. Los SERVICIOS se obtienen de `seguimiento_microbiologico.ubicacion`.
     *  2. Los PACIENTES dentro de cada servicio se cargan desde la tabla `pacientes`.
     *  3. Por cada paciente:
     *       - El bloque "Datos básicos" se llena desde el seguimiento microbiológico (epidemiología).
     *       - El bloque PROA se carga SOLO si el paciente está en `deta_procedimientos`
     *         (cruce por Num_Ident == identificador_unico  o  Hist_Clinica == id_historia).
     */
    public function index(Request $request)
    {
        // Revisa tratamientos que superan los 7 días y genera notificaciones,
        // a lo sumo una vez cada 12 horas (así no depende de un cron).
        if (!Cache::has('proa_alertas_revisadas')) {
            Cache::put('proa_alertas_revisadas', true, now()->addHours(12));
            try {
                AlertasProa::revisarTratamientosLargos();
            } catch (\Throwable $e) {
                // No debe romper la carga de la página.
            }
        }

        $search = trim((string) $request->get('search', ''));
        $servicioSeleccionado = $request->get('servicio');
        $anio = $request->get('anio');
        $mes  = $request->get('mes');
        // Filtro de tipo: 'todos' | 'proa' (con PROA) | 'epidemiologia' (solo epi)
        $tipo = $request->get('tipo', 'todos');

        // ── 0. Años disponibles para el filtro (según fecha de toma de muestra) ─
        $aniosDisponibles = EpidemiologiaRegistro::query()
            ->selectRaw('DISTINCT YEAR(fecha_toma_muestra) as anio')
            ->whereNotNull('fecha_toma_muestra')
            ->orderByDesc('anio')
            ->pluck('anio')
            ->filter()
            ->values();

        // ── 1. Servicios disponibles (de epidemiología) ───────────────────
        $serviciosPaginados = EpidemiologiaRegistro::query()
            ->select('ubicacion')
            ->whereNotNull('ubicacion')
            ->where('ubicacion', '!=', '')
            ->when($search, function ($q) use ($search) {
                $q->where(function ($w) use ($search) {
                    $w->where('ubicacion', 'like', "%{$search}%")
                      ->orWhere('nombre', 'like', "%{$search}%")
                      ->orWhere('identificador_unico', 'like', "%{$search}%")
                      ->orWhere('id_historia', 'like', "%{$search}%");
                });
            })
            ->when($anio, fn ($q) => $q->whereYear('fecha_toma_muestra', $anio))
            ->when($mes, fn ($q) => $q->whereMonth('fecha_toma_muestra', $mes))
            ->when($servicioSeleccionado, fn ($q) => $q->where('ubicacion', $servicioSeleccionado))
            ->groupBy('ubicacion')
            ->orderBy('ubicacion')
            ->paginate(12)
            ->withQueryString();

        $serviciosNombres = $serviciosPaginados->pluck('ubicacion');

        // Grupo de clasificación de cada servicio de la página: su color pinta
        // la tarjeta. Se resuelve por el catálogo y sus equivalencias porque la
        // ubicación llega tal cual vino en el archivo.
        $gruposServicio = \App\Support\GruposServicio::deUbicaciones($serviciosNombres);
        $gruposLeyenda = \App\Models\ServicioGrupo::with('servicios')->orderBy('orden')->orderBy('nombre')->get();

        // ── Aviso "paciente solo-PROA": si se busca un documento/historia que NO
        // tiene registros de microbiología pero SÍ tiene tratamiento en PROA,
        // se avisa (evita el desconcertante "No se encontraron servicios"). ──
        $avisoSoloProa = null;
        if ($search !== '' && $serviciosPaginados->total() === 0) {
            $proc = Procedimiento::where('Num_Ident', $search)
                ->orWhere('Hist_Clinica', $search)
                ->first(['Num_Ident', 'Hist_Clinica', 'Medico_Trata', 'Nom_Sala']);
            if ($proc) {
                $avisoSoloProa = [
                    'documento' => $proc->Num_Ident ?: $search,
                    'nombre'    => trim((string) $proc->Medico_Trata),
                    'sala'      => $proc->Nom_Sala,
                ];
            }
        }

        // ── PROA count por servicio (para píldora en las tarjetas) ─────────
        $proaCountPorServicio = EpidemiologiaRegistro::query()
            ->whereIn('ubicacion', $serviciosNombres)
            ->where('tiene_intervencion_proa', true)
            ->whereNotNull('paciente_id')
            ->selectRaw('ubicacion, COUNT(DISTINCT paciente_id) as total_proa')
            ->groupBy('ubicacion')
            ->pluck('total_proa', 'ubicacion');

        // ── Conteo de PACIENTES por servicio (para las tarjetas) ───────────
        // Consulta directa: cuenta pacientes distintos por servicio con los
        // mismos filtros. Es la cifra correcta y evita depender de cargar todos
        // los registros solo para contar.
        $pacientesCountPorServicio = EpidemiologiaRegistro::query()
            ->whereIn('ubicacion', $serviciosNombres)
            ->whereNotNull('paciente_id')
            ->when($search, function ($q) use ($search) {
                $q->where(function ($w) use ($search) {
                    $w->where('nombre', 'like', "%{$search}%")
                      ->orWhere('identificador_unico', 'like', "%{$search}%")
                      ->orWhere('id_historia', 'like', "%{$search}%");
                });
            })
            ->when($anio, fn ($q) => $q->whereYear('fecha_toma_muestra', $anio))
            ->when($mes, fn ($q) => $q->whereMonth('fecha_toma_muestra', $mes))
            ->selectRaw('ubicacion, COUNT(DISTINCT paciente_id) as total')
            ->groupBy('ubicacion')
            ->pluck('total', 'ubicacion');

        // ── 2a. Si hay servicio seleccionado: paginar pacientes ────────────
        $pacientesPaginados = null;
        $pacienteIdsEnPagina = collect();

        if ($servicioSeleccionado) {
            $pacientesPaginados = EpidemiologiaRegistro::query()
                ->select('paciente_id')
                ->where('ubicacion', $servicioSeleccionado)
                ->whereNotNull('paciente_id')
                ->when($search, function ($q) use ($search) {
                    $q->where(function ($w) use ($search) {
                        $w->where('nombre', 'like', "%{$search}%")
                          ->orWhere('identificador_unico', 'like', "%{$search}%")
                          ->orWhere('id_historia', 'like', "%{$search}%");
                    });
                })
                ->when($anio, fn ($q) => $q->whereYear('fecha_toma_muestra', $anio))
                ->when($mes, fn ($q) => $q->whereMonth('fecha_toma_muestra', $mes))
                ->groupBy('paciente_id')
                ->paginate(20, ['paciente_id'], 'pag')
                ->withQueryString();

            $pacienteIdsEnPagina = $pacientesPaginados->pluck('paciente_id');
        }

        // El detalle completo (seguimientos, cruce PROA, semáforo) solo se
        // necesita al abrir un servicio. En la grilla de servicios basta con
        // los conteos calculados arriba, mucho más liviano.
        $dataPorServicio = collect();
        $intervenciones  = collect();

        // Datos de SERVINTE: se declaran aquí, FUERA del if, porque la vista
        // los recibe siempre. Al dejarlos adentro la página fallaba con
        // "Undefined variable $servinte" al abrir el listado sin servicio
        // seleccionado, que es justamente el estado inicial.
        $servinte = collect();
        $servinteCorte = null;

        if ($servicioSeleccionado) {

        // ── 2b. Seguimientos (epidemiología) de esos servicios ─────────────
        $seguimientos = EpidemiologiaRegistro::query()
            ->whereIn('ubicacion', $serviciosNombres)
            ->whereNotNull('paciente_id')
            ->when($pacienteIdsEnPagina->isNotEmpty(), fn ($q) => $q->whereIn('paciente_id', $pacienteIdsEnPagina))
            ->when($search, function ($q) use ($search) {
                $q->where(function ($w) use ($search) {
                    $w->where('nombre', 'like', "%{$search}%")
                      ->orWhere('identificador_unico', 'like', "%{$search}%")
                      ->orWhere('id_historia', 'like', "%{$search}%");
                });
            })
            ->when($anio, fn ($q) => $q->whereYear('fecha_toma_muestra', $anio))
            ->when($mes, fn ($q) => $q->whereMonth('fecha_toma_muestra', $mes))
            ->with('paciente')
            ->orderBy('ubicacion')
            ->orderByDesc('fecha_toma_muestra')
            ->get();

        // ── 2c. Datos de SERVINTE para la cabecera ─────────────────────────
        // Una sola consulta para todos los pacientes de la página. Da la
        // historia clínica real y el último servicio conocido. Si el paciente
        // no está en el extracto cargado, queda explicado como pendiente en
        // vez de aparecer un guion sin motivo.
        $servinteCorte = DB::table('servintec_cargas')
            ->where('estado', 'completada')
            ->latest('id')
            ->value('corte_hasta');

        if ($servinteCorte !== null) {
            $documentoPorPaciente = $seguimientos
                ->pluck('paciente')
                ->filter()
                ->unique('id')
                ->mapWithKeys(fn ($p) => [
                    $p->id => \App\Support\Identidad::documentoCruzable($p->identificador_unico),
                ])
                ->filter();

            $episodiosPorDocumento = $documentoPorPaciente->isEmpty()
                ? collect()
                : DB::table('servintec_episodios')
                    ->whereIn('documento_norm', $documentoPorPaciente->values()->unique()->all())
                    ->orderByDesc('fecha_desde')
                    ->get()
                    ->groupBy('documento_norm');

            $servinte = $documentoPorPaciente->mapWithKeys(
                function ($documento, $pacienteId) use ($episodiosPorDocumento) {
                    $lista = $episodiosPorDocumento->get($documento, collect());

                    if ($lista->isEmpty()) {
                        return [$pacienteId => [
                            'motivo' => 'fuera_de_extracto',
                        ]];
                    }

                    // El servicio solo existe si el episodio tiene movimientos
                    // registrados (cubre ~17 % de las atenciones).
                    $conServicio = $lista->firstWhere('servicio_actual', '!=', null);

                    return [$pacienteId => [
                        'motivo'    => $conServicio ? null : 'sin_servicio',
                        'historia'  => $lista->pluck('historia')->filter()->first(),
                        'servicio'  => $conServicio->servicio_actual ?? null,
                        'abierto'   => (bool) ($conServicio->abierto_al_corte ?? false),
                        'episodio'  => $conServicio->episodio ?? $lista->first()->episodio,
                        'atenciones' => $lista->count(),
                    ]];
                }
            );
        }

        // Agrupar TODOS los seguimientos por paciente dentro del servicio
        // (un paciente puede tener varios registros, uno por microorganismo)
        $pacientesPorServicio = $seguimientos
            ->groupBy('ubicacion')
            ->map(function ($listaServicio) {
                return $listaServicio
                    ->filter(fn ($s) => $s->paciente_id)
                    ->groupBy('paciente_id');
            });

        // ── 3. Cruce con PROA: agrupar por identificador / historia ────────
        $identificadores = $seguimientos->pluck('identificador_unico')->filter()->unique()->values();
        $historias        = $seguimientos->pluck('id_historia')->filter()->unique()->values();

        $procedimientosPorIdent = collect();
        $procedimientosPorHist  = collect();
        $todosIds               = collect();

        if ($identificadores->isNotEmpty() || $historias->isNotEmpty()) {
            $todosProc = Procedimiento::query()
                ->where(function ($q) use ($identificadores, $historias) {
                    if ($identificadores->isNotEmpty()) {
                        $q->whereIn('Num_Ident', $identificadores);
                    }
                    if ($historias->isNotEmpty()) {
                        $q->orWhereIn('Hist_Clinica', $historias);
                    }
                })
                ->get();

            $procedimientosPorIdent = $todosProc->groupBy('Num_Ident');
            $procedimientosPorHist  = $todosProc->groupBy('Hist_Clinica');
            $todosIds               = $todosProc->pluck('id');
        }

        // ── Intervenciones PROA existentes (se usan para el semáforo y el form) ─
        $intervenciones = IntervencionProa::query()
            ->whereIn('id_deta_procedimiento', $todosIds)
            ->get()
            ->keyBy('id_deta_procedimiento');
        // Ids de dosis que YA tienen intervención registrada.
        $idsConIntervencion = $intervenciones->keys()->flip();

        // Estructura final por servicio
        $dataPorServicio = $pacientesPorServicio->map(function ($listaPacientes) use ($procedimientosPorIdent, $procedimientosPorHist, $idsConIntervencion) {
            return $listaPacientes->map(function ($registrosPaciente) use ($procedimientosPorIdent, $procedimientosPorHist, $idsConIntervencion) {
                // Representante para cabecera del paciente y cruce PROA
                // (identificador / historia son iguales en todos sus registros)
                $rep     = $registrosPaciente->first();
                $ident   = $rep->identificador_unico;
                $hist    = $rep->id_historia;
                $matches = collect();

                if ($ident && $procedimientosPorIdent->has($ident)) {
                    $matches = $matches->concat($procedimientosPorIdent->get($ident));
                }
                if ($hist && $procedimientosPorHist->has($hist)) {
                    $matches = $matches->concat($procedimientosPorHist->get($hist));
                }

                $matches = $matches->unique('id');

                // El extracto de Servinte trae todas las órdenes del paciente:
                // antimicrobianos, otros medicamentos e insumos. Solo los
                // antimicrobianos llevan curso de tratamiento, así que se
                // separan antes de agrupar; si no, una jeringa abriría su
                // propio "curso" de 7 días.
                //
                // Las filas que vienen del TXT viejo de PROA tienen la marca en
                // 1 (lo puso la migración), así que el comportamiento anterior
                // se conserva.
                $soloAntibioticos = $matches->filter(fn ($p) => (bool) ($p->es_antimicrobiano ?? true));
                $otrosMedicamentos = $matches->reject(fn ($p) => (bool) ($p->es_antimicrobiano ?? true));

                // Agrupar por antibiótico en MAYÚSCULA para que un mismo fármaco
                // no aparezca en varios bloques por diferencias de capitalización.
                $medicamentos = $soloAntibioticos->isNotEmpty()
                    ? $soloAntibioticos->sortBy('Fec_Sumistro')
                              ->groupBy(fn ($p) => mb_strtoupper(trim((string) $p->Antimicrobiano), 'UTF-8'))
                    : null;

                // ── Semaforización ─────────────────────────────────────────
                // Epidemiología: verde si TODAS las muestras están registradas.
                $epiCompleto = $registrosPaciente->every(fn ($s) => (bool) $s->registrado);
                // PROA: verde si las dosis MOSTRADAS (la primera de cada fecha,
                // por medicamento) tienen intervención registrada.
                $proaCompleto = $medicamentos && $medicamentos->isNotEmpty()
                    && $medicamentos->every(function ($dosisMed) use ($idsConIntervencion) {
                        return $dosisMed->groupBy(function ($p) {
                                return $p->Fec_Sumistro
                                    ? \Carbon\Carbon::parse($p->Fec_Sumistro)->format('Y-m-d')
                                    : 'sin-fecha';
                            })
                            ->map(fn ($g) => $g->first())
                            ->every(fn ($d) => $idsConIntervencion->has($d->id));
                    });

                return [
                    'paciente'      => $rep->paciente,
                    'seguimiento'   => $rep,                          // back-compat (cabecera / PROA)
                    'seguimientos'  => $registrosPaciente->values(),  // TODOS los microorganismos del paciente
                    'tiene_proa'    => $soloAntibioticos->isNotEmpty(),
                    'medicamentos'  => $medicamentos,
                    'total_medic'   => $medicamentos ? $medicamentos->count() : 0,
                    'total_dosis'   => $soloAntibioticos->count(),
                    // Los demás medicamentos e insumos del paciente, agrupados
                    // por nombre. Se muestran aparte y plegados: son muchos y
                    // no llevan curso de tratamiento.
                    'otros_medic'   => $otrosMedicamentos->isNotEmpty()
                        ? $otrosMedicamentos->sortBy('Fec_Sumistro')
                                            ->groupBy(fn ($p) => trim((string) $p->Antimicrobiano))
                        : null,
                    'total_otros'   => $otrosMedicamentos->count(),
                    'epi_completo'  => $epiCompleto,
                    'proa_completo' => $proaCompleto,
                ];
            });
        });

        // ── Filtro por tipo: con PROA / solo epidemiología / todos ─────────
        if (in_array($tipo, ['proa', 'epidemiologia'], true)) {
            $dataPorServicio = $dataPorServicio->map(function ($listaPacientes) use ($tipo) {
                return $listaPacientes->filter(function ($info) use ($tipo) {
                    return $tipo === 'proa' ? $info['tiene_proa'] : ! $info['tiene_proa'];
                });
            });
        }

        } // fin if ($servicioSeleccionado)

        // ── 5. Catálogos para formularios ─────────────────────────────────
        $catalogos = [
            'sisInternacional'    => SisInternacional::orderBy('descripcion')->get(),
            'frecuencias'         => Frecuencia::orderBy('descripcion')->get(),
            'perfiles'            => Perfil::orderBy('descripcion')->get(),
            'espTratantes'        => EspTratante::orderBy('descripcion')->get(),
            'diagInfecciosos'     => DiagInfeccioso::orderBy('descripcion')->get(),
            'tiposMuestra'        => TipMuestra::orderBy('id')->get(),
            'resultados'          => Resultado::orderBy('descripcion')->get(),
            'microorganismos'     => Microorganismo::orderBy('descripcion')->get(),
            'pantimicrobianos'    => Pantimicrobiano::orderBy('descripcion')->get(),
            'indicacionesTerapia' => IndicacionTerapia::orderBy('descripcion')->get(),
            'tratamientos'        => Tratamiento::orderBy('descripcion')->get(),
            'paises'              => Pais::orderBy('nombre')->get(),
            'categoriasQuirurgicas' => CategoriaQuirurgica::orderBy('descripcion')->get(),
            // Servicios y sitios salen de su catálogo; antes la ubicación era
            // texto libre y el sitio un array escrito a mano en la vista.
            'servicios'           => \App\Models\Servicio::orderBy('nombre')->pluck('nombre')->all(),
            'sitios'              => \App\Models\Sitio::ordenNatural()->pluck('nombre')->all(),
            // Comentarios del formulario de epidemiología: lista cerrada de
            // plantillas. Vacía = el campo sigue siendo texto libre.
            'plantillasObservaciones' => \App\Models\PlantillaObservacion::orderBy('descripcion')
                ->pluck('descripcion')->map(fn ($t) => trim($t))->filter()->unique()->values(),
            // Catálogo CIE-10 para el buscador de diagnóstico (solo en la vista de
            // pacientes, que es donde se muestran los formularios).
            'diagnosticos'        => $servicioSeleccionado
                ? Diagnostico::orderBy('codigo')->get(['codigo', 'descripcion'])
                : collect(),
        ];

        // Cuántos microorganismos tiene cada paciente en total, no solo en este
        // servicio: decide si se ofrece copiarles los datos del paciente. Un caso
        // cuenta como uno aunque sus muestras traigan nombres distintos.
        $microsPorPaciente = $servicioSeleccionado
            ? EpidemiologiaRegistro::whereIn('paciente_id', $seguimientos->pluck('paciente_id')->unique()->values())
                ->get(['id', 'paciente_id', 'caso_id', 'ubicacion', 'microorganismo'])
                ->toBase()
                ->groupBy('paciente_id')
                ->map(fn ($filas) => $filas->unique(fn ($f) => \App\Models\CasoMicroorganismo::claveBloque($f))->count())
            : collect();

        return view('registros.index', [
            'microsPorPaciente'     => $microsPorPaciente,
            'serviciosPaginados'    => $serviciosPaginados,
            'dataPorServicio'       => $dataPorServicio,
            'search'                => $search,
            'intervenciones'        => $intervenciones,
            'catalogos'             => $catalogos,
            'servicioSeleccionado'  => $servicioSeleccionado,
            'avisoSoloProa'         => $avisoSoloProa,
            'anio'                  => $anio,
            'mes'                   => $mes,
            'tipo'                  => $tipo,
            'aniosDisponibles'      => $aniosDisponibles,
            'proaCountPorServicio'  => $proaCountPorServicio,
            'pacientesCountPorServicio' => $pacientesCountPorServicio,
            'gruposServicio'        => $gruposServicio,
            'gruposLeyenda'         => $gruposLeyenda,
            'pacientesPaginados'    => $pacientesPaginados,
            // Datos recuperados de SERVINTE, indexados por paciente_id.
            'servinte'              => $servinte,
            'servinteCorte'         => $servinteCorte,
        ]);
    }
}
