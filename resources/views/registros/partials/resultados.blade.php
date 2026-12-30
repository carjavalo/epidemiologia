{{-- Lo que se encontró: los pacientes de un servicio en bloques, la lista de
     pacientes de varios, las tarjetas de servicios o las dos últimas. --}}
@php
    $f = $tablero->filtros;
    $dentro = $tablero->dentro();
    $enLista = $dentro || $f['ver'] === 'pacientes';
    // Al buscar a una persona van primero los pacientes; si lo escrito es un servicio, sus tarjetas.
    $adelanto = !$enLista && $f['search'] !== null && !$tablero->porServicio && $tablero->total() > 0;
    $tarjetas = $enLista ? collect() : $tablero->tarjetas();
    $porGrupo = $f['search'] === null && $f['grupo'] === null;
@endphp

@if(count($recientes))
    <nav class="rb-recientes" aria-label="Los últimos que abriste">
        <span>Los últimos que abriste</span>
        @foreach($recientes as $r)
            <a href="{{ $r['url'] }}" class="js-nav" data-foco="ficha" title="{{ $r['servicio'] }}">{{ $r['nombre'] }}</a>
        @endforeach
    </nav>
@endif

@if($enLista && $pacientesPaginados->isNotEmpty())
    @if($dentro)
        {{-- Su contenido se pide al desplegarlo: el de los veinte juntos hacía muy pesada la página. --}}
        <div class="row justify-content-center">
            @foreach($pacientesPaginados as $p)
                <div class="col-xl-9 col-lg-10 col-md-12 mb-3">
                    <div class="card patient-card">
                        @include('registros.partials.cabecera', ['c' => $p['cabecera'],
                            'abre' => ['id' => $p['id'], 'url' => $p['url'], 'coincide' => $p['coincide']]])
                        <div id="cuerpo-{{ $p['id'] }}" class="collapse"></div>
                    </div>
                </div>
            @endforeach
        </div>
    @else
        <ul class="rb-lista">
            @foreach($pacientesPaginados as $p)
                @include('registros.partials.fila', ['p' => $p])
            @endforeach
        </ul>
    @endif
    @if($pacientesPaginados->hasPages())
        <div class="rb-paginas">
            <span class="rb-dato">{{ $pacientesPaginados->firstItem() }} a {{ $pacientesPaginados->lastItem() }} de {{ $pacientesPaginados->total() }}</span>
            {{ $pacientesPaginados->onEachSide(1)->links('pagination::bootstrap-4') }}
        </div>
    @endif
@endif

@if($adelanto)
    @php $primeros = $tablero->primeros(); @endphp
    <ul class="rb-lista">
        @foreach($primeros as $p)
            @include('registros.partials.fila', ['p' => $p])
        @endforeach
        @if(count($primeros) < $tablero->total())
            <li><a href="{{ $tablero->url(['ver' => 'pacientes']) }}" class="rb-mas js-nav js-item" data-foco="titulo">Ver los {{ $tablero->total() }} pacientes</a></li>
        @endif
    </ul>
    <h4 class="rb-subtitulo">{{ $tarjetas->count() === 1 ? 'En este servicio' : 'En estos ' . $tarjetas->count() . ' servicios' }}</h4>
@endif

@foreach($porGrupo ? $tarjetas->groupBy(fn ($s) => $s->grupo?->id ?? $tablero::SIN_GRUPO) : collect(['' => $tarjetas]) as $grupoId => $suyas)
    @continue($suyas->isEmpty())
    <section class="rb-bloque">
        @if($porGrupo && count($tablero->grupos))
            @php $g = $suyas->first()->grupo; @endphp
            <h4 class="rb-subtitulo" style="{{ $g?->estiloBloque() }}">
                <span class="rb-color" aria-hidden="true"></span>{{ $g?->etiqueta() ?? 'Sin grupo' }}
                <span class="rb-dato">{{ $tablero::cuantos($suyas->count(), 'servicio') }}</span>
            </h4>
        @endif
        <div class="rb-tarjetas">
            @foreach($suyas as $s)
                @include('registros.partials.tarjeta', ['s' => $s, 'conGrupo' => !$porGrupo && $f['grupo'] === null])
            @endforeach
        </div>
    </section>
@endforeach
