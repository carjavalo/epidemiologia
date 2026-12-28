<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pacientes', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 255)->nullable();
            $table->string('id_historia', 50)->nullable();
            $table->date('fecha_nacimiento')->nullable();
            $table->char('sexo', 1)->nullable();
            $table->string('identificador_unico', 100)->nullable();
            $table->string('tipo_identificacion', 20)->nullable();
            $table->timestamps();

            $table->unique('identificador_unico');
            $table->index('id_historia');
            $table->index('nombre');
        });

        // La llave que la migración anterior no pudo poner en una base nueva.
        if (Schema::getConnection()->getDriverName() !== 'sqlite'
            && Schema::hasTable('seguimiento_microbiologico') && ! $this->tieneLlave()) {
            Schema::table('seguimiento_microbiologico', function (Blueprint $table) {
                $table->foreign('paciente_id')->references('id')->on('pacientes')->nullOnDelete();
            });
        }
    }

    private function tieneLlave(): bool
    {
        return collect(Schema::getForeignKeys('seguimiento_microbiologico'))
            ->contains(fn ($llave) => $llave['columns'] === ['paciente_id']);
    }

    public function down(): void
    {
        Schema::dropIfExists('pacientes');
    }
};
