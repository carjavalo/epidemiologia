<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repara la bitácora de actividad en las bases donde `actividades.id` quedó
 * sin llave primaria y sin AUTO_INCREMENT.
 *
 * Pasa cuando la tabla se restaura desde un volcado al que le faltan los
 * ALTER TABLE del final (el de producción del 26/11/2026 está así). Sin
 * AUTO_INCREMENT cada Actividad::registrar() falla con "Field 'id' doesn't
 * have a default value", y la bitácora deja de anotar sin que nadie lo note:
 * en ese volcado la última actividad es del 29/07/2026.
 *
 * Solo revisa y corrige: donde la tabla ya está bien no hace nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || ! Schema::hasTable('actividades')) {
            return;
        }

        $columna = DB::selectOne(
            "SELECT EXTRA AS extra FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'actividades' AND COLUMN_NAME = 'id'"
        );

        if ($columna === null || str_contains(strtolower((string) $columna->extra), 'auto_increment')) {
            return;
        }

        $tieneLlave = DB::selectOne(
            "SELECT 1 AS si FROM information_schema.TABLE_CONSTRAINTS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'actividades'
                AND CONSTRAINT_TYPE = 'PRIMARY KEY'"
        ) !== null;

        // AUTO_INCREMENT exige que la columna sea llave, así que si falta la
        // llave las dos cosas van en la misma sentencia.
        DB::statement(
            'ALTER TABLE actividades MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT'
            .($tieneLlave ? '' : ', ADD PRIMARY KEY (id)')
        );
    }

    /**
     * No se deshace: quitar la llave volvería a romper la bitácora.
     */
    public function down(): void
    {
    }
};
