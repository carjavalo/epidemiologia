@extends('adminlte::page')

@section('title', 'Indicadores')

@use('App\Support\Indicadores', 'I')

@php
    $cama = $f['vista'] === 'cama';
    $k = $f['disp'];
    $total = $resumen['total'];
    $etiqueta = I::etiquetaPeriodo($f['periodo'], $f['anio']);
    $base = ['sede' => $f['sede'], 'anio' => $f['anio'], 'periodo' => $f['periodo'], 'vista' => $f['vista'], 'disp' => $f['disp']];
    $todas = request()->boolean('todas');

    // Variación frente al mes anterior, solo cuando se mira un mes.
    $delta = function ($actual, $previo) use ($anterior) {
        if (! $anterior || ! $previo) {
            return '';
        }
        $r = ($actual - $previo) / $previo;

        return ($r >= 0 ? '+' : '−') . number_format(abs($r) * 100, 0) . ' % frente a ' . mb_strtolower(I::MESES[$anterior['mes']]);
    };

    $sitios = implode(' · ', array_map(fn ($s) => \Illuminate\Support\Str::limit($s, 34), $k === 'g'
        ? array_merge($reglas['sitios']['p'] ?? [], $reglas['sitios']['c'] ?? [])
        : ($reglas['sitios'][$k] ?? [])));
@endphp

@section('content_header')
    <div class="d-flex justify-content-between align-items-center flex-wrap" style="gap:10px;">
        <h1 style="font-size:1.6rem;margin-bottom:0;"><i class="fas fa-chart-line mr-2"></i>Indicadores por servicio</h1>
        <a href="{{ route('indicadores.exportar', $base) }}" class="r-btn"><i class="fas fa-file-excel mr-1"></i> Exportar a Excel</a>
    </div>
@stop

