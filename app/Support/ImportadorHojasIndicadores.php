<?php

namespace App\Support;

use App\Models\IndicadorCierre;
use App\Models\IndicadorMensual;
use App\Models\IndicadorSala;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Carga lo digitado en las hojas de Google, descargadas como .xlsx
 * (Archivo → Descargar → Microsoft Excel).
 *
 * Reconoce el archivo por sus pestañas:
 *
 *   «DIAS CAMA OCUPADA_CAMA DISPONIBLE»  filas 8-47 (Cali) y 67-81 (Cartago).
 *       Cada mes ocupa 4 columnas desde B: camas ocupadas, infecciones, tasa,
 *       camas disponibles. Se toman la primera y la cuarta.
 *
 *   «ENERO» … «DICIEMBRE» (días dispositivo)  filas 13-52 (Cali) y 60-73
 *       (Cartago). Columnas G (urinario), K (ventilador), O (PICC), S (CVC).
 *
 * Las filas se emparejan con las salas por nombre (clave normalizada), nunca
 * por posición. Las infecciones, tasas y totales de la hoja no se importan: la
 * app las calcula. Solo se pisan los campos que traen número; un mes cerrado
 * no se toca.
 */
class ImportadorHojasIndicadores
{
    private const HOJA_CAMA = 'DIAS CAMA OCUPADA';

    private const FILAS_CAMA = ['Cali' => [8, 47], 'Cartago' => [67, 81]];

    private const FILAS_DISPOSITIVO = ['Cali' => [13, 52], 'Cartago' => [60, 73]];

    /** Columna (índice desde 0) de cada campo en las pestañas de mes. */
    private const COLUMNAS_DISPOSITIVO = [
        'dias_urinario'   => 6,  // G
        'dias_ventilador' => 10, // K
        'dias_picc'       => 14, // O
        'dias_cvc'        => 18, // S
    ];

    /** Salas por sede y clave de nombre. */
    private array $salas = [];

    /** Valores leídos: [sala_id][mes][campo] = número. */
    private array $valores = [];

    private array $noEncontradas = [];

    private array $hojasLeidas = [];

    public function __construct()
    {
        foreach (IndicadorSala::all() as $sala) {
            $this->salas[$sala->sede][Estandarizador::clave($sala->nombre)] = $sala->id;
        }
    }

    /**
     * @return array{hojas: array<int,string>, filas: int, campos: int, omitidos_cerrados: int, no_encontradas: array<int,string>}
     */
    public function importar(string $ruta, int $anio, ?int $usuarioId = null): array
    {
        // Con las filas vacías preservadas, la clave del iterador es el número
        // de fila de la hoja (sin ellas sería cuántas filas lleva leídas).
        $opciones = new Options();
        $opciones->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $reader = new Reader($opciones);
        $reader->open($ruta);

        try {
            foreach ($reader->getSheetIterator() as $hoja) {
                $nombre = mb_strtoupper(trim($hoja->getName()));

                if (str_starts_with($nombre, self::HOJA_CAMA)) {
                    $this->hojasLeidas[] = $hoja->getName();
                    $this->leerCama($hoja);
                } elseif (($mes = array_search($nombre, array_map('mb_strtoupper', Indicadores::MESES), true)) !== false) {
                    $this->hojasLeidas[] = $hoja->getName();
                    $this->leerDispositivos($hoja, (int) $mes);
                }
            }
        } finally {
            $reader->close();
        }

        return $this->guardar($anio, $usuarioId);
    }

    private function leerCama($hoja): void
    {
        foreach ($hoja->getRowIterator() as $i => $fila) {
            $sede = $this->sedeDeFila($i, self::FILAS_CAMA);
            if ($sede === null) {
                if ($i > self::FILAS_CAMA['Cartago'][1]) {
                    break;
                }
                continue;
            }

            $celdas = $fila->getCells();
            $salaId = $this->sala($sede, $this->valor($celdas[0] ?? null));
            if ($salaId === null) {
                continue;
            }

            for ($m = 1; $m <= 12; $m++) {
                $base = 1 + ($m - 1) * 4; // B, F, J, …
                $this->poner($salaId, $m, 'dias_cama_ocupada', $this->numero($celdas[$base] ?? null));
                $this->poner($salaId, $m, 'dias_cama_disponible', $this->numero($celdas[$base + 3] ?? null));
            }
        }
    }

