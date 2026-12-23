@extends('adminlte::page')
@section('title', $servicio->nombre)
@section('content_header')
    <div class="d-flex justify-content-between align-items-center flex-wrap">
        <h1 style="font-size:1.6rem;margin-bottom:0;"><i class="fas fa-hospital-alt mr-2"></i>{{ $servicio->nombre }}</h1>
        <a href="{{ route('servicios.edit', $servicio) }}" class="r-btn"><i class="fas fa-edit mr-1"></i> Editar</a>
    </div>
@stop
@section('content')
    <div class="r-ctx" style="position:static;">
        <a href="{{ route('servicios.index') }}" class="r-ctx-volver" title="Volver a servicios"><i class="fas fa-arrow-left"></i></a>
        <div class="r-ctx-tit">
            <span class="r-ctx-ruta"><a href="{{ route('servicios.index') }}">Servicios</a></span>
            <h3>{{ $servicio->nombre }}</h3>
        </div>
        <div class="r-ctx-nums">
            @if($servicio->grupo)
                <span class="r-chip" style="background:{{ $servicio->grupo->color }};color:{{ $servicio->grupo->colorTexto() }};" title="{{ $servicio->grupo->etiqueta(null) }}">{{ $servicio->grupo->nombre ?? 'Solo color' }}</span>
            @else
                <span class="r-chip r-chip--neut">Sin grupo</span>
            @endif
            <span class="r-chip r-chip--neut"><b>{{ number_format($registros, 0, ',', '.') }}</b>&nbsp;{{ $registros === 1 ? 'registro' : 'registros' }}</span>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="r-sec-head r-sec-head--suelta">
                <h4>Cómo llega escrito en los archivos</h4>
            </div>
            @forelse($textos as $t)
                <span class="r-chip r-chip--blanco mr-1 mb-1" style="font-family:ui-monospace,Menlo,monospace;">{{ $t['texto'] }}</span>
            @empty
                <p class="text-muted mb-0">
                    Solo se reconoce cuando llega con su propio nombre.
                </p>
            @endforelse
            <p class="mb-0 mt-3">
                <a href="{{ route('servicios.index', ['abrir' => $servicio->id]) }}"><i class="fas fa-link mr-1"></i>Vincular o quitar textos</a>
            </p>
        </div>
    </div>
@stop
