<?php

namespace App\Http\Controllers;

use App\Models\Actividad;
use App\Models\CasoMicroorganismo;
use App\Models\EpidemiologiaRegistro;
use App\Models\Paciente;
use App\Support\CruceFechas;
use App\Support\ReflejoProa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EpidemiologiaController extends Controller
{
    /**
     * Campos propios de cada muestra: se repiten una vez por cada registro
     * duplicado del mismo microorganismo dentro de un bloque del formulario.
     */
    private const CAMPOS_MUESTRA = [
        'tipo_muestra', 'n_reporte', 'cultivo_num', 'sede', 'ubicacion',
        'fecha_toma_muestra', 'fecha_reporte', 'microorganismo', 'sensibles', 'intermedios',
        'resistentes', 'marcadores_resistencia',
    ];

    /**
     * Datos del paciente, iguales en todos sus microorganismos. Los que van en
     * el mismo grupo se copian juntos.
     */
    private const CAMPOS_PACIENTE = [
        ['pais_origen', 'departamento', 'municipio'],
        ['tipo_id'], ['diagnostico_ingreso'], ['asegurador'], ['peso'], ['fecha_ingreso_hosp'],
    ];

    /**
     * Guardar o actualizar un registro de seguimiento microbiológico.
     * Si viene id se actualiza, si no se crea nuevo.
     */
    public function guardar(Request $request)
    {
        $validated = $request->validate([
            // Paciente
            'nombre'                  => 'nullable|string|max:255',
            'id_historia'             => 'nullable|string|max:50',
            'fecha_nacimiento'        => 'nullable|date',
            'sexo'                    => 'nullable|string|max:20',
            'identificador_unico'     => 'nullable|string|max:100',
            'tipo_id'                 => 'nullable|string|max:50',
            // Microbiología
            'tipo_muestra'            => 'nullable|string|max:150',
            'n_reporte'               => 'nullable|string|max:100',
            'cultivo_num'             => 'nullable|string|max:50',
            'sede'                    => 'nullable|string|max:150',
            'ubicacion'               => 'nullable|string|max:255',
            'fecha_toma_muestra'      => 'nullable|date',
            'microorganismo'          => 'nullable|string|max:255',
            'sensibles'               => 'nullable|string',
            'intermedios'             => 'nullable|string',
            'resistentes'             => 'nullable|string',
            'marcadores_resistencia'  => 'nullable|string',
            // Booleans
            'tiene_procedimiento'     => 'nullable|boolean',
            'tiene_intervencion_proa' => 'nullable|boolean',
            'caso_cerrado'            => 'nullable|boolean',
            'mortalidad'              => 'nullable|boolean',
            'cultivo_previo'          => 'nullable|boolean',
            // Procedimiento
            'cod_episodio'            => 'nullable|integer',
            'nom_sala'                => 'nullable|string|max:255',
            'num_cama'                => 'nullable|string|max:20',
            'fecha_ingreso'           => 'nullable|date',
            'nombre_eps'              => 'nullable|string|max:255',
            'edad'                    => 'nullable|integer',
            'medico_tratante'         => 'nullable|string|max:255',
            'cod_diag'                => 'nullable|string|max:10',
            'cie10'                   => 'nullable|string|max:10',
            'diagnostico'             => 'nullable|string|max:500',
            'antimicrobiano'          => 'nullable|string|max:150',
            'cantidad'                => 'nullable|string|max:100',
            'presentacion'            => 'nullable|string|max:255',
            'via_aplicacion'          => 'nullable|string|max:100',
            'frecuencia_suministro'   => 'nullable|string|max:100',
            'dias_antibiotico'        => 'nullable|string|max:100',
            'fecha_suministro'        => 'nullable|date',
            // Intervención PROA
            'mes'                     => 'nullable|string|max:20',
            'fecha_intervencion'      => 'nullable|date',
            'fecha_inicio_antibiotico'=> 'nullable|date',
            'dosis_suministrada'      => 'nullable|string|max:100',
            'sistema_internacional'   => 'nullable|string|max:150',
            'perfil_antimicrobiano'   => 'nullable|string|max:255',
            'especialista_tratante'   => 'nullable|string|max:255',
            'diagnostico_infeccioso'  => 'nullable|string|max:255',
            'dosis_adecuada'          => 'nullable|in:Si,No,No aplica',
            'fecha_fin_antibiotico'   => 'nullable|date',
            'tiempo_tratamiento'      => 'nullable|string|max:100',
            'duracion_adecuada'       => 'nullable|in:Si,No,No aplica',
            'resultado_cultivo'       => 'nullable|string|max:255',
            'solicitudes_pruebas'     => 'nullable|string',
            'oportunidad_reporte'     => 'nullable|string|max:255',
            'indicacion_terapia'      => 'nullable|string|max:255',
            'tratamiento'             => 'nullable|string|max:255',
            'valoracion_grupo1'       => 'nullable|in:Si,No,No aplica',
            'valoracion_uci'          => 'nullable|in:Si,No,No aplica',
            'fecha_valoracion'        => 'nullable|date',
            'ajuste_prescripcion'     => 'nullable|in:Si,No,No aplica',
            'adherencia_proa'         => 'nullable|in:Si,No,Parcial,No aplica',
            'adherencia_guias'        => 'nullable|in:Si,No',
            'razon_no_adherencia'     => 'nullable|string|max:500',
            'observacion'             => 'nullable|string',
            // Datos Complementarios
            'pais_origen'             => 'nullable|string|max:255',
            'departamento'            => 'nullable|string|max:150',
            'municipio'               => 'nullable|string|max:150',
            'diagnostico_ingreso'     => 'nullable|string|max:500',
            'asegurador'              => 'nullable|string|max:255',
            'peso'                    => 'nullable|numeric',
            'fecha_ingreso_hosp'      => 'nullable|date',
            'microorganismo_2'        => 'nullable|string|max:255',
            'microorganismo_3'        => 'nullable|string|max:255',
            'fecha_quirurgica_previa' => 'nullable|date',
            'dias_entre_qx_e_infeccion'=> 'nullable|integer',
            'categoria_quirurgica'    => 'nullable|string|max:255',
            'egreso'                  => 'nullable|string|max:50',
            'sitio'                   => 'nullable|string|max:255',
            'tipo'                    => 'nullable|string|max:100',
            'clasificacion'           => 'nullable|string|max:100',
            'clasificacion_texto'     => 'nullable|string|max:255',
            'especialidad_cirugia'    => 'nullable|string|max:255',
            'procedimiento_quirurgico'=> 'nullable|string|max:500',
            'bano_quirurgico'         => 'nullable|string|max:50',
            'asepsia_quirurgica'      => 'nullable|string|max:50',
            'profilaxis'              => 'nullable|string|max:50',
            'antibioticos_usados'     => 'nullable|string|max:50',
            'asa_preoperatoria'       => 'nullable|string|max:50',
            'tiempo_quirurgico'       => 'nullable|string|max:100',
            'tipo_cirugia'            => 'nullable|string|max:100',
            'clasificacion_cirugia'   => 'nullable|string|max:100',
            'puntaje_nnis'            => 'nullable|string|max:100',
            'revision_equipo'         => 'nullable|string|max:100',
            'interconsulta_infectologia'=> 'nullable|string|max:50',
            // Campo cerrado: si hay plantillas, solo se acepta una de ellas (o
            // el comentario que el registro ya tenía, que se conserva).
            'comentarios'             => ['nullable', 'string', function ($attr, $valor, $fail) use ($request) {
                $valor = trim((string) $valor);
                $plantillas = \App\Models\PlantillaObservacion::pluck('descripcion')->map(fn ($t) => trim($t));
                if ($valor === '' || $plantillas->isEmpty() || $plantillas->contains($valor)) {
                    return;
                }
                // El que ya tenía cualquiera de las muestras del caso: el
                // formulario muestra lo diligenciado en todas ellas.
                $ids = array_map('intval', array_keys((array) $request->input('registros', [])));
                $ids[] = (int) $request->input('id');
                $anteriores = EpidemiologiaRegistro::whereIn('id', $ids)->pluck('comentarios')->map(fn ($t) => trim((string) $t));
                if (! $anteriores->contains($valor)) {
                    $fail('El comentario debe ser una de las plantillas de observaciones.');
                }
            }],
            'fecha_insercion'         => 'nullable|date',
            'fecha_retiro'            => 'nullable|date',
            'fecha_dx_infeccion'      => 'nullable|date',
            'dias_estancia_previos_infeccion' => 'nullable|integer',
            // Perfil enfermero (req. 7, 8, 11)
            'dispositivo_notificacion' => 'nullable|string|max:10',
            'es_iso'                   => 'nullable|string|max:10',
            'duda'                     => 'nullable|string|max:10',
            'estado'                   => 'nullable|string|max:20',
            'modificado'               => 'nullable|string|max:10',
            'fecha_reporte_hospital_seguro' => 'nullable|date',
        ]);

        // Origen del egreso (req. 6): lo capturado en la página queda como 'manual';
        // el cruce futuro con la base de mortalidad lo marcará como 'mortalidad'.
        if ($request->filled('egreso')) {
            $validated['egreso_fuente'] = 'manual';
        }

        // Calcular dias_entre_qx_e_infeccion y clasificacion_texto en backend si corresponde
        if ($request->has('tipo') || $request->has('clasificacion') || $request->has('sitio')) {
            $tipo = $request->input('tipo');
            $clasificacion = $request->input('clasificacion');
            $sitio = $request->input('sitio');
            if (!$tipo || !$clasificacion) {
                $validated['clasificacion_texto'] = '';
            } else {
                $texto = 'No aplica';
                if ($tipo == '1') {
                    if ($clasificacion == '1') {
                        $texto = 'Colonización Intrahospitalaria';
                    } elseif ($clasificacion == '2') {
                        $texto = 'Contaminado Intrahospitalaria';
                    } elseif ($clasificacion == '3') {
                        $texto = 'Infección';
                    } elseif ($clasificacion == '4') {
                        if ($sitio === '51. Infeccion Previa') {
                            $texto = 'Infección Previa';
                        } elseif ($sitio === '52. No cumple criterios') {
                            $texto = 'No Cumple Criterios';
                        } else {
                            $texto = 'No aplica';
                        }
                    } elseif ($clasificacion == '5') {
                        $texto = 'Infección sin Mios';
                    } elseif ($clasificacion == '6') {
                        $texto = 'Infección Polimicrobiano';
                    } elseif ($clasificacion == '7') {
                        $texto = 'Complicación';
                    }
                } elseif ($tipo == '2') {
                    if ($clasificacion == '1') {
                        $texto = 'Colonización Extrahospitalaria';
                    } elseif ($clasificacion == '2') {
                        $texto = 'Contaminado Extrahospitalaria';
                    } elseif ($clasificacion == '3') {
                        $texto = 'Infección Extrahospitalaria';
                    }
                }
                $validated['clasificacion_texto'] = $texto;
            }
        }

        // Control de edición. Un usuario básico queda bloqueado tras registrar,
        // salvo que tenga el permiso "puede editar registros" (o sea admin).
        $esAdmin = optional($request->user())->esAdmin();
        $puedeEditar = (bool) optional($request->user())->puedeEditarEpidemiologia();

        // Semaforización: al guardar el bloque queda "registrado" (verde).
        $validated['registrado'] = true;

        // Tiempo quirúrgico: se guarda como "<número> minutos" (el input es numérico).
        if (array_key_exists('tiempo_quirurgico', $validated) && $validated['tiempo_quirurgico'] !== null) {
            $num = preg_replace('/\D/', '', (string) $validated['tiempo_quirurgico']);
            $validated['tiempo_quirurgico'] = $num !== '' ? $num . ' minutos' : null;
        }

        // ── Campos de la muestra ───────────────────────────────────────────
        // El formulario agrupa en un solo bloque todos los registros que
        // comparten el mismo microorganismo, así que estos campos llegan como
        // registros[<id>][campo] (un juego por cada registro duplicado).
        $filasMuestra = [];
        foreach ((array) $request->input('registros', []) as $idFila => $datosFila) {
            if (!is_array($datosFila)) {
                continue;
            }
            $datosFila = array_intersect_key($datosFila, array_flip(self::CAMPOS_MUESTRA));
            foreach ($datosFila as $campo => $valor) {
                $datosFila[$campo] = ($valor === '' ? null : $valor);
            }
            $filasMuestra[(int) $idFila] = $datosFila;
        }

        // Cómo estaba el bloque antes de guardar: distingue un dato que se borró
        // a propósito de uno que en este bloque nunca se había llenado.
        $bloqueAntes = EpidemiologiaRegistro::whereIn(
            'id',
            array_merge(array_keys($filasMuestra), [(int) $request->input('id')])
        )->get();
        $antes = $this->datosPaciente(CasoMicroorganismo::consolidar($bloqueAntes->sortByDesc('fecha_toma_muestra')));
        $ahora = $this->datosPaciente($validated);

        $ajenos = $this->ajenos($bloqueAntes, (int) $request->input('id'), $antes, $ahora);

        // Días de estancia previos a la infección (req. 3) = fecha de Dx. de
        // infección − ingreso, con el ingreso que le quede a cada muestra.
        $conDias = function (array $datos, ?EpidemiologiaRegistro $fila): array {
            $queda = fn (string $campo) => array_key_exists($campo, $datos) ? $datos[$campo] : $fila?->{$campo};

            return ['dias_estancia_previos_infeccion' => $this->diasDeEstancia(
                $queda('fecha_ingreso_hosp'), $queda('fecha_dx_infeccion')
            )] + $datos;
        };

        if ($request->filled('id')) {
            $registro = EpidemiologiaRegistro::findOrFail($request->id);

            if (!$puedeEditar && $registro->edicion_bloqueada) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este formulario ya fue registrado. No tienes permiso para modificarlo.',
                ], 403);
            }

            if ($request->has('fecha_quirurgica_previa')) {
                $fechaQxPrevia = $request->input('fecha_quirurgica_previa');
                if (!$fechaQxPrevia) {
                    $validated['dias_entre_qx_e_infeccion'] = null;
                } else {
                    // La fecha de referencia es la del registro principal del bloque.
                    if (array_key_exists('fecha_toma_muestra', $filasMuestra[$registro->id] ?? [])) {
                        $fechaTomaMuestra = $filasMuestra[$registro->id]['fecha_toma_muestra'];
                    } elseif ($request->filled('fecha_toma_muestra')) {
                        $fechaTomaMuestra = $request->input('fecha_toma_muestra');
                    } else {
                        $fechaTomaMuestra = $registro->fecha_toma_muestra ?? null;
                    }

                    if ($fechaTomaMuestra) {
                        $fechaMuestraStr = is_string($fechaTomaMuestra) ? $fechaTomaMuestra : $fechaTomaMuestra->format('Y-m-d');
                        $validated['dias_entre_qx_e_infeccion'] = $this->diasEntreQxEInfeccion($fechaMuestraStr, $fechaQxPrevia);
                    }
                }
            }

            $registro->update($conDias(array_diff_key($validated, $ajenos($registro)), $registro));
        } else {
            if ($request->filled('fecha_quirurgica_previa') && $request->filled('fecha_toma_muestra')) {
                $validated['dias_entre_qx_e_infeccion'] = $this->diasEntreQxEInfeccion(
                    $request->input('fecha_toma_muestra'),
                    $request->input('fecha_quirurgica_previa')
                );
            }
            $registro = EpidemiologiaRegistro::create($conDias($validated, null));
        }

        // Si lo guardó un usuario básico, se bloquea para futuras ediciones suyas.
        if (!$esAdmin) {
            $registro->update(['edicion_bloqueada' => true]);
        }

        // ── Registros duplicados del mismo microorganismo ──────────────────
        // Cada sección "Registro #n" del bloque guarda sus propios campos de
        // muestra; los datos complementarios se llenan una vez y se replican
        // en todas las filas del bloque.
        if ($filasMuestra) {
            $complementarios = array_diff_key($validated, array_flip(self::CAMPOS_MUESTRA));
            unset($complementarios['dias_entre_qx_e_infeccion']); // se recalcula por fila

            $fechaQxBloque = $validated['fecha_quirurgica_previa'] ?? null;
            $recalcularDias = $request->has('fecha_quirurgica_previa');

            $consulta = EpidemiologiaRegistro::whereIn('id', array_keys($filasMuestra));
            if ($registro->paciente_id) {
                $consulta->where('paciente_id', $registro->paciente_id);
            }

            foreach ($consulta->get() as $fila) {
                $esPrincipal = (int) $fila->id === (int) $registro->id;

                if (!$puedeEditar && !$esPrincipal && $fila->edicion_bloqueada) {
                    continue;
                }

                $datos = $filasMuestra[$fila->id] ?? [];

                if (!$esPrincipal && $complementarios) {
                    $datos = $conDias($datos + array_diff_key($complementarios, $ajenos($fila)), $fila);
                }

                if ($recalcularDias) {
                    $fechaMuestraFila = array_key_exists('fecha_toma_muestra', $datos)
                        ? $datos['fecha_toma_muestra']
                        : optional($fila->fecha_toma_muestra)->format('Y-m-d');

                    $datos['dias_entre_qx_e_infeccion'] = $this->diasEntreQxEInfeccion(
                        $fechaMuestraFila ? (string) $fechaMuestraFila : null,
                        $fechaQxBloque ? (string) $fechaQxBloque : null
                    );
                }

                if (!$esAdmin) {
                    $datos['edicion_bloqueada'] = true;
                }

                if ($datos) {
                    $fila->update($datos);
                }
            }
        }

        // ── Datos "constantes" del paciente ────────────────────────────────
        // Estos campos son iguales para todos los microorganismos del paciente.
        // Al guardar cualquier bloque, se replican en TODAS las filas del mismo
        // paciente para mantenerlos consistentes con un solo "Registrar".
        // Un dato vacío que aquí nunca tuvo valor no se copia: borraría el que ya
        // estaba en los otros microorganismos.
        // Uno que no se cambió solo llena los vacíos: si otro microorganismo tiene
        // un dato distinto (otra hospitalización), guardar este no se lo quita.
        $sinCambio = [];
        $valoresConstantes = [];
        foreach (self::CAMPOS_PACIENTE as $campos) {
            $enviados = array_values(array_filter($campos, fn ($c) => $request->has($c)));
            $conValor = array_filter($enviados, fn ($c) => ($validated[$c] ?? '') !== ''
                || $bloqueAntes->contains(fn ($m) => trim((string) $m->{$c}) !== ''));
            $clavesEnviadas = array_flip($enviados);
            if ($conValor && array_intersect_key($antes, $clavesEnviadas) === array_intersect_key($ahora, $clavesEnviadas)) {
                $sinCambio += array_intersect_key($ahora, $clavesEnviadas);
            } elseif ($conValor) {
                foreach ($enviados as $campo) {
                    $valoresConstantes[$campo] = $validated[$campo] ?? null;
                }
            }
        }
        $deOtroIngreso = fn (EpidemiologiaRegistro $fila, array $datos) => array_diff_key($datos, $ajenos($fila));
        if (!empty($valoresConstantes) && $registro->paciente_id) {
            $filasPaciente = EpidemiologiaRegistro::where('paciente_id', $registro->paciente_id)->where('id', '!=', $registro->id)->get();
            $this->aplicarCopia($filasPaciente, $filasPaciente->mapWithKeys(
                fn ($fila) => [$fila->id => $deOtroIngreso($fila, $valoresConstantes)]
            )->all());
        }
        if ($sinCambio && $registro->paciente_id) {
            $filasPaciente = EpidemiologiaRegistro::where('paciente_id', $registro->paciente_id)->get();
            $bloques = $this->bloquesDelPaciente($filasPaciente, array_merge(array_keys($filasMuestra), [$registro->id]));
            $cambios = $this->planearCopia($bloques, $sinCambio, 'vacios', true)['cambios'];
            $this->aplicarCopia($filasPaciente, $filasPaciente->whereIn('id', array_keys($cambios))->mapWithKeys(
                fn ($fila) => [$fila->id => $deOtroIngreso($fila, $cambios[$fila->id])]
            )->all());
        }

        // Con otra fecha de toma la muestra puede ser de otra hospitalización, y
        // si se borró un dato digitado, el cruce puede tener con qué completarlo.
        $tomas = fn ($filas) => $filas->map(fn ($m) => $m->fecha_toma_muestra?->format('Y-m-d'))->all();
        $seBorro = array_filter(CruceFechas::COMPLETA, fn ($campo) => $antes[$campo] !== null && $ahora[$campo] === null);
        if ($registro->paciente_id && ($seBorro || $tomas($bloqueAntes) !== $tomas($bloqueAntes->fresh()))) {
            CruceFechas::completarMuestras([$registro->paciente_id]);
            ReflejoProa::dePacientes([$registro->paciente_id]);
        }

        // Trazabilidad: registrar la actividad del usuario
        $esActualizacion = $request->filled('id');
        Actividad::registrar([
            'tipo'             => 'epidemiologia',
            'accion'           => $esActualizacion ? 'actualizar' : 'crear',
            'descripcion'      => ($esActualizacion ? 'Actualizó' : 'Registró') . ' datos de epidemiología'
                                  . ($registro->microorganismo ? ' — ' . $registro->microorganismo : ''),
            'referencia_tabla' => 'seguimiento_microbiologico',
            'referencia_id'    => $registro->id,
            'paciente'         => $registro->nombre ?: optional($registro->paciente)->nombre,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Registro guardado correctamente.',
            'id'      => $registro->id,
        ]);
    }

    /**
     * Agrupa las muestras seleccionadas (checkboxes) en un mismo caso de
     * microorganismo. Crea un caso nuevo, mueve allí todas las muestras
     * marcadas y limpia los casos que queden vacíos.
     *
     * Todas las muestras deben ser del mismo paciente. El caso toma el nombre
     * de la muestra más antigua y los datos complementarios de todas ellas (ver
     * CasoMicroorganismo::consolidar), los mismos que mostrará el formulario.
     */
    public function agruparCasos(Request $request)
    {
        $datos = $request->validate([
            'muestra_ids'   => 'required|array|min:2',
            'muestra_ids.*' => 'integer',
        ]);

        $muestras = EpidemiologiaRegistro::whereIn('id', $datos['muestra_ids'])->get();

        if ($muestras->count() < 2) {
            return response()->json(['success' => false, 'message' => 'Se necesitan al menos dos muestras.'], 422);
        }

        // Todas deben ser del mismo paciente: no tiene sentido agrupar muestras
        // de pacientes distintos en un mismo caso.
        if ($muestras->pluck('paciente_id')->unique()->count() > 1) {
            return response()->json([
                'success' => false,
                'message' => 'Las muestras seleccionadas no pertenecen al mismo paciente.',
            ], 422);
        }

        // Muestra más antigua (por fecha de toma): da el nombre del caso.
        $base = $muestras->sortBy(fn ($m) => $m->fecha_toma_muestra ?: '9999-12-31')->first();

        try {
            $caso = DB::transaction(function () use ($muestras, $base, $request) {
                $atributos = [
                    'paciente_id'         => $base->paciente_id,
                    'microorganismo'      => $base->microorganismo,
                    'microorganismo_norm' => CasoMicroorganismo::normalizar($base->microorganismo),
                    'origen'              => CasoMicroorganismo::ORIGEN_MANUAL,
                    'edicion_bloqueada'   => (bool) $muestras->contains(fn ($m) => $m->edicion_bloqueada),
                    'creado_por'          => optional($request->user())->id,
                ];

                // Mismo orden que en pantalla (de la más reciente a la más antigua)
                // para que el caso guarde lo mismo que se ve en el formulario.
                $caso = CasoMicroorganismo::create(
                    $atributos + CasoMicroorganismo::consolidar($muestras->sortByDesc('fecha_toma_muestra'))
                );

                // Casos de origen que quedarán potencialmente vacíos tras mover.
                $casosPrevios = $muestras->pluck('caso_id')->filter()->unique()->values();

                EpidemiologiaRegistro::whereIn('id', $muestras->pluck('id'))
                    ->update(['caso_id' => $caso->id]);

                // Eliminar los casos antiguos que hayan quedado sin muestras.
                foreach ($casosPrevios as $casoId) {
                    $quedan = EpidemiologiaRegistro::where('caso_id', $casoId)->count();
                    if ($quedan === 0) {
                        CasoMicroorganismo::where('id', $casoId)->delete();
                    }
                }

                return $caso;
            });
        } catch (\Throwable $e) {
            Log::error('Error agrupando casos: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'No se pudo agrupar: ' . $e->getMessage()], 500);
        }

        Actividad::registrar([
            'tipo'             => 'epidemiologia',
            'accion'           => 'agrupar',
            'descripcion'      => 'Agrupó ' . $muestras->count() . ' muestra(s) en un mismo caso'
                                  . ($base->microorganismo ? ' — ' . $base->microorganismo : ''),
            'referencia_tabla' => 'casos_microorganismo',
            'referencia_id'    => $caso->id,
            'paciente'         => $base->nombre ?: optional($base->paciente)->nombre,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Muestras agrupadas correctamente.',
            'caso_id' => $caso->id,
        ]);
    }

    /**
     * Copia los datos del paciente (sección 2) de un microorganismo a los demás
     * del mismo paciente, estén en el servicio que estén.
     *
     * Llena lo que esté vacío. Si otro microorganismo ya tiene guardado un dato
     * distinto (pasa cuando son hospitalizaciones diferentes) no escribe nada y
     * devuelve las diferencias, para que el usuario elija el `modo`:
     * "vacios" respeta lo que ya había, "reemplazar" lo cambia.
     *
     * No marca nada como registrado: a cada microorganismo le falta lo suyo.
     */
    public function copiarDatosPaciente(Request $request)
    {
        $datos = $request->validate([
            'id'                        => 'required|integer',
            'registros'                 => 'nullable|array',
            'registros.*'               => 'integer',
            'visibles'                  => 'nullable|array',
            'visibles.*'                => 'integer',
            'modo'                      => 'nullable|in:vacios,reemplazar',
            'datos'                     => 'nullable|array',
            'datos.pais_origen'         => 'nullable|string|max:255',
            'datos.departamento'        => 'nullable|string|max:150',
            'datos.municipio'           => 'nullable|string|max:150',
            'datos.tipo_id'             => 'nullable|string|max:50',
            'datos.diagnostico_ingreso' => 'nullable|string|max:500',
            'datos.asegurador'          => 'nullable|string|max:255',
            'datos.peso'                => 'nullable|numeric|min:0|max:999999',
            'datos.fecha_ingreso_hosp'  => 'nullable|date',
        ], [], [
            'datos.peso'                => 'peso',
            'datos.fecha_ingreso_hosp'  => 'fecha de ingreso',
        ]);
        $modo = $datos['modo'] ?? null;
        $rechazar = fn (string $mensaje) => response()->json(['success' => false, 'message' => $mensaje], 422);

        $principal = EpidemiologiaRegistro::findOrFail($datos['id']);
        if (! $principal->paciente_id) {
            return $rechazar('Este registro no tiene un paciente asociado.');
        }

        $filas = EpidemiologiaRegistro::where('paciente_id', $principal->paciente_id)->orderBy('id')->get();
        // Las muestras del microorganismo desde el que se copia.
        $idsOrigen = array_merge([$principal->id], array_map('intval', $datos['registros'] ?? []));
        [$origen, $otras] = $filas->partition(fn ($f) => in_array($f->id, $idsOrigen, true));
        if ($otras->isEmpty()) {
            return $rechazar('Este paciente no tiene otros microorganismos.');
        }

        // Lo que este usuario no puede editar en el origen se copia como está guardado,
        // no como llegue: todo, si el formulario está bloqueado, o el dato que tenga
        // una de sus muestras ya registradas.
        $puedeEditar = (bool) optional($request->user())->puedeEditarEpidemiologia();
        $enviado = $fuente = $this->datosPaciente($datos['datos'] ?? []);
        if (! $puedeEditar) {
            $guardado = $this->datosPaciente(CasoMicroorganismo::consolidar($origen->sortByDesc('fecha_toma_muestra')));
            $fijas = $origen->filter(fn ($f) => (bool) $f->edicion_bloqueada);
            foreach (self::CAMPOS_PACIENTE as $grupo) {
                if ($principal->edicion_bloqueada || $fijas->contains(
                    fn ($f) => $this->combinar($grupo, $enviado, $this->datosPaciente($f->getAttributes()))['distintos'] !== []
                )) {
                    $fuente = array_merge($fuente, array_intersect_key($guardado, array_flip($grupo)));
                }
            }
        }
        if (! array_filter($fuente, fn ($v) => $v !== null)) {
            return $rechazar('Todavía no hay datos del paciente para copiar. Llénalos primero en este microorganismo.');
        }

        $bloques = $this->bloquesDelPaciente($filas, $idsOrigen);
        ['cambios' => $cambiosPorFila, 'conflictos' => $conflictos, 'bloqueadas' => $bloqueadas]
            = $this->planearCopia($bloques, $fuente, $modo, $puedeEditar);

        // Copiar es a los otros microorganismos: en este se respeta el ingreso y
        // la EPS de cada hospitalización, igual que al guardar.
        $ajenos = $this->ajenos($origen, $principal->id,
            $this->datosPaciente(CasoMicroorganismo::consolidar($origen->sortByDesc('fecha_toma_muestra'))), $fuente);
        foreach ($origen->whereIn('id', array_keys($cambiosPorFila)) as $fila) {
            $cambiosPorFila[$fila->id] = array_diff_key($cambiosPorFila[$fila->id], $ajenos($fila));
        }

        if ($conflictos && $modo === null) {
            return response()->json(['success' => false, 'decidir' => true, 'conflictos' => array_values($conflictos)]);
        }

        $nombres = fn ($lista) => $lista->map(fn ($f) => $f->microorganismo ?: 'Sin microorganismo')->unique()->values()->all();
        $copiadas = $otras->whereIn('id', array_keys($cambiosPorFila));

        // Si a los demás no les cambia nada no se escribe tampoco en el de origen:
        // la pantalla dice que no se copió, y ese se guarda con su propio botón.
        if ($copiadas->isNotEmpty()) {
            $this->aplicarCopia($filas, $cambiosPorFila);
            Actividad::registrar([
                'tipo'             => 'epidemiologia',
                'accion'           => 'copiar',
                'descripcion'      => \Illuminate\Support\Str::limit('Copió los datos del paciente'
                                      . ($principal->microorganismo ? ' de ' . $principal->microorganismo : '')
                                      . ($modo === 'reemplazar' ? ', reemplazando los distintos,' : '')
                                      . ' a: ' . implode(', ', $nombres($copiadas)), 480),
                'referencia_tabla' => 'seguimiento_microbiologico',
                'referencia_id'    => $principal->id,
                'paciente'         => $principal->nombre ?: optional($principal->paciente)->nombre,
            ]);
        }

        // Solo las muestras que el usuario tiene delante: el filtro de mes o de
        // servicio puede ocultar otras del mismo bloque, y un dato de esas puesto en
        // el formulario se guardaría después como si lo hubiera escrito el usuario.
        $visibles = array_map('intval', $datos['visibles'] ?? $filas->modelKeys());

        return response()->json([
            'success'    => true,
            'copiados'   => $nombres($copiadas),
            'bloqueados' => $nombres($bloqueadas),
            // Para que el aviso no diga que se copió lo que se ve si no fue así.
            'uso_guardado'     => $fuente !== $enviado,
            'sin_departamento' => $fuente['municipio'] !== null && $fuente['departamento'] === null,
            // Lo que muestra el bloque de cada muestra después de copiar, para
            // poner la pantalla igual que la base.
            'filas'      => $bloques->except('origen')->flatMap(function ($bloque) use ($visibles) {
                $enPantalla = $bloque->whereIn('id', $visibles);
                $datos = $this->datosPaciente(CasoMicroorganismo::consolidar($enPantalla->sortByDesc('fecha_toma_muestra')));

                return $enPantalla->map(fn ($f) => ['id' => $f->id, 'datos' => $datos]);
            })->pluck('datos', 'id')->all(),
        ]);
    }

    /**
     * Qué datos del formulario no se escriben en una muestra porque son de otra
     * hospitalización. El cruce con PROA le pone a cada muestra el ingreso y la
     * EPS de la suya (ver CruceFechas), y un bloque puede tener muestras de
     * varias: repartir los que muestra el formulario las dejaría con los de otra.
     *
     * Lo que se cambió es de la hospitalización de la muestra principal; lo que
     * no, de la muestra de donde lo tomó el formulario. Si lo puso el cruce y
     * nadie lo cambió, no hay nada que escribir en ninguna.
     *
     * @param  array  $antes  lo que mostraba el formulario
     * @param  array  $ahora  lo que llegó
     * @return \Closure(EpidemiologiaRegistro): array<string, int>  campos, como llaves
     */
    private function ajenos($bloque, int $principal, array $antes, array $ahora): \Closure
    {
        $ingresoDe = fn (?EpidemiologiaRegistro $m) => $m?->cruce_datos['fecha_ingreso_hosp'] ?? null;
        $enOrden = $bloque->sortBy([['registrado', 'desc'], ['fecha_toma_muestra', 'desc']]);
        $intactos = $ingreso = [];

        foreach (CruceFechas::COMPLETA as $campo) {
            $igual = $ahora[$campo] === $antes[$campo];
            $fuente = $igual
                ? $enOrden->first(fn ($m) => $this->datosPaciente($m->getAttributes())[$campo] === $antes[$campo])
                : $bloque->firstWhere('id', $principal);
            $ingreso[$campo] = $ingresoDe($fuente);

            if ($igual && $bloque->contains(fn ($m) => $m->loPusoElCruce($campo)
                && $this->datosPaciente($m->getAttributes())[$campo] === $ahora[$campo])) {
                $intactos[] = $campo;
            }
        }

        return fn (EpidemiologiaRegistro $m) => array_flip(array_filter(CruceFechas::COMPLETA, fn ($campo) => in_array($campo, $intactos, true)
            || ($m->loPusoElCruce($campo) && $ingresoDe($m) !== $ingreso[$campo])));
    }

    /**
     * Las muestras de un paciente en los mismos bloques que se ven en pantalla:
     * por caso o, si no hay, por servicio y microorganismo. El bloque desde el que
     * se copia va con la clave "origen".
     */
    private function bloquesDelPaciente($filas, array $idsOrigen)
    {
        // toBase: en una colección de modelos, except() busca por id y no por clave.
        return $filas->toBase()->groupBy(fn ($f) => in_array($f->id, $idsOrigen, true)
            ? 'origen'
            : CasoMicroorganismo::claveBloque($f));
    }

    /**
     * Qué se escribiría en cada muestra al llevar los datos del paciente a los demás
     * bloques. No escribe nada.
     *
     * Se decide por bloque y no por muestra: si no, una muestra vacía quedaba con un
     * dato distinto al de su compañera. Donde ya hay un dato distinto solo se cambia
     * en modo "reemplazar"; si no, se deja como estaba y se informa en `conflictos`.
     * Si el distinto está en una muestra que este usuario no puede editar no se
     * pregunta: ese dato se deja igual en todo el bloque y va en `bloqueadas`.
     *
     * @return array{cambios: array<int, array<string, ?string>>, conflictos: array, bloqueadas: \Illuminate\Support\Collection}
     */
    private function planearCopia($bloques, array $fuente, ?string $modo, bool $puedeEditar): array
    {
        $cambios = $conflictos = [];
        $bloqueadas = collect();
        $servicioOrigen = $bloques->get('origen')?->first()?->ubicacion;
        // Un municipio sin su departamento no se copia: no se sabe de cuál es y
        // quedaría junto al que tenga otra muestra.
        if (($fuente['departamento'] ?? null) === null) {
            unset($fuente['municipio']);
        }

        foreach ($bloques as $clave => $bloque) {
            $editables = $bloque->filter(fn ($f) => $puedeEditar || ! $f->edicion_bloqueada);
            if ($editables->isEmpty()) {
                if ($clave !== 'origen') {
                    $bloqueadas = $bloqueadas->concat($bloque);
                }
                continue;
            }
            $actuales = $bloque->mapWithKeys(fn ($f) => [$f->id => $this->datosPaciente($f->getAttributes())]);

            foreach (self::CAMPOS_PACIENTE as $grupo) {
                $planes = $actuales->map(fn ($actual) => $this->combinar($grupo, $fuente, $actual));
                $distintos = $planes->map(fn ($plan) => $plan['distintos'])->filter();
                $soloPais = false;

                if ($clave !== 'origen' && $distintos->keys()->diff($editables->pluck('id'))->isNotEmpty()) {
                    $bloqueadas = $bloqueadas->concat($bloque->whereIn('id', $distintos->keys()));
                    continue;
                }

                if ($distintos->isNotEmpty() && $clave !== 'origen' && $modo !== 'reemplazar') {
                    foreach ($distintos as $id => $campos) {
                        $fila = $bloque->firstWhere('id', $id);
                        // Solo se nombra el servicio cuando no es el que está en pantalla.
                        $servicio = $fila->ubicacion === $servicioOrigen ? null : $fila->ubicacion;
                        foreach ($campos as $campo => $valor) {
                            $tiene = $actuales[$id][$campo];
                            $conflictos[implode('|', [$fila->microorganismo, $servicio, $campo, $tiene])] = [
                                'microorganismo' => $fila->microorganismo ?: 'Sin microorganismo',
                                'servicio'       => $servicio,
                                'campo'          => CasoMicroorganismo::etiqueta($campo),
                                'tiene'          => $this->datoLegible($campo, $tiene),
                                // null: quedaría vacío.
                                'nuevo'          => $valor === null ? null : $this->datoLegible($campo, $valor),
                            ];
                        }
                    }
                    // Que el departamento sea otro no impide llenar el país vacío.
                    $soloPais = true;
                    if ($distintos->contains(fn ($campos) => array_key_exists('pais_origen', $campos))) {
                        continue;
                    }
                }

                foreach ($editables as $fila) {
                    $escribir = $planes[$fila->id]['cambios'];
                    if ($soloPais) {
                        $escribir = array_intersect_key($escribir, ['pais_origen' => true]);
                    }
                    if ($escribir) {
                        $cambios[$fila->id] = ($cambios[$fila->id] ?? []) + $escribir;
                    }
                }
            }
        }

        return ['cambios' => $cambios, 'conflictos' => $conflictos, 'bloqueadas' => $bloqueadas];
    }

    /**
     * Cómo quedaría en una muestra un grupo de datos del paciente.
     *
     * Lo vacío en el origen no borra lo que haya, con una excepción: en un grupo
     * cada campo depende del anterior, y al cambiar el departamento el municipio que
     * había ya no le corresponde (igual con el país). Ese borrado cuenta como dato
     * distinto, así que también se pregunta.
     *
     * @return array{cambios: array<string, ?string>, distintos: array<string, ?string>}
     */
    private function combinar(array $grupo, array $fuente, array $actual): array
    {
        $cambios = $distintos = [];
        $cambioElAnterior = false;

        foreach ($grupo as $campo) {
            $nuevo = $fuente[$campo] ?? null;
            $tiene = $actual[$campo];

            if ($nuevo !== null && $tiene !== null && mb_strtolower($nuevo) === mb_strtolower($tiene)) {
                $cambioElAnterior = false;
                continue;
            }
            if ($nuevo === $tiene || ($nuevo === null && ! $cambioElAnterior)) {
                continue;
            }

            $cambios[$campo] = $nuevo;
            if ($tiene !== null) {
                $distintos[$campo] = $nuevo;
            }
            // Un municipio guardado sin departamento tampoco se sabe si es del nuevo.
            $cambioElAnterior = $cambioElAnterior || $tiene !== null || $campo === 'departamento';
        }

        return ['cambios' => $cambios, 'distintos' => $distintos];
    }

    /** Escribe lo que decidió planearCopia(). */
    private function aplicarCopia($filas, array $cambiosPorFila): void
    {
        DB::transaction(function () use ($filas, $cambiosPorFila) {
            foreach ($filas->whereIn('id', array_keys($cambiosPorFila)) as $fila) {
                $cambios = $cambiosPorFila[$fila->id];
                // Los días de estancia previos dependen de la fecha de ingreso.
                if (array_key_exists('fecha_ingreso_hosp', $cambios)) {
                    $cambios['dias_estancia_previos_infeccion'] = $this->diasDeEstancia($cambios['fecha_ingreso_hosp'], $fila->fecha_dx_infeccion);
                }
                $fila->update($cambios);
            }
        });
    }

    /**
     * Los datos del paciente en forma comparable: sin espacios sobrantes, null si
     * están vacíos, el peso sin ceros de relleno y la fecha como AAAA-MM-DD.
     *
     * @return array<string, ?string>
     */
    private function datosPaciente(array $valores): array
    {
        $limpios = [];
        foreach (array_merge(...self::CAMPOS_PACIENTE) as $campo) {
            $valor = trim((string) ($valores[$campo] ?? ''));
            $limpios[$campo] = $valor === '' ? null : match ($campo) {
                'peso'               => (string) (float) $valor,
                'fecha_ingreso_hosp' => \Carbon\Carbon::parse($valor)->format('Y-m-d'),
                default              => $valor,
            };
        }

        return $limpios;
    }

    /** Un dato del paciente como se le muestra al usuario. */
    private function datoLegible(string $campo, string $valor): string
    {
        return match ($campo) {
            'peso'               => str_replace('.', ',', $valor) . ' kg',
            'fecha_ingreso_hosp' => \Carbon\Carbon::parse($valor)->format('d/m/Y'),
            default              => \Illuminate\Support\Str::limit($valor, 70),
        };
    }

    /** Días entre el ingreso y el diagnóstico de la infección; null si falta alguno. */
    private function diasDeEstancia($ingreso, $dx): ?int
    {
        return $ingreso && $dx
            ? (int) \Carbon\Carbon::parse($ingreso)->diffInDays(\Carbon\Carbon::parse($dx), false)
            : null;
    }

    /**
     * Días entre la cirugía previa y la infección.
     * Fórmula: (fecha de toma de muestra) - (fecha quirúrgica previa), en días.
     * Puede ser negativo si la muestra es anterior a la cirugía.
     */
    private function diasEntreQxEInfeccion(?string $fechaMuestra, ?string $fechaQx): ?int
    {
        if (!$fechaMuestra || !$fechaQx) {
            return null;
        }
        try {
            $m = (new \DateTime($fechaMuestra))->setTime(0, 0, 0);
            $q = (new \DateTime($fechaQx))->setTime(0, 0, 0);
            return (int) round(($m->getTimestamp() - $q->getTimestamp()) / 86400);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Vacía por completo la base de epidemiología: seguimientos, casos y
     * pacientes. Los pacientes con órdenes de PROA se quedan: son de las dos.
     * Acción destructiva e irreversible; solo administradores (ver rutas).
     */
    public function vaciar()
    {
        try {
            $seguimientos = EpidemiologiaRegistro::count();

            [$pacientes, $conProa] = DB::transaction(function () {
                // Primero los seguimientos (referencian al paciente), luego los pacientes.
                EpidemiologiaRegistro::query()->delete();
                CasoMicroorganismo::query()->delete();

                $borrados = Paciente::doesntHave('dosis')->delete();
                // Los que quedan ya solo existen por PROA: si después se vacía PROA
                // también se van (ver MaestroPacientes::trasBorrarOrdenes).
                Paciente::query()->update(['origen' => 'proa']);

                return [$borrados, Paciente::count()];
            });
            $quedan = $conProa > 0 ? " Se conservaron {$conProa} paciente(s) que tienen PROA." : '';

            Actividad::registrar([
                'tipo'        => 'importacion',
                'accion'      => 'vaciar',
                'descripcion' => "Vació la base de epidemiología: {$seguimientos} seguimiento(s) y {$pacientes} paciente(s) eliminados.{$quedan}",
            ]);

            return redirect()->back()->with(
                'success',
                "Base de microbiología vaciada: se eliminaron {$seguimientos} seguimiento(s) y {$pacientes} paciente(s).{$quedan}"
            );
        } catch (\Throwable $e) {
            Log::error('Error vaciando epidemiología: ' . $e->getMessage());

            return redirect()->back()->with('error', 'No se pudo vaciar la base de epidemiología: ' . $e->getMessage());
        }
    }

    /**
     * Obtener un registro por su ID.
     */
    public function obtener($id)
    {
        $registro = EpidemiologiaRegistro::findOrFail($id);
        return response()->json(['success' => true, 'data' => $registro]);
    }

    /**
     * Listado de todos los registros de seguimiento microbiológico.
     */
    public function index(Request $request)
    {
        $registros = EpidemiologiaRegistro::when($request->search, function ($q) use ($request) {
                $q->where('nombre', 'like', "%{$request->search}%")
                  ->orWhere('id_historia', 'like', "%{$request->search}%")
                  ->orWhere('identificador_unico', 'like', "%{$request->search}%")
                  ->orWhere('microorganismo', 'like', "%{$request->search}%");
            })
            ->when($request->filled('con_proa'), fn($q) => $q->where('tiene_procedimiento', true))
            ->when($request->filled('cerrados'), fn($q) => $q->where('caso_cerrado', true))
            ->orderByDesc('fecha_toma_muestra')
            ->paginate(25);

        return view('epidemiologia.index', compact('registros'));
    }
}
