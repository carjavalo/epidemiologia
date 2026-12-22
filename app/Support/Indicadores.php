<?php

namespace App\Support;

use App\Models\IndicadorMensual;
use App\Models\IndicadorRegla;
use App\Models\IndicadorSala;
use App\Models\IndicadorServicio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cálculo de los indicadores que llevaban las hojas «DIAS CAMA OCUPADA_CAMA
 * DISPONIBLE» y «DIAS DISPOSITIVO».
 *
 * Qué entra:
 *   - Digitado (indicador_mensual): días cama ocupada y disponible, días de
 *     catéter urinario, ventilador, PICC y CVC, por sala y mes.
 *   - Camas instaladas (indicador_capacidades): si no se digitaron los días
 *     cama disponible, se calculan sumando las camas vigentes de cada día.
 *   - Infecciones: se cuentan en seguimiento_microbiologico por sala y mes.
 *     IAAS = clasificación marcada en las reglas. Infección por dispositivo =
 *     IAAS cuyo sitio es el del dispositivo (25, 33, 19 PICC, 19 CVC).
 *
 * Qué sale (siempre sumando numeradores y denominadores antes de dividir, para
 * grupos, trimestres y años):
 *   ocupación          = días cama ocupada / días cama disponible
 *   tasa IAAS          = infecciones / días cama ocupada × 1.000
 *   uso del dispositivo = días dispositivo / días cama ocupada
 *   tasa por dispositivo = infecciones del dispositivo / días dispositivo × 1.000
 *   central global     = PICC + CVC
 */
class Indicadores
{
    public const SEDES = ['Cali', 'Cartago'];

