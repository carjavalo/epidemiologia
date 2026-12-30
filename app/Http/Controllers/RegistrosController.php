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
use App\Support\Identidad;
use App\Support\ProaCursos;
use App\Support\ResumenRegistros;
use App\Support\TableroRegistros;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RegistrosController extends Controller
{
    /** Cuántos de los últimos pacientes que abrió cada quien se recuerdan. */
    private const RECIENTES = 4;

    /**
     * Pacientes por servicio, con su microbiología y su PROA.
     *
     * Un paciente aparece en los servicios donde tuvo una muestra y en los que
     * tuvo una orden de antibiótico: puede venir solo de una de las dos bases.
     * Quién aparece, qué le falta y todos los números salen de TableroRegistros;
     * aquí se arma además la ficha del paciente abierto. Los dos bloques cuelgan
     * del mismo paciente por `paciente_id`; cuáles muestras son de la misma
     * hospitalización que un antibiótico lo decide CruceFechas.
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

        $resumen = ResumenRegistros::cargar();
        $tablero = new TableroRegistros($resumen, $request->query());
        $search = (string) $tablero->filtros['search'];

        // ── Paciente abierto ───────────────────────────────────────────────
        $pacienteId = $request->integer('paciente') ?: null;
        // Los avisos guardados llegan con el servicio y el documento: abren al
        // paciente. Mientras se escribe en el buscador no, que quitaría la lista.
        if ($pacienteId === null && $tablero->servicio !== null && ! $request->ajax()) {
            $pacienteId = $tablero->unicoPorDocumento();
        }
        $en = $request->query('en');
        $abierto = $pacienteId === null ? null : $tablero->abrir($pacienteId, is_string($en) ? $en : null);

        $pacientes = collect();
        $microsPorPaciente = collect();
        $intervenciones = collect();
        $servinte = collect();
        $servinteCorte = null;

        if ($abierto) {
            $ficha = Paciente::findOrFail($pacienteId);

            // Todas las muestras del paciente, no solo las de este servicio:
            // hacen falta para saber cuáles son de la misma hospitalización.
            $muestras = EpidemiologiaRegistro::where('paciente_id', $pacienteId)
                ->with('paciente')->orderByDesc('fecha_toma_muestra')->orderBy('id')->get();
            $dosis = Procedimiento::where('paciente_id', $pacienteId)
                ->orderBy('Fec_Sumistro')->orderBy('id')->get();
            $intervenciones = IntervencionProa::whereIn('id_deta_procedimiento', $dosis->pluck('id'))
                ->get()->keyBy('id_deta_procedimiento');

            $pacientes[$pacienteId] = $this->armarPaciente(
                $ficha, $muestras, $dosis, $intervenciones, $abierto['servicio'], $abierto['entra']
            );

            // Cuántos microorganismos tiene el paciente en total, no solo en
            // este servicio: decide si se ofrece copiarles los datos del paciente.
            // Un caso cuenta como uno aunque sus muestras traigan nombres distintos.
            $microsPorPaciente[$pacienteId] = $muestras->toBase()
                ->unique(fn ($f) => \App\Models\CasoMicroorganismo::claveBloque($f))->count();

            [$servinte, $servinteCorte] = $this->datosServinte(collect([$pacienteId => $ficha]));
            $this->recordar($pacienteId, $abierto['servicio']);
        }

        // Solo si nadie coincide: con filtros puestos, el cero es de ellos.
        $avisoSoloProa = $search !== '' && $tablero->nivel === 0 ? $this->ordenesSinPaciente($search) : null;

        // Desplegado en la lista de su servicio: se responde solo la ficha, y las
        // listas de diagnósticos la primera vez.
        $enBloque = $abierto !== null && $request->ajax() && $request->has('bloque');

        $sinNada = array_filter($tablero->filtros) === [] && $tablero->servicioNoExiste === null;

        // ── Catálogos para los formularios de la ficha ─────────────────────
        $catalogos = ! $abierto ? [] : [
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
            // Catálogo CIE-10 para el buscador de diagnóstico.
            'diagnosticos'        => $enBloque && ! $request->has('dx') ? []
                : Diagnostico::orderBy('codigo')->get(['codigo', 'descripcion']),
        ];

        $vista = view('registros.index', [
            'tablero'               => $tablero,
            'pacientesPaginados'    => $tablero->pagina($request->integer('pag', 1)),
            'aniosDisponibles'      => array_keys($resumen->periodos()),
            'recientes'             => $sinNada && ! $abierto ? $tablero->recientes($this->recientes()) : [],
            'avisoSoloProa'         => $avisoSoloProa,
            // Un aviso o un enlace guardado con el número de un paciente que se borró.
            'pacienteNoEsta'        => $pacienteId !== null && $abierto === null,
            // Ficha: dónde queda en la lista y sus datos.
            'abierto'               => $abierto,
            'enBloque'              => $enBloque,
            'pacientes'             => $pacientes,
            'microsPorPaciente'     => $microsPorPaciente,
            'intervenciones'        => $intervenciones,
            'catalogos'             => $catalogos,
            // Datos recuperados de SERVINTE, indexados por paciente_id.
            'servinte'              => $servinte,
            'servinteCorte'         => $servinteCorte,
        ]);

        return $enBloque ? $vista->fragment('ficha') : $vista;
    }

    /**
     * Los últimos pacientes que abrió quien está en la página. Se guarda solo su
     * número interno y el servicio, en el servidor: en el navegador quedarían a la
     * vista del siguiente que use el computador.
     *
     * @return array<int, string>  id de paciente => servicio, el más reciente primero
     */
    private function recientes(): array
    {
        $guardados = Cache::get('registros.recientes.' . auth()->id());

        return is_array($guardados) ? $guardados : [];
    }

    private function recordar(int $pacienteId, string $servicio): void
    {
        $lista = [$pacienteId => $servicio] + $this->recientes();
        // Se quita la anterior por si a la tabla le falta la llave: ver ResumenRegistros::guardar().
        Cache::forget('registros.recientes.' . auth()->id());
        Cache::put('registros.recientes.' . auth()->id(), array_slice($lista, 0, self::RECIENTES, true), now()->addDays(15));
    }

    /**
     * Órdenes de PROA que no aparecen en ningún servicio, para decir por qué al
     * buscarlas: las del formato anterior, que no creaba al paciente, y las que
     * llegaron sin sala.
     */
    private function ordenesSinPaciente(string $search): ?array
    {
        // El documento puede venir con puntos o ceros, en la orden o en lo escrito.
        $documentos = array_values(array_unique(array_filter([$search, Identidad::documentoCruzable($search)])));

        $orden = Procedimiento::where(fn ($q) => $q->whereNull('paciente_id')->orWhereNull('Servicio')->orWhere('Servicio', ''))
            ->where(fn ($q) => $q->whereIn('Num_Ident', $documentos)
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
     * @param  \Closure  $entra  si una fecha (Y-m-d) está en el periodo elegido
     */
    private function armarPaciente(Paciente $paciente, Collection $muestras, Collection $dosis,
                                   Collection $intervenciones, string $servicio, \Closure $entra): array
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

        // Hospitalizaciones por las que el paciente está en este servicio, según
        // sus antibióticos. Una orden sin una fecha de ingreso válida no dice cuál es.
        $formulados = $antibioticos->filter(fn ($d) => Estandarizador::clave($d->Servicio) === $clave);
        $todas = $formulados->map(fn ($d) => CruceFechas::claveDe($d))->unique()
            ->filter(fn ($k) => $k !== null && isset($hospitalizaciones[$k]));
        $deEsta = $todas->flatMap(fn ($k) => $porHospitalizacion->get($k, collect()))->pluck('id');
        $sinSaber = $formulados->contains(fn ($d) => ! isset($hospitalizaciones[CruceFechas::claveDe($d) ?? '']));

        // La misma regla con que se cuenta lo que falta en la lista. La fecha
        // elegida decide qué se muestra, no a qué hospitalización es.
        $visibles = $muestras->whereIn('id', array_keys(ResumenRegistros::visibles(
            $muestras->map(fn ($m) => [
                'id'    => $m->id,
                'serv'  => Estandarizador::clave($m->ubicacion),
                'fecha' => $m->fecha_toma_muestra?->format('Y-m-d'),
                'hosp'  => CruceFechas::deMuestra($m->fecha_toma_muestra, $hospitalizaciones),
            ])->all(),
            $formulados->map(fn ($d) => [
                'serv'  => $clave,
                'fecha' => $d->Fec_Sumistro?->format('Y-m-d'),
                'hosp'  => $todas->contains($k = CruceFechas::claveDe($d)) ? $k : null,
            ])->all(),
            $clave, $entra
        )));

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
