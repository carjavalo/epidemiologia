{{-- Marca de microorganismo tóxico y el aviso que verá quien lo registre --}}
@php
    $toxico = (bool) old('es_toxico', $microorganismo->es_toxico ?? false);
@endphp
<div class="form-group mt-3">
    <div class="custom-control custom-switch">
        <input type="checkbox" class="custom-control-input" id="es_toxico" name="es_toxico" value="1" @checked($toxico)>
        <label class="custom-control-label" for="es_toxico"><strong>Es tóxico</strong></label>
    </div>
    <small class="form-text text-muted">
        Al elegir o abrir este microorganismo en Registros o en el registro manual, se muestra un aviso informativo.
        Se reconoce también cuando el laboratorio lo escribe con más texto (por ejemplo «… toxin A/B»).
    </small>
</div>
<div class="form-group" id="grupo-aviso" @if(! $toxico) style="display:none;" @endif>
    <label for="aviso">Texto del aviso</label>
    <textarea id="aviso" name="aviso" rows="2" maxlength="500"
              class="form-control @error('aviso') is-invalid @enderror"
              placeholder="Ej.: Microorganismo productor de toxinas. Verifica las precauciones y la notificación que correspondan.">{{ old('aviso', $microorganismo->aviso ?? '') }}</textarea>
    @error('aviso')<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
<script>
    document.getElementById('es_toxico').addEventListener('change', function () {
        document.getElementById('grupo-aviso').style.display = this.checked ? '' : 'none';
    });
</script>
