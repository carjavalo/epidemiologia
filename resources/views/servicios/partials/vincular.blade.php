{{-- Ventana «Vincular texto» de un servicio. La llena servicios/partials/script. --}}
<div class="modal fade" id="modalVincular" tabindex="-1" role="dialog" aria-labelledby="modalVincularTit" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <form method="POST" action="{{ route('servicios.textos.store') }}" class="modal-content" id="form-vincular">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="modalVincularTit">Textos que llegan a <span id="mv-servicio"></span></h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <h6 class="srv-mv-tit">Ya vinculados</h6>
                <div id="mv-vinculados" class="srv-textos"></div>

                <h6 class="srv-mv-tit mt-4">Vincular más</h6>
                <label class="r-buscar-caja mb-2">
                    <i class="fas fa-search"></i>
                    <input type="text" id="mv-buscar" autocomplete="off" placeholder="Busca o escribe el texto como viene en el archivo…" aria-label="Buscar texto para vincular">
                </label>
                <div id="mv-lista" class="srv-mv-lista"></div>
                <p class="text-muted mb-0 mt-2" id="mv-nota" style="font-size:.83rem;"></p>
            </div>
            <div class="modal-footer">
                <span class="mr-auto text-muted" id="mv-resumen" style="font-size:.85rem;"></span>
                <button type="button" class="r-btn-tenue" data-dismiss="modal" style="color:#6b7280;">Cerrar</button>
                <button type="submit" class="r-btn-guardar" id="mv-guardar" disabled>Vincular</button>
            </div>
            <div id="mv-campos"></div>
        </form>
    </div>
</div>
