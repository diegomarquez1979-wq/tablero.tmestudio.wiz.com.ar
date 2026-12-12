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
// Monotributistas: recuadros de deuda, tope de la categoría y facturación (los mismos de la vista detallada)
$monoR = TM\Comprobantes::controlMonotributo($c);
if ($monoR) {
    $sctR = TM\Sct::ultima($id);
    $fact12 = (float)(Db::one("SELECT COALESCE(SUM(signo*total),0) AS t FROM mc_comprobantes WHERE cliente_id=? AND origen='emitido' AND fecha > DATE_SUB(CURDATE(), INTERVAL 12 MONTH)", [$id])['t'] ?? 0);
}

/** Clase del estado de pago ("Pendiente de pago", "No hay que pagar", "Pagado"…). */
function estado_cls(string $e): string
{
    $u = mb_strtolower($e);
    if ($u === '' || $u === '-') return '';
    if (str_contains($u, 'impago') || str_contains($u, 'vencido')) return 'e-red';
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
  .hoja { max-width:880px; margin:0 auto; background:#fff; border:1px solid var(--line); border-radius:6px; padding:38px 44px 28px; box-shadow:0 2px 10px rgba(16,24,40,.05); color:#1d2733 }
  .hoja .enc { display:flex; justify-content:space-between; align-items:center; gap:16px; padding-bottom:16px; border-bottom:3px solid var(--tm-blue) }
  .hoja .enc img { height:46px; width:auto }
  .hoja .enc .tit { text-align:right; font-weight:700; font-size:12.5px; letter-spacing:.04em; color:var(--tm-gris); line-height:1.45; white-space:pre-line }
  .hoja h1 { font-size:26px; color:var(--tm-navy); margin:22px 0 0; letter-spacing:-.01em }
  .hoja .cuitr { color:var(--tm-gris); font-size:14px; margin-bottom:6px }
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
    .kpis-mono { display:none }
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
          <?php foreach ($periodos as $p): ?><option value="<?= h($p) ?>"<?= ($r['periodo'] ?? '') === $p ? ' selected' : '' ?>><?= h(Planilla::etiquetaPeriodo($p)) ?> · vence en <?= h(Planilla::etiquetaPeriodo((new DateTimeImmutable(substr($p, 0, 4) . '-' . substr($p, 4, 2) . '-01'))->modify('+1 month')->format('Ym'))) ?></option><?php endforeach ?>
        </select></form>
    <?php endif ?>
  </div>
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
    <?php if (!$esCli): ?><a class="btn btn-sec" href="facturacion.php?id=<?= $id ?>&amp;vista=mensual">Evolución de facturación</a><?php endif ?>
    <?php if ($r): ?><a class="btn" href="reporte.php?id=<?= $id ?>&amp;p=<?= h($r['periodo']) ?>"><?= icono('pdf', 16) ?>Descargar PDF</a><?php endif ?>
  </div>
</div>

<?php if ($monoR): $pct = $monoR['porcentaje']; ?>
<div class="kpis kpis-mono">
  <div class="kpi"><div class="l">Deuda Cuentas Tributarias</div>
    <div class="n"<?= $sctR['totales']['total'] > 0 ? ' style="color:var(--red)"' : '' ?>><?= $sctR['filas'] ? h(fmt_money($sctR['totales']['total'])) : '—' ?></div>
    <div class="d"><?= $sctR['fecha'] ? 'al ' . h(date('d/m/Y', strtotime($sctR['fecha']))) : 'sin datos' ?></div></div>
  <div class="kpi"><div class="l">Monotributo · categoría <?= h($monoR['categoria'] ?? '?') ?></div>
    <div class="n"<?= $pct !== null && $pct >= 80 ? ' style="color:' . ($pct >= 100 ? 'var(--red)' : 'var(--amb)') . '"' : '' ?>><?= $pct === null ? '—' : number_format($pct, 1, ',', '.') . ' %' ?></div>
    <div class="d">del tope · facturado <?= h(fmt_money($monoR['facturado'])) ?></div></div>
  <div class="kpi"><div class="l">Facturado últimos 12 meses</div><div class="n"><?= $fact12 ? h(fmt_money($fact12)) : '—' ?></div><div class="d">según Mis Comprobantes</div></div>
</div>
<?php endif ?>
<div class="hoja">
  <div class="enc">
    <img src="img/tm-logo.png" alt="Tablado Marquez · Estudio Contable">
    <div class="tit"><?= h($r['titulo'] ?? ('RESUMEN IMPOSITIVO' . ($periodos ? "\n" . mb_strtoupper(Planilla::etiquetaPeriodo($periodos[0])) : ''))) ?></div>
  </div>
  <h1><?= h($r['nombre'] ?? $c['razon_social']) ?></h1>
  <div class="cuitr"><?= h($r['cuit'] ?? ('CUIT ' . fmt_cuit($c['cuit']))) ?></div>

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
  </div>
<?php endforeach; endif ?>

  <div class="pie-hoja"><?= h($r['pie'] ?? 'Tablado Marquez · Estudio Contable · Montos en pesos. Ante cualquier duda, consultanos.') ?></div>
</div>


<?php layout_bottom();
