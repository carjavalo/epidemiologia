<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Reconstruye servintec_episodios: una fila por atencion, con la ventana de
 * fechas en que se observo actividad y el servicio donde estuvo el paciente.
 *
 * Por que hace falta: el extracto crudo NO trae fecha de ingreso en Grupo1.
 * La unica manera de ubicar una atencion en el tiempo es mirar todas las
 * fechas que aparecen en las otras hojas. Se midio sobre el extracto real:
 *
 *   episodios en grupo1 ................. 21.935
 *   con movimiento en grupo2 ............  3.816  (17 %)
 *   con alguna fecha (cualquier hoja) ... 17.685  (81 %)
 *
 * Es decir, las hojas de diagnosticos y medicamentos rescatan la ventana de
 * 13.869 episodios que los movimientos no cubren. Sin esto, el 83 % de las
 * atenciones no se podria ubicar en el tiempo.
 *
 * Todo se hace con SQL de conjunto (no fila por fila) porque son ~120.000
 * filas de origen.
 */
class ConsolidadoServintec
{
    /**
     * Reconstruye la tabla completa desde las tablas crudas.
     *
     * @return array<string,int> conteos para mostrar al usuario
     */
    public static function reconstruir(): array
    {
        return DB::transaction(function () {
            DB::table('servintec_episodios')->delete();

            self::sembrarDesdeGrupo1();
            self::calcularVentanaDeFechas();
            self::calcularServicios();
            self::marcarServicioActual();
            self::contarDiagnosticosYOrdenes();

            return self::conteos();
        });
    }