@section('content')
    @include('indicadores.partials.nav', ['activa' => 'tablero', 'nAlertas' => count($alertas)])

    <form method="GET" action="{{ route('indicadores.index') }}" class="ind-filtros" id="filtros">
        <div class="ind-seg" role="group" aria-label="Sede">
            @foreach(I::SEDES as $s)
                <label style="margin:0;"><input type="radio" name="sede" value="{{ $s }}" @checked($f['sede'] === $s)><span>{{ $s }}</span></label>
            @endforeach
        </div>
        <label>Año
            <select name="anio">
                @foreach($anios as $a)<option value="{{ $a }}" @selected($a === $f['anio'])>{{ $a }}</option>@endforeach
            </select>
        </label>
        <label>Periodo
            <select name="periodo">
                @foreach(I::MESES as $n => $nombre)
                    <option value="m{{ $n }}" @selected($f['periodo'] === "m$n")>{{ $nombre }}</option>
                @endforeach
                @foreach([1, 2, 3, 4] as $t)
                    <option value="t{{ $t }}" @selected($f['periodo'] === "t$t")>Trimestre {{ $t }}</option>
                @endforeach
                <option value="anual" @selected($f['periodo'] === 'anual')>Año completo</option>
            </select>
        </label>
        <div class="ind-seg" role="group" aria-label="Vista">
            <label style="margin:0;"><input type="radio" name="vista" value="cama" @checked($cama)><span>Días cama</span></label>
            <label style="margin:0;"><input type="radio" name="vista" value="dispositivo" @checked(! $cama)><span>Días dispositivo</span></label>
        </div>
        <label id="campo-disp" @if($cama) hidden @endif>Dispositivo
            <select name="disp">
                @foreach(I::DISPOSITIVOS as $clave => $nombre)
                    <option value="{{ $clave }}" @selected($k === $clave)>{{ $nombre }}</option>
                @endforeach
            </select>
        </label>
        @if($f['sala'])<input type="hidden" name="sala" value="{{ $f['sala'] }}">@endif
        <button type="submit" class="r-btn">Ver</button>
    </form>

    {{-- Cifras clave del periodo --}}
    <div class="ind-kpis">
        @if($cama)
            <div class="ind-kpi"><small>Días cama ocupada</small><strong>{{ I::num($total['o']) }}</strong><span>{{ $delta($total['o'], $anterior['o'] ?? null) ?: $etiqueta }}</span></div>
            <div class="ind-kpi"><small>Ocupación</small><strong>{{ I::pct($total['ocupacion'], 1) }}</strong><span>de {{ I::num($total['d']) }} días cama disponible</span></div>
            <div class="ind-kpi rojo"><small>Infecciones IAAS</small><strong>{{ I::num($total['n']) }}</strong><span>{{ $delta($total['n'], $anterior['n'] ?? null) ?: implode(', ', $reglas['clasificaciones']) }}</span></div>
            <div class="ind-kpi rojo"><small>Tasa por 1.000 días cama</small><strong>{{ I::tasa($total['tasa']) }}</strong><span>@if($anterior && $anterior['tasa'] !== null){{ I::tasa($anterior['tasa']) }} en {{ mb_strtolower(I::MESES[$anterior['mes']]) }}@else infecciones ÷ días cama ocupada × 1.000 @endif</span></div>
        @else
            <div class="ind-kpi"><small>Días {{ mb_strtolower(I::DISPOSITIVOS[$k]) }}</small><strong>{{ I::num($total[$k]) }}</strong><span>{{ $delta($total[$k], $anterior[$k] ?? null) ?: $etiqueta }}</span></div>
            <div class="ind-kpi"><small>Uso del dispositivo</small><strong>{{ I::pct($total['uso_' . $k], 1) }}</strong><span>sobre {{ I::num($total['o']) }} días cama ocupada</span></div>
            <div class="ind-kpi rojo"><small>Infecciones asociadas</small><strong>{{ I::num($total['n' . $k]) }}</strong><span title="{{ $sitios }}">sitio: {{ \Illuminate\Support\Str::limit($sitios, 60) }}</span></div>
            <div class="ind-kpi rojo"><small>Tasa por 1.000 días dispositivo</small><strong>{{ I::tasa($total['tasa_' . $k]) }}</strong><span>@if($anterior && $anterior['tasa_' . $k] !== null){{ I::tasa($anterior['tasa_' . $k]) }} en {{ mb_strtolower(I::MESES[$anterior['mes']]) }}@else infecciones ÷ días dispositivo × 1.000 @endif</span></div>
        @endif
    </div>

    <div class="row">
        <div class="col-xl-8">
            <section class="ind-card">
                <header>
                    <div>
                        <h3>{{ $f['sede'] }} · {{ $etiqueta }}</h3>
                        <p>{{ $cama ? 'Días cama ocupada y disponible, infecciones IAAS y tasa por 1.000 días cama.' : I::DISPOSITIVOS[$k] . ': días, uso e infecciones asociadas.' }} Toque una sala para ver su serie.</p>
                    </div>
                    <a href="{{ route('indicadores.index', $base + ($f['sala'] ? ['sala' => $f['sala']] : []) + ($todas ? [] : ['todas' => 1])) }}" style="font-size:.85rem;">
                        {{ $todas ? 'Ocultar salas sin datos' : 'Mostrar salas sin datos' }}
                    </a>
                </header>
                <div class="ind-scroll">
                    <table class="ind-tabla">
                        <thead>
                            <tr>
                                <th>Sala</th>
                                @if($cama)
                                    <th>Días cama<br>ocupada</th><th>Días cama<br>disponible</th><th>Ocupación</th><th>Infecciones<br>IAAS</th><th>Tasa<br>×1.000</th>
                                @else
                                    <th>Días cama<br>ocupada</th><th>Días<br>dispositivo</th><th>Uso</th><th>Infecciones<br>asociadas</th><th>Tasa<br>×1.000</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($resumen['filas'] as $id => $t)
                                @continue(! $cama && ! $t['sala']->usa_dispositivos)
                                @continue(! $todas && ! $t['hay'])
                                @php($uso = $cama ? $t['ocupacion'] : $t['uso_' . $k])
                                <tr class="{{ $f['sala'] === $id ? 'sel' : '' }}">
                                    <td><a class="sala" href="{{ route('indicadores.index', $base + ($f['sala'] === $id ? [] : ['sala' => $id]) + ($todas ? ['todas' => 1] : [])) }}">{{ $t['sala']->nombre }}</a></td>
                                    <td>{{ I::num($t['o']) }}</td>
                                    <td>{{ I::num($cama ? $t['d'] : $t[$k]) }}</td>
                                    <td>@if($uso !== null)<span class="ind-barra {{ $uso > 1 ? 'alto' : '' }}"><i style="width: {{ min($uso, 1) * 100 }}%"></i></span>@endif<span class="ind-pct">{{ I::pct($uso) }}</span></td>
                                    <td>{{ I::num($cama ? $t['n'] : $t['n' . $k]) }}</td>
                                    <td>{{ I::tasa($cama ? $t['tasa'] : $t['tasa_' . $k]) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            @foreach(array_merge(['total' => ['nombre' => 'Total ' . $f['sede']] + $total], $resumen['grupos']) as $g)
                                @php($uso = $cama ? $g['ocupacion'] : $g['uso_' . $k])
                                <tr>
                                    <td>{{ $g['nombre'] }}</td>
                                    <td>{{ I::num($g['o']) }}</td>
                                    <td>{{ I::num($cama ? $g['d'] : $g[$k]) }}</td>
                                    <td>{{ I::pct($uso) }}</td>
                                    <td>{{ I::num($cama ? $g['n'] : $g['n' . $k]) }}</td>
                                    <td>{{ I::tasa($cama ? $g['tasa'] : $g['tasa_' . $k]) }}</td>
                                </tr>
                            @endforeach
                        </tfoot>
                    </table>
                </div>
            </section>
        </div>

        <div class="col-xl-4">
            <section class="ind-card">
                <header>
                    <div>
                        <h3>{{ $salaSel?->nombre ?? 'Total ' . $f['sede'] }}</h3>
                        <p>{{ $f['anio'] }} mes a mes</p>
                    </div>
                    @if($salaSel)
                        <a href="{{ route('indicadores.index', $base) }}" style="font-size:.85rem;">Ver total de la sede</a>
                    @endif
                </header>
                <div class="cuerpo">
                    @if($cama)
                        <h4 style="font-size:.85rem;font-weight:700;margin:0;">Tasa IAAS por 1.000 días cama</h4>
                        @include('indicadores.partials.barras', ['valores' => array_map(fn ($t) => $t['tasa'], $serie), 'meses' => $meses, 'formato' => 'tasa'])
                        <h4 style="font-size:.85rem;font-weight:700;margin:16px 0 0;">Ocupación</h4>
                        @include('indicadores.partials.barras', ['valores' => array_map(fn ($t) => $t['ocupacion'], $serie), 'meses' => $meses, 'formato' => 'pct'])
                    @else
                        <h4 style="font-size:.85rem;font-weight:700;margin:0;">Tasa por 1.000 días dispositivo</h4>
                        @include('indicadores.partials.barras', ['valores' => array_map(fn ($t) => $t['tasa_' . $k], $serie), 'meses' => $meses, 'formato' => 'tasa'])
                        <h4 style="font-size:.85rem;font-weight:700;margin:16px 0 0;">Uso del dispositivo</h4>
                        @include('indicadores.partials.barras', ['valores' => array_map(fn ($t) => $t['uso_' . $k], $serie), 'meses' => $meses, 'formato' => 'pct'])
                    @endif
                </div>
            </section>

            <section class="ind-card" id="alertas">
                <header>
                    <div>
                        <h3>Alertas</h3>
                        <p>Capturas que faltan, números imposibles e infecciones sin sala.</p>
                    </div>
                </header>
                <ul class="ind-alertas">
                    @forelse($alertas as $a)
                        <li>
                            <span class="ind-chip {{ $a['nivel'] }}">{{ $a['tipo'] }}</span>
                            <b>{{ $a['sala'] }}</b>@if($a['mes']) · {{ I::MESES[$a['mes']] }}@endif
                            <small>{{ $a['detalle'] }}</small>
                        </li>
                    @empty
                        <li><span class="ind-chip ok">Sin alertas</span> Nada que revisar en este periodo.</li>
                    @endforelse
                </ul>
            </section>
        </div>
    </div>
@stop

@section('css')
    @include('indicadores.partials.estilos')
@stop

@section('js')
    <script>
        (function () {
            var form = document.getElementById('filtros');
            var disp = document.getElementById('campo-disp');
            form.addEventListener('change', function (e) {
                if (e.target.name === 'vista') {
                    disp.hidden = e.target.value !== 'dispositivo';
                }
                // Cambiar de sede borra la sala elegida: es de la otra sede.
                if (e.target.name === 'sede') {
                    var sala = form.querySelector('input[name=sala]');
                    if (sala) { sala.remove(); }
                }
                form.submit();
            });
        })();
    </script>
@stop
