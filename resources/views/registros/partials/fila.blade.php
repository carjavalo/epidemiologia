{{-- Un paciente en la lista de varios servicios: quién es, dónde está, lo último que tiene y qué le falta. --}}
@php
    $b = $tablero->busqueda;
    $dia = fn (?string $f) => $f ? \Illuminate\Support\Carbon::parse($f)->format('d/m/Y') : null;
    $cuando = fn (array $x) => implode(' ', array_filter([
        $x['que'], $dia($x['fecha']) ? 'del ' . $dia($x['fecha']) : 'sin fecha', $x['servicio'] ? 'en ' . $x['servicio'] : null,
    ]));
    $tambien = array_slice($p['tambien'], 0, 2);
    $mas = count($p['tambien']) - count($tambien);
@endphp
<li>
    <a href="{{ $p['url'] }}" id="paciente-{{ $p['id'] }}" class="rb-fila js-nav js-item" data-foco="ficha">
        <span class="rb-quien">
            <span class="rb-nombre">{{ $b->resaltar($p['nombre']) }}</span>
            <span class="rb-dato">
                ID {{ $p['doc'] !== '' ? $b->resaltar($p['doc'], true) : '—' }}@if($p['hc'] !== '')
                · HC {{ $b->resaltar($p['hc'], true) }}@endif @if($p['lis'] !== '')
                · LIS {{ $b->resaltar($p['lis'], true) }}@endif
            </span>
        </span>
        <span class="rb-donde" style="{{ $p['grupo']?->estiloBloque() }}">
            <span class="rb-color" aria-hidden="true"></span>
            <span>
                {{ $b->resaltar($p['servicio']) }}
                @if(count($tambien))
                    <span class="rb-dato">También en {{ implode(', ', $tambien) }}{{ $mas > 0 ? " y {$mas} más" : '' }}</span>
                @endif
            </span>
        </span>
        <span class="rb-ultimo">
            @if($p['ultimo'])
                {{ $p['ultimo']['texto'] !== '' ? $b->resaltar($p['ultimo']['texto']) : 'Sin nombre' }}
                <span class="rb-dato">{{ $cuando($p['ultimo']) }}</span>
            @endif
            @if($p['por_texto'])
                <span class="rb-dato">{{ $b->resaltar($p['por_texto']['texto']) }}, {{ Str::lcfirst($cuando($p['por_texto'])) }}</span>
            @endif
        </span>
        <span class="rb-bases">
            @if($p['solo'] === 'epidemiologia')
                <i class="fas fa-vial" aria-hidden="true"></i> Solo epidemiología
            @elseif($p['solo'] === 'proa')
                <i class="fas fa-capsules" aria-hidden="true"></i> Solo PROA
            @else
                <i class="fas fa-capsules" aria-hidden="true"></i> {{ $tablero::cuantos($p['antibioticos'], 'antibiótico') }}
            @endif
        </span>
        <span class="rb-falta">
            <span class="r-chip {{ $p['completo'] ? 'r-chip--ok' : 'r-chip--pend' }}">{{ $p['estado'] }}</span>
            @if($p['detalle'] !== '')<span class="rb-dato">{{ $p['detalle'] }}</span>@endif
        </span>
        <i class="fas fa-chevron-right rb-flecha" aria-hidden="true"></i>
    </a>
</li>
