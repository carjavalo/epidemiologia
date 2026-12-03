<?php

namespace App\Support;

/**
 * Traduce un codigo DANE de municipio a los nombres de departamento y
 * municipio que usa el formulario.
 *
 * El selector de Procedencia del formulario se llena con la API de DIVIPOLA
 * (datos.gov.co, recurso gdxc-w37w) y guarda el NOMBRE tal cual lo da esa API:
 * "VALLE DEL CAUCA" / "SANTIAGO DE CALI", con tildes. SERVINTE trae el codigo
 * DANE correcto (76001) pero su propio nombre ("CALI", "TULUA", "PAEZ
 * CAUCA"), que el selector no reconoce. Por eso se traduce por codigo.
 *
 * El catalogo es una copia de esa misma API en database/data/divipola.csv
 * (1.122 municipios), para no depender de internet al importar.
 */
class Divipola
{
    /** @var array<string, array{departamento:string, municipio:string}>|null */
    private static ?array $catalogo = null;

    /**
     * @return array{departamento:string, municipio:string}|null  null si el
     *         codigo no es un municipio de DIVIPOLA
     */
    public static function municipio(mixed $codigo): ?array
    {
        $limpio = preg_replace('/\D/', '', (string) ($codigo ?? '')) ?? '';

        if ($limpio === '' || strlen($limpio) > 5) {
            return null;
        }

        // Un codigo de Antioquia (05001) puede llegar como numero y perder el
        // cero de la izquierda: 5001.
        $limpio = str_pad($limpio, 5, '0', STR_PAD_LEFT);

        return self::catalogo()[$limpio] ?? null;
    }

    /** @return array<string, array{departamento:string, municipio:string}> */
    private static function catalogo(): array
    {
        if (self::$catalogo !== null) {
            return self::$catalogo;
        }

        self::$catalogo = [];
        $ruta = database_path('data/divipola.csv');

        if (! is_file($ruta) || ($f = fopen($ruta, 'r')) === false) {
            return self::$catalogo;
        }

        fgetcsv($f);   // encabezado: cod_mpio,cod_dpto,dpto,nom_mpio

        while (($fila = fgetcsv($f)) !== false) {
            if (count($fila) < 4) {
                continue;
            }

            self::$catalogo[$fila[0]] = [
                'departamento' => $fila[2],
                'municipio'    => $fila[3],
            ];
        }

        fclose($f);

        return self::$catalogo;
    }
}
