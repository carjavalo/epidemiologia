<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Support\Estandarizador;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Esquema real y archivos de prueba de las dos bases. Todos los pacientes son
 * inventados.
 */
trait ConDosBases
{
    /** Migraciones que solo entiende MySQL; ninguna crea tablas ni columnas. */
    private static array $soloMysql = [
        '2025_08_19_141710_remove_unico_from_plantillas_observaciones_table.php',
        '2026_07_10_000001_relajar_enums_intervencion.php',
        '2026_07_10_000001_update_adherencia_proa_enum.php',
    ];

    protected function prepararBases(): void
    {
        $rutas = collect(glob(database_path('migrations/*.php')))->map(fn ($r) => basename($r))
            ->reject(fn ($m) => in_array($m, self::$soloMysql, true))
            ->map(fn ($m) => "database/migrations/{$m}")->values()->all();

        $this->artisan('migrate', ['--path' => $rutas])->assertSuccessful();
        Estandarizador::olvidarCache();

        $this->actingAs(User::find(DB::table('users')->insertGetId([
            'name' => 'Prueba', 'email' => uniqid() . '@example.test', 'password' => 'x',
            'rol' => User::ROL_ADMIN, 'created_at' => now(), 'updated_at' => now(),
        ])));
    }

    /** Una línea del TXT de antibióticos. */
    protected function orden(array $c = []): string
    {
        $c += [
            'cod' => 'J01X', 'sala' => 'SALA PRUEBA A', 'cama' => 'A1', 'ingreso' => '2025-08-01 10:00:00',
            'eps' => 'EPS PRUEBA', 'historia' => '9000001', 'tipo' => 'CC', 'doc' => '1000001',
            'nombre' => 'ANA', 'ap1' => 'PRUEBA', 'ap2' => 'UNO', 'sexo' => 'F', 'nac' => '1980-01-01',
            'cie' => 'A419', 'dx' => 'SEPSIS', 'med' => 'MEROPENEM 1 G POLVO PARA INYECCION',
            'ins' => '1 GRAMOS, ENDOVENOSA, Cada 8 horas, por 24 HORAS', 'fecha' => '2025-08-03 08:00:00',
        ];

        return implode('|', [
            $c['cod'], 'S1', $c['sala'], $c['cama'], $c['ingreso'], 'E1', $c['eps'], $c['historia'], $c['tipo'],
            $c['doc'], $c['nombre'], $c['ap1'], $c['ap2'], $c['sexo'], $c['nac'], $c['cie'], $c['dx'],
            $c['med'], $c['ins'], $c['fecha'], '',
        ]);
    }

    protected function proa(array ...$ordenes): UploadedFile
    {
        $texto = implode("\r\n", array_map(fn ($o) => $this->orden($o), $ordenes ?: [[]])) . "\r\n";

        return UploadedFile::fake()->createWithContent('antibiotico-prueba.txt', mb_convert_encoding($texto, 'Windows-1252', 'UTF-8'));
    }

    protected function micro(array ...$muestras): UploadedFile
    {
        $filas = [implode("\t", ['INFORMACION DEL PACIENTE', 'ID DEL PACIENTE DOCUMENTO', 'FECHA NACIMIENTO', 'SEXO',
            'CODIGO PACIENTE HC', 'TIPO Y ZONA MUESTRA', 'N DE ACCESO REPORTE', 'ID CLIENTE MUESTRA SEDE', 'SERVICIO',
            'FECHA TOMA MUESTRA', 'ORGANISMO MICROORGANISMO', 'FARMACOS SENSIBLES', 'FARMACOS INTERMEDIOS',
            'FARMACOS RESISTENTES', 'MARCADORES'])];

        foreach ($muestras ?: [[]] as $m) {
            $m += ['nombre' => 'ANA PRUEBA UNO', 'doc' => '1000001', 'reporte' => 'R1', 'servicio' => 'SALA PRUEBA A',
                'fecha' => '02/08/2025', 'germen' => 'Escherichia coli'];
            $filas[] = implode("\t", [$m['nombre'], $m['doc'], '01/01/1980', 'Femenino', '555001', 'Sangre', $m['reporte'],
                'HOSPITAL UNIVERSITARIO DEL VALLE', $m['servicio'], $m['fecha'], $m['germen'], 'Amikacina', '', 'Ampicilina', '']);
        }

        return UploadedFile::fake()->createWithContent('laboratorio.txt', implode("\n", $filas));
    }

    /** @param  UploadedFile|UploadedFile[]|null  $proa */
    protected function importar(?UploadedFile $micro = null, UploadedFile|array|null $proa = null): TestResponse
    {
        return $this->from(route('procedimientos.index'))->post(route('seguimiento.importar.procesar'),
            array_filter(['archivo_epidemiologia' => $micro, 'archivo_proa' => $proa]));
    }

    /** Todo lo que se ve de las dos bases, sin ids ni horas de guardado. */
    protected function foto(): array
    {
        $sin = ['id', 'id_procedi', 'paciente_id', 'caso_id', 'origen', 'created_at', 'updated_at'];

        return collect(['pacientes' => 'identificador_unico', 'seguimiento_microbiologico' => 'n_reporte', 'deta_procedimientos' => 'huella'])
            ->map(fn ($orden, $tabla) => DB::table($tabla)->orderBy($orden)->get()
                ->map(fn ($f) => array_diff_key((array) $f, array_flip($sin)))->all())->all();
    }

    protected function vaciarTodo(): void
    {
        foreach (['intervenciones_proa', 'seguimiento_microbiologico', 'casos_microorganismo', 'deta_procedimientos',
            'encabezados_procedimientos', 'pacientes', 'notificaciones'] as $t) {
            DB::table($t)->delete();
        }
    }
}
