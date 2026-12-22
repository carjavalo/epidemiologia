{{-- Estilos del módulo de indicadores. Usa las variables --r-* de public/css/registros.css. --}}
<style>
    .ind-nav { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:16px; }
    .ind-nav a { padding:9px 16px; border-radius:10px; font-weight:600; color:var(--r-muted); background:var(--r-surface); border:1px solid var(--r-borde); text-decoration:none; }
    .ind-nav a:hover { color:var(--r-navy); }
    .ind-nav a.on { background:var(--r-navy); border-color:var(--r-navy); color:#fff; }
    .ind-nav em { font-style:normal; font-size:.75rem; background:var(--r-pend-bg); color:var(--r-pend-fg); border-radius:999px; padding:1px 8px; margin-left:6px; }

    .ind-filtros { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; background:var(--r-surface); border:1px solid var(--r-borde); border-radius:14px; padding:12px 14px; margin-bottom:16px; }
    .ind-filtros label { display:flex; flex-direction:column; gap:3px; font-size:.78rem; font-weight:600; color:var(--r-muted); margin:0; }
    .ind-filtros select, .ind-filtros input { min-height:38px; border:1px solid var(--r-borde); border-radius:9px; padding:6px 10px; font-size:.92rem; color:var(--r-ink); background:#fff; }
    .ind-seg { display:inline-flex; border:1px solid var(--r-borde); border-radius:10px; padding:3px; background:#fff; }
    .ind-seg input { position:absolute; opacity:0; pointer-events:none; }
    .ind-seg span { display:block; padding:6px 14px; border-radius:7px; font-weight:600; color:var(--r-muted); cursor:pointer; font-size:.9rem; }
    .ind-seg input:checked + span { background:var(--r-navy); color:#fff; }
    .ind-seg input:focus-visible + span { outline:3px solid var(--r-info-rail); }

    .ind-kpis { display:grid; grid-template-columns:repeat(4, minmax(0,1fr)); gap:12px; margin-bottom:16px; }
    @media (max-width: 991.98px) { .ind-kpis { grid-template-columns:repeat(2, minmax(0,1fr)); } }
    .ind-kpi { background:var(--r-surface); border:1px solid var(--r-borde); border-radius:14px; padding:14px 16px; border-top:3px solid var(--r-navy); }
    .ind-kpi.rojo { border-top-color:var(--r-pend-fg); }
    .ind-kpi small { display:block; color:var(--r-muted); font-weight:600; font-size:.8rem; }
    .ind-kpi strong { display:block; font-size:2rem; line-height:1.15; font-weight:700; color:var(--r-ink); font-variant-numeric:tabular-nums; margin:4px 0 2px; }
    .ind-kpi.rojo strong { color:var(--r-pend-fg); }
    .ind-kpi span { font-size:.8rem; color:var(--r-muted); }

    .ind-card { background:var(--r-surface); border:1px solid var(--r-borde); border-radius:14px; margin-bottom:16px; }
    .ind-card > header { display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; padding:12px 16px; border-bottom:1px solid var(--r-borde); }
    .ind-card > header h3 { font-size:1.05rem; font-weight:700; margin:0; color:var(--r-ink); }
    .ind-card > header p { margin:2px 0 0; font-size:.82rem; color:var(--r-muted); }
    .ind-card .cuerpo { padding:14px 16px; }
    .ind-scroll { overflow-x:auto; }

    .ind-tabla { width:100%; border-collapse:collapse; font-variant-numeric:tabular-nums; font-size:.9rem; }
    .ind-tabla th, .ind-tabla td { padding:7px 10px; border-bottom:1px solid var(--r-borde); text-align:right; white-space:nowrap; }
    .ind-tabla th:first-child, .ind-tabla td:first-child { text-align:left; white-space:normal; min-width:170px; }
    .ind-tabla thead th { font-size:.76rem; color:var(--r-muted); font-weight:600; vertical-align:bottom; background:#fafbfd; }
    .ind-tabla tbody tr:hover td { background:#f7f8fc; }
    .ind-tabla tr.sel td { background:var(--r-info-bg); }
    .ind-tabla tfoot td { font-weight:700; background:#f5f6fa; }
    .ind-tabla a.sala { color:var(--r-ink); }
    .ind-tabla a.sala:hover { color:var(--r-navy); text-decoration:underline; }
    .ind-tabla .vacio { color:#b4bac6; }

    .ind-barra { display:inline-block; width:60px; height:8px; border-radius:4px; background:var(--r-borde); vertical-align:middle; margin-right:6px; overflow:hidden; }
    .ind-barra i { display:block; height:100%; background:var(--r-navy); }
    .ind-barra.alto i { background:var(--r-pend-fg); }
    .ind-pct { display:inline-block; min-width:46px; }

    .ind-serie { display:grid; grid-template-columns:repeat(12, minmax(0,1fr)); gap:4px; height:170px; margin-top:6px; }
    .ind-serie div { display:flex; flex-direction:column; align-items:center; height:100%; }
    .ind-serie .col { flex:1; width:100%; display:flex; align-items:flex-end; justify-content:center; }
    .ind-serie i { display:block; width:100%; max-width:24px; background:#c9cfe8; border-radius:4px 4px 0 0; }
    .ind-serie .on i { background:var(--r-navy); }
    .ind-serie b { font-size:.72rem; color:var(--r-navy); min-height:16px; white-space:nowrap; }
    .ind-serie span { font-size:.74rem; color:var(--r-muted); margin-top:3px; }

    .ind-alertas { list-style:none; margin:0; padding:0; max-height:460px; overflow:auto; }
    .ind-alertas li { padding:9px 16px; border-bottom:1px solid var(--r-borde); font-size:.86rem; }
    .ind-alertas li:last-child { border-bottom:0; }
    .ind-alertas small { display:block; color:var(--r-muted); }
    .ind-chip { display:inline-block; font-size:.72rem; font-weight:700; border-radius:999px; padding:2px 9px; margin-right:6px; white-space:nowrap; }
    .ind-chip.err  { background:var(--r-pend-bg); color:var(--r-pend-fg); }
    .ind-chip.adv  { background:var(--r-avi-bg);  color:var(--r-avi-fg); }
    .ind-chip.info { background:var(--r-info-bg); color:var(--r-info-fg); }
    .ind-chip.ok   { background:var(--r-ok-bg);   color:var(--r-ok-fg); }
    .ind-chip.neut { background:var(--r-neut-bg); color:var(--r-neut-fg); }

    .ind-cap td input { width:92px; text-align:right; border:1px solid var(--r-borde); border-radius:8px; padding:5px 8px; font-variant-numeric:tabular-nums; }
    .ind-cap td input:focus { border-color:var(--r-navy); outline:2px solid var(--r-info-rail); }
    .ind-cap td input.cambio { background:#fffbea; border-color:var(--r-avi-rail); }
    .ind-cap td input:disabled { background:#f3f4f7; color:var(--r-muted); }
    .ind-cap td.auto { background:var(--r-ok-bg); color:var(--r-ok-fg); font-weight:600; }
    .ind-cap td.na { color:#b4bac6; font-size:.78rem; }
    .ind-leyenda { display:flex; gap:16px; flex-wrap:wrap; font-size:.82rem; color:var(--r-muted); margin-bottom:10px; }
    .ind-copiar { border:1px solid var(--r-borde, #e5e7eb); border-radius:10px; padding:8px 12px; margin-bottom:12px; background:#fafbfc; }
    .ind-copiar summary { cursor:pointer; font-weight:600; font-size:.88rem; color:#2a377e; }
    .ind-copiar-form { display:flex; flex-wrap:wrap; align-items:center; gap:12px 18px; margin-top:10px; }
    .ind-copiar-form label { margin:0; font-size:.85rem; display:flex; align-items:center; gap:6px; }
    .ind-copiar-form select { padding:4px 8px; border:1px solid #d1d5db; border-radius:6px; font-size:.85rem; }
    .ind-copiar-check { font-weight:400; }
    .ind-copiar-nota { font-size:.8rem; color:var(--r-muted); margin:8px 0 0; }
    .ind-copiar-vacio { margin-bottom:12px; }

    .ind-conf h4 { font-size:.95rem; font-weight:700; margin:14px 0 8px; }
    .ind-checks { display:flex; flex-wrap:wrap; gap:6px 18px; }
    .ind-checks label { font-weight:500; margin:0; display:inline-flex; gap:6px; align-items:center; }
    .ind-grupos { display:flex; flex-wrap:wrap; gap:2px 10px; font-size:.78rem; }
    .ind-grupos label { margin:0; font-weight:500; display:inline-flex; gap:4px; align-items:center; white-space:nowrap; }
    .ind-vig { display:inline-flex; align-items:center; gap:4px; background:var(--r-neut-bg); color:var(--r-neut-fg); border-radius:999px; padding:2px 4px 2px 10px; margin:2px 4px 2px 0; font-size:.8rem; }
    .ind-vig button { border:0; background:none; color:var(--r-pend-fg); padding:0 6px; cursor:pointer; }
    .ind-saltos { display:flex; gap:16px; flex-wrap:wrap; margin-bottom:14px; }
    .ind-saltos a { font-weight:600; color:var(--r-navy); }
    .ind-btn-sec { border:1px solid var(--r-borde); border-radius:10px; padding:7px 14px; background:#fff; color:var(--r-ink); font-weight:600; }
    .ind-btn-sec:hover { border-color:var(--r-navy); color:var(--r-navy); }
</style>
