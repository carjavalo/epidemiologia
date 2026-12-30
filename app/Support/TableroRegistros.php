<?php

namespace App\Support;

use App\Models\ServicioGrupo;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Lo que se ve en Registros con la búsqueda y los filtros puestos: grupos,
 * estados, tarjetas de servicio y pacientes, cada uno con su número.
 *
 * Todo sale de los mismos pares paciente-servicio, así que el número de un
 * botón es siempre lo que aparece al pulsarlo.
 *
 * Filtros (todos se aplican a la vez):
 *   search    texto libre (ver BusquedaRegistros)
 *   grupo     id del grupo de servicios, o «sin» para los que no tienen
 *   servicio  nombre del servicio abierto
 *   estado    ver ESTADOS
 *   tipo      proa | epidemiologia
 *   anio, mes o dias=7
 *   ver       pacientes: la lista en vez de las tarjetas
 */
class TableroRegistros
{
    public const ESTADOS = [
        'pendientes'    => 'Con pendientes',
        'epidemiologia' => 'Falta epidemiología',
        'proa'          => 'Falta PROA',
        'completos'     => 'Completos',
    ];

    public const TIPOS = ['proa' => 'Solo con PROA', 'epidemiologia' => 'Solo epidemiología'];

    public const MESES = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto',
        'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

    /** «Sin grupo», en la dirección y en los conteos. */
    public const SIN_GRUPO = 'sin';

    public const POR_PAGINA = 20;

    /** Pacientes que se adelantan sobre las tarjetas al buscar. */
    public const ADELANTO = 6;

    /** El orden en que van en la dirección. */
    private const PARAMETROS = ['servicio', 'search', 'anio', 'mes', 'dias', 'tipo', 'grupo', 'estado', 'ver'];

    /** @var array<string, string|int|null> */
    public readonly array $filtros;

    public readonly ?int $servicio;

    /** Servicio pedido que ya no existe. */
    public readonly ?string $servicioNoExiste;

    public readonly BusquedaRegistros $busqueda;

    /** @var array<int|string, ServicioGrupo>  por id */
    public readonly array $grupos;

    /** 0 nadie, 1 y 2 coincide, 3 y 4 solo se parece (ver BusquedaRegistros). */
    public readonly int $nivel;

    /** Nadie coincide en el servicio o grupo elegido: lo que se muestra es de los demás. */
    public readonly bool $fuera;

    /** Lo escrito nombra servicios, no personas. */
    public readonly bool $porServicio;

    /** Cuántos coinciden con la búsqueda en lo elegido, sin contar los demás filtros. */
    public readonly int $coinciden;

    /** @var array<int, int|string>  grupo de cada servicio */
    private array $grupoDe = [];

    /** @var array<int, array<int, array{ultima: string, micro: int}>>  paciente => servicio => estado allí, en todo el hospital */
    private array $pares;

    /** @var array<int, array<int, array{ultima: string, micro: int}>>  igual, solo en lo elegido */
    private array $enAmbito;

    /** @var array<int, array<int, array{ultima: string, micro: int}>>  igual, solo los servicios que cumplen el estado */
    private array $conEstado;

    /** @var int[]  pacientes que se muestran, en orden */
    private array $lista;

    /** @var array<int, ?string>  nombre del grupo de cada servicio */
    private array $nombresGrupo;

    /** Lo que coincide en todo el hospital, sin mirar fecha ni estado. */
    private array $todo;

    private string $hoy;

    public function __construct(private ResumenRegistros $resumen, array $pedido)
    {
        $this->hoy = now()->toDateString();
        $this->grupos = ServicioGrupo::with('servicios')->orderBy('orden')->orderBy('nombre')->get()->keyBy('id')->all();
        $deUbicaciones = GruposServicio::deUbicaciones($resumen->servicios);
        foreach ($resumen->servicios as $s => $nombre) {
            $grupo = $deUbicaciones[$nombre]->id ?? null;
            $this->grupoDe[$s] = isset($this->grupos[$grupo]) ? $grupo : self::SIN_GRUPO;
        }

        $f = $this->leer($pedido);
        $this->servicio = $f['servicio'] === null ? null : $resumen->indiceDe($f['servicio']);
        $this->servicioNoExiste = $f['servicio'] !== null && $this->servicio === null ? $f['servicio'] : null;
        // Con un servicio abierto, el grupo es el suyo: no hace falta decirlo aparte.
        $f['servicio'] = $this->servicio === null ? null : $resumen->servicios[$this->servicio];
        $f['grupo'] = $this->servicio === null ? $f['grupo'] : null;
        $this->filtros = $f;

        $this->nombresGrupo = array_map(fn ($g) => $this->grupos[$g]->nombre ?? null, $this->grupoDe);
        $this->busqueda = new BusquedaRegistros((string) $f['search'], $resumen->servicios, $this->nombresGrupo);

        $this->buscar();
    }

