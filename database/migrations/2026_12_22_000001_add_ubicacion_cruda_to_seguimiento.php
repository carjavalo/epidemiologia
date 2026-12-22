<?php

use App\Support\TextosServicio;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El servicio tal como llegó en el archivo. `ubicacion` guarda el nombre del
 * catálogo; sin el texto original, un vínculo equivocado no se podía deshacer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seguimiento_microbiologico', function (Blueprint $table) {
            $table->string('ubicacion_cruda', 255)->nullable()->after('ubicacion');
        });

        // «Unidad de Quemados (UCI)» era una variante de «Unidad de Quemados» y
        // ahora es un servicio aparte: su propio nombre debe llevar a él.
        TextosServicio::reconocerNombres();
    }

    public function down(): void
    {
        Schema::table('seguimiento_microbiologico', function (Blueprint $table) {
            $table->dropColumn('ubicacion_cruda');
        });
    }
};
