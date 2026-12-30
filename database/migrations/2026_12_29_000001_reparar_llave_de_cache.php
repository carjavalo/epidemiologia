<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pone la llave primaria de `cache` y `cache_locks` donde falta.
 *
 * Es el mismo daño que se reparó en `actividades`: la base de producción se
 * restauró de un volcado sin los ALTER TABLE del final. Sin la llave, guardar
 * algo que ya existe no lo reemplaza: agrega otra fila, y al leer sale la más
 * vieja. La tabla crece sin parar y lo guardado nunca queda al día.
 *
 * Donde la llave ya está no hace nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (['cache', 'cache_locks'] as $tabla) {
            $tieneLlave = DB::selectOne(
                "SELECT 1 AS si FROM information_schema.TABLE_CONSTRAINTS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'PRIMARY KEY'", [$tabla]
            ) !== null;

            if ($tieneLlave || ! Schema::hasTable($tabla)) {
                continue;
            }

            // Con claves repetidas no se puede poner la llave. Son copias de datos
            // que la aplicación vuelve a calcular sola: no se pierde nada.
            DB::table($tabla)->delete();
            DB::statement("ALTER TABLE {$tabla} ADD PRIMARY KEY (`key`)");
        }
    }

    /** No se deshace: quitar la llave volvería a dañar la tabla. */
    public function down(): void
    {
    }
};
