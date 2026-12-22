{{-- Pestaña «Textos que llegan»: cada texto de los archivos y su servicio. --}}
<form method="GET" class="r-buscar">
    <input type="hidden" name="vista" value="textos">
    @if($estado !== 'todos')<input type="hidden" name="estado" value="{{ $estado }}">@endif
    <label class="r-buscar-caja">
        <i class="fas fa-search"></i>
        <input type="text" name="q" value="{{ request('q') }}" placeholder="Buscar por texto del archivo o por servicio…" aria-label="Buscar texto">
    </label>
    <button type="submit" class="r-btn">Buscar</button>
</form>

<div class="srv-filtros" role="group" aria-label="Filtrar textos">
    @foreach([
        'todos'      => ['Todos', $nTextos],
        'sin'        => ['Sin vincular', $nSinVincular],
        'actualizar' => ['Con registros por actualizar', $nPorActualizar],
    ] as $clave => [$rotulo, $n])
        <a href="{{ route('servicios.index', array_filter(['vista' => 'textos', 'estado' => $clave === 'todos' ? null : $clave, 'q' => request('q')])) }}"
           class="{{ $estado === $clave ? 'on' : '' }}">{{ $rotulo }} <b>{{ $n }}</b></a>
    @endforeach
</div>

<form method="POST" action="{{ route('servicios.textos.store') }}" id="form-textos">
    @csrf
    <div class="card">
        <div class="card-body p-0 table-responsive">
            <table class="table mb-0 srv-tabla">
                <thead>
                    <tr>
                        <th style="width:34%;">Texto que llega en el archivo</th>
                        <th style="width:190px;">Registros</th>
                        <th>Servicio del catálogo</th>
                        <th style="width:60px;"><span class="sr-only">Quitar</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($filasTextos as $i => $t)
                        <tr class="js-fila-texto">
                            <td>
                                <span class="srv-mono">{{ $t['texto'] }}</span>
                                <input type="hidden" data-name="vinculos[{{ $i }}][texto]" value="{{ $t['texto'] }}">
                            </td>
                            <td>
                                @if($t['servicio'] === null)
                                    <span class="r-chip r-chip--pend">{{ number_format($t['registros'], 0, ',', '.') }} sin vincular</span>
                                @elseif($t['pendientes'] > 0)
                                    <span class="r-chip r-chip--avi">{{ number_format($t['pendientes'], 0, ',', '.') }} por actualizar</span>
                                @elseif($t['registros'] > 0)
                                    <span class="r-chip r-chip--ok">{{ number_format($t['registros'], 0, ',', '.') }} al día</span>
                                @else
                                    <span class="text-muted" title="No hay registros con este texto, o se cargaron antes de guardar el texto original">—</span>
                                @endif
                            </td>
                            <td>
                                @if($t['propio'])
                                    <strong>{{ $t['servicio'] }}</strong>
                                    <small class="text-muted d-block">Es el mismo nombre, escrito distinto.</small>
                                @else
                                    <select class="form-control form-control-sm js-servicio" data-name="vinculos[{{ $i }}][servicio_id]"
                                            data-original="{{ $t['servicio_id'] }}" aria-label="Servicio para {{ $t['texto'] }}">
                                        <option value="">Elegir servicio…</option>
                                        @foreach($catalogo as $id => $nombre)
                                            <option value="{{ $id }}" @selected($t['servicio_id'] === $id)>{{ $nombre }}</option>
                                        @endforeach
                                    </select>
                                    @if($t['sugerencia'])
                                        <button type="button" class="srv-sugerencia js-sugerencia" data-servicio="{{ $catalogo->search($t['sugerencia']) }}">
                                            <i class="fas fa-magic"></i> ¿Es {{ $t['sugerencia'] }}?
                                        </button>
                                    @endif
                                @endif
                            </td>
                            <td class="text-right">
                                @if($t['equivalencia_id'] && ! $t['propio'])
                                    <button type="button" class="btn btn-sm btn-outline-danger js-quitar"
                                            data-url="{{ route('servicios.textos.destroy', $t['equivalencia_id']) }}"
                                            data-texto="{{ $t['texto'] }}" title="Quitar el vínculo"><i class="fas fa-unlink"></i></button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted py-4">
                            @if($estado === 'sin' && ! request('q')) Todo lo que ha llegado está vinculado a un servicio.
                            @elseif($estado === 'actualizar' && ! request('q')) Todos los registros muestran ya el nombre del catálogo.
                            @else No hay textos que coincidan. @endif
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="r-guardar-bar" id="barra-textos" role="status">
        <span class="r-guardar-txt"><i class="fas fa-link"></i> <span id="barra-textos-txt"></span></span>
        <span class="r-guardar-acciones">
            <button type="submit" class="r-btn-guardar"><i class="fas fa-save mr-1"></i> Guardar vínculos</button>
        </span>
    </div>
</form>

<div class="mt-3">{{ $filasTextos->links() }}</div>
