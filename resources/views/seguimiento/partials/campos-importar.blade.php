{{-- Los dos archivos que alimentan el aplicativo. Lo usan la ventana de
     Procedimientos y la página de importación, para que pidan lo mismo.

     Ninguno depende del otro: el paciente se crea con el primero que lo traiga
     y el otro lo completa (ver App\Support\MaestroPacientes).

     Espera: $prefijo, para no repetir ids si los dos formularios coinciden. --}}
<p class="text-muted small">
    Sube uno solo o los dos, en el orden que quieras. El paciente se crea con el primer
    archivo que lo traiga y el otro lo completa. Si uno queda en el campo del otro, se
    reconoce igual.
</p>

@error('importacion')
    <div class="alert alert-danger py-2 small">{{ $message }}</div>
@enderror

<div class="form-group">
    <label for="{{ $prefijo }}-micro">Microbiología</label>
    <div class="custom-file">
        <input type="file" class="custom-file-input" id="{{ $prefijo }}-micro"
               name="archivo_epidemiologia" accept=".txt,.csv,.xlsx,.ods">
        <label class="custom-file-label" for="{{ $prefijo }}-micro" data-browse="Elegir">Seleccionar archivo...</label>
    </div>
    <small class="form-text text-muted mt-1">
        Archivo del laboratorio (Epicenter) con muestras, microorganismos y antibiogramas.
        En .txt, .csv, .xlsx u .ods.
    </small>
    @error('archivo_epidemiologia')
        <span class="text-danger small d-block mt-1"><i class="fas fa-exclamation-circle mr-1"></i>{{ $message }}</span>
    @enderror
</div>

<div class="form-group mb-0">
    <label for="{{ $prefijo }}-proa">PROA</label>
    <div class="custom-file">
        <input type="file" class="custom-file-input" id="{{ $prefijo }}-proa"
               name="archivo_proa" accept=".txt">
        <label class="custom-file-label" for="{{ $prefijo }}-proa" data-browse="Elegir">Seleccionar archivo...</label>
    </div>
    <small class="form-text text-muted mt-1">
        El .txt de antibióticos del hospital (se llama <code>antibiotico-…txt</code>).
        Volver a subir el mismo archivo no duplica nada.
    </small>
    @error('archivo_proa')
        <span class="text-danger small d-block mt-1"><i class="fas fa-exclamation-circle mr-1"></i>{{ $message }}</span>
    @enderror
</div>
