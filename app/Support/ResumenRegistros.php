<?php

namespace App\Support;

use App\Models\CasoMicroorganismo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lo que Registros necesita saber de TODOS los pacientes a la vez: en qué
 * servicios estuvo cada uno y qué le falta en cada uno. De aquí salen los
 * conteos de los grupos, las tarjetas y los filtros, y la lista de pacientes.
 *
 * Lo que falta se decide con las mismas reglas de la ficha del paciente
 * (CruceFechas, ProaCursos y visibles()), así que un número siempre coincide
 * con lo que se ve al abrirlo.
 *
 * Calcularlo para todo el hospital toma cerca de un segundo y crece con cada
 * archivo que se sube. Por eso se guarda, y cuando algo cambia se vuelven a
 * calcular solo los pacientes que cambiaron (ver huellas()).
 */
class ResumenRegistros
{
    private const GUARDADO = 'registros.resumen';

    /** Cambiarla si cambia la forma de los datos o una regla: descarta lo guardado. */
    private const VERSION = 4;

    /**
     * Se calcula y se guarda por tandas de números de paciente seguidos: todo
     * junto no cabría en la memoria ni en el tamaño de consulta que traen por
     * defecto PHP y MariaDB.
     */
    private const TANDA = 500;

    /** Columnas de las que depende el resumen de un paciente. */
    private const DE_FICHA = ['id', 'nombre', 'identificador_unico', 'id_historia', 'codigo_lis'];

    private const DE_MUESTRA = ['id', 'paciente_id', 'caso_id', 'ubicacion', 'microorganismo', 'fecha_toma_muestra',
        'registrado', 'identificador_unico'];

    private const DE_ORDEN = ['id', 'paciente_id', 'Servicio', 'Antimicrobiano', 'Fec_Sumistro', 'F_Ingreso', 'huella',
        'Num_Ident', 'Hist_Clinica'];

    /**
     * @param  array<int, string>  $servicios  nombre de cada servicio con pacientes, por su número (ver numero())
     * @param  array<int, array>  $pacientes  por id de paciente (ver paciente())
     */
    private function __construct(public readonly array $servicios, public readonly array $pacientes) {}

    public static function cargar(): self
    {
        self::pedirMemoria();

        $huella = self::huella();
        if ($huella === null) {
            return new self(...self::calcular());
        }

        $indice = Cache::get(self::GUARDADO);
        $marcas = is_array($indice['tandas'] ?? null) ? $indice['tandas'] : [];
        $tandas = self::leer(array_keys($marcas));
        // Dos personas pueden estar guardando a la vez: cada tanda dice de cuál versión es.
        $alDia = ($indice['huella'] ?? null) === $huella && isset($indice['servicios'])
            && array_map(fn ($t) => $t['marca'], $tandas) === $marcas;

        if (! $alDia) {
            [$indice, $tandas] = self::actualizar($huella, $tandas, array_keys($marcas));
        }

        return new self($indice['servicios'], self::juntar($tandas));
    }

    /** Con muchos datos no alcanzan los 128 MB que PHP trae de fábrica, igual que al importar. */
    private static function pedirMemoria(): void
    {
        $tiene = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($tiene > 0 && $tiene < 1 << 30) {
            @ini_set('memory_limit', '1024M');
        }
    }

    // ── Lo guardado ──────────────────────────────────────────────────────

    /** @return array<int, array{marca: string, pacientes: array<int, array>}>  las que se puedan leer */
    private static function leer(array $cuales): array
    {
        $tandas = [];
        foreach ($cuales === [] ? [] : Cache::many(array_map(fn ($t) => self::GUARDADO . '.' . $t, $cuales)) as $clave => $guardada) {
            $pacientes = ! is_array($guardada) ? null
                : @unserialize((string) @gzuncompress((string) base64_decode((string) ($guardada['datos'] ?? ''))), ['allowed_classes' => false]);
            if (is_array($pacientes)) {
                $tandas[(int) substr($clave, strlen(self::GUARDADO) + 1)] = ['marca' => $guardada['marca'] ?? '', 'pacientes' => $pacientes];
            }
        }

        return $tandas;
    }

