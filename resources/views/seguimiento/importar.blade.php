@extends('adminlte::page')

@section('title', 'Importar seguimiento microbiológico')

@section('content_top_nav_right')
    @include('partials.notificaciones-bell')
@stop

@section('content_header')
    <div class="imp-head">
        <h1 class="imp-title"><i class="fas fa-file-import mr-2"></i>Importar seguimiento microbiológico</h1>
        <p class="imp-sub">Carga los archivos de epidemiología y PROA. Se aceptan .xlsx, .ods, .csv y .txt</p>
    </div>
@stop

@section('content')

    @php
        $avisos     = session('avisos_importacion', []);
        $resEpi     = session('resultado_epidemiologia');
        $resProa    = session('resultado_proa');
        $hayResumen = $resEpi || $resProa;
        // Datos complementarios: paso 1 (revisión, nada guardado) y paso 2 (aplicado).
        $revision   = session('complementos_revision');
        $aplicados  = session('complementos_aplicados');
        $n          = fn ($v) => number_format((int) $v, 0, ',', '.');
        $etiqueta   = fn ($campo) => [
            'id_historia' => 'historia clínica', 'tipo_identificacion' => 'tipo de documento',
            'tipo_id' => 'tipo de documento', 'fecha_nacimiento' => 'fecha de nacimiento',
        ][$campo] ?? str_replace('_', ' ', $campo);
    @endphp

    <div class="imp-bento">

        {{-- ── Mensajes de estado ───────────────────────────────────────── --}}
        @if(session('success'))
            <div class="imp-cell imp-cell--full">
                <div class="imp-flash imp-flash--ok">
                    <i class="fas fa-check-circle"></i>
                    <span>{{ session('success') }}</span>
                </div>
            </div>
        @endif

        @if(session('error'))
            <div class="imp-cell imp-cell--full">
                <div class="imp-flash imp-flash--err">
                    <i class="fas fa-times-circle"></i>
                    <span>{{ session('error') }}</span>
                </div>
            </div>
        @endif

        @if($errors->any())
            <div class="imp-cell imp-cell--full">
                <div class="imp-flash imp-flash--err">
                    <i class="fas fa-times-circle"></i>
                    <div>
                        @foreach($errors->all() as $error)
                            <div>{{ $error }}</div>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif

        {{-- ── Resumen de la última importación ─────────────────────────── --}}
        @if($hayResumen)
            <div class="imp-cell imp-cell--half">
                <div class="imp-card imp-card--epi">
                    <div class="imp-card-head">
                        <span class="imp-ico"><i class="fas fa-vial"></i></span>
                        <h3>Epidemiología</h3>
                    </div>
                    <div class="imp-stats">
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ session('resultado_epidemiologia.procesados', 0) }}</span>
                            <span class="imp-stat-lbl">Procesados</span>
                        </div>
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ session('resultado_epidemiologia.pacientesCreados', 0) }}</span>
                            <span class="imp-stat-lbl">Pacientes nuevos</span>
                        </div>
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ session('resultado_epidemiologia.seguimientosCreados', 0) }}</span>
                            <span class="imp-stat-lbl">Seguimientos</span>
                        </div>
                        <div class="imp-stat {{ session('resultado_epidemiologia.omitidos', 0) > 0 ? 'is-warn' : '' }}">
                            <span class="imp-stat-num">{{ session('resultado_epidemiologia.omitidos', 0) }}</span>
                            <span class="imp-stat-lbl">Omitidos</span>
                        </div>
                    </div>

                    {{-- Lo que el extracto de Servinte aportó a este bloque. El
                         archivo de Epicenter trae la microbiología; Servinte trae
                         el resto (asegurador, municipio, servicio, estancia). --}}
                    @if(session()->has('resultado_epidemiologia.servinte'))
                        @php
                            $sv = session('resultado_epidemiologia.servinte');
                            $cp = $sv['complementos'] ?? null;
                        @endphp
                        <p class="imp-card-sub mt-3 mb-0">
                            <strong>Desde Servinte:</strong>
                            @if($cp && $cp['ok'])
                                {{ number_format($cp['complementados'], 0, ',', '.') }} paciente(s) existentes
                                completaron sus datos (historia clínica, tipo de documento, asegurador,
                                procedencia) y {{ number_format($cp['nuevos'], 0, ',', '.') }} paciente(s)
                                nuevos se agregaron a la base;
                                {{ number_format($cp['seguimientos'], 0, ',', '.') }} registro(s) de
                                microbiología llenaron sus campos vacíos.
                            @endif
                            @if($sv['atenciones'] > 0)
                                {{ number_format($sv['atenciones'], 0, ',', '.') }} registro(s) quedaron
                                amarrados a una atención y recibieron servicio, fecha de ingreso y
                                diagnóstico de ingreso.
                            @else
                                Ningún registro se pudo amarrar a una atención, así que el servicio y
                                la estancia quedaron pendientes.
                            @endif
                        </p>
                    @endif
                </div>
            </div>

            <div class="imp-cell imp-cell--half">
                <div class="imp-card imp-card--proa">
                    <div class="imp-card-head">
                        <span class="imp-ico"><i class="fas fa-capsules"></i></span>
                        <h3>
                            PROA
                            {{-- Los datos de este bloque ya no vienen del TXT de PROA
                                 sino del extracto de Servinte, así que se muestra a qué
                                 fecha está cortado. --}}
                            @if(session('resultado_proa.corte_hasta'))
                                <span class="imp-corte">
                                    extracto del
                                    {{ \Carbon\Carbon::parse(session('resultado_proa.corte_desde'))->format('d/m/Y') }}
                                    al {{ \Carbon\Carbon::parse(session('resultado_proa.corte_hasta'))->format('d/m/Y') }}
                                </span>
                            @endif
                        </h3>
                    </div>
                    <div class="imp-stats">
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ session('resultado_proa.procesados', 0) }}</span>
                            <span class="imp-stat-lbl">Procesados</span>
                        </div>
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ session('resultado_proa.actualizados', 0) }}</span>
                            <span class="imp-stat-lbl">Actualizados</span>
                        </div>
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ session('resultado_proa.sinPaciente', 0) }}</span>
                            <span class="imp-stat-lbl">Sin paciente</span>
                        </div>
                        <div class="imp-stat {{ session('resultado_proa.omitidos', 0) > 0 ? 'is-warn' : '' }}">
                            <span class="imp-stat-num">{{ session('resultado_proa.omitidos', 0) }}</span>
                            <span class="imp-stat-lbl">Omitidos</span>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        {{-- ── Datos complementarios, paso 1: lo que pasaría ─────────────── --}}
        {{-- Nada de esto está guardado todavía. Se muestra para que la persona
             vea el efecto en la base antes de confirmar con «Aplicar». --}}
        @if($revision)
            <div class="imp-cell imp-cell--full">
                <div class="imp-card imp-card--comp" id="imp-revision">
                    <div class="imp-card-head">
                        <span class="imp-ico imp-ico--comp"><i class="fas fa-id-card"></i></span>
                        <div>
                            <h3>
                                Revisión de datos complementarios
                                @if(!empty($revision['corte_hasta']))
                                    <span class="imp-corte">
                                        extracto del
                                        {{ \Carbon\Carbon::parse($revision['corte_desde'])->format('d/m/Y') }}
                                        al {{ \Carbon\Carbon::parse($revision['corte_hasta'])->format('d/m/Y') }}
                                    </span>
                                @endif
                            </h3>
                            <p class="imp-card-sub">
                                Archivo <strong>{{ $revision['archivo'] }}</strong>.
                                <strong>Todavía no se ha guardado nada:</strong> esto es lo que pasaría al aplicar.
                                Solo se llenan campos vacíos; lo que un paciente o una muestra ya tenga
                                no se reemplaza.
                            </p>
                        </div>
                    </div>

                    <div class="imp-stats imp-stats--4">
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ $n($revision['documentos']) }}</span>
                            <span class="imp-stat-lbl">Pacientes en el extracto</span>
                        </div>
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ $n($revision['complementados']) }}</span>
                            <span class="imp-stat-lbl">Existentes que se completan</span>
                        </div>
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ $n($revision['nuevos']) }}</span>
                            <span class="imp-stat-lbl">Pacientes nuevos</span>
                        </div>
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ $n($revision['seguimientos']) }}</span>
                            <span class="imp-stat-lbl">Muestras que se completan</span>
                        </div>
                    </div>

                    <ul class="imp-detalle">
                        <li>
                            De los {{ $n($revision['documentos']) }} pacientes del extracto,
                            {{ $n($revision['existentes']) }} ya están en la base
                            ({{ $n($revision['complementados']) }} reciben algún dato) y
                            {{ $n($revision['nuevos']) }} se agregarían.
                        </li>
                        @if(!empty($revision['campos_pacientes']))
                            <li>
                                Campos que se llenan en pacientes existentes:
                                @foreach($revision['campos_pacientes'] as $campo => $cuantos)
                                    {{ $etiqueta($campo) }} ({{ $n($cuantos) }}){{ $loop->last ? '.' : ',' }}
                                @endforeach
                            </li>
                        @endif
                        @if(!empty($revision['campos_seguimientos']))
                            <li>
                                Campos vacíos que se llenan en las muestras:
                                @foreach($revision['campos_seguimientos'] as $campo => $cuantos)
                                    {{ $etiqueta($campo) }} ({{ $n($cuantos) }}){{ $loop->last ? '.' : ',' }}
                                @endforeach
                            </li>
                        @endif
                    </ul>

                    {{-- Pacientes nuevos sin nombre, historias en conflicto,
                         municipios fuera de DIVIPOLA: los explica ComplementosServinte. --}}
                    @if(!empty($revision['avisos']))
                        <div class="imp-avisos mt-3">
                            @foreach(array_slice($revision['avisos'], 0, 100) as $aviso)
                                <div class="imp-aviso">{{ $aviso }}</div>
                            @endforeach
                        </div>
                    @endif

                    <form action="{{ route('seguimiento.complementos.aplicar') }}" method="POST" id="imp-form-aplicar">
                        @csrf
                        <input type="hidden" name="carga_id" value="{{ $revision['carga_id'] }}">
                        <div class="imp-actions">
                            <a href="{{ route('seguimiento.importar') }}" class="btn btn-outline-secondary">
                                Cancelar
                            </a>
                            <button type="submit" class="btn btn-success" id="imp-aplicar">
                                <i class="fas fa-check mr-1"></i> Aplicar cambios
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        {{-- ── Datos complementarios, paso 2: lo que se guardó ───────────── --}}
        @if($aplicados)
            <div class="imp-cell imp-cell--full">
                <div class="imp-card imp-card--comp">
                    <div class="imp-card-head">
                        <span class="imp-ico imp-ico--comp"><i class="fas fa-id-card"></i></span>
                        <div>
                            <h3>
                                Datos complementarios aplicados
                                @if(!empty($aplicados['corte']))
                                    <span class="imp-corte">
                                        extracto cortado al {{ \Carbon\Carbon::parse($aplicados['corte'])->format('d/m/Y') }}
                                    </span>
                                @endif
                            </h3>
                            <p class="imp-card-sub">
                                @if($aplicados['bitacora'] ?? false)
                                    Quedó registrado en la bitácora de actividad.
                                @else
                                    Los datos se guardaron, pero no se pudo anotar en la bitácora
                                    (detalle en <code>storage/logs/laravel.log</code>).
                                @endif
                            </p>
                        </div>
                    </div>
                    <div class="imp-stats imp-stats--4">
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ $n($aplicados['complementados']) }}</span>
                            <span class="imp-stat-lbl">Pacientes completados</span>
                        </div>
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ $n($aplicados['nuevos']) }}</span>
                            <span class="imp-stat-lbl">Pacientes nuevos</span>
                        </div>
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ $n($aplicados['historias']) }}</span>
                            <span class="imp-stat-lbl">Historias recuperadas</span>
                        </div>
                        <div class="imp-stat">
                            <span class="imp-stat-num">{{ $n($aplicados['seguimientos']) }}</span>
                            <span class="imp-stat-lbl">Muestras completadas</span>
                        </div>
                    </div>
                    <p class="imp-card-sub mt-3 mb-0">
                        @if(($aplicados['atenciones'] ?? 0) > 0)
                            {{ $n($aplicados['atenciones']) }} muestra(s) quedaron amarradas a una atención y
                            recibieron servicio, fecha de ingreso y diagnóstico de ingreso.
                        @else
                            Ninguna muestra cae dentro de las fechas de este extracto, así que el servicio y
                            la fecha de ingreso de las muestras quedaron como estaban.
                        @endif
                    </p>
                    @if(!empty($aplicados['avisos']))
                        <div class="imp-avisos mt-3">
                            @foreach(array_slice($aplicados['avisos'], 0, 100) as $aviso)
                                <div class="imp-aviso">{{ $aviso }}</div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        @endif

        {{-- ── Detalle de filas con problemas ───────────────────────────── --}}
        @if(!empty($avisos))
            <div class="imp-cell imp-cell--full">
                <div class="imp-card imp-card--warn">
                    <div class="imp-card-head">
                        <span class="imp-ico imp-ico--warn"><i class="fas fa-triangle-exclamation"></i></span>
                        <div>
                            <h3>{{ count($avisos) }} fila(s) necesitan revisión</h3>
                            <p class="imp-card-sub">
                                El resto se importó con normalidad. Cada línea indica la fila, el paciente
                                y la columna del archivo que hay que corregir.
                            </p>
                        </div>
                    </div>

                    <div class="imp-avisos">
                        @foreach(array_slice($avisos, 0, 300) as $aviso)
                            <div class="imp-aviso">{{ $aviso }}</div>
                        @endforeach
                    </div>

                    @if(count($avisos) > 300)
                        <p class="imp-card-sub mt-2 mb-0">
                            Se muestran las primeras 300 de {{ count($avisos) }}.
                            El detalle completo queda en <code>storage/logs/laravel.log</code>.
                        </p>
                    @endif
                </div>
            </div>
        @endif

        {{-- ── Formulario de carga ──────────────────────────────────────── --}}
        <div class="imp-cell imp-cell--full">
            <div class="imp-card">
                <div class="imp-card-head">
                    <span class="imp-ico"><i class="fas fa-upload"></i></span>
                    <h3>Cargar archivos</h3>
                </div>

                <form action="{{ route('seguimiento.importar.procesar') }}" method="POST" enctype="multipart/form-data">
                    @csrf

                    <div class="imp-fields">
                        <div class="imp-field">
                            <label for="archivo_epidemiologia">
                                Epidemiología <span class="imp-opt">opcional</span>
                            </label>
                            <input type="file" id="archivo_epidemiologia" name="archivo_epidemiologia"
                                   class="form-control" accept=".txt,.csv,.xlsx,.ods">
                            <small>Base madre de seguimiento microbiológico (Epicenter).</small>
                        </div>

                        {{-- Reemplaza al antiguo cargador del TXT de PROA: esos datos
                             ahora vienen del extracto de Servinte y llenan los mismos
                             campos del bloque PROA. --}}
                        {{-- Este cargador se habilita solo cuando ya hay pacientes:
                             el extracto se cruza con ellos por documento, así que
                             subirlo antes no tendría con qué cruzar. --}}
                        <div class="imp-field">
                            <label for="archivo_servinte">
                                PROA / Servinte
                                @if($hayPacientes ?? true)
                                    <span class="imp-opt">opcional</span>
                                @else
                                    <span class="imp-bloq">primero microbiología</span>
                                @endif
                            </label>
                            <input type="file" id="archivo_servinte" name="archivo_servinte"
                                   class="form-control" accept=".xlsx,.ods"
                                   @if(!($hayPacientes ?? true)) disabled @endif>
                            @if($hayPacientes ?? true)
                                <small>
                                    Extracto del hospital: antimicrobianos, servicio, estancia y
                                    diagnósticos. Se cruza por documento. Son unas 120.000 filas:
                                    <strong>tarda cerca de un minuto</strong>.
                                </small>
                            @else
                                <small>
                                    Importa primero el archivo de microbiología. De ahí salen los
                                    pacientes, y este extracto se cruza con ellos por documento.
                                </small>
                            @endif
                        </div>
                    </div>

                    {{-- Los dos archivos juntos pasan de los 40 MB que admite el
                         servidor en una sola petición, así que conviene subirlos
                         de a uno. Basta con mandar alguno de los dos. --}}
                    <p class="imp-nota-separado">
                        <i class="fas fa-info-circle mr-1"></i>
                        Puede subir uno solo o los dos. Si los dos juntos pasan de 40 MB
                        el servidor rechaza el envío: en ese caso súbalos por separado,
                        primero uno y después el otro.
                    </p>

                    {{-- La aplicación se sirve con `artisan serve`, que atiende una
                         petición a la vez: durante el cargue nadie más puede usarla.
                         Decirlo evita que alguien crea que se colgó y vuelva a
                         enviar el formulario. --}}
                    <div class="imp-nota-lenta" id="imp-nota-servinte" style="display:none;">
                        <i class="fas fa-clock mr-1"></i>
                        Mientras se procesa el extracto de Servinte la página queda en espera
                        y el resto del aplicativo no responde. No cierres ni recargues:
                        espera a que termine.
                    </div>

                    <div class="imp-actions">
                        <button type="submit" class="btn btn-primary" id="imp-enviar">
                            <i class="fas fa-upload mr-1"></i> Procesar archivos
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- ── Datos complementarios desde Servinte ─────────────────────── --}}
        {{-- Carga aparte del extracto, solo para la identidad del paciente.
             Lee Grupo1, Grupo2 y CIe10 y se salta las órdenes de medicamento,
             así que es mucho más rápida que el campo «PROA / Servinte». Va en
             dos pasos: este botón solo revisa; escribir es otro clic. --}}
        <div class="imp-cell imp-cell--full">
            <div class="imp-card">
                <div class="imp-card-head">
                    <span class="imp-ico imp-ico--comp"><i class="fas fa-id-card"></i></span>
                    <div>
                        <h3>Datos complementarios desde Servinte</h3>
                        <p class="imp-card-sub">
                            Completa a los pacientes con la historia clínica, el tipo de documento, el sexo,
                            la fecha de nacimiento, el asegurador y la procedencia del extracto de Servinte,
                            y agrega los pacientes que no estaban. Primero se muestra lo que cambiaría;
                            nada se guarda hasta que confirmes con «Aplicar cambios».
                        </p>
                    </div>
                </div>

                <form action="{{ route('seguimiento.complementos.revisar') }}" method="POST"
                      enctype="multipart/form-data" id="imp-form-complementos">
                    @csrf
                    <div class="imp-fields">
                        <div class="imp-field">
                            <label for="archivo_complementos">Extracto de Servinte</label>
                            <input type="file" id="archivo_complementos" name="archivo_complementos"
                                   class="form-control" accept=".xlsx,.ods" required>
                            <small>
                                El mismo libro de Excel de Servinte (hojas Grupo1, Grupo2 y CIe10).
                                No carga los antimicrobianos: para PROA usa el campo «PROA / Servinte».
                            </small>
                        </div>
                    </div>

                    <div class="imp-actions">
                        <button type="submit" class="btn btn-primary" id="imp-revisar">
                            <i class="fas fa-search mr-1"></i> Revisar archivo
                        </button>
                    </div>
                </form>
            </div>
        </div>

    </div>