    private function leerDispositivos($hoja, int $mes): void
    {
        foreach ($hoja->getRowIterator() as $i => $fila) {
            $sede = $this->sedeDeFila($i, self::FILAS_DISPOSITIVO);
            if ($sede === null) {
                if ($i > self::FILAS_DISPOSITIVO['Cartago'][1]) {
                    break;
                }
                continue;
            }

            $celdas = $fila->getCells();
            $salaId = $this->sala($sede, $this->valor($celdas[0] ?? null));
            if ($salaId === null) {
                continue;
            }

            foreach (self::COLUMNAS_DISPOSITIVO as $campo => $col) {
                $this->poner($salaId, $mes, $campo, $this->numero($celdas[$col] ?? null));
            }
        }
    }

    private function sedeDeFila(int $fila, array $rangos): ?string
    {
        foreach ($rangos as $sede => [$desde, $hasta]) {
            if ($fila >= $desde && $fila <= $hasta) {
                return $sede;
            }
        }

        return null;
    }

    /**
     * Nombres de la hoja de dispositivos que no son iguales a los de la hoja de
     * días cama (misma fila, otro texto).
     */
    private const ALIAS = [
        'Cali' => ['SALA DE PARTOS' => 'ADMISION Y SALA DE PARTOS'],
    ];

    /** En la hoja de dispositivos las salas de Cartago no siempre llevan «CARTAGO». */
    private function sala(string $sede, mixed $nombre): ?int
    {
        $clave = Estandarizador::clave(is_string($nombre) ? $nombre : null);

        if ($clave === '') {
            return null;
        }

        $clave = self::ALIAS[$sede][$clave] ?? $clave;
        $id = $this->salas[$sede][$clave] ?? $this->salas[$sede][$clave . ' CARTAGO'] ?? null;

        if ($id === null) {
            $this->noEncontradas[$sede . ' · ' . trim($nombre)] = true;
        }

        return $id;
    }

    private function poner(int $salaId, int $mes, string $campo, ?int $valor): void
    {
        if ($valor !== null) {
            $this->valores[$salaId][$mes][$campo] = $valor;
        }
    }

    private function valor($celda): mixed
    {
        if ($celda === null) {
            return null;
        }

        return $celda instanceof FormulaCell ? $celda->getComputedValue() : $celda->getValue();
    }

    private function numero($celda): ?int
    {
        $v = $this->valor($celda);

        if (is_int($v) || is_float($v)) {
            return $v >= 0 ? (int) round($v) : null;
        }
        if (is_string($v) && preg_match('/^\s*\d+(?:[.,]0+)?\s*$/', $v)) {
            return (int) $v;
        }

        return null;
    }

    private function guardar(int $anio, ?int $usuarioId): array
    {
        $sedes = IndicadorSala::pluck('sede', 'id')->all();
        $filas = 0;
        $campos = 0;
        $cerrados = 0;

        foreach ($this->valores as $salaId => $porMes) {
            foreach ($porMes as $mes => $datos) {
                if (IndicadorCierre::estaCerrado($sedes[$salaId], $anio, $mes)) {
                    $cerrados++;
                    continue;
                }

                $registro = IndicadorMensual::firstOrNew(['sala_id' => $salaId, 'anio' => $anio, 'mes' => $mes]);
                $registro->fill($datos);
                $registro->fuente = 'hoja';
                $registro->actualizado_por = $usuarioId;
                $registro->save();

                $filas++;
                $campos += count($datos);
            }
        }

        return [
            'hojas'             => $this->hojasLeidas,
            'filas'             => $filas,
            'campos'            => $campos,
            'omitidos_cerrados' => $cerrados,
            'no_encontradas'    => array_keys($this->noEncontradas),
        ];
    }
}