    /**
     * Calcula los pacientes que cambiaron, deja igual a los demás y lo guarda.
     *
     * @param  int[]  $habia  tandas que estaban guardadas, se hayan podido leer o no
     * @return array{0: array, 1: array}  índice y tandas, como en cargar()
     */
    private static function actualizar(string $huella, array $guardadas, array $habia): array
    {
        $tandas = [];
        $nuevas = [];
        foreach (self::huellas() as $t => $huellas) {
            $antes = $guardadas[$t]['pacientes'] ?? [];
            $siguen = array_filter($antes, fn ($g, $id) => ($huellas[$id] ?? null) === $g['huella'], ARRAY_FILTER_USE_BOTH);
            $marca = md5(implode(',', $huellas));

            if (count($siguen) < count($huellas) || ($guardadas[$t]['marca'] ?? null) !== $marca) {
                foreach (self::deIds(array_keys(array_diff_key($huellas, $siguen))) as $id => $calculado) {
                    $siguen[$id] = ['huella' => $huellas[$id]] + $calculado;
                }
                ksort($siguen);
                $nuevas[] = $t;
            }
            $tandas[$t] = ['marca' => $marca, 'pacientes' => $siguen];
        }

        $indice = [
            'huella'    => $huella,
            'servicios' => self::nombres($tandas),
            'tandas'    => array_map(fn ($t) => $t['marca'], $tandas),
        ];

        try {
            foreach ($nuevas as $t) {
                self::guardar('.' . $t, ['marca' => $tandas[$t]['marca'],
                    'datos' => base64_encode(gzcompress(serialize($tandas[$t]['pacientes']), 1))], now()->addWeek());
            }
            // Una tanda que ya no existe son pacientes que se borraron: no deben quedar guardados.
            foreach (array_diff($habia, array_keys($tandas)) as $t) {
                Cache::forget(self::GUARDADO . '.' . $t);
            }
            // El índice no vence: es lo que dice cuáles tandas hay que borrar.
            self::guardar('', $indice, null);
        } catch (\Throwable $e) {
            // Sin guardarlo todo funciona igual, solo que se vuelve a calcular. El
            // mensaje del error no se anota: trae la consulta, con nombres y documentos.
            Log::warning('No se pudo guardar el resumen de Registros', ['error' => $e::class, 'codigo' => $e->getCode()]);
        }

        return [$indice, $tandas];
    }

    /**
     * Quita lo anterior antes de guardar: en una base restaurada sin la llave de
     * la tabla `cache` quedarían las dos filas y se leería la vieja.
     */
    private static function guardar(string $cual, array $valor, ?\DateTimeInterface $hasta): void
    {
        Cache::forget(self::GUARDADO . $cual);
        Cache::put(self::GUARDADO . $cual, $valor, $hasta);
    }

    /** @return array<int, array>  los que tienen dónde mostrarse, por id */
    private static function juntar(array $tandas): array
    {
        $pacientes = [];
        foreach ($tandas as $tanda) {
            foreach ($tanda['pacientes'] as $id => $guardado) {
                // Sin ningún servicio no hay dónde mostrarlo.
                if ($guardado['paciente'] !== null) {
                    $pacientes[$id] = $guardado['paciente'];
                }
            }
        }

        return $pacientes;
    }

    /**
     * Resumen de cada dato que entra en el cálculo. Si algo cambia, por la
     * pantalla, por un archivo o a mano en la base, la huella es otra.
     * Null si la base no sabe calcularla: entonces no se guarda nada.
     */
    private static function huella(): ?string
    {
        $suma = fn (string $tabla, array $columnas) => '(SELECT COUNT(*) FROM ' . $tabla . ') n_' . $tabla
            . ', (SELECT SUM(' . self::crc($columnas) . ') FROM ' . $tabla . ') s_' . $tabla;

        try {
            $fila = (array) DB::selectOne('SELECT ' . implode(', ', [
                $suma('pacientes', self::DE_FICHA),
                $suma('seguimiento_microbiologico', self::DE_MUESTRA),
                $suma('deta_procedimientos', [...self::DE_ORDEN, 'es_antimicrobiano']),
                $suma('intervenciones_proa', ['id_deta_procedimiento']),
            ]));
        } catch (QueryException) {
            // SQLite, la base de las pruebas, no tiene CRC32 ni MD5.
            return null;
        }

        // La fecha entra porque una orden con fecha futura no cuenta hasta que llega.
        return implode('/', [self::VERSION, DB::connection()->getDatabaseName(), now()->toDateString(), ...array_values($fila)]);
    }