    private function leer(array $pedido): array
    {
        $texto = function (string $clave) use ($pedido) {
            $valor = is_scalar($pedido[$clave] ?? null) ? (string) $pedido[$clave] : '';

            // Un enlace de otro programa puede traer las eñes de Windows.
            return trim(mb_check_encoding($valor, 'UTF-8') ? $valor : mb_convert_encoding($valor, 'UTF-8', 'Windows-1252'));
        };
        $entero = fn (string $clave, int $min, int $max) => ctype_digit($texto($clave)) && (int) $texto($clave) >= $min
            && (int) $texto($clave) <= $max ? (int) $texto($clave) : null;
        $uno = fn (string $clave, array $de) => in_array($texto($clave), $de, true) ? $texto($clave) : null;

        $f = [
            'servicio' => $texto('servicio') ?: null,
            // Solo signos («-», «*») no es buscar nada.
            'search'   => BusquedaRegistros::palabras($texto('search')) !== [] ? $texto('search') : null,
            'anio'     => $entero('anio', 1900, 2200),
            'mes'      => $entero('mes', 1, 12),
            'dias'     => $entero('dias', 7, 7),
            'tipo'     => $uno('tipo', array_keys(self::TIPOS)),
            'grupo'    => $uno('grupo', [self::SIN_GRUPO, ...array_map('strval', array_keys($this->grupos))]),
            'estado'   => $uno('estado', array_keys(self::ESTADOS)),
            'ver'      => $uno('ver', ['pacientes']),
        ];
        if ($f['anio'] !== null || $f['mes'] !== null) {
            $f['dias'] = null;
        }

        return $f;
    }

    /** ¿Una fecha (Y-m-d) está en el periodo elegido? Null si no se eligió ninguno. */
    private function entra(): ?\Closure
    {
        ['anio' => $anio, 'mes' => $mes, 'dias' => $dias] = $this->filtros;

        if ($anio === null && $mes === null && $dias === null) {
            return null;
        }

        if ($dias !== null) {
            [$desde, $hasta] = [now()->subDays($dias)->toDateString(), now()->toDateString()];

            return fn (?string $fecha) => $fecha !== null && $fecha >= $desde && $fecha <= $hasta;
        }

        return fn (?string $fecha) => $fecha !== null
            && ($anio === null || (int) substr($fecha, 0, 4) === $anio)
            && ($mes === null || (int) substr($fecha, 5, 2) === $mes);
    }

    // ── Quién aparece ────────────────────────────────────────────────────

    private function buscar(): void
    {
        $ambito = $this->ambito();
        $this->todo = $todo = $this->busqueda->buscar($this->resumen->pacientes);

        // Primero lo que coincide en lo elegido; si allí nadie, lo que coincide en
        // el resto; y solo después los nombres parecidos.
        $aqui = $todo;
        $fuera = false;
        if ($ambito !== null && ! $this->busqueda->vacia()) {
            $aqui = $this->buscarEn($ambito);
            if ($aqui['nivel'] === 0 && $todo['nivel'] > 0) {
                [$aqui, $fuera] = [$todo, true];
            }
        } elseif ($ambito !== null) {
            $aqui['casan'] = $this->recortar($todo['casan'], $ambito);
        }

        $this->fuera = $fuera;
        $this->nivel = $aqui['nivel'];
        $this->porServicio = $aqui['por_servicio'];
        $this->coinciden = count($aqui['casan']);

        $this->pares = $this->pares($todo['casan']);
        $this->enAmbito = $ambito === null || $fuera ? $this->pares : $this->pares($aqui['casan']);

        $this->conEstado = [];
        foreach ($this->enAmbito as $id => $en) {
            if (($cumplen = $this->cumplen($id, $en, $this->filtros['estado'])) !== []) {
                $this->conEstado[$id] = $cumplen;
            }
        }

        $lista = array_keys($this->conEstado);
        $orden = array_map(fn ($id) => $this->orden($id), $lista);
        array_multisort($orden, $lista);
        $this->lista = $lista;
    }

    /** Lo que coincide en unos servicios. Lo menos exacto solo cuenta si en ningún otro hay algo mejor. */
    private function buscarEn(array $ambito): array
    {
        $exacto = $this->todo['nivel'] > 0 && $this->todo['nivel'] < BusquedaRegistros::PARECIDO;

        return $this->busqueda->buscar($this->resumen->pacientes, $ambito, $exacto ? $this->todo['nivel'] : BusquedaRegistros::NIVELES);
    }

    /** @return array<int, int>|null  índices de los servicios elegidos; null son todos */
    private function ambito(): ?array
    {
        return match (true) {
            $this->servicio !== null         => [$this->servicio => $this->servicio],
            $this->filtros['grupo'] !== null => $this->deGrupo($this->filtros['grupo']),
            default => null,
        };
    }

