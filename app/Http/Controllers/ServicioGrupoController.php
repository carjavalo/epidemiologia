<?php

namespace App\Http\Controllers;

use App\Models\ServicioGrupo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Grupos de clasificación de servicios: nombre y color. Se administran desde
 * la pantalla de Servicios (pestaña «Grupos»).
 */
class ServicioGrupoController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), ServicioGrupo::rules(), ServicioGrupo::messages());
        if ($validator->fails()) {
            return $this->volver()->withErrors($validator)->withInput();
        }

        ServicioGrupo::create([
            'nombre' => $this->nombre($request),
            'color'  => $request->input('color'),
            'orden'  => (int) ServicioGrupo::max('orden') + 1,
        ]);

        return $this->volver()->with('success', 'Grupo creado. Ahora puedes asignarle servicios.');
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

        return $this->volver()->with('success', "Grupo «{$grupo->etiqueta()}» actualizado.");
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