    /**
     * COALESCE: CONCAT_WS se salta los nulos y dos filas distintas podrían dar lo
     * mismo. MD5: con CRC32 solo, el mismo cambio en dos filas se puede anular al sumar.
     */
    private static function crc(array $columnas): string
    {
        return "CRC32(MD5(CONCAT_WS('|', " . implode(', ', array_map(fn ($c) => "COALESCE({$c}, '~')", $columnas)) . ')))';
    }

    /**
     * Lo mismo, pero de cada paciente con muestras u órdenes: dice cuáles cambiaron.
     *
     * @return array<int, array<int, string>>  tanda => id de paciente => huella
     */
    private static function huellas(): array
    {
        $de = [];
        $anotar = function (string $que, iterable $filas) use (&$de) {
            foreach ($filas as $f) {
                $de[$f->id][$que] = $f->n . '-' . $f->s;
            }
        };
        $porPaciente = fn (string $tabla, string $suma) => DB::table($tabla)->whereNotNull('paciente_id')
            ->groupBy('paciente_id')->selectRaw("paciente_id id, COUNT(*) n, SUM({$suma}) s");

        $anotar('m', $porPaciente('seguimiento_microbiologico', self::crc(self::DE_MUESTRA))->get());
        // Una orden del futuro empieza a contar el día que llega, sin que nadie toque la fila.
        $anotar('o', $porPaciente('deta_procedimientos', self::crc(self::DE_ORDEN))->where('es_antimicrobiano', true)
            ->selectRaw('SUM(CASE WHEN Fec_Sumistro > ? THEN 1 ELSE 0 END) futuras', [now()->toDateString()])->get()
            ->each(fn ($f) => $f->s .= '-' . $f->futuras));
        $anotar('i', DB::table('intervenciones_proa')->join('deta_procedimientos', 'deta_procedimientos.id', '=', 'id_deta_procedimiento')
            ->whereNotNull('paciente_id')->groupBy('paciente_id')
            ->selectRaw('paciente_id id, COUNT(*) n, SUM(' . self::crc(['id_deta_procedimiento']) . ') s')->get());

        $tandas = [];
        foreach (DB::table('pacientes')->orderBy('id')->selectRaw('id, 1 n, ' . self::crc(self::DE_FICHA) . ' s')->get() as $f) {
            $suyas = $de[$f->id] ?? [];
            if (isset($suyas['m']) || isset($suyas['o'])) {
                $tandas[intdiv($f->id, self::TANDA)][$f->id] = md5(implode('/', [self::VERSION, $f->s,
                    $suyas['m'] ?? '', $suyas['o'] ?? '', $suyas['i'] ?? '']));
            }
        }

        return $tandas;
    }

    // ── El cálculo ───────────────────────────────────────────────────────

    /** Todo de nuevo, sin usar lo guardado. @return array{0: array<int, string>, 1: array<int, array>} */
    private static function calcular(): array
    {
        $ids = DB::table('pacientes')->orderBy('id')->pluck('id')->all();
        $tandas = array_map(fn ($suyos) => ['pacientes' => self::deIds($suyos)], array_chunk($ids, self::TANDA));

        return [self::nombres($tandas), self::juntar($tandas)];
    }

