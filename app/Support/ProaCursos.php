<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Agrupa las dosis de un antibiótico en "cursos de tratamiento".
 *
 * Un curso ideal dura 7 días. Qué abre un curso nuevo depende de lo que trae
 * cada fuente:
 *
 *   - El TXT de antibióticos trae las órdenes de cada día. Mientras no pasen 7
 *     días sin órdenes, el tratamiento sigue siendo el mismo, dure lo que dure:
 *     así se ve cuántos días lleva por encima de los 7.
 *   - El Excel anterior traía una fila por inicio de antibiótico, no por día.
 *     Ahí la fecha se compara con el inicio del curso: a 7 o más días (el día 8
 *     en adelante) es un curso NUEVO.
 *
 * Una orden viene del TXT si tiene `huella` (ver ImportadorProaTxt).
 */
class ProaCursos
{
    /** Días que dura idealmente un curso. */
    public const DIAS_CURSO = 7;

    /**
     * @param  iterable         $dosis            Colección de Procedimiento (usa Fec_Sumistro y huella).
     * @param  Collection|null  $intervenciones   Indexada por id de dosis. La representativa de un curso
     *         es la dosis que ya tiene intervención, si la hay: al subir después un archivo más antiguo
     *         el curso empieza antes, y sin esto lo ya registrado aparecería como pendiente.
     * @return array<int, array{inicio: ?Carbon, ultima: ?Carbon, representativa: mixed, dosis: Collection}>
     *         Cursos ordenados por fecha de inicio. `ultima` es la fecha de la última orden conocida;
     *         null si el curso viene del Excel anterior, que no la traía.
     */
    public static function agrupar($dosis, ?Collection $intervenciones = null): array
    {
        $ordenadas = collect($dosis)
            ->sortBy([
                fn ($a, $b) => self::orden($a) <=> self::orden($b),
                fn ($a, $b) => $a->id <=> $b->id,
            ])
            ->values();

        $cursos = [];

        foreach ($ordenadas as $dose) {
            $fecha = $dose->Fec_Sumistro
                ? Carbon::parse($dose->Fec_Sumistro)->startOfDay()
                : null;
            $diaria = $fecha !== null && filled($dose->huella ?? null);

            $ubicada = false;

            // Una orden diaria puede continuar dos cursos que las filas del formato
            // anterior habían dejado aparte: entonces es uno solo.
            while ($diaria && ($n = count($cursos)) > 1 && $cursos[$n - 2]['fin']->diffInDays($fecha) < self::DIAS_CURSO) {
                $ultimo = array_pop($cursos);
                $cursos[$n - 2]['dosis'] = $cursos[$n - 2]['dosis']->concat($ultimo['dosis']);
                $cursos[$n - 2]['fin'] = $ultimo['fin'];
                $cursos[$n - 2]['ultima'] = $ultimo['ultima'];
            }

            // Las órdenes vienen por fecha: solo puede ser del último curso.
            foreach (array_slice($cursos, -1, 1, true) as $i => $curso) {
                // Con una sola orden diaria el curso ya se cuenta por días.
                $porDias = $diaria || $curso['ultima'] !== null;
                $referencia = $porDias ? $curso['fin'] : $curso['inicio'];
                $mismoNulo = ($fecha === null && $curso['inicio'] === null);
                $dentroDe7 = ($fecha !== null && $referencia !== null
                    && $referencia->diffInDays($fecha) < self::DIAS_CURSO);

                if ($mismoNulo || $dentroDe7) {
                    $cursos[$i]['dosis']->push($dose);
                    $cursos[$i]['fin'] = $fecha;
                    $cursos[$i]['ultima'] = $porDias ? $fecha : null;
                    $ubicada = true;
                    break;
                }
            }

            if (!$ubicada) {
                $cursos[] = [
                    'inicio' => $fecha,
                    'fin'    => $fecha,
                    'ultima' => $diaria ? $fecha : null,
                    'dosis'  => collect([$dose]),
                ];
            }
        }

        // Dosis representativa de cada curso: la primera de la fecha más
        // temprana, o la que ya tiene intervención.
        foreach ($cursos as $i => $curso) {
            $cursos[$i]['representativa'] = ($intervenciones
                ? $curso['dosis']->first(fn ($d) => $intervenciones->has($d->id))
                : null) ?? $curso['dosis']->first();
            unset($cursos[$i]['fin']);
        }

        return $cursos;
    }

    /**
     * Día del tratamiento, empezando en 1. Si se conoce la última orden, cuenta
     * hasta ella: después de esa fecha no se sabe si el antibiótico siguió. Si
     * no, cuenta hasta hoy. Devuelve null si no hay fecha de inicio.
     */
    public static function diaActual(?Carbon $inicio, ?Carbon $ultima = null): ?int
    {
        if ($inicio === null) {
            return null;
        }

        return (int) $inicio->copy()->startOfDay()->diffInDays($ultima?->copy()->startOfDay() ?? Carbon::today()) + 1;
    }

    private static function orden(object $dosis): string
    {
        return $dosis->Fec_Sumistro ? Carbon::parse($dosis->Fec_Sumistro)->format('Y-m-d') : '9999-12-31';
    }
}