@stop

@section('css')
<style>
    /* ── Encabezado ─────────────────────────────────────────────── */
    .imp-head { margin-bottom: .25rem; }
    .imp-title {
        font-size: 1.6rem; font-weight: 700; color: #262b34; margin: 0;
    }
    .imp-sub {
        margin: .3rem 0 0; color: #6b7280; font-size: .9rem;
    }

    /* ── Bento grid ─────────────────────────────────────────────── */
    .imp-bento {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 18px;
        align-items: start;
    }
    .imp-cell--full { grid-column: 1 / -1; }
    .imp-cell--half { grid-column: span 1; }

    @media (max-width: 767.98px) {
        .imp-bento { grid-template-columns: 1fr; }
        .imp-cell--half { grid-column: 1 / -1; }
    }

    /* ── Tarjetas ───────────────────────────────────────────────── */
    .imp-card {
        background: rgba(255, 255, 255, 0.97);
        border: 1px solid #e5e7f0;
        border-radius: 16px;
        padding: 22px 24px;
        box-shadow: none;
        height: 100%;
    }
    .imp-card--epi  { border-top: 3px solid #2a377e; }
    .imp-card--proa { border-top: 3px solid #2e7d5b; }
    .imp-card--warn { border-top: 3px solid #c2872a; }
    .imp-card--comp { border-top: 3px solid #1f7a8c; }
    .imp-ico--comp  { background: #e6f3f5; color: #1f7a8c; }

    /* Revisión de datos complementarios: cuatro cifras en una fila. */
    .imp-stats--4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    @media (max-width: 991.98px) {
        .imp-stats--4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    .imp-detalle {
        margin: 16px 0 0; padding-left: 18px;
        font-size: .86rem; color: #454b56; line-height: 1.55;
    }
    .imp-detalle li + li { margin-top: 4px; }
    /* Periodo del extracto, al lado del título de la tarjeta PROA. */
    .imp-corte {
        display: inline-block; margin-left: 8px;
        font-size: .76rem; font-weight: 500; color: #6b7280;
        text-transform: none; letter-spacing: 0;
    }



    /* Rótulo del cargador que todavía no se puede usar. */
    .imp-bloq {
        display: inline-block;
        margin-left: 6px;
        padding: 1px 7px;
        border-radius: 7px;
        background: #eceef4;
        color: #495264;
        font-size: .68rem;
        font-weight: 700;
        letter-spacing: .04em;
        text-transform: uppercase;
    }
    /* Un campo deshabilitado tiene que verse deshabilitado. */
    .imp-field input[disabled] {
        background: #f4f6fb;
        color: #8b93a5;
        cursor: not-allowed;
    }
    /* Aviso de que los dos archivos se pueden subir por separado. */
    .imp-nota-separado {
        margin: 14px 0 0;
        padding: 10px 14px;
        background: #e7f3fb;
        border-left: 3px solid #8ec7e8;
        border-radius: 0 10px 10px 0;
        color: #14556f;
        font-size: .86rem;
        line-height: 1.5;
    }
    /* Aviso de que el cargue deja la aplicación en espera. */
    .imp-nota-lenta {
        margin: 14px 0 0;
        padding: 10px 14px;
        background: #fdf3e2;
        border-left: 3px solid #e0a94a;
        border-radius: 0 10px 10px 0;
        color: #6b4a10;
        font-size: .86rem;
        line-height: 1.5;
    }

    .imp-card-head {
        display: flex; align-items: flex-start; gap: 12px;
        margin-bottom: 16px;
    }
    .imp-card-head h3 {
        font-size: 1rem; font-weight: 700; color: #262b34;
        margin: 0; letter-spacing: .01em;
    }
    .imp-card-sub {
        margin: .3rem 0 0; font-size: .85rem; color: #6b7280; line-height: 1.45;
    }
    .imp-ico {
        flex: 0 0 auto;
        width: 38px; height: 38px; border-radius: 11px;
        display: inline-flex; align-items: center; justify-content: center;
        background: #eef1fa; color: #2a377e; font-size: 1rem;
    }
    .imp-ico--warn { background: #fdf4e3; color: #b3791f; }

    /* ── Estadísticas ───────────────────────────────────────────── */
    .imp-stats {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }
    .imp-stat {
        background: #f7f8fb;
        border: 1px solid #edeff6;
        border-radius: 12px;
        padding: 12px 14px;
    }
    .imp-stat.is-warn { background: #fdf6e9; border-color: #f2e3c4; }
    .imp-stat-num {
        display: block; font-size: 1.5rem; font-weight: 700;
        color: #262b34; line-height: 1.1;
    }
    .imp-stat.is-warn .imp-stat-num { color: #b3791f; }
    .imp-stat-lbl {
        display: block; margin-top: 2px;
        font-size: .74rem; text-transform: uppercase; letter-spacing: .05em;
        color: #8b93a5; font-weight: 600;
    }

    /* ── Lista de advertencias ──────────────────────────────────── */
    .imp-avisos {
        max-height: 340px; overflow-y: auto;
        border: 1px solid #efe4cd; border-radius: 12px;
        background: #fffdf8;
    }
    .imp-aviso {
        padding: 9px 14px;
        font-size: .83rem; line-height: 1.45; color: #5c534a;
        border-bottom: 1px solid #f4ecdd;
    }
    .imp-aviso:last-child { border-bottom: 0; }
    .imp-avisos::-webkit-scrollbar { width: 10px; }
    .imp-avisos::-webkit-scrollbar-thumb {
        background: #e0cfa8; border-radius: 8px;
    }

    /* ── Formulario ─────────────────────────────────────────────── */
    .imp-fields {
        display: grid;
        /* Eran 2 columnas fijas. Con el tercer cargador (Servinte) se pasa a
           auto-fit: a pantalla ancha caben los tres, y por debajo de ~800px
           se reacomodan solos sin dejar un campo huérfano en otra fila. */
        grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
        gap: 18px;
    }
    @media (max-width: 767.98px) {
        .imp-fields { grid-template-columns: 1fr; }
        .imp-stats  { grid-template-columns: 1fr; }
    }
    .imp-field label {
        display: block; font-size: .8rem; font-weight: 700;
        color: #454b56; margin-bottom: 6px; text-transform: uppercase;
        letter-spacing: .04em;
    }
    .imp-field small {
        display: block; margin-top: 6px; color: #8b93a5; font-size: .78rem;
    }
    .imp-req, .imp-opt {
        display: inline-block; margin-left: 6px; padding: 1px 7px;
        border-radius: 999px; font-size: .65rem; font-weight: 700;
        text-transform: uppercase; letter-spacing: .04em;
    }
    .imp-req { background: #eef1fa; color: #2a377e; }
    .imp-opt { background: #f2f3f6; color: #8b93a5; }

    .imp-actions {
        margin-top: 20px; padding-top: 18px;
        border-top: 1px solid #eef0f5;
        display: flex; justify-content: flex-end; gap: 10px;
    }

    /* ── Flashes ────────────────────────────────────────────────── */
    .imp-flash {
        display: flex; align-items: flex-start; gap: 10px;
        border-radius: 14px; padding: 14px 18px;
        font-size: .9rem; border: 1px solid transparent;
    }
    .imp-flash i { font-size: 1.05rem; margin-top: 1px; }
    .imp-flash--ok  { background: #edf7f1; border-color: #cfe8db; color: #1f6146; }
    .imp-flash--err { background: #fdeeee; border-color: #f3cdcd; color: #96322f; }
</style>
@stop

@section('js')
<script>
// Único script de esta pantalla, y existe por una razón concreta: el cargue de
// Servinte tarda cerca de un minuto y la aplicación se sirve con un servidor de
// un solo proceso, así que mientras procesa no responde a nadie. Sin esto, el
// usuario cree que se colgó, vuelve a hacer clic y dispara un segundo cargue.
$(function () {
    var $archivo = $('#archivo_servinte');
    var $nota    = $('#imp-nota-servinte');
    var $boton   = $('#imp-enviar');

    // El aviso aparece solo cuando se elige el archivo que de verdad tarda.
    $archivo.on('change', function () {
        $nota.toggle(this.files.length > 0);
    });

    $boton.closest('form').on('submit', function () {
        var lento = $archivo.length && $archivo[0].files.length > 0;

        $boton.prop('disabled', true).html(
            '<i class="fas fa-spinner fa-spin mr-1"></i> ' +
            (lento ? 'Procesando, puede tardar un minuto...' : 'Procesando...')
        );

        if (lento) {
            $nota.show();
        }
    });

    // Datos complementarios: revisar y aplicar también tardan (miles de
    // pacientes). Bloquear el botón evita un segundo envío por impaciencia.
    $.each([['#imp-revisar', 'Revisando el extracto...'],
            ['#imp-aplicar', 'Aplicando, no cierres la página...']], function (_, par) {
        var $b = $(par[0]);
        $b.closest('form').on('submit', function () {
            $b.prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> ' + par[1]);
        });
    });

    // Tras revisar, la página vuelve arriba: se baja a la revisión para que
    // quede a la vista el botón de aplicar.
    var revision = document.getElementById('imp-revision');
    if (revision) {
        revision.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
});
</script>
@stop
