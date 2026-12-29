{{-- Los archivos que alimentan el aplicativo. Lo usan la ventana de
     Procedimientos y la página de importación, para que pidan lo mismo. Trae
     también su código: el nombre de lo elegido y el envío.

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
        En .txt, .csv, .xlsx u .ods, con o sin la fila de títulos. Sin títulos, las columnas
        deben venir en el orden del laboratorio, empezando por paciente y documento.
    </small>
    @foreach($errors->get('archivo_epidemiologia') as $message)
        <span class="text-danger small d-block mt-1"><i class="fas fa-exclamation-circle mr-1"></i>{{ $message }}</span>
    @endforeach
</div>

<div class="form-group mb-0">
    <label for="{{ $prefijo }}-proa">PROA</label>
    <div class="custom-file">
        <input type="file" class="custom-file-input" id="{{ $prefijo }}-proa"
               name="archivo_proa[]" accept=".txt" multiple data-archivos-proa>
        <label class="custom-file-label" for="{{ $prefijo }}-proa" data-browse="Elegir">Seleccionar archivos...</label>
    </div>
    <small class="form-text mt-1" data-elegidos-proa aria-live="polite" hidden></small>
    <small class="form-text text-muted mt-1">
        Los .txt de antibióticos del hospital (se llaman <code>antibiotico-…txt</code>). Sale uno por
        día y puedes elegir varios a la vez: con Ctrl los sueltos y con Mayús los seguidos.
        Volver a subir el mismo archivo no duplica nada.
    </small>
    @foreach($errors->get('archivo_proa') as $message)
        <span class="text-danger small d-block mt-1"><i class="fas fa-exclamation-circle mr-1"></i>{{ $message }}</span>
    @endforeach
</div>

@once
    @push('js')
        <script>
            document.querySelectorAll('[data-archivos-proa]').forEach(function (proa) {
                var form = proa.form;
                var campos = form.querySelectorAll('.custom-file-input');
                var elegidos = form.querySelector('[data-elegidos-proa]');
                // Lo que recibe el servidor: por envío (0 = sin tope) y por archivo.
                var porEnvio = {{ ini_parse_quantity((string) ini_get('post_max_size')) }};
                var porArchivo = {{ \Illuminate\Http\UploadedFile::getMaxFilesize() }};
                var mb = function (bytes) { return (bytes / 1048576).toFixed(1).replace('.', ',') + ' MB'; };
                var peso = function (campo) { return Array.from(campo.files).reduce(function (n, f) { return n + f.size; }, 0); };

                // Se avisa antes de enviar, en el campo que más pesa.
                var revisarPeso = function () {
                    var total = 0, mayor = proa;
                    campos.forEach(function (c) {
                        c.setCustomValidity('');
                        total += peso(c);
                        if (peso(c) > peso(mayor)) { mayor = c; }
                    });
                    // Lo que se envía pesa un poco más que los archivos.
                    var cabe = function (bytes) { return !porEnvio || bytes + 65536 <= porEnvio; };
                    if (cabe(total)) { return; }

                    var tope = ' y el servidor recibe hasta ' + mb(porEnvio) + ' por envío. ';
                    mayor.setCustomValidity(mayor.files.length === 1 && !cabe(peso(mayor))
                        ? 'Este archivo pesa ' + mb(peso(mayor)) + tope + 'Hay que ampliar ese límite en el servidor.'
                        : 'Los archivos pesan ' + mb(total) + tope + 'Súbelos en grupos más pequeños.');
                };

                campos.forEach(function (campo) {
                    var vacio = campo.nextElementSibling.textContent;

                    campo.addEventListener('change', function () {
                        var n = campo.files.length;
                        campo.nextElementSibling.textContent = n > 1 ? n + ' archivos' : (n ? campo.files[0].name : vacio);

                        var nombres = Array.from(proa.files, function (f) { return f.name; }).sort();
                        elegidos.hidden = nombres.length < 2;
                        elegidos.textContent = 'Del ' + nombres[0] + ' al ' + nombres[nombres.length - 1];
                        revisarPeso();
                    });
                });

                // El servidor descarta sin avisar los archivos que pasen de su tope
                // (20 si nadie lo cambia). Varios se mandan pegados, con la lista de
                // nombres y tamaños para separarlos allá.
                form.addEventListener('formdata', function (e) {
                    var archivos = Array.from(proa.files);
                    if (archivos.length < 2) { return; }

                    var unidos = new Blob(archivos);
                    e.formData.delete(proa.name);
                    for (var i = 0; i < unidos.size; i += porArchivo) {
                        e.formData.append('proa_unidos[]', unidos.slice(i, i + porArchivo), 'proa.txt');
                    }
                    e.formData.append('proa_lista', JSON.stringify(archivos.map(function (f) {
                        return { nombre: f.name, tamano: f.size };
                    })));
                });

                // Un solo envío: importar tarda y el botón se vuelve a pulsar.
                form.addEventListener('submit', function () {
                    var boton = form.querySelector('[type="submit"]');
                    var n = proa.files.length;
                    boton.disabled = true;
                    boton.innerHTML = '<span class="spinner-border spinner-border-sm mr-1" role="status"></span> Importando'
                        + (n > 1 ? ' ' + n + ' archivos' : '') + '...';
                });
            });
        </script>
    @endpush
@endonce
