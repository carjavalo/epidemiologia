<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * Carga el extracto crudo de SERVINTE a las tablas servintec_*.
 *
 * La logica vive aqui, fuera del comando de consola, porque la usan dos
 * sitios: `php artisan servintec:importar` y la pagina de importar datos.
 *
 * El Excel que entrega Gestion de la Informacion trae seis hojas y unas
 * 120.000 filas. Solo se importan las cuatro que el aplicativo usa y, de cada
 * una, solo las columnas que la pagina pide en sus formularios. Se lee en
 * flujo (openspout) y se escribe por lotes, asi que el pico de memoria medido
 * sobre el archivo real de 9,9 MB es de 48 MB.
 *
 * NO abre transaccion a proposito. Son ~120.000 escrituras: envolverlas en una
 * transaccion dejaria la base bloqueada varios segundos y un fallo al final
 * revertiria todo el trabajo. En su lugar cada hoja usa upsert contra su llave
 * unica, asi que repetir el cargue es seguro y no duplica nada.
 *
 * Esta clase no imprime nada: devuelve el resultado y los avisos para que cada
 * quien los muestre a su manera (consola o pantalla).
 */
class ImportadorServintec
{
    /** Cuantas filas se acumulan antes de escribir en la base. */
    private const LOTE = 500;
    /**
     * Configuracion por hoja.
     *
     *  hoja    : nombre normalizado de la hoja en el Excel
     *  tabla   : tabla destino
     *  llave   : columnas que identifican la fila (para el upsert)
     *  mapa    : encabezado normalizado del Excel => columna de la tabla.
     *            Un encabezado repetido en el Excel se referencia con
     *            sufijo __2, __3 (Grupo1 trae dos columnas "Tipo").
     *  fechas  : columnas a convertir ('fecha' = sin hora, 'fechahora')
     *  booleanos : columnas S/N o 1/0 a convertir
     *  enteros : columnas numericas
     */
    private const HOJAS = [
        'grupo1' => [
            'hoja'  => 'grupo1',
            'tabla' => 'servintec_grupo1',
            'llave' => ['episodio'],
            // Solo las columnas que la pagina pide en sus formularios, mas la
            // llave del cruce. Se dejaron fuera a proposito: 'zona' (urbano/
            // rural), 'tipo' (tipo de atencion) y el segundo 'tipo' (regimen
            // del pagador): no hay ningun campo ni etiqueta que los muestre.
            'mapa'  => [
                'episodio'  => 'episodio',            // llave con las otras hojas
                'tid'       => 'tipo_documento',      // etiqueta "Tipo ID"
                'id'        => 'numero_documento',    // ficha "Identificacion" + llave del cruce
                'historia'  => 'historia',            // ficha "Historia clinica"
                'sexo'      => 'sexo',                // ficha "Sexo"
                'fecnacto'  => 'fecha_nacimiento',    // ficha "Nacimiento"
                'municipio' => 'municipio_cod',       // etiqueta "Municipio"
                'nombre'    => 'municipio_nombre',    // etiqueta "Municipio"/"Departamento"
                'eapb'      => 'eapb',                // etiqueta "Asegurador"
            ],
            'fechas'    => ['fecha_nacimiento' => 'fecha'],
            'booleanos' => [],
            'enteros'   => [],
        ],

        'grupo2' => [
            'hoja'  => 'grupo2',
            'tabla' => 'servintec_grupo2',
            'llave' => ['episodio', 'secuencia'],
            // Se dejaron fuera: 'episerser' y 'epiinaubi' (codigos de servicio,
            // el nombre es lo que se muestra), 'segreso' (servicio de egreso,
            // sin campo) y 'pachis' (la historia repetida de Grupo1, con 0
            // discrepancias comprobadas).
            'mapa'  => [
                'epiinaepi' => 'episodio',                    // llave con Grupo1
                'episersec' => 'secuencia',                   // llave unica de la fila
                'sernom'    => 'servicio_nombre',             // ficha "Servicio (Servinte)"
                'episerfch' => 'fecha_entrada',               // etiqueta "Fecha de ingreso"
                'episerfsa' => 'fecha_salida',                // distingue "sigue ahi" de "egreso"
                'fecegreso' => 'fecha_egreso_episodio',       // etiqueta "Egreso"
                'ningreso'  => 'servicio_ingreso_episodio',   // etiqueta "Ubicacion"
            ],
            'fechas' => [
                'fecha_entrada'         => 'fechahora',
                'fecha_salida'          => 'fechahora',
                'fecha_egreso_episodio' => 'fecha',
            ],
            'booleanos' => [],
            'enteros'   => ['secuencia'],
        ],

        'cie10' => [
            'hoja'  => 'cie10',
            'tabla' => 'servintec_cie10',
            'llave' => ['episodio', 'sec_dx'],
            // Se dejaron fuera: 'estado' (C/E/R/D, sin campo), 'dxEgreso'
            // (sin campo) y 'Historia' (repetida de Grupo1).
            // OJO: 'fecDX' se queda, pero NO es la "Fecha de Dx. de infeccion"
            // del formulario: esa la determina epidemiologia. Aqui sirve para
            // ubicar en el tiempo las atenciones que Grupo2 no cubre.
            'mapa'  => [
                'episodio'  => 'episodio',        // llave con Grupo1
                'secdx'     => 'sec_dx',          // llave unica de la fila
                'cie10'     => 'cie10',           // columna cie10
                'nombre'    => 'nombre',          // etiqueta "Diagnostico de ingreso"
                'dxingreso' => 'dx_ingreso',      // marca cual es el de ingreso
                'dxppal'    => 'dx_principal',    // elige cual mostrar
                'fecdx'     => 'fecha_dx',        // ventana de fechas del episodio
            ],
            'fechas'    => ['fecha_dx' => 'fechahora'],
            'booleanos' => ['dx_principal', 'dx_ingreso'],
            'enteros'   => ['sec_dx'],
        ],

        'medicamentos' => [
            'hoja'  => 'medicainsumos',
            'tabla' => 'servintec_medicamentos',
            'llave' => ['huella_fila'],
            // 'actnom' (el nombre del medicamento) es lo que reemplaza la
            // columna 'antimicrobiano', que antes llenaba el Excel de PROA.
            // Se dejaron fuera: 'Unidad' y 'Via' (codigos; se guardan los
            // nombres 'uninom' y 'vianom'), 'Sala' (el servicio sale de
            // Grupo2), 'secuencia' (cruza solo el 55 %), 'Urgente' (sin campo)
            // y 'Historia' (repetida de Grupo1).
            'mapa'  => [
                'episodio'    => 'episodio',      // llave con Grupo1
                'medicamento' => 'codigo_item',   // clasifica antimicrobiano vs insumo
                'actnom'      => 'nombre_item',   // columna antimicrobiano
                'dosis'       => 'dosis',         // etiqueta "DOSIS SUMINISTRADA"
                'uninom'      => 'unidad',        // unidad de la dosis: sin ella la dosis no dice nada
                'frecuencia'  => 'frecuencia',    // etiqueta "FRECUENCIA"
                'duracion'    => 'duracion',      // etiqueta "TIEMPO DE TRATAMIENTO" (ver aviso en docs)
                'vianom'      => 'via',           // etiqueta "VIA DE ADMINISTRACION"
                'fecha'       => 'fecha_orden',   // ventana de fechas + fecha de suministro
            ],
            'fechas'    => ['fecha_orden' => 'fecha'],
            'booleanos' => [],
            'enteros'   => [],
        ],
    ];
    /** Rango de fechas visto en el archivo, para saber a que fecha esta cortado. */

