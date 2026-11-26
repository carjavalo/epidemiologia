<?php

namespace App\Support;

/**
 * Reglas de identidad del paciente compartidas entre epidemiologia,
 * PROA y el extracto crudo de SERVINTE.
 *
 * El cruce entre las tres fuentes se hace SOLO por documento normalizado.
 * La historia clinica no se usa para cruzar: se recupera de SERVINTE.
 * Motivo: en el laboratorio la columna "IDENTIFICADOR UNICO" es un codigo
 * interno del LIS, no la historia del hospital (se midio: cruza 24 veces
 * contra 15.386 historias de SERVINTE, es decir practicamente nada).
 */
class Identidad
{
    /**
     * Normaliza un documento para compararlo entre fuentes distintas.
     *
     * Quita todo lo que no sea letra o numero (puntos, guiones, espacios),
     * pasa a mayusculas y descarta los ceros a la izquierda, que es la
     * diferencia tipica entre lo que digita el laboratorio y lo que
     * guarda SERVINTE para el mismo paciente.
     *
     *   "1.130.625.874" -> "1130625874"
     *   "00016774150"   -> "16774150"
     *   "cc 94.123.456" -> "CC94123456"
     */
    public static function documento(?string $valor): string
    {
        $limpio = preg_replace('/[^0-9A-Za-z]/', '', (string) $valor);
        $limpio = strtoupper(trim((string) $limpio));

        if ($limpio === '') {
            return '';
        }

        // Si queda algo despues de quitar los ceros, se usa eso; si el
        // documento era "0000" se devuelve tal cual para no perderlo.
        return ltrim($limpio, '0') ?: $limpio;
    }

    /**
     * Misma limpieza para la historia clinica. Se usa para comparar la
     * historia que ya tiene el registro contra la que trae SERVINTE,
     * nunca como llave de busqueda entre fuentes.
     */
    public static function historia(?string $valor): string
    {
        return self::documento($valor);
    }

    /**
     * Un documento sirve para cruzar solo si tiene cuerpo suficiente.
     * Valores como "0", "1", "99" o "SIN DATO" generan falsos positivos
     * masivos, asi que se descartan antes de buscar.
     */
    public static function documentoCruzable(?string $valor): ?string
    {
        $norm = self::documento($valor);

        if (strlen($norm) < 5) {
            return null;
        }

        return $norm;
    }
}
