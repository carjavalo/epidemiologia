            // ============================================================
            // BUSCAR Y MOVERSE SIN RECARGAR LA PÁGINA
            // Todo es una dirección normal (se puede guardar, compartir o abrir
            // en otra pestaña). Aquí solo se pide por detrás y se cambia el
            // contenedor de resultados; el buscador queda fuera para no perder lo
            // que se está escribiendo.
            // ============================================================
            var BASE = '{{ route('registros.index') }}';
            var ESPERA = 250;
            var $texto = $('#registros-texto');
            var pedido = null;            // la consulta en curso {xhr, url, op, texto}: una nueva la cancela
            var espera = null;
            var mostrada = location.href; // lo que se está viendo
            var escribiendo = false;      // seguir escribiendo no llena el historial
            var saliendo = false;         // ya aceptó dejar los cambios sin guardar
            // Lo que filtra o reparte lo encontrado: conserva lo que esté escrito.
            var CONSERVAN = '.rb-filtros a, .rb-ver a, .rb-hermanos a, .rb-mas, .service-tile';

            // Lo que acaba de llegar, una ficha o un bloque: los demás pueden tener algo a medio escribir.
            function reinitDinamico($ambito) {
                window.avisosToxicosProa($ambito);
                inicializarDane($ambito);
                actualizarContadoresTratamiento();
                hacerBuscables($ambito);
                setTimeout(function () { dispararCalculos($ambito); }, 200);
            }
            hacerBuscables($('.rb-ficha'));

            // En pantallas angostas las tiras se deslizan: que se vea lo elegido.
            function mostrarElegidos() {
                $('.rb-tira, .rb-hermanos').each(function () {
                    var el = this.querySelector('[aria-current], .rb-op--on');
                    if (el) { this.scrollLeft = el.offsetLeft - (this.clientWidth - el.offsetWidth) / 2; }
                });
            }
            mostrarElegidos();

            // Antes de dejar una ficha con cambios que no se han guardado. Se pregunta
            // una vez; si prefiere quedarse, lo que se estaba cargando no debe quitarle la ficha.
            function puedeSalir() {
                var $con = $('#registros-resultados .js-guardar-bar.r-visible').closest('.patient-card');
                if (saliendo || !$con.length) { return true; }
                // Con nombre: puede haber varios desplegados, o estar plegado el de los cambios.
                var quienes = $con.find('.patient-header strong').map(function () { return $.trim($(this).text()); }).get();
                saliendo = confirm('Hay cambios sin guardar en ' + quienes.join(', ') + '. ¿Salir sin guardarlos?');
                if (!saliendo) { cancelar(); }
                return saliendo;
            }

            // Se queda en lo que está viendo: la caja y los filtros vuelven a decir eso.
            function cancelar() {
                clearTimeout(espera);
                if (pedido) { pedido.xhr.abort(); pedido = null; }
                saliendo = false;
                $('#registros-resultados').removeClass('rb-cargando').removeAttr('aria-busy');
                $texto.val(parametros(mostrada).get('search') || '');
                pintarBorrar();
                $('.js-filtro option').each(function () { this.selected = this.defaultSelected; });
            }

            function direccion() {
                var campos = $('#registros-buscador').serializeArray().map(function (c) {
                    return { name: c.name, value: $.trim(c.value) };
                }).filter(function (c) { return c.value !== ''; });
                return BASE + (campos.length ? '?' + $.param(campos) : '');
            }

            function parametros(url) { return new URL(url, location.href).searchParams; }

            // La misma consulta, aunque venga escrita en otro orden.
            function misma(a, b) {
                a = parametros(a); b = parametros(b);
                a.sort(); b.sort();
                return a.toString() === b.toString();
            }

            function sinPagina(url) {
                url = new URL(url, location.href);
                url.searchParams.delete('pag');
                return url.href;
            }

            // Dos filtros seguidos: el segundo se suma al que todavía está cargando.
            function sobreLoPedido(url) {
                if (!pedido || pedido.op.foco !== 'mismo') { return url; }
                var va = new URL(pedido.url, location.href), antes = parametros(mostrada), ahora = parametros(url);
                new Set([...antes.keys(), ...ahora.keys()]).forEach(function (k) {
                    if (antes.get(k) === ahora.get(k)) { return; }
                    if (ahora.has(k)) { va.searchParams.set(k, ahora.get(k)); } else { va.searchParams.delete(k); }
                });
                return va.href;
            }

            function pacienteDe(url) {
                var id = parametros(url).get('paciente');
                return id ? 'paciente-' + id : null;
            }

            // Respaldo: carga normal. Si solo cambia el ancla, el navegador no recarga solo.
            function irA(url) {
                url = new URL(url, location.href).href;
                if (url.split('#')[0] !== location.href.split('#')[0]) { window.location = url; return; }
                history.replaceState({}, '', url);
                location.reload();
            }

            /**
             * op.historia   'push' o 'replace'; sin ella no se toca (atrás y adelante)
             * op.foco       a dónde va el cursor al terminar (ver enfocar)
             * op.escrito    la consulta sale de lo que se está escribiendo
             * op.despues    qué hacer cuando ya se vea el resultado
             */
            function cargarResultados(url, op) {
                clearTimeout(espera);
                if (pedido) { pedido.xhr.abort(); }

                var $cont = $('#registros-resultados').addClass('rb-cargando').attr('aria-busy', 'true');
                var este = pedido = { url: url, op: op, texto: $texto.val(), activo: document.activeElement };
                este.xhr = $.ajax({
                    url: url.split('#')[0],
                    method: 'GET',
                    dataType: 'html',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });

                este.xhr.done(function (html) {
                    if (este !== pedido) { return; }
                    pedido = null;
                    saliendo = false;
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    var nuevo = doc.getElementById('registros-resultados');
                    if (!nuevo) { irA(url); return; } // p. ej. se cerró la sesión

                    var activo = document.activeElement;
                    var estabaDentro = $.contains($cont[0], activo);
                    // Siguió escribiendo mientras cargaba: manda lo escrito.
                    var escribio = !op.escrito && $texto.val() !== este.texto;
                    $cont.find('select.select2-hidden-accessible').select2('destroy');
                    $cont.html(nuevo.innerHTML).removeClass('rb-cargando').removeAttr('aria-busy');

                    if (op.historia) { history[op.historia + 'State']({}, '', url); }
                    mostrada = location.href;
                    escribiendo = !!op.escrito;

                    var caja = doc.getElementById('registros-texto');
                    $texto.attr('placeholder', caja.getAttribute('placeholder'));
                    if (!op.escrito && !escribio) { $texto.val(caja.getAttribute('value') || ''); }
                    pintarBorrar();

                    reinitDinamico($cont);
                    mostrarElegidos();
                    // Si entró a la caja mientras cargaba, es para escribir: ahí se queda.
                    if (!escribio && (activo !== $texto[0] || este.activo === activo)) {
                        enfocar(op.foco || (estabaDentro ? 'primero' : null), activo && activo.id, url.split('#')[1] || op.fila);
                    }
                    $('#registros-anuncio').text($.trim($('#registros-titulo').text()) + '. '
                        + $.trim($('.r-ctx-tit .rb-nota').text()).replace(/\s+/g, ' '));
                    if (escribio) { buscarAhora(op.despues); }
                    // Un Enter vale para lo que estaba escrito al pulsarlo.
                    else if (op.despues && (!op.escrito || $.trim($texto.val()) === $.trim(este.texto))) { op.despues(); }
                }).fail(function (xhr, estado) {
                    if (estado === 'abort' || este !== pedido) { return; }
                    irA(url);
                });
            }

            // Sin esto, al cambiar el contenido el cursor se pierde y el teclado
            // vuelve a empezar desde arriba de la página.
            function enfocar(foco, activo, fila) {
                if (!foco) { return; }
                var el = fila ? document.getElementById(fila) : null;
                if (el) {
                    el.focus({ preventScroll: true });
                    el.scrollIntoView({ block: 'center' });
                    return;
                }
                if (foco === 'primero' && (el = $('.js-item')[0])) { irAlItem(el); return; }
                if (foco === 'mismo' && activo && (el = document.getElementById(activo))) {
                    el.focus({ preventScroll: true });
                    return;
                }
                document.getElementById('registros-titulo').focus({ preventScroll: true });
                var $barra = $('#registros-resultados .r-ctx');
                // La barra es fija: su sitio de verdad es el final de lo que tiene encima.
                var arriba = $('#registros-resultados').offset().top
                    + ($('.rb-filtros').length ? $('.rb-filtros').outerHeight(true) : 0);
                if ($barra.length && (foco === 'ficha' || $(window).scrollTop() > arriba)) {
                    window.scrollTo(0, Math.max(0, arriba - 8));
                }
            }

            function irAlItem(el) {
                el.focus({ preventScroll: true });
                el.scrollIntoView({ block: 'nearest' });
            }

            // ── Escribir en el buscador ──
            function pintarBorrar() { $('.js-borrar').toggle($texto.val() !== ''); }

            function buscarAhora(despues) {
                clearTimeout(espera);
                // Lo pulsado (un grupo, un servicio) se termina de cargar: trae los filtros
                // con que se busca, y al llegar se busca lo que se haya escrito.
                if (pedido && (!pedido.op.escrito || misma(pedido.url, direccion()))) {
                    if (despues) { pedido.op.despues = despues; }
                    return;
                }
                if (!pedido && misma(direccion(), sinPagina(mostrada))) {
                    if (despues) { despues(); }
                    return;
                }
                if (!puedeSalir()) { return; }
                cargarResultados(direccion(), { historia: escribiendo ? 'replace' : 'push', escrito: true, despues: despues });
            }

            $texto.on('input', function () {
                pintarBorrar();
                clearTimeout(espera);
                espera = setTimeout(function () { buscarAhora(); }, ESPERA);
            });
            $(document).on('click', '.js-borrar', function () {
                $texto.val('').trigger('focus');
                pintarBorrar();
                buscarAhora();
            });

            // Enter abre al único que quedó; si hay varios, o solo se parece a lo escrito,
            // pasa a la lista para elegir.
            $('#registros-buscador').on('submit', function (e) {
                e.preventDefault();
                buscarAhora(function () {
                    var $items = $('.js-item');
                    if ($.trim($texto.val()) === '' || !$items.length) { return; }
                    var unico = $items.length === 1 || $('.rb-fila').length === 1;
                    if (unico && $items.first().is('.rb-fila, .service-tile, .js-bloque[aria-expanded="false"]')
                        && $('#registros-titulo').is('[data-directo]')) { $items[0].click(); }
                    else { irAlItem($items[0]); }
                });
            });

            // ── Filtros ──
            $(document).on('change', '.js-filtro', function () {
                if (!puedeSalir()) { return; }
                // Elegir un año o un mes reemplaza a «Últimos 7 días».
                if (this.name !== 'tipo') { $('#registros-resultados input[name="dias"]').remove(); }
                cargarResultados(sobreLoPedido(direccion()), { historia: 'push', foco: 'mismo' });
            });
            $(document).on('click', '.js-mas-hermanos', function () {
                var $mas = $('.rb-hermanos .rb-oculto').removeClass('rb-oculto');
                $(this).remove();
                $mas.first().trigger('focus');
            });

            // ── Pacientes de un servicio: cada bloque se despliega en su sitio ──
            // La primera vez se pide su ficha; después solo se abre y se cierra.
            function alternarBloque(cab) {
                var $card = $(cab).closest('.patient-card'), $cuerpo = $card.children('.collapse');
                if ($cuerpo.children().length) { $cuerpo.collapse('toggle'); return; }
                if ($card.is('[aria-busy]')) { return; }

                var $flecha = $(cab).find('.collapse-icon').removeClass('fa-chevron-down').addClass('fa-spinner fa-spin');
                $card.attr('aria-busy', 'true');
                var url = new URL(cab.href);
                url.searchParams.set('bloque', '1');
                if (!document.getElementById('lista-diagnosticos')) { url.searchParams.set('dx', '1'); }

                $.ajax({ url: url.href, dataType: 'html' }).always(function () {
                    $card.removeAttr('aria-busy');
                    $flecha.removeClass('fa-spinner fa-spin').addClass('fa-chevron-down');
                }).done(function (html) {
                    if (!document.contains(cab)) { return; } // ya está viendo otra cosa
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    var $ficha = $(doc.querySelector('.rb-ficha .patient-card'));
                    // El paciente se borró o se cerró la sesión: la página completa lo explica.
                    if (!$ficha.length) { if (puedeSalir()) { irA(cab.href); } return; }

                    var dx = doc.getElementById('lista-diagnosticos');
                    if (dx.options.length && !document.getElementById('lista-diagnosticos')) { document.body.appendChild(dx); }
                    // Otra persona pudo registrar algo desde que se cargó la lista.
                    $(cab).toggleClass('r-rail-ok', $ficha.children('.r-rail-ok').length > 0)
                          .toggleClass('r-rail-pend', $ficha.children('.r-rail-pend').length > 0)
                          .find('.js-chips').replaceWith($ficha.find('.js-chips'));
                    $card.children('.r-resumen').replaceWith($ficha.children('.r-resumen'));
                    $cuerpo.append($ficha.children('.js-cuerpo').contents()).collapse('show');
                    reinitDinamico($cuerpo);
                }).fail(function () {
                    if (document.contains(cab) && puedeSalir()) { irA(cab.href); }
                });
            }
            $(document).on('show.bs.collapse hide.bs.collapse shown.bs.collapse hidden.bs.collapse', '.js-bloque ~ .collapse', function (e) {
                // También llegan aquí los de adentro: epidemiología, PROA y cada formulario.
                if (e.target === this && (e.type === 'show' || e.type === 'hide')) {
                    $(this).siblings('.js-bloque').attr('aria-expanded', String(e.type === 'show'));
                }
                nombrarEnBarra();
            });
            // La barra fija dice de quién es lo que se está llenando: el paciente
            // desplegado que va pasando por debajo de ella, no el último que se abrió.
            // Cuenta el alto de la barra con el nombre puesto; si no, en el teléfono el
            // nombre aparecería y desaparecería sin parar justo entre dos pacientes.
            var altoBarra = 0;
            function nombrarEnBarra() {
                var barra = document.querySelector('#registros-resultados .r-ctx');
                if (!barra || !document.querySelector('.js-bloque')) { return; }
                altoBarra = Math.max(altoBarra, barra.offsetHeight);
                var y = barra.getBoundingClientRect().top + altoBarra;
                var $de = $('.js-bloque[aria-expanded="true"]').filter(function () {
                    return this.parentNode.getBoundingClientRect().bottom > y;
                }).first();
                $('.js-ctx-paciente').toggleClass('r-visible', $de.length > 0).find('b').text($.trim($de.find('strong').text()));
            }
            window.addEventListener('scroll', nombrarEnBarra, { passive: true });
            window.addEventListener('resize', function () { altoBarra = 0; nombrarEnBarra(); });
            // Al recargar con un paciente desplegado (p. ej. después de agrupar), se vuelve a abrir.
            var deAntes = location.hash ? document.getElementById(location.hash.slice(1)) : null;
            if ($(deAntes).is('.js-bloque')) { alternarBloque(deAntes); irAlItem(deAntes); }

            // Al guardar en un bloque cambian los números de arriba; los pacientes se quedan donde están.
            var refresco = null;
            function refrescarNumeros() {
                if (!$('.js-bloque').length) { return; }
                var de = mostrada;
                var este = refresco = $.ajax({ url: de.split('#')[0], dataType: 'html', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                este.always(function () { if (refresco === este) { refresco = null; } }).done(function (html) {
                    if (pedido || de !== mostrada) { return; }
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    if ($('.rb-hermanos').length && !$('.js-mas-hermanos').length) { // ya pulsó «Ver todos»
                        $(doc).find('.rb-hermanos .rb-oculto').removeClass('rb-oculto');
                        $(doc).find('.js-mas-hermanos').remove();
                    }
                    ['.rb-filtros', '.r-ctx-tit', '.rb-hermanos'].forEach(function (cual) {
                        var viejo = document.querySelector(cual), nuevo = doc.querySelector(cual);
                        if (viejo && nuevo && !viejo.contains(document.activeElement)) { viejo.replaceWith(nuevo); }
                    });
                    mostrarElegidos();

                    // Con un filtro de estado, el que se completa ya no cuenta y otro sube a esta
                    // página: se agrega al final, o al pasar a la siguiente nadie lo vería.
                    var pagina = function (d) { return $.trim($(d).find('.rb-paginas .active').text()) || '1'; };
                    if (pagina(doc) !== pagina(document)) { return; }
                    $(doc).find('.js-bloque').filter(function () { return !document.getElementById(this.id); })
                        .closest('.patient-card').parent().insertAfter($('.js-bloque').last().closest('.patient-card').parent());
                    var $paginas = $('.rb-paginas'), $nuevas = $(doc).find('.rb-paginas');
                    if ($paginas.find(document.activeElement).length) { return; } // la está usando
                    if ($nuevas.length) { $paginas.replaceWith($nuevas); } else { $paginas.remove(); }
                });
            }
            // Pasó de página apenas guardó: si alguien subió a esta, primero lo ve.
            function pasarDePagina(href) {
                var de = mostrada, cuantos = $('.js-bloque').length;
                refresco.always(function () {
                    if (pedido || de !== mostrada) { return; }
                    var subio = $('.js-bloque')[cuantos];
                    if (subio) { saliendo = false; irAlItem(subio); } else { cargarResultados(href, { historia: 'push', foco: 'titulo' }); }
                });
            }
            // Seleccionar el documento con el ratón, para copiarlo, no abre ni cierra el bloque.
            var abajo = null;
            $(document).on('mousedown', '.js-bloque', function (e) { abajo = e; });
            function fueArrastre(e) {
                return e.detail > 0 && abajo !== null && Math.abs(e.pageX - abajo.pageX) + Math.abs(e.pageY - abajo.pageY) > 6;
            }

            // ── Enlaces de la misma página ──
            $(document).on('click', '#registros-resultados a[href], a.js-nav[href]', function (e) {
                var href = this.getAttribute('href') || '';
                if (this.target || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) { return; }
                if (href.split(/[?#]/)[0] !== BASE && href.charAt(0) !== '?') { return; }
                e.preventDefault();
                if ($(this).is('.js-bloque')) { if (!fueArrastre(e)) { alternarBloque(this); } return; }
                if (!puedeSalir()) { return; }
                if (refresco && $(this).is('.rb-paginas a')) { pasarDePagina(href); return; }
                // Lo que se acaba de escribir puede no haberse buscado todavía.
                var escrito = $.trim($texto.val());
                if ($(this).is(CONSERVAN) && escrito !== (parametros(mostrada).get('search') || '')) {
                    var con = new URL(href, location.href);
                    if (escrito === '') { con.searchParams.delete('search'); } else { con.searchParams.set('search', escrito); }
                    href = con.href;
                }
                if ($(this).is('.rb-filtros .rb-op')) { href = sobreLoPedido(href); }
                cargarResultados(href, { historia: 'push', foco: $(this).data('foco') || 'titulo' });
            });
            $(window).on('popstate', function () {
                // De vuelta en lo que ya se ve: lo que venía en camino sobra.
                if (misma(location.href, mostrada)) { cancelar(); escribiendo = false; return; }
                if (!puedeSalir()) { history.pushState({}, '', mostrada); return; }
                cargarResultados(location.href, { foco: 'titulo', fila: pacienteDe(mostrada) });
            });

            // ── Teclado: flechas para recorrer, Escape para volver ──
            $texto.on('keydown', function (e) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    buscarAhora(function () { if ($('.js-item').length) { irAlItem($('.js-item')[0]); } });
                } else if (e.key === 'Escape' && $texto.val() !== '') {
                    e.stopPropagation();
                    $('.js-borrar').trigger('click');
                }
            });
            $(document).on('keydown', '.js-item', function (e) {
                if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') { return; }
                e.preventDefault();
                var $items = $('.js-item');
                var i = $items.index(this) + (e.key === 'ArrowDown' ? 1 : -1);
                if (i < 0) { $texto[0].focus(); }
                else if ($items[i]) { irAlItem($items[i]); }
            });
            $(document).on('keydown', function (e) {
                // Dentro de un campo, Escape es del campo.
                if (e.key !== 'Escape' || e.isDefaultPrevented() || $(e.target).is('input, select, textarea, .select2-selection')
                    || $('.modal.show, .select2-container--open, .dropdown-menu.show').length) { return; }
                var volver = document.querySelector('.js-volver');
                if (volver) { volver.click(); }
            });
