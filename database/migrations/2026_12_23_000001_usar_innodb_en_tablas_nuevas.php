<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El servidor de producción crea las tablas como MyISAM si no se le dice otra
 * cosa, y MyISAM ignora las llaves foráneas y las transacciones. Las tablas de
 * indicadores y de grupos de servicios quedaron así. Aquí pasan a InnoDB y se
 * agregan las llaves que faltaron. Donde ya están bien, no hace nada.
 */
return new class extends Migration
{
    private const TABLAS = [
        'servicio_grupos', 'indicador_salas', 'indicador_capacidades', 'indicador_sala_servicio',
        'indicador_mensual', 'indicador_cierres', 'indicador_reglas',
    ];

    /** [tabla, columna, tabla a la que apunta, qué pasa al borrar allá] */
    private const LLAVES = [
        ['servicios', 'grupo_id', 'servicio_grupos', 'set null'],
        ['indicador_capacidades', 'sala_id', 'indicador_salas', 'cascade'],
        ['indicador_sala_servicio', 'sala_id', 'indicador_salas', 'cascade'],
        ['indicador_mensual', 'sala_id', 'indicador_salas', 'cascade'],
        ['indicador_mensual', 'actualizado_por', 'users', 'set null'],
        ['indicador_cierres', 'cerrado_por', 'users', 'set null'],
    ];

    public function up(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::TABLAS as $tabla) {
            $motor = DB::table('information_schema.tables')
                ->where('table_schema', DB::connection()->getDatabaseName())
                ->where('table_name', $tabla)
                ->value('engine');

            if ($motor !== null && strcasecmp($motor, 'InnoDB') !== 0) {
                DB::statement("ALTER TABLE `{$tabla}` ENGINE=InnoDB");
            }
        }

        foreach (self::LLAVES as [$tabla, $columna, $destino, $alBorrar]) {
            $existe = collect(Schema::getForeignKeys($tabla))->contains(fn ($llave) => $llave['columns'] === [$columna]);
            if ($existe) {
                continue;
            }

            // Sin la llave pudo quedar apuntando a algo ya borrado.
            if ($alBorrar === 'set null') {
                DB::table($tabla)->whereNotNull($columna)
                    ->whereNotIn($columna, DB::table($destino)->select('id'))
                    ->update([$columna => null]);
            }

            Schema::table($tabla, function (Blueprint $table) use ($columna, $destino, $alBorrar) {
                $table->foreign($columna)->references('id')->on($destino)->onDelete($alBorrar);
            });
        }
    }

    public function down(): void
    {
        // No se devuelve a MyISAM: se perderían las llaves.
    }
};
