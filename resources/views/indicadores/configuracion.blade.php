@extends('adminlte::page')

@section('title', 'Configuración de indicadores')

@use('App\Support\Indicadores', 'I')
@use('App\Support\Estandarizador')

@php
    $porSede = $salas->groupBy('sede');
    $hoy = now();
    $claveSitios = fn (array $textos) => array_map(fn ($t) => Estandarizador::clave($t), $textos);
@endphp

@section('content_header')
    <h1 style="font-size:1.6rem;margin-bottom:0;"><i class="fas fa-sliders-h mr-2"></i>Configuración de indicadores</h1>
@stop

@section('content')
    @include('indicadores.partials.nav', ['activa' => 'configuracion'])

    <nav class="ind-saltos">
        <a href="#reglas">Reglas de conteo</a>
        <a href="#salas">Salas y grupos</a>
        <a href="#camas">Camas instaladas</a>
        <a href="#servicios">Servicios → sala</a>
        <a href="#importar">Importar desde las hojas</a>
    </nav>

    {{-- ── Reglas de conteo ─────────────────────────────────────────── --}}
    <section class="ind-card ind-conf" id="reglas">
        <header>
            <div>
                <h3>Reglas de conteo de infecciones</h3>
                <p>Qué registros de seguimiento microbiológico cuentan como infección, en qué mes caen y qué sitio corresponde a cada dispositivo.</p>
            </div>
        </header>
        <form method="POST" action="{{ route('indicadores.reglas') }}" class="cuerpo">
            @csrf
            <h4>Clasificaciones que cuentan como IAAS</h4>
            <div class="ind-checks">
                @foreach(array_keys(I::CLASIFICACIONES) as $c)
                    <label><input type="checkbox" name="clasificaciones[]" value="{{ $c }}" @checked(in_array($c, $reglas['clasificaciones'], true))> {{ $c }}</label>
                @endforeach
            </div>
            <small class="text-muted d-block mt-1">La hoja de días cama tenía marcadas «Infección» e «Infección sin Mios». La página Conteo de IAAS cuenta además «Infección Polimicrobiano».</small>

            <div class="row">
                <div class="col-md-6">
                    <h4>Fecha que define el mes</h4>
                    <div class="ind-checks" style="flex-direction:column;">
                        <label><input type="radio" name="fecha" value="fecha_toma_muestra" @checked($reglas['fecha'] === 'fecha_toma_muestra')> Fecha de toma de muestra</label>
                        <label><input type="radio" name="fecha" value="fecha_dx_infeccion" @checked($reglas['fecha'] === 'fecha_dx_infeccion')> Fecha de diagnóstico de la infección (si falta, la de toma de muestra)</label>
                    </div>
                </div>
                <div class="col-md-6">
                    <h4>Qué se cuenta</h4>
                    <div class="ind-checks" style="flex-direction:column;">
                        <label><input type="radio" name="unidad" value="registro" @checked($reglas['unidad'] === 'registro')> Cada registro (como la hoja)</label>
                        <label><input type="radio" name="unidad" value="caso" @checked($reglas['unidad'] === 'caso')> Cada caso una vez, aunque tenga varias muestras</label>
                    </div>
                </div>
            </div>

            <h4>Sitio de infección de cada dispositivo</h4>
            <div class="row">
                @foreach(['u' => 'Catéter urinario', 'v' => 'Ventilación mecánica', 'p' => 'Catéter PICC', 'c' => 'Catéter venoso central'] as $k => $nombre)
                    @php($elegidos = $claveSitios((array) ($reglas['sitios'][$k] ?? [])))
                    <div class="col-md-6 col-xl-3 mb-2">
                        <label for="sitios-{{ $k }}" style="font-size:.85rem;">{{ $nombre }}</label>
                        <select multiple size="6" name="sitios[{{ $k }}][]" id="sitios-{{ $k }}" class="form-control" style="font-size:.8rem;">
                            @foreach($sitios as $s)
                                <option value="{{ $s }}" @selected(in_array(Estandarizador::clave($s), $elegidos, true))>{{ $s }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
            </div>
            <small class="text-muted d-block mb-3">Ctrl + clic para elegir varios. Una infección por dispositivo es una IAAS cuyo sitio es uno de estos.</small>

            <button type="submit" class="r-btn"><i class="fas fa-save mr-1"></i> Guardar reglas</button>
        </form>
    </section>

    {{-- ── Salas y grupos ──────────────────────────────────────────── --}}
    <section class="ind-card" id="salas">
        <header>
            <div>
                <h3>Salas y grupos de totales</h3>
                <p>Las filas de los indicadores. El orden es el de las tablas; los grupos arman los totales (UCI adulto, hospitalización adultos…).</p>
            </div>
        </header>
        <form method="POST" action="{{ route('indicadores.salas') }}">
            @csrf
            <div class="ind-scroll">
                <table class="ind-tabla">
                    <thead>
                        <tr><th>Nombre</th><th>Sede</th><th>Orden</th><th style="text-align:left;">Grupos</th><th>Días<br>dispositivo</th><th>Activa</th><th>Camas<br>hoy</th></tr>
                    </thead>
                    <tbody>
                        @foreach($salas as $s)
                            <tr>
                                <td><input type="text" name="salas[{{ $s->id }}][nombre]" value="{{ old("salas.{$s->id}.nombre", $s->nombre) }}" class="form-control form-control-sm" style="min-width:220px;" aria-label="Nombre"></td>
                                <td>
                                    <select name="salas[{{ $s->id }}][sede]" class="form-control form-control-sm" aria-label="Sede">
                                        @foreach(I::SEDES as $sede)<option @selected($s->sede === $sede)>{{ $sede }}</option>@endforeach
                                    </select>
                                </td>
                                <td><input type="number" min="0" max="999" name="salas[{{ $s->id }}][orden]" value="{{ $s->orden }}" class="form-control form-control-sm" style="width:72px;" aria-label="Orden"></td>
                                <td style="text-align:left;">
                                    <div class="ind-grupos">
                                        @foreach(I::GRUPOS as $g => $etq)
                                            <label><input type="checkbox" name="salas[{{ $s->id }}][grupos][]" value="{{ $g }}" @checked($s->enGrupo($g))> {{ $etq }}</label>
                                        @endforeach
                                    </div>
                                </td>
                                <td><input type="checkbox" name="salas[{{ $s->id }}][usa_dispositivos]" value="1" @checked($s->usa_dispositivos) aria-label="Lleva días dispositivo"></td>
                                <td><input type="checkbox" name="salas[{{ $s->id }}][activo]" value="1" @checked($s->activo) aria-label="Activa"></td>
                                <td>{{ I::camasVigentes($s->capacidades, $hoy) ?? '—' }}</td>
                            </tr>
                        @endforeach
                        <tr>
                            <td><input type="text" name="nueva[nombre]" value="{{ old('nueva.nombre') }}" placeholder="Nueva sala…" class="form-control form-control-sm" aria-label="Nombre de la nueva sala"></td>
                            <td>
                                <select name="nueva[sede]" class="form-control form-control-sm" aria-label="Sede de la nueva sala">
                                    @foreach(I::SEDES as $sede)<option>{{ $sede }}</option>@endforeach
                                </select>
                            </td>
                            <td><input type="number" min="0" max="999" name="nueva[orden]" placeholder="99" class="form-control form-control-sm" style="width:72px;" aria-label="Orden de la nueva sala"></td>
                            <td colspan="4" style="text-align:left;color:var(--r-muted);font-size:.8rem;">Los grupos y las camas se asignan después de crearla.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="cuerpo"><button type="submit" class="r-btn"><i class="fas fa-save mr-1"></i> Guardar salas</button></div>
        </form>
    </section>

    {{-- ── Camas instaladas ────────────────────────────────────────── --}}
    <section class="ind-card" id="camas">
        <header>
            <div>
                <h3>Camas instaladas</h3>
                <p>Cada cambio con su fecha. Sirven para calcular los días cama disponible cuando no se digitan: si cambian a mitad de mes, cada parte cuenta con sus camas.</p>
            </div>
        </header>
        <div class="cuerpo">
            <form method="POST" action="{{ route('indicadores.camas') }}" class="ind-filtros" style="margin-bottom:12px;">
                @csrf
                <label>Sala
                    <select name="sala_id" required>
                        @foreach($porSede as $sede => $lista)
                            <optgroup label="{{ $sede }}">
                                @foreach($lista as $s)<option value="{{ $s->id }}">{{ $s->nombre }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
                <label>Camas <input type="number" name="camas" min="0" max="999" required style="width:90px;"></label>
                <label>Desde <input type="date" name="vigente_desde" required value="{{ $hoy->format('Y-m-d') }}"></label>
                <button type="submit" class="r-btn"><i class="fas fa-plus mr-1"></i> Registrar cambio</button>
            </form>

            <details>
                <summary style="cursor:pointer;font-weight:600;">Ver historial por sala</summary>
                <div class="ind-scroll mt-2">
                    <table class="ind-tabla">
                        <tbody>
                            @foreach($salas as $s)
                                <tr>
                                    <td>{{ $s->nombre }} <small class="text-muted">· {{ $s->sede }}</small></td>
                                    <td style="text-align:left;white-space:normal;">
                                        @forelse($s->capacidades as $v)
                                            <form method="POST" action="{{ route('indicadores.camas.eliminar', $v) }}" class="ind-vig">
                                                @csrf @method('DELETE')
                                                {{ $v->camas }} desde {{ $v->vigente_desde->format('d/m/Y') }}
                                                <button type="submit" title="Eliminar esta vigencia" aria-label="Eliminar {{ $v->camas }} camas desde {{ $v->vigente_desde->format('d/m/Y') }}"><i class="fas fa-times"></i></button>
                                            </form>
                                        @empty
                                            <span class="text-muted">Sin camas registradas</span>
                                        @endforelse
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        </div>
    </section>

    {{-- ── Servicios → sala ────────────────────────────────────────── --}}
    <section class="ind-card" id="servicios">
        <header>
            <div>
                <h3>Servicios → sala</h3>
                <p>En qué sala se cuenta la infección de cada servicio. Los nombres crudos de producción pasan antes por las equivalencias de servicio.</p>
            </div>
            @if($iaasSinSala)
                <span class="ind-chip adv">{{ count($iaasSinSala) }} servicio(s) con IAAS sin sala</span>
            @endif
        </header>
        <form method="POST" action="{{ route('indicadores.servicios') }}">
            @csrf
            <div class="ind-scroll" style="max-height:560px;">
                <table class="ind-tabla">
                    <thead><tr><th>Servicio</th><th style="text-align:left;">Sala</th><th>IAAS sin sala<br>(este año y el anterior)</th></tr></thead>
                    <tbody>
                        @foreach($servicios as $clave => $nombre)
                            @php($actual = $mapeo[$clave]->sala_id ?? null)
                            <tr>
                                <td>{{ $nombre }}<input type="hidden" name="servicios[{{ $loop->index }}][servicio]" value="{{ $nombre }}"></td>
                                <td style="text-align:left;">
                                    <select name="servicios[{{ $loop->index }}][sala_id]" class="form-control form-control-sm" aria-label="Sala de {{ $nombre }}">
                                        <option value="">— No cuenta en ninguna sala —</option>
                                        @foreach($porSede as $sede => $lista)
                                            <optgroup label="{{ $sede }}">
                                                @foreach($lista as $s)<option value="{{ $s->id }}" @selected($actual === $s->id)>{{ $s->nombre }}</option>@endforeach
                                            </optgroup>
                                        @endforeach
                                    </select>
                                </td>
                                <td>@if(isset($iaasSinSala[$clave]))<span class="ind-chip adv">{{ $iaasSinSala[$clave] }}</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="cuerpo"><button type="submit" class="r-btn"><i class="fas fa-save mr-1"></i> Guardar asignación</button></div>
        </form>
    </section>

    {{-- ── Importar ────────────────────────────────────────────────── --}}
    <section class="ind-card" id="importar">
        <header>
            <div>
                <h3>Importar desde las hojas de Google</h3>
                <p>Trae lo que ya está digitado en las hojas «DIAS CAMA OCUPADA_CAMA DISPONIBLE» y «DIAS DISPOSITIVO».</p>
            </div>
        </header>
        <form method="POST" action="{{ route('indicadores.importar') }}" enctype="multipart/form-data" class="cuerpo">
            @csrf
            <ol style="padding-left:18px;font-size:.9rem;">
                <li>Abra la hoja en Google Sheets y use <b>Archivo → Descargar → Microsoft Excel (.xlsx)</b>.</li>
                <li>Súbala aquí, una hoja a la vez. La app reconoce cuál es por sus pestañas.</li>
                <li>Se toman los días cama ocupada y disponible y los días de cada dispositivo. Las infecciones, tasas y totales de la hoja no se importan: los calcula la app.</li>
            </ol>
            <div class="ind-filtros" style="margin:0;">
                <label>Archivo .xlsx <input type="file" name="archivo" accept=".xlsx" required></label>
                <label>Año de los datos <input type="number" name="anio" min="2020" max="2100" value="{{ $hoy->year }}" required style="width:100px;"></label>
                <button type="submit" class="r-btn"><i class="fas fa-file-import mr-1"></i> Importar</button>
            </div>
            <small class="text-muted d-block mt-2">Solo se reemplazan las casillas que traen número. Los meses cerrados no se tocan.</small>
        </form>
    </section>
@stop

@section('css')
    @include('indicadores.partials.estilos')
@stop
