<?php

namespace App\Http\Controllers;

use App\Models\Servicio;
use App\Models\ServicioGrupo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Grupos de clasificación de servicios: nombre, color y qué servicios los
 * forman. Se administran desde la pantalla de Servicios (pestaña «Grupos»).
 */
class ServicioGrupoController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), ServicioGrupo::rules(), ServicioGrupo::messages());
        if ($validator->fails()) {
            return $this->volver()->withErrors($validator)->withInput();
        }

        $grupo = ServicioGrupo::create([
            'nombre' => $this->nombre($request),
            'color'  => $request->input('color'),
            'orden'  => (int) ServicioGrupo::max('orden') + 1,
        ]);

        // La lista de servicios se abre sola: es lo que sigue.
        return $this->volver()->with('success', 'Grupo creado. Marca los servicios que lo forman.')->with('abrir_grupo', $grupo->id);
    }

    public function update(Request $request, ServicioGrupo $grupo): RedirectResponse
    {
        $validator = Validator::make($request->all(), ServicioGrupo::rules($grupo->id), ServicioGrupo::messages());
        if ($validator->fails()) {
            return $this->volver()->withErrors($validator)->withInput();
        }

        $grupo->update([
            'nombre' => $this->nombre($request),
            'color'  => $request->input('color'),
        ]);

        return $this->volver()->with('success', "Grupo «{$grupo->etiqueta()}» actualizado.")
            ->with('abrir_grupo', $request->boolean('abrir_servicios') ? $grupo->id : null);
    }

    /**
     * Agrega y quita servicios del grupo. Un servicio está en un solo grupo: el
     * que venía de otro se cambia a este.
     *
     * Llega solo lo que cambió, no la lista completa: así no se deshace lo que
     * otra persona haya movido mientras la ventana estaba abierta.
     */
    public function servicios(Request $request, ServicioGrupo $grupo): RedirectResponse
    {
        $datos = $request->validate([
            'agregar'   => ['array'],
            'agregar.*' => ['integer'],
            'quitar'    => ['array'],
            'quitar.*'  => ['integer'],
        ]);

        [$quitados, $agregados] = DB::transaction(fn () => [
            Servicio::where('grupo_id', $grupo->id)->whereIn('id', $datos['quitar'] ?? [])->update(['grupo_id' => null]),
            Servicio::where(fn ($q) => $q->whereNull('grupo_id')->orWhere('grupo_id', '<>', $grupo->id))
                ->whereIn('id', $datos['agregar'] ?? [])->update(['grupo_id' => $grupo->id]),
        ]);

        $hecho = implode(' y ', array_filter([
            $agregados > 0 ? "{$agregados} servicio(s) agregado(s)" : null,
            $quitados > 0 ? "{$quitados} servicio(s) quitado(s)" : null,
        ]));

        return $this->volver()->with('success', "Grupo «{$grupo->etiqueta()}»: " . ($hecho ?: 'no hubo cambios') . '.');
    }

    public function destroy(ServicioGrupo $grupo): RedirectResponse
    {
        $n = $grupo->servicios()->count();
        $etiqueta = $grupo->etiqueta();
        $grupo->delete(); // los servicios quedan sin grupo (nullOnDelete)

        return $this->volver()->with('success', "Grupo «{$etiqueta}» eliminado."
            . ($n > 0 ? " Sus {$n} servicio(s) quedaron sin grupo." : ''));
    }

    /** El nombre es opcional: en blanco, el grupo queda solo con su color. */
    private function nombre(Request $request): ?string
    {
        $nombre = trim((string) $request->input('nombre'));

        return $nombre === '' ? null : $nombre;
    }

    private function volver(): RedirectResponse
    {
        return redirect()->route('servicios.index', ['vista' => 'grupos']);
    }
}
