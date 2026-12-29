<?php

namespace App\Support;

use App\Models\EncabezadoProcedimiento;
use App\Models\Procedimiento;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Guarda el TXT de antibióticos (ver ArchivoProaTxt) como órdenes de PROA y
 * crea o completa a sus pacientes. No necesita que haya microbiología cargada.
 *
 * Una orden que ya estaba se reconoce por su huella y no se guarda otra vez,
 * así que se puede repetir el archivo, o subir uno que se cruce con otro.
 */
class ImportadorProaTxt
{
    /** Veces que se repite una importación si choca con otra escritura. */
    public const INTENTOS = 3;

    /** Vías del archivo que en el formulario de PROA tienen otro nombre. */
    private const VIAS = ['ENDOVENOSA' => 'Venoso', 'INTRAVENOSA' => 'Venoso', 'ORAL' => 'Oral'];

    /**
     * @param  bool  $esUnoDeVarios  para que cada advertencia diga de qué archivo es
     * @return array{archivo: string, lineas: int, procesados: int, repetidas: int, unidas: int, omitidas: int,
     *               pacientes: int[], pacientesCreados: int, nuevas: int[],
     *               desde: ?string, hasta: ?string, avisos: string[]}
     */
    public static function importar(string $contenido, string $archivo, bool $esUnoDeVarios = false): array
    {
        $leido = ArchivoProaTxt::leer($contenido);

        return DB::transaction(function () use ($leido, $archivo, $esUnoDeVarios) {
            $maestro = new MaestroPacientes();
            $guardadas = self::yaGuardadas(array_column($leido['dosis'], 'huella'));
            $fechas = array_column($leido['dosis'], 'fecha');
            $lote = null;
            $r = [
                'archivo'    => $archivo,
                'lineas'     => $leido['lineas'],
                'procesados' => 0,
                'repetidas'  => 0,
                'unidas'     => $leido['unidas'],
                'omitidas'   => $leido['omitidas'],
                'pacientes'  => [],
                'nuevas'     => [],
                'desde'      => $fechas ? min($fechas) : null,
                'hasta'      => $fechas ? max($fechas) : null,
                'avisos'     => $leido['avisos'],
            ];

            foreach ($leido['dosis'] as $dosis) {
                try {
                    // Va antes de mirar si la orden es repetida: el paciente pudo
                    // borrarse y al volver a subir el archivo debe quedar otra vez.
                    $paciente = $maestro->desdeProa($dosis);
                    $r['pacientes'][$paciente->id] = $paciente->id;

                    if (isset($guardadas[$dosis['huella']])) {
                        $r['repetidas']++;
                        continue;
                    }

                    $lote ??= EncabezadoProcedimiento::create([
                        'fecha_procedimiento' => now(),
                        'Nom_procedimiento'   => mb_substr('PROA ' . self::periodo($r['desde'], $r['hasta']) . " ({$archivo})", 0, 255),
                    ]);
                    $r['nuevas'][] = Procedimiento::create(self::fila($dosis, $lote->id_procedimiento, $paciente->id))->id;
                    $r['procesados']++;

                    if ($dosis['sala'] === null) {
                        $r['avisos'][] = "Línea {$dosis['linea']} (ID {$dosis['documento']}): no trae la sala. La orden se guardó, "
                            . 'pero no se puede mostrar en ningún servicio.';
                    }
                } catch (\Throwable $e) {
                    if (self::esBloqueo($e)) {
                        throw $e;
                    }
                    // Una línea mala no debe tumbar las demás.
                    Log::warning("PROA línea {$dosis['linea']} omitida: " . $e->getMessage());
                    $r['omitidas']++;
                    $r['avisos'][] = "Línea {$dosis['linea']} (ID {$dosis['documento']}): la base no aceptó uno de sus datos y no se guardó.";
                }
            }

            $r['pacientes'] = array_values($r['pacientes']);
            $r['pacientesCreados'] = $maestro->creados();
            if ($esUnoDeVarios) {
                $r['avisos'] = array_map(fn ($a) => "{$archivo} · {$a}", $r['avisos']);
            }
            $r['avisos'] = array_merge($r['avisos'], $maestro->avisos());

            return $r;
        }, self::INTENTOS);
    }

