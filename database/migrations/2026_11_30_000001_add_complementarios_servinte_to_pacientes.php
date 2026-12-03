<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El maestro de pacientes pasa a guardar los datos complementarios que
 * entrega SERVINTE, para que sirva de proveedor a todos los registros del
 * paciente (los que ya existen y los que lleguen despues de Epicenter).
 *
 * POR QUE EN PACIENTES Y NO SOLO EN SEGUIMIENTO_MICROBIOLOGICO
 * Hasta ahora asegurador y municipio solo vivian en cada muestra. Un paciente
 * que esta en el extracto de SERVINTE pero que todavia no tiene muestra no
 * tenia donde guardarlos, y cuando su primera muestra llegaba desde Epicenter
 * entraba con esos campos vacios. Guardandolos en el maestro, la muestra nueva
 * los hereda al importarse (ver SeguimientoMicrobiologicoController).
 *
 * departamento y municipio se guardan con los nombres de DIVIPOLA (los mismos
 * del selector de Procedencia del formulario), no con los de SERVINTE, que
 * vienen sin tildes y con sufijos ("TULUA", "PAEZ CAUCA"): con esos el
 * selector no los reconoce.
 *
 * origen dice de donde salio el paciente la primera vez: 'servinte' si lo creo
 * el extracto; nulo si llego por microbiologia (Epicenter) como siempre. Sirve
 * para distinguir los pacientes que todavia no tienen ninguna muestra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pacientes', function (Blueprint $t) {
            $t->string('asegurador', 255)->nullable()->after('tipo_identificacion');
            $t->string('departamento', 150)->nullable()->after('asegurador');
            $t->string('municipio', 150)->nullable()->after('departamento');
            $t->string('origen', 20)->nullable()->after('municipio')
              ->comment("servinte = lo creo el extracto de SERVINTE; nulo = llego por microbiologia");
            $t->date('servinte_corte')->nullable()->after('origen')
              ->comment('Fecha de corte del extracto de SERVINTE que aporto asegurador y procedencia');

            $t->index('origen');
        });
    }

    public function down(): void
    {
        Schema::table('pacientes', function (Blueprint $t) {
            $t->dropIndex(['origen']);
            $t->dropColumn(['asegurador', 'departamento', 'municipio', 'origen', 'servinte_corte']);
        });
    }
};
