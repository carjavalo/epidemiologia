<?php

namespace App\Support;

use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * El buscador de Registros: una sola caja para nombre, documento, historia,
 * código del laboratorio, servicio, grupo, germen y antibiótico, en cualquier
 * orden y sin importar tildes ni mayúsculas.
 *
 * Se busca de lo más exacto a lo más flexible y se para en el primer nivel que
 * encuentre a alguien:
 *   1. palabras que empiezan como se escribió;
 *   2. ese texto en cualquier parte de la palabra («mirez» → RAMÍREZ);
 *   3. lo que suena igual («sevallos» → CEBALLOS);
 *   4. una letra de diferencia («mosqera» → MOSQUERA).
 * Los niveles 3 y 4 son parecidos y la pantalla lo dice.
 */
class BusquedaRegistros
{
    public const PARECIDO = 3;

    public const NIVELES = 4;

    /** Rótulos que acompañan a un número y no son parte de lo que se busca. */
    private const ROTULOS = 'id|cc|hc|lis|doc|documento|historia|ti|rc|rn|ce|pt|pa|sc|cn|nit|no|nro';

    /**
     * Cada palabra: como se escribió, sin los ceros de la izquierda, cómo suena,
     * si es palabra de un servicio y si algún servicio tiene una que empiece así.
     *
     * @var array<int, array{c: string, t: string, s: string, tipo: string, serv: bool, de_serv: bool}>
     */
    private array $palabras;

    /** Van completas: «uci» no es «ucim» ni «lucia». «med» o «ana» sí pueden ser el comienzo de otra palabra. */
    private const SIGLAS = ['aro', 'uce', 'uci'];

    /** @var array<int, array{k: string, junto: string, s: string}>  por servicio */
    private array $claves = [];

    /**
     * @param  array<int, string>  $servicios  nombres
     * @param  array<int, ?string>  $grupos  nombre del grupo de cada servicio (null si no tiene)
     */
    public function __construct(string $texto, private array $servicios, array $grupos = [])
    {
        $sueltas = [];
        foreach ($servicios as $i => $nombre) {
            $k = self::norm($nombre . ' ' . ($grupos[$i] ?? ''));
            $this->claves[$i] = ['k' => " {$k} ", 'junto' => str_replace(' ', '', self::norm($nombre)), 's' => ' ' . self::suena($k)];
            $sueltas += array_flip(explode(' ', $k));
        }

        $deServicios = ' ' . implode(' ', array_keys($sueltas));
        $this->palabras = array_map(function (string $c) use ($sueltas, $deServicios) {
            // Los ceros a la izquierda no cuentan, igual que al cruzar las bases.
            $t = ctype_digit($c) ? (ltrim($c, '0') ?: $c) : $c;

            return [
                'c'    => $c,
                't'    => $t,
                's'    => self::suena($t),
                'tipo' => ctype_digit($c) ? 'numero' : (preg_match('/\d/', $c) ? 'mixta' : 'letras'),
                'serv' => isset($sueltas[$t]),
                'de_serv' => str_contains($deServicios, " {$t}"),
            ];
        }, self::palabras($texto));
    }

    public function vacia(): bool
    {
        return $this->palabras === [];
    }

    /** @return string[] */
    public function escritas(): array
    {
        return array_column($this->palabras, 'c');
    }