    /**
     * Lo que dejaron varios archivos, como si fuera uno. Un paciente hospitalizado
     * viene en el archivo de cada día: él y sus advertencias se cuentan una vez.
     *
     * @param  array<int, array<string, mixed>>  $resultados  de importar()
     * @return array<string, mixed>|null  lo mismo que importar(), con el detalle de cada uno en `archivos`
     */
    public static function sumar(array $resultados): ?array
    {
        if ($resultados === []) {
            return null;
        }

        $total = [];
        foreach (['lineas', 'procesados', 'repetidas', 'unidas', 'omitidas', 'pacientesCreados'] as $cuenta) {
            $total[$cuenta] = array_sum(array_column($resultados, $cuenta));
        }
        foreach (['pacientes', 'nuevas', 'avisos'] as $lista) {
            $total[$lista] = array_values(array_unique(array_merge(...array_column($resultados, $lista))));
        }
        $fechas = array_filter([...array_column($resultados, 'desde'), ...array_column($resultados, 'hasta')]);
        $detalle = array_flip(['archivo', 'desde', 'hasta', 'procesados', 'repetidas', 'omitidas']);

        return $total + [
            'desde'    => $fechas ? min($fechas) : null,
            'hasta'    => $fechas ? max($fechas) : null,
            'archivos' => array_map(fn ($r) => array_intersect_key($r, $detalle), $resultados),
        ];
    }

    /**
     * ¿El error es de dos procesos escribiendo a la vez? La base ya deshizo la
     * transacción completa, así que no se puede seguir con la línea siguiente:
     * hay que dejar que se repita desde el principio.
     */
    public static function esBloqueo(\Throwable $e): bool
    {
        return $e instanceof QueryException && in_array($e->errorInfo[1] ?? null, [1205, 1213], true);
    }

    public static function periodo(?string $desde, ?string $hasta): string
    {
        if ($desde === null) {
            return '';
        }

        $f = fn (string $fecha) => Carbon::parse($fecha)->format('d/m/Y');

        return $desde === $hasta ? 'del ' . $f($desde) : 'del ' . $f($desde) . ' al ' . $f($hasta);
    }

    /** @return array<string, true> */
    private static function yaGuardadas(array $huellas): array
    {
        $guardadas = [];

        foreach (array_chunk($huellas, 1000) as $grupo) {
            $guardadas += array_fill_keys(
                DB::table('deta_procedimientos')->whereIn('huella', $grupo)->pluck('huella')->all(), true
            );
        }

        return $guardadas;
    }

    /** @return array<string, mixed> columnas de deta_procedimientos */
    private static function fila(array $d, int $lote, int $pacienteId): array
    {
        return Procedimiento::recortarACapacidad([
            'id_procedi'        => $lote,
            'paciente_id'       => $pacienteId,
            'huella'            => $d['huella'],
            'Cod_Medicamento'   => $d['cod_medicamento'],
            'Cod_Sala'          => $d['cod_sala'],
            // La sala queda como llegó y el servicio, con el nombre del catálogo.
            'Nom_Sala'          => $d['sala'],
            'Servicio'          => Estandarizador::aplicar(Estandarizador::SERVICIO, $d['sala']),
            'Num_Cama'          => $d['cama'],
            'F_Ingreso'         => $d['ingreso'],
            'Cod_Eps'           => $d['cod_eps'],
            'Nom_Eps'           => $d['eps'],
            // La columna es numérica; una historia con letras queda solo en el paciente.
            'Hist_Clinica'      => self::entero($d['historia']),
            'Tipo_Ident'        => $d['tipo_documento'],
            'Num_Ident'         => $d['documento'],
            'Edad'              => $d['edad'],
            'Sexo'              => $d['sexo'],
            // Pese al nombre, esta columna siempre ha guardado el del paciente.
            'Medico_Trata'      => $d['nombre'],
            'Cod_Diag'          => $codigos = self::codigos($d['diagnosticos']),
            'CIE10'             => $codigos,
            'Diagnostico'       => implode(' / ', array_unique(array_filter(array_column($d['diagnosticos'], 'nombre')))) ?: null,
            'Antimicrobiano'    => $d['antimicrobiano'],
            'es_antimicrobiano' => true,
            'Presentacion'      => $d['medicamento'],
            'Cantidad'          => $d['cantidad'],
            'Via_Aplicacion'    => self::via($d['via']),
            'Tiem_Horas'        => $d['frecuencia'],
            'Dias_Antibioticos' => $d['duracion'],
            'Fec_Sumistro'      => $d['fecha'],
            'Ho_Sumisnistro'    => $d['hora'],
        ]);
    }

    private static function entero(?string $valor): ?int
    {
        return $valor !== null && ctype_digit($valor) && (int) $valor <= 2147483647 ? (int) $valor : null;
    }

    private static function via(?string $via): ?string
    {
        return $via === null ? null : (self::VIAS[mb_strtoupper($via)] ?? mb_convert_case($via, MB_CASE_TITLE));
    }

    /** Códigos CIE-10 completos que caben en la columna (10 caracteres). */
    private static function codigos(array $diagnosticos): ?string
    {
        $texto = '';

        foreach (array_unique(array_filter(array_column($diagnosticos, 'cie10'))) as $codigo) {
            $junto = $texto === '' ? $codigo : "{$texto}, {$codigo}";
            if (strlen($junto) > 10) {
                break;
            }
            $texto = $junto;
        }

        return $texto ?: null;
    }
}
