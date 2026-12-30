{{-- Un servicio: el color de su grupo, cuántos pacientes tiene y cuántos faltan.
     Con `$conGrupo` dice también el grupo: al buscar no hay un título que lo diga. --}}
<a href="{{ $s->url }}" class="service-tile js-nav js-item" data-foco="titulo"
   @if($s->grupo) style="{{ $s->grupo->estiloBloque() }}" @endif
   title="{{ $s->servicio }}{{ $s->grupo?->nombre ? ' · ' . $s->grupo->nombre : '' }}">
    <span class="service-tile-cab">
        <span class="service-tile-ico" aria-hidden="true"><i class="fas fa-hospital-alt"></i></span>
        <span class="service-tile-name">
            {{ $tablero->busqueda->resaltar($s->servicio) }}
            @if($conGrupo && $s->grupo?->nombre)
                <span class="rb-dato">{{ $tablero->busqueda->resaltar($s->grupo->nombre) }}</span>
            @endif
        </span>
        <i class="fas fa-chevron-right service-tile-arrow" aria-hidden="true"></i>
    </span>
    <span class="service-tile-stats">
        <span>{{ $tablero::cuantos($s->pacientes, 'paciente') }}</span>
        @if($s->con_proa > 0)
            <span class="service-tile-proa" title="Pacientes con tratamiento antibiótico en PROA">{{ $s->con_proa }} PROA</span>
        @endif
        <span class="service-tile-falta">{{ $s->pendientes > 0 ? $s->pendientes . ' con pendientes' : 'Todo completo' }}</span>
    </span>
</a>