    /**
     * @param  array<int, array>  $pacientes  de ResumenRegistros
     * @param  array<int, int>|null  $ambito  buscar solo en esos servicios
     * @param  int  $hasta  último nivel que se intenta
     * @return array{nivel: int, casan: array<int, int[]>, por_servicio: bool}  servicios en que coincide
     *         cada paciente. Las palabras que son de un servicio deben cumplirse en uno solo.
     *         `por_servicio`: lo escrito es el nombre de uno o más servicios, no de una persona.
     */
    public function buscar(array $pacientes, ?array $ambito = null, int $hasta = self::NIVELES): array
    {
        if ($ambito !== null) {
            foreach ($pacientes as $id => $p) {
                $pacientes[$id]['servicios'] = array_values(array_filter($p['servicios'], fn ($s) => isset($ambito[$s])));
                if ($pacientes[$id]['servicios'] === []) {
                    unset($pacientes[$id]);
                }
            }
        }

        if ($this->vacia()) {
            return ['nivel' => 1, 'casan' => array_map(fn ($p) => $p['servicios'], $pacientes), 'por_servicio' => false];
        }

        $todas = (1 << count($this->palabras)) - 1;

        for ($nivel = 1; $nivel <= $hasta; $nivel++) {
            $deServicio = [];
            foreach (array_keys($this->servicios) as $i) {
                $deServicio[$i] = $this->mascara(fn ($w) => $this->casaServicio($this->claves[$i], $w, $nivel));
            }
            $casi = $nivel === 4 ? $this->casiIguales($pacientes) : [];

            $casan = [];
            $porServicio = true;
            foreach ($pacientes as $id => $p) {
                $suya = $this->mascara(fn ($w, $n) => $this->casaPaciente($p, $w, $nivel, $casi[$n] ?? []));
                $en = array_values(array_filter($p['servicios'], fn ($s) => ($suya | $deServicio[$s]) === $todas));
                if ($en !== []) {
                    $casan[$id] = $en;
                    $porServicio = $porServicio && $suya !== $todas;
                }
            }

            if ($casan !== []) {
                return ['nivel' => $nivel, 'casan' => $casan, 'por_servicio' => $porServicio && in_array($todas, $deServicio, true)];
            }
        }

        return ['nivel' => 0, 'casan' => [], 'por_servicio' => false];
    }

    private function mascara(callable $casa): int
    {
        $mascara = 0;
        foreach ($this->palabras as $n => $w) {
            if ($casa($w, $n)) {
                $mascara |= 1 << $n;
            }
        }

        return $mascara;
    }

    private function casaPaciente(array $p, array $w, int $nivel, array $casi): bool
    {
        if ($w['tipo'] !== 'letras') {
            // Algunos gérmenes y antibióticos llevan número: «covid-19», «trimetroprim 80/400».
            return $this->casaNumero($p, $w, $nivel)
                || ($this->hayPersona($p) && str_contains($p['k_textos'] . ' ', " {$w['c']} "));
        }

        return $this->casaTexto($p['k_nombre'], $p['s_nombre'], $w, $nivel) || $this->casaTexto($p['k_textos'], $p['s_textos'], $w, $nivel)
            || ($casi !== [] && $this->tieneAlguna($p, $casi));
    }

    private function casaNumero(array $p, array $w, int $nivel): bool
    {
        ['c' => $c, 't' => $t] = $w;

        // Tal como se escribió puede ser cualquier parte: el final de un documento
        // también puede empezar por cero.
        if (strlen($c) >= 3 && (str_contains($p['k_doc'], $c) || str_contains($p['k_lis'], $c))) {
            return true;
        }

        // Sin los ceros es el comienzo, que es donde los quita el cruce de las bases.
        if (strlen($t) >= 3) {
            return $c !== $t && (str_contains($p['k_doc'], " {$t}") || str_contains($p['k_lis'], " {$t}"));
        }

        // Una o dos cifras dicen cómo empieza el documento solo si acompañan a una
        // persona o van solas: en «uci 1» son del servicio. En «palacios 3» primero
        // se entiende el servicio.
        return ($nivel >= 2 || ($c === $t && (! $w['serv'] || count($this->palabras) === 1))) && $this->hayPersona($p)
            && str_contains($p['k_doc'], " {$t}");
    }

    /** ¿Lo escrito puede ser de alguien, o son solo palabras de un servicio? «Ana» es lo uno y lo otro. */
    private function hayPersona(array $p): bool
    {
        foreach ($this->palabras as $w) {
            if ($w['tipo'] === 'letras' && (! $w['de_serv'] || str_contains($p['k_nombre'] . ' ', " {$w['t']} "))) {
                return true;
            }
        }

        return count($this->palabras) === 1;
    }

