{{--
    Identidad del paciente, con lo que aporta SERVINTE.

    Antes esto era un solo campo rotulado "Historia clínica" que en realidad
    mostraba el código interno del laboratorio. Ahora son tres cosas distintas,
    cada una con su nombre:

      - Historia clínica  : la del hospital. La traen el archivo de PROA y SERVINTE.
      - Código laboratorio: el interno de Epicenter. NO es la historia clínica.
      - Servicio          : donde estaba el paciente, con la fecha de corte del
                            extracto, porque es un dato "a esa fecha" y no de hoy.

    Cuando falta un dato se explica POR QUÉ falta, en lugar de mostrar un guion
    sin motivo: era justo la queja que originó este trabajo.

    Espera: $paciente, y opcionalmente $servinte (colección indexada por
    paciente_id) y $servinteCorte (fecha de corte del extracto).
--}}
@php
    $sv = $paciente ? ($servinte ?? collect())->get($paciente->id) : null;
    // La historia que solo viene en las órdenes de PROA: es la misma que muestra la cabecera.
    $hcProa = $paciente?->id_historia ? '' : ($abierto['hc'] ?? '');
    $corteTexto = !empty($servinteCorte) ? \Carbon\Carbon::parse($servinteCorte)->format('d/m/Y') : null;
@endphp

<div class="r-ficha-dato">
    <dt>Historia clínica</dt>
    <dd>
        @if($paciente?->id_historia)
            {{ $paciente->id_historia }}
        @elseif($hcProa !== '')
            {{ $hcProa }}
            <small class="text-muted d-block">Según el archivo de PROA.</small>
        @elseif(empty($servinteCorte))
            <span class="text-muted">—</span>
            <small class="text-muted d-block">Llega con el archivo de PROA.</small>
        @elseif($sv && ($sv['historia'] ?? null))
            {{-- Servinte la tiene pero todavía no se aplicó al registro. --}}
            <span class="text-muted">—</span>
            <small class="text-muted d-block">
                Servinte reporta <strong>{{ $sv['historia'] }}</strong>; falta aplicarla.
            </small>
        @elseif($sv && ($sv['motivo'] ?? null) === 'fuera_de_extracto')
            <span class="text-muted">—</span>
            <small class="text-muted d-block">
                El paciente no aparece en el extracto de Servinte (al {{ $corteTexto }}).
            </small>
        @else
            <span class="text-muted">—</span>
            <small class="text-muted d-block">Llega con el archivo de PROA.</small>
        @endif
    </dd>
</div>

@if($paciente?->codigo_lis)
    <div class="r-ficha-dato">
        <dt>Código laboratorio</dt>
        <dd>
            {{ $paciente->codigo_lis }}
            <small class="text-muted">Epicenter</small>
        </dd>
    </div>
@endif

@if($sv && ($sv['servicio'] ?? null))
    <div class="r-ficha-dato">
        <dt>Servicio (Servinte)</dt>
        <dd>
            {{ $sv['servicio'] }}
            <small class="text-muted d-block">
                @if($sv['abierto'])
                    Seguía en este servicio al {{ $corteTexto }}.
                @else
                    Último servicio registrado; ya egresó.
                @endif
            </small>
        </dd>
    </div>
@elseif($sv && ($sv['motivo'] ?? null) === 'sin_servicio')
    <div class="r-ficha-dato">
        <dt>Servicio (Servinte)</dt>
        <dd>
            <span class="text-muted">—</span>
            <small class="text-muted d-block">
                La atención existe en Servinte, pero el extracto no trae sus
                movimientos de servicio.
            </small>
        </dd>
    </div>
@endif
