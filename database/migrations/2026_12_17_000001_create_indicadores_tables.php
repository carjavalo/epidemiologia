<?php

use Database\Seeders\IndicadoresSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo de indicadores: reemplaza las hojas de Google «DIAS CAMA OCUPADA_CAMA
 * DISPONIBLE» y «DIAS DISPOSITIVO».
 *
 * Lo que en las hojas se digita (días cama, días dispositivo, camas
 * instaladas) queda en estas tablas. Lo que en las hojas se contaba con
 * COUNTIFS o con el Apps Script (infecciones) no se guarda: se cuenta al
 * consultar desde seguimiento_microbiologico.
 *
 *   indicador_salas          las 55 filas de las hojas (40 Cali, 15 Cartago)
 *   indicador_capacidades    camas instaladas de cada sala, con fecha de vigencia
 *   indicador_sala_servicio  qué servicio de la app cae en qué sala
 *   indicador_mensual        lo digitado por sala y mes
 *   indicador_cierres        meses cerrados por sede (ya no se editan)
 *   indicador_reglas         qué cuenta como IAAS y qué sitio va con cada dispositivo
 *
 * Al final siembra el catálogo base (salas, camas y mapeo) desde database/data,
 * para que el módulo funcione con solo correr las migraciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('indicador_salas', function (Blueprint $t) {
            $t->id();
            $t->string('nombre', 150)->unique();
            $t->string('sede', 20);
            $t->unsignedSmallInteger('orden')->default(0);
            // Claves de Indicadores::GRUPOS a las que pertenece la sala.
            $t->json('grupos')->nullable();
            // false = la sala no lleva días dispositivo (no aparece en esa hoja).
            $t->boolean('usa_dispositivos')->default(true);
            $t->boolean('activo')->default(true);
            $t->timestamps();

            $t->index(['sede', 'orden']);
        });

        Schema::create('indicador_capacidades', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sala_id')->constrained('indicador_salas')->cascadeOnDelete();
            $t->unsignedSmallInteger('camas');
            $t->date('vigente_desde');
            $t->timestamps();

            $t->unique(['sala_id', 'vigente_desde']);
        });

        Schema::create('indicador_sala_servicio', function (Blueprint $t) {
            $t->id();
            // Nombre del servicio tal como se muestra y su clave normalizada
            // (Estandarizador::clave), que es por lo que se busca.
            $t->string('servicio', 190);
            $t->string('clave', 190)->unique();
            $t->foreignId('sala_id')->constrained('indicador_salas')->cascadeOnDelete();
            $t->timestamps();
        });

        Schema::create('indicador_mensual', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sala_id')->constrained('indicador_salas')->cascadeOnDelete();
            $t->unsignedSmallInteger('anio');
            $t->unsignedTinyInteger('mes');
            $t->unsignedInteger('dias_cama_ocupada')->nullable();
            // null = se calcula con las camas vigentes × días del mes.
            $t->unsignedInteger('dias_cama_disponible')->nullable();
            $t->unsignedInteger('dias_urinario')->nullable();
            $t->unsignedInteger('dias_ventilador')->nullable();
            $t->unsignedInteger('dias_picc')->nullable();
            $t->unsignedInteger('dias_cvc')->nullable();
            // manual = pantalla de captura; hoja = importado de las hojas de Google.
            $t->string('fuente', 20)->default('manual');
            $t->foreignId('actualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->unique(['sala_id', 'anio', 'mes']);
            $t->index(['anio', 'mes']);
        });

        Schema::create('indicador_cierres', function (Blueprint $t) {
            $t->id();
            $t->string('sede', 20);
            $t->unsignedSmallInteger('anio');
            $t->unsignedTinyInteger('mes');
            $t->foreignId('cerrado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->unique(['sede', 'anio', 'mes']);
        });

        Schema::create('indicador_reglas', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 60)->unique();
            $t->json('valor')->nullable();
            $t->timestamps();
        });

        (new IndicadoresSeeder())->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('indicador_reglas');
        Schema::dropIfExists('indicador_cierres');
        Schema::dropIfExists('indicador_mensual');
        Schema::dropIfExists('indicador_sala_servicio');
        Schema::dropIfExists('indicador_capacidades');
        Schema::dropIfExists('indicador_salas');
    }
};