    /**
     * @param  int[]  $ids
     * @return array<int, array{nombres: array<int, string>, paciente: ?array}>  por id: cómo vienen
     *         escritos sus servicios y su resumen, null si no está en ninguno
     */
    private static function deIds(array $ids): array
    {
        $calculados = [];
        foreach (array_chunk($ids, self::TANDA) as $suyos) {
            $muestras = DB::table('seguimiento_microbiologico')->whereIn('paciente_id', $suyos)
                ->orderByDesc('fecha_toma_muestra')->orderBy('id')->get(self::DE_MUESTRA)->groupBy('paciente_id');
            $ordenes = DB::table('deta_procedimientos')->whereIn('paciente_id', $suyos)->where('es_antimicrobiano', true)
                ->orderBy('Fec_Sumistro')->orderBy('id')->get([...self::DE_ORDEN, 'Nom_Eps'])->groupBy('paciente_id');
            $intervenciones = DB::table('intervenciones_proa')->join('deta_procedimientos', 'deta_procedimientos.id', '=', 'id_deta_procedimiento')
                ->whereIn('paciente_id', $suyos)->pluck('intervenciones_proa.id', 'id_deta_procedimiento');

            foreach (DB::table('pacientes')->whereIn('id', $suyos)->orderBy('id')->get(self::DE_FICHA) as $ficha) {
                $nombres = [];
                $numero = function ($nombre) use (&$nombres): ?int {
                    $nombre = trim((string) $nombre);
                    if ($nombre === '') {
                        return null;
                    }
                    $numero = self::numero($nombre);
                    $nombres[$numero] ??= $nombre;

                    return $numero;
                };
                $p = self::paciente($ficha, $muestras->get($ficha->id, collect()), $ordenes->get($ficha->id, collect()), $intervenciones, $numero);
                $calculados[$ficha->id] = ['nombres' => $nombres, 'paciente' => $p['servicios'] === [] ? null : $p];
            }
        }

        return $calculados;
    }

    /**
     * Número de un servicio. Sale del nombre, no del orden en que aparece, para
     * que siga siendo el mismo cuando solo se recalculan unos pacientes. Dos
     * escrituras del mismo servicio son uno solo, como en la ficha.
     */
    private static function numero(string $nombre): int
    {
        return (int) hexdec(substr(md5(Estandarizador::clave($nombre) ?: mb_strtoupper($nombre)), 0, 15));
    }

    /** Cada servicio con el nombre que tiene en más pacientes. @return array<int, string>  por número */
    private static function nombres(array $tandas): array
    {
        $veces = [];
        foreach ($tandas as $tanda) {
            foreach ($tanda['pacientes'] as $guardado) {
                foreach ($guardado['nombres'] as $numero => $nombre) {
                    $veces[$numero][$nombre] = ($veces[$numero][$nombre] ?? 0) + 1;
                }
            }
        }

        $servicios = [];
        foreach ($veces as $numero => $nombres) {
            ksort($nombres);
            arsort($nombres);
            $servicios[$numero] = (string) array_key_first($nombres);
        }
        asort($servicios);

        return $servicios;
    }

