<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resumen de un episodio de SERVINTE: una fila por atencion, con la ventana
 * de fechas en que se observo actividad y el servicio donde estuvo.
 *
 * Existe porque el extracto crudo no trae fecha de ingreso en Grupo1: la
 * unica forma de saber cuando ocurrio una atencion es mirar todas las fechas
 * de las otras hojas (movimientos, diagnosticos, ordenes de medicamento).
 * Hacer ese calculo en cada consulta seria caro, asi que se materializa aqui
 * una sola vez al terminar el cargue.
 *
 * Es una tabla derivada: se puede reconstruir en cualquier momento con
 * `php artisan servintec:consolidar` sin perder nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servintec_episodios', function (Blueprint $tabla) {
            $tabla->id();
            $tabla->foreignId('carga_id')->constrained('servintec_cargas')->cascadeOnDelete();
            $tabla->string('episodio', 20);

            // Identidad, copiada de grupo1 para no tener que unir en cada consulta.
            $tabla->string('documento_norm', 30)->nullable();
            $tabla->string('historia', 30)->nullable();
            $tabla->string('tipo_episodio', 10)->nullable();

            // Ventana de actividad observada. Es lo mejor que se puede saber
            // con este extracto: NO es la fecha de ingreso oficial.
            $tabla->date('fecha_desde')->nullable();
            $tabla->date('fecha_hasta')->nullable();
            $tabla->date('fecha_egreso')->nullable();
            $tabla->boolean('egresado')->default(false);
            $tabla->boolean('abierto_al_corte')->default(false);

            // De donde salio la ventana, para poder explicarla en pantalla.
            $tabla->boolean('tiene_movimiento')->default(false);  // grupo2 lo cubre
            $tabla->string('origen_fechas', 40)->nullable();      // movimientos|diagnosticos|medicamentos|mixto

            // Servicios. Solo existen si grupo2 cubre el episodio (~17 %).
            $tabla->string('servicio_ingreso', 150)->nullable();
            $tabla->string('servicio_actual', 150)->nullable();
            $tabla->string('servicio_egreso', 150)->nullable();
            $tabla->unsignedSmallInteger('n_movimientos')->default(0);
            $tabla->unsignedSmallInteger('n_diagnosticos')->default(0);
            $tabla->unsignedSmallInteger('n_ordenes')->default(0);

            $tabla->timestamps();

            $tabla->unique('episodio');
            $tabla->index(['documento_norm', 'fecha_desde']);
            $tabla->index('historia');
            $tabla->index('fecha_desde');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servintec_episodios');
    }
};
