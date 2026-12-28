<?php

namespace App\Support;

use App\Models\DiagInfeccioso;
use App\Models\EpidemiologiaRegistro;
use App\Models\EspTratante;
use App\Models\IndicacionTerapia;
use App\Models\IntervencionProa;
use App\Models\Perfil;
use App\Models\Procedimiento;
use App\Models\Resultado;
use App\Models\SisInternacional;
use App\Models\Tratamiento;

/**
 * Copia una intervención PROA, con su orden, en la muestra de microbiología de
 * la misma hospitalización (la de fecha más cercana, ver CruceFechas).
 *
 * Si el paciente no tiene una muestra de esa hospitalización no se copia en
 * ninguna: antes caía en la muestra más reciente aunque fuera de otra época, y
 * al que no tenía muestras se le creaba una vacía. La intervención no se
 * pierde; cuando llegue la muestra, la importación la completa.
 *
 * El reparto se calcula completo cada vez, con lo que haya cargado: así no
 * depende de qué archivo llegó primero, y al borrar una orden o cambiar una
 * muestra de hospitalización la copia se va o cambia de lugar.
 */
class ReflejoProa
{
    /** Lo que se copia de la orden y de su intervención, además de las banderas. */
    private const CAMPOS = [
        'nom_sala', 'num_cama', 'fecha_ingreso', 'nombre_eps', 'edad', 'cod_diag', 'cie10', 'diagnostico',
        'antimicrobiano', 'cantidad', 'presentacion', 'via_aplicacion', 'frecuencia_suministro',
        'dias_antibiotico', 'fecha_suministro', 'mes', 'fecha_intervencion', 'fecha_inicio_antibiotico',
        'dosis_suministrada', 'dosis_adecuada', 'fecha_fin_antibiotico', 'tiempo_tratamiento',
        'duracion_adecuada', 'solicitudes_pruebas', 'oportunidad_reporte', 'valoracion_grupo1',
        'valoracion_uci', 'fecha_valoracion', 'ajuste_prescripcion', 'adherencia_proa', 'adherencia_guias',
        'razon_no_adherencia', 'observacion', 'sistema_internacional', 'perfil_antimicrobiano',
        'especialista_tratante', 'diagnostico_infeccioso', 'indicacion_terapia', 'tratamiento', 'resultado_cultivo',
    ];

    private const BANDERAS = ['tiene_procedimiento', 'tiene_intervencion_proa', 'caso_cerrado', 'mortalidad', 'cultivo_previo'];

    /**
     * Reparte las intervenciones de esos pacientes entre sus muestras. Si a una
     * muestra le tocan varias queda la última que se guardó, y cada una va en
     * una sola: con dos copias, una corrección solo llegaría a una.
     *
     * @param  int[]     $pacientes
     * @param  int|null  $guardada  intervención que se acaba de guardar: se copia
     *                              aunque la muestra ya la tuviera
     * @return int  muestras escritas
     */
    public static function dePacientes(array $pacientes, ?int $guardada = null): int
    {
        $n = 0;

        foreach (array_chunk(array_unique($pacientes), 500) as $ids) {
            $intervenciones = IntervencionProa::whereIn('id_deta_procedimiento', Procedimiento::whereIn('paciente_id', $ids)->select('id'))
                ->orderByDesc('updated_at')->orderByDesc('id')->get();
            $ordenes = Procedimiento::whereKey($intervenciones->pluck('id_deta_procedimiento'))->get()->keyBy('id');
            $muestras = EpidemiologiaRegistro::whereIn('paciente_id', $ids)
                ->where(fn ($q) => $q->whereIn('paciente_id', $ordenes->pluck('paciente_id')->unique())->orWhere('tiene_intervencion_proa', true))
                // Del mismo día gana el primer reporte y no la que se importó primero.
                ->orderByDesc('fecha_toma_muestra')->orderBy('n_reporte')->orderBy('id')->get();
            $hospitalizaciones = CruceFechas::dePacientes($ordenes->pluck('paciente_id')->unique()->all());

            // De qué orden es cada copia. Las anteriores a la nota `orden` se
            // reconocen por el antibiótico y la fecha.
            $porDatos = $ordenes->mapWithKeys(fn ($o) => [
                self::datos($o->paciente_id, $o->Antimicrobiano, $o->Presentacion, $o->Fec_Sumistro) => $o->id,
            ])->all();
            $copias = $muestras->where('tiene_intervencion_proa', true)->keyBy('id');
            $copiada = $copias->map(fn ($m) => $m->cruce_datos['orden']
                ?? $porDatos[self::datos($m->paciente_id, $m->antimicrobiano, $m->presentacion, $m->fecha_suministro)] ?? null)->all();
            $viejas = array_flip(array_filter($copiada, fn ($orden, $id) => $orden !== null
                && ! isset($copias[$id]->cruce_datos['orden']), ARRAY_FILTER_USE_BOTH));

            // Las que no se sabe son de intervenciones que ya no están en la base:
            // esa copia es lo único que queda y no se escribe encima.
            $libres = $muestras->reject(fn ($m) => array_key_exists($m->id, $copiada) && $copiada[$m->id] === null)
                ->groupBy('paciente_id');

            $destinos = [];
            foreach ($intervenciones as $interv) {
                $orden = $ordenes[$interv->id_deta_procedimiento];
                $suyas = $libres->get($orden->paciente_id, collect());
                $cercana = CruceFechas::muestraDe($orden, $suyas, $hospitalizaciones[$orden->paciente_id] ?? []);
                // Una copia vieja sin muestra de su hospitalización se queda donde
                // está, y sin nota: si no, la próxima vez parecería fuera de lugar.
                $muestra = $cercana ?? $suyas->firstWhere('id', $viejas[$orden->id] ?? 0);

                if ($muestra !== null) {
                    $destinos[$muestra->id] ??= [$muestra, $interv, $orden, $cercana !== null];
                }
            }

            foreach (array_diff_key(array_filter($copiada), $destinos) as $id => $orden) {
                self::escribir($copias[$id], self::vacia(), null);
                $n++;
            }

            foreach ($destinos as [$muestra, $interv, $orden, $anotar]) {
                $yaEsta = ! $anotar || ($muestra->tiene_intervencion_proa && ($muestra->cruce_datos['orden'] ?? null) === $orden->id);

                if ($interv->id === $guardada || ! $yaEsta) {
                    self::escribir($muestra, self::copia($interv, $orden), $anotar ? $orden->id : null);
                    $n++;
                }
            }
        }

        return $n;
    }

