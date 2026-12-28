<?php

namespace App\Support;

use App\Models\Procedimiento;

/**
 * Lee el TXT de antibióticos del hospital (antibiotico-AAAAMMDD.hhmmss.txt),
 * que es el archivo que alimenta el bloque PROA. Solo lee: no toca la base.
 *
 * El archivo no trae encabezado. Son 20 campos separados por | (la línea
 * termina en otro | y por eso salen 21), en Windows-1252. También se lee si
 * alguien lo abrió y lo volvió a guardar desde Excel o el Bloc de notas, que
 * cambian el separador, las comillas, las fechas o la codificación:
 *
 *    0 código del medicamento     10 nombre
 *    1 código de la sala          11 primer apellido
 *    2 sala                       12 segundo apellido
 *    3 cama                       13 sexo
 *    4 fecha y hora de ingreso    14 fecha de nacimiento
 *    5 código de la EPS           15 CIE-10
 *    6 EPS                        16 diagnóstico
 *    7 historia clínica           17 medicamento con su presentación
 *    8 tipo de documento          18 "cantidad, vía, frecuencia, duración"
 *    9 documento                  19 fecha y hora de la orden
 *
 * El campo 0 se guardaba como si fuera el episodio. No lo es: en los archivos
 * de 2023 y 2025 un código acompaña siempre al mismo medicamento, sin importar
 * el paciente. El archivo no trae número de episodio; lo que separa una
 * hospitalización de otra es la fecha de ingreso (campo 4).
 */
class ArchivoProaTxt
{
    /** El del hospital es |; los otros son los que deja Excel al guardar. */
    private const SEPARADORES = ['|', "\t", ';'];

    /** Campos que debe traer cada línea (el 21.º, vacío, es opcional). */
    private const CAMPOS = 20;

    /** Formatos de fecha del archivo; el primero que calce gana. */
    private const FORMATOS = [
        'Y-m-d H:i:s', 'Y/m/d H:i:s', 'Y-m-d H:i', 'Y/m/d H:i', 'Y-m-d', 'Y/m/d',
        'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y', 'd-m-Y H:i:s', 'd-m-Y H:i', 'd-m-Y',
    ];

    /** Con «a. m.» / «p. m.», como las escribe Windows en español. */
    private const FORMATOS_12_HORAS = [
        'd/m/Y h:i:s A', 'd/m/Y h:i A', 'd-m-Y h:i:s A', 'd-m-Y h:i A', 'Y-m-d h:i:s A', 'Y/m/d h:i:s A',
    ];

    /**
     * ¿El contenido tiene la forma de este archivo? Con esto se sabe cuál de
     * los dos se subió, esté en el campo que esté, en vez de crear pacientes con
     * datos corridos de columna.
     */
    public static function reconoce(string $contenido): bool
    {
        $revisadas = 0;
        $validas = 0;
        $lineas = self::lineas($contenido);
        $separador = self::separador($lineas);

        foreach ($lineas as $linea) {
            $c = self::campos($linea, $separador);

            if (self::esEncabezado($c)) {
                continue;
            }

            $revisadas++;
            if (count($c) >= self::CAMPOS && self::fechaHora($c[19]) !== null && $c[17] !== null) {
                $validas++;
            }
            if ($revisadas === 20) {
                break;
            }
        }

        return $revisadas > 0 && $validas * 2 >= $revisadas;
    }

    /** Por qué reconoce() dijo que no, para que se pueda corregir el archivo. */
    public static function motivoDeRechazo(string $contenido): string
    {
        $lineas = self::lineas($contenido);
        $separador = self::separador($lineas);

        foreach ($lineas as $numero => $linea) {
            $c = self::campos($linea, $separador);
            $motivo = self::esEncabezado($c) ? null : self::motivoParaOmitir($c);

            if ($motivo !== null) {
                return "la línea {$numero} {$motivo}";
            }
        }

        return 'no trae ninguna orden.';
    }

