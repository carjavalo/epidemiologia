<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marca cada fila de deta_procedimientos como antimicrobiano o no.
 *
 * POR QUE
 * El extracto de SERVINTE trae 66.990 ordenes de medicamento e insumo, de las
 * cuales unas 3.200 son antimicrobianos y el resto son acetaminofen, omeprazol,
 * jeringas, apositos y soluciones. Antes se proyectaban SOLO los
 * antimicrobianos y las demas se quedaban por fuera del bloque PROA.
 *
 * La decision es que entren todas, pero distinguidas: el bloque PROA muestra
 * primero los antimicrobianos (que son los que llevan curso de tratamiento) y
 * el resto aparte. Asi no se pierde ninguna orden y la seccion de antibioticos
 * sigue siendo legible.
 *
 * IMPORTA PARA LOS CURSOS DE TRATAMIENTO
 * App\Support\ProaCursos agrupa las dosis en cursos de 7 dias, y
 * RegistrosController las agrupa antes por el nombre del antimicrobiano. Sin
 * esta marca, una jeringa abriria su propio "curso de tratamiento".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deta_procedimientos', function (Blueprint $tabla) {
            $tabla->boolean('es_antimicrobiano')->default(false)->after('Antimicrobiano')
                  ->comment('1 = antimicrobiano (lleva curso de tratamiento); 0 = otro medicamento o insumo');
            $tabla->index(['es_antimicrobiano', 'Cod_Episodio']);
        });

        // Las filas que ya existan vienen del TXT de PROA, que solo traia
        // antimicrobianos: se marcan todas como tal.
        DB::table('deta_procedimientos')
            ->whereNotNull('Antimicrobiano')
            ->where('Antimicrobiano', '<>', '')
            ->update(['es_antimicrobiano' => true]);
    }

    public function down(): void
    {
        Schema::table('deta_procedimientos', function (Blueprint $tabla) {
            $tabla->dropIndex(['es_antimicrobiano', 'Cod_Episodio']);
            $tabla->dropColumn('es_antimicrobiano');
        });
    }
};
