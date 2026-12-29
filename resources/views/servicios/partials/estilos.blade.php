<style>
    .srv-tabs { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:14px; }
    .srv-tabs a { padding:9px 16px; border-radius:10px; font-weight:600; color:var(--r-muted); background:var(--r-surface); border:1px solid var(--r-borde); text-decoration:none; }
    .srv-tabs a:hover { color:var(--r-navy); }
    .srv-tabs a b { font-weight:600; opacity:.7; margin-left:3px; font-variant-numeric:tabular-nums; }
    .srv-tabs a.on { background:var(--r-navy); border-color:var(--r-navy); color:#fff; }
    .srv-tabs em { font-style:normal; font-size:.75rem; background:var(--r-pend-bg); color:var(--r-pend-fg); border-radius:999px; padding:1px 8px; margin-left:6px; }

    .srv-aviso { align-items:center; flex-wrap:wrap; }
    .srv-aviso > span { flex:1 1 320px; }
    .srv-aviso a:not(.r-btn) { color:inherit; text-decoration:underline; }
    .srv-aviso .r-btn { white-space:nowrap; }

    .srv-filtros { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:10px; }
    .srv-filtros a { padding:5px 12px; border-radius:999px; font-size:.83rem; font-weight:600; color:var(--r-neut-fg); background:#fff; border:1px solid var(--r-borde); text-decoration:none; }
    .srv-filtros a.on { background:#e8ebf7; border-color:var(--r-navy); color:var(--r-navy); }
    .srv-filtros b { font-variant-numeric:tabular-nums; opacity:.75; }

    .srv-tabla td { vertical-align:middle; }
    .srv-tabla tr.srv-cambio > td { background:#fffaf0; }
    .srv-mono, .srv-texto { font-family:ui-monospace,Consolas,Menlo,monospace; font-size:.82rem; overflow-wrap:anywhere; }
    .srv-textos { display:flex; flex-wrap:wrap; gap:5px 6px; align-items:center; }
    .srv-texto { display:inline-flex; align-items:center; gap:6px; padding:2px 8px; border-radius:6px; background:var(--r-neut-bg); color:var(--r-ink); }
    .srv-texto--pend { background:var(--r-avi-bg); color:var(--r-avi-fg); }
    .srv-texto-x { border:0; background:none; color:inherit; font-size:1.05rem; line-height:1; padding:2px 3px; margin-right:-4px; border-radius:4px; cursor:pointer; }
    .srv-texto-x:hover { background:var(--r-pend-bg); color:var(--r-pend-fg); }
    .srv-mas, .srv-vincular { border:0; background:none; padding:3px 7px; border-radius:6px; font-size:.8rem; font-weight:600; color:var(--r-navy); cursor:pointer; white-space:nowrap; }
    .srv-vincular i { font-size:.72rem; margin-right:2px; }
    .srv-mas:hover, .srv-vincular:hover { background:#e8ebf7; }
    .srv-sugerencia { border:0; background:none; padding:4px 0 0; font-size:.8rem; font-weight:600; color:var(--r-info-fg); cursor:pointer; text-align:left; }
    .srv-sugerencia:hover { text-decoration:underline; }

    .srv-mv-tit { font-size:.86rem; font-weight:700; margin:0 0 7px; }
    .srv-mv-lista { border:1px solid var(--r-borde); border-radius:10px; max-height:300px; overflow-y:auto; }
    .srv-mv-lista:empty { display:none; }
    .srv-mv-lista--alta { max-height:min(52vh,460px); }
    .srv-mv-lista--alta .srv-mv-n { flex:0 1 auto; max-width:46%; text-align:right; }
    .srv-mv-sec { position:sticky; top:0; z-index:1; margin:0; padding:7px 13px; font-size:.78rem; font-weight:700; color:var(--r-muted); background:#f6f7fc; border-bottom:1px solid var(--r-borde-2); }
    .srv-mv-sec small { font-weight:400; }
    .srv-mv-fila { display:flex; align-items:center; gap:11px; margin:0; padding:8px 13px; font-weight:400; cursor:pointer; border-bottom:1px solid var(--r-borde-2); }
    .srv-mv-fila:last-child { border-bottom:0; }
    .srv-mv-fila:hover { background:#f6f7fc; }
    .srv-mv-fila input { flex:0 0 auto; width:16px; height:16px; }
    .srv-mv-cuerpo, .srv-mv-n { font-weight:400; } /* AdminLTE pone en negrita todo <label> */
    .srv-mv-cuerpo { flex:1 1 auto; min-width:0; display:flex; flex-direction:column; }
    .srv-mv-sin { color:var(--r-pend-fg); }
    .srv-mv-n { flex:0 0 auto; font-size:.78rem; color:var(--r-muted); font-variant-numeric:tabular-nums; }

    .srv-grupos { border-radius:14px; }
    .srv-grupos-tit { font-size:1.05rem; font-weight:700; margin:0; }
    .srv-grupos-sub { color:#6b7280; font-size:.85rem; margin:2px 0 12px; }
    .srv-grupos-lista { display:grid; grid-template-columns:repeat(auto-fill,minmax(min(420px,100%),1fr)); gap:18px 24px; }
    .srv-grupo { display:flex; flex-wrap:wrap; align-items:center; align-content:flex-start; gap:8px; margin:0; }
    .srv-grupo .form-control { flex:1 1 0; min-width:0; }
    .srv-grupo-pie { flex:1 0 100%; display:flex; flex-wrap:wrap; align-items:center; gap:10px; padding-left:42px; }
    .srv-grupo-svs { flex:1 0 100%; padding-left:42px; color:#6b7280; line-height:1.35; margin-top:-2px; }
    .srv-punto { display:inline-block; width:14px; height:14px; border-radius:4px; vertical-align:-2px; border:1px solid rgba(0,0,0,.15); }
    .srv-grupo-n { white-space:nowrap; }
    .srv-grupo--nuevo { grid-column:1 / -1; max-width:560px; padding-top:8px; border-top:1px dashed #e5e7eb; }
    .srv-color { width:34px; height:30px; padding:0 2px; border:1px solid #d1d5db; border-radius:6px; background:#fff; cursor:pointer; flex:0 0 auto; }
    .srv-chip { display:inline-block; padding:2px 10px; border-radius:999px; font-size:.78rem; font-weight:700; border:1px solid rgba(0,0,0,.08); }
</style>
