{{-- Grupo, estado, tipo y fecha. Los números son lo que queda al pulsar cada uno.
     Los campos van fuera del formulario del buscador porque se vuelven a pintar
     con cada resultado; `form` los une a él. --}}
@php
    $f = $tablero->filtros;
    $puestos = $tablero->puestos();
@endphp

{{-- Con un paciente abierto no están los selectores, pero al buscar a otro siguen valiendo. --}}
@foreach(array_merge(['servicio', 'grupo', 'estado', 'ver', 'dias'], $abierto ? ['tipo', 'anio', 'mes'] : []) as $campo)
    @if($f[$campo] !== null)
        <input type="hidden" name="{{ $campo }}" value="{{ $f[$campo] }}" form="registros-buscador">
    @endif
@endforeach

@if(!$abierto)
<div class="rb-filtros">
    @if($grupos = $tablero->opcionesGrupo())
        <div class="rb-renglon" role="group" aria-label="Grupo de servicios">
            <span class="rb-rotulo">Grupo</span>
            <div class="rb-tira">
                @foreach($grupos as $g)
                    <a href="{{ $g['url'] }}" id="grupo-{{ $g['id'] ?? 'todos' }}" data-foco="mismo"
                       class="rb-op rb-op--grupo js-nav {{ $g['activo'] ? 'rb-op--on' : '' }} {{ $g['pacientes'] ? '' : 'rb-op--cero' }}"
                       style="{{ $g['estilo'] }}" title="{{ $g['completa'] }}" @if($g['activo']) aria-current="true" @endif>
                        @if($g['estilo'] !== null)<span class="rb-color" aria-hidden="true"></span>@endif
                        {{ $g['etiqueta'] }}
                        <span class="rb-num" aria-hidden="true">{{ $g['pacientes'] }}</span>
                        <span class="sr-only">, {{ $tablero::cuantos($g['pacientes'], 'paciente') }}</span>
                    </a>
                @endforeach
            </div>
        </div>
    @endif

    <div class="rb-renglon" role="group" aria-label="Estado, tipo y fecha">
        <span class="rb-rotulo">Estado</span>
        <div class="rb-tira">
            @foreach($tablero->opcionesEstado() as $e)
                <a href="{{ $e['url'] }}" id="estado-{{ $e['id'] ?? 'todos' }}" data-foco="mismo"
                   class="rb-op rb-op--estado js-nav {{ $e['activo'] ? 'rb-op--on' : '' }} {{ $e['pacientes'] ? '' : 'rb-op--cero' }}"
                   @if($e['activo']) aria-current="true" @endif>
                    {{ $e['etiqueta'] }}
                    <span class="rb-num" aria-hidden="true">{{ $e['pacientes'] }}</span>
                    <span class="sr-only">, {{ $tablero::cuantos($e['pacientes'], 'paciente') }}</span>
                </a>
            @endforeach
        </div>
        <div class="rb-selectores">
            <select name="tipo" id="filtro-tipo" form="registros-buscador" aria-label="Tipo de registro"
                    class="rb-select js-filtro js-sin-buscador {{ $f['tipo'] ? 'rb-select--on' : '' }}">
                <option value="">Todos los pacientes</option>
                @foreach($tablero::TIPOS as $valor => $etiqueta)
                    <option value="{{ $valor }}" @selected($f['tipo'] === $valor)>{{ $etiqueta }}</option>
                @endforeach
            </select>
            <select name="anio" id="filtro-anio" form="registros-buscador" aria-label="Año"
                    class="rb-select js-filtro js-sin-buscador {{ $f['anio'] ? 'rb-select--on' : '' }}">
                <option value="">Año: todos</option>
                @foreach($aniosDisponibles as $a)
                    <option value="{{ $a }}" @selected($f['anio'] === $a)>{{ $a }}</option>
                @endforeach
                @if($f['anio'] && !in_array($f['anio'], $aniosDisponibles, true))
                    <option value="{{ $f['anio'] }}" selected>{{ $f['anio'] }}</option>
                @endif
            </select>
            <select name="mes" id="filtro-mes" form="registros-buscador" aria-label="Mes"
                    class="rb-select js-filtro js-sin-buscador {{ $f['mes'] ? 'rb-select--on' : '' }}">
                <option value="">Mes: todos</option>
                @foreach($tablero::MESES as $num => $nombre)
                    <option value="{{ $num }}" @selected($f['mes'] === $num)>{{ $nombre }}</option>
                @endforeach
            </select>
            <a href="{{ $tablero->url(['dias' => $f['dias'] ? null : 7, 'anio' => null, 'mes' => null]) }}" id="filtro-dias" data-foco="mismo"
               class="rb-op rb-op--estado js-nav {{ $f['dias'] ? 'rb-op--on' : '' }}" @if($f['dias']) aria-current="true" @endif>Últimos 7 días</a>
            @if(count($puestos))
                <a href="{{ $tablero->urlSinFiltros() }}" id="quitar-filtros" class="rb-enlace js-nav">
                    {{ count($puestos) === 1 ? 'Quitar el filtro' : 'Quitar los ' . count($puestos) . ' filtros' }}</a>
            @endif
        </div>
    </div>
</div>
@endif
