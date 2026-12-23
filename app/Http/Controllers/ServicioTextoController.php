<?php

namespace App\Http\Controllers;

use App\Models\Equivalencia;
use App\Models\Servicio;
use App\Support\Estandarizador;
use App\Support\TextosServicio;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Vincular los textos que llegan en los archivos con su servicio, desde la
 * pantalla de Servicios.
 */
class ServicioTextoController extends Controller
{
    /** Uno o varios textos, cada uno con el servicio al que va. */
    public function store(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'vinculos'               => ['required', 'array', 'max:500'],
            'vinculos.*.texto'       => ['required', 'string', 'max:190'],
            'vinculos.*.servicio_id' => ['required', 'integer', 'exists:servicios,id'],
        ], [
            'vinculos.required'               => 'Elige al menos un texto para vincular.',
            'vinculos.*.servicio_id.required' => 'Elige el servicio de cada texto.',
            'vinculos.*.servicio_id.exists'   => 'El servicio elegido ya no existe.',
        ]);

        $servicios = Servicio::findMany(array_column($datos['vinculos'], 'servicio_id'))->keyBy('id');

        try {
            $registros = DB::transaction(fn () => collect($datos['vinculos'])
                ->sum(fn ($v) => TextosServicio::vincular($v['texto'], $servicios[$v['servicio_id']])));
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', 'No se vinculó nada: ' . $e->getMessage());
        }

        $n = count($datos['vinculos']);

        return back()->with('success', ($n === 1
                ? "«{$datos['vinculos'][array_key_first($datos['vinculos'])]['texto']}» quedó vinculado a «{$servicios->first()->nombre}»."
                : "{$n} textos vinculados.")
            . self::frase($registros));
    }

    /** Actualiza los registros que siguen mostrando un texto ya vinculado. */
    public function aplicar(): RedirectResponse
    {
        $n = TextosServicio::aplicarPendientes();

        return back()->with('success', $n === 0
            ? 'No había registros por actualizar.'
            : number_format($n, 0, ',', '.') . ($n === 1 ? ' registro muestra' : ' registros muestran') . ' ahora el nombre del catálogo.');
    }

    public function destroy(Equivalencia $equivalencia): RedirectResponse
    {
        abort_unless($equivalencia->catalogo === Equivalencia::CATALOGO_SERVICIO, 404);

        if ($equivalencia->clave === Estandarizador::clave($equivalencia->valor)) {
            return back()->with('error', 'Ese texto es el nombre del servicio: no se puede quitar.');
        }

        $n = TextosServicio::quitar($equivalencia);

        return back()->with('success', "«{$equivalencia->texto_crudo}» ya no está vinculado a «{$equivalencia->valor}»."
            . ($n > 0 ? ' ' . number_format($n, 0, ',', '.') . ($n === 1 ? ' registro volvió' : ' registros volvieron') . ' a mostrar el texto original.' : ''));
    }

    private static function frase(int $n): string
    {
        return $n === 0 ? '' : ' Se ' . ($n === 1 ? 'actualizó 1 registro' : 'actualizaron ' . number_format($n, 0, ',', '.') . ' registros') . ' ya cargados.';
    }
}
