{{-- Pestaña «Servicios»: el catálogo, con los textos que llegan a cada uno. --}}
<form method="GET" class="r-buscar">
    <label class="r-buscar-caja">
        <i class="fas fa-search"></i>
        <input type="text" name="q" value="{{ request('q') }}" placeholder="Buscar por servicio o por el texto del archivo…" aria-label="Buscar servicio">
    </label>
    <select name="grupo" class="r-select" aria-label="Filtrar por grupo" onchange="this.form.submit()">
        <option value="">Todos los grupos</option>
        @foreach($grupos as $g)
            <option value="{{ $g->id }}" @selected(request('grupo') == $g->id)>{{ $g->etiqueta() }}</option>
        @endforeach
        <option value="sin" @selected(request('grupo') === 'sin')>Sin grupo</option>
    </select>
    <button type="submit" class="r-btn">Buscar</button>
    @if(request('q') || request('grupo'))
        <a href="{{ route('servicios.index') }}" class="r-btn-tenue" style="color:#6b7280;">Limpiar</a>
    @endif
</form>

<div class="card">
    <div class="card-body p-0 table-responsive">
        <table class="table table-hover mb-0 srv-tabla">
            <thead>
                <tr>
                    <th style="width:27%;">Servicio</th>
                    <th>Cómo llega escrito en los archivos</th>
                    <th style="width:210px;">Grupo</th>
                    <th style="width:130px;" class="text-right">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse($servicios as $servicio)
                    @php
                        $suyos = $textosDe->get($servicio->nombre, collect());
                    @endphp
                    <tr>
                        <td><strong>{{ $servicio->nombre }}</strong></td>
                        <td>
                            <div class="srv-textos">
                                @foreach($suyos->take(4) as $t)
                                    <span class="srv-texto {{ $t['pendientes'] > 0 ? 'srv-texto--pend' : '' }}"
                                          title="{{ $t['pendientes'] > 0 ? $t['pendientes'] . ' registro(s) muestran todavía este texto' : 'Vinculado a ' . $servicio->nombre }}">{{ $t['texto'] }}</span>
                                @endforeach
                                @if($suyos->count() > 4)
                                    <button type="button" class="srv-mas js-vincular" data-servicio="{{ $servicio->id }}">y {{ $suyos->count() - 4 }} más</button>
                                @endif
                                <button type="button" class="srv-vincular js-vincular" data-servicio="{{ $servicio->id }}"
                                        aria-label="Vincular un texto a {{ $servicio->nombre }}">
                                    <i class="fas fa-link"></i> Vincular texto
                                </button>
                            </div>
                        </td>
                        <td>
                            @if($servicio->grupo && $servicio->grupo->nombre === null)
                                <span title="Mismo color: {{ $servicio->grupo->etiqueta(null) }}"><span class="srv-punto" style="background:{{ $servicio->grupo->color }};"></span> <span class="text-muted">Solo color</span></span>
                            @elseif($servicio->grupo)
                                <span class="srv-chip" style="background:{{ $servicio->grupo->color }};color:{{ $servicio->grupo->colorTexto() }};">{{ $servicio->grupo->nombre }}</span>
                            @else
                                <span class="text-muted">Sin grupo</span>
                            @endif
                        </td>
                        <td class="text-right text-nowrap">
                            <a href="{{ route('servicios.show', $servicio) }}" class="btn btn-sm btn-outline-secondary" title="Ver"><i class="fas fa-eye"></i></a>
                            <a href="{{ route('servicios.edit', $servicio) }}" class="btn btn-sm btn-outline-primary" title="Editar nombre y grupo"><i class="fas fa-edit"></i></a>
                            <form method="POST" action="{{ route('servicios.destroy', $servicio) }}" class="d-inline"
                                  onsubmit="return confirm('¿Eliminar el servicio «{{ $servicio->nombre }}»?');">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Eliminar"><i class="fas fa-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-center text-muted py-4">No hay servicios que coincidan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="mt-3">{{ $servicios->links() }}</div>