    /** @param  string  $k  las palabras del dato; $s, cómo suenan. Las dos empiezan con un espacio. */
    private function casaTexto(string $k, string $s, array $w, int $nivel): bool
    {
        return str_contains($k, " {$w['t']}")
            || ($nivel >= 2 && strlen($w['t']) >= 3 && ! in_array($w['t'], self::SIGLAS, true) && str_contains($k, $w['t']))
            || ($nivel >= 3 && strlen($w['s']) >= 3 && str_contains($s, " {$w['s']}"));
    }

    private function casaServicio(array $clave, array $w, int $nivel): bool
    {
        $t = $w['t'];

        return match (true) {
            $w['tipo'] === 'numero' => str_contains($clave['k'], " {$t} "),
            $w['tipo'] === 'mixta'  => str_contains($clave['junto'], $t),
            // «rios» es un apellido, no el final de «consultorios».
            $nivel === 1 => str_contains($clave['k'], in_array($t, self::SIGLAS, true) ? " {$t} " : " {$t}"),
            default => (strlen($t) >= 3 && str_contains($clave['k'], $t))
                || ($nivel >= 3 && strlen($w['s']) >= 3 && str_contains($clave['s'], " {$w['s']}"))
                || ($nivel === 4 && $this->casiEn($w['s'], explode(' ', trim($clave['s'])))),
        };
    }

    /** Palabras de los datos a una letra de lo escrito. @return array<int, array<string, true>>  por palabra escrita */
    private function casiIguales(array $pacientes): array
    {
        $vocabulario = [];
        foreach ($pacientes as $p) {
            foreach (explode(' ', trim($p['s_nombre'] . ' ' . $p['s_textos'])) as $palabra) {
                $vocabulario[$palabra] = true;
            }
        }

        return array_map(fn ($w) => $w['tipo'] !== 'letras' ? [] : array_filter(
            $vocabulario,
            fn ($palabra) => $this->casiEn($w['s'], [(string) $palabra]),
            ARRAY_FILTER_USE_KEY
        ), $this->palabras);
    }

    private function tieneAlguna(array $p, array $palabras): bool
    {
        foreach (explode(' ', trim($p['s_nombre'] . ' ' . $p['s_textos'])) as $palabra) {
            if (isset($palabras[$palabra])) {
                return true;
            }
        }

        return false;
    }

    /** ¿Alguna empieza como lo escrito, con una letra de más, de menos, cambiada o en otro orden? */
    private function casiEn(string $escrita, array $palabras): bool
    {
        $n = strlen($escrita);
        if ($n < 5) {
            return false;
        }

        foreach ($palabras as $palabra) {
            if (strlen($palabra) < $n - 1) {
                continue;
            }
            foreach ([$n, $n - 1, $n + 1] as $largo) {
                if (levenshtein($escrita, substr($palabra, 0, $largo)) <= 1) {
                    return true;
                }
            }
            for ($i = 0; $i < $n - 1; $i++) {
                $volteada = $escrita;
                [$volteada[$i], $volteada[$i + 1]] = [$escrita[$i + 1], $escrita[$i]];
                if (str_starts_with($palabra, $volteada)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** ¿El nombre trae lo escrito tal cual, seguido y en el mismo orden? */
    public function seguidas(array $p): bool
    {
        return count($this->palabras) > 1 && str_contains($p['k_nombre'] . ' ', ' ' . implode(' ', $this->escritas()) . ' ');
    }

    /** ¿Este germen o antibiótico es lo que se escribió? Con la misma holgura con que se encontró al paciente. */
    public function menciona(string $texto, int $nivel): bool
    {
        $k = ' ' . self::norm($texto);
        $s = ' ' . self::suena($texto);
        foreach ($this->palabras as $w) {
            if ($w['tipo'] === 'letras' && strlen($w['t']) > 2 && ($this->casaTexto($k, $s, $w, $nivel)
                || ($nivel === 4 && $this->casiEn($w['s'], explode(' ', trim($s)))))) {
                return true;
            }
        }

        return false;
    }

    // ── Textos ──────────────────────────────────────────────────────────

    /** Sin tildes, en minúsculas y con las palabras separadas por un espacio. */
    public static function norm(?string $texto): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii((string) $texto))));
    }

