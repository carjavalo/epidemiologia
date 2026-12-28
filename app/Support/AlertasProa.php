<?php

namespace App\Support;

use App\Models\Notificacion;
use App\Models\Procedimiento;
use Carbon\Carbon;

/**
 * Notificaciones que nacen de los cursos de antibiótico: los que ya superaron
 * los 7 días y los que se reinician. Deduplica por curso, así que se puede
 * llamar muchas veces sin repetir avisos.
 */
class AlertasProa
{
    /** Un curso que empezó hace más de esto es histórico y no se avisa. */
    private const DIAS_CURSO_NUEVO = 60;

    private const COLUMNAS = ['id', 'Num_Ident', 'Antimicrobiano', 'Fec_Sumistro', 'huella'];

    /**
     * Tratamientos que pasan de 7 días (día 8 en adelante).
     *
     * @param  int  $dias  Solo considera cursos iniciados en los últimos N días
     *                     (evita marcar tratamientos antiguos del histórico).
     * @return int  Notificaciones creadas.
     */
    public static function revisarTratamientosLargos(int $dias = 30): int
    {
        $desde = Carbon::today()->subDays($dias);

        // Pares (documento, antibiótico) con al menos una dosis reciente.
        $pares = Procedimiento::query()
            ->where('es_antimicrobiano', true)
            ->whereNotNull('Fec_Sumistro')
            ->where('Fec_Sumistro', '>=', $desde->format('Y-m-d'))
            ->whereNotNull('Num_Ident')->where('Num_Ident', '<>', '')
            ->whereNotNull('Antimicrobiano')->where('Antimicrobiano', '<>', '')
            ->select('Num_Ident', 'Antimicrobiano')
            ->distinct()
            ->get();

        $creadas = 0;

        foreach ($pares as $par) {
            foreach (self::cursos($par->Num_Ident, $par->Antimicrobiano) as $curso) {
                $inicio = $curso['inicio'];
                $dia = ProaCursos::diaActual($inicio, $curso['ultima']);

                // Solo cursos que superan los 7 días y que son recientes.
                if ($dia === null || $dia <= ProaCursos::DIAS_CURSO || $inicio->lt($desde)) {
                    continue;
                }

                $creadas += self::avisar('curso_largo', $curso, $par->Num_Ident, 'Tratamiento supera 7 días: ' . $par->Antimicrobiano,
                    'El tratamiento de ' . $par->Antimicrobiano . ' (paciente doc. ' . $par->Num_Ident . ') iniciado el '
                    . $inicio->format('d/m/Y') . ' lleva ' . $dia . ' días, superando los 7 días ideales.');
            }
        }

        return $creadas;
    }

    /**
     * Cursos que abrió una importación: el mismo antibiótico, en el mismo
     * paciente, después de 7 o más días sin él.
     *
     * @param  int[]  $nuevas  ids de las dosis recién guardadas
     * @return int  Notificaciones creadas.
     */
    public static function avisarCursosNuevos(array $nuevas): int
    {
        $creadas = 0;
        $desde = Carbon::today()->subDays(self::DIAS_CURSO_NUEVO);
        $pares = collect();

        foreach (array_chunk($nuevas, 1000) as $ids) {
            $pares = $pares->concat(Procedimiento::whereIn('id', $ids)
                ->where('Fec_Sumistro', '>=', $desde->format('Y-m-d'))
                ->whereNotNull('Num_Ident')->whereNotNull('Antimicrobiano')
                ->select('Num_Ident', 'Antimicrobiano')->distinct()->get());
        }

        $nuevas = array_flip($nuevas);

        foreach ($pares->unique(fn ($p) => $p->Num_Ident . '|' . $p->Antimicrobiano) as $par) {
            // El primer curso no es un re-tratamiento.
            foreach (array_slice(self::cursos($par->Num_Ident, $par->Antimicrobiano), 1) as $curso) {
                if (! isset($nuevas[$curso['representativa']->id]) || $curso['inicio'] === null || $curso['inicio']->lt($desde)) {
                    continue;
                }

                $creadas += self::avisar('deta_procedimientos', $curso, $par->Num_Ident, 'Nuevo tratamiento: ' . $par->Antimicrobiano,
                    'Se detectó un nuevo curso de ' . $par->Antimicrobiano . ' (paciente doc. ' . $par->Num_Ident
                    . ') iniciado el ' . $curso['inicio']->format('d/m/Y')
                    . ', a más de 7 días del curso anterior del mismo antibiótico.');
            }
        }

        return $creadas;
    }

    private static function cursos(string $documento, string $antibiotico): array
    {
        return ProaCursos::agrupar(
            Procedimiento::where('Num_Ident', $documento)->where('Antimicrobiano', $antibiotico)
                ->where('es_antimicrobiano', true)->get(self::COLUMNAS)
        );
    }

    /** La referencia distingue los dos avisos de un mismo curso. */
    private static function avisar(string $referencia, array $curso, string $documento, string $titulo, string $mensaje): int
    {
        return Notificacion::crear([
            'tipo'             => 'proa',
            'titulo'           => $titulo,
            'mensaje'          => $mensaje,
            'url'              => Notificacion::urlRegistroPaciente($documento),
            'referencia_tabla' => $referencia,
            'referencia_id'    => $curso['representativa']->id,
        ]) ? 1 : 0;
    }
}
