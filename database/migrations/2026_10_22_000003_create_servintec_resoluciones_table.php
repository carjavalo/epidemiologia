<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitacora del cruce: una fila por registro de microbiologia, diciendo si se
 * pudo amarrar a una atencion de SERVINTE y, si no, por que no.
 *
 * Es el corazon de la trazabilidad que pidio el usuario: nada se adivina en
 * silencio. Si un dato no se pudo recuperar queda escrito el motivo exacto,
 * y la pagina puede mostrar la lista de pendientes en vez de un guion sin
 * explicacion.
 *
 * Tambien es tabla derivada: se reconstruye con `servintec:cruzar`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servintec_resoluciones', function (Blueprint $tabla) {
            $tabla->id();
            $tabla->foreignId('carga_id')->nullable()
                  ->constrained('servintec_cargas')->nullOnDelete();

            $tabla->unsignedBigInteger('seguimiento_id');
            $tabla->unsignedBigInteger('paciente_id')->nullable();
            $tabla->string('documento_norm', 30)->nullable();
            $tabla->date('fecha_toma')->nullable();   // la fecha con la que se ancla

            // resuelto  = hay un episodio y se puede usar
            // ambiguo   = hay mas de un candidato igual de valido, lo decide una persona
            // pendiente = no se pudo, y el motivo dice por que
            $tabla->string('estado', 15)->default('pendiente');

            // Motivo legible por maquina. Se usa para agrupar los pendientes:
            //   sin_documento | documento_corto | fuera_de_extracto | sin_fecha
            //   solo_posterior | previo_lejano | episodio_sin_fecha | varios_episodios
            $tabla->string('motivo', 30)->nullable();

            // exacta     = la fecha de toma cae dentro de la ventana del episodio
            // aproximada = se tomo el episodio anterior mas cercano
            $tabla->string('confianza', 15)->nullable();

            $tabla->string('episodio', 20)->nullable();
            $tabla->string('historia_servinte', 30)->nullable();
            $tabla->integer('dias_distancia')->nullable();   // 0 si cae dentro
            $tabla->unsignedSmallInteger('n_candidatos')->default(0);

            // Los episodios que se consideraron, para poder auditar la decision.
            $tabla->json('candidatos')->nullable();

            $tabla->timestamps();

            $tabla->unique('seguimiento_id');
            $tabla->index(['estado', 'motivo']);
            $tabla->index('documento_norm');
            $tabla->index('episodio');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servintec_resoluciones');
    }
};