    /** Una fila por episodio de Grupo1, con la identidad ya copiada. */
    private static function sembrarDesdeGrupo1(): void
    {
        DB::statement("
            INSERT INTO servintec_episodios
                (carga_id, episodio, documento_norm, historia, created_at, updated_at)
            SELECT carga_id, episodio, documento_norm, historia, NOW(), NOW()
            FROM servintec_grupo1
        ");
    }

    /**
     * Ventana de actividad: la primera y la ultima fecha vista para el
     * episodio en CUALQUIERA de las hojas. Tambien se anota de donde salio,
     * para poder explicarlo en pantalla ("fecha tomada de los diagnosticos,
     * este episodio no tiene movimientos registrados").
     */
    private static function calcularVentanaDeFechas(): void
    {
        DB::statement("
            UPDATE servintec_episodios e
            JOIN (
                SELECT episodio,
                       MIN(d) AS desde,
                       MAX(d) AS hasta,
                       MAX(es_mov) AS hay_mov,
                       MAX(es_dx)  AS hay_dx,
                       MAX(es_med) AS hay_med
                FROM (
                    SELECT episodio, fecha_entrada AS d, 1 AS es_mov, 0 AS es_dx, 0 AS es_med
                      FROM servintec_grupo2 WHERE fecha_entrada IS NOT NULL
                    UNION ALL
                    SELECT episodio, fecha_salida, 1, 0, 0
                      FROM servintec_grupo2 WHERE fecha_salida IS NOT NULL
                    UNION ALL
                    SELECT episodio, fecha_egreso_episodio, 1, 0, 0
                      FROM servintec_grupo2 WHERE fecha_egreso_episodio IS NOT NULL
                    UNION ALL
                    SELECT episodio, fecha_dx, 0, 1, 0
                      FROM servintec_cie10 WHERE fecha_dx IS NOT NULL
                    UNION ALL
                    SELECT episodio, fecha_orden, 0, 0, 1
                      FROM servintec_medicamentos WHERE fecha_orden IS NOT NULL
                ) AS fechas
                GROUP BY episodio
            ) v ON v.episodio = e.episodio
            SET e.fecha_desde = DATE(v.desde),
                e.fecha_hasta = DATE(v.hasta),
                e.tiene_movimiento = v.hay_mov,
                e.origen_fechas = CASE
                    WHEN (v.hay_mov + v.hay_dx + v.hay_med) > 1 THEN 'mixto'
                    WHEN v.hay_mov = 1 THEN 'movimientos'
                    WHEN v.hay_dx  = 1 THEN 'diagnosticos'
                    ELSE 'medicamentos'
                END,
                e.updated_at = NOW()
        ");
    }

    /** Servicio de ingreso y conteo de movimientos (solo grupo2). */
    private static function calcularServicios(): void
    {
        DB::statement("
            UPDATE servintec_episodios e
            JOIN (
                SELECT episodio,
                       COUNT(*)                        AS n,
                       MAX(fecha_egreso_episodio)      AS egreso,
                       MAX(servicio_ingreso_episodio)  AS serv_ingreso
                FROM servintec_grupo2
                GROUP BY episodio
            ) g ON g.episodio = e.episodio
            SET e.n_movimientos    = g.n,
                e.fecha_egreso     = g.egreso,
                e.egresado         = IF(g.egreso IS NULL, 0, 1),
                e.servicio_ingreso = g.serv_ingreso,
                e.updated_at       = NOW()
        ");

        // Por defecto el servicio actual es el del ultimo movimiento.
        DB::statement("
            UPDATE servintec_episodios e
            JOIN servintec_grupo2 g ON g.episodio = e.episodio
            JOIN (
                SELECT episodio, MAX(secuencia) AS sec
                FROM servintec_grupo2
                GROUP BY episodio
            ) ult ON ult.episodio = g.episodio AND ult.sec = g.secuencia
            SET e.servicio_actual = g.servicio_nombre,
                e.updated_at      = NOW()
        ");
    }

    /**
     * Si hay un movimiento sin fecha de salida, el paciente seguia ahi cuando
     * se corto el extracto: ese es el servicio actual de verdad, y el episodio
     * queda marcado como abierto al corte.
     *
     * Se toma el de mayor secuencia para que el resultado sea determinista
     * (el extracto trae 49 movimientos intermedios sin salida, que son errores
     * de registro conocidos).
     */
    private static function marcarServicioActual(): void
    {
        DB::statement("
            UPDATE servintec_episodios e
            JOIN servintec_grupo2 g ON g.episodio = e.episodio
            JOIN (
                SELECT episodio, MAX(secuencia) AS sec
                FROM servintec_grupo2
                WHERE fecha_salida IS NULL
                GROUP BY episodio
            ) ab ON ab.episodio = g.episodio AND ab.sec = g.secuencia
            SET e.servicio_actual   = g.servicio_nombre,
                e.abierto_al_corte  = 1,
                e.updated_at        = NOW()
        ");
    }

    private static function contarDiagnosticosYOrdenes(): void
    {
        DB::statement("
            UPDATE servintec_episodios e
            JOIN (SELECT episodio, COUNT(*) AS n FROM servintec_cie10 GROUP BY episodio) d
              ON d.episodio = e.episodio
            SET e.n_diagnosticos = d.n, e.updated_at = NOW()
        ");

        DB::statement("
            UPDATE servintec_episodios e
            JOIN (SELECT episodio, COUNT(*) AS n FROM servintec_medicamentos GROUP BY episodio) m
              ON m.episodio = e.episodio
            SET e.n_ordenes = m.n, e.updated_at = NOW()
        ");
    }

    /** @return array<string,int> */
    private static function conteos(): array
    {
        $t = DB::table('servintec_episodios');

        return [
            'episodios'        => (clone $t)->count(),
            'con_fecha'        => (clone $t)->whereNotNull('fecha_desde')->count(),
            'sin_fecha'        => (clone $t)->whereNull('fecha_desde')->count(),
            'con_movimiento'   => (clone $t)->where('tiene_movimiento', true)->count(),
            'abiertos_corte'   => (clone $t)->where('abierto_al_corte', true)->count(),
            'egresados'        => (clone $t)->where('egresado', true)->count(),
            'con_servicio'     => (clone $t)->whereNotNull('servicio_actual')->count(),
            'con_diagnostico'  => (clone $t)->where('n_diagnosticos', '>', 0)->count(),
            'con_orden'        => (clone $t)->where('n_ordenes', '>', 0)->count(),
        ];
    }
}
