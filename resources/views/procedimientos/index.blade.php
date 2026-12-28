@extends('adminlte::page')

@section('title', 'Procedimientos')

@section('content_top_nav_right')
    @include('partials.notificaciones-bell')
@stop

@section('content_header')
    <div class="proc-head">
        <div>
            <h1 class="proc-title"><i class="fas fa-notes-medical mr-2"></i>Procedimientos</h1>
            <p class="proc-sub">Importación de bases y listado de procedimientos cargados.</p>
        </div>
        <div class="proc-head-actions">
            <button type="button" class="btn btn-primary" data-toggle="modal" data-target="#modalImportarBases">
                <i class="fas fa-database mr-1"></i> Importar bases de datos
            </button>
            @if($manual['puede'])
                <button type="button" class="btn btn-outline-primary"
                        data-toggle="modal" data-target="#modalRegistroManual"
                        @if($totalPacientes === 0) disabled title="Primero importa una de las dos bases" @endif>
                    <i class="fas fa-user-plus mr-1"></i> Registro manual
                </button>
            @endif
        </div>
    </div>
@stop

@section('content')

    <div class="proc-bento">

        {{-- ── Alertas ──────────────────────────────────────────────────── --}}
        @if (session('success'))
            <div class="proc-cell proc-cell--full">
                <div class="proc-flash proc-flash--ok">
                    <i class="fas fa-check-circle"></i>
                    <span>
                        {{ session('success') }}
                        @if(session('registro_manual'))
                            <a href="{{ session('registro_manual')['url'] }}" class="ml-1" style="font-weight:700;">
                                Abrir a {{ session('registro_manual')['nombre'] }} en Registros <i class="fas fa-arrow-right"></i>
                            </a>
                        @endif
                    </span>
                </div>
            </div>
        @endif

        @if (session('error'))
            <div class="proc-cell proc-cell--full">
                <div class="proc-flash proc-flash--err">
                    <i class="fas fa-exclamation-circle"></i>
                    <span>{{ session('error') }}</span>
                </div>
            </div>
        @endif

        @if ($errors->any())
            <div class="proc-cell proc-cell--full">
                <div class="proc-flash proc-flash--err">
                    <i class="fas fa-exclamation-circle"></i>
                    <div>
                        @foreach ($errors->all() as $error)
                            <div>{{ $error }}</div>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif

        @if(session('resultado_epidemiologia') || session('resultado_proa'))
            <div class="proc-cell proc-cell--full">
                @include('seguimiento.partials.resultado-importacion')
            </div>
        @endif

        {{-- ── Estado de las bases ──────────────────────────────────────── --}}
        <div class="proc-cell proc-cell--half">
            <div class="proc-card proc-card--epi">
                <div class="proc-card-head">
                    <span class="proc-ico proc-ico--epi"><i class="fas fa-vial"></i></span>
                    <div>
                        <h3>Base de Microbiología</h3>
                        <p class="proc-card-sub">Pacientes, microorganismos y antibiogramas.</p>
                    </div>
                </div>

                <div class="proc-stats">
                    <div class="proc-stat">
                        <span class="proc-stat-num">{{ $pacientesMicro }}</span>
                        <span class="proc-stat-lbl">Pacientes</span>
                    </div>
                    <div class="proc-stat">
                        <span class="proc-stat-num">{{ $totalSeguimientos }}</span>
                        <span class="proc-stat-lbl">Seguimientos</span>
                    </div>
                </div>

                @if(($totalPacientes ?? 0) === 0)
                    <p class="proc-hint"><i class="fas fa-info-circle mr-1"></i>
                        Todavía no hay pacientes. Se crean con la primera base que importes, microbiología o PROA.</p>
                @endif

                @can('admin')
                    <div class="proc-card-foot">
                        <form action="{{ route('epidemiologia.vaciar') }}" method="POST" class="form-vaciar"
                              data-que="Microbiología"
                              data-detalle="{{ $totalSeguimientos }} seguimiento(s) y {{ $totalPacientes - $pacientesProa }} paciente(s)"
                              data-queda="{{ $pacientesProa > 0 ? "Se conservan {$pacientesProa} paciente(s) que tienen PROA." : '' }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                    @if($totalSeguimientos === 0 && $totalPacientes === 0) disabled title="No hay datos que eliminar" @endif>
                                <i class="fas fa-trash mr-1"></i> Vaciar microbiología
                            </button>
                        </form>
                    </div>
                @endcan
            </div>
        </div>

        <div class="proc-cell proc-cell--half">
            <div class="proc-card proc-card--proa">
                <div class="proc-card-head">
                    <span class="proc-ico proc-ico--proa"><i class="fas fa-capsules"></i></span>
                    <div>
                        <h3>Base de PROA</h3>
                        <p class="proc-card-sub">Órdenes de antibióticos e intervenciones registradas.</p>
                    </div>
                </div>

                <div class="proc-stats">
                    <div class="proc-stat">
                        <span class="proc-stat-num">{{ $pacientesProa }}</span>
                        <span class="proc-stat-lbl">Pacientes</span>
                    </div>
                    <div class="proc-stat">
                        <span class="proc-stat-num">{{ $totalDetallesProa }}</span>
                        <span class="proc-stat-lbl">Órdenes</span>
                    </div>
                    <div class="proc-stat">
                        <span class="proc-stat-num">{{ $totalIntervenciones }}</span>
                        <span class="proc-stat-lbl">Intervenciones</span>
                    </div>
                </div>

                @can('admin')
                    <div class="proc-card-foot">
                        <form action="{{ route('proa.vaciar') }}" method="POST" class="form-vaciar"
                              data-que="PROA"
                              data-detalle="{{ $totalDetallesProa }} orden(es) y {{ $totalIntervenciones }} intervención(es)"
                              data-queda="También se eliminan los pacientes que solo existen por PROA.">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                    @if($totalDetallesProa === 0 && $totalIntervenciones === 0) disabled title="No hay datos que eliminar" @endif>
                                <i class="fas fa-trash mr-1"></i> Vaciar PROA
                            </button>
                        </form>
                    </div>
                @endcan
            </div>
        </div>

        {{-- ── Registro manual ──────────────────────────────────────────── --}}
        @if($manual['puede'])
            <div class="proc-cell proc-cell--full">
                <div class="proc-card proc-card--manual">
                    <div class="proc-card-head" style="margin-bottom:0;align-items:center;">
                        <span class="proc-ico proc-ico--manual"><i class="fas fa-user-plus"></i></span>
                        <div>
                            <h3>Registro manual de paciente y caso</h3>
                            <p class="proc-card-sub">
                                Para el paciente o la muestra que no vino en el archivo de laboratorio. Se registra el paciente
                                (o se completa si ya existe) con su microorganismo, y después se diligencia en Registros.
                            </p>
                        </div>
                        <button type="button" class="btn btn-outline-primary" style="margin-left:auto;white-space:nowrap;"
                                data-toggle="modal" data-target="#modalRegistroManual"
                                @if($totalPacientes === 0) disabled title="Primero importa una de las dos bases" @endif>
                            <i class="fas fa-user-plus mr-1"></i> Registrar paciente
                        </button>
                    </div>
                    @if($totalPacientes === 0)
                        <p class="proc-hint">Primero importa una de las dos bases: el registro manual es para completar lo que no traigan.</p>
                    @endif
                </div>
            </div>
        @endif

        {{-- ── Listado de procedimientos ────────────────────────────────── --}}
        <div class="proc-cell proc-cell--full">
            <div class="proc-card proc-card--tabla">
                <div class="proc-card-head">
                    <span class="proc-ico"><i class="fas fa-list-ul"></i></span>
                    <div>
                        <h3>Procedimientos cargados</h3>
                        <p class="proc-card-sub">Cada importación de PROA genera un procedimiento.</p>
                    </div>
                    <span class="proc-badge">{{ $procedimientos->total() }}</span>
                </div>

                <div class="proc-tabla-wrap">
                    <table class="proc-tabla">
                        <thead>
                            <tr>
                                <th style="width: 80px;">ID</th>
                                <th>Nombre del procedimiento</th>
                                <th style="width: 190px;">Fecha</th>
                                <th style="width: 120px;" class="text-right">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($procedimientos as $procedimiento)
                                <tr>
                                    <td class="proc-id">#{{ $procedimiento->id_procedimiento }}</td>
                                    <td class="proc-nombre">{{ $procedimiento->Nom_procedimiento }}</td>
                                    <td class="proc-fecha">
                                        {{ $procedimiento->fecha_procedimiento
                                            ? $procedimiento->fecha_procedimiento->format('d/m/Y H:i')
                                            : '—' }}
                                    </td>
                                    <td class="text-right">
                                        <a href="{{ route('procedimientos.show', $procedimiento->id_procedimiento) }}"
                                           class="btn btn-sm btn-outline-primary" title="Ver detalle">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                        @can('admin')
                                        <form action="{{ route('procedimientos.destroy', $procedimiento->id_procedimiento) }}"
                                              method="POST" class="d-inline form-eliminar">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Eliminar">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                        @endcan
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4">
                                        <div class="proc-vacio">
                                            <i class="fas fa-inbox"></i>
                                            <p>No hay procedimientos registrados todavía.</p>
                                            <small>Importa un archivo PROA para crear el primero.</small>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if($procedimientos->hasPages())
                    <div class="proc-paginacion">
                        {{ $procedimientos->links() }}
                    </div>
                @endif
            </div>
        </div>

    </div>

    {{-- ================================================================= --}}
    {{-- Modales de importación                                            --}}
    {{-- ================================================================= --}}

    @if($manual['puede'])
        @include('procedimientos.partials.registro-manual')
    @endif

    {{-- Importación de las bases de datos: un solo formulario con las dos fuentes --}}
    <div class="modal fade" id="modalImportarBases" tabindex="-1" role="dialog" aria-labelledby="modalImportarBasesLabel" aria-hidden="true">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <form action="{{ route('seguimiento.importar.procesar') }}" method="POST" enctype="multipart/form-data" id="form-importar-bases">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title" id="modalImportarBasesLabel">
                            <i class="fas fa-database mr-1"></i> Importar bases de datos
                        </h5>
                        <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="modal-body">
                        @include('seguimiento.partials.campos-importar', ['prefijo' => 'proc'])
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-primary" id="btnImportar">
                            <i class="fas fa-upload mr-1"></i> Importar
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