    /** @return array<int, int> */
    private function deGrupo(int|string $grupo): array
    {
        $suyos = array_keys(array_filter($this->grupoDe, fn ($g) => (string) $g === (string) $grupo));

        return array_combine($suyos, $suyos);
    }

    private function recortar(array $casan, array $ambito): array
    {
        return array_filter(array_map(
            fn ($en) => array_values(array_filter($en, fn ($s) => isset($ambito[$s]))), $casan
        ));
    }

    /** Aplica fecha y tipo, y calcula lo que falta en cada servicio. */
    private function pares(array $casan): array
    {
        $entra = $this->entra();
        $tipo = $this->filtros['tipo'];
        $pares = [];

        foreach ($casan as $id => $servicios) {
            $p = $this->resumen->pacientes[$id];
            if ($tipo !== null && ($tipo === 'proa') !== ($p['med'] > 0)) {
                continue;
            }
            $en = ResumenRegistros::enServicios($p, $servicios, $entra);
            if ($en !== []) {
                $pares[$id] = $en;
            }
        }

        return $pares;
    }

    /** ¿Un paciente cumple un estado en un servicio? */
    private function pasa(int $id, array $x, ?string $estado): bool
    {
        $med = $this->resumen->pacientes[$id]['med_falta'] > 0;

        return match ($estado) {
            null            => true,
            'pendientes'    => $x['micro'] > 0 || $med,
            'epidemiologia' => $x['micro'] > 0,
            'proa'          => $med,
            'completos'     => $x['micro'] === 0 && ! $med,
        };
    }

    /**
     * Los servicios donde cumple un estado. El estado es de cada servicio: quien
     * está completo en uno y pendiente en otro aparece en los dos filtros, cada
     * vez en el servicio que toca.
     */
    private function cumplen(int $id, array $en, ?string $estado): array
    {
        return $estado === null ? $en : array_filter($en, fn ($x) => $this->pasa($id, $x, $estado));
    }

    /**
     * Primero quien se llama justo como se escribió; después, los que tienen algo
     * pendiente y lo más reciente. Dentro de un servicio lo pendiente no cuenta:
     * se registra ahí mismo, y si al completar a alguien cambiara de lugar, otros
     * pasarían a una página que ya se revisó y nadie los vería.
     */
    private function orden(int $id, ?bool $completo = null): array
    {
        $en = $this->conEstado[$id] ?? $this->enAmbito[$id] ?? $this->resumen->pacientes[$id]['en'];
        $ultima = '';
        foreach ($en as $x) {
            // Una fecha del futuro es un error de digitación: no lo pone de primero.
            if ($x['ultima'] > $ultima && $x['ultima'] <= $this->hoy) {
                $ultima = $x['ultima'];
            }
        }

        $p = $this->resumen->pacientes[$id];

        return [(int) ! $this->busqueda->seguidas($p), $this->dentro() ? 0 : (int) ($completo ?? $this->cumplen($id, $en, 'pendientes') === []),
            -(int) str_replace('-', '', $ultima), $p['nombre'], $id];
    }

    // ── Números ──────────────────────────────────────────────────────────

    public function total(): int
    {
        return count($this->lista);
    }

    public function conPendientes(): int
    {
        return count(array_filter($this->lista, fn ($id) => $this->cumplen($id, $this->conEstado[$id], 'pendientes') !== []));
    }

    public function conProa(): int
    {
        return count(array_filter($this->lista, fn ($id) => $this->resumen->pacientes[$id]['med'] > 0));
    }

