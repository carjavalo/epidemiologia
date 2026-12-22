<?php

use App\Support\GruposServicio;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Grupos de clasificación de servicios, con su color.
 *
 * Cada servicio del catálogo puede pertenecer a un grupo (UCI adulto, UCI
 * pediátrica, hospitalización adulto…). Registros pinta la tarjeta de cada
 * servicio con el color de su grupo. Al migrar se carga la clasificación
 * inicial que entregó el comité; después se administra en Servicios.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('servicio_grupos')) {
            Schema::create('servicio_grupos', function (Blueprint $table) {
                $table->id();
                // Opcional: hay servicios que comparten color sin tener grupo definido.
                $table->string('nombre', 80)->nullable()->unique();
                $table->char('color', 7)->default('#2A377E');
                $table->unsignedSmallInteger('orden')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('servicios', 'grupo_id')) {
            Schema::table('servicios', function (Blueprint $table) {
                $table->foreignId('grupo_id')->nullable()->after('nombre')
                    ->constrained('servicio_grupos')->nullOnDelete();
            });
        }

        GruposServicio::sembrar();
    }

    public function down(): void
    {
        if (Schema::hasColumn('servicios', 'grupo_id')) {
            Schema::table('servicios', function (Blueprint $table) {
                $table->dropConstrainedForeignId('grupo_id');
            });
        }

        Schema::dropIfExists('servicio_grupos');
    }
};