    private static function datos(int $paciente, ?string $antibiotico, ?string $presentacion, ?\DateTimeInterface $fecha): string
    {
        return implode('|', [$paciente, $antibiotico, $presentacion, $fecha?->format('Y-m-d')]);
    }

    private static function escribir(EpidemiologiaRegistro $muestra, array $datos, ?int $orden): void
    {
        $nota = array_filter(['orden' => $orden] + ($muestra->cruce_datos ?? []), fn ($v) => $v !== null);
        ksort($nota);
        $muestra->fill($datos);
        $muestra->cruce_datos = $nota ?: null;
        $muestra->save();
    }

    /** @return array<string, mixed>  una muestra sin intervención copiada */
    private static function vacia(): array
    {
        return array_fill_keys(self::CAMPOS, null) + array_fill_keys(self::BANDERAS, false);
    }

    /** @return array<string, mixed> */
    private static function copia(IntervencionProa $interv, Procedimiento $proc): array
    {
        $catalogos = array_filter([
            'sistema_internacional'  => SisInternacional::find($interv->id_sis_internacional)?->descripcion,
            'perfil_antimicrobiano'  => Perfil::find($interv->id_perfil_antimicrobiano)?->descripcion,
            'especialista_tratante'  => EspTratante::find($interv->id_esp_tratante)?->descripcion,
            'diagnostico_infeccioso' => DiagInfeccioso::find($interv->id_diag_infeccioso)?->descripcion,
            'indicacion_terapia'     => IndicacionTerapia::find($interv->id_indicacion_terapia)?->descripcion,
            'tratamiento'            => Tratamiento::find($interv->id_tratamiento)?->descripcion,
            'resultado_cultivo'      => Resultado::find($interv->id_resultado)?->descripcion,
        ], fn ($v) => !is_null($v));

        return array_merge(self::vacia(), [
            // Sección 4 — Procedimiento PROA
            'nom_sala'              => $proc->Nom_Sala,
            'num_cama'              => $proc->Num_Cama,
            'fecha_ingreso'         => $proc->F_Ingreso,
            'nombre_eps'            => $proc->Nom_Eps,
            'edad'                  => $proc->Edad,
            'cod_diag'              => $proc->Cod_Diag,
            'cie10'                 => $proc->CIE10,
            'diagnostico'           => $proc->Diagnostico,
            'antimicrobiano'        => $proc->Antimicrobiano,
            'cantidad'              => $proc->Cantidad,
            'presentacion'          => $proc->Presentacion,
            'via_aplicacion'        => $proc->Via_Aplicacion,
            'frecuencia_suministro' => $proc->Tiem_Horas,
            'dias_antibiotico'      => $proc->Dias_Antibioticos,
            'fecha_suministro'      => $proc->Fec_Sumistro,

            // Sección 5 — Intervención PROA
            'mes'                      => $interv->mes,
            'fecha_intervencion'       => $interv->fecha_intervencion,
            'fecha_inicio_antibiotico' => $interv->fecha_inicio_antibiotico,
            'dosis_suministrada'       => $interv->dosis_suministrada,
            'dosis_adecuada'           => $interv->dosis_adecuada,
            'fecha_fin_antibiotico'    => $interv->fecha_fin_antibiotico,
            'tiempo_tratamiento'       => $interv->tiempo_tratamiento,
            'duracion_adecuada'        => $interv->duracion_adecuada,
            'cultivo_previo'           => in_array($interv->cultivo_previo, ['Si', true, 1, '1'], true),
            'solicitudes_pruebas'      => $interv->solicitudes_pruebas,
            'oportunidad_reporte'      => $interv->oportunidad_reporte,
            'valoracion_grupo1'        => $interv->valoracion_grupo1,
            'valoracion_uci'           => $interv->valoracion_uci,
            'fecha_valoracion'         => $interv->fecha_valoracion,
            'ajuste_prescripcion'      => $interv->ajuste_prescripcion,
            'adherencia_proa'          => $interv->adherencia_proa,
            'adherencia_guias'         => $interv->adherencia_guias,
            'razon_no_adherencia'      => $interv->razon_no_adherencia,
            'observacion'              => $interv->observacion,

            // Banderas
            'tiene_procedimiento'     => true,
            'tiene_intervencion_proa' => true,
            'caso_cerrado'            => in_array($interv->caso_cerrado, ['Si', true, 1, '1'], true),
            'mortalidad'              => in_array($interv->mortalidad, ['Si', true, 1, '1'], true),
        ], $catalogos);
    }
}