    private static function paciente(object $ficha, Collection $muestras, Collection $ordenes, Collection $intervenciones, callable $numero): array
    {
        $hospitalizaciones = $ordenes->isEmpty() ? [] : CruceFechas::hospitalizaciones($ordenes);

        $m = $muestras->map(fn ($f) => [
            'id'     => (int) $f->id,
            'serv'   => $numero($f->ubicacion),
            'fecha'  => $f->fecha_toma_muestra ? substr($f->fecha_toma_muestra, 0, 10) : null,
            'hosp'   => $hospitalizaciones === [] ? null : CruceFechas::deMuestra($f->fecha_toma_muestra, $hospitalizaciones),
            'ok'     => (bool) $f->registrado,
            'bloque' => CasoMicroorganismo::claveBloque($f),
            'texto'  => trim((string) $f->microorganismo),
        ])->values()->all();

        $o = [];
        foreach ($ordenes as $f) {
            $hosp = CruceFechas::claveDe($f);
            $orden = [
                'serv'  => $numero($f->Servicio),
                'fecha' => $f->Fec_Sumistro ? substr($f->Fec_Sumistro, 0, 10) : null,
                'hosp'  => $hosp !== null && isset($hospitalizaciones[$hosp]) ? $hosp : null,
                'texto' => trim((string) $f->Antimicrobiano),
            ];
            $o[implode('|', $orden)] = $orden;
        }

        $cursos = $ordenes->groupBy(fn ($f) => mb_strtoupper(trim((string) $f->Antimicrobiano), 'UTF-8'))
            ->map(fn ($suyas) => self::completo(ProaCursos::agrupar($suyas, $intervenciones), $intervenciones));

        // El documento puede venir escrito distinto en cada archivo, y la historia
        // clínica a veces solo está en las órdenes.
        $historias = $ordenes->pluck('Hist_Clinica')->filter();
        $documentos = collect([$ficha->identificador_unico, $ficha->id_historia])
            ->merge($muestras->pluck('identificador_unico'))->merge($ordenes->pluck('Num_Ident'))->merge($historias)
            ->map(fn ($d) => strtolower(Identidad::documento($d)))->filter()->unique();

        $nombre = trim((string) $ficha->nombre);
        $textos = BusquedaRegistros::norm(collect($m)->merge($o)->pluck('texto')->unique()->implode(' '));

        $p = [
            'id'        => (int) $ficha->id,
            'nombre'    => $nombre !== '' ? $nombre : 'Sin nombre',
            'doc'       => (string) $ficha->identificador_unico,
            'hc'        => (string) ($ficha->id_historia ?: $historias->last()),
            'lis'       => (string) $ficha->codigo_lis,
            'muestras'  => $m,
            'ordenes'   => array_values($o),
            'servicios' => array_values(array_unique(array_filter([...array_column($m, 'serv'), ...array_column($o, 'serv')], fn ($s) => $s !== null))),
            'med'       => $cursos->count(),
            'med_falta' => $cursos->reject(fn ($completo) => $completo)->count(),
            // Todo empieza con un espacio: « ram» es «una palabra que empieza por ram».
            'k_nombre'  => ' ' . BusquedaRegistros::norm($nombre),
            'k_doc'     => ' ' . $documentos->implode(' '),
            'k_lis'     => ' ' . strtolower(Identidad::documento($ficha->codigo_lis)),
            'k_textos'  => ' ' . $textos,
            's_nombre'  => ' ' . BusquedaRegistros::suena($nombre),
            's_textos'  => ' ' . BusquedaRegistros::suena($textos),
        ];

        return $p + ['en' => self::enServicios($p, $p['servicios'])];
    }

    /**
     * Desde cuándo está y cuántos microorganismos le faltan en cada servicio.
     * Sin `$entra` son todas las fechas, que es lo que ya viene en `en`.
     *
     * @param  int[]  $servicios
     * @return array<int, array{ultima: string, micro: int}>  solo aquellos donde tiene algo del periodo
     */
    public static function enServicios(array $p, array $servicios, ?callable $entra = null): array
    {
        if ($entra === null && isset($p['en'])) {
            return array_intersect_key($p['en'], array_flip($servicios));
        }

        $entra ??= fn () => true;
        $en = [];
        foreach ($servicios as $s) {
            $ultima = self::ultimaEn($p, $s, $entra);
            if ($ultima !== null) {
                $en[$s] = ['ultima' => $ultima, 'micro' => self::microPorRegistrar($p, [$s], $entra)];
            }
        }

        return $en;
    }

