{{--
    Serie de 12 meses en barras. Recibe:
      $valores  [mes => ?float]
      $meses    meses del periodo (se resaltan y muestran su valor)
      $formato  'tasa' | 'pct'
--}}
@php
    $max = max(array_map(fn ($v) => $v ?? 0, $valores)) ?: 1;
    $fmt = fn ($v) => $formato === 'pct' ? \App\Support\Indicadores::pct($v) : \App\Support\Indicadores::tasa($v);
@endphp
<div class="ind-serie" role="img" aria-label="Serie mensual">
    @foreach($valores as $m => $v)
        @php($on = in_array($m, $meses, true))
        <div class="{{ $on ? 'on' : '' }}" title="{{ \App\Support\Indicadores::MESES[$m] }}: {{ $v === null ? 'sin datos' : $fmt($v) }}">
            <b>{{ $on && count($meses) <= 3 && $v !== null ? $fmt($v) : '' }}</b>
            <div class="col"><i style="height: {{ $v === null ? 0 : max(round($v / $max * 100, 1), 1.5) }}%"></i></div>
            <span>{{ mb_substr(\App\Support\Indicadores::MESES[$m], 0, 1) }}</span>
        </div>
    @endforeach
</div>