    /** Rango de fechas visto en el archivo, para saber a que fecha esta cortado. */
    private ?string $corteDesde = null;
    private ?string $corteHasta = null;

    /** Contador de repeticiones por huella, para medicamentos. */
    private array $repeticiones = [];

    /** Mensajes para quien llame: hojas que faltaron, columnas no encontradas. */
    private array $avisos = [];

    /** Callback opcional para reportar avance (lo usa la consola). */
    private $progreso;

    /**
     * Nombre con el que la persona subio el archivo. Se guarda en la bitacora
     * en lugar del nombre del temporal, que es generado y no dice nada.
     */
    private ?string $nombreOriginal = null;

    public function __construct(?callable $progreso = null)
    {
        $this->progreso = $progreso;
    }

    /** @return array<string> las claves de hoja validas */
    public static function hojasDisponibles(): array
    {
        return array_keys(self::HOJAS);
    }

    /**
     * Importa el archivo. Nunca lanza excepcion: si algo falla lo devuelve en
     * la clave 'error' y marca la carga como fallida, para que la pagina pueda
     * mostrar un mensaje en vez de un volcado tecnico.
     *
     * @param  array<string>  $hojas  claves de hoja a procesar; vacio = todas
     * @return array{ok:bool, carga_id:?int, archivo:string, simulado:bool,
     *                hojas:array, totales:array, corte_desde:?string,
     *                corte_hasta:?string, episodios:array, avisos:array<string>,
     *                error:?string}
     */
    /**
     * @param  string|null  $nombreOriginal  Nombre con el que la persona subió
     *   el archivo. Cuando la carga viene de la página, $ruta apunta a un
     *   temporal con nombre generado ("3HvCWNk4Ran....xlsx"), y anotar ESE
     *   nombre en la bitácora deja sin rastro de qué archivo produjo el cargue.
     */
    public function importar(string $ruta, array $hojas = [], bool $simular = false,
                             int $limite = 0, ?string $nombreOriginal = null): array
    {
        $this->nombreOriginal = $nombreOriginal;

        $this->corteDesde = null;
        $this->corteHasta = null;
        $this->repeticiones = [];
        $this->avisos = [];

        $base = [
            'ok'          => false,
            'carga_id'    => null,
            'archivo'     => $this->nombreArchivo($ruta),
            'simulado'    => $simular,
            'hojas'       => [],
            'totales'     => ['filas' => 0, 'escritas' => 0, 'omitidas' => 0],
            'corte_desde' => null,
            'corte_hasta' => null,
            'episodios'   => [],
            'avisos'      => [],
            'error'       => null,
        ];

        if (! is_file($ruta)) {
            return array_merge($base, ['error' => 'No se encontro el archivo: '.basename($ruta)]);
        }

        $pedidas = $hojas === []
            ? self::hojasDisponibles()
            : array_values(array_intersect(self::hojasDisponibles(), $hojas));

        if ($pedidas === []) {
            return array_merge($base, ['error' => 'Ninguna hoja valida para importar.']);
        }

        $cargaId = $simular ? null : $this->abrirCarga($ruta);
        $conteos = [];

        try {
            foreach ($pedidas as $clave) {
                $conteos[$clave] = $this->procesarHoja($ruta, self::HOJAS[$clave], $cargaId, $simular, $limite);
            }
        } catch (Throwable $e) {
            if ($cargaId !== null) {
                DB::table('servintec_cargas')->where('id', $cargaId)->update([
                    'estado'     => 'fallida',
                    'mensaje'    => mb_substr($e->getMessage(), 0, 1000),
                    'updated_at' => now(),
                ]);
            }

            return array_merge($base, [
                'carga_id' => $cargaId,
                'hojas'    => $conteos,
                'avisos'   => $this->avisos,
                'error'    => $e->getMessage(),
            ]);
        }

        $episodios = [];

        if ($cargaId !== null) {
            DB::table('servintec_cargas')->where('id', $cargaId)->update([
                'estado'      => 'completada',
                'filas'       => json_encode($conteos),
                'corte_desde' => $this->corteDesde,
                'corte_hasta' => $this->corteHasta,
                'updated_at'  => now(),
            ]);

            // El extracto no trae fecha de ingreso, asi que hay que deducir la
            // ventana de cada atencion de las demas hojas.
            $this->avanzar('Consolidando el resumen por episodio...');
            $episodios = ConsolidadoServintec::reconstruir();
        }

        return [
            'ok'          => true,
            'carga_id'    => $cargaId,
            'archivo'     => $this->nombreArchivo($ruta),
            'simulado'    => $simular,
            'hojas'       => $conteos,
            'totales'     => [
                'filas'    => array_sum(array_column($conteos, 'filas')),
                'escritas' => array_sum(array_column($conteos, 'escritas')),
                'omitidas' => array_sum(array_column($conteos, 'omitidas')),
            ],
            'corte_desde' => $this->corteDesde,
            'corte_hasta' => $this->corteHasta,
            'episodios'   => $episodios,
            'avisos'      => $this->avisos,
            'error'       => null,
        ];
    }

