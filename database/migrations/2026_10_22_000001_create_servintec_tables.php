<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tablas espejo del extracto crudo de SERVINTE (Servinte Clinical Suite).
 *
 * Son una copia fiel pero recortada del Excel que entrega Gestion de la
 * Informacion: solo las columnas que el aplicativo realmente usa. No se
 * mezclan con las tablas de epidemiologia; viven aparte con el prefijo
 * servintec_ para que un cargue nuevo nunca pueda danar los registros
 * que digita el equipo.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Bitacora: un registro por archivo cargado. Permite saber a que
        // fecha esta cortada la informacion ("servicio actual al 16/10/2026").
        Schema::create('servintec_cargas', function (Blueprint $tabla) {
            $tabla->id();
            $tabla->string('archivo');                       // datos1001-1016.xlsx
            $tabla->text('ruta')->nullable();
            $tabla->string('huella', 40)->nullable();        // sha1 del archivo
            $tabla->date('corte_desde')->nullable();
            $tabla->date('corte_hasta')->nullable();         // fecha de corte del extracto
            $tabla->json('filas')->nullable();               // conteo por hoja
            $tabla->string('estado', 20)->default('procesando'); // procesando|completada|fallida
            $tabla->text('mensaje')->nullable();
            $tabla->timestamps();

            $tabla->index('huella');
            $tabla->index('estado');
        });

        // Grupo1: un episodio (atencion) por fila. Es la tabla maestra:
        // de aqui salen la historia clinica y el documento del paciente.
        Schema::create('servintec_grupo1', function (Blueprint $tabla) {
            $tabla->id();
            $tabla->foreignId('carga_id')->constrained('servintec_cargas')->cascadeOnDelete();
            $tabla->string('episodio', 20);
            $tabla->string('tipo_episodio', 10)->nullable();     // CEXT URGE HOSP HISC EEXT
            $tabla->string('tipo_documento', 10)->nullable();
            $tabla->string('numero_documento', 30)->nullable();
            $tabla->string('documento_norm', 30)->nullable();    // llave real del cruce
            $tabla->string('historia', 30)->nullable();
            $tabla->string('sexo', 5)->nullable();
            $tabla->date('fecha_nacimiento')->nullable();
            $tabla->string('municipio_cod', 15)->nullable();
            $tabla->string('municipio_nombre', 120)->nullable();
            $tabla->string('zona', 15)->nullable();
            $tabla->string('eapb', 150)->nullable();
            $tabla->string('tipo_pagador', 20)->nullable();
            $tabla->timestamps();

            $tabla->unique('episodio');
            $tabla->index('documento_norm');
            $tabla->index('historia');
            $tabla->index('numero_documento');
        });

        // Grupo2: un movimiento (estancia en un servicio) por fila.
        // De aqui salen "servicio de ingreso", "servicio actual" y la ruta.
        Schema::create('servintec_grupo2', function (Blueprint $tabla) {
            $tabla->id();
            $tabla->foreignId('carga_id')->constrained('servintec_cargas')->cascadeOnDelete();
            $tabla->string('episodio', 20);
            $tabla->unsignedSmallInteger('secuencia');
            $tabla->string('historia', 30)->nullable();
            $tabla->string('servicio_cod', 15)->nullable();
            $tabla->string('servicio_nombre', 150)->nullable();
            $tabla->dateTime('fecha_entrada')->nullable();
            $tabla->dateTime('fecha_salida')->nullable();        // nulo = sigue en el servicio
            $tabla->date('fecha_egreso_episodio')->nullable();   // nulo = episodio abierto
            $tabla->string('servicio_ingreso_episodio', 150)->nullable();
            $tabla->string('servicio_egreso_episodio', 150)->nullable();
            $tabla->string('ubicacion_actual_cod', 15)->nullable();
            $tabla->timestamps();

            $tabla->unique(['episodio', 'secuencia']);
            $tabla->index('historia');
            $tabla->index('fecha_entrada');
        });

        // CIe10: diagnosticos por episodio.
        Schema::create('servintec_cie10', function (Blueprint $tabla) {
            $tabla->id();
            $tabla->foreignId('carga_id')->constrained('servintec_cargas')->cascadeOnDelete();
            $tabla->string('episodio', 20);
            $tabla->unsignedSmallInteger('sec_dx');
            $tabla->string('historia', 30)->nullable();
            $tabla->string('cie10', 10)->nullable();
            $tabla->string('nombre', 255)->nullable();
            $tabla->string('estado', 5)->nullable();             // C E R D
            $tabla->boolean('dx_principal')->default(false);
            $tabla->boolean('dx_ingreso')->default(false);
            $tabla->boolean('dx_egreso')->default(false);
            $tabla->dateTime('fecha_dx')->nullable();
            $tabla->timestamps();

            $tabla->unique(['episodio', 'sec_dx']);
            $tabla->index('cie10');
        });

        // MedicaInsumos: ordenes de medicamentos e insumos. De aqui salen
        // los antibioticos para PROA. No tiene llave natural por fila.
        Schema::create('servintec_medicamentos', function (Blueprint $tabla) {
            $tabla->id();
            $tabla->foreignId('carga_id')->constrained('servintec_cargas')->cascadeOnDelete();
            $tabla->string('episodio', 20);
            $tabla->string('historia', 30)->nullable();
            $tabla->string('sala', 150)->nullable();   // viene con nombre, no codigo
            $tabla->unsignedSmallInteger('secuencia_servicio')->nullable();
            $tabla->string('codigo_item', 30)->nullable();
            $tabla->string('nombre_item', 255)->nullable();
            $tabla->string('dosis', 50)->nullable();
            $tabla->string('unidad_cod', 15)->nullable();
            $tabla->string('unidad', 80)->nullable();
            $tabla->string('frecuencia', 30)->nullable();
            $tabla->string('duracion', 30)->nullable();
            $tabla->string('via_cod', 15)->nullable();
            $tabla->string('via', 80)->nullable();
            $tabla->string('urgente', 5)->nullable();
            $tabla->dateTime('fecha_orden')->nullable();
            // Esta hoja no tiene llave natural por fila. La huella es el
            // hash de los datos de la orden mas el numero de repeticion
            // dentro del mismo archivo: asi se conservan las ordenes
            // legitimamente repetidas y volver a cargar el mismo archivo
            // no duplica nada.
            $tabla->string('huella_fila', 40);
            $tabla->timestamps();

            $tabla->unique('huella_fila');
            $tabla->index('episodio');
            $tabla->index('codigo_item');
            $tabla->index('fecha_orden');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servintec_medicamentos');
        Schema::dropIfExists('servintec_cie10');
        Schema::dropIfExists('servintec_grupo2');
        Schema::dropIfExists('servintec_grupo1');
        Schema::dropIfExists('servintec_cargas');
    }
};