@stop

@section('css')
    <link rel="stylesheet" href="/css/admin_custom.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<style>
    /* ── Encabezado ─────────────────────────────────────────────── */
    .proc-head {
        display: flex; align-items: flex-start; justify-content: space-between;
        flex-wrap: wrap; gap: 12px;
    }
    .proc-title { font-size: 1.6rem; font-weight: 700; color: #262b34; margin: 0; }
    .proc-sub   { margin: .3rem 0 0; color: #6b7280; font-size: .9rem; }
    .proc-head-actions { display: flex; gap: 10px; flex-wrap: wrap; }

    /* ── Bento grid ─────────────────────────────────────────────── */
    .proc-bento {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 18px;
        align-items: start;
    }
    .proc-cell--full { grid-column: 1 / -1; }
    .proc-cell--half { grid-column: span 1; }

    @media (max-width: 991.98px) {
        .proc-bento { grid-template-columns: 1fr; }
        .proc-cell--half { grid-column: 1 / -1; }
    }

    /* ── Tarjetas ───────────────────────────────────────────────── */
    .proc-card {
        background: rgba(255, 255, 255, 0.97);
        border: 1px solid #e5e7f0;
        border-radius: 16px;
        padding: 22px 24px;
        box-shadow: none;
        height: 100%;
        display: flex;
        flex-direction: column;
    }
    .proc-card--epi  { border-top: 3px solid #2a377e; }
    .proc-card--proa { border-top: 3px solid #2e7d5b; }

    .proc-card-head {
        display: flex; align-items: flex-start; gap: 12px; margin-bottom: 18px;
    }
    .proc-card-head h3 {
        font-size: 1rem; font-weight: 700; color: #262b34; margin: 0;
    }
    .proc-card-sub {
        margin: .25rem 0 0; font-size: .84rem; color: #6b7280; line-height: 1.45;
    }
    .proc-ico {
        flex: 0 0 auto;
        width: 38px; height: 38px; border-radius: 11px;
        display: inline-flex; align-items: center; justify-content: center;
        background: #eef1fa; color: #2a377e; font-size: 1rem;
    }
    .proc-ico--proa { background: #e9f3ee; color: #2e7d5b; }
    .proc-card--manual { border-top: 3px solid #7c5cbf; padding: 18px 24px; }
    .proc-ico--manual { background: #f1ecfa; color: #7c5cbf; }
    #modalRegistroManual .rm-tit { font-size: .9rem; font-weight: 700; color: #262b34; margin: 4px 0 10px;
                                   display: flex; align-items: center; gap: 8px; }
    #modalRegistroManual .rm-num { width: 22px; height: 22px; border-radius: 50%; background: #2a377e; color: #fff;
                                   display: inline-flex; align-items: center; justify-content: center; font-size: .75rem; }
    #modalRegistroManual label { font-size: .82rem; font-weight: 600; margin-bottom: 3px; }
    #modalRegistroManual .form-row + .rm-tit { margin-top: 10px; padding-top: 14px; border-top: 1px solid #eef0f5; }
    .proc-badge {
        margin-left: auto;
        background: #eef1fa; color: #2a377e;
        border-radius: 999px; padding: 4px 13px;
        font-size: .8rem; font-weight: 700;
    }

    /* ── Estadísticas ───────────────────────────────────────────── */
    .proc-stats {
        display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px;
    }
    .proc-stat {
        background: #f7f8fb; border: 1px solid #edeff6;
        border-radius: 12px; padding: 14px 16px;
    }
    .proc-stat-num {
        display: block; font-size: 1.7rem; font-weight: 700;
        color: #262b34; line-height: 1.1;
    }
    .proc-stat-lbl {
        display: block; margin-top: 3px;
        font-size: .72rem; text-transform: uppercase; letter-spacing: .05em;
        color: #8b93a5; font-weight: 600;
    }
    .proc-hint {
        margin: 14px 0 0; font-size: .82rem; color: #8a6d3b;
        background: #fdf6e9; border: 1px solid #f2e3c4;
        border-radius: 10px; padding: 9px 12px;
    }
    .proc-card-foot {
        margin-top: auto; padding-top: 18px;
        border-top: 1px solid #eef0f5;
    }
    .proc-card-foot form { margin: 0; }

    /* ── Tabla ──────────────────────────────────────────────────── */
    .proc-tabla-wrap { overflow-x: auto; }
    .proc-tabla {
        width: 100%; border-collapse: separate; border-spacing: 0;
    }
    .proc-tabla thead th {
        background: #f5f6fa;
        color: #5a6172;
        font-size: .72rem; font-weight: 700;
        text-transform: uppercase; letter-spacing: .06em;
        padding: 11px 14px;
        border-bottom: 1px solid #e5e7f0;
        white-space: nowrap;
    }
    .proc-tabla thead th:first-child { border-radius: 10px 0 0 0; }
    .proc-tabla thead th:last-child  { border-radius: 0 10px 0 0; }
    .proc-tabla tbody td {
        padding: 13px 14px;
        border-bottom: 1px solid #f0f2f7;
        font-size: .88rem; color: #454b56;
        vertical-align: middle;
    }
    .proc-tabla tbody tr:last-child td { border-bottom: 0; }
    .proc-tabla tbody tr { transition: background-color .15s ease; }
    .proc-tabla tbody tr:hover { background: #f9fafd; }
    .proc-id     { color: #8b93a5; font-variant-numeric: tabular-nums; }
    .proc-nombre { font-weight: 600; color: #262b34; }
    .proc-fecha  { color: #6b7280; font-variant-numeric: tabular-nums; white-space: nowrap; }

    .proc-vacio {
        text-align: center; padding: 42px 20px; color: #8b93a5;
    }
    .proc-vacio i { font-size: 2.1rem; opacity: .45; }
    .proc-vacio p { margin: 12px 0 2px; font-weight: 600; color: #6b7280; }
    .proc-vacio small { font-size: .82rem; }

    .proc-paginacion {
        display: flex; justify-content: center;
        margin-top: 18px; padding-top: 16px;
        border-top: 1px solid #eef0f5;
    }
    .proc-paginacion .pagination { margin: 0; }

    /* ── Flashes ────────────────────────────────────────────────── */
    .proc-flash {
        display: flex; align-items: flex-start; gap: 10px;
        border-radius: 14px; padding: 14px 18px;
        font-size: .9rem; border: 1px solid transparent;
    }
    .proc-flash i { font-size: 1.05rem; margin-top: 1px; }
    .proc-flash--ok  { background: #edf7f1; border-color: #cfe8db; color: #1f6146; }
    .proc-flash--err { background: #fdeeee; border-color: #f3cdcd; color: #96322f; }

    /* ── Modales ────────────────────────────────────────────────── */
    .modal-content { border: 0; border-radius: 16px; overflow: hidden; }
    .modal-header {
        background: #2a377e; color: #fff; border-bottom: 0; padding: 16px 22px;
    }
    .modal-header .modal-title { font-size: 1rem; font-weight: 700; }
    .modal-header .close { color: #fff; opacity: .8; text-shadow: none; }
    .modal-header .close:hover { opacity: 1; }
    .modal-body   { padding: 22px; }
    .modal-footer { border-top: 1px solid #eef0f5; padding: 14px 22px; }
</style>
@stop

@section('js')
    @if($manual['puede'])
        @include('partials.aviso-toxico')
        <script>
            (function () {
                var $modal = $('#modalRegistroManual');
                if (!$modal.length) { return; }

                // Si el envío falló, el modal vuelve abierto con lo escrito.
                if ($modal.data('abrir') == 1) { $modal.modal('show'); }

                // Microorganismo tóxico: aviso informativo al escribirlo o elegirlo.
                var micro = document.getElementById('rm-micro');
                var aviso = $modal.find('.js-aviso-toxico')[0];
                var revisar = function () { window.pintarAvisoToxico(aviso, micro.value); };
                micro.addEventListener('input', revisar);
                micro.addEventListener('change', revisar);
                revisar();

                // Paciente existente: se prellenan sus datos para no escribirlos
                // dos veces ni distinto de lo que la base ya tiene.
                var doc = document.getElementById('rm-documento');
                var estado = $modal.find('.js-rm-estado');
                var ultimo = null;
                var buscar = function () {
                    var valor = doc.value.replace(/[\s.]+/g, '');
                    if (valor === '' || valor === ultimo) { return; }
                    ultimo = valor;
                    estado.removeClass('text-success text-info').text('Buscando…');
                    $.getJSON(doc.dataset.url, { documento: valor }).done(function (p) {
                        if (!p.existe) {
                            estado.addClass('text-info').text('Paciente nuevo: se creará con estos datos.');
                            return;
                        }
                        var poner = function (id, val) { var el = document.getElementById(id); if (val && !el.value) { el.value = val; } };
                        poner('rm-nombre', p.nombre);
                        poner('rm-tipo-doc', p.tipo_identificacion);
                        poner('rm-nacimiento', p.fecha_nacimiento);
                        poner('rm-sexo', p.sexo);
                        poner('rm-historia', p.id_historia);
                        estado.addClass('text-success').text('Paciente existente (' + p.muestras + ' muestra(s)): se le agrega este caso.');
                    }).fail(function () { estado.text(''); ultimo = null; });
                };
                doc.addEventListener('change', buscar);
                doc.addEventListener('blur', buscar);
            })();
        </script>
    @endif
    <script>
        $(document).ready(function () {
            // Nombre del archivo elegido en cada campo
            $('#form-importar-bases .custom-file-input').on('change', function () {
                var nombre = this.files.length ? this.files[0].name : '';
                $(this).next('.custom-file-label').text(nombre || 'Seleccionar archivo...');
            });

            // Un solo envío: los archivos grandes tardan y el botón se vuelve a pulsar
            $('#form-importar-bases').on('submit', function () {
                $('#btnImportar').prop('disabled', true).html(
                    '<span class="spinner-border spinner-border-sm mr-1" role="status"></span> Importando...'
                );
            });

            // Vaciar una base completa: exige escribir ELIMINAR
            $('.form-vaciar').on('submit', function (e) {
                e.preventDefault();
                var form = this;
                var que = $(form).data('que');
                var detalle = $(form).data('detalle');

                Swal.fire({
                    title: '¿Vaciar la base de ' + que + '?',
                    html: 'Se eliminarán <strong>' + detalle + '</strong>.<br>' +
                          ($(form).data('queda') ? $(form).data('queda') + '<br>' : '') +
                          'Esta acción <strong>no se puede deshacer</strong>.<br><br>' +
                          'Escribe <code>ELIMINAR</code> para confirmar:',
                    icon: 'warning',
                    input: 'text',
                    inputPlaceholder: 'ELIMINAR',
                    showCancelButton: true,
                    confirmButtonColor: '#d33',
                    confirmButtonText: 'Sí, vaciar',
                    cancelButtonText: 'Cancelar',
                    preConfirm: function (valor) {
                        if (valor !== 'ELIMINAR') {
                            Swal.showValidationMessage('Debes escribir exactamente ELIMINAR');
                            return false;
                        }
                        return true;
                    }
                }).then(function (r) {
                    if (r.isConfirmed) {
                        form.submit();
                    }
                });
            });

            // Confirmar eliminación con SweetAlert
            $('.form-eliminar').on('submit', function (e) {
                e.preventDefault();
                var form = this;
                Swal.fire({
                    title: '¿Eliminar procedimiento?',
                    text: 'Se eliminarán también sus órdenes, las intervenciones registradas sobre ellas y los pacientes que solo existen por este archivo. Si otro archivo cargado traía las mismas órdenes, también se van: se recuperan al volver a subirlo, pero sus intervenciones no.',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#d33',
                    cancelButtonColor: '#6c757d',
                    confirmButtonText: 'Sí, eliminar',
                    cancelButtonText: 'Cancelar'
                }).then(function (result) {
                    if (result.isConfirmed) {
                        form.submit();
                    }
                });
            });

            // Si hay errores de validación, reabrir el modal automáticamente
            @if ($errors->any())
                $('#modalImportarBases').modal('show');
            @endif
        });
    </script>
@stop