    /**
     * Dosis del archivo, listas para guardar, y lo que no se pudo leer.
     *
     * Cuando una misma orden aparece en varias líneas que solo cambian en el
     * diagnóstico (el sistema del hospital repite la línea por cada diagnóstico
     * del paciente) sale una sola dosis con todos sus diagnósticos.
     *
     * @return array{dosis: array<int, array<string, mixed>>, avisos: string[],
     *               lineas: int, omitidas: int, unidas: int}
     */
    public static function leer(string $contenido): array
    {
        $dosis = [];
        $avisos = [];
        $lineas = 0;
        $omitidas = 0;
        $unidas = 0;
        $filas = self::lineas($contenido);
        $separador = self::separador($filas);

        foreach ($filas as $numero => $linea) {
            $c = self::campos($linea, $separador);

            if (self::esEncabezado($c)) {
                continue;
            }

            $lineas++;
            $motivo = self::motivoParaOmitir($c);

            if ($motivo !== null) {
                $omitidas++;
                $avisos[] = 'Línea ' . $numero . self::quien($c) . ': ' . $motivo;
                continue;
            }

            $d = self::dosis($c, $numero);
            $clave = $d['huella'];
            $diagnostico = $d['diagnosticos'][0] ?? null;

            if (! isset($dosis[$clave])) {
                $dosis[$clave] = $d;
                continue;
            }

            $unidas++;
            if ($diagnostico !== null && ! in_array($diagnostico, $dosis[$clave]['diagnosticos'], true)) {
                $dosis[$clave]['diagnosticos'][] = $diagnostico;
            }
        }

        return [
            'dosis'    => array_values($dosis),
            'avisos'   => $avisos,
            'lineas'   => $lineas,
            'omitidas' => $omitidas,
            'unidas'   => $unidas,
        ];
    }

    /**
     * Lo que identifica una orden: paciente, medicamento, cómo se formuló y el
     * momento exacto. Con ella se reconoce la orden aunque se vuelva a subir el
     * mismo archivo.
     */
    private static function huella(string $documento, string $medicamento, ?string $instrucciones, string $orden): string
    {
        return sha1(implode('|', [
            Identidad::documento($documento), self::plano($medicamento), self::plano($instrucciones), $orden,
        ]));
    }

