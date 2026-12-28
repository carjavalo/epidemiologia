<?php

namespace App\Http\Controllers;

use App\Models\Actividad;
use App\Models\IntervencionProa;
use App\Models\Procedimiento;
use App\Support\ReflejoProa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IntervencionProaController extends Controller
{
    /**
     * Guarda o actualiza una intervención PROA y la copia en la muestra de la
     * misma hospitalización, si el paciente tiene (ver App\Support\ReflejoProa).
     */
    public function guardar(Request $request)
    {
        $request->validate([
            'id_deta_procedimiento' => 'required|integer|exists:deta_procedimientos,id',
            'via_aplicacion'        => 'nullable|string|max:100',
        ]);

        // La vía de administración vive en deta_procedimientos (no en
        // intervenciones_proa). Se persiste aparte para no romper el
        // updateOrCreate de la intervención.
        $viaAplicacion = $request->input('via_aplicacion');

        $datos = $request->only([
            'id_deta_procedimiento',
            'mes', 'fecha_intervencion', 'fecha_inicio_antibiotico',
            'dosis_suministrada',
            'id_sis_internacional', 'id_frecuencia', 'id_perfil_antimicrobiano',
            'id_esp_tratante', 'id_diag_infeccioso',
            'dosis_adecuada', 'fecha_fin_antibiotico', 'tiempo_tratamiento',
            'duracion_adecuada',
            'cultivo_previo', 'fecha_muestra',
            'id_tipo_muestra', 'id_resultado', 'id_microorganismo', 'id_pantimicrobiano',
            'solicitudes_pruebas', 'oportunidad_reporte',
            'id_indicacion_terapia', 'id_tratamiento',
            'valoracion_grupo1', 'valoracion_uci', 'fecha_valoracion',
            'ajuste_prescripcion', 'adherencia_proa', 'adherencia_guias',
            'razon_no_adherencia',
            'caso_cerrado', 'mortalidad', 'observacion',
        ]);

        $fks = [
            'id_sis_internacional', 'id_frecuencia', 'id_perfil_antimicrobiano',
            'id_esp_tratante', 'id_diag_infeccioso', 'id_tipo_muestra',
            'id_resultado', 'id_microorganismo', 'id_pantimicrobiano',
            'id_indicacion_terapia', 'id_tratamiento',
        ];
        foreach ($fks as $fk) {
            if (empty($datos[$fk])) {
                $datos[$fk] = null;
            }
        }

        // Control de edición. Un básico queda bloqueado tras registrar, salvo
        // que tenga el permiso "puede editar registros" (o sea admin).
        $esAdmin = optional($request->user())->esAdmin();
        $puedeEditar = (bool) optional($request->user())->puedeEditarProa();
        $existente = IntervencionProa::where('id_deta_procedimiento', $datos['id_deta_procedimiento'])->first();
        if (!$puedeEditar && $existente && $existente->edicion_bloqueada) {
            return response()->json([
                'success' => false,
                'message' => 'Esta intervención PROA ya fue registrada. No tienes permiso para modificarla.',
            ], 403);
        }

        $intervencion = DB::transaction(function () use ($datos, $viaAplicacion, $request) {
            $interv = IntervencionProa::updateOrCreate(
                ['id_deta_procedimiento' => $datos['id_deta_procedimiento']],
                $datos
            );

            // Guardar la vía de administración en la dosis (deta_procedimientos),
            // para que persista y se refleje en el seguimiento.
            if ($request->has('via_aplicacion')) {
                Procedimiento::where('id', $datos['id_deta_procedimiento'])
                    ->update(['Via_Aplicacion' => $viaAplicacion]);
            }

            $paciente = Procedimiento::whereKey($interv->id_deta_procedimiento)->value('paciente_id');
            if ($paciente !== null) {
                ReflejoProa::dePacientes([$paciente], $interv->id);
            }

            return $interv;
        });

        // Si lo guardó un usuario básico, se bloquea para futuras ediciones suyas.
        if (!$esAdmin) {
            $intervencion->update(['edicion_bloqueada' => true]);
        }

        // Trazabilidad: registrar la actividad del usuario
        $proc = Procedimiento::find($datos['id_deta_procedimiento']);
        Actividad::registrar([
            'tipo'             => 'proa',
            'accion'           => $intervencion->wasRecentlyCreated ? 'crear' : 'actualizar',
            'descripcion'      => 'Intervención PROA'
                                  . ($proc && $proc->Antimicrobiano ? ' — ' . $proc->Antimicrobiano : ''),
            'referencia_tabla' => 'intervenciones_proa',
            'referencia_id'    => $intervencion->id,
            'paciente'         => $proc ? ('Doc. ' . $proc->Num_Ident . ($proc->Hist_Clinica ? ' · HC ' . $proc->Hist_Clinica : '')) : null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Intervención guardada correctamente.',
            'id'      => $intervencion->id,
        ]);
    }

    public function obtener($idDetaProcedimiento)
    {
        $intervencion = IntervencionProa::where('id_deta_procedimiento', $idDetaProcedimiento)->first();
        return response()->json(['success' => true, 'data' => $intervencion]);
    }
}
