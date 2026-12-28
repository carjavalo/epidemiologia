<?php

namespace App\Http\Controllers;

use App\Models\Actividad;
use App\Models\EncabezadoProcedimiento;
use App\Models\IntervencionProa;
use App\Models\Paciente;
use App\Models\Procedimiento;
use App\Support\MaestroPacientes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;

class ProcedimientoController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $procedimientos = EncabezadoProcedimiento::orderBy('fecha_procedimiento', 'desc')->paginate(10);
        $totalPacientes = Paciente::count();
        $totalSeguimientos = \App\Models\EpidemiologiaRegistro::count();
        $totalDetallesProa = Procedimiento::count();
        $totalIntervenciones = IntervencionProa::count();
        // Cuántos de esos pacientes tienen datos en cada base.
        $pacientesMicro = Paciente::has('seguimientos')->count();
        $pacientesProa = Paciente::has('dosis')->count();

        // Catálogos del formulario de registro manual.
        $manual = [
            'servicios'       => \App\Models\Servicio::with('grupo')->orderBy('nombre')->get(),
            'tiposMuestra'    => \App\Models\TipMuestra::orderBy('descripcion')->pluck('descripcion'),
            // Los nombres tal como llegan del laboratorio, los más usados primero,
            // más los del catálogo: así se escriben igual que en el archivo.
            'microorganismos' => \App\Models\EpidemiologiaRegistro::query()
                ->whereNotNull('microorganismo')->where('microorganismo', '<>', '')
                ->groupBy('microorganismo')->orderByRaw('COUNT(*) DESC')->limit(400)
                ->pluck('microorganismo')
                ->merge(\App\Models\Microorganismo::pluck('descripcion'))
                ->map(fn ($m) => trim($m))->unique(fn ($m) => mb_strtolower($m))->sort()->values(),
            'tiposDocumento'  => \App\Http\Controllers\RegistroManualController::TIPOS_DOCUMENTO,
            'sedes'           => \App\Http\Controllers\RegistroManualController::SEDES,
            'puede'           => (bool) auth()->user()?->puedeEditarEpidemiologia(),
        ];

        return view('procedimientos.index', compact(
            'procedimientos', 'totalPacientes', 'totalSeguimientos',
            'totalDetallesProa', 'totalIntervenciones', 'pacientesMicro', 'pacientesProa', 'manual'
        ));
    }

    /**
     * Vacía por completo la base de PROA: intervenciones, detalles, lotes y los
     * pacientes que solo existían por ella.
     * Acción destructiva e irreversible; solo administradores (ver rutas).
     */
    public function vaciarProa()
    {
        try {
            $detalles       = Procedimiento::count();
            $intervenciones = IntervencionProa::count();
            $lotes          = EncabezadoProcedimiento::count();

            $pacientes = DB::transaction(function () {
                $suyos = Procedimiento::whereNotNull('paciente_id')->distinct()->pluck('paciente_id')->all();
                // Las intervenciones referencian los detalles; los detalles al lote.
                IntervencionProa::query()->delete();
                Procedimiento::query()->delete();
                EncabezadoProcedimiento::query()->delete();

                return MaestroPacientes::trasBorrarOrdenes($suyos);
            });

            Actividad::registrar([
                'tipo'        => 'importacion',
                'accion'      => 'vaciar',
                'descripcion' => "Vació la base de PROA: {$detalles} detalle(s), {$intervenciones} intervención(es), {$lotes} lote(s) y {$pacientes} paciente(s) que solo tenían PROA eliminados.",
            ]);

            return redirect()->route('procedimientos.index')->with(
                'success',
                "Base de PROA vaciada: se eliminaron {$detalles} detalle(s), {$intervenciones} intervención(es), {$lotes} lote(s) y {$pacientes} paciente(s) que solo tenían PROA."
            );
        } catch (\Exception $e) {
            Log::error('Error vaciando PROA: ' . $e->getMessage());

            return redirect()->route('procedimientos.index')->with('error', 'No se pudo vaciar la base de PROA: ' . $e->getMessage());
        }
    }




    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $procedimiento = EncabezadoProcedimiento::with('detalles')->findOrFail($id);
        return view('procedimientos.show', compact('procedimiento'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $procedimiento = EncabezadoProcedimiento::findOrFail($id);
        return view('procedimientos.edit', compact('procedimiento'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $validator = Validator::make($request->all(), [
            'fecha_procedimiento' => 'required|date',
            'Nom_procedimiento' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return redirect()->route('procedimientos.edit', $id)
                        ->withErrors($validator)
                        ->withInput();
        }

        $procedimiento = EncabezadoProcedimiento::findOrFail($id);
        $procedimiento->update($request->all());

        return redirect()->route('procedimientos.index')
                        ->with('success', 'Procedimiento actualizado exitosamente');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        try {
            DB::beginTransaction();

            $procedimiento = EncabezadoProcedimiento::findOrFail($id);

            $suyos = Procedimiento::where('id_procedi', $id)->whereNotNull('paciente_id')
                ->distinct()->pluck('paciente_id')->all();
            // Las intervenciones no tienen llave hacia la orden: si no se borran
            // aquí quedan sueltas.
            $intervenciones = IntervencionProa::whereIn(
                'id_deta_procedimiento', Procedimiento::where('id_procedi', $id)->select('id')
            )->delete();
            $ordenes = Procedimiento::where('id_procedi', $id)->delete();
            $procedimiento->delete();
            $pacientes = MaestroPacientes::trasBorrarOrdenes($suyos);

            DB::commit();

            $borrado = "{$ordenes} orden(es), {$intervenciones} intervención(es) y {$pacientes} paciente(s) que solo tenían esas órdenes";
            Actividad::registrar([
                'tipo'        => 'importacion',
                'accion'      => 'eliminar',
                'descripcion' => mb_substr("Eliminó «{$procedimiento->Nom_procedimiento}»: {$borrado}.", 0, 500),
            ]);

            return redirect()->route('procedimientos.index')
                        ->with('success', "Procedimiento eliminado con {$borrado}. Si otro archivo cargado también traía esas órdenes, vuelve a subirlo para recuperarlas.");
        } catch (\Exception $e) {
            DB::rollBack();
            
            return redirect()->route('procedimientos.index')
                        ->with('error', 'Error al eliminar el procedimiento: ' . $e->getMessage());
        }
    }

    /**
     * Inserta datos de procedimiento en formato pipe (|)
     * 
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function insertarDetalle(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'data_pipe' => 'required|string',
            'id_procedimiento' => 'nullable|exists:encabezados_procedimientos,id_procedimiento'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Datos inválidos',
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();
        
        try {
            $dataPipe = $request->data_pipe;
            $idProcedimiento = $request->id_procedimiento;
            
            // Si no se proporciona un id_procedimiento, crear uno nuevo
            if (empty($idProcedimiento)) {
                $encabezado = EncabezadoProcedimiento::create([
                    'fecha_procedimiento' => now(),
                    'Nom_procedimiento' => 'Procedimiento Automático ' . date('Y-m-d H:i:s')
                ]);
                $idProcedimiento = $encabezado->id_procedimiento;
            }
            
            // Procesar los datos en formato pipe
            $procedimiento = Procedimiento::insertarDesdeFormatoPipe($dataPipe, $idProcedimiento);
            
            DB::commit();
            
            return response()->json([
                'success' => true,
                'message' => 'Datos insertados correctamente',
                'data' => [
                    'id_procedimiento' => $idProcedimiento,
                    'id_detalle' => $procedimiento->id
                ]
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            
            Log::error('Error al insertar datos en formato pipe: ' . $e->getMessage());
            Log::error($e->getTraceAsString());
            
            return response()->json([
                'success' => false,
                'message' => 'Error al insertar los datos: ' . $e->getMessage()
            ], 500);
        }
    }
}
