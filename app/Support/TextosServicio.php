<?php

namespace App\Support;

use App\Models\Equivalencia;
use App\Models\IndicadorServicio;
use App\Models\Servicio;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Los textos con que llega cada servicio en los archivos y el servicio del
 * catálogo al que están vinculados.
 *
 * Vincular un texto hace dos cosas: guarda la equivalencia (para lo que se
 * importe después) y pone el nombre del catálogo en los registros que ya
 * estaban cargados con ese texto. El original queda en `ubicacion_cruda`, así
 * que mover o quitar un vínculo devuelve esos registros a donde corresponde.
 *
 * Los servicios llegan por las dos bases: la ubicación de una muestra y la sala
 * de una orden de PROA (ver FUENTES).
 */
class TextosServicio
{
    /** tabla => [columna con el servicio que se muestra, columna con el texto original] */
    private const FUENTES = [
        'seguimiento_microbiologico' => ['ubicacion', 'ubicacion_cruda'],
        'deta_procedimientos'        => ['Servicio', 'Nom_Sala'],
    ];

    /** Palabras que no ayudan a reconocer un servicio. */
    private const VACIAS = ['DE', 'DEL', 'LA', 'LAS', 'EL', 'LOS', 'Y', 'E', 'EN', 'PISO', 'SALA', 'UNIDAD', 'SERVICIO'];

    /**
     * Todos los textos conocidos, por clave normalizada.
     *
     *   texto       cómo llega escrito
     *   servicio    nombre del catálogo al que va (null = sin vincular)
     *   propio      el texto es el nombre mismo del servicio
     *   pendientes  registros que todavía muestran el texto y no el servicio
     *   registros   registros que se sabe que llegaron con ese texto
     *
     * @return Collection<string, array{clave: string, texto: string, servicio: ?string, propio: bool, equivalencia_id: ?int, pendientes: int, registros: int}>
     */
    public static function todos(): Collection
    {
        $nombres = Servicio::pluck('nombre')->keyBy(fn ($n) => Estandarizador::clave($n));

        $textos = Equivalencia::where('catalogo', Equivalencia::CATALOGO_SERVICIO)
            ->get()
            ->mapWithKeys(fn (Equivalencia $e) => [$e->clave => [
                'clave'           => $e->clave,
                'texto'           => $e->texto_crudo,
                'servicio'        => $e->valor,
                'propio'          => $e->clave === Estandarizador::clave($e->valor),
                'equivalencia_id' => $e->id,
                'pendientes'      => 0,
                'registros'       => 0,
            ]])
            ->all();

        foreach (self::combinaciones() as $fila) {
            // Lo que ya se tradujo se cuenta en el texto con que llegó.
            if ($fila['cruda'] !== null) {
                $origen = Estandarizador::clave($fila['cruda']);
                if (isset($textos[$origen]) && $textos[$origen]['servicio'] === $fila['ubicacion']) {
                    $textos[$origen]['registros'] += $fila['n'];
                    continue;
                }
            }

            $clave = Estandarizador::clave($fila['ubicacion']);
            if ($clave === '') {
                continue;
            }

            $textos[$clave] ??= [
                'clave'           => $clave,
                'texto'           => $fila['ubicacion'],
                'servicio'        => $nombres[$clave] ?? null,
                'propio'          => isset($nombres[$clave]),
                'equivalencia_id' => null,
                'pendientes'      => 0,
                'registros'       => 0,
            ];

            if ($textos[$clave]['servicio'] === $fila['ubicacion']) {
                continue; // ya muestra el nombre del catálogo
            }

            $textos[$clave]['registros'] += $fila['n'];
            if ($textos[$clave]['servicio'] !== null) {
                $textos[$clave]['pendientes'] += $fila['n'];
                if ($textos[$clave]['propio']) {
                    $textos[$clave]['texto'] = $fila['ubicacion'];
                }
            }
        }

        // El nombre del servicio, bien escrito, no es un «texto que llega».
        return collect($textos)
            ->reject(fn ($t) => $t['propio'] && $t['pendientes'] === 0)
            ->sortBy(fn ($t) => [$t['servicio'] === null ? 0 : 1, -$t['pendientes'], $t['texto']]);
    }

