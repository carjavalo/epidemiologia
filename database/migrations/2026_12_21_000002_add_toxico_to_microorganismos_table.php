<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Microorganismos tóxicos: al elegir o abrir uno de ellos, el formulario
 * muestra un aviso informativo con el texto que se configure en el catálogo.
 *
 * Se marca de entrada Clostridioides difficile (con su nombre antiguo, que
 * es como suele llegar del laboratorio). Los demás se marcan en el catálogo.
 */
return new class extends Migration
{
    private const AVISO = 'Microorganismo productor de toxinas. Verifica las precauciones y la notificación que correspondan.';

    public function up(): void
    {
        Schema::table('microorganismos', function (Blueprint $table) {
            if (! Schema::hasColumn('microorganismos', 'es_toxico')) {
                $table->boolean('es_toxico')->default(false)->after('descripcion');
            }
            if (! Schema::hasColumn('microorganismos', 'aviso')) {
                $table->string('aviso', 500)->nullable()->after('es_toxico');
            }
        });

        foreach (['Clostridioides difficile', 'Clostridium difficile'] as $nombre) {
            $existe = DB::table('microorganismos')->whereRaw('LOWER(descripcion) = ?', [mb_strtolower($nombre)])->first();

            if ($existe) {
                DB::table('microorganismos')->where('id', $existe->id)->update([
                    'es_toxico' => true,
                    'aviso'     => $existe->aviso ?? self::AVISO,
                ]);
                continue;
            }

            DB::table('microorganismos')->insert([
                'descripcion' => $nombre,
                'es_toxico'   => true,
                'aviso'       => self::AVISO,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('microorganismos', function (Blueprint $table) {
            $table->dropColumn(['es_toxico', 'aviso']);
        });
    }
};