    /**
     * Los grupos para filtrar, con los pacientes que quedan al elegir cada uno.
     *
     * @return array<int, array{id: int|string|null, etiqueta: string, completa: string, estilo: ?string, pacientes: int, activo: bool, url: string}>
     */
    public function opcionesGrupo(): array
    {
        $cuantos = [];
        $todos = 0;
        foreach ($this->pares as $id => $en) {
            $suyos = [];
            foreach ($this->cumplen($id, $en, $this->filtros['estado']) as $s => $x) {
                $suyos[$this->grupoDe[$s]] = true;
            }
            $todos += (int) ($suyos !== []);
            foreach (array_keys($suyos) as $g) {
                $cuantos[$g] = ($cuantos[$g] ?? 0) + 1;
            }
        }

        // Donde nadie coincide exacto, al elegir el grupo se busca con más holgura.
        if (! $this->busqueda->vacia() && $this->todo['nivel'] > 0) {
            $con = [];
            foreach ($this->todo['casan'] as $en) {
                foreach ($en as $s) {
                    $con[$this->grupoDe[$s]] = true;
                }
            }
            foreach (array_diff(array_unique($this->grupoDe), array_keys($con)) as $g) {
                $cuantos[$g] = count(array_filter($this->pares($this->buscarEn($this->deGrupo($g))['casan']),
                    fn ($en, $id) => $this->cumplen($id, $en, $this->filtros['estado']) !== [], ARRAY_FILTER_USE_BOTH));
            }
        }

        $elegido = $this->grupoElegido();

        $opcion = fn ($id, string $etiqueta, string $completa, ?string $estilo, int $n) => [
            'id' => $id, 'etiqueta' => $etiqueta, 'completa' => $completa, 'estilo' => $estilo, 'pacientes' => $n,
            'activo' => $id === null ? $elegido === null : (string) $id === (string) $elegido,
            // Pulsar de nuevo el que está puesto lo quita.
            'url'    => $this->url(['grupo' => (string) $id === (string) $this->filtros['grupo'] ? null : $id, 'servicio' => null]),
        ];

        $opciones = [$opcion(null, 'Todos', 'Todos los servicios', null, $todos)];
        foreach ($this->grupos as $g) {
            $opciones[] = $opcion($g->id, $g->etiqueta(), $g->etiqueta(null), $g->estiloBloque(), $cuantos[$g->id] ?? 0);
        }
        if (in_array(self::SIN_GRUPO, $this->grupoDe, true)) {
            $opciones[] = $opcion(self::SIN_GRUPO, 'Sin grupo', 'Servicios sin grupo', '', $cuantos[self::SIN_GRUPO] ?? 0);
        }

        return count($this->grupos) ? $opciones : [];
    }

    /** @return array<int, array{id: ?string, etiqueta: string, pacientes: int, activo: bool, url: string}> */
    public function opcionesEstado(): array
    {
        $opciones = [];
        foreach ([null => 'Todos'] + self::ESTADOS as $id => $etiqueta) {
            $id = $id === '' ? null : $id;
            $opciones[] = [
                'id' => $id, 'etiqueta' => $etiqueta,
                'pacientes' => count(array_filter($this->enAmbito, fn ($en, $p) => $this->cumplen($p, $en, $id) !== [], ARRAY_FILTER_USE_BOTH)),
                'activo' => $this->filtros['estado'] === $id,
                'url'    => $this->url(['estado' => $this->filtros['estado'] === $id ? null : $id]),
            ];
        }

        return $opciones;
    }

    /**
     * Tarjetas de los servicios que tienen a alguien con estos filtros, por grupo.
     *
     * @return Collection<int, object>  servicio, grupo, pacientes, con_proa, pendientes y url
     */
    public function tarjetas(): Collection
    {
        $cuentas = [];
        foreach ($this->conEstado as $id => $en) {
            foreach ($en as $s => $x) {
                $cuentas[$s] ??= [0, 0, 0];
                $cuentas[$s][0]++;
                $cuentas[$s][1] += (int) ($this->resumen->pacientes[$id]['med'] > 0);
                $cuentas[$s][2] += (int) $this->pasa($id, $x, 'pendientes');
            }
        }

        return collect($cuentas)->map(fn ($n, $s) => (object) [
            'servicio' => $this->resumen->servicios[$s], 'grupo' => $this->grupos[$this->grupoDe[$s]] ?? null,
            'pacientes' => $n[0], 'con_proa' => $n[1], 'pendientes' => $n[2],
            'url' => $this->url(['servicio' => $this->resumen->servicios[$s], 'grupo' => null, 'ver' => null]),
        ])->sort(fn ($a, $b) => [$this->lugar($a->grupo), Estandarizador::clave($a->servicio)]
            <=> [$this->lugar($b->grupo), Estandarizador::clave($b->servicio)])->values();
    }

    /** Lugar del grupo en la lista; los que no tienen van al final. */
    private function lugar(?ServicioGrupo $grupo): int
    {
        $i = $grupo === null ? false : array_search($grupo->id, array_keys($this->grupos), true);

        return $i === false ? PHP_INT_MAX : $i;
    }

    /** Los otros servicios del grupo del que está abierto, para pasar de uno a otro. */
    public function hermanos(): array
    {
        if ($this->servicio === null) {
            return [];
        }

        $cuantos = [];
        foreach ($this->pares as $id => $en) {
            foreach ($this->cumplen($id, $en, $this->filtros['estado']) as $s => $x) {
                $cuantos[$s] = ($cuantos[$s] ?? 0) + 1;
            }
        }
        if (! $this->fuera) {
            $cuantos[$this->servicio] = $this->total();
        }

        $lista = [];
        foreach ($this->deGrupo($this->grupoDe[$this->servicio]) as $s) {
            if (($cuantos[$s] ?? 0) > 0 || $s === $this->servicio) {
                $nombre = $this->resumen->servicios[$s];
                $lista[] = ['servicio' => $nombre, 'pacientes' => $cuantos[$s] ?? 0, 'activo' => $s === $this->servicio,
                    'url' => $this->url(['servicio' => $nombre])];
            }
        }
        usort($lista, fn ($a, $b) => Estandarizador::clave($a['servicio']) <=> Estandarizador::clave($b['servicio']));

        return count($lista) > 1 ? $lista : [];
    }

