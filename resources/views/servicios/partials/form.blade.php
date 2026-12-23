<div class="form-group">
    <label for="nombre" class="proa-label">Nombre del servicio <span class="r-req">*</span></label>
    <input type="text" id="nombre" name="nombre" class="form-control @error('nombre') is-invalid @enderror"
           value="{{ old('nombre', $servicio->nombre ?? '') }}" maxlength="150" required autofocus>
    @error('nombre')<span class="invalid-feedback">{{ $message }}</span>@enderror
    <small class="form-text text-muted">
        Tal como debe verse en toda la aplicación. Las otras formas en que llega escrito se vinculan desde la lista de Servicios.
    </small>
</div>

@php($grupoActual = old('grupo_id', $servicio->grupo_id ?? ''))
<div class="form-group">
    <label for="grupo_id" class="proa-label">Grupo</label>
    <div class="d-flex align-items-center" style="gap:10px;">
        <span id="grupo-muestra" class="srv-swatch" aria-hidden="true"
              style="background:{{ optional($grupos->firstWhere('id', (int) $grupoActual))->color ?? 'transparent' }};"></span>
        <select id="grupo_id" name="grupo_id" class="form-control @error('grupo_id') is-invalid @enderror">
            <option value="" data-color="transparent">Sin grupo</option>
            @foreach($grupos as $g)
                <option value="{{ $g->id }}" data-color="{{ $g->color }}" @selected((string) $grupoActual === (string) $g->id)>{{ $g->etiqueta() }}</option>
            @endforeach
        </select>
    </div>
    @error('grupo_id')<span class="invalid-feedback d-block">{{ $message }}</span>@enderror
    <small class="form-text text-muted">
        El color del grupo pinta la tarjeta del servicio en Registros. Los grupos y sus colores se cambian en
        <a href="{{ route('servicios.index', ['vista' => 'grupos']) }}">Servicios › Grupos y colores</a>.
    </small>
</div>

<style>
    .srv-swatch { display:inline-block; width:22px; height:22px; border-radius:6px; flex:0 0 auto;
                  border:1px solid rgba(0,0,0,.15); }
</style>
<script>
    document.getElementById('grupo_id')?.addEventListener('change', function () {
        document.getElementById('grupo-muestra').style.background = this.selectedOptions[0].dataset.color;
    });
</script>