    /**
     * Vincula un texto a un servicio y actualiza los registros ya cargados.
     *
     * @return int  Registros que cambiaron de nombre.
     *
     * @throws \InvalidArgumentException si el texto es el nombre de otro servicio.
     */
    public static function vincular(string $texto, Servicio $servicio): int
    {
        $texto = trim($texto);
        $clave = Estandarizador::clave($texto);

        if ($clave === '') {
            throw new \InvalidArgumentException('El texto está vacío.');
        }

        $dueno = Servicio::all()->first(fn (Servicio $s) => Estandarizador::clave($s->nombre) === $clave);
        if ($dueno && $dueno->id !== $servicio->id) {
            throw new \InvalidArgumentException("«{$texto}» es el nombre de otro servicio del catálogo.");
        }

        return DB::transaction(function () use ($texto, $clave, $servicio) {
            $eq = Equivalencia::firstOrNew(['catalogo' => Equivalencia::CATALOGO_SERVICIO, 'clave' => $clave]);
            $anterior = $eq->valor;
            $eq->texto_crudo ??= $texto;
            $eq->valor = $servicio->nombre;
            $eq->save();

            return self::mover($clave, $anterior, $servicio->nombre);
        });
    }

    /**
     * Quita el vínculo. Los registros que llegaron con ese texto vuelven a
     * mostrarlo tal cual y el texto queda «sin vincular».
     *
     * @return int  Registros que volvieron a su texto original.
     */
    public static function quitar(Equivalencia $eq): int
    {
        return DB::transaction(function () use ($eq) {
            $n = 0;
            foreach (self::combinaciones() as $fila) {
                if ($fila['cruda'] !== null && $fila['ubicacion'] === $eq->valor
                    && Estandarizador::clave($fila['cruda']) === $eq->clave) {
                    $n += self::filas($fila)->update([self::FUENTES[$fila['tabla']][0] => $fila['cruda']]);
                }
            }
            $eq->delete();

            return $n;
        });
    }

    /**
     * Pone el nombre del catálogo en todo lo que sigue mostrando un texto que
     * ya tiene vínculo.
     *
     * @return int  Registros actualizados.
     */
    public static function aplicarPendientes(): int
    {
        return DB::transaction(fn () => self::todos()
            ->filter(fn ($t) => $t['pendientes'] > 0)
            ->sum(fn ($t) => self::mover($t['clave'], null, $t['servicio'])));
    }

    /**
     * El nombre de un servicio siempre va a ese servicio. Crea la equivalencia
     * que falte y corrige la que apunte a otro (quedaba así cuando el nombre
     * nuevo había sido antes una variante de otro servicio).
     */
    public static function reconocerNombres(?Servicio $solo = null): void
    {
        foreach ($solo ? [$solo] : Servicio::all() as $servicio) {
            $eq = Equivalencia::firstOrNew([
                'catalogo' => Equivalencia::CATALOGO_SERVICIO,
                'clave'    => Estandarizador::clave($servicio->nombre),
            ]);
            if ($eq->valor !== $servicio->nombre) {
                $eq->texto_crudo ??= $servicio->nombre;
                $eq->valor = $servicio->nombre;
                $eq->save();
            }
        }
    }

    /**
     * Lleva al nombre nuevo lo que usaba el anterior: textos vinculados,
     * registros y la sala de Indicadores, que busca el servicio por su nombre.
     */
    public static function renombrar(string $anterior, Servicio $servicio): int
    {
        return DB::transaction(function () use ($anterior, $servicio) {
            Equivalencia::where('catalogo', Equivalencia::CATALOGO_SERVICIO)
                ->where('valor', $anterior)
                ->update(['valor' => $servicio->nombre]);
            Estandarizador::olvidarCache();
            self::reconocerNombres($servicio);

            $clave = Estandarizador::clave($servicio->nombre);
            if (! IndicadorServicio::where('clave', $clave)->exists()) {
                IndicadorServicio::where('clave', Estandarizador::clave($anterior))
                    ->update(['servicio' => $servicio->nombre, 'clave' => $clave]);
            }

            return self::sumarFuentes(fn ($q, $columna) => $q
                ->whereRaw("HEX({$columna}) = ?", [strtoupper(bin2hex($anterior))])
                ->update([$columna => $servicio->nombre]));
        });
    }

    /** Registros que muestran hoy ese servicio. */
    public static function registrosDe(Servicio $servicio): int
    {
        return self::sumarFuentes(fn ($q, $columna) => $q
            ->whereRaw("HEX({$columna}) = ?", [strtoupper(bin2hex($servicio->nombre))])
            ->count());
    }

    /** @param  callable(\Illuminate\Database\Query\Builder, string): int  $hacer */
    private static function sumarFuentes(callable $hacer): int
    {
        return collect(self::FUENTES)->map(fn ($cols, $tabla) => $hacer(DB::table($tabla), $cols[0]))->sum();
    }

