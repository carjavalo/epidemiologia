{{-- Registro manual de un paciente y su caso (lo que no vino en el archivo
     de laboratorio). Lo envía RegistroManualController@store; los errores
     llegan en la bolsa «manual» y vuelven a abrir el modal. --}}
@php
    $em = $errors->getBag('manual');
    $porGrupo = $manual['servicios']->groupBy(fn ($s) => $s->grupo?->nombre ?? 'Sin grupo')
        ->sortKeysUsing(fn ($a, $b) => ($a === 'Sin grupo') <=> ($b === 'Sin grupo') ?: strcmp($a, $b));
    $campoError = fn ($campo) => $em->has($campo) ? 'is-invalid' : '';
@endphp

<div class="modal fade" id="modalRegistroManual" tabindex="-1" role="dialog" aria-labelledby="modalRegistroManualLabel" aria-hidden="true"
     data-abrir="{{ ($em->any() || session('abrir_manual')) ? '1' : '0' }}">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <form action="{{ route('registro-manual.store') }}" method="POST" id="form-registro-manual" novalidate>
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="modalRegistroManualLabel">
                        <i class="fas fa-user-plus mr-1"></i> Paso 3 · Registro manual de paciente y caso
                    </h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>

                <div class="modal-body">
                    <p class="text-muted small mb-3">
                        Para el paciente o el caso que no vino en el archivo de laboratorio. Queda igual que lo importado:
                        después se completa en <strong>Registros</strong>.
                    </p>

                    @if($em->any())
                        <div class="alert alert-danger py-2 small">
                            @foreach($em->all() as $mensaje)<div>{{ $mensaje }}</div>@endforeach
                        </div>
                    @endif

                    {{-- ── Paciente ── --}}
                    <h6 class="rm-tit"><span class="rm-num">1</span> Paciente</h6>
                    <div class="form-row">
                        <div class="form-group col-md-4">
                            <label for="rm-documento">Documento <span class="text-danger">*</span></label>
                            <input type="text" id="rm-documento" name="identificador_unico" maxlength="30" autocomplete="off"
                                   class="form-control {{ $campoError('identificador_unico') }}" value="{{ old('identificador_unico') }}"
                                   data-url="{{ route('registro-manual.paciente') }}" required>
                            <small class="form-text js-rm-estado" aria-live="polite"></small>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="rm-tipo-doc">Tipo de documento <span class="text-danger">*</span></label>
                            <select id="rm-tipo-doc" name="tipo_identificacion" class="form-control {{ $campoError('tipo_identificacion') }}" required>
                                <option value="">— Seleccionar —</option>
                                @foreach($manual['tiposDocumento'] as $codigo => $etiqueta)
                                    <option value="{{ $codigo }}" @selected(old('tipo_identificacion') === $codigo)>{{ $etiqueta }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="rm-historia">Historia clínica</label>
                            <input type="text" id="rm-historia" name="id_historia" maxlength="30" class="form-control {{ $campoError('id_historia') }}"
                                   value="{{ old('id_historia') }}">
                        </div>
                        <div class="form-group col-md-6">
                            <label for="rm-nombre">Nombre completo <span class="text-danger">*</span></label>
                            <input type="text" id="rm-nombre" name="nombre" maxlength="150" class="form-control {{ $campoError('nombre') }}"
                                   value="{{ old('nombre') }}" required>
                        </div>
                        <div class="form-group col-md-3">
                            <label for="rm-nacimiento">Fecha de nacimiento</label>
                            <input type="date" id="rm-nacimiento" name="fecha_nacimiento" max="{{ now()->format('Y-m-d') }}"
                                   class="form-control {{ $campoError('fecha_nacimiento') }}" value="{{ old('fecha_nacimiento') }}">
                        </div>
                        <div class="form-group col-md-3">
                            <label for="rm-sexo">Sexo</label>
                            <select id="rm-sexo" name="sexo" class="form-control {{ $campoError('sexo') }}">
                                <option value="">— Seleccionar —</option>
                                <option value="F" @selected(old('sexo') === 'F')>Femenino</option>
                                <option value="M" @selected(old('sexo') === 'M')>Masculino</option>
                            </select>
                        </div>
                    </div>

                    {{-- ── Caso ── --}}
                    <h6 class="rm-tit"><span class="rm-num">2</span> Caso (muestra y microorganismo)</h6>
                    <div class="form-row">
                        <div class="form-group col-md-6">
                            <label for="rm-sede">Sede <span class="text-danger">*</span></label>
                            <select id="rm-sede" name="sede" class="form-control {{ $campoError('sede') }}" required>
                                @foreach($manual['sedes'] as $sede)
                                    <option value="{{ $sede }}" @selected(old('sede', $manual['sedes'][0]) === $sede)>{{ $sede }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-6">
                            <label for="rm-servicio">Servicio <span class="text-danger">*</span></label>
                            <select id="rm-servicio" name="ubicacion" class="form-control {{ $campoError('ubicacion') }}" required>
                                <option value="">— Seleccionar —</option>
                                @foreach($porGrupo as $grupo => $servicios)
                                    <optgroup label="{{ $grupo }}">
                                        @foreach($servicios as $s)
                                            <option value="{{ $s->nombre }}" @selected(old('ubicacion') === $s->nombre)>{{ $s->nombre }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="rm-toma">Fecha de toma <span class="text-danger">*</span></label>
                            <input type="date" id="rm-toma" name="fecha_toma_muestra" max="{{ now()->format('Y-m-d') }}"
                                   class="form-control {{ $campoError('fecha_toma_muestra') }}" value="{{ old('fecha_toma_muestra') }}" required>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="rm-muestra">Tipo de muestra</label>
                            <select id="rm-muestra" name="tipo_muestra" class="form-control {{ $campoError('tipo_muestra') }}">
                                <option value="">— Seleccionar —</option>
                                @foreach($manual['tiposMuestra'] as $tm)
                                    <option value="{{ $tm }}" @selected(old('tipo_muestra') === $tm)>{{ $tm }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="rm-reporte">N° de reporte</label>
                            <input type="text" id="rm-reporte" name="n_reporte" maxlength="60" class="form-control {{ $campoError('n_reporte') }}"
                                   value="{{ old('n_reporte') }}">
                        </div>
                        <div class="form-group col-md-12">
                            <label for="rm-micro">Microorganismo <span class="text-danger">*</span></label>
                            <input type="text" id="rm-micro" name="microorganismo" maxlength="255" list="rm-micro-lista" autocomplete="off"
                                   class="form-control {{ $campoError('microorganismo') }}" value="{{ old('microorganismo') }}"
                                   placeholder="Escribe y elige de la lista: así queda igual que en el archivo del laboratorio" required>
                            <datalist id="rm-micro-lista">
                                @foreach($manual['microorganismos'] as $m)<option value="{{ $m }}">@endforeach
                            </datalist>
                            <div class="r-aviso r-aviso--adv js-aviso-toxico mt-2" role="status" style="display:none;">
                                <i class="fas fa-biohazard"></i>
                                <span><b>Microorganismo tóxico: <span class="js-toxico-nombre"></span></b> <span class="js-toxico-texto"></span></span>
                            </div>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="rm-sensibles">Sensibles</label>
                            <textarea id="rm-sensibles" name="sensibles" rows="2" class="form-control">{{ old('sensibles') }}</textarea>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="rm-intermedios">Intermedios</label>
                            <textarea id="rm-intermedios" name="intermedios" rows="2" class="form-control">{{ old('intermedios') }}</textarea>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="rm-resistentes">Resistentes</label>
                            <textarea id="rm-resistentes" name="resistentes" rows="2" class="form-control">{{ old('resistentes') }}</textarea>
                        </div>
                        <div class="form-group col-md-12 mb-0">
                            <label for="rm-marcadores">Marcadores de resistencia</label>
                            <input type="text" id="rm-marcadores" name="marcadores_resistencia" maxlength="500" class="form-control"
                                   value="{{ old('marcadores_resistencia') }}">
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save mr-1"></i> Registrar paciente y caso
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
