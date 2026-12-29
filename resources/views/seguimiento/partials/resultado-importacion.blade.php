{{-- Qué dejó la última importación. Lo usan Procedimientos y la página de
     importar; no pinta nada si no se acaba de importar. --}}
@php
    $riMicro  = session('resultado_epidemiologia');
    $riProa   = session('resultado_proa');
    $riCruce  = session('resultado_cruce');
    $riAvisos = session('avisos_importacion', []);
    $riN      = fn ($v) => number_format((int) $v, 0, ',', '.');
@endphp

@if($riMicro || $riProa)
    <div class="ri">
        @if($riMicro)
            <section class="ri-base ri-base--micro">
                <h4>Microbiología</h4>
                <dl>
                    <div><dt>Registros leídos</dt><dd>{{ $riN($riMicro['procesados']) }}</dd></div>
                    <div><dt>Muestras nuevas</dt><dd>{{ $riN($riMicro['seguimientosCreados']) }}</dd></div>
                    <div><dt>Pacientes nuevos</dt><dd>{{ $riN($riMicro['pacientesCreados']) }}</dd></div>
                    <div @class(['ri-ojo' => $riMicro['omitidos'] > 0])><dt>Omitidos</dt><dd>{{ $riN($riMicro['omitidos']) }}</dd></div>
                </dl>
                @isset($riMicro['hoja'])
                    <p>
                        Se leyó la hoja «{{ $riMicro['hoja'] }}».
                        @if($riMicro['repetidas'] > 0)
                            {{ $riN($riMicro['repetidas']) }} fila(s) eran copias idénticas de otras y se tomaron una sola vez.
                        @endif
                    </p>
                @endisset
            </section>
        @endif

        @if($riProa)
            <section class="ri-base ri-base--proa">
                @php($riArchivos = $riProa['archivos'] ?? [])
                <h4>
                    PROA
                    <small>
                        @if(count($riArchivos) > 1){{ $riN(count($riArchivos)) }} archivos, @endif
                        órdenes {{ \App\Support\ImportadorProaTxt::periodo($riProa['desde'], $riProa['hasta']) }}
                    </small>
                </h4>
                <dl>
                    <div><dt>Órdenes nuevas</dt><dd>{{ $riN($riProa['procesados']) }}</dd></div>
                    <div><dt>Ya estaban</dt><dd>{{ $riN($riProa['repetidas']) }}</dd></div>
                    <div><dt>Pacientes del archivo</dt><dd>{{ $riN($riProa['pacientes']) }}</dd></div>
                    <div><dt>Pacientes nuevos</dt><dd>{{ $riN($riProa['pacientesCreados']) }}</dd></div>
                    <div @class(['ri-ojo' => $riProa['omitidas'] > 0])><dt>Líneas omitidas</dt><dd>{{ $riN($riProa['omitidas']) }}</dd></div>
                </dl>
                @if($riProa['unidas'] > 0)
                    <p>{{ $riN($riProa['unidas']) }} línea(s) repetían una orden con otro diagnóstico y se unieron a ella.</p>
                @endif
                @if(count($riArchivos) > 1)
                    <details class="ri-archivos">
                        <summary>Ver archivo por archivo</summary>
                        <div>
                            <table>
                                <thead><tr><th>Archivo</th><th>Órdenes</th><th>Nuevas</th><th>Ya estaban</th><th>Omitidas</th></tr></thead>
                                <tbody>
                                    @foreach($riArchivos as $riA)
                                        <tr>
                                            <td>{{ $riA['archivo'] }}</td>
                                            <td>{{ \App\Support\ImportadorProaTxt::periodo($riA['desde'], $riA['hasta']) }}</td>
                                            <td>{{ $riN($riA['procesados']) }}</td>
                                            <td>{{ $riN($riA['repetidas']) }}</td>
                                            <td @class(['ri-ojo' => $riA['omitidas'] > 0])>{{ $riN($riA['omitidas']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @endif
            </section>
        @endif

        @if($riCruce)
            <p class="ri-cruce">
                @if($riCruce['relacionadas'] > 0)
                    <b>{{ $riN($riCruce['pacientes']) }} paciente(s)</b> tienen antibióticos y muestras de la misma
                    hospitalización ({{ $riN($riCruce['relacionadas']) }} muestra(s)).
                @else
                    Ningún paciente de esta importación tiene antibióticos y muestras de la misma hospitalización.
                @endif
            </p>
        @endif

        @if($riAvisos)
            <details class="ri-avisos">
                <summary>{{ $riN(count($riAvisos)) }} advertencia(s)</summary>
                <ul>
                    @foreach(array_slice($riAvisos, 0, 300) as $riAviso)
                        <li>{{ $riAviso }}</li>
                    @endforeach
                </ul>
                @if(count($riAvisos) > 300)
                    <p>Se muestran las primeras 300.</p>
                @endif
            </details>
        @endif
    </div>

    <style>
        .ri { background: #fff; border: 1px solid #e5e7f0; border-radius: 16px; padding: 18px 22px; }
        .ri-base + .ri-base { margin-top: 16px; padding-top: 16px; border-top: 1px solid #eef0f5; }
        .ri h4 { margin: 0 0 8px; font-size: .98rem; font-weight: 700; color: #262b34; }
        .ri h4 small { margin-left: 6px; font-size: .82rem; font-weight: 500; color: #5b6373; }
        .ri dl { display: flex; flex-wrap: wrap; gap: 8px 28px; margin: 0; }
        .ri dl > div { display: flex; flex-direction: column-reverse; }
        .ri dt { font-size: .8rem; font-weight: 500; color: #5b6373; }
        .ri dd { margin: 0; font-size: 1.3rem; font-weight: 700; line-height: 1.2; color: #262b34; font-variant-numeric: tabular-nums; }
        .ri-base--micro dd { color: #2a377e; }
        .ri-base--proa dd { color: #23694b; }
        .ri .ri-ojo dd { color: #96322f; }
        .ri p { margin: 8px 0 0; font-size: .86rem; color: #454b56; }
        .ri .ri-cruce { margin-top: 16px; padding-top: 14px; border-top: 1px solid #eef0f5; font-size: .9rem; }
        .ri-archivos { margin-top: 12px; font-size: .86rem; }
        .ri-archivos summary { cursor: pointer; font-weight: 600; color: #23694b; }
        /* Ancho 0 y mínimo 100 %: la tabla se desliza aquí adentro y no ensancha la página. */
        .ri-archivos > div { width: 0; min-width: 100%; max-height: 320px; overflow: auto; margin-top: 8px; }
        .ri-archivos table { min-width: 100%; border-collapse: collapse; color: #454b56; font-variant-numeric: tabular-nums; }
        .ri-archivos th { position: sticky; top: 0; background: #fff; font-weight: 600; color: #5b6373; }
        .ri-archivos th, .ri-archivos td { padding: 5px 16px 5px 0; border-bottom: 1px solid #eef0f5; text-align: left; white-space: nowrap; }
        .ri-archivos :is(th, td):nth-child(n+3) { text-align: right; }
        .ri-archivos .ri-ojo { font-weight: 700; color: #96322f; }
        .ri-avisos { margin-top: 12px; font-size: .86rem; }
        .ri-avisos summary { cursor: pointer; font-weight: 600; color: #8a5a10; }
        .ri-avisos ul { max-height: 300px; overflow-y: auto; margin: 8px 0 0; padding-left: 18px; color: #454b56; }
        .ri-avisos li + li { margin-top: 4px; }
    </style>
@endif