    /**
     * Servicio que más se parece a un texto sin vincular, solo para proponerlo
     * en pantalla: la decisión siempre es de una persona.
     */
    public static function sugerir(string $texto, iterable $nombres): ?string
    {
        $mejor = null;
        $mejorPuntaje = 0.5; // por debajo de esto, mejor no sugerir nada

        foreach ($nombres as $nombre) {
            $puntaje = self::parecido($texto, $nombre);
            if ($puntaje > $mejorPuntaje) {
                [$mejor, $mejorPuntaje] = [$nombre, $puntaje];
            }
        }

        return $mejor;
    }

    private static function parecido(string $a, string $b): float
    {
        [$a, $b] = array_map(
            fn ($t) => array_values(array_diff(explode(' ', Estandarizador::clave($t)), self::VACIAS)),
            [$a, $b]
        );
        if ($a === [] || $b === []) {
            return 0;
        }

        // «UCI 3» no es «UCI 4», y lo de Cartago nunca es lo de Cali.
        $numeros = fn (array $p) => array_values(array_filter($p, 'ctype_digit'));
        if ($numeros($a) != $numeros($b) || in_array('CARTAGO', $a, true) !== in_array('CARTAGO', $b, true)) {
            return 0;
        }

        $total = count($a) + count($b);
        $puntos = 0;
        foreach ($a as $p) {
            foreach ($b as $i => $q) {
                $igual = $p === $q;
                $abreviado = strlen($p) >= 3 && strlen($q) >= 3 && (str_starts_with($p, $q) || str_starts_with($q, $p));
                if ($igual || $abreviado) {
                    $puntos += $igual ? 1 : 0.8;
                    unset($b[$i]);
                    break;
                }
            }
        }

        return 2 * $puntos / $total;
    }

    /**
     * Lleva al servicio `$destino` los registros de un texto: los que todavía
     * lo muestran y los que se habían traducido al vínculo anterior. Si alguien
     * cambió el servicio a mano en un registro, ese no se toca.
     */
    private static function mover(string $clave, ?string $anterior, string $destino): int
    {
        $n = 0;
        foreach (self::combinaciones() as $fila) {
            if ($fila['ubicacion'] === $destino) {
                continue;
            }

            $traducido = $anterior !== null && $fila['cruda'] !== null && $fila['ubicacion'] === $anterior
                && Estandarizador::clave($fila['cruda']) === $clave;

            if ($traducido || Estandarizador::clave($fila['ubicacion']) === $clave) {
                [$columna, $original] = self::FUENTES[$fila['tabla']];
                $n += self::filas($fila)->update([
                    $original => $fila['cruda'] ?? $fila['ubicacion'],
                    $columna  => $destino,
                ]);
            }
        }

        return $n;
    }

    /**
     * Parejas distintas (servicio mostrado, texto original) con sus registros.
     * Se agrupa por HEX porque la intercalación de MariaDB trata como iguales
     * «CONSULTA EXTERNA» y «Consulta Externa», que aquí son cosas distintas.
     *
     * @return array<int, array{tabla: string, ubicacion: string, cruda: ?string, n: int}>
     */
    private static function combinaciones(): array
    {
        return collect(self::FUENTES)->flatMap(function ($columnas, $tabla) {
            [$columna, $original] = $columnas;

            return DB::table($tabla)
                ->whereNotNull($columna)
                ->where($columna, '<>', '')
                ->selectRaw("HEX({$columna}) as u, HEX({$original}) as c, COUNT(*) as n")
                ->groupByRaw("HEX({$columna}), HEX({$original})")
                ->get()
                ->map(fn ($f) => [
                    'tabla'     => $tabla,
                    'ubicacion' => hex2bin($f->u),
                    'cruda'     => $f->c === null || $f->c === '' ? null : hex2bin($f->c),
                    'n'         => (int) $f->n,
                ]);
        })->all();
    }

    private static function filas(array $fila)
    {
        [$columna, $original] = self::FUENTES[$fila['tabla']];
        $q = DB::table($fila['tabla'])->whereRaw("HEX({$columna}) = ?", [strtoupper(bin2hex($fila['ubicacion']))]);

        return $fila['cruda'] === null
            ? $q->where(fn ($w) => $w->whereNull($original)->orWhere($original, ''))
            : $q->whereRaw("HEX({$original}) = ?", [strtoupper(bin2hex($fila['cruda']))]);
    }
}