    /** Un antibiótico está registrado si cada uno de sus cursos tiene su intervención. */
    public static function completo(array $cursos, Collection $intervenciones): bool
    {
        foreach ($cursos as $curso) {
            if (! $intervenciones->has($curso['representativa']->id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Muestras que se ven al abrir a un paciente en un servicio: las de ese
     * servicio en el periodo y, si una de las hospitalizaciones por las que está
     * ahí (según sus antibióticos) no tiene muestras a la vista, las suyas:
     * primero las de este servicio y, si no hay, las de otros. Son las que
     * explican el antibiótico, y una muestra de otra época en este servicio no
     * puede taparlas.
     *
     * @param  array<int, array{id: int, serv: mixed, hosp: ?string, fecha: ?string}>  $muestras
     * @param  array<int, array{serv: mixed, hosp: ?string, fecha: ?string}>  $ordenes
     * @param  callable(?string): bool  $entra  si una fecha (Y-m-d) está en el periodo
     * @return array<int, array>  las visibles, por id
     */
    public static function visibles(array $muestras, array $ordenes, mixed $servicio, callable $entra): array
    {
        $visibles = [];
        $conMuestra = [];
        foreach ($muestras as $m) {
            if ($m['serv'] === $servicio && $entra($m['fecha'])) {
                $visibles[$m['id']] = $m;
                $conMuestra[(string) $m['hosp']] = true;
            }
        }

        $faltan = [];
        foreach ($ordenes as $o) {
            if ($o['hosp'] !== null && $o['serv'] === $servicio && ! isset($conMuestra[$o['hosp']]) && $entra($o['fecha'])) {
                $faltan[$o['hosp']] = true;
            }
        }

        foreach (array_keys($faltan) as $hosp) {
            $suyas = array_filter($muestras, fn ($m) => $m['hosp'] === (string) $hosp);
            $deAqui = array_filter($suyas, fn ($m) => $m['serv'] === $servicio);
            foreach ($deAqui ?: $suyas as $m) {
                $visibles[$m['id']] = $m;
            }
        }

        return $visibles;
    }

    /** ¿Tiene una muestra o una orden en ese servicio y ese periodo? Es lo que lo pone en la tarjeta. */
    public static function ultimaEn(array $p, int $servicio, callable $entra): ?string
    {
        $ultima = null;
        foreach ([$p['muestras'], $p['ordenes']] as $lista) {
            foreach ($lista as $x) {
                if ($x['serv'] === $servicio && $entra($x['fecha']) && ($ultima === null || (string) $x['fecha'] > $ultima)) {
                    $ultima = (string) $x['fecha'];
                }
            }
        }

        // '' si está ahí pero la fila no trae fecha.
        return $ultima;
    }

    /**
     * Microorganismos sin registrar de un paciente en esos servicios. Un mismo
     * germen en otro servicio cuenta aparte, igual que en la ficha.
     *
     * @param  int[]  $servicios
     * @param  array<int, mixed>  $sin  muestras que no se cuentan, por id
     */
    public static function microPorRegistrar(array $p, array $servicios, callable $entra, array $sin = []): int
    {
        if (! in_array(false, array_column($p['muestras'], 'ok'), true)) {
            return 0;
        }

        $visibles = [];
        foreach ($servicios as $s) {
            $visibles += self::visibles($p['muestras'], $p['ordenes'], $s, $entra);
        }

        $pendientes = [];
        foreach ($visibles as $m) {
            if (! $m['ok'] && ! isset($sin[$m['id']])) {
                $donde = count($servicios) === 1 ? ($m['serv'] === $servicios[0] ? 'aqui' : 'otro') : (string) $m['serv'];
                $pendientes[$m['bloque'] . '|' . $donde] = true;
            }
        }

        return count($pendientes);
    }

    /**
     * Cuántos bloques de microorganismo se ven: uno por caso, y aparte los que se
     * tomaron en otro servicio, igual que en la ficha.
     *
     * @param  array<int, array>  $visibles  las de visibles()
     */
    public static function bloques(array $visibles, int $servicio): int
    {
        return count(array_unique(array_map(fn ($m) => $m['bloque'] . '|' . ($m['serv'] === $servicio ? 'aqui' : 'otro'), $visibles)));
    }

    /** Meses y años con datos, para el filtro de fecha. @return array<int, int[]>  año => meses, lo más reciente primero */
    public function periodos(): array
    {
        $hay = [];
        foreach ($this->pacientes as $p) {
            foreach ([$p['muestras'], $p['ordenes']] as $lista) {
                foreach ($lista as $x) {
                    // Hay fechas mal digitadas en los archivos (año 0202): no son un año para filtrar.
                    if ($x['serv'] !== null && $x['fecha'] !== null && $x['fecha'] >= '2000') {
                        $hay[substr($x['fecha'], 0, 7)] = true;
                    }
                }
            }
        }
        krsort($hay);

        $periodos = [];
        foreach (array_keys($hay) as $mes) {
            $periodos[(int) substr($mes, 0, 4)][] = (int) substr($mes, 5, 2);
        }

        return $periodos;
    }

    /** Índice de un servicio por su nombre, aunque venga con otras mayúsculas o tildes. */
    public function indiceDe(?string $servicio): ?int
    {
        $clave = Estandarizador::clave($servicio);
        foreach ($this->servicios as $i => $nombre) {
            if ($nombre === $servicio || ($clave !== '' && Estandarizador::clave($nombre) === $clave)) {
                return $i;
            }
        }

        return null;
    }
}
