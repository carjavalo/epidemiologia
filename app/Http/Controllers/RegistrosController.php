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
use App\Support\CruceFechas;
use App\Support\Estandarizador;
use App\Support\GruposServicio;
use App\Support\Identidad;
use App\Support\ProaCursos;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RegistrosController extends Controller
{
    /**
     * Pacientes por servicio, con su microbiología y su PROA.
     *
     * Un paciente aparece en los servicios donde tuvo una muestra y en los que
     * tuvo una orden de antibiótico: puede venir solo de una de las dos bases
     * (ver presencias()). Los dos bloques cuelgan del mismo paciente por
     * `paciente_id`; cuáles muestras son de la misma hospitalización que un
     * antibiótico lo decide CruceFechas.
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
        $anio = $request->get('anio');
        $mes  = $request->get('mes');
        // Filtro de tipo: 'todos' | 'proa' (con PROA) | 'epidemiologia' (sin PROA)
        $tipo = $request->get('tipo') ?: 'todos';

        // ── Años con datos, de cualquiera de las dos bases ─────────────────
        $aniosDisponibles = DB::table('seguimiento_microbiologico')->whereNotNull('fecha_toma_muestra')
            ->selectRaw('SUBSTR(fecha_toma_muestra, 1, 4) as anio')
            ->union(DB::table('deta_procedimientos')->whereNotNull('Fec_Sumistro')->whereNotNull('paciente_id')
                ->where('es_antimicrobiano', true)->selectRaw('SUBSTR(Fec_Sumistro, 1, 4) as anio'))
            ->pluck('anio')->map(fn ($a) => (int) $a)
            // Hay fechas mal digitadas en los archivos (año 0202): no son un año para filtrar.
            ->filter(fn ($a) => $a >= 2000)->unique()->sortDesc()->values();

        // El nombre se toma como está guardado: el enlace puede traerlo con
        // otras mayúsculas. Null si no hay ningún paciente en ese servicio.
        $pedido = $request->get('servicio');
        $servicioSeleccionado = filled($pedido)
            ? $this->presencias(null, null)->where('servicio', $pedido)->value('servicio')
            : null;
        $servicioNoExiste = filled($pedido) && $servicioSeleccionado === null ? $pedido : null;

        // ── Servicios con sus conteos ──────────────────────────────────────
        // Con un servicio abierto solo se cuenta ese (barra de contexto).
        $serviciosPaginados = $this->presencias($anio, $mes, $tipo)
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search, $servicioSeleccionado) {
                $w->whereIn('presencias.paciente_id', $this->pacientesQueCoinciden($search));
                if ($servicioSeleccionado === null) {
                    $w->orWhere('servicio', 'like', "%{$search}%");
                }
            }))
            ->when($servicioSeleccionado, fn ($q) => $q->where('servicio', $servicioSeleccionado))
            ->when($servicioNoExiste, fn ($q) => $q->whereRaw('1 = 0'))
            ->groupBy('servicio')
            ->orderBy('servicio')
            ->selectRaw('servicio, COUNT(DISTINCT presencias.paciente_id) as pacientes, COUNT(DISTINCT con_proa.paciente_id) as con_proa')
            ->paginate(12)
            ->withQueryString();

        $serviciosNombres = $servicioSeleccionado ? collect([$servicioSeleccionado]) : $serviciosPaginados->pluck('servicio');

        // Grupo de clasificación de cada servicio de la página: su color pinta
        // la tarjeta. Se resuelve por el catálogo y sus equivalencias porque la
        // ubicación llega tal cual vino en el archivo.
        $gruposServicio = GruposServicio::deUbicaciones($serviciosNombres);
        $gruposLeyenda = \App\Models\ServicioGrupo::with('servicios')->orderBy('orden')->orderBy('nombre')->get();

        // Solo si no está en ningún servicio: con filtros puestos, el cero es de ellos.
        $avisoSoloProa = $search !== '' && $serviciosPaginados->total() === 0 && $servicioNoExiste === null
            && ! $this->presencias(null, null)->whereIn('presencias.paciente_id', $this->pacientesQueCoinciden($search))->exists()
            ? $this->ordenesSinPaciente($search)
            : null;

        // ── Pacientes del servicio abierto ─────────────────────────────────
        $pacientesPaginados = null;
        $pacientes = collect();
        $microsPorPaciente = collect();
        $intervenciones = collect();
        $servinte = collect();
        $servinteCorte = null;

        if ($servicioSeleccionado) {
            $pacientesPaginados = $this->presencias($anio, $mes, $tipo)
                ->where('servicio', $servicioSeleccionado)
                ->when($search !== '', fn ($q) => $q->whereIn('presencias.paciente_id', $this->pacientesQueCoinciden($search)))
                ->groupBy('presencias.paciente_id')
                ->orderBy('presencias.paciente_id')
                ->select('presencias.paciente_id')
                ->paginate(20, pageName: 'pag')
                ->withQueryString();

            $ids = $pacientesPaginados->pluck('paciente_id');
            $fichas = Paciente::whereIn('id', $ids)->get()->keyBy('id');

            // Todas las muestras del paciente, no solo las de este servicio:
            // hacen falta para saber cuáles son de la misma hospitalización.
            $muestras = EpidemiologiaRegistro::whereIn('paciente_id', $ids)
                ->with('paciente')->orderByDesc('fecha_toma_muestra')->orderBy('id')->get()->groupBy('paciente_id');
            $dosis = Procedimiento::whereIn('paciente_id', $ids)
                ->orderBy('Fec_Sumistro')->orderBy('id')->get()->groupBy('paciente_id');
            $intervenciones = IntervencionProa::whereIn('id_deta_procedimiento', $dosis->flatten(1)->pluck('id'))
                ->get()->keyBy('id_deta_procedimiento');

            foreach ($ids as $id) {
                if ($fichas->has($id)) {
                    $pacientes[$id] = $this->armarPaciente(
                        $fichas[$id], $muestras->get($id, collect()), $dosis->get($id, collect()),
                        $intervenciones, $servicioSeleccionado, $anio, $mes
                    );
                }
            }

            // Cuántos microorganismos tiene cada paciente en total, no solo en
            // este servicio: decide si se ofrece copiarles los datos del paciente.
            // Un caso cuenta como uno aunque sus muestras traigan nombres distintos.
            $microsPorPaciente = $muestras->map(fn ($filas) => $filas->toBase()
                ->unique(fn ($f) => \App\Models\CasoMicroorganismo::claveBloque($f))->count());

            [$servinte, $servinteCorte] = $this->datosServinte($fichas);
        }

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

        return view('registros.index', [
            'microsPorPaciente'     => $microsPorPaciente,
            'serviciosPaginados'    => $serviciosPaginados,
            'pacientes'             => $pacientes,
            'search'                => $search,
            'intervenciones'        => $intervenciones,
            'catalogos'             => $catalogos,
            'servicioSeleccionado'  => $servicioSeleccionado,
            'servicioNoExiste'      => $servicioNoExiste,
            'avisoSoloProa'         => $avisoSoloProa,
            'anio'                  => $anio,
            'mes'                   => $mes,
            'tipo'                  => $tipo,
            'aniosDisponibles'      => $aniosDisponibles,
            'gruposServicio'        => $gruposServicio,
            'gruposLeyenda'         => $gruposLeyenda,
            'pacientesPaginados'    => $pacientesPaginados,
            // Datos recuperados de SERVINTE, indexados por paciente_id.
            'servinte'              => $servinte,
            'servinteCorte'         => $servinteCorte,
        ]);
    }

    /**
     * En qué servicios estuvo cada paciente: una fila por muestra y una por
     * orden de antibiótico. Es la única fuente de los conteos, los filtros y la
     * paginación; por eso el número de la tarjeta es el de la lista.
     *
     * Columnas: presencias.paciente_id, servicio y con_proa.paciente_id (null si
     * el paciente no tiene ningún antibiótico).
     */
    private function presencias($anio, $mes, string $tipo = 'todos'): Builder
    {
        $de = fn (string $tabla, string $servicio, string $fecha) => DB::table($tabla)
            ->whereNotNull('paciente_id')->whereNotNull($servicio)->where($servicio, '<>', '')
            ->when($anio, fn ($q) => $q->whereYear($fecha, $anio))
            ->when($mes, fn ($q) => $q->whereMonth($fecha, $mes))
            ->select('paciente_id', "{$servicio} as servicio");

        $antibioticos = fn ($q) => $q->where('es_antimicrobiano', true);

        return DB::query()
            ->fromSub(
                $de('seguimiento_microbiologico', 'ubicacion', 'fecha_toma_muestra')
                    ->unionAll($de('deta_procedimientos', 'Servicio', 'Fec_Sumistro')->tap($antibioticos)),
                'presencias'
            )
            ->leftJoinSub(
                DB::table('deta_procedimientos')->whereNotNull('paciente_id')->tap($antibioticos)->select('paciente_id')->distinct(),
                'con_proa', 'con_proa.paciente_id', '=', 'presencias.paciente_id'
            )
            ->when($tipo === 'proa', fn ($q) => $q->whereNotNull('con_proa.paciente_id'))
            ->when($tipo === 'epidemiologia', fn ($q) => $q->whereNull('con_proa.paciente_id'));
    }

    private function pacientesQueCoinciden(string $search): Builder
    {
        // Cada archivo puede traer el documento con puntos o ceros, y la ficha
        // guarda el del primero que llegó.
        $documentos = array_filter([$search, Identidad::documentoCruzable($search)]);

        return DB::table('pacientes')->select('id')->where(fn ($q) => $q
            ->where('nombre', 'like', "%{$search}%")
            ->orWhere('identificador_unico', 'like', "%{$search}%")
            ->orWhereIn('identificador_unico', $documentos)
            ->orWhereIn('id', DB::table('seguimiento_microbiologico')->whereIn('identificador_unico', $documentos)->whereNotNull('paciente_id')->select('paciente_id'))
            ->orWhereIn('id', DB::table('deta_procedimientos')->whereIn('Num_Ident', $documentos)->whereNotNull('paciente_id')->select('paciente_id'))
            ->orWhere('id_historia', 'like', "%{$search}%"));
    }

    /**
     * Órdenes de PROA que no aparecen en ningún servicio, para decir por qué al
     * buscarlas: las del formato anterior, que no creaba al paciente, y las que
     * llegaron sin sala.
     */
    private function ordenesSinPaciente(string $search): ?array
    {
        $orden = Procedimiento::where(fn ($q) => $q->whereNull('paciente_id')->orWhereNull('Servicio')->orWhere('Servicio', ''))
            ->where(fn ($q) => $q->where('Num_Ident', $search)
                ->when(ctype_digit($search), fn ($w) => $w->orWhere('Hist_Clinica', $search)))
            ->first(['paciente_id', 'Num_Ident', 'Medico_Trata', 'Nom_Sala']);

        return $orden ? [
            'documento' => $orden->Num_Ident ?: $search,
            'nombre'    => trim((string) $orden->Medico_Trata),
            'sala'      => $orden->Nom_Sala,
            'sin_sala'  => $orden->paciente_id !== null,
        ] : null;
    }

    /**
     * Lo que muestra la tarjeta de un paciente dentro de un servicio.
     *
     * @param  Collection  $muestras  todas las del paciente, la más reciente primero
     * @param  Collection  $dosis     todas sus órdenes, la más antigua primero
     */
    private function armarPaciente(Paciente $paciente, Collection $muestras, Collection $dosis,
                                   Collection $intervenciones, string $servicio, $anio, $mes): array
    {
        // El extracto de Servinte traía todas las órdenes del paciente. Solo los
        // antimicrobianos llevan curso: si no se separan, una jeringa abriría su
        // propio «curso» de 7 días.
        [$antibioticos, $otros] = $dosis->partition(fn ($p) => (bool) ($p->es_antimicrobiano ?? true));

        $hospitalizaciones = CruceFechas::hospitalizaciones($antibioticos);
        $porHospitalizacion = $muestras->groupBy(
            fn ($m) => CruceFechas::deMuestra($m->fecha_toma_muestra, $hospitalizaciones) ?? ''
        );

        $clave = Estandarizador::clave($servicio);
        $enPeriodo = fn ($fecha) => (! $anio && ! $mes) || ($fecha !== null
            && (! $anio || $fecha->year === (int) $anio) && (! $mes || $fecha->month === (int) $mes));

        $visibles = $muestras->filter(
            fn ($m) => Estandarizador::clave($m->ubicacion) === $clave && $enPeriodo($m->fecha_toma_muestra)
        );

        // Hospitalizaciones por las que el paciente está en este servicio, según
        // sus antibióticos. Una orden sin una fecha de ingreso válida no dice cuál es.
        // El filtro de fechas decide qué se muestra, no a qué hospitalización es.
        $formulados = $antibioticos->filter(fn ($d) => Estandarizador::clave($d->Servicio) === $clave);
        $clavesDe = fn ($ordenes) => $ordenes->map(fn ($d) => CruceFechas::claveDe($d))->unique()
            ->filter(fn ($k) => $k !== null && isset($hospitalizaciones[$k]));
        $todas = $clavesDe($formulados);
        $deEsta = $todas->flatMap(fn ($k) => $porHospitalizacion->get($k, collect()))->pluck('id');
        $sinSaber = $formulados->contains(fn ($d) => ! isset($hospitalizaciones[CruceFechas::claveDe($d) ?? '']));

        // Si una de esas hospitalizaciones no tiene muestras a la vista, se suman
        // las suyas: primero las de este servicio y, si no hay, las de otros. Son
        // las que explican el antibiótico, y una muestra de otra época en este
        // servicio no puede taparlas.
        $faltan = $clavesDe($formulados->filter(fn ($d) => $enPeriodo($d->Fec_Sumistro)))
            ->map(fn ($k) => $porHospitalizacion->get($k, collect()))
            ->filter(fn ($suyas) => $visibles->whereIn('id', $suyas->pluck('id'))->isEmpty())
            ->flatMap(function ($suyas) use ($clave) {
                $deAqui = $suyas->filter(fn ($m) => Estandarizador::clave($m->ubicacion) === $clave);

                return ($deAqui->isNotEmpty() ? $deAqui : $suyas)->pluck('id');
            });
        $visibles = $muestras->whereIn('id', $visibles->pluck('id')->merge($faltan));

        // Agrupar por antibiótico en MAYÚSCULA para que un mismo fármaco no
        // aparezca en varios bloques por diferencias de capitalización.
        $medicamentos = $antibioticos
            ->groupBy(fn ($p) => mb_strtoupper(trim((string) $p->Antimicrobiano), 'UTF-8'))
            ->map(function ($registros) use ($intervenciones, $porHospitalizacion) {
                $agrupados = ProaCursos::agrupar($registros, $intervenciones);
                $cursos = collect($agrupados)->flatMap(function ($curso) use ($porHospitalizacion, $intervenciones) {
                    $ingresos = $curso['dosis']->map(fn ($d) => CruceFechas::claveDe($d))->filter()->unique()->values();
                    $curso += [
                        'ingresos'  => $ingresos,
                        'muestras'  => $ingresos->flatMap(fn ($i) => $porHospitalizacion->get($i, collect()))->values(),
                        'adicional' => false,
                    ];

                    // Un archivo que llega tarde puede juntar dos cursos que ya tenían
                    // su intervención: se muestran las dos, ninguna se esconde.
                    $otras = $curso['dosis']->filter(
                        fn ($d) => $d->id !== $curso['representativa']->id && $intervenciones->has($d->id)
                    );

                    return [$curso, ...$otras->map(fn ($d) => ['representativa' => $d, 'adicional' => true] + $curso)->values()];
                })->all();

                return [
                    'cursos'     => $cursos,
                    'total'      => count($agrupados),
                    'registrado' => collect($cursos)->every(fn ($c) => $intervenciones->has($c['representativa']->id)),
                ];
            });

        return [
            'paciente'      => $paciente,
            'seguimientos'  => $visibles->values(),
            'tiene_micro'   => $visibles->isNotEmpty(),
            'sin_micro'     => $muestras->isEmpty(),
            // Servicios donde están las muestras que no se muestran aquí.
            'otras_muestras' => $visibles->isEmpty()
                ? $muestras->pluck('ubicacion')->filter()->unique()->values() : collect(),
            // Tomadas en otro servicio. No comparten formulario con las de aquí
            // aunque estén en el mismo caso: son de otra hospitalización.
            'de_otro_servicio' => $visibles->reject(fn ($m) => Estandarizador::clave($m->ubicacion) === $clave)->pluck('id')->flip(),
            // Falta una fecha para saber si las muestras son de esta hospitalización.
            'sin_relacionar' => $sinSaber || $muestras->contains(fn ($m) => ! $m->fecha_toma_muestra),
            // Muestras de este servicio que son de otra época que sus antibióticos.
            'de_otra_fecha' => $todas->isEmpty() || $sinSaber ? collect()
                : $visibles->filter(fn ($m) => $m->fecha_toma_muestra)->pluck('id')->diff($deEsta)->values(),
            'tiene_proa'    => $medicamentos->isNotEmpty(),
            'medicamentos'  => $medicamentos,
            // Los demás medicamentos e insumos, agrupados por nombre. Se muestran
            // aparte y plegados: son muchos y no llevan curso de tratamiento.
            'otros_medic'   => $otros->groupBy(fn ($p) => trim((string) $p->Antimicrobiano)),
            'total_otros'   => $otros->count(),
            // Epidemiología: completa si TODAS las muestras están registradas.
            'epi_completo'  => $visibles->every(fn ($m) => (bool) $m->registrado),
            // PROA: completo si cada curso tiene su intervención, que es una por curso.
            'proa_completo' => $medicamentos->isNotEmpty() && $medicamentos->every(fn ($m) => $m['registrado']),
        ];
    }

    /**
     * Datos de SERVINTE para la cabecera: historia clínica y último servicio
     * conocido. Si el paciente no está en el extracto cargado, queda explicado
     * como pendiente en vez de aparecer un guion sin motivo.
     *
     * @param  Collection<int, Paciente>  $pacientes
     * @return array{0: Collection, 1: ?string}  datos por paciente_id y fecha de corte
     */
    private function datosServinte(Collection $pacientes): array
    {
        $corte = DB::table('servintec_cargas')->where('estado', 'completada')->latest('id')->value('corte_hasta');
        if ($corte === null) {
            return [collect(), null];
        }

        $documentos = $pacientes->map(fn ($p) => Identidad::documentoCruzable($p->identificador_unico))->filter();
        $episodios = $documentos->isEmpty()
            ? collect()
            : DB::table('servintec_episodios')
                ->whereIn('documento_norm', $documentos->values()->unique()->all())
                ->orderByDesc('fecha_desde')
                ->get()
                ->groupBy('documento_norm');

        return [$documentos->map(function ($documento) use ($episodios) {
            $lista = $episodios->get($documento, collect());
            if ($lista->isEmpty()) {
                return ['motivo' => 'fuera_de_extracto'];
            }

            // El servicio solo existe si el episodio tiene movimientos
            // registrados (cubre ~17 % de las atenciones).
            $conServicio = $lista->firstWhere('servicio_actual', '!=', null);

            return [
                'motivo'     => $conServicio ? null : 'sin_servicio',
                'historia'   => $lista->pluck('historia')->filter()->first(),
                'servicio'   => $conServicio->servicio_actual ?? null,
                'abierto'    => (bool) ($conServicio->abierto_al_corte ?? false),
                'episodio'   => $conServicio->episodio ?? $lista->first()->episodio,
                'atenciones' => $lista->count(),
            ];
        }), $corte];
    }
}