    /** Grupo que se está viendo: el elegido o el del servicio abierto. */
    public function grupoElegido(): int|string|null
    {
        return $this->servicio !== null ? $this->grupoDe[$this->servicio] : $this->filtros['grupo'];
    }

    public function nombreGrupo(): ?string
    {
        $g = $this->grupoElegido();

        return $g === null ? null : (isset($this->grupos[$g]) ? $this->grupos[$g]->etiqueta() : 'Sin grupo');
    }

    /** Cómo se llama lo que se está viendo: el servicio, el grupo o nada. */
    public function lugarElegido(): ?string
    {
        return $this->filtros['servicio'] ?? $this->nombreGrupo();
    }

    // ── Pacientes ────────────────────────────────────────────────────────

    /** ¿Se está viendo un servicio por dentro? No, si lo buscado no está en él y se muestra lo de otros. */
    public function dentro(): bool
    {
        return $this->servicio !== null && ! $this->fuera;
    }

    public function pagina(?int $pagina = null): LengthAwarePaginator
    {
        $pagina = min(max(1, $pagina ?? 1), max(1, (int) ceil($this->total() / self::POR_PAGINA)));
        $filas = array_map(fn ($id) => $this->fila($id), array_slice($this->lista, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA));

        return new LengthAwarePaginator(collect($filas), $this->total(), self::POR_PAGINA, $pagina,
            ['path' => route('registros.index'), 'pageName' => 'pag', 'query' => $this->parametros()]);
    }

    /** @return array<int, array>  los primeros, para adelantarlos sobre las tarjetas */
    public function primeros(): array
    {
        // Por uno más no vale la pena mandar a otra pantalla.
        $n = $this->total() <= self::ADELANTO + 1 ? $this->total() : self::ADELANTO;

        return array_map(fn ($id) => $this->fila($id), array_slice($this->lista, 0, $n));
    }

    /** El único paciente de la lista, si lo escrito es su documento completo. */
    public function unicoPorDocumento(): ?int
    {
        $doc = strtolower(Identidad::documento($this->filtros['search']));

        return $this->total() === 1 && strlen($doc) >= 5
            && in_array($doc, explode(' ', trim($this->resumen->pacientes[$this->lista[0]]['k_doc'])), true)
            ? $this->lista[0] : null;
    }

    /** Lo que muestra la fila de un paciente en la lista. */
    private function fila(int $id): array
    {
        $p = $this->resumen->pacientes[$id];
        $en = $this->conEstado[$id];
        $abre = $this->servicioDe($en);
        $entra = $this->entra() ?? fn () => true;
        $ultimo = null;
        $porTexto = null;

        // Lo último en estos servicios y esta fecha; si se encontró por otro
        // germen o antibiótico, ese también se dice.
        foreach (['Muestra' => $p['muestras'], 'Orden' => $p['ordenes']] as $que => $lista) {
            foreach ($lista as $x) {
                $x = ['que' => $que, 'texto' => $x['texto'], 'fecha' => $x['fecha'],
                    'servicio' => $x['serv'] === null || isset($en[$x['serv']]) ? null : $this->resumen->servicios[$x['serv']],
                    'aqui' => isset($en[$x['serv'] ?? -1]) && $entra($x['fecha'])];
                if ($x['aqui'] && ($ultimo === null || $x['fecha'] > $ultimo['fecha'])) {
                    $ultimo = $x;
                }
                if ($x['texto'] !== '' && $this->busqueda->menciona($x['texto'], $this->nivel)
                    && ($porTexto === null || [$x['aqui'], $x['fecha']] > [$porTexto['aqui'], $porTexto['fecha']])) {
                    $porTexto = $x;
                }
            }
        }

        $otros = array_diff($p['servicios'], [$abre]);

        return $this->falta($p, array_keys($en)) + [
            'id' => $id, 'nombre' => $p['nombre'], 'doc' => $p['doc'], 'hc' => $p['hc'], 'lis' => $p['lis'],
            'servicio' => $this->resumen->servicios[$abre],
            'grupo'    => $this->grupos[$this->grupoDe[$abre]] ?? null,
            'tambien'  => array_values(array_map(fn ($s) => $this->resumen->servicios[$s], $otros)),
            'ultimo'   => $ultimo,
            'coincide' => $this->filtros['search'] !== null ? $porTexto : null,
            'cabecera' => $this->dentro() ? $this->cabecera($id, $abre) : null,
            'por_texto' => $porTexto !== null && ! $this->busqueda->menciona($ultimo['texto'] ?? '', $this->nivel) ? $porTexto : null,
            'url'      => $this->urlFicha($id, $abre),
        ];
    }

