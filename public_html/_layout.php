<?php
function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** 30712345678 → 30-71234567-8 */
function fmt_cuit(?string $c): string
{
    $c = preg_replace('/\D/', '', (string)$c);
    return strlen($c) === 11 ? substr($c, 0, 2) . '-' . substr($c, 2, 8) . '-' . substr($c, 10) : (string)$c;
}

function fmt_money($v, bool $cero = true): string
{
    if ($v === null || $v === '') return '—';
    $v = (float)$v;
    if (!$cero && $v == 0.0) return '—';
    return ($v < 0 ? '−' : '') . '$ ' . number_format(abs($v), 2, ',', '.');
}

function iniciales(string $n): string
{
    $p = preg_split('/[\s,]+/u', trim($n), -1, PREG_SPLIT_NO_EMPTY);
    return mb_strtoupper(mb_substr($p[0] ?? '?', 0, 1) . mb_substr($p[1] ?? '', 0, 1));
}

/** Ícono SVG de trazo (decorativo). */
/** Botón para copiar la CUIT sin guiones (para pegarla en los portales de ARCA, ARBA, etc.). */
function copiar_cuit(?string $cuit): string
{
    $c = preg_replace('/\D/', '', (string)$cuit);
    if ($c === '') return '';
    return '<button type="button" class="copiar" data-copiar="' . h($c) . '" title="Copiar CUIT sin guiones (' . h($c) . ')" aria-label="Copiar CUIT sin guiones">'
        . icono('copiar', 14) . '</button>';
}

