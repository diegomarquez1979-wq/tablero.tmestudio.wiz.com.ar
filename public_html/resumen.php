<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Planilla;

$user = Auth::require();
$esCli = Auth::esCliente($user);
$id = TM\Acceso::clienteVisible($user, (int)($_GET['id'] ?? 0));
$c = Db::one('SELECT * FROM clientes WHERE id=?', [$id]);
if (!$c) { http_response_code(404); exit('Cliente no encontrado.'); }

$periodos = TM\Resumen::periodos($id);
$per = in_array($_GET['p'] ?? '', $periodos, true) ? $_GET['p'] : null;
$r = TM\Resumen::obtener($id, $per);
$visibles = $esCli ? TM\Acceso::visibles($user) : [];
// Monotributistas: recuadros de deuda, tope de la categoría, facturación y evolución (los mismos datos que el PDF)
$mr = TM\Resumen::monotributo($c);
if ($mr) { $monoR = $mr['mono']; $sctR = $mr['sct']; $plR = $mr['planes']; $fact12 = $mr['fact12']; $serie = $mr['serie']; $hayEvo = $mr['hay_evo']; } else { $monoR = null; }

/** Mini gráfico de barras agrupadas (ventas vs compras), SVG sin dependencias. */
function mini_evolucion(array $serie, string $a = 'Ventas', string $b = 'Compras'): string
{
    $W = 840; $H = 190; $L = 54; $R = 8; $T = 12; $B = 28;
    $max = max(1, max(array_merge(array_column($serie, 'v'), array_column($serie, 'c'))));
    // escala "linda": 1, 2, 2.5 o 5 × 10^n
    $paso = 10 ** floor(log10($max / 3)); foreach ([1, 2, 2.5, 5, 10] as $f) if ($max / ($paso * $f) <= 3) { $paso *= $f; break; }
    $tope = ceil($max / $paso) * $paso;
    $corto = function (float $v): string {
        if ($v >= 1e6) return '$' . rtrim(rtrim(number_format($v / 1e6, 1, ',', '.'), '0'), ',') . ' M';
        if ($v >= 1e3) return '$' . number_format($v / 1e3, 0, ',', '.') . ' k';
        return '$' . number_format($v, 0, ',', '.');
    };
    $plata = fn(float $v) => '$ ' . number_format($v, 2, ',', '.');
    $n = count($serie); $grupo = ($W - $L - $R) / $n; $bw = min(16, ($grupo - 10) / 2);
    $y = fn(float $v) => $T + ($H - $T - $B) * (1 - $v / $tope);
    $o = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" role="img" aria-label="' . $a . ' y ' . $b . ' de los últimos 12 meses" style="display:block;font-family:inherit">';
    for ($g = 0; $g <= $tope + 0.001; $g += $paso) {
        $yy = round($y($g), 1);
        $o .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $yy . '" y2="' . $yy . '" stroke="' . ($g == 0 ? '#c9d2dc' : '#edf1f5') . '" stroke-width="1"/>'
            . '<text x="' . ($L - 8) . '" y="' . ($yy + 4) . '" text-anchor="end" font-size="11" fill="#6b7785">' . $corto($g) . '</text>';
    }
    $barra = function (float $x, float $v, string $color) use ($y, $bw, $H, $B): string {
        if ($v <= 0) return '';
        $top = $y($v); $base = $H - $B; $h = max(1.5, $base - $top); $r = min(3, $bw / 2, $h);
        $top = $base - $h;
        return '<path d="M' . round($x, 1) . ',' . round($base, 1) . 'V' . round($top + $r, 1) . 'Q' . round($x, 1) . ',' . round($top, 1) . ' ' . round($x + $r, 1) . ',' . round($top, 1)
             . 'H' . round($x + $bw - $r, 1) . 'Q' . round($x + $bw, 1) . ',' . round($top, 1) . ' ' . round($x + $bw, 1) . ',' . round($top + $r, 1) . 'V' . round($base, 1) . 'Z" fill="' . $color . '"/>';
    };
    foreach ($serie as $i => $p) {
        $cx = $L + $grupo * $i + $grupo / 2;
        $o .= '<g><title>' . htmlspecialchars(ucfirst($p['tip'])) . "\n$a: " . $plata($p['v']) . "\n$b: " . $plata($p['c']) . (isset($p['pagar']) ? "\nIVA a pagar: " . $plata($p['pagar']) : '') . (isset($p['dj']) && !$p['dj'] ? "\nSin DDJJ cargada" : '') . '</title>'
            . '<rect x="' . round($L + $grupo * $i, 1) . '" y="' . $T . '" width="' . round($grupo, 1) . '" height="' . ($H - $T - $B) . '" fill="transparent"/>'
            . $barra($cx - $bw - 1, $p['v'], '#2a65a3') . $barra($cx + 1, $p['c'], '#e08a2c')
            . '<text x="' . round($cx, 1) . '" y="' . ($H - 10) . '" text-anchor="middle" font-size="11" fill="#6b7785">' . $p['etq'] . ($p['etq'] === 'ene' || $i === 0 ? ' ' . $p['anio'] : '') . '</text></g>';
    }
    return $o . '</svg>';
}