    /** Lo mismo que dice arriba la ficha del paciente en ese servicio, sin tener que abrirla. */
    private function cabecera(int $id, int $s): array
    {
        $p = $this->resumen->pacientes[$id];
        $entra = $this->entraEn($p, $s);
        $visibles = ResumenRegistros::visibles($p['muestras'], $p['ordenes'], $s, $entra);

        return [
            'nombre' => $p['nombre'], 'doc' => $p['doc'], 'hc' => $p['hc'], 'lis' => $p['lis'],
            'micros' => ResumenRegistros::bloques($visibles, $s),
            'micro_falta' => ResumenRegistros::microPorRegistrar($p, [$s], $entra),
            'meds' => $p['med'], 'med_falta' => $p['med_falta'],
            'sin_micro' => $p['muestras'] === [],
            'sin_relacionar' => in_array(null, array_column($p['muestras'], 'fecha'), true)
                || array_filter($p['ordenes'], fn ($o) => $o['serv'] === $s && $o['hosp'] === null) !== [],
            'otros' => $this->otros($id, $s, $visibles),
        ];
    }

    /** Los demás servicios de un paciente y lo que le falta en cada uno. */
    private function otros(int $id, int $s, array $visibles): array
    {
        $p = $this->resumen->pacientes[$id];

        return array_values(array_map(fn ($o) => [
            'servicio' => $this->resumen->servicios[$o],
            // Las que ya se ven aquí se registran aquí.
            'micro'    => ResumenRegistros::microPorRegistrar($p, [$o], $this->entraEn($p, $o), $visibles),
            'url'      => $this->urlFicha($id, $o),
        ], array_diff($p['servicios'], [$s])));
    }

    /**
     * Qué le falta a un paciente en esos servicios.
     *
     * @return array{micro: int, antibioticos: int, med: int, estado: string, completo: bool, detalle: string, solo: ?string}
     */
    private function falta(array $p, array $servicios): array
    {
        $entra = $this->entra() ?? fn () => true;
        $micro = ResumenRegistros::microPorRegistrar($p, $servicios, $entra);
        $med = $p['med_falta'];
        // «Completo» es de lo que se está viendo: si le falta en otra parte, se dice.
        $enOtro = $micro + $med === 0
            && ResumenRegistros::microPorRegistrar($p, array_values(array_diff($p['servicios'], $servicios)), $entra) > 0;

        return [
            'micro' => $micro, 'med' => $med, 'antibioticos' => $p['med'], 'completo' => $micro + $med === 0,
            'estado' => match (true) {
                $micro > 0 && $med > 0 => 'Faltan las dos',
                $micro > 0 => 'Falta epidemiología',
                $med > 0   => 'Falta PROA',
                default    => 'Completo',
            },
            'detalle' => implode(', ', array_filter([
                $micro > 0 ? $micro . ' ' . ($micro === 1 ? 'microorganismo' : 'microorganismos') : '',
                $med > 0 ? $med . ' ' . ($med === 1 ? 'antibiótico' : 'antibióticos') : '',
                $enOtro ? 'Le falta en otro servicio' : '',
            ])),
            'solo' => $p['med'] === 0 ? 'epidemiologia' : ($p['muestras'] === [] ? 'proa' : null),
        ];
    }

    /** Servicio en que se abre un paciente: donde le falta algo y, si no, el más reciente. */
    private function servicioDe(array $en): int
    {
        uasort($en, fn ($a, $b) => [$b['micro'] > 0, $b['ultima']] <=> [$a['micro'] > 0, $a['ultima']]);

        return array_key_first($en);
    }

    // ── Un paciente abierto ──────────────────────────────────────────────

