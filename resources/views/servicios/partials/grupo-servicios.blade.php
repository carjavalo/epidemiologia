{{-- Ventana «Agregar servicios» de un grupo: el catálogo con casillas. La llena
     servicios/partials/script; solo viajan los que se marcaron o desmarcaron. --}}
<div class="modal fade" id="modalGrupo" tabindex="-1" role="dialog" aria-labelledby="modalGrupoTit" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <form method="POST" class="modal-content" id="form-grupo-servicios" data-url="{{ route('servicio-grupos.servicios', ['grupo' => 0]) }}">
            @csrf @method('PUT')
            <div class="modal-header">
                <h5 class="modal-title" id="modalGrupoTit"><span class="srv-punto" id="mg-color"></span> Servicios de <span id="mg-grupo"></span></h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <label class="r-buscar-caja mb-2">
                    <i class="fas fa-search"></i>
                    <input type="text" id="mg-buscar" autocomplete="off" placeholder="Buscar servicio…" aria-label="Buscar servicio para el grupo">
                </label>
                <div id="mg-lista" class="srv-mv-lista srv-mv-lista--alta"></div>
                <p class="text-muted mb-0 mt-2" id="mg-nota" style="font-size:.83rem;"></p>
            </div>
            <div class="modal-footer">
                <span class="mr-auto text-muted" id="mg-resumen" style="font-size:.85rem;" aria-live="polite"></span>
                <button type="button" class="r-btn-tenue" data-dismiss="modal" style="color:#6b7280;">Cancelar</button>
                <button type="submit" class="r-btn-guardar" id="mg-guardar" disabled>Guardar</button>
            </div>
            <div id="mg-campos"></div>
        </form>
    </div>
</div>