    /** Cómo suena en español: iguala b/v, s/z/c, ll/y, qu/k, g/j, la hache y las letras dobles. */
    public static function suena(?string $texto): string
    {
        return (string) preg_replace(
            ['/h/', '/v/', '/z|c(?=[ei])/', '/ll/', '/qu|c/', '/g(?=[ei])/', '/([a-z])\1+/'],
            ['', 'b', 's', 'y', 'k', 'j', '$1'],
            self::norm($texto)
        );
    }

    /**
     * Lo escrito, partido igual que los datos: «9 083 213», «C.C. 9.083.213», «CC9'083.213»,
     * «E.coli» y «Recien Nacido / Cirena» sirven tal cual.
     *
     * @return string[]
     */
    public static function palabras(string $texto): array
    {
        $t = (string) preg_replace('/\b([chit])\.\s?([cdi])\b\.?/iu', '$1$2 ', mb_substr($texto, 0, 120));
        $t = self::norm(preg_replace('/(?<=\d)[.,\'’](?=\d)/u', '', $t));

        if (preg_match('/\d/', $t)) {
            $t = preg_replace('/\b(?:' . self::ROTULOS . ')\b(?= *(?:\d|(?:' . self::ROTULOS . ')\b))|\b(?:id|cc|hc|lis)$|\b(?:id|cc|hc|lis|ti|ce)(?=\d{3})/', ' ', $t);
            $t = self::norm($t);
        }

        // Un número con espacios es uno solo, también mientras se escribe.
        $t = preg_match('/^\d{1,3}(?: \d{3})*(?: \d{1,3})?$/', $t)
            ? str_replace(' ', '', $t)
            : preg_replace_callback('/\b\d{1,3}(?: \d{3}){2,}\b/', fn ($m) => str_replace(' ', '', $m[0]), $t);

        return array_slice(array_values(array_unique(array_filter(explode(' ', $t), 'strlen'))), 0, 8);
    }

    /** El texto con lo que coincide resaltado, listo para imprimir. */
    public function resaltar(?string $texto, bool $numero = false): HtmlString
    {
        $texto = (string) $texto;

        if ($numero) {
            foreach ($this->palabras as $w) {
                foreach ($w['tipo'] === 'letras' ? [] : [$w['c'], $w['t']] as $t) {
                    $i = stripos($texto, $t);
                    if ($i !== false && (strlen($t) > 2 || $i === 0)) {
                        return self::marcar($texto, $i, strlen($t));
                    }
                }
            }

            return new HtmlString(e($texto));
        }

        $html = '';
        foreach (preg_split('/([^\p{L}\p{N}]+)/u', $texto, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $trozo) {
            $k = self::norm($trozo);
            $mejor = null;
            // Si al quitar tildes cambia el largo, las posiciones no sirven.
            if ($k !== '' && strlen($k) === mb_strlen($trozo)) {
                foreach ($this->palabras as $w) {
                    $i = strpos($k, $w['t']);
                    if ($i !== false && ($i === 0 || strlen($w['t']) >= 3) && ($mejor === null || strlen($w['t']) > $mejor[1])) {
                        $mejor = [$i, strlen($w['t'])];
                    }
                }
            }
            $html .= $mejor === null ? e($trozo) : self::marcar($trozo, ...$mejor);
        }

        return new HtmlString($html);
    }

    private static function marcar(string $texto, int $desde, int $largo): HtmlString
    {
        return new HtmlString(e(mb_substr($texto, 0, $desde)) . '<mark class="r-marca">' . e(mb_substr($texto, $desde, $largo))
            . '</mark>' . e(mb_substr($texto, $desde + $largo)));
    }
}
