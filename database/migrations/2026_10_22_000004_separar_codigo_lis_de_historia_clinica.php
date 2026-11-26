<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Separa el codigo interno del laboratorio de la historia clinica del hospital.
 *
 * EL PROBLEMA
 * El campo id_historia nunca tuvo la historia clinica del hospital: tenia el
 * codigo interno del LIS (la columna "Codigo del paciente" del Excel de
 * Epicenter). Se comprobo contra el extracto de SERVINTE: de 212 pacientes
 * con valor, 208 NO coinciden con la historia real. Los valores de ProaHUV
 * son de 6 digitos; las historias del hospital son de 7 y empiezan por 2 o 3.
 *
 * COMO SE REPARTEN LOS VALORES QUE YA EXISTEN
 * No se puede vaciar el campo en bloque, porque el importador tiene un alias
 * legitimo ('HISTORIA CLINICA') por el que SI han entrado historias reales.
 * Se midio la forma de los 3.529 valores no vacios de pacientes:
 *
 *   6 digitos (forma del codigo del LIS) ..... 2.700
 *   4 o 5 digitos ............................   695
 *   7 digitos que empiezan por 2 o 3 .........   132  <- forma de historia real
 *   otros ....................................     2
 *   con algun caracter que no es digito ......     0
 *
 * Asi que se reparte por la forma del valor:
 *   - 7 digitos empezando por 2 o 3  -> es historia real, SE QUEDA en id_historia
 *   - cualquier otra cosa            -> es codigo del LIS, SE MUEVE a codigo_lis
 *
 * Ningun valor se pierde: cada uno termina en exactamente una de las dos
 * columnas, y down() lo devuelve a su sitio.
 *
 * CONSECUENCIA EN PANTALLA, A PROPOSITO
 * Despues de esto la cabecera mostrara "—" en HISTORIA CLINICA para los
 * pacientes cuyo valor era el codigo del LIS. Eso es correcto: antes mostraba
 * un numero equivocado bajo una etiqueta equivocada. El codigo del laboratorio
 * sigue visible, pero en su propio campo y con su nombre real.
 */
return new class extends Migration
{
    /**
     * Un valor tiene forma de historia clinica del hospital si tiene 7
     * caracteres y empieza por 2 o por 3.
     *
     * Se usa SUBSTR y LENGTH en lugar de REGEXP para que la migracion corra
     * igual en MySQL (el motor de la aplicacion) y en sqlite (el de las
     * pruebas). Se puede comparar solo por longitud y primer caracter porque
     * se verifico que ningun valor contiene caracteres que no sean digitos.
     */
    private const NO_ES_HISTORIA = "(LENGTH(TRIM(%1\$s)) <> 7 OR SUBSTR(TRIM(%1\$s), 1, 1) NOT IN ('2', '3'))";

    /** Tablas que guardan el campo mal usado, y donde poner la columna nueva. */
    private const TABLAS = [
        'pacientes'                  => 'id_historia',
        'seguimiento_microbiologico' => 'id_historia',
    ];

    public function up(): void
    {
        foreach (array_keys(self::TABLAS) as $tabla) {
            Schema::table($tabla, function (Blueprint $t) {
                $t->string('codigo_lis', 50)->nullable()->after('id_historia')
                  ->comment('Codigo interno del laboratorio (LIS/Epicenter). No es la historia clinica.');
                $t->index('codigo_lis');
            });
        }

        foreach (array_keys(self::TABLAS) as $tabla) {
            $this->repartir($tabla);
        }
    }

    /**
     * Mueve a codigo_lis todo valor que no tenga forma de historia clinica,
     * y deja id_historia vacio para que lo llene SERVINTE.
     */
    private function repartir(string $tabla): void
    {
        DB::table($tabla)
            ->whereNotNull('id_historia')
            ->where('id_historia', '<>', '')
            ->whereRaw(sprintf(self::NO_ES_HISTORIA, 'id_historia'))
            ->update([
                'codigo_lis'  => DB::raw('TRIM(id_historia)'),
                'id_historia' => null,
            ]);
    }

    public function down(): void
    {
        // Devolver el codigo del laboratorio a id_historia, pero solo donde
        // quedo vacio: si SERVINTE ya escribio una historia real ahi, no se
        // pisa con el codigo viejo.
        foreach (array_keys(self::TABLAS) as $tabla) {
            DB::table($tabla)
                ->whereNotNull('codigo_lis')
                ->where(function ($q) {
                    $q->whereNull('id_historia')->orWhere('id_historia', '');
                })
                ->update(['id_historia' => DB::raw('codigo_lis')]);

            Schema::table($tabla, function (Blueprint $t) {
                $t->dropIndex([ 'codigo_lis' ]);
                $t->dropColumn('codigo_lis');
            });
        }
    }
};
