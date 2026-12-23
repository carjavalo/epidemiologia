{{-- Pestañas del módulo y mensajes de la sesión. Recibe $activa y, si aplica, $nAlertas. --}}
@php($q = array_filter(['sede' => request('sede'), 'anio' => request('anio')]))
<nav class="ind-nav">
    <a href="{{ route('indicadores.index', $q) }}" class="{{ $activa === 'tablero' ? 'on' : '' }}">
        <i class="fas fa-table mr-1"></i> Tablero
        @if(!empty($nAlertas))<em>{{ $nAlertas }}</em>@endif
    </a>
    <a href="{{ route('indicadores.captura', $q) }}" class="{{ $activa === 'captura' ? 'on' : '' }}">
        <i class="fas fa-keyboard mr-1"></i> Captura del mes
    </a>
    @can('admin')
        <a href="{{ route('indicadores.configuracion') }}" class="{{ $activa === 'configuracion' ? 'on' : '' }}">
            <i class="fas fa-sliders-h mr-1"></i> Configuración
        </a>
    @endcan
</nav>

@include('servicios.partials.avisos')