    /** El texto en UTF-8 y sin la marca que Windows pone al comienzo. */
    public static function aUtf8(string $contenido): string
    {
        // «Unicode» en el Bloc de notas y «Texto Unicode» en Excel son UTF-16.
        foreach (["\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'] as $marca => $codificacion) {
            if (str_starts_with($contenido, $marca)) {
                return mb_convert_encoding(substr($contenido, 2), 'UTF-8', $codificacion);
            }
        }

        if (str_starts_with($contenido, "\xEF\xBB\xBF")) {
            $contenido = substr($contenido, 3);
        }

        return mb_check_encoding($contenido, 'UTF-8')
            ? $contenido
            : mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
    }

    /** @return array<int, string> número de línea (desde 1) => texto */
    private static function lineas(string $contenido): array
    {
        $lineas = [];
        foreach (preg_split('/\r\n|\r|\n/', self::aUtf8($contenido)) as $i => $linea) {
            if (trim($linea) !== '') {
                $lineas[$i + 1] = $linea;
            }
        }

        return $lineas;
    }

    /** El que más líneas parte en los campos esperados; si empatan, el del hospital. */
    private static function separador(array $lineas): string
    {
        $mejor = self::SEPARADORES[0];
        $aciertos = 0;

        foreach (self::SEPARADORES as $separador) {
            $n = count(array_filter(array_slice($lineas, 0, 20),
                fn ($l) => substr_count($l, $separador) >= self::CAMPOS - 1));
            if ($n > $aciertos) {
                [$mejor, $aciertos] = [$separador, $n];
            }
        }

        return $mejor;
    }

    /** @return array<int, ?string> campos sin comillas ni espacios sobrantes; vacío = null */
    private static function campos(string $linea, string $separador): array
    {
        return array_map(function ($v) {
            $v = trim(preg_replace('/\s+/u', ' ', $v) ?? $v);

            if (strlen($v) > 1 && $v[0] === '"' && $v[-1] === '"') {
                $v = trim(str_replace('""', '"', substr($v, 1, -1)));
            }

            return $v === '' ? null : $v;
        }, explode($separador, $linea));
    }

    /** La plantilla del repositorio sí trae títulos; el archivo real no. */
    private static function esEncabezado(array $c): bool
    {
        return str_starts_with(mb_strtoupper((string) ($c[0] ?? '')), 'COD');
    }

    private static function motivoParaOmitir(array $c): ?string
    {
        if (count($c) < self::CAMPOS) {
            return 'trae ' . count($c) . ' campos y se esperan ' . self::CAMPOS . '.';
        }
        if (Identidad::documento($c[9]) === '') {
            return 'no trae el documento, así que no se sabe de qué paciente es.';
        }
        if ($c[17] === null) {
            return 'no trae el medicamento.';
        }
        if (self::fechaHora($c[19]) === null) {
            return $c[19] === null
                ? 'no trae la fecha de la orden.'
                : 'la fecha de la orden «' . mb_substr($c[19], 0, 30) . '» no es válida.';
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function dosis(array $c, int $numero): array
    {
        [$cantidad, $via, $frecuencia, $duracion] = self::instrucciones($c[18]);
        $orden = self::fechaHora($c[19]);
        $ingreso = self::fechaHora($c[4]);
        $nacimiento = self::fechaHora($c[14]);

        return [
            'linea'           => $numero,
            'cod_medicamento' => $c[0],
            'cod_sala'        => $c[1],
            'sala'            => $c[2],
            'cama'            => $c[3],
            'ingreso'         => $ingreso?->format('Y-m-d H:i:s'),
            'cod_eps'         => $c[5],
            'eps'             => $c[6],
            'historia'        => $c[7],
            'tipo_documento'  => $c[8] === null ? null : mb_strtoupper($c[8]),
            'documento'       => $c[9],
            'nombre'          => trim(implode(' ', array_filter([$c[10], $c[11], $c[12]]))) ?: null,
            'sexo'            => Procedimiento::normalizarSexo($c[13]),
            'nacimiento'      => $nacimiento?->format('Y-m-d'),
            // A la fecha de la orden, no a la de hoy: un archivo viejo no
            // envejece al paciente.
            'edad'            => $nacimiento !== null && $nacimiento <= $orden ? $nacimiento->diff($orden)->y : null,
            'diagnosticos'    => $c[15] === null && $c[16] === null ? [] : [['cie10' => $c[15], 'nombre' => $c[16]]],
            'medicamento'     => $c[17],
            'antimicrobiano'  => Procedimiento::extractNombreMedicamento($c[17]),
            'cantidad'        => $cantidad,
            'via'             => $via,
            'frecuencia'      => $frecuencia,
            'duracion'        => $duracion,
            'fecha'           => $orden->format('Y-m-d'),
            'hora'            => $orden->format('H:i:s'),
            'huella'          => self::huella($c[9], $c[17], $c[18], $orden->format('Y-m-d H:i:s')),
        ];
    }

    /**
     * "1400 MILIGRAMOS, ENDOVENOSA, Cada 8 horas, por 24 HORAS" en sus cuatro
     * partes. La coma decimal de una dosis ("1,5 VIAL") no separa.
     *
     * @return array{0:?string, 1:?string, 2:?string, 3:?string}
     */
    private static function instrucciones(?string $texto): array
    {
        if ($texto === null) {
            return [null, null, null, null];
        }

        $partes = array_map('trim', preg_split('/,(?!\d)/', $texto));
        $partes = array_map(fn ($p) => $p === '' ? null : $p, $partes);

        return array_slice(array_pad($partes, 4, null), 0, 4);
    }

    /** Fecha válida del calendario, o null. Nunca «corrige» una fecha imposible. */
    private static function fechaHora(?string $valor): ?\DateTimeImmutable
    {
        if ($valor === null || str_contains($valor, "\0")) {
            return null;
        }

        // «2025-08-03T00:02:56.000» es la misma hora con otra escritura.
        $valor = preg_replace(['/^(\d{4}-\d\d-\d\d)T(?=\d)/', '/(:\d\d:\d\d)[.,]\d+$/'], ['$1 ', '$1'], $valor);

        // Solo la forma en español: con «AM/PM» no se sabe si 8/3 es marzo o agosto.
        $formatos = self::FORMATOS;
        if (preg_match('/^(.+?) ?([ap])\. ?m\.$/iu', $valor, $m)) {
            $valor = $m[1] . ' ' . strtoupper($m[2]) . 'M';
            $formatos = self::FORMATOS_12_HORAS;
        }

        foreach ($formatos as $formato) {
            $f = \DateTimeImmutable::createFromFormat('!' . $formato, $valor);
            $errores = \DateTimeImmutable::getLastErrors();

            if ($f !== false && (! $errores || ($errores['warning_count'] === 0 && $errores['error_count'] === 0))) {
                $anio = (int) $f->format('Y');

                return $anio >= 1900 && $anio <= 2100 ? $f : null;
            }
        }

        return null;
    }

    private static function plano(?string $texto): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $texto)), 'UTF-8');
    }

    private static function quien(array $c): string
    {
        $partes = array_filter([
            isset($c[9]) ? 'ID ' . $c[9] : null,
            isset($c[7]) ? 'HC ' . $c[7] : null,
        ]);

        return $partes ? ' (' . implode(' · ', $partes) . ')' : '';
    }
}
