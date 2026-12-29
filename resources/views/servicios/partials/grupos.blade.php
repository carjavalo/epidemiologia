{{-- Pestaña «Grupos»: nombre y color de cada grupo de clasificación. --}}
<section class="card srv-grupos" id="grupos">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-baseline flex-wrap" style="gap:8px;">
            <div>
                <h3 class="srv-grupos-tit">Grupos de servicios</h3>
                <p class="srv-grupos-sub">El color de cada grupo pinta las tarjetas de sus servicios en Registros. Con «Agregar servicios» eliges cuáles lo forman. El nombre es opcional: sin nombre, el grupo es solo un color y se muestran sus servicios.</p>
            </div>
        </div>

        <div class="srv-grupos-lista">
            @foreach($grupos as $g)
                <form method="POST" action="{{ route('servicio-grupos.update', $g) }}" class="srv-grupo">
                    @csrf @method('PUT')
                    <input type="color" name="color" value="{{ $g->color }}" class="srv-color" aria-label="Color de {{ $g->etiqueta() }}">
                    <input type="text" name="nombre" value="{{ $g->nombre }}" maxlength="80" class="form-control form-control-sm" placeholder="Sin nombre" aria-label="Nombre del grupo (opcional)">
                    <button type="submit" class="btn btn-sm btn-outline-primary" title="Guardar nombre y color"><i class="fas fa-save"></i></button>
                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Eliminar grupo"
                            form="borrar-grupo-{{ $g->id }}"><i class="fas fa-trash"></i></button>
                    <div class="srv-grupo-pie">
                        <button type="button" class="btn btn-sm btn-outline-primary js-grupo-servicios" data-grupo="{{ $g->id }}"
                                aria-label="Agregar servicios a {{ $g->etiqueta() }}"><i class="fas fa-plus mr-1"></i> Agregar servicios</button>
                        <a href="{{ route('servicios.index', ['grupo' => $g->id]) }}" class="r-chip r-chip--neut srv-grupo-n" style="text-decoration:none;"
                           title="Ver los servicios de este grupo">{{ $g->servicios_count }} {{ $g->servicios_count === 1 ? 'servicio' : 'servicios' }}</a>
                    </div>
                    @if($g->nombre === null)
                        <small class="srv-grupo-svs">{{ $g->etiqueta(null) }}</small>
                    @endif
                </form>
                <form method="POST" action="{{ route('servicio-grupos.destroy', $g) }}" id="borrar-grupo-{{ $g->id }}" class="d-none"
                      onsubmit="return confirm(@js('¿Eliminar el grupo «' . $g->etiqueta() . '»? Sus servicios quedarán sin grupo.'));">
                    @csrf @method('DELETE')
                </form>
            @endforeach

            <form method="POST" action="{{ route('servicio-grupos.store') }}" class="srv-grupo srv-grupo--nuevo">
                @csrf
                <input type="color" name="color" value="{{ old('color', '#2A377E') }}" class="srv-color" aria-label="Color del grupo nuevo">
                <input type="text" name="nombre" value="{{ old('nombre') }}" maxlength="80" class="form-control form-control-sm" placeholder="Nombre del grupo nuevo (opcional)" aria-label="Nombre del grupo nuevo (opcional)">
                <button type="submit" class="r-btn" style="white-space:nowrap;"><i class="fas fa-plus mr-1"></i> Agregar grupo</button>
            </form>
        </div>
    </div>
</section>