    public const MESES = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio',
        7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
    ];

    /** Grupos de totales de las hojas. Una sala puede estar en varios. */
    public const GRUPOS = [
        'uci_adulto'  => 'UCI adulto',
        'uci_todas'   => 'Todas las UCI',
        'ucin'        => 'UCIN',
        'hosp_adulto' => 'Hospitalización adultos',
        'urgencias'   => 'Urgencias',
        'huv'         => 'HUV sin UCI ni UCIN (Medisun)',
    ];

    /** Dispositivos digitados: clave corta => campo de indicador_mensual. */
    public const CAMPOS_DISPOSITIVO = [
        'u' => 'dias_urinario',
        'v' => 'dias_ventilador',
        'p' => 'dias_picc',
        'c' => 'dias_cvc',
    ];

    /** Lo que se puede ver en el tablero de dispositivos. 'g' = PICC + CVC. */
    public const DISPOSITIVOS = [
        'g' => 'Catéter central global (PICC + CVC)',
        'u' => 'Catéter urinario',
        'v' => 'Ventilación mecánica',
        'p' => 'Catéter PICC',
        'c' => 'Catéter venoso central',
    ];

    /**
     * Valores de clasificacion_texto y el par tipo/clasificación que los
     * produce (misma tabla que calcularClasificacionTexto). El par sirve para
     * contar registros a los que todavía no se les calculó el texto.
     */
    public const CLASIFICACIONES = [
        'Infección'                      => ['1', '3'],
        'Infección sin Mios'             => ['1', '5'],
        'Infección Polimicrobiano'       => ['1', '6'],
        'Complicación'                   => ['1', '7'],
        'Infección Previa'               => null,
        'No Cumple Criterios'            => null,
        'Colonización Intrahospitalaria' => ['1', '1'],
        'Contaminado Intrahospitalaria'  => ['1', '2'],
        'Infección Extrahospitalaria'    => ['2', '3'],
        'Colonización Extrahospitalaria' => ['2', '1'],
        'Contaminado Extrahospitalaria'  => ['2', '2'],
        'No aplica'                      => null,
    ];

    /**
     * Reglas por defecto: las mismas de las hojas. Se cambian en la pantalla
     * de configuración (tabla indicador_reglas).
     */
    public const REGLAS = [
        // Casillas de la hoja de días cama: hoy marcadas «Infección» e «Infección sin Mios».
        'clasificaciones' => ['Infección', 'Infección sin Mios'],
        // fecha_toma_muestra | fecha_dx_infeccion (si falta, usa la de toma de muestra).
        'fecha'           => 'fecha_toma_muestra',
        // registro = cada fila cuenta (como la hoja) | caso = cada caso una vez.
        'unidad'          => 'registro',
        // Sitio de infección de cada dispositivo (textos del catálogo SITIO).
        'sitios'          => [
            'u' => ['25. Infeccion Sintomática del Tracto Urinario con Sonda'],
            'v' => ['33. Neumonia Asociada a Ventilador 1 - 2 - 3'],
            'p' => ['19. Infeccion del otros Torrente Sanguineo Linea Vascular - PICC'],
            'c' => ['19. Infeccion del Torrente Sanguineo Linea Vascular - CVC'],
        ],
    ];

    private array $reglas;

    /** Conteos de infecciones ya hechos, por año. */
    private array $infecciones = [];

    /** Sala de cada texto de ubicación ya resuelto. */
    private array $salaPorUbicacion = [];

    private ?array $mapaServicios = null;

    public function __construct(?array $reglas = null)
    {
        $this->reglas = $reglas ?? self::reglas();
    }

    /** Reglas vigentes: las guardadas encima de las por defecto. */
    public static function reglas(): array
    {
        $reglas = self::REGLAS;
        $guardadas = IndicadorRegla::pluck('valor', 'clave')->all();

        foreach ($reglas as $clave => $defecto) {
            if (! array_key_exists($clave, $guardadas) || $guardadas[$clave] === null) {
                continue;
            }
            $reglas[$clave] = $clave === 'sitios'
                ? array_merge($defecto, (array) $guardadas[$clave])
                : $guardadas[$clave];
        }

        return $reglas;
    }

    // ── Formato para las vistas ─────────────────────────────────────────

    public static function num(int|float|null $v): string
    {
        return $v === null ? '—' : number_format($v, 0, ',', '.');
    }

    public static function pct(?float $v, int $decimales = 0): string
    {
        return $v === null ? '—' : number_format($v * 100, $decimales, ',', '.') . ' %';
    }

    public static function tasa(?float $v): string
    {
        return $v === null ? '—' : number_format($v, 1, ',', '.');
    }

    // ── Periodos ─────────────────────────────────────────────────────────

    /** Meses de un periodo: m1..m12, t1..t4 o anual. */
    public static function meses(string $periodo): array
    {
        if (preg_match('/^m(1[0-2]|[1-9])$/', $periodo, $m)) {
            return [(int) $m[1]];
        }
        if (preg_match('/^t([1-4])$/', $periodo, $m)) {
            $i = ((int) $m[1] - 1) * 3 + 1;

            return [$i, $i + 1, $i + 2];
        }

        return range(1, 12);
    }

    public static function etiquetaPeriodo(string $periodo, int $anio): string
    {
        $meses = self::meses($periodo);

        if (count($meses) === 1) {
            return self::MESES[$meses[0]] . ' ' . $anio;
        }
        if (count($meses) === 3) {
            return 'Trimestre ' . (intdiv($meses[0] - 1, 3) + 1) . ' · ' . $anio;
        }

        return 'Año ' . $anio;
    }

    // ── Camas ───────────────────────────────────────────────────────────

    /** Camas vigentes de una sala en una fecha (null si no hay vigencia). */
    public static function camasVigentes(Collection $vigencias, Carbon|string $fecha): ?int
    {
        $dia = $fecha instanceof Carbon ? $fecha->format('Y-m-d') : substr($fecha, 0, 10);
        $camas = null;

        foreach ($vigencias->sortBy(fn ($v) => $v->vigente_desde->format('Y-m-d')) as $v) {
            if ($v->vigente_desde->format('Y-m-d') > $dia) {
                break;
            }
            $camas = $v->camas;
        }

        return $camas;
    }

    /**
     * Días cama disponible de un mes: la suma de las camas vigentes de cada
     * día. Con un solo valor en el mes es camas × días (10 × 31 = 310); si las
     * camas cambian a mitad de mes, cada parte cuenta con las suyas.
     */
    public static function diasDisponibles(Collection $vigencias, int $anio, int $mes): ?int
    {
        if ($vigencias->isEmpty()) {
            return null;
        }

        $inicio = Carbon::create($anio, $mes, 1)->startOfDay();
        $orden = $vigencias
            ->map(fn ($v) => [$v->vigente_desde->format('Y-m-d'), (int) $v->camas])
            ->sortBy(fn ($v) => $v[0])
            ->values()
            ->all();

        $total = 0;
        $alguno = false;

        for ($d = 0; $d < $inicio->daysInMonth; $d++) {
            $dia = $inicio->copy()->addDays($d)->format('Y-m-d');
            $camas = null;
            foreach ($orden as [$desde, $n]) {
                if ($desde > $dia) {
                    break;
                }
                $camas = $n;
            }
            if ($camas !== null) {
                $total += $camas;
                $alguno = true;
            }
        }

        return $alguno ? $total : null;
    }

    // ── Datos por sala y mes ─────────────────────────────────────────────

    /**
     * Lo digitado, lo calculado y lo contado de cada sala activa de una sede,
     * mes por mes.
     *
     * Claves de cada mes:
     *   capturado  hay fila en indicador_mensual
     *   o          días cama ocupada
     *   d          días cama disponible (digitado o, si el mes tiene captura, calculado)
     *   d_calc     días cama disponible según las camas instaladas
     *   u v p c    días de urinario, ventilador, PICC y CVC
     *   n          infecciones IAAS
     *   nu nv np nc infecciones de cada dispositivo
     *
     * @return array<int, array{sala: IndicadorSala, meses: array<int, array>}>
     */
    public function mensual(string $sede, int $anio): array
    {
        $salas = IndicadorSala::with('capacidades')->deSede($sede)->where('activo', true)->get();
        $capturas = IndicadorMensual::whereIn('sala_id', $salas->pluck('id'))
            ->where('anio', $anio)
            ->get()
            ->groupBy('sala_id');
        $infecciones = $this->infecciones($anio)['salas'];

        $datos = [];

        foreach ($salas as $sala) {
            $porMes = ($capturas[$sala->id] ?? collect())->keyBy('mes');
            $meses = [];

            for ($m = 1; $m <= 12; $m++) {
                $c = $porMes[$m] ?? null;
                $calc = self::diasDisponibles($sala->capacidades, $anio, $m);
                $inf = $infecciones[$sala->id][$m] ?? [];

                $meses[$m] = [
                    'capturado' => $c !== null,
                    'o'         => $c?->dias_cama_ocupada,
                    // Los disponibles solo cuentan en meses con captura: un mes
                    // sin digitar no debe bajar la ocupación del año.
                    'd'         => $c ? ($c->dias_cama_disponible ?? $calc) : null,
                    'd_calc'    => $calc,
                    'u'         => $c?->dias_urinario,
                    'v'         => $c?->dias_ventilador,
                    'p'         => $c?->dias_picc,
                    'c'         => $c?->dias_cvc,
                    'n'         => $inf['n'] ?? 0,
                    'nu'        => $inf['u'] ?? 0,
                    'nv'        => $inf['v'] ?? 0,
                    'np'        => $inf['p'] ?? 0,
                    'nc'        => $inf['c'] ?? 0,
                ];
            }

            $datos[$sala->id] = ['sala' => $sala, 'meses' => $meses];
        }

        return $datos;
    }

    /** Suma los meses pedidos de varias salas y calcula las tasas. */
    public static function sumar(iterable $salas, array $meses): array
    {
        $t = array_fill_keys(['o', 'd', 'n', 'u', 'v', 'p', 'c', 'nu', 'nv', 'np', 'nc'], 0);
        $t['hay'] = false;

        foreach ($salas as $s) {
            foreach ($meses as $m) {
                $x = $s['meses'][$m];
                foreach (['o', 'd', 'n', 'u', 'v', 'p', 'c', 'nu', 'nv', 'np', 'nc'] as $k) {
                    $t[$k] += (int) ($x[$k] ?? 0);
                }
                if ($x['capturado'] || $x['n'] > 0) {
                    $t['hay'] = true;
                }
            }
        }

        return self::metricas($t);
    }

    /** Agrega central global, ocupación, tasas y usos a unas sumas. */
    public static function metricas(array $t): array
    {
        $t['g'] = $t['p'] + $t['c'];
        $t['ng'] = $t['np'] + $t['nc'];
        $t['ocupacion'] = $t['d'] > 0 ? $t['o'] / $t['d'] : null;
        $t['tasa'] = $t['o'] > 0 ? $t['n'] / $t['o'] * 1000 : null;

        foreach (array_keys(self::DISPOSITIVOS) as $k) {
            $t['uso_' . $k] = $t['o'] > 0 ? $t[$k] / $t['o'] : null;
            $t['tasa_' . $k] = $t[$k] > 0 ? $t['n' . $k] / $t[$k] * 1000 : null;
        }

        return $t;
    }

    /**
     * Filas por sala, totales por grupo y total de la sede para un periodo.
     */
    public static function resumen(array $mensual, array $meses): array
    {
        $filas = [];
        foreach ($mensual as $id => $s) {
            $filas[$id] = ['sala' => $s['sala']] + self::sumar([$s], $meses);
        }

        $grupos = [];
        foreach (self::GRUPOS as $clave => $nombre) {
            $miembros = array_filter($mensual, fn ($s) => $s['sala']->enGrupo($clave));
            if ($miembros) {
                $grupos[$clave] = ['nombre' => $nombre, 'salas' => count($miembros)] + self::sumar($miembros, $meses);
            }
        }

        return [
            'filas'  => $filas,
            'grupos' => $grupos,
            'total'  => self::sumar($mensual, $meses),
        ];
    }

    /** Serie de los 12 meses de una sala, o de toda la sede si no se indica. */
    public static function serie(array $mensual, ?int $salaId = null): array
    {
        $seleccion = $salaId !== null && isset($mensual[$salaId]) ? [$mensual[$salaId]] : $mensual;
        $serie = [];

        for ($m = 1; $m <= 12; $m++) {
            $serie[$m] = self::sumar($seleccion, [$m]);
        }

        return $serie;
    }

    // ── Infecciones ─────────────────────────────────────────────────────

    /**
     * Infecciones del año por sala y mes, y las que no caen en ninguna sala.
     *
     * @return array{salas: array<int, array<int, array<string,int>>>, sin_sala: array<string, array<int,int>>}
     */
    public function infecciones(int $anio): array
    {
        if (isset($this->infecciones[$anio])) {
            return $this->infecciones[$anio];
        }

        $vacio = ['salas' => [], 'sin_sala' => []];
        $textos = array_values(array_intersect(array_keys(self::CLASIFICACIONES), (array) $this->reglas['clasificaciones']));

        if ($textos === []) {
            return $this->infecciones[$anio] = $vacio;
        }

        $fecha = $this->reglas['fecha'] === 'fecha_dx_infeccion'
            ? 'COALESCE(fecha_dx_infeccion, fecha_toma_muestra)'
            : 'fecha_toma_muestra';
        $mes = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%m', $fecha) AS INTEGER)"
            : "MONTH($fecha)";
        // Un caso puede tener varias muestras, incluso con servicios o sitios
        // escritos distinto; con unidad «caso» se trae la llave del caso y se
        // cuenta una vez por sala y mes más abajo. caso_id*2 e id*2+1 no chocan.
        $porCaso = $this->reglas['unidad'] === 'caso';
        $llave = $porCaso ? 'COALESCE(caso_id * 2, id * 2 + 1)' : '0';

        $pares = array_values(array_filter(array_map(fn ($t) => self::CLASIFICACIONES[$t], $textos)));

        $filas = DB::table('seguimiento_microbiologico')
            ->selectRaw("ubicacion, sitio, $mes AS mes, $llave AS k, COUNT(*) AS n")
            ->whereRaw("$fecha >= ? AND $fecha < ?", [sprintf('%04d-01-01', $anio), sprintf('%04d-01-01', $anio + 1)])
            ->where(function ($w) use ($textos, $pares) {
                $w->whereIn('clasificacion_texto', $textos);
                if ($pares !== []) {
                    // Registros sin texto calculado: se reconocen por tipo + clasificación.
                    $w->orWhere(function ($x) use ($pares) {
                        $x->where(fn ($y) => $y->whereNull('clasificacion_texto')->orWhere('clasificacion_texto', ''))
                            ->where(function ($y) use ($pares) {
                                foreach ($pares as [$tipo, $clasificacion]) {
                                    $y->orWhere(fn ($z) => $z->where('tipo', $tipo)->where('clasificacion', $clasificacion));
                                }
                            });
                    });
                }
            })
            ->groupBy(array_merge(['ubicacion', 'sitio', DB::raw($mes)], $porCaso ? [DB::raw($llave)] : []))
            ->get();

        $sitios = [];
        foreach (array_keys(self::CAMPOS_DISPOSITIVO) as $k) {
            foreach ((array) ($this->reglas['sitios'][$k] ?? []) as $texto) {
                $sitios[Estandarizador::clave($texto)][] = $k;
            }
        }

        $salas = [];
        $sinSala = [];
        $vistos = [];
        // Por registro suma todo; por caso, solo la primera vez que el caso
        // aparece en ese lugar (sala o servicio sin sala, mes y dispositivo).
        $sumar = function (string $donde, int $n, string $k) use ($porCaso, &$vistos): int {
            if (! $porCaso) {
                return $n;
            }
            if (isset($vistos[$donde][$k])) {
                return 0;
            }
            $vistos[$donde][$k] = true;

            return 1;
        };

        foreach ($filas as $f) {
            $m = (int) $f->mes;
            $n = (int) $f->n;
            $k = (string) $f->k;
            if ($m < 1 || $m > 12 || $n === 0) {
                continue;
            }

            $sala = $this->salaDe($f->ubicacion);

            if ($sala === null) {
                $texto = trim((string) $f->ubicacion) !== '' ? trim((string) $f->ubicacion) : '(sin servicio)';
                $sinSala[$texto][$m] = ($sinSala[$texto][$m] ?? 0) + $sumar("s|$texto|$m", $n, $k);
                continue;
            }

            $salas[$sala][$m]['n'] = ($salas[$sala][$m]['n'] ?? 0) + $sumar("$sala|$m", $n, $k);

            $claveSitio = Estandarizador::clave(Estandarizador::aplicar(Estandarizador::SITIO, $f->sitio));
            foreach ($sitios[$claveSitio] ?? [] as $d) {
                $salas[$sala][$m][$d] = ($salas[$sala][$m][$d] ?? 0) + $sumar("$sala|$m|$d", $n, $k);
            }
        }

        ksort($sinSala);

        return $this->infecciones[$anio] = ['salas' => $salas, 'sin_sala' => $sinSala];
    }

    /**
     * Sala de una ubicación: primero se estandariza con las equivalencias de
     * servicio (los nombres crudos de producción) y luego se busca su clave en
     * el mapeo servicio → sala.
     */
    public function salaDe(?string $ubicacion): ?int
    {
        $ubicacion = trim((string) $ubicacion);

        if ($ubicacion === '') {
            return null;
        }
        if (array_key_exists($ubicacion, $this->salaPorUbicacion)) {
            return $this->salaPorUbicacion[$ubicacion];
        }

        $this->mapaServicios ??= IndicadorServicio::pluck('sala_id', 'clave')->all();
        $estandar = Estandarizador::aplicar(Estandarizador::SERVICIO, $ubicacion);

        $sala = $this->mapaServicios[Estandarizador::clave($estandar)]
            ?? $this->mapaServicios[Estandarizador::clave($ubicacion)]
            ?? null;

        return $this->salaPorUbicacion[$ubicacion] = $sala !== null ? (int) $sala : null;
    }

    // ── Alertas ─────────────────────────────────────────────────────────

    /**
     * Lo que conviene revisar en el periodo: capturas que faltan, números
     * imposibles e infecciones que no caen en ninguna sala.
     *
     * @return array<int, array{tipo: string, nivel: string, sala: string, mes: ?int, detalle: string}>
     */
    public function alertas(int $anio, array $meses, array $mensual): array
    {
        $hoy = Carbon::today();
        $alertas = [];

        foreach ($meses as $m) {
            // Meses que todavía no terminan no tienen por qué estar capturados.
            if ($anio > $hoy->year || ($anio === $hoy->year && $m >= $hoy->month)) {
                continue;
            }

            $algunaCaptura = collect($mensual)->contains(fn ($s) => $s['meses'][$m]['capturado']);
            if (! $algunaCaptura) {
                $alertas[] = $this->alerta('Mes sin captura', 'info', 'Toda la sede', $m,
                    'Ninguna sala tiene datos digitados para este mes.');
                continue;
            }

            foreach ($mensual as $s) {
                $x = $s['meses'][$m];
                $sala = $s['sala']->nombre;

                if (($x['d_calc'] ?? 0) > 0 && ! $x['o']) {
                    $alertas[] = $this->alerta('Falta días cama ocupada', 'adv', $sala, $m,
                        'Tiene camas instaladas (' . number_format($x['d_calc'], 0, ',', '.') . ' días cama disponibles) y no tiene días cama ocupada.');
                }
                if ($x['o'] && $x['d'] && $x['o'] > $x['d']) {
                    $alertas[] = $this->alerta('Ocupación sobre 100 %', 'err', $sala, $m,
                        number_format($x['o'], 0, ',', '.') . ' días ocupados de ' . number_format($x['d'], 0, ',', '.') . ' disponibles.');
                }
                if ($x['n'] > 0 && ! $x['o']) {
                    $alertas[] = $this->alerta('Infecciones sin días cama', 'err', $sala, $m,
                        $x['n'] . ' infección(es) contadas sin días cama ocupada: la tasa no se puede calcular.');
                }
                foreach (['u' => 'urinario', 'v' => 'ventilador'] as $k => $nombre) {
                    if ($x['o'] && ($x[$k] ?? 0) > $x['o']) {
                        $alertas[] = $this->alerta('Dispositivo mayor que estancia', 'err', $sala, $m,
                            "Días de $nombre (" . number_format($x[$k], 0, ',', '.') . ') mayores que los días cama ocupada (' . number_format($x['o'], 0, ',', '.') . ').');
                    }
                }
                foreach (['u', 'v', 'p', 'c'] as $k) {
                    if ($x['n' . $k] > 0 && ! $x[$k]) {
                        $alertas[] = $this->alerta('Infección sin días dispositivo', 'adv', $sala, $m,
                            $x['n' . $k] . ' infección(es) de ' . mb_strtolower(self::DISPOSITIVOS[$k]) . ' sin días dispositivo digitados.');
                    }
                }
            }
        }

        foreach ($this->infecciones($anio)['sin_sala'] as $texto => $porMes) {
            $n = array_sum(array_intersect_key($porMes, array_flip($meses)));
            if ($n > 0) {
                $alertas[] = $this->alerta('Servicio sin sala', 'adv', $texto, null,
                    "$n infección(es) IAAS del periodo tienen este servicio y no entran en ninguna sala. Asígnelo en Configuración.");
            }
        }

        return $alertas;
    }

    private function alerta(string $tipo, string $nivel, string $sala, ?int $mes, string $detalle): array
    {
        return compact('tipo', 'nivel', 'sala', 'mes', 'detalle');
    }
}
