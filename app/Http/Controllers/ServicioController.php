<?php

namespace App\Http\Controllers;

use App\Models\Servicio;
use App\Models\ServicioGrupo;
use App\Support\Estandarizador;
use App\Support\TextosServicio;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Catálogo de servicios (ubicaciones estandarizadas del hospital).
 */
class ServicioController extends Controller
{
    /** Pestañas de la pantalla: el catálogo, los textos que llegan y los grupos. */
    private const VISTAS = ['servicios', 'textos', 'grupos'];

    public function index(Request $request): View
    {
        $vista = in_array($request->input('vista'), self::VISTAS, true) ? $request->input('vista') : 'servicios';
        $textos = TextosServicio::todos();
        $grupos = ServicioGrupo::with('servicios')->withCount('servicios')->orderBy('orden')->orderBy('nombre')->get();

        // Un texto también encuentra su servicio: buscar «C. EXT» trae Consulta Externa.
        $q = trim((string) $request->input('q'));
        $porTexto = $q === '' ? [] : $textos->filter(fn ($t) => $this->contiene($t['texto'], $q))->pluck('servicio')->filter()->all();

        $servicios = Servicio::query()
            ->with('grupo.servicios')
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->search($q)->orWhereIn('nombre', $porTexto)))
            ->when($request->input('grupo') === 'sin', fn ($q) => $q->whereNull('grupo_id'))
            ->when(ctype_digit((string) $request->input('grupo')), fn ($q) => $q->where('grupo_id', (int) $request->input('grupo')))
            ->orderBy('nombre')
            ->paginate(25)
            ->withQueryString();

        $catalogo = Servicio::orderBy('nombre')->pluck('nombre', 'id');
        $sinVincular = $textos->whereNull('servicio');

        return view('servicios.index', [
            'vista'           => $vista,
            'servicios'       => $servicios,
            'grupos'          => $grupos,
            'catalogo'        => $catalogo,
            // Para la ventana «Agregar servicios» de cada grupo.
            'gruposJson'      => $grupos->map(fn (ServicioGrupo $g) => [
                'id'        => $g->id,
                'etiqueta'  => $g->etiqueta(),
                'color'     => $g->color,
                'servicios' => $g->servicios->pluck('id'),
            ])->values(),
            'textosDe'        => $textos->whereNotNull('servicio')->sortBy('texto')->groupBy('servicio'),
            // Para la ventana «Vincular texto», con la sugerencia de los que faltan.
            'textosJson'      => $textos->map(fn ($t) => $t + [
                'sugerencia' => $t['servicio'] === null ? TextosServicio::sugerir($t['texto'], $catalogo) : null,
            ])->values(),
            'nSinVincular'    => $sinVincular->count(),
            'nRegSinVincular' => $sinVincular->sum('registros'),
            'nPorActualizar'  => $textos->where('pendientes', '>', 0)->count(),
            'nRegPendientes'  => $textos->sum('pendientes'),
            'nTextos'         => $textos->count(),
            'filasTextos'     => $vista === 'textos' ? $this->paginarTextos($textos, $catalogo, $request) : null,
            'estado'          => $this->estado($request),
        ]);
    }

    private function estado(Request $request): string
    {
        return in_array($request->input('estado'), ['sin', 'actualizar'], true) ? $request->input('estado') : 'todos';
    }

    /** La pestaña «Textos que llegan», filtrada y con la sugerencia de cada fila. */
    private function paginarTextos(Collection $textos, Collection $catalogo, Request $request): LengthAwarePaginator
    {
        $q = trim((string) $request->input('q'));
        $filas = $textos
            ->when($this->estado($request) === 'sin', fn ($c) => $c->whereNull('servicio'))
            ->when($this->estado($request) === 'actualizar', fn ($c) => $c->where('pendientes', '>', 0))
            ->when($q !== '', fn ($c) => $c->filter(
                fn ($t) => $this->contiene($t['texto'], $q) || $this->contiene((string) $t['servicio'], $q)
            ))
            ->values();

        $pagina = LengthAwarePaginator::resolveCurrentPage();
        $ids = $catalogo->flip();

        return new LengthAwarePaginator(
            $filas->forPage($pagina, 30)->map(fn ($t) => $t + [
                'servicio_id' => $ids[$t['servicio']] ?? null,
                'sugerencia'  => $t['servicio'] === null ? TextosServicio::sugerir($t['texto'], $catalogo) : null,
            ])->values(),
            $filas->count(),
            30,
            $pagina,
            ['path' => $request->url(), 'query' => $request->query()]
        );
    }

    private function contiene(string $texto, string $busqueda): bool
    {
        $clave = Estandarizador::clave($busqueda);

        return $clave !== '' && str_contains(Estandarizador::clave($texto), $clave);
    }

    public function create(): View
    {
        return view('servicios.create', ['grupos' => $this->grupos()]);
    }

    public function store(Request $request): RedirectResponse
    {
        try {
            $validator = Validator::make($request->all(), Servicio::rules(), Servicio::messages());

            if ($validator->fails()) {
                return redirect()->back()->withErrors($validator)->withInput();
            }

            TextosServicio::reconocerNombres(Servicio::create($this->datos($request)));

            return redirect()->route('servicios.index')->with('success', 'Servicio creado correctamente.');
        } catch (Exception $e) {
            Log::error('Error en ServicioController@store: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error al crear el servicio: ' . $e->getMessage())->withInput();
        }
    }

    public function show(Servicio $servicio): View
    {
        $servicio->load('grupo');

        return view('servicios.show', [
            'servicio'  => $servicio,
            'textos'    => TextosServicio::todos()->where('servicio', $servicio->nombre)->sortBy('texto'),
            'registros' => TextosServicio::registrosDe($servicio),
        ]);
    }

    public function edit(Servicio $servicio): View
    {
        return view('servicios.edit', ['servicio' => $servicio, 'grupos' => $this->grupos()]);
    }

    public function update(Request $request, Servicio $servicio): RedirectResponse
    {
        try {
            $validator = Validator::make($request->all(), Servicio::rules($servicio->id), Servicio::messages());

            if ($validator->fails()) {
                return redirect()->back()->withErrors($validator)->withInput();
            }

            $n = DB::transaction(function () use ($request, $servicio) {
                $anterior = $servicio->nombre;
                $servicio->update($this->datos($request));

                // Si cambió el nombre, sus textos y sus registros se van con él.
                return $anterior !== $servicio->nombre ? TextosServicio::renombrar($anterior, $servicio) : 0;
            });

            return redirect()->route('servicios.index')->with('success', 'Servicio actualizado correctamente.'
                . ($n > 0 ? " {$n} registro(s) muestran ya el nombre nuevo." : ''));
        } catch (Exception $e) {
            Log::error('Error en ServicioController@update: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error al actualizar el servicio: ' . $e->getMessage())->withInput();
        }
    }

    public function destroy(Servicio $servicio): JsonResponse|RedirectResponse
    {
        try {
            $textos = TextosServicio::todos()->where('servicio', $servicio->nombre)->where('propio', false)->count();
            $registros = TextosServicio::registrosDe($servicio);

            if ($textos > 0 || $registros > 0) {
                $mensaje = "No se puede eliminar «{$servicio->nombre}»: tiene {$registros} registro(s) y {$textos} texto(s) vinculados. "
                    . 'Vincula antes sus textos a otro servicio.';

                return request()->ajax()
                    ? response()->json(['success' => false, 'message' => $mensaje], 422)
                    : redirect()->route('servicios.index')->with('error', $mensaje);
            }

            $servicio->equivalencias()->get()->each->delete(); // solo queda la de su propio nombre
            $servicio->delete();

            return request()->ajax()
                ? response()->json(['success' => true, 'message' => 'Servicio eliminado correctamente.'])
                : redirect()->route('servicios.index')->with('success', 'Servicio eliminado correctamente.');
        } catch (Exception $e) {
            Log::error('Error en ServicioController@destroy: ' . $e->getMessage());

            return request()->ajax()
                ? response()->json(['success' => false, 'message' => 'Error al eliminar: ' . $e->getMessage()], 500)
                : redirect()->route('servicios.index')->with('error', 'Error al eliminar el servicio: ' . $e->getMessage());
        }
    }

    /** Nombre y grupo del formulario; «Sin grupo» llega vacío y se guarda null. */
    private function datos(Request $request): array
    {
        return [
            'nombre'   => $request->input('nombre'),
            'grupo_id' => $request->filled('grupo_id') ? (int) $request->input('grupo_id') : null,
        ];
    }

    private function grupos()
    {
        return ServicioGrupo::with('servicios')->orderBy('orden')->orderBy('nombre')->get();
    }
}
