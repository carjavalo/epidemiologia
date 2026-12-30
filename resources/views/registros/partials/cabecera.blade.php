{{-- Quién es un paciente y qué le falta, sin abrirlo. Es la misma cabecera en su
     ficha y en la lista de un servicio, donde además lo despliega (`$abre`).
     Los chips los actualiza en vivo actualizarEstadoPaciente() al guardar. --}}
@php
    $abre = $abre ?? null;
    $marcar = fn (string $t, bool $numero = false) => $abre ? $tablero->busqueda->resaltar($t, $numero) : $t;
    $faltan = $c['micro_falta'] + $c['med_falta'];
@endphp
<{{ $abre ? 'a' : 'div' }} class="card-header patient-header {{ $faltan ? 'r-rail-pend' : 'r-rail-ok' }} {{ $abre ? 'js-bloque js-item' : '' }}"
    @if($abre) href="{{ $abre['url'] }}" id="paciente-{{ $abre['id'] }}" aria-expanded="false" aria-controls="cuerpo-{{ $abre['id'] }}"
    draggable="false" @endif>
    <div class="d-flex justify-content-between align-items-center">
        <div class="d-flex align-items-center">
            <span class="patient-avatar mr-3">
                <i class="fas fa-user-injured text-primary" aria-hidden="true"></i>
            </span>
            <div>
                <strong class="text-dark">{{ $marcar($c['nombre']) }}</strong>
                <small class="d-block text-muted">
                    ID {{ $c['doc'] !== '' ? $marcar($c['doc'], true) : '—' }}
                    · HC {{ $c['hc'] !== '' ? $marcar($c['hc'], true) : '—' }}
                    {{-- El código del laboratorio ya no se disfraza de historia
                         clínica: se muestra aparte y con su nombre. --}}
                    @if($c['lis'] !== '')
                        · <span title="Código interno del laboratorio (Epicenter). No es la historia clínica.">LIS {{ $marcar($c['lis'], true) }}</span>
                    @endif
                </small>
                {{-- Por qué aparece, si se buscó un germen o un antibiótico. --}}
                @if($abre && $abre['coincide'])
                    <small class="d-block text-muted">
                        {{ $marcar($abre['coincide']['texto']) }}, {{ $abre['coincide']['que'] === 'Orden' ? 'orden' : 'muestra' }}
                        {{ $abre['coincide']['fecha'] ? 'del ' . \Illuminate\Support\Carbon::parse($abre['coincide']['fecha'])->format('d/m/Y') : 'sin fecha' }}{{
                            $abre['coincide']['servicio'] ? ' en ' . $abre['coincide']['servicio'] : '' }}
                    </small>
                @endif
            </div>
        </div>
        <div class="d-flex align-items-center">
            <div class="d-flex align-items-center js-chips">
                <span class="r-chip js-chip-estado js-chip-paciente mr-2 {{ $faltan ? 'r-chip--pend' : 'r-chip--ok' }}"
                      title="{{ $faltan ? 'Quedan registros por completar' : 'Paciente completo' }}">
                    <i class="fas {{ $faltan ? 'fa-exclamation-circle' : 'fa-check' }} mr-1"></i>{{ $faltan
                        ? $faltan . ($faltan === 1 ? ' pendiente' : ' pendientes') : 'Completo' }}
                </span>
                @if($c['meds'] === 0)
                    <span class="r-chip r-chip--info mr-2" title="Paciente solo en epidemiología">
                        <i class="fas fa-vial mr-1"></i>Solo epidemiología
                    </span>
                @elseif($c['sin_micro'])
                    <span class="r-chip r-chip--info mr-2" title="Paciente sin muestras de microbiología">
                        <i class="fas fa-capsules mr-1"></i>Solo PROA
                    </span>
                @else
                    <span class="r-chip r-chip--neut mr-2" title="Antibióticos con seguimiento PROA">
                        <b>{{ $c['meds'] }}</b>&nbsp;{{ $c['meds'] === 1 ? 'medicamento' : 'medicamentos' }}
                    </span>
                @endif
            </div>
            @if($abre)
                <i class="fas fa-chevron-down collapse-icon text-muted" style="font-size: 1rem;" aria-hidden="true"></i>
            @endif
        </div>
    </div>
</{{ $abre ? 'a' : 'div' }}>

{{-- Resumen de lo que falta. Siempre visible: evita abrir el paciente
     solo para descubrir que ya estaba todo registrado. --}}
<div class="r-resumen">
    @if($c['micros'] > 0)
        <span class="r-resumen-item js-resumen-epi r-resumen-item--{{ $c['micro_falta'] ? 'pend' : 'ok' }}">
            <i class="fas {{ $c['micro_falta'] ? 'fa-exclamation-circle' : 'fa-check-circle' }}"></i>
            Epidemiología
        </span>
        <span class="r-resumen-sep"></span>
        <span class="r-resumen-item">
            <i class="fas fa-vial"></i>
            <b>{{ $c['micros'] }}</b>&nbsp;{{ $c['micros'] === 1 ? 'microorganismo' : 'microorganismos' }}<!--
            --><span class="js-resumen-micro-falta"{!! $c['micro_falta'] ? '' : ' style="display:none"' !!}>{{ $c['micro_falta'] ? ' · ' . $c['micro_falta'] . ' sin registrar' : '' }}</span>
        </span>
    @elseif($c['sin_micro'])
        <span class="r-resumen-item"><i class="fas fa-vial"></i> Sin microbiología</span>
    @elseif($c['sin_relacionar'])
        <span class="r-resumen-item"><i class="fas fa-vial"></i> Microbiología sin relacionar</span>
    @else
        <span class="r-resumen-item"><i class="fas fa-vial"></i> Sin microbiología en esta hospitalización</span>
    @endif
    <span class="r-resumen-sep"></span>
    @if($c['meds'] > 0)
        <span class="r-resumen-item">
            <i class="fas fa-capsules"></i>
            PROA <b>{{ $c['meds'] }}</b>&nbsp;{{ $c['meds'] === 1 ? 'medicamento' : 'medicamentos' }}<!--
            --><span class="js-resumen-proa-falta"{!! $c['med_falta'] ? '' : ' style="display:none"' !!}>{{ $c['med_falta'] ? ' · ' . $c['med_falta'] . ' sin intervención' : '' }}</span>
        </span>
    @else
        <span class="r-resumen-item"><i class="fas fa-vial"></i> Sin PROA</span>
    @endif
    @if(count($c['otros']))
        <span class="r-resumen-sep"></span>
        <span class="r-resumen-item rb-otros">
            También en
            @foreach($c['otros'] as $otro)
                <a href="{{ $otro['url'] }}" class="js-nav" data-foco="ficha">{{ $otro['servicio'] }}{{ $otro['micro'] > 0
                    ? ' (' . $otro['micro'] . ' sin registrar)' : '' }}</a>@if(!$loop->last), @endif
            @endforeach
        </span>
    @endif
</div>
