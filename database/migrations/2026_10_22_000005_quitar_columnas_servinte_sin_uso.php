<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deja en las tablas de SERVINTE solo las columnas que la pagina pide en sus
 * formularios, mas las llaves y las fechas que el modelo necesita.
 *
 * Decision del usuario: "por ahora solo procese los campos que esta
 * requiriendo la pagina en sus formularios". De 48 columnas extraidas quedan
 * 32. Las 16 que se van no tienen ningun campo ni etiqueta que las muestre.
 *
 * LO QUE SE QUEDA SIN TENER ETIQUETA, porque sin ello el modelo no funciona:
 *   - 'episodio' en las cuatro hojas: es la llave que las une.
 *   - 'secuencia' y 'sec_dx': la llave unica de cada fila. Sin ellas, volver
 *     a cargar el mismo archivo duplicaria todo.
 *   - 'fecha_salida': es lo que distingue "sigue en el servicio" de "egreso".
 *   - 'fecha_dx' y 'fecha_orden': ubican en el tiempo el 83 % de atenciones
 *     que la hoja de movimientos no cubre (17.658 contra 3.811).
 *   - 'codigo_item': clasifica antimicrobiano contra insumo.
 *   - 'unidad': sin ella la dosis no dice nada ("2" de que).
 *
 * Es reversible: down() devuelve las columnas. Quedan vacias, porque el dato
 * esta en el Excel: para repoblarlas hay que volver a importar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servintec_grupo1', function (Blueprint $t) {
            // zona (urbano/rural), tipo de atencion y regimen del pagador:
            // ninguno tiene campo ni etiqueta en la pagina.
            $t->dropColumn(['zona', 'tipo_episodio', 'tipo_pagador']);
        });

        Schema::table('servintec_grupo2', function (Blueprint $t) {
            // La historia de grupo2 es la misma de grupo1 (0 discrepancias
            // comprobadas), asi que sobra junto con su indice.
            $t->dropIndex(['historia']);
            $t->dropColumn([
                'historia',
                'servicio_cod',                // se muestra el nombre, no el codigo
                'ubicacion_actual_cod',        // 13 de sus codigos no tienen nombre
                'servicio_egreso_episodio',    // sin campo en la pagina
            ]);
        });

        Schema::table('servintec_cie10', function (Blueprint $t) {
            $t->dropColumn([
                'historia',      // repetida de grupo1
                'estado',        // C/E/R/D, sin campo
                'dx_egreso',     // sin campo
            ]);
        });

        Schema::table('servintec_medicamentos', function (Blueprint $t) {
            $t->dropColumn([
                'historia',             // repetida de grupo1
                'sala',                 // el servicio sale de grupo2
                'secuencia_servicio',   // cruza con grupo2 solo el 55 %
                'unidad_cod',           // se guarda el nombre (unidad)
                'via_cod',              // se guarda el nombre (via)
                'urgente',              // sin campo
            ]);
        });

        Schema::table('servintec_episodios', function (Blueprint $t) {
            $t->dropColumn([
                'tipo_episodio',     // venia de grupo1.tipo, que se va
                'servicio_egreso',   // venia de grupo2.segreso, que se va
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('servintec_grupo1', function (Blueprint $t) {
            $t->string('zona', 15)->nullable()->after('municipio_nombre');
            $t->string('tipo_episodio', 10)->nullable()->after('episodio');
            $t->string('tipo_pagador', 20)->nullable()->after('eapb');
        });

        Schema::table('servintec_grupo2', function (Blueprint $t) {
            $t->string('historia', 30)->nullable()->after('secuencia');
            $t->string('servicio_cod', 15)->nullable()->after('historia');
            $t->string('ubicacion_actual_cod', 15)->nullable();
            $t->string('servicio_egreso_episodio', 150)->nullable();
            $t->index('historia');
        });

        Schema::table('servintec_cie10', function (Blueprint $t) {
            $t->string('historia', 30)->nullable()->after('sec_dx');
            $t->string('estado', 5)->nullable()->after('nombre');
            $t->boolean('dx_egreso')->default(false);
        });

        Schema::table('servintec_medicamentos', function (Blueprint $t) {
            $t->string('historia', 30)->nullable()->after('episodio');
            $t->string('sala', 150)->nullable()->after('historia');
            $t->unsignedSmallInteger('secuencia_servicio')->nullable();
            $t->string('unidad_cod', 15)->nullable();
            $t->string('via_cod', 15)->nullable();
            $t->string('urgente', 5)->nullable();
        });

        Schema::table('servintec_episodios', function (Blueprint $t) {
            $t->string('tipo_episodio', 10)->nullable()->after('historia');
            $t->string('servicio_egreso', 150)->nullable();
        });
    }
};