    /**
     * Dónde queda un paciente dentro de lo que se está viendo.
     *
     * @return ?array{servicio: string, grupo: ?ServicioGrupo, hc: string, entra: \Closure, otra_fecha: ?array, otros: array,
     *         lugar: ?int, anterior: ?string, siguiente: ?string, volver: string}
     *         null si no está en ningún servicio
     */
    public function abrir(int $id, ?string $en = null): ?array
    {
        $p = $this->resumen->pacientes[$id] ?? null;
        if ($p === null) {
            return null;
        }

        $pedido = $this->resumen->indiceDe($en ?? $this->filtros['servicio'] ?? '');
        $s = match (true) {
            in_array($pedido, $p['servicios'], true) => $pedido,
            isset($this->enAmbito[$id])              => $this->servicioDe($this->conEstado[$id] ?? $this->enAmbito[$id]),
            default => $this->servicioDe($p['en']),
        };

        $i = array_search($id, $this->lista, true);
        if ($i === false) {
            // Ya no cumple el filtro (se acaba de completar) o se llegó por un
            // enlace: se sigue con el que venía después.
            $suyo = $this->orden($id, false);
            $sigue = count(array_filter($this->lista, fn ($otro) => $this->orden($otro) < $suyo));
            [$anterior, $siguiente] = [$this->lista[$sigue - 1] ?? null, $this->lista[$sigue] ?? null];
        } else {
            [$anterior, $siguiente] = [$this->lista[$i - 1] ?? null, $this->lista[$i + 1] ?? null];
        }
        $enlace = fn (?int $otro) => $otro === null ? null : $this->urlFicha($otro, $this->servicioDe($this->conEstado[$otro]));

        $pagina = $i === false ? 1 : intdiv($i, self::POR_PAGINA) + 1;
        $adelantado = $this->filtros['search'] !== null && $this->servicio === null && $this->filtros['ver'] === null;

        $entra = $this->entraEn($p, $s);
        $visibles = ResumenRegistros::visibles($p['muestras'], $p['ordenes'], $s, $entra);
        $escondidas = count(array_diff_key(ResumenRegistros::visibles($p['muestras'], $p['ordenes'], $s, fn () => true), $visibles));

        return [
            'servicio' => $this->resumen->servicios[$s],
            'grupo'    => $this->grupos[$this->grupoDe[$s]] ?? null,
            'hc'       => $p['hc'],
            'entra'    => $entra,
            // La ficha solo muestra las del periodo elegido: que se sepa que hay más.
            'otra_fecha' => $escondidas === 0 ? null : ['periodo' => $this->periodo(), 'muestras' => $escondidas,
                'url' => $this->url(['paciente' => $id, 'en' => $this->resumen->servicios[$s], 'anio' => null, 'mes' => null, 'dias' => null])],
            'otros'    => $this->otros($id, $s, $visibles),
            'lugar'     => $i === false ? null : $i + 1,
            'anterior'  => $enlace($anterior),
            'siguiente' => $enlace($siguiente),
            'volver'    => $this->url(['pag' => $pagina > 1 && ! $adelantado ? $pagina : null]) . '#paciente-' . $id,
        ];
    }

    /** La fecha elegida; si allí no tiene nada de esa fecha, todas: una ficha vacía no diría por qué. */
    private function entraEn(array $p, int $servicio): \Closure
    {
        $entra = $this->entra();

        return $entra === null || ResumenRegistros::ultimaEn($p, $servicio, $entra) === null ? fn () => true : $entra;
    }

    /**
     * Los que se abrieron de últimos, con el nombre que tienen ahora.
     *
     * @param  array<int, string>  $ids  id de paciente => servicio
     */
    public function recientes(array $ids): array
    {
        $lista = [];
        foreach ($ids as $id => $servicio) {
            $s = $this->resumen->indiceDe($servicio);
            $p = $this->resumen->pacientes[$id] ?? null;
            if ($p !== null && in_array($s, $p['servicios'], true)) {
                $lista[] = ['nombre' => $p['nombre'], 'doc' => $p['doc'], 'servicio' => $servicio, 'url' => $this->urlFicha($id, $s)];
            }
        }

        return $lista;
    }

    // ── Direcciones y avisos ─────────────────────────────────────────────

    /** Los filtros puestos, para la dirección. */
    public function parametros(array $cambios = []): array
    {
        $todos = $cambios + $this->filtros;
        $orden = array_merge(array_flip(self::PARAMETROS), $todos);

        return array_filter(array_intersect_key($orden, $todos), fn ($v) => $v !== null);
    }

    public function url(array $cambios = []): string
    {
        return route('registros.index', $this->parametros($cambios));
    }

    private function urlFicha(int $id, int $servicio): string
    {
        $nombre = $this->resumen->servicios[$servicio];

        return $this->url(['paciente' => $id, 'en' => $nombre === $this->filtros['servicio'] ? null : $nombre]);
    }

    /** Los filtros que esconden pacientes, dichos en palabras (sin la búsqueda ni el lugar). */
    public function puestos(): array
    {
        return array_values(array_filter([
            self::ESTADOS[$this->filtros['estado']] ?? null,
            self::TIPOS[$this->filtros['tipo']] ?? null,
            $this->periodo(),
        ]));
    }

    private function periodo(): ?string
    {
        ['anio' => $anio, 'mes' => $mes, 'dias' => $dias] = $this->filtros;

        return match (true) {
            $dias !== null => "Últimos {$dias} días",
            $mes !== null  => self::MESES[$mes] . ($anio ? " de {$anio}" : ', cualquier año'),
            $anio !== null => "Año {$anio}",
            default => null,
        };
    }