function icono(string $n, int $s = 18): string
{
    $p = [
        'grafico'  => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'detalle'  => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/>',
        'pagos'    => '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/>',
        'calendario' => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M8 2v4M16 2v4M3 10h18"/>',
        'tablero'  => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'campana'  => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
        'copiar'   => '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        'ok'       => '<path d="M20 6 9 17l-5-5"/>',
        'ojo'      => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'clientes' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'importar' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/>',
        'sync'     => '<path d="M21 12a9 9 0 0 1-15.5 6.3L3 16"/><path d="M3 12a9 9 0 0 1 15.5-6.3L21 8"/><path d="M21 3v5h-5M3 21v-5h5"/>',
        'ajustes'  => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3h0a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8v0a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'salir'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
        'buscar'   => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'pdf'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M12 18v-6M9 15l3 3 3-3"/>',
        'mail'     => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/>',
        'alerta'   => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        'flecha'   => '<path d="m15 18-6-6 6-6"/>',
    ][$n] ?? '';
    return '<svg width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

function layout_top(string $titulo, ?array $user = null): void
{
    $pag = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $act = fn(array $ps) => in_array($pag, $ps, true) ? ' class="activo" aria-current="page"' : '';
    $rol = $user['rol'] ?? '';
    ?>
<!doctype html>
<html lang="es"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($titulo) ?> · Tablado Marquez</title>
<link rel="icon" href="img/favicon-32.png" sizes="32x32" type="image/png">
<link rel="apple-touch-icon" href="img/apple-touch-icon.png">
<meta property="og:type" content="website">
<meta property="og:site_name" content="Tablado Marquez · Estudio Contable">
<meta property="og:title" content="Portal de clientes · Tablado Marquez">
<meta property="og:description" content="Tu portal impositivo: situación fiscal, vencimientos, VEP y comprobantes, cuando quieras.">
<meta property="og:url" content="https://clientes.tmestudio.com.ar/">
<meta property="og:image" content="https://clientes.tmestudio.com.ar/img/og-logo.jpg">
<meta property="og:image:width" content="600">
<meta property="og:image:height" content="600">
<meta property="og:locale" content="es_AR">
<meta name="twitter:card" content="summary">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
  :root { --bg:#f4f6f8; --card:#fff; --tx:#18212b; --mut:#5b6673; --mut2:#8792a0; --line:#e3e7ec; --line2:#edf0f3;
          --acc:#2a65a3; --acc-d:#13283f; --acc-l:#e9f0f8; --red:#a3241a; --red-l:#fde7e5; --amb:#8a4300; --amb-l:#fdf0d5;
          --ok:#0e6b4a; --ok-l:#dff5ea; --r:10px; }
  * { box-sizing:border-box }
  body { margin:0; font:14px/1.5 Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; background:var(--bg); color:var(--tx); -webkit-font-smoothing:antialiased }
  a { color:var(--acc) } a:hover { color:var(--acc-d) }
  /* Encabezado */
  .top { background:#fff; border-bottom:1px solid var(--line); position:sticky; top:0; z-index:10 }
  .top-in { max-width:1280px; margin:0 auto; padding:0 24px; min-height:60px; display:flex; flex-wrap:wrap; align-items:center; gap:8px 24px }
  .marca { display:flex; align-items:center; gap:10px; text-decoration:none; color:var(--tx); font-weight:600; font-size:15px }
  .marca img { height:32px; width:auto; display:block }
  .marca i { width:30px; height:30px; border-radius:7px; background:var(--acc); color:#fff; font:700 13px/30px Inter,sans-serif; text-align:center; font-style:normal }
  .nav { display:flex; flex-wrap:wrap; gap:2px; flex:1 }
  .nav a { display:flex; align-items:center; gap:7px; padding:8px 12px; border-radius:7px; color:var(--mut); text-decoration:none; font-weight:500 }
  .nav a:hover { background:#f2f4f7; color:var(--tx) }
  .nav a.activo { background:var(--acc-l); color:var(--acc); font-weight:600 }
  .usuario { position:relative; margin-left:auto }
  .der { margin-left:auto; display:flex; align-items:center; gap:4px }
  .der .usuario { margin-left:0 }
  .campana { position:relative }
  .campana summary { list-style:none; cursor:pointer; width:38px; height:38px; border-radius:8px; display:flex; align-items:center; justify-content:center; color:var(--mut); position:relative }
  .campana summary::-webkit-details-marker { display:none }
  .campana summary:hover, .campana[open] summary { background:#f2f4f7; color:var(--tx) }
  .campana .punto { position:absolute; top:8px; right:9px; width:8px; height:8px; border-radius:50%; background:#d92d20; box-shadow:0 0 0 2px #fff }
  .campana .panel { position:absolute; right:0; top:44px; width:min(380px, 92vw); background:#fff; border:1px solid var(--line); border-radius:10px; box-shadow:0 10px 30px rgba(16,24,40,.12); z-index:30; max-height:70vh; overflow:auto }
  .campana .panel .cab { padding:12px 16px; margin:0; gap:8px; border-bottom:1px solid var(--line2); display:flex; justify-content:space-between; align-items:baseline; font-size:14px }
  .campana .panel .v { padding:12px 16px; margin:0; border-bottom:1px solid var(--line2) }
  .campana .panel .v ul li { margin:0 0 2px }
  .campana .panel .v b { font-size:13.5px } .campana .panel .v .f { color:var(--mut); font-size:12px }
  .campana .panel ul { margin:6px 0 0; padding-left:18px; font-size:13px; line-height:1.45; color:var(--tx) }
  .campana .panel .todas { display:block; padding:10px 16px; font-size:13px; text-align:center }
  .campana .panel { width:min(400px, 94vw) }
  .campana .cnt { position:absolute; top:3px; right:1px; min-width:17px; height:17px; padding:0 4px; border-radius:9px; background:#d92d20; color:#fff; font-size:10.5px; font-weight:700; line-height:17px; text-align:center; box-shadow:0 0 0 2px #fff }
  .campana .cnt:not([hidden]) ~ .punto { display:none }
  .campana .tabs-c { display:flex; gap:4px; padding:10px 10px 0; border-bottom:1px solid var(--line2); position:sticky; top:0; background:#fff; z-index:1 }
  .campana .tabs-c button { border:0; background:none; font:inherit; font-size:13px; font-weight:600; color:var(--mut); padding:7px 8px 9px; cursor:pointer; border-bottom:2px solid transparent; display:flex; align-items:center; gap:5px; white-space:nowrap }
  .campana .tabs-c button.on { color:var(--tx); border-bottom-color:var(--tm-blue, #2a65a3) }
  .campana .tabs-c .n { font-style:normal; font-size:11px; font-weight:700; background:#eef1f5; color:var(--mut); border-radius:9px; padding:1px 6px }
  .campana .tabs-c .n.rojo { background:#d92d20; color:#fff } .campana .tabs-c .n.ambar { background:#fdf0e1; color:#c2600d }
  .campana .panel .sub { padding:10px 16px 4px; font-size:11px; font-weight:700; color:var(--mut); text-transform:uppercase; letter-spacing:.03em }
  .campana .panel .cv { display:block; padding:9px 16px; border-bottom:1px solid var(--line2); text-decoration:none; color:var(--tx); font-size:13px; line-height:1.4 }
  .campana .panel .cv:hover { background:#f7f9fb }
  .campana .panel .cv b { display:block; font-size:13.5px } .campana .panel .cv .per { font-weight:500; color:var(--mut) }
  .campana .panel .cv .cl { display:block } .campana .panel .cv .f { display:block; color:var(--mut); font-size:12px; margin-top:2px }
  .campana .panel .tg { display:inline-block; font-weight:700; font-size:11px; padding:1px 6px; border-radius:3px }
  .campana .panel .t-hoy { background:#fdf0e1; color:#c2600d } .campana .panel .t-venc { background:#fbeceb; color:#b5291e } .campana .panel .t-ok { background:#e7f5ec; color:#1a7e44 }
  .campana .panel .vacio { padding:24px 16px; margin:0; text-align:center; color:var(--mut); font-size:13px }
  .usuario summary { list-style:none; display:flex; align-items:center; gap:10px; cursor:pointer; padding:4px; border-radius:8px; color:var(--mut); font-size:13px }
  .usuario summary::-webkit-details-marker { display:none }
  .usuario summary:hover { background:#f2f4f7 }
  .avatar { width:32px; height:32px; border-radius:50%; background:#dde5ec; color:var(--acc); font-weight:600; font-size:12px; display:flex; align-items:center; justify-content:center }
  .menu { position:absolute; right:0; top:calc(100% + 6px); background:#fff; border:1px solid var(--line); border-radius:var(--r); box-shadow:0 8px 24px rgba(16,24,40,.12); min-width:260px; max-width:340px; padding:6px; z-index:20 }
  .menu a { display:flex; align-items:center; gap:9px; padding:9px 10px; border-radius:7px; color:var(--tx); text-decoration:none }
  .menu a:hover { background:#f2f4f7 }
  .menu hr { border:0; border-top:1px solid var(--line); margin:6px 0 }
  .menu .rol { padding:6px 10px 8px; color:var(--mut2); font-size:12px }
  .chk-imp { display:grid; gap:12px }
  .chk-grupo { border:1px solid var(--line); border-radius:8px; padding:10px 14px; background:#fff }
  .chk-tit { font-weight:700; font-size:13px; color:var(--acc-d); margin-bottom:6px; text-transform:uppercase; letter-spacing:.03em }
  .chk-items { display:grid; grid-template-columns:repeat(auto-fill, minmax(260px, 1fr)); gap:4px 14px }
  .chk-items label { font-size:13.5px }
  .chk-frec { color:var(--mut2); font-size:11.5px }
  .chk-nuevo { margin-top:8px } .chk-nuevo summary { cursor:pointer; color:var(--acc); font-size:13px; font-weight:500 }
  .chk-form { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-top:8px }
  .chk-form input { padding:6px 8px; min-width:240px } .chk-form select { padding:6px }
  main { max-width:1280px; margin:0 auto; padding:28px 24px 56px }
  /* Títulos */
  .cab { display:flex; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; gap:12px; margin-bottom:22px }
  h1 { font-size:24px; font-weight:700; letter-spacing:-.01em; margin:0 0 4px }
  .sub { margin:0; color:var(--mut) }
  h2 { font-size:16px; font-weight:600; margin:32px 0 12px; display:flex; align-items:center; gap:10px; flex-wrap:wrap }
  h2 a { font-size:13px; font-weight:500 }
  /* Tarjetas e indicadores */
  .card { background:var(--card); border:1px solid var(--line); border-radius:var(--r); padding:18px }
  .kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:14px; margin-bottom:22px }
  .kpi { background:var(--card); border:1px solid var(--line); border-radius:var(--r); padding:16px 18px }
  .kpi .l { color:var(--mut); font-size:12px; font-weight:600; text-transform:uppercase; letter-spacing:.05em }
  .kpi .n { font-size:26px; font-weight:700; margin-top:6px; font-variant-numeric:tabular-nums; line-height:1.2 }
  .kpi .d { font-size:13px; color:var(--mut); margin-top:6px }
  .kpi .d.rojo { color:var(--red); font-weight:500 } .kpi .d.ambar { color:var(--amb); font-weight:500 }
  /* Tablas */
  .tabla { background:var(--card); border:1px solid var(--line); border-radius:var(--r); overflow:hidden }
  .tabla .scroll, .scroll { overflow-x:auto }
  table { width:100%; border-collapse:separate; border-spacing:0; background:var(--card); border:1px solid var(--line); border-radius:var(--r); overflow:hidden }
  .tabla table, .menu table { border:0; border-radius:0 }
  th, td { text-align:left; padding:11px 14px; border-bottom:1px solid var(--line2); vertical-align:middle }
  th { font-size:12px; font-weight:600; color:var(--mut); text-transform:uppercase; letter-spacing:.05em; background:#fafbfc; white-space:nowrap }
  tbody tr:last-child td { border-bottom:0 }
  tbody tr:hover td { background:#fafcfe }
  td.num, th.num { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap }
  tr.total td { background:#fafbfc; font-weight:600 }
  .fila-link { color:var(--tx); font-weight:600; text-decoration:none } .fila-link:hover { color:var(--acc) }
  .cuit { font-size:12px; color:var(--mut); font-variant-numeric:tabular-nums; white-space:nowrap }
  .scroll table { min-width:820px }
  /* Etiquetas */
  .copiar { display:inline-flex; align-items:center; justify-content:center; width:22px; height:22px; padding:0; margin-left:4px; vertical-align:middle;
    border:0; border-radius:6px; background:transparent; color:var(--mut); cursor:pointer; position:relative }
  .copiar:hover { background:rgba(0,0,0,.06); color:var(--acc) }
  .copiar.hecho { color:var(--ok) } .copiar.hecho::after { content:'¡Copiada!'; position:absolute; left:50%; top:-26px; transform:translateX(-50%);
    background:#1d2939; color:#fff; font-size:11px; font-weight:600; padding:3px 7px; border-radius:5px; white-space:nowrap; pointer-events:none }
  .tag { display:inline-flex; align-items:center; gap:4px; padding:3px 10px; border-radius:999px; font-size:12px; font-weight:600; white-space:nowrap }
  .t-red { background:var(--red-l); color:var(--red) } .t-amb { background:var(--amb-l); color:var(--amb) }
  .t-ok { background:var(--ok-l); color:var(--ok) } .t-mut { background:#eef1f4; color:var(--mut) } .t-blue { background:var(--acc-l); color:var(--acc) }
  /* Botones y formularios */
  button, .btn { display:inline-flex; align-items:center; justify-content:center; gap:7px; min-height:38px; padding:0 16px; border-radius:8px;
                 border:1px solid var(--acc); background:var(--acc); color:#fff; font:600 14px Inter,system-ui,sans-serif; cursor:pointer; text-decoration:none; white-space:nowrap }
  button:hover, .btn:hover { background:var(--acc-d); border-color:var(--acc-d); color:#fff }
  .btn-sec, button.btn-sec { background:#fff; color:var(--acc); border-color:#c9d2dc }
  .btn-sec:hover, button.btn-sec:hover { background:var(--acc-l); color:var(--acc-d); border-color:var(--acc) }
  td button, td .btn { min-height:32px; padding:0 12px; font-size:13px }
  button:disabled { opacity:.5; cursor:not-allowed }
  input, select, textarea { font:inherit; color:var(--tx); background:#fff; border:1px solid #c9d2dc; border-radius:8px; padding:8px 11px; min-height:38px; max-width:100% }
  input:focus, select:focus, textarea:focus { outline:2px solid #b8d2e6; outline-offset:0; border-color:var(--acc) }
  input[type=checkbox] { min-height:0; width:16px; height:16px; vertical-align:-3px; accent-color:var(--acc) }
  input[type=file] { padding:6px; background:#fafbfc }
  label { color:var(--mut); font-size:13px; font-weight:500 }
  label input, label select, label textarea { margin-top:4px; color:var(--tx) }
  details > summary { cursor:pointer }
  code { background:#f2f4f7; padding:2px 6px; border-radius:5px; font-size:13px }
  /* Avisos */
  .aviso { display:flex; gap:10px; align-items:flex-start; background:#fff8e6; border:1px solid #f3d58a; color:#6b3a00; padding:12px 14px; border-radius:var(--r); margin-bottom:16px }
  .aviso.ok { background:#ecfdf3; border-color:#abefc6; color:#05603a }
  .aviso.error { background:#fef3f2; border-color:#fecdca; color:#912018 }
  .nota { color:var(--mut); font-size:13px; margin:10px 0 0 }
  /* Subnavegación de la ficha */
  .secciones { display:flex; gap:4px; flex-wrap:wrap; border-bottom:1px solid var(--line); margin:8px 0 4px; position:sticky; top:60px; background:var(--bg); z-index:5; padding-top:6px }
  .secciones a { padding:10px 14px; color:var(--mut); text-decoration:none; font-weight:600; border-bottom:2px solid transparent; margin-bottom:-1px }
  .secciones a:hover { color:var(--acc); border-bottom-color:var(--acc) }
  h2[id] { scroll-margin-top:130px }
  .pie { max-width:1280px; margin:0 auto; padding:0 24px 32px; color:var(--mut2); font-size:12px }
  .nav-cli .c { display:none }
  @media (max-width: 720px) {
    .top-in { padding:8px 14px } main { padding:20px 14px 40px }
    .nav { order:3; flex-basis:100%; overflow-x:auto; flex-wrap:nowrap } .nav a span { display:none }
    .nav-cli a span.c { display:inline; font-size:13px } .nav-cli a { padding:6px 10px }
    .usuario summary .nombre { display:none }
    main > table, main > form > table, details > table { display:block; overflow-x:auto }
    .secciones { top:0; position:static }
  }
</style></head><body>
<?php if (TM\Auth::enVista()): $vv = $_SESSION['vista']; $vErr = $_SESSION['flash_err'] ?? ''; unset($_SESSION['flash_err']); ?>
<div style="background:#13283f;color:#fff;font-size:13.5px">
  <div style="max-width:1280px;margin:0 auto;padding:8px 20px;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
    <?= icono('ojo', 16) ?><span><b>Vista cliente</b> · estás viendo el portal como <b><?= h($vv['razon']) ?></b><?= $vv['email'] ? ' (' . h($vv['email']) . ')' : ' · este cliente todavía no tiene acceso' ?>. No se puede modificar nada.</span>
    <?php if ($vErr): ?><span style="background:#b42318;border-radius:5px;padding:2px 8px"><?= h($vErr) ?></span><?php endif ?>
    <form method="post" action="vista.php" style="margin:0 0 0 auto"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
      <button name="accion" value="salir" style="background:#fff;color:#13283f;border:0;border-radius:6px;padding:5px 12px;font-weight:600;cursor:pointer">Volver al estudio</button></form>
  </div>
</div>
<?php endif ?>
<header class="top"><div class="top-in">
  <?php // Sin sesión (pantalla de ingreso) el logo lleva al sitio del estudio; adentro, al inicio del portal ?>
  <a class="marca" href="<?= !$user ? 'https://tmestudio.com.ar/' : ($rol === 'cliente' ? 'panel.php' : 'index.php') ?>"<?= !$user ? ' title="Ir al sitio del estudio"' : '' ?>><img src="img/tm-logo.png" alt="Tablado Marquez · Estudio Contable" height="32"></a>
  <?php if ($user && $rol === 'cliente'): ?>
    <?php
      $cuentasCli = TM\Acceso::cuentas($user);
      $cidNav = TM\Acceso::clienteVisible($user, (int)($_GET['id'] ?? 0));
      $cuentaAct = null;
      foreach ($cuentasCli as $cc) if ((int)$cc['id'] === $cidNav) $cuentaAct = $cc;
      $pagCli = in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['resumen.php', 'facturacion.php', 'cliente.php'], true) ? basename($_SERVER['SCRIPT_NAME']) : 'resumen.php';
    ?>
    <nav class="nav nav-cli" aria-label="Principal">
      <a href="<?= $cidNav ? 'resumen.php?id=' . $cidNav : 'panel.php' ?>"<?= $act(['panel.php', 'resumen.php']) ?>><?= icono('tablero') ?><span class="l">Mi situación fiscal</span><span class="c">Resumen</span></a>
      <a href="facturacion.php?id=<?= $cidNav ?>&amp;vista=mensual"<?= $act(['facturacion.php']) ?>><?= icono('grafico') ?><span class="l">Evolución de facturación</span><span class="c">Facturación</span></a>
      <a href="cliente.php?id=<?= $cidNav ?>"<?= $act(['cliente.php']) ?>><?= icono('detalle') ?><span class="l">Mi situación fiscal (detallado)</span><span class="c">Detallado</span></a>
    </nav>
  <?php elseif ($user): ?>
    <nav class="nav" aria-label="Principal">
      <a href="index.php"<?= $act(['index.php', 'calendario.php']) ?>><?= icono('tablero') ?><span>Panel de control</span></a>
      <a href="clientes.php"<?= $act(['clientes.php', 'cliente.php']) ?>><?= icono('clientes') ?><span>Clientes</span></a>
      <?php if ($rol === 'admin'): ?><a href="honorarios.php"<?= $act(['honorarios.php']) ?>><?= icono('pagos') ?><span>Honorarios</span></a><?php endif ?>
      <?php if ($rol === 'admin'): ?><a href="reportes.php"<?= $act(['reportes.php']) ?>><?= icono('grafico') ?><span>Reportes estudio</span></a><?php endif ?>
      <a href="vista.php"<?= $act(['vista.php']) ?>><?= icono('ojo') ?><span>Vista cliente</span></a>
      <?php if (modulo_dfe()): ?><a href="sync.php"<?= $act(['sync.php']) ?>><?= icono('sync') ?><span>Sincronizar</span></a><?php endif ?>
    </nav>
  <?php endif ?>
  <?php if ($user): ?>
  <div class="der">
  <?php if ($rol !== 'cliente'): $hayNov = TM\Novedades::hayNuevas((int)$user['uid']); ?>
  <details class="campana" id="campana">
    <summary aria-label="Notificaciones" title="Notificaciones"><?= icono('campana', 19) ?><span class="cnt" hidden></span><?php if ($hayNov): ?><span class="punto"></span><?php endif ?></summary>
    <div class="panel">
      <div class="tabs-c" role="tablist">
        <button type="button" class="on" data-t="nov">Novedades<?php if ($hayNov): ?> <i class="n rojo">nuevo</i><?php endif ?></button>
        <button type="button" data-t="venc">Vencimientos <i class="n" id="c-venc">…</i></button>
        <button type="button" data-t="act">Actividad <i class="n" id="c-act">…</i></button>
      </div>
      <div data-tab="nov">
        <?php foreach (array_slice(TM\Novedades::LISTA, 0, 3) as [$nv, $nf, $nt, $ni]): ?>
        <div class="v"><b>Versión <?= h($nv) ?> · <?= h($nt) ?></b><div class="f"><?= h(date('d/m/Y', strtotime($nf))) ?></div>
          <ul><?php foreach ($ni as $it): ?><li><?= h($it) ?></li><?php endforeach ?></ul></div>
        <?php endforeach ?>
        <a class="todas" href="novedades.php">Ver todas las novedades</a>
      </div>
      <div id="campana-dyn"><p class="vacio" data-tab="venc" hidden>Cargando…</p><p class="vacio" data-tab="act" hidden>Cargando…</p></div>
    </div>
  </details>
  <script>
  (function () {
    var c = document.getElementById('campana'), csrf = <?= json_encode($_SESSION['csrf'] ?? '') ?>, hayNov = <?= $hayNov ? 'true' : 'false' ?>, nuevas = 0, tab = 'nov';
    function post(u) { var f = new FormData(); f.append('csrf', csrf); return fetch(u, { method: 'POST', body: f }); }
    function punto() { var p = c.querySelector('.punto'); if (!hayNov && !nuevas && p) p.remove(); if ((hayNov || nuevas) && !p) { p = document.createElement('span'); p.className = 'punto'; c.querySelector('summary').appendChild(p); } }
    function mostrar(t) {
      tab = t;
      c.querySelectorAll('.tabs-c button').forEach(function (b) { b.classList.toggle('on', b.dataset.t === t); });
      c.querySelectorAll('.panel [data-tab]').forEach(function (d) { d.hidden = d.dataset.tab !== t; });
    }
    function ver(t) {
      mostrar(t);
      if (t === 'nov' && hayNov) { hayNov = false; post('novedades.php'); var r = c.querySelector('.tabs-c .rojo'); if (r) r.remove(); punto(); }
      if (t === 'act' && nuevas) { nuevas = 0; post('campana.php'); document.getElementById('c-act').classList.remove('rojo'); punto(); }
    }
    c.querySelectorAll('.tabs-c button').forEach(function (b) { b.addEventListener('click', function () { ver(b.dataset.t); }); });
    c.addEventListener('toggle', function () { if (this.open) ver(tab); });
    fetch('campana.php', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      document.getElementById('campana-dyn').innerHTML = d.html;
      document.getElementById('c-venc').textContent = d.venc;
      if (d.venc) document.getElementById('c-venc').classList.add(d.hoy ? 'rojo' : 'ambar');
      var ca = document.getElementById('c-act'); ca.textContent = d.act; nuevas = d.nuevas; if (nuevas) ca.classList.add('rojo');
      var cnt = c.querySelector('.cnt'); if (d.venc) { cnt.textContent = d.venc > 99 ? '99+' : d.venc; cnt.hidden = false; cnt.title = d.venc + ' vencimientos de hoy o vencidos sin cerrar'; }
      if (c.open) ver(tab); else if (!hayNov) mostrar(d.venc ? 'venc' : (nuevas ? 'act' : 'nov')); else mostrar('nov');
      punto();
    }).catch(function () {});
  })();
  </script>
  <?php endif ?>
  <details class="usuario">
    <?php if ($rol === 'cliente' && $cuentaAct): ?>
    <summary aria-label="Cambiar de cuenta"><span class="nombre" style="text-align:right;line-height:1.25"><b style="color:var(--tx)"><?= h($cuentaAct['razon_social']) ?></b><?= count($cuentasCli) > 1 ? '<br><span style="font-size:11.5px">' . count($cuentasCli) . ' cuentas · cambiar ▾</span>' : '' ?></span><span class="avatar"><?= h(iniciales((string)$cuentaAct['razon_social'])) ?></span></summary>
    <?php else: ?>
    <summary aria-label="Menú de usuario"><span class="nombre"><?= h($user['nombre']) ?></span><span class="avatar"><?= h(iniciales((string)$user['nombre'])) ?></span></summary>
    <?php endif ?>
    <div class="menu">
      <div class="rol"><?= $rol === 'cliente' ? h($user['nombre']) : h(['admin' => 'Administrador', 'operador' => 'Operador', 'lectura' => 'Solo lectura'][$rol] ?? $rol) ?></div>
      <?php if ($rol === 'cliente' && count($cuentasCli) > 1): ?>
        <div class="rol" style="padding-top:2px">Ver la situación de</div>
        <?php foreach ($cuentasCli as $cc): ?>
          <a href="<?= h($pagCli) ?>?id=<?= (int)$cc['id'] ?><?= $pagCli === 'facturacion.php' ? '&amp;vista=mensual' : '' ?>" style="<?= (int)$cc['id'] === $cidNav ? 'background:var(--acc-l)' : '' ?>">
            <span class="avatar" style="width:28px;height:28px;font-size:11px;flex:none"><?= h(iniciales((string)$cc['razon_social'])) ?></span>
            <span style="line-height:1.25"><b style="font-weight:<?= (int)$cc['id'] === $cidNav ? 700 : 500 ?>"><?= h($cc['razon_social']) ?></b><br><span style="font-size:11.5px;color:var(--mut)"><?= h(fmt_cuit($cc['cuit'])) ?><?= $cc['relacion'] ? ' · ' . h($cc['relacion']) : '' ?></span></span></a>
        <?php endforeach ?>
        <hr>
      <?php endif ?>
      <?php if ($rol !== 'cliente'): ?>
        <?php if ($rol !== 'lectura'): ?><a href="importar.php"><?= icono('importar', 16) ?>Importar archivos</a><?php endif ?>
        <a href="envios.php"><?= icono('mail', 16) ?>Envíos del mes (tandas y cierre)</a>
        <a href="drive.php"><?= icono('importar', 16) ?>Archivos desde Drive</a>
        <a href="topes.php"><?= icono('ajustes', 16) ?>Topes de monotributo</a>
        <?php if ($rol === 'admin'): ?>
          <a href="vencimientos.php"><?= icono('calendario', 16) ?>Calendario de vencimientos</a>
          <a href="certificado.php"><?= icono('ajustes', 16) ?>Certificado ARCA</a>
          <a href="google.php"><?= icono('ajustes', 16) ?>Ingreso con Google</a>
        <?php endif ?>
        <hr>
      <?php endif ?>
      <a href="logout.php"><?= icono('salir', 16) ?>Salir</a>
    </div>
  </details>
  </div>
  <?php endif ?>
</div></header>
<main>
<?php }

function layout_bottom(): void
{
    // Copiar CUIT sin guiones: un solo manejador para todos los botones .copiar
    echo '<script>document.addEventListener("click",function(e){var b=e.target.closest("[data-copiar]");if(!b)return;e.preventDefault();e.stopPropagation();var t=b.getAttribute("data-copiar");'
        . 'function ok(){b.classList.add("hecho");var o=b.getAttribute("title");b.setAttribute("title","¡Copiada! "+t);setTimeout(function(){b.classList.remove("hecho");b.setAttribute("title",o)},1500)}'
        . 'if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(ok)}else{var a=document.createElement("textarea");a.value=t;a.style.position="fixed";a.style.opacity="0";document.body.appendChild(a);a.select();try{document.execCommand("copy");ok()}catch(x){}a.remove()}},true);</script>';
    echo '</main><div class="pie">© ' . date('Y') . ' Tablado Marquez · Estudio Contable · Todos los derechos reservados.' . (class_exists('TM\\Novedades') ? ' · v' . TM\Novedades::actual() : '') . '</div></body></html>';
}

/**
 * Checklist de impuestos agrupado por organismo, con un "¿falta alguno?" por grupo
 * (lo que se agrega queda en el catálogo para todos los clientes).
 */
function checklist_impuestos(array $marcados, array $detect = [], bool $agregar = true): string
{
    $grupos = [];
    foreach (TM\Obligaciones::catalogo() as $k => $d) $grupos[$d[1]][$k] = $d;   // ya viene ordenado por organismo y tema
    $o = '<div class="chk-imp">';
    foreach (TM\Obligaciones::ORGANISMOS as $org => $titulo) {
        $o .= '<div class="chk-grupo"><div class="chk-tit">' . h($titulo) . '</div><div class="chk-items">';
        foreach ($grupos[$org] ?? [] as $k => $d) {
            $frec = ['mensual' => 'mensual', 'anual' => 'anual', 'evento' => 'por fecha'][$d[2]] ?? $d[2];
            $o .= '<label><input type="checkbox" name="imp[]" value="' . h($k) . '"' . (in_array($k, $marcados, true) ? ' checked' : '') . '> '
                . h($d[0]) . (stripos($d[0], $frec) === false ? ' <span class="chk-frec">' . h($frec) . '</span>' : '')
                . (in_array($k, $detect, true) ? ' <span class="tag t-blue" style="font-size:10.5px">ARCA</span>' : '')
                . (str_starts_with($k, 'X') ? ' <span class="tag t-mut" style="font-size:10.5px">agregado</span>' : '') . '</label>';
        }
        $o .= '</div>';
        if ($agregar) {
            $o .= '<details class="chk-nuevo"><summary>¿Falta alguno de ' . h($org === 'COMARB' ? 'Convenio' : $org) . '? Agregalo</summary><div class="chk-form">'
                . '<input name="nuevo[' . $org . '][nombre]" placeholder="Nombre del impuesto o régimen" maxlength="120">'
                . '<select name="nuevo[' . $org . '][frecuencia]"><option value="mensual">Mensual</option><option value="anual">Anual</option><option value="evento">Por fecha (anticipos, cuotas)</option></select>'
                . '<select name="nuevo[' . $org . '][tipo]"><option value="ddjj">Se presenta (DDJJ)</option><option value="pago">Se paga (VEP / débito)</option></select>'
                . '<select name="nuevo[' . $org . '][vence]"><option value="siguiente">Vence el mes siguiente al período</option><option value="mismo">Vence en el mismo mes</option></select>'
                . '<span class="nota" style="margin:0">Se marca para este cliente y queda en la lista para los próximos. Las fechas se cargan en Calendario.</span></div></details>';
        }
        $o .= '</div>';
    }
    return $o . '</div>';
}