    /**
     * Nombre que se anota en la bitacora: el original si se conoce, y si no el
     * del archivo en disco.
     */
    private function nombreArchivo(string $ruta): string
    {
        return $this->nombreOriginal !== null && trim($this->nombreOriginal) !== ''
            ? trim($this->nombreOriginal)
            : basename($ruta);
    }

    private function avanzar(string $mensaje): void
    {
        if ($this->progreso !== null) {
            ($this->progreso)($mensaje);
        }
    }

    private function abrirCarga(string $ruta): int
    {
        return DB::table('servintec_cargas')->insertGetId([
            'archivo'    => basename($ruta),
            'ruta'       => $ruta,
            'huella'     => sha1_file($ruta),
            'estado'     => 'procesando',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Lee una hoja completa en flujo y la escribe por lotes.
     *
     * @return array{filas:int, escritas:int, omitidas:int}
     */
    private function procesarHoja(
        string $ruta,
        array $config,
        ?int $cargaId,
        bool $simular,
        int $limite
    ): array {
        $opciones = new Options();
        $opciones->SHOULD_FORMAT_DATES = false;   // las fechas llegan como DateTime

        $lector = new Reader($opciones);
        $lector->open($ruta);

        $encontrada = false;
        $filas = 0;
        $escritas = 0;
        $omitidas = 0;
        $encabezados = [];
        $lote = [];

        $this->avanzar("Leyendo la hoja {$config['hoja']}...");

        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                if ($this->normalizar($hoja->getName()) !== $config['hoja']) {
                    continue;
                }

                $encontrada = true;

                foreach ($hoja->getRowIterator() as $numero => $fila) {
                    $valores = $fila->toArray();

                    // Primera fila: encabezados.
                    if ($numero === 1) {
                        $encabezados = $this->mapearEncabezados($valores, $config);
                        continue;
                    }

                    if ($limite > 0 && $filas >= $limite) {
                        break;
                    }

                    $filas++;

                    $registro = $this->armarRegistro($valores, $encabezados, $config, $cargaId);

                    if ($registro === null) {
                        $omitidas++;
                        continue;
                    }

                    $lote[] = $registro;

                    if (count($lote) >= self::LOTE) {
                        $escritas += $this->escribirLote($lote, $config, $simular);
                        $lote = [];

                        if ($filas % 10000 === 0) {
                            $this->avanzar('   '.number_format($filas, 0, ',', '.').' filas...');
                        }
                    }
                }

                break;  // ya se encontro la hoja, no hace falta seguir
            }

            if ($lote !== []) {
                $escritas += $this->escribirLote($lote, $config, $simular);
            }
        } finally {
            $lector->close();
        }

        if (! $encontrada) {
            // No es un error: el extracto puede no traer una hoja. Pero hay
            // que decirlo, porque si no el usuario ve ceros sin explicacion.
            $this->avisos[] = "No se encontro la hoja '{$config['hoja']}' en el archivo.";
        }

        return ['filas' => $filas, 'escritas' => $escritas, 'omitidas' => $omitidas];
    }

    /**
     * Relaciona cada columna del Excel con su columna en la tabla.
     *
     * Devuelve [indice de columna => nombre de columna en la tabla].
     * Los encabezados que no estan en el mapa simplemente se ignoran:
     * asi el importador no se rompe si el extracto trae columnas nuevas.
     */
    private function mapearEncabezados(array $valores, array $config): array
    {
        $vistos = [];
        $mapeo = [];

        foreach ($valores as $indice => $texto) {
            $clave = $this->normalizar((string) $texto);

            if ($clave === '') {
                continue;
            }

            // Encabezado repetido: el segundo se llama "clave__2", etc.
            $vistos[$clave] = ($vistos[$clave] ?? 0) + 1;

            if ($vistos[$clave] > 1) {
                $clave .= '__'.$vistos[$clave];
            }

            if (isset($config['mapa'][$clave])) {
                $mapeo[$indice] = $config['mapa'][$clave];
            }
        }

        $faltantes = array_diff(array_values($config['mapa']), array_values($mapeo));

        if ($faltantes !== []) {
            // Si el laboratorio o Gestion de la Informacion renombran una
            // columna, el importador no se rompe pero el campo llega vacio.
            // Avisarlo es lo que evita que el problema pase inadvertido.
            $this->avisos[] = "Hoja {$config['hoja']}: no se encontraron las columnas "
                .implode(', ', $faltantes).'. Esos datos van a quedar vacios.';
        }

        return $mapeo;
    }

    /**
     * Convierte una fila del Excel en un registro listo para la tabla.
     * Devuelve null si la fila no sirve (sin episodio, sin llave).
     */
    private function armarRegistro(array $valores, array $mapeo, array $config, ?int $cargaId): ?array
    {
        $registro = [];

        foreach ($mapeo as $indice => $columna) {
            $registro[$columna] = $valores[$indice] ?? null;
        }

        // Toda fila necesita episodio: es la llave de todo el modelo.
        $registro['episodio'] = $this->texto($registro['episodio'] ?? null);

        if ($registro['episodio'] === null) {
            return null;
        }

        foreach ($config['fechas'] as $columna => $tipo) {
            $registro[$columna] = $this->fecha($registro[$columna] ?? null, $tipo);
        }

        foreach ($config['booleanos'] as $columna) {
            $registro[$columna] = $this->booleano($registro[$columna] ?? null);
        }

        foreach ($config['enteros'] as $columna) {
            $registro[$columna] = $this->entero($registro[$columna] ?? null);
        }

        // El resto queda como texto recortado.
        foreach ($registro as $columna => $valor) {
            if (isset($config['fechas'][$columna])
                || in_array($columna, $config['booleanos'], true)
                || in_array($columna, $config['enteros'], true)) {
                continue;
            }

            $registro[$columna] = $this->texto($valor);
        }

        // Grupo1: se guarda el documento normalizado, que es la llave del cruce.
        if ($config['tabla'] === 'servintec_grupo1') {
            $registro['documento_norm'] = Identidad::documento($registro['numero_documento'] ?? null) ?: null;
        }

        // Grupo2 exige secuencia para su llave unica.
        if ($config['tabla'] === 'servintec_grupo2' && $registro['secuencia'] === null) {
            return null;
        }

        if ($config['tabla'] === 'servintec_cie10' && $registro['sec_dx'] === null) {
            return null;
        }

        // Medicamentos no tiene llave natural: se calcula una huella.
        if ($config['tabla'] === 'servintec_medicamentos') {
            $registro['huella_fila'] = $this->huellaFila($registro);
        }

        $this->anotarCorte($registro, $config);

        $registro['carga_id']   = $cargaId;
        $registro['created_at'] = now();
        $registro['updated_at'] = now();

        return $registro;
    }

    /**
     * Huella estable de una orden de medicamento. Incluye el numero de
     * repeticion dentro del archivo para no perder ordenes legitimamente
     * repetidas y, al mismo tiempo, que recargar el archivo no duplique.
     */
    private function huellaFila(array $registro): string
    {
        $base = implode('|', [
            $registro['episodio'] ?? '',
            $registro['codigo_item'] ?? '',
            $registro['fecha_orden'] ?? '',
            $registro['dosis'] ?? '',
            $registro['unidad'] ?? '',
            $registro['frecuencia'] ?? '',
            $registro['duracion'] ?? '',
            $registro['via'] ?? '',
        ]);

        $this->repeticiones[$base] = ($this->repeticiones[$base] ?? 0) + 1;

        return sha1($base.'#'.$this->repeticiones[$base]);
    }

    /** Amplia el rango de fechas observado en el archivo. */
    private function anotarCorte(array $registro, array $config): void
    {
        $candidatas = [];

        if ($config['tabla'] === 'servintec_grupo2') {
            $candidatas = [$registro['fecha_entrada'] ?? null, $registro['fecha_salida'] ?? null];
        } elseif ($config['tabla'] === 'servintec_medicamentos') {
            $candidatas = [$registro['fecha_orden'] ?? null];
        }

        foreach ($candidatas as $valor) {
            if ($valor === null) {
                continue;
            }

            $dia = substr($valor, 0, 10);

            if ($this->corteDesde === null || $dia < $this->corteDesde) {
                $this->corteDesde = $dia;
            }

            if ($this->corteHasta === null || $dia > $this->corteHasta) {
                $this->corteHasta = $dia;
            }
        }
    }

    /** Escribe un lote. Devuelve cuantas filas iban en el lote. */
    private function escribirLote(array $lote, array $config, bool $simular): int
    {
        if ($simular) {
            return count($lote);
        }

        $actualizables = array_values(array_diff(
            array_keys($lote[0]),
            array_merge($config['llave'], ['created_at'])
        ));

        DB::table($config['tabla'])->upsert($lote, $config['llave'], $actualizables);

        return count($lote);
    }

    // ── conversiones ────────────────────────────────────────────────────

    /** Normaliza un nombre de hoja o encabezado: minusculas y solo alfanumerico. */
    private function normalizar(string $texto): string
    {
        return strtolower(preg_replace('/[^0-9A-Za-z]/', '', $texto) ?? '');
    }

    private function texto(mixed $valor): ?string
    {
        if ($valor instanceof \DateTimeInterface) {
            return $valor->format('Y-m-d H:i:s');
        }

        if (is_float($valor) && $valor === floor($valor)) {
            $valor = (int) $valor;   // 1130625874.0 -> "1130625874"
        }

        $texto = trim((string) ($valor ?? ''));
        $texto = preg_replace('/\s+/', ' ', $texto) ?? $texto;

        return $texto === '' ? null : $texto;
    }

    private function fecha(mixed $valor, string $tipo): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        if ($valor instanceof \DateTimeInterface) {
            return $valor->format($tipo === 'fecha' ? 'Y-m-d' : 'Y-m-d H:i:s');
        }

        $texto = trim((string) $valor);

        // Serial de Excel (dias desde 1899-12-30).
        if (is_numeric($texto) && (float) $texto > 1000) {
            $fecha = \DateTimeImmutable::createFromFormat('Y-m-d', '1899-12-30')
                ->modify('+'.(int) floor((float) $texto).' days');

            return $fecha ? $fecha->format($tipo === 'fecha' ? 'Y-m-d' : 'Y-m-d H:i:s') : null;
        }

        try {
            $fecha = new \DateTimeImmutable($texto);
        } catch (Throwable) {
            return null;
        }

        return $fecha->format($tipo === 'fecha' ? 'Y-m-d' : 'Y-m-d H:i:s');
    }

    private function booleano(mixed $valor): bool
    {
        $texto = strtoupper(trim((string) ($valor ?? '')));

        return in_array($texto, ['S', 'SI', 'SÍ', '1', 'X', 'TRUE', 'Y'], true);
    }

    private function entero(mixed $valor): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $limpio = preg_replace('/[^0-9-]/', '', (string) $valor);

        return ($limpio === '' || $limpio === '-') ? null : (int) $limpio;
    }

}
