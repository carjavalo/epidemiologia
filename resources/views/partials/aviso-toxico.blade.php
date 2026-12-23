{{-- Microorganismos tóxicos del catálogo y la función que los reconoce en un
     nombre del laboratorio. La misma regla que Microorganismo::avisoToxico():
     se normaliza como Estandarizador::clave y se buscan palabras completas. --}}
<script>
    window.MICRO_TOXICOS = @json(\App\Models\Microorganismo::toxicos());

    window.claveMicro = function (texto) {
        return String(texto || '')
            .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .toUpperCase()
            .replace(/[^A-Z0-9]+/g, ' ')
            .replace(/([A-Z])(?=[0-9])/g, '$1 ')
            .replace(/([0-9])(?=[A-Z])/g, '$1 ')
            .replace(/\s+/g, ' ')
            .trim();
    };

    window.avisoToxico = function (nombre) {
        var clave = ' ' + window.claveMicro(nombre) + ' ';
        if (clave.trim() === '') { return null; }
        for (var i = 0; i < window.MICRO_TOXICOS.length; i++) {
            if (clave.indexOf(' ' + window.MICRO_TOXICOS[i].clave + ' ') !== -1) {
                return window.MICRO_TOXICOS[i];
            }
        }
        return null;
    };

    // Muestra u oculta un aviso .js-aviso-toxico con el microorganismo dado.
    window.pintarAvisoToxico = function (aviso, nombre) {
        if (!aviso) { return; }
        var t = window.avisoToxico(nombre);
        aviso.style.display = t ? '' : 'none';
        if (t) {
            aviso.querySelector('.js-toxico-nombre').textContent = t.nombre;
            aviso.querySelector('.js-toxico-texto').textContent = t.aviso;
        }
    };
</script>
