@extends('adminlte::page')

@section('title', 'Captura de indicadores')

@use('App\Support\Indicadores', 'I')

@php
    $cerrado = $cierre !== null;
    $columnas = [
        'dias_cama_ocupada'    => 'Días cama ocupada',
        'dias_cama_disponible' => 'Días cama disponible',
        'dias_urinario'        => 'Urinario',
        'dias_ventilador'      => 'Ventilador',
        'dias_picc'            => 'PICC',
        'dias_cvc'             => 'CVC',
    ];
    $mesQ = ['sede' => $f['sede'], 'anio' => $f['anio'], 'mes' => $mes];
@endphp

@section('content_header')
    <h1 style="font-size:1.6rem;margin-bottom:0;"><i class="fas fa-keyboard mr-2"></i>Captura del mes</h1>
@stop

@section('content')
    @include('indicadores.partials.nav', ['activa' => 'captura'])

    <form method="GET" action="{{ route('indicadores.captura') }}" class="ind-filtros" id="filtros">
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
        <label>Mes
            <select name="mes">
                @foreach(I::MESES as $n => $nombre)<option value="{{ $n }}" @selected($n === $mes)>{{ $nombre }}</option>@endforeach
            </select>
        </label>
        <button type="submit" class="r-btn">Ver</button>
    </form>

    @if($cerrado)
        <div class="r-aviso r-aviso--info">
            <i class="fas fa-lock"></i>
            <span>
                <b>{{ I::MESES[$mes] }} {{ $f['anio'] }} está cerrado</b>
                Lo cerró {{ $cierre->usuario?->usuario ?? $cierre->usuario?->name ?? 'un usuario' }} el {{ $cierre->created_at?->format('d/m/Y H:i') }}. Para cambiar datos, un administrador debe reabrirlo.
            </span>
        </div>
    @endif

    <section class="ind-card">
        <header>
            <div>
                <h3>{{ $f['sede'] }} · {{ I::MESES[$mes] }} {{ $f['anio'] }}</h3>
                <p>Lo mismo que se digitaba en las hojas. Las infecciones las cuenta la app desde seguimiento microbiológico.</p>
            </div>
            <div class="d-flex" style="gap:8px;">
                @if(! $cerrado)
                    <form method="POST" action="{{ route('indicadores.cerrar') }}" style="margin:0;">
                        @csrf
                        @foreach($mesQ as $n => $v)<input type="hidden" name="{{ $n }}" value="{{ $v }}">@endforeach
                        <button type="submit" class="ind-btn-sec">
                            <i class="fas fa-lock mr-1"></i> Cerrar mes
                        </button>
                    </form>
                @else
                    @can('admin')
                        <form method="POST" action="{{ route('indicadores.reabrir') }}" style="margin:0;">
                            @csrf @method('DELETE')
                            @foreach($mesQ as $n => $v)<input type="hidden" name="{{ $n }}" value="{{ $v }}">@endforeach
                            <button type="submit" class="r-btn"><i class="fas fa-lock-open mr-1"></i> Reabrir mes</button>
                        </form>
                    @endcan
                @endif
            </div>
        </header>
        <div class="cuerpo">
            @php
                $hayDatos = $filas->contains(fn ($fila) => $fila['registro'] !== null);
                $nombreAnterior = I::MESES[$anterior['mes']] . ($anterior['anio'] !== $f['anio'] ? ' ' . $anterior['anio'] : '');
                $nombreSiguiente = I::MESES[$siguiente['mes']] . ($siguiente['anio'] !== $f['anio'] ? ' ' . $siguiente['anio'] : '');
            @endphp

            {{-- Mes vacío: ofrecer arrancar con los datos del mes anterior --}}
            @if(! $hayDatos && ! $cerrado && $anterior['con_datos'])
                <form method="POST" action="{{ route('indicadores.captura.copiar') }}" class="r-aviso r-aviso--info ind-copiar-vacio">
                    @csrf
                    <input type="hidden" name="sede" value="{{ $f['sede'] }}">
                    <input type="hidden" name="anio" value="{{ $anterior['anio'] }}">
                    <input type="hidden" name="mes" value="{{ $anterior['mes'] }}">
                    <i class="fas fa-copy"></i>
                    <span>
                        <b>{{ I::MESES[$mes] }} todavía no tiene datos</b>
                        Puedes empezar con los mismos datos de {{ $nombreAnterior }} y corregir solo lo que cambió.
                    </span>
                    <button type="submit" class="r-btn" style="margin-left:auto;flex:0 0 auto;white-space:nowrap;">
                        <i class="fas fa-copy mr-1"></i> Copiar {{ $nombreAnterior }}
                    </button>
                </form>
            @endif

            {{-- Mes con datos: copiarlo al mes siguiente, todo o un grupo de salas --}}
            @if($hayDatos)
                <details class="ind-copiar" @if($errors->has('grupo')) open @endif>
                    <summary><i class="fas fa-copy mr-1"></i> Copiar estos datos a {{ $nombreSiguiente }}</summary>
                    @if($siguiente['cerrado'])
                        <p class="ind-copiar-nota">{{ $nombreSiguiente }} está cerrado: un administrador debe reabrirlo para copiarle datos.</p>
                    @else
                        <form method="POST" action="{{ route('indicadores.captura.copiar') }}" class="ind-copiar-form"
                              onsubmit="return !this.reemplazar.checked || confirm('Las salas que ya tienen datos en {{ $nombreSiguiente }} quedarán con los de {{ I::MESES[$mes] }}. ¿Continuar?');">
                            @csrf
                            @foreach($mesQ as $n => $v)<input type="hidden" name="{{ $n }}" value="{{ $v }}">@endforeach
                            <label>Salas
                                <select name="grupo">
                                    <option value="">Todas</option>
                                    @foreach(I::GRUPOS as $clave => $nombreGrupo)
                                        <option value="{{ $clave }}">{{ $nombreGrupo }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="ind-copiar-check">
                                <input type="checkbox" name="reemplazar" value="1"> Reemplazar las salas que ya tengan datos en {{ $nombreSiguiente }}
                            </label>
                            <button type="submit" class="r-btn"><i class="fas fa-copy mr-1"></i> Copiar a {{ $nombreSiguiente }}</button>
                        </form>
                        <p class="ind-copiar-nota">Sin «Reemplazar», solo se llenan las salas que en {{ $nombreSiguiente }} están vacías. Las copias quedan marcadas con la etiqueta «copia» hasta que alguien las edite.</p>
                    @endif
                </details>
            @endif

            <div class="ind-leyenda">
                <span><i class="fas fa-paste mr-1"></i> Puede pegar un bloque copiado de Excel en cualquier casilla: se reparte hacia la derecha y hacia abajo.</span>
                <span>Días cama disponible vacío = camas instaladas × días del mes (el número gris).</span>
                <span><span class="ind-chip ok">Verde</span> lo pone la app.</span>
            </div>

            <form method="POST" action="{{ route('indicadores.captura.guardar') }}" id="form-captura">
                @csrf
                @foreach($mesQ as $n => $v)<input type="hidden" name="{{ $n }}" value="{{ $v }}">@endforeach

                <div class="ind-scroll">
                    <table class="ind-tabla ind-cap">
                        <thead>
                            <tr>
                                <th>Sala</th>
                                <th>Camas<br>instaladas</th>
                                @foreach($columnas as $titulo)<th>{{ $titulo }}</th>@endforeach
                                <th>Infecciones<br>IAAS</th>
                                <th>Infecciones por<br>dispositivo</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($filas as $r => $fila)
                                @php
                                    $sala = $fila['sala'];
                                    $reg = $fila['registro'];
                                    $partes = [];
                                    foreach (['u' => 'Urin.', 'v' => 'Vent.', 'p' => 'PICC', 'c' => 'CVC'] as $kd => $etq) {
                                        if (($fila['inf'][$kd] ?? 0) > 0) {
                                            $partes[] = $etq . ' ' . $fila['inf'][$kd];
                                        }
                                    }
                                @endphp
                                <tr>
                                    <td>
                                        {{ $sala->nombre }}
                                        @if($reg?->fuente === 'hoja')<span class="ind-chip neut" title="Importado de la hoja de Google">hoja</span>@endif
                                        @if($reg?->fuente === 'copia')<span class="ind-chip neut" title="Copiado del mes anterior; todavía nadie lo ha corregido">copia</span>@endif
                                    </td>
                                    <td class="auto">{{ $fila['camas'] ?? '—' }}</td>
                                    @foreach(array_keys($columnas) as $c => $campo)
                                        @if(in_array($campo, ['dias_urinario', 'dias_ventilador', 'dias_picc', 'dias_cvc'], true) && ! $sala->usa_dispositivos)
                                            <td class="na">no aplica</td>
                                        @else
                                            <td>
                                                <input type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off"
                                                       name="filas[{{ $sala->id }}][{{ $campo }}]"
                                                       id="c-{{ $sala->id }}-{{ $campo }}"
                                                       aria-label="{{ $sala->nombre }}: {{ $columnas[$campo] }}"
                                                       value="{{ old("filas.{$sala->id}.{$campo}", $reg?->{$campo}) }}"
                                                       @if($campo === 'dias_cama_disponible' && $fila['d_calc'] !== null) placeholder="{{ $fila['d_calc'] }}" @endif
                                                       data-r="{{ $r }}" data-c="{{ $c }}" @disabled($cerrado)>
                                            </td>
                                        @endif
                                    @endforeach
                                    <td class="auto">{{ $fila['inf']['n'] ?? 0 }}</td>
                                    <td class="auto" style="font-size:.78rem;">
                                        {{ $partes === [] ? '0' : implode(' · ', $partes) }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @unless($cerrado)
                    <div class="d-flex align-items-center mt-3" style="gap:12px;">
                        <button type="submit" class="r-btn"><i class="fas fa-save mr-1"></i> Guardar</button>
                        <span id="pendientes" style="font-size:.85rem;color:var(--r-muted);"></span>
                    </div>
                @endunless
            </form>
        </div>
    </section>
@stop

@section('css')
    @include('indicadores.partials.estilos')
@stop

@section('js')
    <script>
        (function () {
            var filtros = document.getElementById('filtros');
            filtros.addEventListener('change', function () { filtros.submit(); });

            var form = document.getElementById('form-captura');
            var aviso = document.getElementById('pendientes');
            var cambios = 0;

            function marcar(input) {
                if (!input.classList.contains('cambio')) {
                    input.classList.add('cambio');
                    cambios++;
                    if (aviso) { aviso.textContent = cambios + (cambios === 1 ? ' casilla cambiada sin guardar.' : ' casillas cambiadas sin guardar.'); }
                }
            }

            form.addEventListener('input', function (e) {
                if (e.target.matches('input[data-r]')) {
                    e.target.value = e.target.value.replace(/[^0-9]/g, '');
                    marcar(e.target);
                }
            });

            // Pegar un bloque de Excel: filas separadas por salto de línea y
            // columnas por tabulador. Se reparte desde la casilla donde se pega.
            form.addEventListener('paste', function (e) {
                var inicio = e.target;
                if (!inicio.matches('input[data-r]')) { return; }
                var texto = (e.clipboardData || window.clipboardData).getData('text');
                if (!/[\t\n]/.test(texto.replace(/\s+$/, ''))) { return; }
                e.preventDefault();

                var r0 = +inicio.dataset.r, c0 = +inicio.dataset.c;
                texto.replace(/\r/g, '').replace(/\n+$/, '').split('\n').forEach(function (linea, i) {
                    linea.split('\t').forEach(function (valor, j) {
                        var celda = form.querySelector('input[data-r="' + (r0 + i) + '"][data-c="' + (c0 + j) + '"]');
                        if (celda && !celda.disabled) {
                            celda.value = valor.replace(/[^0-9]/g, '');
                            marcar(celda);
                        }
                    });
                });
            });

            window.addEventListener('beforeunload', function (e) {
                if (cambios > 0 && !form.dataset.enviando) { e.preventDefault(); e.returnValue = ''; }
            });
            form.addEventListener('submit', function () { form.dataset.enviando = '1'; });
        })();
    </script>
@stop