/** Clase del estado de pago ("Pendiente de pago", "No hay que pagar", "Pagado"…). */
function estado_cls(string $e): string
{
    $u = mb_strtolower($e);
    if ($u === '' || $u === '-') return '';
    if (str_contains($u, 'impago') || str_contains($u, 'vencido')) return 'e-red';
    if (str_contains($u, 'sin verificar')) return 'e-pend';
    if (str_contains($u, 'débit') || str_contains($u, 'sin saldo')) return 'e-ok';
    if (str_contains($u, 'no hay') || str_contains($u, 'no corresponde') || str_contains($u, 'sin ')) return 'e-mut';
    if (str_contains($u, 'pagad') || str_contains($u, 'al día') || str_contains($u, 'al dia') || str_contains($u, 'presentad')) return 'e-ok';
    return 'e-pend';
}
/** Celda con primer renglón destacado y el resto en gris ("IVA\n16 períodos…"). */
function celda(string $v): string
{
    $partes = explode("\n", $v);
    $o = h(Planilla::aAr(array_shift($partes)));
    foreach ($partes as $p) $o .= '<div class="sub2">' . h($p) . '</div>';
    return $o;
}

layout_top('Resumen impositivo', $user); ?>
<style>
  :root { --tm-navy:#13283f; --tm-blue:#3a78b5; --tm-light:#e9f0f8; --tm-head:#edf2f8; --tm-gris:#4f5e6e }
  .barra-res { display:flex; flex-wrap:wrap; gap:10px; align-items:center; justify-content:space-between; max-width:880px; margin:0 auto 14px }
  .barra-res select { padding:8px 10px; border:1px solid #c9d2dc; border-radius:8px; background:#fff; font:inherit }
  .kpis-mono { max-width:880px; margin:0 auto 16px }
  .evo-mini { max-width:880px; margin:0 auto 16px; background:#fff; border:1px solid var(--line); border-radius:var(--r); padding:14px 18px 10px; box-sizing:border-box }
  .evo-cab { display:flex; justify-content:space-between; align-items:flex-start; gap:10px; flex-wrap:wrap; margin-bottom:6px; font-size:14px }
  .evo-sub { display:block; font-size:12px; color:var(--mut); font-weight:400 }
  .evo-ley { display:flex; gap:16px; font-size:13px; color:var(--mut); flex-wrap:wrap }
  .evo-ley i { display:inline-block; width:10px; height:10px; border-radius:3px; margin-right:6px; vertical-align:-1px }
  .evo-ley b { color:var(--tx) }
  .evo-link { display:inline-block; margin-top:4px; font-size:13px }
  .iva-anual { margin-top:14px; border:1px solid #e3e7ec; border-radius:6px; padding:12px 14px 10px }
  .iva-res { display:grid; grid-template-columns:repeat(3,1fr); gap:10px; margin-top:8px; padding-top:10px; border-top:1px solid var(--line) }
  .iva-res span { display:block; font-size:12px; color:var(--mut) } .iva-res b { font-size:16px; font-variant-numeric:tabular-nums }
  @media (max-width:640px) { .iva-res { grid-template-columns:1fr } }
  .evo-svg { overflow-x:auto; -webkit-overflow-scrolling:touch }
  @media (max-width: 640px) { .evo-svg svg { min-width:580px } .evo-ley { gap:4px 14px } }
  .evo-mini svg g:hover rect { fill:rgba(42,101,163,.06) }
  .hoja { max-width:880px; margin:0 auto; background:#fff; border:1px solid var(--line); border-radius:6px; padding:38px 44px 28px; box-shadow:0 2px 10px rgba(16,24,40,.05); color:#1d2733 }
  .hoja .enc { display:flex; justify-content:space-between; align-items:center; gap:16px; padding-bottom:16px; border-bottom:3px solid var(--tm-blue) }
  .hoja .enc img { height:46px; width:auto }
  .hoja .enc .tit { text-align:right; font-weight:700; font-size:12.5px; letter-spacing:.04em; color:var(--tm-gris); line-height:1.45; white-space:pre-line }
  .hoja h1 { font-size:26px; color:var(--tm-navy); margin:22px 0 0; letter-spacing:-.01em }
  .hoja .cuitr { color:var(--tm-gris); font-size:14px; margin-bottom:6px }
  .hoja .dfis { font-size:12.5px; margin:4px 0 10px; line-height:1.45 }
  .hoja .dfis div { display:grid; grid-template-columns:150px 1fr; gap:8px }
  .hoja .dfis b { color:var(--tm-gris); font-weight:600 }
  @media (max-width:600px) { .hoja .dfis div { grid-template-columns:1fr; gap:0 } }
  .hoja .sec { margin-top:22px }
  .hoja .sec > h2 { background:var(--tm-navy); color:#fff; font-size:13px; font-weight:700; letter-spacing:.03em; text-transform:uppercase; margin:0; padding:9px 10px; border-left:4px solid var(--tm-blue) }
  .hoja .monto { background:var(--tm-light); border-left:4px solid var(--tm-blue); text-align:center; font-size:34px; font-weight:700; color:var(--tm-navy); padding:16px 10px; letter-spacing:-.01em; font-variant-numeric:tabular-nums }
  .hoja .txt { margin:8px 0 2px; font-size:14px }
  .hoja .txt.it { font-style:italic; color:var(--tm-gris); font-size:13px }
  .hoja table { width:100%; border-collapse:collapse; margin-top:6px; font-size:14.5px; background:none; border:0; border-radius:0 }
  .hoja th { background:var(--tm-head); color:var(--tm-gris); font-size:12.5px; font-weight:700; text-transform:none; letter-spacing:0; padding:8px 6px; border-bottom:1px solid var(--tm-blue); text-align:right }
  .hoja td { padding:8px 6px; border-bottom:1px solid #e3e7ec; text-align:right; font-variant-numeric:tabular-nums; vertical-align:middle }
  .hoja th:first-child, .hoja td:first-child { text-align:left }
  .hoja td:not(:first-child) { white-space:nowrap }
  .hoja td.c, .hoja th.c { text-align:center }
  .hoja .sub2 { font-size:12.5px; color:var(--tm-gris) }
  .hoja td.fuerte { font-weight:700 }
  .hoja .estado { display:inline-block; font-weight:700; padding:4px 8px; border-radius:3px }
  .hoja .e-pend { color:#c2600d; background:#fdf0e1 }
  .hoja .e-mut { color:#7a8591; background:#f0f2f4 }
  .hoja .e-ok { color:#1a7e44; background:#e7f5ec }
  .hoja .e-red { color:#b5291e; background:#fbeceb }
  .hoja .verde td:not(:first-child) { color:#1a7e44; font-weight:700 }
  .hoja tr.total td { font-weight:700; border-top:3px solid var(--tm-navy); border-bottom:0; padding-top:10px; padding-bottom:10px }
  .hoja .deuda tr.total td { background:#fbeceb; color:#b5291e }
  .hoja .deuda tr.total td:first-child { color:var(--tm-navy) }
  .hoja .pie-hoja { margin-top:26px; padding-top:10px; border-top:1px solid #d6dde5; text-align:center; font-size:11.5px; color:#7a8591 }
  .hoja .sync { margin:5px 0 0; font-size:11.5px; color:#7a8591; text-align:right }
  .hoja .vacio { text-align:center; color:var(--mut); padding:40px 10px }
  .extras { max-width:880px; margin:14px auto 0; display:flex; flex-wrap:wrap; gap:8px }
  @media (max-width:640px) {
    .hoja { padding:20px 14px; border-radius:0; margin:0 -14px }
    .hoja .enc img { height:34px } .hoja .monto { font-size:28px }
    .hoja table { font-size:13px } .hoja .sec { overflow-x:auto }
    .hoja .estado { white-space:normal; font-size:12px; padding:3px 6px } .hoja td.c { white-space:normal }
    .hoja th, .hoja td { padding:7px 4px }
  }
  @media print {
    .kpis-mono, .evo-mini { display:none }
    .iva-anual { break-inside:avoid } .iva-anual .evo-sub { font-size:10px }
    @page { size:A4; margin:9mm 11mm }
    body { background:#fff !important }
    .top, .barra-res, .extras, footer, .pie-sitio, .no-print { display:none !important }
    body > *:not(main) { display:none !important }
    main { padding:0 !important; max-width:none !important }
    .hoja { border:0; box-shadow:none; padding:0; max-width:none }
    .hoja * { -webkit-print-color-adjust:exact; print-color-adjust:exact }
    .hoja tr, .hoja .monto { break-inside:avoid }
    .hoja { font-size:12px }
    .hoja .enc { padding-bottom:10px } .hoja .enc img { height:38px }
    .hoja h1 { font-size:20px; margin-top:8px } .hoja .cuitr { font-size:12px }
    .hoja .sec { margin-top:10px; break-inside:avoid } .hoja .sec > h2 { font-size:11px; padding:6px 8px }
    .hoja .monto { font-size:25px; padding:6px }
    .hoja table { font-size:11.5px; margin-top:3px } .hoja th { font-size:10.5px; padding:4px 5px } .hoja td { padding:3.5px 5px }
    .hoja .sub2 { font-size:10px } .hoja .txt { font-size:11.5px; margin:5px 0 1px } .hoja .txt.it { font-size:11px }
    .hoja .sync { font-size:9px; margin-top:2px }
    .hoja .estado { padding:2px 6px } .hoja .pie-hoja { margin-top:8px; padding-top:6px; font-size:9px; break-inside:avoid }
  }
</style>

<div class="barra-res">
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
    <?php if (!$esCli): ?><a href="cliente.php?id=<?= $id ?>" style="display:inline-flex;align-items:center;gap:4px;text-decoration:none;font-weight:500"><?= icono('flecha', 16) ?>Volver a la ficha</a>
    <?php elseif (count($visibles) > 1): ?><a href="panel.php" style="display:inline-flex;align-items:center;gap:4px;text-decoration:none;font-weight:500"><?= icono('flecha', 16) ?>Mis cuentas</a><?php endif ?>
    <?php if (count($periodos) > 1): ?>
      <form method="get"><input type="hidden" name="id" value="<?= $id ?>">
        <select name="p" onchange="this.form.submit()" aria-label="Mes del resumen">
          <?php foreach ($periodos as $p): ?><option value="<?= h($p) ?>"<?= ($r['periodo'] ?? '') === $p ? ' selected' : '' ?>>Cierre de <?= h(TM\Resumen::mesCierre($p)) ?> · liquidación de <?= h(mb_strtolower(Planilla::etiquetaPeriodo($p))) ?></option><?php endforeach ?>
        </select></form>
    <?php endif ?>
  </div>
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
    <?php if (!$esCli): ?><a class="btn btn-sec" href="facturacion.php?id=<?= $id ?>&amp;vista=mensual">Evolución de facturación</a><?php endif ?>
    <?php if ($r): ?><a class="btn" href="reporte.php?id=<?= $id ?>&amp;p=<?= h($r['periodo']) ?>"><?= icono('pdf', 16) ?>Descargar PDF</a><?php endif ?>
    <?php if ($r && !$esCli):
      // Compartir por WhatsApp: el PDF directo (Compartir de Windows → WhatsApp de la PC) o un link firmado que vence en 30 días
      $venceL = strtotime('+30 days 23:59:59');
      $linkPdf = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'clientes.tmestudio.com.ar') . '/compartido.php?' . http_build_query(['c' => $id, 'p' => $r['periodo'], 'v' => $venceL, 't' => TM\Crypto::firmar("resumen|$id|{$r['periodo']}|$venceL")]);
      $cliWa = Db::one('SELECT razon_social FROM clientes WHERE id=?', [$id]);
      $txtWa = 'Hola ' . TM\EnvioEvolucion::nombre((string)($cliWa['razon_social'] ?? '')) . ', te compartimos tu resumen impositivo de cierre de ' . mb_strtolower(TM\Resumen::mesCierre($r['periodo'])) . '.';
      $portalWa = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'clientes.tmestudio.com.ar') . '/';
      $msjWa = $txtWa . ' Lo podés ver acá: ' . $linkPdf . ' válido hasta el ' . date('d/m/Y', $venceL) . '. También lo tenés en tu portal: ' . $portalWa;
    ?>
    <details class="wa-menu">
      <summary class="btn btn-sec"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2c-1.5 0-3-.4-4.3-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.3-.4.3-.4.7-1.4.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.7 11.8 11.8 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.1-1.2l-.4-.2z"/></svg>Compartir por WhatsApp</summary>
      <div class="wa-op">
        <button type="button" id="wa-pdf"><b>Enviar el PDF</b><span>Abre «Compartir» de la PC: elegí WhatsApp y el chat o grupo. El PDF va adjunto.</span></button>
        <a href="whatsapp://send?text=<?= h(rawurlencode($msjWa)) ?>"><b>Mandar el link · WhatsApp de la PC</b><span>Abre la app de WhatsApp con el mensaje y el link al PDF (vence el <?= date('d/m', $venceL) ?>).</span></a>
        <a href="https://web.whatsapp.com/send?text=<?= h(rawurlencode($msjWa)) ?>" target="whatsapp"><b>Mandar el link · WhatsApp Web</b><span>Lo mismo, en la pestaña de WhatsApp Web.</span></a>
      </div>
    </details>
    <style>
      .wa-menu { position:relative } .wa-menu summary { list-style:none; cursor:pointer; display:inline-flex; align-items:center; gap:6px } .wa-menu summary::-webkit-details-marker { display:none }
      .wa-menu summary svg { color:#1f9d55 }
      .wa-op { position:absolute; right:0; top:calc(100% + 6px); z-index:30; width:320px; background:#fff; border:1px solid var(--line); border-radius:10px; box-shadow:0 10px 28px rgba(16,24,40,.16); padding:6px }
      .wa-op a, .wa-op button { display:block; width:100%; text-align:left; background:none; border:0; border-radius:7px; padding:9px 10px; color:var(--tx); text-decoration:none; cursor:pointer; height:auto; min-height:0; font:inherit }
      .wa-op a:hover, .wa-op button:hover { background:#f3f7f4 }
      .wa-op b { display:block; font-size:14px } .wa-op span { display:block; font-size:12px; color:var(--mut); font-weight:400; white-space:normal; margin-top:2px }
    </style>
    <script>
    (function () {
      const b = document.getElementById('wa-pdf');
      const pdfUrl = <?= json_encode('reporte.php?id=' . $id . '&p=' . $r['periodo']) ?>, texto = <?= json_encode($txtWa, JSON_UNESCAPED_UNICODE) ?>, msj = <?= json_encode($msjWa, JSON_UNESCAPED_UNICODE) ?>;
      b.addEventListener('click', async () => {
        const viejo = b.querySelector('b').textContent; b.querySelector('b').textContent = 'Preparando el PDF…';
        try {
          const res = await fetch(pdfUrl, {credentials: 'same-origin'});
          const nom = (res.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/);
          const file = new File([await res.blob()], nom ? nom[1] : 'Resumen impositivo.pdf', {type: 'application/pdf'});
          if (navigator.canShare && navigator.canShare({files: [file]})) { await navigator.share({files: [file], text: texto}); }
          else { alert('Este navegador no permite compartir archivos. Se abre WhatsApp con el link al PDF.'); location.href = 'whatsapp://send?text=' + encodeURIComponent(msj); }
        } catch (e) { if (e && e.name !== 'AbortError') alert('No se pudo compartir: ' + e.message); }
        b.querySelector('b').textContent = viejo;
        b.closest('details').open = false;
      });
    })();
    </script>
    <?php endif ?>
  </div>
</div>

<?php if ($monoR): $pct = $monoR['porcentaje']; ?>
<div class="kpis kpis-mono">
  <?php $dM = (float)$sctR['totales']['total'] + $plR; ?>
  <div class="kpi"><div class="l">Deuda con ARCA</div>
    <div class="n"<?= $dM > 0 ? ' style="color:var(--red)"' : '' ?>><?= $sctR['filas'] || $plR ? h(fmt_money($dM)) : '—' ?></div>
    <div class="d"><?= $sctR['fecha'] ? 'Cuentas Tributarias al ' . h(date('d/m/Y', strtotime($sctR['fecha']))) : 'sin datos de Cuentas Tributarias' ?><?= $plR > 0 ? ' · incluye ' . h(fmt_money($plR)) . ' en planes' : '' ?></div></div>
  <div class="kpi"><div class="l">Monotributo · categoría <?= h($monoR['categoria'] ?? '?') ?></div>
    <div class="n"<?= $pct !== null && $pct >= 80 ? ' style="color:' . ($pct >= 100 ? 'var(--red)' : 'var(--amb)') . '"' : '' ?>><?= $pct === null ? '—' : number_format($pct, 1, ',', '.') . ' %' ?></div>
    <div class="d">del tope · facturado <?= h(fmt_money($monoR['facturado'])) ?></div></div>
  <div class="kpi"><div class="l">Facturado últimos 12 meses</div><div class="n"><?= $fact12 ? h(fmt_money($fact12)) : '—' ?></div><div class="d">según Mis Comprobantes</div></div>
</div>
<?php if ($hayEvo): $tv = array_sum(array_column($serie, 'v')); $tc = array_sum(array_column($serie, 'c')); ?>
<div class="evo-mini">
  <div class="evo-cab">
    <div><b>Cómo venís vendiendo y comprando</b><span class="evo-sub">últimos 12 meses · pasá el mouse o tocá cada mes para ver los importes</span></div>
    <div class="evo-ley"><span><i style="background:#2a65a3"></i>Ventas <b><?= h(fmt_money($tv)) ?></b></span><span><i style="background:#e08a2c"></i>Compras <b><?= h(fmt_money($tc)) ?></b></span></div>
  </div>
  <div class="evo-svg"><?= mini_evolucion($serie) ?></div>
  <a href="facturacion.php?id=<?= $id ?>&amp;vista=mensual" class="evo-link">Ver la evolución completa →</a>
</div>
<?php endif ?>
<?php endif ?>
<div class="hoja">
  <div class="enc">
    <img src="img/tm-logo.png" alt="Tablado Marquez · Estudio Contable">
    <div class="tit"><?= h($r['titulo'] ?? ('RESUMEN IMPOSITIVO' . ($periodos ? "\n" . mb_strtoupper(Planilla::etiquetaPeriodo($periodos[0])) : ''))) ?></div>
  </div>
  <h1><?= h($r['nombre'] ?? $c['razon_social']) ?></h1>
  <div class="cuitr"><?= h($r['cuit'] ?? ('CUIT ' . fmt_cuit($c['cuit']))) ?><?= !empty($c['condicion_iva']) ? ' · ' . h($c['condicion_iva']) : '' ?></div>
  <?php if ($dfis = TM\Resumen::datosFiscales($c)): ?>
  <div class="dfis"><?php foreach ($dfis as [$k, $v]): ?><div><b><?= h($k) ?>:</b><span><?= h($v) ?></span></div><?php endforeach ?></div>
  <?php endif ?>

<?php if (!$r): ?>
  <div class="vacio">
    No se pudo armar el resumen.
  </div>
<?php else: foreach ($r['secciones'] as $s):
    $tituloU = mb_strtoupper($s['titulo']);
    $esDeuda = str_contains($tituloU, 'DEUDA');
    $esFavor = str_contains($tituloU, 'A FAVOR');
    $cols = max(array_merge([count($s['head'] ?? []), count($s['total'] ?? [])], array_map('count', $s['filas'])));
    $head = $s['head'] ?? [];
    $colEstado = array_search('Estado', $head, true);
    $centrar = array_keys(array_filter($head, fn($h) => in_array($h, ['Vencimiento', 'Vence', 'Estado', 'Cuotas pagas', 'Variación'], true))); ?>
  <div class="sec<?= $esDeuda ? ' deuda' : '' ?>">
    <h2><?= h($s['titulo']) ?></h2>
    <?php if ($s['monto'] !== null): ?><div class="monto"><?= h(Planilla::aAr($s['monto'])) ?></div><?php endif ?>
    <?php foreach ($s['textos'] as $t): ?><p class="txt<?= $esFavor || str_starts_with($t, 'Cuotas') || str_starts_with($t, 'Se ') ? ' it' : '' ?>"><?= h($t) ?></p><?php endforeach ?>
    <?php if ($s['filas'] || $s['head']): ?>
    <table>
      <?php if ($head): ?><thead><tr><?php for ($i = 0; $i < $cols; $i++): ?><th class="<?= in_array($i, $centrar, true) ? 'c' : '' ?>"><?= h($head[$i] ?? '') ?></th><?php endfor ?></tr></thead><?php endif ?>
      <tbody>
      <?php foreach ($s['filas'] as $f): ?>
        <tr class="<?= $esFavor ? 'verde' : '' ?>"><?php for ($i = 0; $i < $cols; $i++): $v = (string)($f[$i] ?? ''); ?>
          <?php if ($colEstado !== false && $i === $colEstado && $v !== ''): ?><td class="c"><span class="estado <?= estado_cls($v) ?>"><?= h($v) ?></span></td>
          <?php else: ?><td class="<?= in_array($i, $centrar, true) ? 'c' : '' ?><?= ($esDeuda && $i === $cols - 1) || (!$esDeuda && $i === 1 && $colEstado !== false && Planilla::num($v)) ? ' fuerte' : '' ?>"><?= celda($v) ?></td><?php endif ?>
        <?php endfor ?></tr>
      <?php endforeach ?>
      <?php if ($s['total']): ?><tr class="total"><?php for ($i = 0; $i < $cols; $i++): ?><td class="<?= in_array($i, $centrar, true) ? 'c' : '' ?>"><?= h(Planilla::aAr((string)($s['total'][$i] ?? ''))) ?></td><?php endfor ?></tr><?php endif ?>
      </tbody>
    </table>
    <?php endif ?>
    <?php if (!empty($s['nota'])): ?><p class="sync"><?= h($s['nota']) ?></p><?php endif ?>
    <?php if (!empty($s['iva'])): $iv = $s['iva']; ?>
<div class="iva-anual">
  <div class="evo-cab">
    <div><b>Evolución de IVA</b><span class="evo-sub">últimos 12 meses · <?= (int)$iv['presentadas'] ?> DDJJ cargadas, la última de <?= h(Planilla::etiquetaPeriodo($iv['ultimo'])) ?> · pasá el mouse o tocá cada mes</span></div>
    <div class="evo-ley"><span><i style="background:#2a65a3"></i>Débito fiscal <b><?= h(fmt_money($iv['debito'])) ?></b></span><span><i style="background:#e08a2c"></i>Crédito fiscal <b><?= h(fmt_money($iv['credito'])) ?></b></span></div>
  </div>
  <div class="evo-svg"><?= mini_evolucion($iv['serie'], 'Débito fiscal', 'Crédito fiscal') ?></div>
  <div class="iva-res">
    <div><span>IVA pagado o a pagar en el año</span><b><?= h(fmt_money($iv['pagar'])) ?></b></div>
    <div><span>Saldo técnico a favor (última DDJJ)</span><b<?= $iv['favor'] > 0 ? ' style="color:#1a7e44"' : '' ?>><?= $iv['favor'] > 0 ? h(fmt_money($iv['favor'])) : '—' ?></b></div>
    <div><span>Saldo de libre disponibilidad</span><b<?= $iv['libre'] > 0 ? ' style="color:#1a7e44"' : '' ?>><?= $iv['libre'] > 0 ? h(fmt_money($iv['libre'])) : '—' ?></b></div>
  </div>
</div>
    <?php endif ?>
  </div>
<?php endforeach; endif ?>

  <div class="pie-hoja"><?= h($r['pie'] ?? 'Tablado Marquez · Estudio Contable · Montos en pesos. Ante cualquier duda, consultanos.') ?></div>
</div>


<?php layout_bottom();