    /**
     * Qué se está viendo, en palabras.
     *
     * @return array{titulo: string, nota: string, vacio: bool, quitar: bool}  quitar: ofrecer quitar los filtros
     */
    public function encabezado(): array
    {
        $q = $this->filtros['search'];
        $lugar = $this->lugarElegido();
        $total = $this->total();
        $pac = fn (int $n) => self::cuantos($n, 'paciente');
        $enLugar = $lugar === null || $this->fuera ? '' : " en {$lugar}";
        $parecido = $this->nivel >= BusquedaRegistros::PARECIDO;

        if ($total === 0) {
            [$titulo, $nota] = match (true) {
                $this->coinciden === 0 && $q !== null => ["Ningún paciente coincide con «{$q}»",
                    'Prueba con otro apellido o con una parte del documento'],
                $this->coinciden === 0 && $lugar !== null => ["Ningún paciente en {$lugar}",
                    ($this->grupos[$this->grupoElegido()] ?? null)?->servicios->isEmpty() ? 'Este grupo todavía no tiene servicios' : ''],
                $this->coinciden === 0 => ['Todavía no hay pacientes', 'Aparecen al importar microbiología o PROA'],
                $q !== null => ['Los filtros esconden a ' . $pac($this->coinciden), ($this->coinciden === 1 ? 'Coincide' : 'Coinciden')
                    . " con «{$q}»" . ($this->fuera ? ' en otros servicios' : $enLugar)],
                default => ["Ningún paciente{$enLugar} cumple los filtros", ''],
            };

            return ['titulo' => $titulo, 'nota' => $nota, 'vacio' => true, 'quitar' => $this->coinciden > 0 && $this->puestos() !== []];
        }

        $faltan = $this->conPendientes();
        $servicios = $this->servicio === null ? self::cuantos($this->tarjetas()->count(), 'servicio') : '';
        $cuenta = implode(', ', array_filter([
            $servicios,
            $pac($total),
            $this->filtros['estado'] !== null ? '' : ($faltan > 0 ? self::cuantos($faltan, 'con pendientes', 'con pendientes') : 'todo completo'),
        ]));

        [$titulo, $nota] = match (true) {
            $q === null => [$lugar ?? 'Todos los servicios', $cuenta],
            $this->fuera => ["Nadie coincide en {$lugar}", $pac($total) . ($parecido ? ' con algo parecido'
                : ($total === 1 ? ' coincide' : ' coinciden')) . ' en otros servicios'],
            // Lo parecido puede ser el apellido, un germen, un antibiótico o el servicio.
            $parecido => ["Nada aparece como «{$q}»", $this->porServicio && $this->servicio === null
                ? "{$servicios} con un nombre parecido{$enLugar}, " . $pac($total) : $pac($total) . " con algo parecido{$enLugar}"],
            $this->porServicio && $this->servicio === null => ["{$servicios} con «{$q}»" . $enLugar, $cuenta],
            default => [$pac($total) . " con «{$q}»" . $enLugar, $faltan > 0 && $this->filtros['estado'] === null
                ? self::cuantos($faltan, 'con pendientes', 'con pendientes') : ''],
        };

        $escondidos = $q !== null ? $this->coinciden - $total : 0;
        if ($escondidos > 0) {
            $nota = implode('. ', array_filter([$nota, 'Los filtros esconden a ' . ($escondidos === 1 ? 'otro más' : "otros {$escondidos}")]));
        }

        return ['titulo' => $titulo, 'nota' => $nota, 'vacio' => false, 'quitar' => $escondidos > 0 && $this->puestos() !== []];
    }

    /** Deja la búsqueda y el lugar; quita lo demás. */
    public function urlSinFiltros(): string
    {
        return $this->url(['anio' => null, 'mes' => null, 'dias' => null, 'tipo' => null, 'estado' => null]);
    }

    /** Si nadie tiene todas las palabras, cuántos hay con cada una. */
    public function ideas(): array
    {
        $palabras = array_filter($this->busqueda->escritas(), fn ($w) => strlen($w) > 2);
        if ($this->nivel > 0 || count($palabras) < 2) {
            return [];
        }

        $ideas = [];
        foreach (array_slice($palabras, 0, 4) as $w) {
            $n = count($this->pares((new BusquedaRegistros($w, $this->resumen->servicios, $this->nombresGrupo))->buscar($this->resumen->pacientes)['casan']));
            if ($n > 0) {
                $ideas[] = ['texto' => $w, 'pacientes' => $n,
                    'url' => $this->url(['search' => $w, 'servicio' => null, 'grupo' => null, 'estado' => null])];
            }
        }

        return $ideas;
    }

    public static function cuantos(int $n, string $uno, ?string $varios = null): string
    {
        return number_format($n, 0, ',', '.') . ' ' . ($n === 1 ? $uno : ($varios ?? Str::plural($uno)));
    }
}
