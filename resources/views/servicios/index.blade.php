@extends('adminlte::page')

@section('title', 'Servicios')

@section('content_header')
    <div class="d-flex justify-content-between align-items-center flex-wrap" style="gap:10px;">
        <h1 style="font-size:1.6rem;margin-bottom:0;"><i class="fas fa-hospital-alt mr-2"></i>Servicios</h1>
        <a href="{{ route('servicios.create') }}" class="r-btn">
            <i class="fas fa-plus mr-1"></i> Nuevo servicio
        </a>
    </div>
@stop

@section('content')

    @include('servicios.partials.avisos')

    <nav class="srv-tabs" aria-label="Secciones de Servicios">
        <a href="{{ route('servicios.index') }}" class="{{ $vista === 'servicios' ? 'on' : '' }}" @if($vista === 'servicios') aria-current="page" @endif>
            Servicios <b>{{ $catalogo->count() }}</b>
        </a>
        <a href="{{ route('servicios.index', ['vista' => 'textos']) }}" class="{{ $vista === 'textos' ? 'on' : '' }}" @if($vista === 'textos') aria-current="page" @endif>
            Textos que llegan <b>{{ $nTextos }}</b>
            @if($nSinVincular > 0)
                <em>{{ $nSinVincular }} sin vincular</em>
            @endif
        </a>
        <a href="{{ route('servicios.index', ['vista' => 'grupos']) }}" class="{{ $vista === 'grupos' ? 'on' : '' }}" @if($vista === 'grupos') aria-current="page" @endif>
            Grupos y colores <b>{{ $grupos->count() }}</b>
        </a>
    </nav>

    @if($vista !== 'grupos')
        @if($nSinVincular > 0 && $estado !== 'sin')
            <div class="r-aviso r-aviso--adv srv-aviso">
                <i class="fas fa-link"></i>
                <span>
                    <b>{{ $nSinVincular }} {{ $nSinVincular === 1 ? 'texto sin vincular' : 'textos sin vincular' }}</b>
                    Llegaron en un archivo y nadie ha dicho a qué servicio corresponden.
                    {{ $nRegSinVincular === 1 ? 'Es 1 registro' : 'Son ' . number_format($nRegSinVincular, 0, ',', '.') . ' registros' }}.
                </span>
                <a href="{{ route('servicios.index', ['vista' => 'textos', 'estado' => 'sin']) }}" class="r-btn">Vincularlos</a>
            </div>
        @endif
        @if($nRegPendientes > 0)
            <div class="r-aviso r-aviso--info srv-aviso">
                <i class="fas fa-sync-alt"></i>
                <span>
                    <b>{{ number_format($nRegPendientes, 0, ',', '.') }} {{ $nRegPendientes === 1 ? 'registro muestra' : 'registros muestran' }} todavía el texto del archivo</b>
                    Se cargaron antes de vincular {{ $nPorActualizar === 1 ? 'ese texto' : 'esos ' . $nPorActualizar . ' textos' }}, por eso en Registros aparecen con el nombre crudo.
                    @if($estado !== 'actualizar')
                        <a href="{{ route('servicios.index', ['vista' => 'textos', 'estado' => 'actualizar']) }}">Ver cuáles</a>
                    @endif
                </span>
                <form method="POST" action="{{ route('servicios.textos.aplicar') }}" class="m-0"
                      onsubmit="return confirm('Se pondrá el nombre del catálogo en {{ number_format($nRegPendientes, 0, ',', '.') }} registro(s). El texto original se guarda, así que un vínculo se puede corregir después. ¿Continuar?');">
                    @csrf
                    <button type="submit" class="r-btn">Actualizar registros</button>
                </form>
            </div>
        @endif
    @endif

    @includeWhen($vista === 'servicios', 'servicios.partials.catalogo')
    @includeWhen($vista === 'textos', 'servicios.partials.textos')
    @includeWhen($vista === 'grupos', 'servicios.partials.grupos')

    @include('servicios.partials.vincular')
    @includeWhen($vista === 'grupos', 'servicios.partials.grupo-servicios')

    {{-- Quitar un vínculo: lo usan la ventana y la pestaña de textos --}}
    <form method="POST" id="form-quitar-texto" class="d-none">@csrf @method('DELETE')</form>

    @include('servicios.partials.estilos')
@stop

@section('js')
    @include('servicios.partials.script')
@stop
