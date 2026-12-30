        /* ── Buscador, filtros y resultados ──────────────────────────────────
           Aquí y no en registros.css para que cambien junto con la vista: el
           navegador guarda la hoja de estilos y la mostraría vieja. ── */
        .rb-caja, .rb-filtros, .rb-lista, .rb-tarjetas, .r-ctx { --rb-tenue: #5b6475; }
        .rb-num { font-weight: 400; font-variant-numeric: tabular-nums; }
        .r-marca { padding: 0; border-radius: 3px; background: #dbe4ff; color: #212a63; }

        .rb-caja {
            display: flex; align-items: center; gap: 12px;
            min-height: 56px; margin: 4px 0 12px; padding: 0 8px 0 16px;
            border: 1px solid #c5cbe0; border-radius: 14px; background: #fff;
        }
        .rb-caja:focus-within { border-color: #2a377e; box-shadow: 0 0 0 1px #2a377e; }
        .rb-caja > .fas { color: #2a377e; }
        .rb-caja input {
            flex: 1 1 auto; min-width: 0; height: 40px; padding: 0;
            border: 0; outline: 0; background: transparent;
            color: var(--r-ink); font-size: 1.05rem; text-overflow: ellipsis;
        }
        .rb-caja input::placeholder { color: #6b7280; }
        .rb-borrar {
            height: 40px; padding: 0 16px; border: 0; border-radius: 10px;
            background: #eceffa; color: #2a377e; font-size: .88rem; font-weight: 600;
        }
        .rb-borrar:hover { background: #dde3f5; }
        .rb-caja .r-btn { height: 40px; }

        .rb-filtros { display: flex; flex-direction: column; gap: 8px; margin-bottom: 16px; }
        .rb-renglon { display: flex; align-items: flex-start; gap: 12px; }
        .rb-rotulo { flex: 0 0 48px; line-height: 36px; font-size: .84rem; font-weight: 600; color: var(--rb-tenue); }
        .rb-tira, .rb-selectores { display: flex; flex-wrap: wrap; gap: 8px; }
        .rb-tira:not(:last-child) { flex: 0 0 auto; }
        .rb-selectores { flex: 1 1 0; justify-content: flex-end; }
        .rb-op, .rb-select {
            display: inline-flex; align-items: center; gap: 8px; height: 36px;
            border: 1px solid #d5d9e6; border-radius: 10px; background: #fff;
            color: #39415a; font-size: .86rem; font-weight: 600; white-space: nowrap;
        }
        .rb-op { padding: 0 12px; }
        .rb-select { padding: 0 8px; cursor: pointer; }
        .rb-op:hover, .rb-select:hover { border-color: #2a377e; color: #262b34; text-decoration: none; }
        .rb-op--cero { color: var(--rb-tenue); }
        .rb-op--no { border-style: dashed; background: transparent; color: #8b93a5; }
        .rb-op--no:hover { border-color: #d5d9e6; color: #8b93a5; }
        .rb-color {
            flex: 0 0 auto; width: 12px; height: 12px; border-radius: 4px;
            background: var(--tile-bg, #2a377e); border: 1px solid var(--tile-borde, #2a377e);
        }
        .rb-op--grupo.rb-op--on {
            border-color: #2a377e; box-shadow: inset 0 0 0 1px #2a377e; color: #262b34;
            background: linear-gradient(var(--tile-suave, #2a377e1a), var(--tile-suave, #2a377e1a)),
                        linear-gradient(var(--tile-suave, #2a377e1a), var(--tile-suave, #2a377e1a)), #fff;
        }
        .rb-op--estado.rb-op--on, .rb-op--estado.rb-op--on:hover { border-color: #2a377e; background: #2a377e; color: #fff; }
        .rb-select--on { border-color: #2a377e; box-shadow: inset 0 0 0 1px #2a377e; background: #eceffa; color: #262b34; }
        .rb-enlace {
            height: 36px; padding: 0 8px; border: 0; background: none; line-height: 36px;
            color: #2a377e; font-size: .86rem; font-weight: 600; text-decoration: underline; white-space: nowrap;
        }

        .r-ctx-tit { flex: 1 1 260px; }
        #registros-titulo:focus { outline: 0; }
        .rb-nota { font-size: .84rem; color: var(--rb-tenue); font-variant-numeric: tabular-nums; }
        .rb-ver { display: flex; gap: 4px; padding: 4px; border-radius: 11px; background: #e6e9f3; }
        .rb-ver a {
            padding: 0 12px; line-height: 28px; border-radius: 8px;
            color: #262b34; font-size: .84rem; font-weight: 600; text-decoration: none;
        }
        .rb-ver a[aria-current] { background: #fff; }
        .rb-ver a:not([aria-current]):hover { background: #f4f6fb; }

        .rb-hermanos { display: flex; flex-wrap: wrap; gap: 4px; margin: 0 0 12px; }
        .rb-hermanos a {
            padding: 0 10px; line-height: 32px; border-radius: 8px;
            color: #39415a; font-size: .82rem; font-weight: 600; white-space: nowrap; text-decoration: none;
        }
        .rb-hermanos a .rb-num { margin-left: 4px; }
        .rb-hermanos a:hover { background: #e6e9f3; }
        .rb-hermanos a[aria-current] { background: #2a377e; color: #fff; }
        .rb-hermanos .rb-enlace { height: 32px; line-height: 32px; font-size: .82rem; }
        .rb-oculto { display: none; }
        .rb-ideas { display: flex; flex-wrap: wrap; gap: 8px; margin: 0 0 16px; }

        .rb-recientes { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 16px; margin: 0 4px 16px; font-size: .84rem; color: #5b6475; }
        .rb-recientes a { color: #2a377e; font-weight: 600; line-height: 28px; }

        /* Pacientes */
        .rb-lista { margin: 0 0 16px; padding: 0; list-style: none; border: 1px solid #e5e7f0; border-radius: 14px; background: #fff; }
        .rb-lista li + li { border-top: 1px solid #eceef5; }
        .rb-lista li:first-child > a { border-radius: 13px 13px 0 0; }
        .rb-lista li:last-child > a { border-radius: 0 0 13px 13px; }
        .rb-lista li:only-child > a { border-radius: 13px; }
        .rb-fila {
            display: grid; align-items: center; gap: 4px 20px; padding: 10px 16px;
            grid-template-columns: minmax(200px, 1.5fr) minmax(150px, 1fr) minmax(150px, 1.1fr) 140px 204px 12px;
            color: var(--r-ink); font-size: .88rem; line-height: 1.35;
        }
        .rb-fila:hover { background: #f7f9fd; color: var(--r-ink); text-decoration: none; }
        .rb-fila:focus, .rb-mas:focus { outline: 0; background: #eef1fb; box-shadow: inset 4px 0 0 #2a377e; color: var(--r-ink); text-decoration: none; }
        .rb-quien, .rb-donde, .rb-ultimo { min-width: 0; overflow-wrap: anywhere; }
        .rb-nombre { display: block; font-size: .95rem; font-weight: 600; }
        .rb-dato { display: block; font-size: .8rem; font-weight: 400; color: #5b6475; font-variant-numeric: tabular-nums; }
        .rb-donde { display: flex; gap: 8px; }
        .rb-donde .rb-color { margin-top: 3px; }
        .rb-bases { font-size: .8rem; color: #5b6475; white-space: nowrap; }
        .rb-bases .fas { width: 14px; text-align: center; }
        .rb-falta { text-align: right; }
        .rb-flecha { font-size: .8rem; color: #6b7280; }
        .rb-mas { display: block; padding: 0 16px; line-height: 48px; color: #2a377e; font-size: .88rem; font-weight: 600; text-align: center; }
        .rb-mas:hover { background: #f7f9fd; color: #2a377e; }
        .rb-paginas { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; margin: 0 4px 16px; }
        .rb-paginas .pagination { margin: 0; }

        /* Tarjetas de servicio: el mismo marco de las tarjetas de paciente (borde
           fino gris, franja de color a la izquierda de la cabecera y pie separado
           por una línea punteada), con el color de su grupo. Los valores vienen de
           ServicioGrupo::estiloBloque(); estos son los del servicio sin grupo. */
        .rb-bloque { margin-bottom: 20px; }
        .rb-subtitulo { display: flex; align-items: center; gap: 8px; margin: 0 4px 8px; font-size: .92rem; font-weight: 600; color: var(--r-ink); }
        .rb-tarjetas { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(232px, 100%), 1fr)); gap: 12px; }
        .service-tile {
            --tile-bg: #2a377e; --tile-borde: #2a377e; --tile-suave: #2a377e13; --tile-fg: #ffffff;
            display: flex; flex-direction: column;
            border: 1px solid #e7e9f2; border-radius: 14px; background: #fff; color: #262b34;
            transition: border-color .16s ease, box-shadow .16s ease;
        }
        .service-tile-cab {
            flex: 1 1 auto; display: flex; align-items: center; gap: 12px;
            min-height: 60px; padding: 12px 12px 12px 10px;
            border-left: 4px solid var(--tile-borde); border-radius: 13px 13px 0 0;
            background: linear-gradient(var(--tile-suave), var(--tile-suave)), #fff;
        }
        /* Al pasar o enfocar se marca plano, sin sombra ni movimiento: contorno de
           2px del color del grupo y el fondo un poco más intenso. */
        .service-tile:hover, .service-tile:focus {
            border-color: var(--tile-borde); box-shadow: 0 0 0 1px var(--tile-borde);
            color: #262b34; text-decoration: none; outline: 0;
        }
        .service-tile:focus-visible { border-color: #2a377e; box-shadow: 0 0 0 2px #2a377e; }
        .service-tile:hover .service-tile-cab, .service-tile:focus .service-tile-cab {
            background: linear-gradient(var(--tile-suave), var(--tile-suave)), linear-gradient(var(--tile-suave), var(--tile-suave)), #fff;
        }
        .service-tile-ico {
            flex: 0 0 auto; display: inline-flex; align-items: center; justify-content: center;
            width: 32px; height: 32px; border-radius: 9px; background: var(--tile-bg); color: var(--tile-fg); font-size: .88rem;
        }
        .service-tile-name { flex: 1 1 auto; min-width: 0; font-size: .9rem; font-weight: 700; line-height: 1.3; overflow-wrap: anywhere; }
        .service-tile-name .rb-dato { font-size: .76rem; color: #4d5566; }
        .service-tile-arrow { color: #6b7280; font-size: .8rem; }
        .service-tile-stats {
            display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; padding: 8px 12px 8px 14px;
            border-top: 1px dashed var(--r-borde); border-radius: 0 0 13px 13px; background: var(--r-surface-2);
            font-size: .78rem; color: #464e5e; font-variant-numeric: tabular-nums;
        }
        .service-tile-proa { padding: 1px 8px; border-radius: 999px; background: var(--r-ok-bg); color: #19693f; font-weight: 700; }
        .service-tile-falta { flex: 1 0 100%; color: #5b6475; }

        /* La barra de contexto queda fija arriba: que no tape la fila enfocada. */
        .js-item { scroll-margin-top: 100px; }

        #registros-resultados .r-aviso a { color: #2a377e; font-weight: 600; text-decoration: underline; }

        /* Un paciente en la lista de su servicio: el bloque se despliega ahí mismo. */
        .js-bloque { display: block; color: inherit; transition: background-color .18s ease; }
        .js-bloque:hover, .js-bloque:focus { background: #f7f9fd !important; color: inherit; text-decoration: none; }
        .js-bloque:focus { outline: 0; }
        .js-bloque strong, .js-bloque small { user-select: text; } /* para copiar el documento o la historia */
        .js-bloque:focus-visible { box-shadow: inset 0 0 0 2px #2a377e; }

        .rb-otros { white-space: normal; flex-wrap: wrap; }
        .rb-otros a { color: #2a377e; font-weight: 600; }

        #registros-resultados { transition: opacity .15s ease .12s; }
        #registros-resultados.rb-cargando { opacity: .55; }
        /* Lo que se escriba en una ficha que ya se va a cambiar se perdería. */
        #registros-resultados.rb-cargando .patient-card { pointer-events: none; }
        .rb-op:focus-visible, .rb-select:focus-visible, .rb-ver a:focus-visible, .rb-hermanos a:focus-visible,
        .rb-enlace:focus-visible, .rb-borrar:focus-visible, .rb-recientes a:focus-visible, .r-ctx-volver:focus-visible {
            outline: 2px solid #2f6fed; outline-offset: 2px;
        }

        @media (max-width: 1199.98px) {
            .rb-fila { grid-template-columns: minmax(0, 1.5fr) minmax(0, 1.2fr) 204px 12px; }
            .rb-ultimo { grid-column: 1; }
            .rb-bases { grid-column: 2; }
            .rb-falta { grid-column: 3; grid-row: 1 / span 2; }
            .rb-flecha { grid-column: 4; grid-row: 1 / span 2; }
            .rb-renglon { flex-wrap: wrap; }
            .rb-renglon .rb-tira, .rb-tira:not(:last-child) { flex: 1 1 0; }
            .rb-selectores { flex: 1 0 100%; margin-left: 60px; justify-content: flex-start; }
        }
        @media (max-width: 767.98px) {
            .rb-caja { gap: 8px; padding-left: 12px; }
            .rb-caja input { font-size: 1rem; }
            .rb-caja .r-btn { display: none; }
            .rb-renglon { flex-flow: column nowrap; gap: 4px; }
            .rb-rotulo { flex: none; line-height: 20px; }
            /* En el teléfono los botones van en una tira que se desliza. El margen
               negativo la lleva hasta el borde, para que se vea que sigue. */
            .rb-renglon .rb-tira, .rb-tira:not(:last-child) {
                position: relative; flex: none; align-self: stretch; flex-wrap: nowrap; overflow-x: auto;
                margin: 0 -8px; padding: 2px 8px 6px;
            }
            .rb-op { flex: 0 0 auto; }
            .rb-selectores { flex: none; align-self: stretch; margin-left: 0; }
            .rb-selectores > * { flex: 1 1 40%; min-width: 0; justify-content: center; }
            .rb-hermanos { position: relative; flex-wrap: nowrap; overflow-x: auto; padding-bottom: 4px; }
            .rb-hermanos a { flex: 0 0 auto; }
            .rb-oculto { display: inline; }
            .js-mas-hermanos { display: none; }
            .rb-fila { grid-template-columns: minmax(0, 1fr) 12px; }
            .rb-fila > * { grid-column: 1 !important; }
            .rb-falta { grid-row: auto; text-align: left; }
            .rb-falta .rb-dato { display: inline; margin-left: 8px; }
            .rb-fila > .rb-flecha { grid-column: 2 !important; grid-row: 1; }
            .rb-tarjetas { grid-template-columns: 1fr 1fr; }
            .service-tile-ico { display: none; }
            /* Los nombres largos y sus etiquetas no caben en un renglón. */
            .patient-header > .d-flex, .med-header > .d-flex { flex-wrap: wrap; gap: 8px; }
            .patient-avatar { flex: 0 0 auto; }
        }
        @media (max-width: 479.98px) { .rb-tarjetas { grid-template-columns: 1fr; } }
        @media (prefers-reduced-motion: reduce) { #registros-resultados, .service-tile { transition: none; } }
