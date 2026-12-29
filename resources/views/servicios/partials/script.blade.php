<script>
$(function () {
    const TEXTOS = @json($textosJson);
    const SERVICIOS = @json($catalogo);
    const URL_QUITAR = @json(route('servicios.textos.destroy', ['equivalencia' => 0]));
    const miles = n => n.toLocaleString('es-CO');
    const registros = n => miles(n) + (n === 1 ? ' registro' : ' registros');
    const limpio = t => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toUpperCase().replace(/[^A-Z0-9]+/g, ' ').trim();

    // Quitar un vínculo (ventana y pestaña de textos).
    function quitar(url, texto) {
        if (!confirm('¿Quitar el vínculo de «' + texto + '»? Los registros que llegaron con ese texto volverán a mostrarlo tal cual.')) { return; }
        const f = document.getElementById('form-quitar-texto');
        f.action = url;
        f.submit();
    }
    $(document).on('click', '.js-quitar', function () { quitar(this.dataset.url, this.dataset.texto); });

    // ── Ventana «Vincular texto» ───────────────────────────────────────
    const $modal = $('#modalVincular');
    let servicio = null;          // id del servicio abierto
    let marcados = new Map();     // texto => registros

    function crear(etiqueta, clase, texto) {
        const e = document.createElement(etiqueta);
        if (clase) { e.className = clase; }
        if (texto !== undefined) { e.textContent = texto; }
        return e;
    }

    function pintarVinculados() {
        const caja = document.getElementById('mv-vinculados');
        const suyos = TEXTOS.filter(t => t.servicio === SERVICIOS[servicio]).sort((a, b) => a.texto.localeCompare(b.texto));
        caja.replaceChildren(...suyos.map(t => {
            const chip = crear('span', 'srv-texto' + (t.pendientes ? ' srv-texto--pend' : ''), t.texto);
            if (t.pendientes) { chip.title = registros(t.pendientes) + ' por actualizar'; }
            if (t.equivalencia_id && !t.propio) {
                const x = crear('button', 'srv-texto-x js-quitar', '×');
                x.type = 'button';
                x.dataset.url = URL_QUITAR.replace(/0$/, t.equivalencia_id);
                x.dataset.texto = t.texto;
                x.setAttribute('aria-label', 'Quitar el vínculo de ' + t.texto);
                chip.append(x);
            }
            return chip;
        }));
        if (!suyos.length) { caja.append(crear('span', 'text-muted', 'Ninguno: solo se reconoce cuando llega con su propio nombre.')); }
    }

    function fila(t, detalle, claseDetalle) {
        const l = crear('label', 'srv-mv-fila');
        const c = crear('input');
        c.type = 'checkbox';
        c.checked = marcados.has(t.texto);
        c.addEventListener('change', () => {
            if (c.checked) { marcados.set(t.texto, t.registros); } else { marcados.delete(t.texto); }
            resumir();
        });
        const cuerpo = crear('span', 'srv-mv-cuerpo');
        cuerpo.append(crear('span', 'srv-mono', t.texto), crear('small', claseDetalle, detalle));
        l.append(c, cuerpo, crear('span', 'srv-mv-n', t.registros ? registros(t.registros) : ''));
        return l;
    }

    function pintarLista() {
        const escrito = document.getElementById('mv-buscar').value.trim();
        const q = limpio(escrito);
        const nombre = SERVICIOS[servicio];
        const nombres = new Set(Object.values(SERVICIOS).filter(n => n !== nombre).map(limpio));
        const peso = t => marcados.has(t.texto) ? 0 : t.sugerencia === nombre ? 1 : t.servicio === null ? 2 : 3;

        const lista = TEXTOS
            .filter(t => t.servicio !== nombre && !t.propio && !nombres.has(limpio(t.texto)))
            .filter(t => !q || limpio(t.texto).includes(q) || marcados.has(t.texto))
            // Sin buscar nada, solo lo que falta por vincular: lo demás ya tiene dueño.
            .filter(t => q || t.servicio === null || marcados.has(t.texto))
            .sort((a, b) => peso(a) - peso(b) || b.registros - a.registros || a.texto.localeCompare(b.texto));

        const filas = lista.slice(0, 40).map(t => t.servicio === null
            ? fila(t, t.sugerencia === nombre ? 'Sin vincular · se parece a este servicio' : 'Sin vincular', 'srv-mv-sin')
            : fila(t, 'Hoy va a ' + t.servicio, 'text-muted'));

        // Un texto que todavía no ha llegado también se puede dejar vinculado.
        const conocido = !q || nombres.has(q) || TEXTOS.some(t => limpio(t.texto) === q) || limpio(nombre) === q;
        if (!conocido) { filas.push(fila({ texto: escrito, registros: 0 }, 'Texto nuevo: se reconocerá cuando llegue en un archivo', 'text-muted')); }

        document.getElementById('mv-lista').replaceChildren(...filas);
        document.getElementById('mv-nota').textContent =
            lista.length > 40 ? 'Hay ' + lista.length + ' coincidencias; escribe algo más para afinar.'
            : filas.length ? ''
            : nombres.has(q) ? 'Ese es el nombre de otro servicio del catálogo.'
            : q ? 'Ese texto ya está vinculado a este servicio.'
            : 'No hay textos sin vincular. Escribe para buscar uno que esté en otro servicio y traerlo aquí.';
    }

    function resumir() {
        const n = marcados.size, reg = [...marcados.values()].reduce((a, b) => a + b, 0);
        document.getElementById('mv-guardar').disabled = n === 0;
        document.getElementById('mv-guardar').textContent = n > 1 ? 'Vincular ' + n + ' textos' : 'Vincular';
        document.getElementById('mv-resumen').textContent = n && reg ? 'Se ' + (reg === 1 ? 'actualizará ' : 'actualizarán ') + registros(reg) + '.' : '';
    }

    function abrir(id) {
        servicio = String(id);
        marcados = new Map();
        document.getElementById('mv-servicio').textContent = '«' + SERVICIOS[servicio] + '»';
        document.getElementById('mv-buscar').value = '';
        pintarVinculados(); pintarLista(); resumir();
        $modal.modal('show');
    }

    $(document).on('click', '.js-vincular', function () { abrir(this.dataset.servicio); });
    $modal.on('shown.bs.modal', () => document.getElementById('mv-buscar').focus());
    document.getElementById('mv-buscar').addEventListener('input', pintarLista);
    document.getElementById('mv-buscar').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); } });
    document.getElementById('form-vincular').addEventListener('submit', () => {
        document.getElementById('mv-campos').replaceChildren(...[...marcados.keys()].flatMap((texto, i) =>
            [['texto', texto], ['servicio_id', servicio]].map(([campo, valor]) => {
                const h = crear('input');
                h.type = 'hidden'; h.name = 'vinculos[' + i + '][' + campo + ']'; h.value = valor;
                return h;
            })));
    });

    const pedido = new URLSearchParams(location.search).get('abrir');
    if (pedido && SERVICIOS[pedido]) { abrir(pedido); }

    // ── Ventana «Agregar servicios» de un grupo ────────────────────────
    const $modalGrupo = $('#modalGrupo');
    if ($modalGrupo.length) {
        const GRUPOS = @json($gruposJson);
        const grupoDe = new Map(GRUPOS.flatMap(g => g.servicios.map(s => [String(s), g])));
        const porNombre = Object.keys(SERVICIOS).sort((a, b) => SERVICIOS[a].localeCompare(SERVICIOS[b]));
        const formGrupo = document.getElementById('form-grupo-servicios');
        const buscar = document.getElementById('mg-buscar');
        let grupo = null;
        let elegidos = new Set();

        const agregar = () => [...elegidos].filter(s => grupoDe.get(s) !== grupo);
        const quitar = () => porNombre.filter(s => grupoDe.get(s) === grupo && !elegidos.has(s));

        const filaServicio = s => {
            const l = crear('label', 'srv-mv-fila');
            const c = crear('input');
            const otro = grupoDe.get(s);
            c.type = 'checkbox';
            c.checked = elegidos.has(s);
            c.addEventListener('change', () => { if (c.checked) { elegidos.add(s); } else { elegidos.delete(s); } resumirGrupo(); });
            l.append(c, crear('span', 'srv-mv-cuerpo', SERVICIOS[s]));
            if (otro && otro !== grupo) {
                const hoy = crear('span', 'srv-mv-n', ' ' + otro.etiqueta);
                const punto = crear('span', 'srv-punto');
                punto.style.background = otro.color;
                hoy.prepend(punto);
                l.append(hoy);
            }
            return l;
        };

        // El orden no cambia al marcar: la fila no se mueve bajo el cursor.
        const pintarServicios = () => {
            const q = limpio(buscar.value);
            const hay = porNombre.filter(s => limpio(SERVICIOS[s]).includes(q));
            const secciones = [
                ['En este grupo', '', s => grupoDe.get(s) === grupo],
                ['Sin grupo', '', s => !grupoDe.has(s)],
                ['En otro grupo', ' · al marcarlos se cambian a este', s => grupoDe.has(s) && grupoDe.get(s) !== grupo],
            ];
            document.getElementById('mg-lista').replaceChildren(...secciones.flatMap(([titulo, nota, es]) => {
                const suyos = hay.filter(es);
                if (!suyos.length) { return []; }
                const h = crear('h6', 'srv-mv-sec', titulo + ' (' + suyos.length + ')');
                h.append(crear('small', '', nota));
                return [h, ...suyos.map(filaServicio)];
            }));
            document.getElementById('mg-nota').textContent = hay.length ? '' : 'Ningún servicio del catálogo se llama así. Se crea con «Nuevo servicio».';
        };

        const resumirGrupo = () => {
            const mas = agregar(), menos = quitar();
            document.getElementById('mg-guardar').disabled = !mas.length && !menos.length;
            document.getElementById('mg-resumen').textContent = [
                mas.length ? (mas.length === 1 ? 'Se agrega 1' : 'Se agregan ' + mas.length) : '',
                menos.length ? (menos.length === 1 ? 'Sale 1 y queda sin grupo' : 'Salen ' + menos.length + ' y quedan sin grupo') : '',
            ].filter(Boolean).join(' · ');
        };

        const abrirGrupo = id => {
            grupo = GRUPOS.find(g => g.id === Number(id));
            if (!grupo) { return; }
            elegidos = new Set(grupo.servicios.map(String));
            formGrupo.action = formGrupo.dataset.url.replace('/0/', '/' + grupo.id + '/');
            document.getElementById('mg-grupo').textContent = '«' + grupo.etiqueta + '»';
            document.getElementById('mg-color').style.background = grupo.color;
            buscar.value = '';
            pintarServicios(); resumirGrupo();
            $modalGrupo.modal('show');
        };

        $(document).on('click', '.js-grupo-servicios', function () {
            // Guardar la ventana recarga la página: si cambiaron el nombre o el color
            // del grupo, primero se guardan y la ventana se abre al volver.
            const f = this.form;
            if ([f.nombre, f.color].some(c => c.value.toLowerCase() !== c.defaultValue.toLowerCase())) {
                const h = crear('input');
                h.type = 'hidden'; h.name = 'abrir_servicios'; h.value = '1';
                f.append(h);
                f.submit();
                return;
            }
            abrirGrupo(this.dataset.grupo);
        });
        $modalGrupo.on('shown.bs.modal', () => buscar.focus());
        buscar.addEventListener('input', pintarServicios);
        buscar.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); } });
        formGrupo.addEventListener('submit', () => {
            document.getElementById('mg-guardar').disabled = true;
            document.getElementById('mg-campos').replaceChildren(...[['agregar[]', agregar()], ['quitar[]', quitar()]].flatMap(([campo, ids]) =>
                ids.map(id => {
                    const h = crear('input');
                    h.type = 'hidden'; h.name = campo; h.value = id;
                    return h;
                })));
        });

        abrirGrupo(@json(session('abrir_grupo')));
    }

    // ── Pestaña «Textos que llegan» ────────────────────────────────────
    const $selects = $('.js-servicio');
    if ($selects.length) {
        if ($.fn.select2) { $selects.select2({ theme: 'bootstrap4', width: '100%', language: { noResults: () => 'Sin resultados' } }); }

        const revisar = () => {
            let n = 0;
            $selects.each(function () {
                const cambio = this.value !== '' && this.value !== (this.dataset.original || '');
                const tr = this.closest('tr');
                tr.classList.toggle('srv-cambio', cambio);
                // Solo viajan las filas que cambiaron.
                tr.querySelectorAll('[data-name]').forEach(c => { if (cambio) { c.name = c.dataset.name; } else { c.removeAttribute('name'); } });
                n += cambio;
            });
            document.getElementById('barra-textos').classList.toggle('r-visible', n > 0);
            document.getElementById('barra-textos-txt').textContent = n === 1 ? '1 vínculo sin guardar' : n + ' vínculos sin guardar';
        };
        $selects.on('change', revisar);
        $('.js-sugerencia').on('click', function () {
            $(this).closest('tr').find('.js-servicio').val(this.dataset.servicio).trigger('change');
        });
        revisar();
    }
});
</script>
