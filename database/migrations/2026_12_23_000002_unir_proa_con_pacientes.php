<?php

use App\Models\Procedimiento;
use App\Support\Estandarizador;
use App\Support\MaestroPacientes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las órdenes de PROA quedan unidas a su paciente por llave (paciente_id) y no
 * buscando el documento o la historia cada vez. Así un paciente puede existir
 * solo con PROA, solo con microbiología o con las dos.
 *
 * También prepara la tabla para el TXT de antibióticos: el código del
 * medicamento, la huella con la que se reconoce una orden repetida y el
 * servicio del catálogo (`Nom_Sala` conserva la sala tal como llegó). Y agrega
 * a cada muestra la nota de lo que le puso el cruce (ver App\Support\CruceFechas).
 *
 * No crea ni borra pacientes ni órdenes. Se puede volver a correr si algo la
 * interrumpe.
 */
return new class extends Migration
{
    private const TABLA = 'deta_procedimientos';

    public function up(): void
    {
        $this->asegurarInnoDb();

        $this->columna(self::TABLA, 'paciente_id', fn (Blueprint $t) => $t->unsignedBigInteger('paciente_id')->nullable()->after('id_procedi'));
        $this->columna(self::TABLA, 'Cod_Medicamento', fn (Blueprint $t) => $t->string('Cod_Medicamento', 20)->nullable()->after('Cod_Episodio'));
        $this->columna(self::TABLA, 'huella', fn (Blueprint $t) => $t->char('huella', 40)->nullable()
            ->comment('Identifica la orden del TXT de antibioticos para no guardarla dos veces'));
        $this->columna('pacientes', 'proa_corte', fn (Blueprint $t) => $t->date('proa_corte')->nullable()->after('servinte_corte')
            ->comment('Fecha de la ultima orden de PROA que actualizo el asegurador'));
        $this->columna('seguimiento_microbiologico', 'cruce_datos', fn (Blueprint $t) => $t->json('cruce_datos')->nullable()
            ->comment('Lo que puso el cruce con PROA y puede corregir'));

        // Recibe el nombre del catálogo de servicios, que admite 150.
        Schema::table(self::TABLA, fn (Blueprint $t) => $t->string('Servicio', 150)->nullable()->change());

        $this->indice(['Num_Ident']);
        $this->indice(['paciente_id', 'Fec_Sumistro']);
        $this->indice(['Servicio', 'paciente_id']);
        $this->indice(['huella'], unico: true);

        // Unir lo que ya estaba cargado, antes de poner la llave.
        MaestroPacientes::vincularDosis();
        $this->llenarServicio();
        $this->nombresDeAntibioticos();

        $tieneLlave = collect(Schema::getForeignKeys(self::TABLA))->contains(fn ($l) => $l['columns'] === ['paciente_id']);
        if (! $tieneLlave) {
            Schema::table(self::TABLA, function (Blueprint $t) {
                $t->foreign('paciente_id')->references('id')->on('pacientes')->nullOnDelete();
            });
        }
    }

    /**
     * Solo quita la unión con el paciente, que up() vuelve a calcular. Las demás
     * columnas se dejan (el código anterior las ignora) porque lo que guardan no
     * se puede reconstruir: sin la huella, volver a subir un archivo duplicaría
     * todas sus órdenes.
     */
    public function down(): void
    {
        Schema::table(self::TABLA, function (Blueprint $t) {
            $t->dropForeign(['paciente_id']);
        });
        Schema::table(self::TABLA, function (Blueprint $t) {
            $t->dropIndex(['paciente_id', 'Fec_Sumistro']);
            $t->dropIndex(['Servicio', 'paciente_id']);
        });
        Schema::table(self::TABLA, function (Blueprint $t) {
            $t->dropColumn('paciente_id');
        });
    }

    /** MyISAM (el motor por defecto del servidor) no admite llaves foráneas. */
    private function asegurarInnoDb(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (['pacientes', self::TABLA] as $tabla) {
            $motor = DB::table('information_schema.tables')
                ->where('table_schema', DB::connection()->getDatabaseName())
                ->where('table_name', $tabla)
                ->value('engine');

            if ($motor !== null && strcasecmp($motor, 'InnoDB') !== 0) {
                DB::statement("ALTER TABLE `{$tabla}` ENGINE=InnoDB");
            }
        }
    }

    private function columna(string $tabla, string $columna, \Closure $crear): void
    {
        if (Schema::hasTable($tabla) && ! Schema::hasColumn($tabla, $columna)) {
            Schema::table($tabla, $crear);
        }
    }

    private function indice(array $columnas, bool $unico = false): void
    {
        if (! Schema::hasIndex(self::TABLA, $columnas)) {
            Schema::table(self::TABLA, fn (Blueprint $t) => $unico ? $t->unique($columnas) : $t->index($columnas));
        }
    }

    /** `Servicio` venía vacío o como copia de la sala: pasa al nombre del catálogo. */
    private function llenarServicio(): void
    {
        $salas = DB::table(self::TABLA)->whereNotNull('Nom_Sala')->where('Nom_Sala', '<>', '')
            ->distinct()->pluck('Nom_Sala');

        foreach ($salas as $sala) {
            DB::table(self::TABLA)->where('Nom_Sala', $sala)
                ->update(['Servicio' => mb_substr((string) Estandarizador::aplicar(Estandarizador::SERVICIO, $sala), 0, 150)]);
        }
    }

    /**
     * El nombre del antibiótico sale de su presentación, y algunas combinaciones
     * quedaban escritas de otra forma («TRIMETOPRIN + SULFAMETOXAZOL»). Con dos
     * nombres, las órdenes nuevas abrirían otro tratamiento al lado del que ya
     * estaba. No se toca un nombre que quedaría más largo: es texto que no es de
     * un medicamento.
     */
    private function nombresDeAntibioticos(): void
    {
        foreach ([self::TABLA => ['Antimicrobiano', 'Presentacion'], 'seguimiento_microbiologico' => ['antimicrobiano', 'presentacion']] as $tabla => [$nombre, $presentacion]) {
            if (! Schema::hasColumns($tabla, [$nombre, $presentacion])) {
                continue;
            }

            $filas = DB::table($tabla)->whereNotNull($nombre)->whereNotNull($presentacion)
                ->when($tabla === self::TABLA, fn ($q) => $q->where('es_antimicrobiano', true))
                ->distinct()->get([$nombre, $presentacion]);

            foreach ($filas as $fila) {
                $nuevo = Procedimiento::extractNombreMedicamento($fila->{$presentacion});
                if (filled($nuevo) && $nuevo !== $fila->{$nombre} && mb_strlen($nuevo) <= mb_strlen($fila->{$nombre})) {
                    DB::table($tabla)->where($nombre, $fila->{$nombre})->where($presentacion, $fila->{$presentacion})->update([$nombre => $nuevo]);
                }
            }
        }
    }
};
