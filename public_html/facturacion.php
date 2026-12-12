<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;

$user = Auth::require();
$esCli = Auth::esCliente($user);
TM\Comprobantes::asegurarTablas();
$id = TM\Acceso::clienteVisible($user, (int)($_GET['id'] ?? 0));
$c = Db::one('SELECT * FROM clientes WHERE id=?', [$id]);
if (!$c) { http_response_code(404); exit('Cliente no encontrado.'); }

$vista = ($_GET['vista'] ?? '') === 'semanal' ? 'semanal' : 'mensual';
$mono = str_starts_with((string)($c['condicion_iva'] ?? ''), 'Monotributo');
// Responsables inscriptos: por defecto se compara el IVA; monotributo no discrimina IVA, se compara el total
$medida = $mono ? 'total' : (in_array($_GET['medida'] ?? '', ['iva', 'neto', 'total'], true) ? $_GET['medida'] : 'iva');
$nomMedida = ['iva' => 'IVA', 'neto' => 'Neto', 'total' => 'Total'][$medida];
$MESES = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
$MESES_L = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$fmt = fn(float $v) => '$ ' . number_format($v, 2, ',', '.');
$corto = function (float $v): string {
    $a = abs($v);
    if ($a >= 1e6) return '$ ' . rtrim(rtrim(number_format($v / 1e6, 1, ',', '.'), '0'), ',') . ' M';
    if ($a >= 1e3) return '$ ' . number_format($v / 1e3, 0, ',', '.') . ' mil';
    return '$ ' . number_format($v, 0, ',', '.');
};
$ultCarga = Db::one('SELECT MAX(fecha) AS f, MAX(importado) AS i FROM mc_comprobantes WHERE cliente_id=?', [$id]);

/**
 * Barras agrupadas en SVG (dos series, un solo eje). $cats: [['etiqueta'=>, 'tip'=>]], $series: [['nombre','color','valores'=>[]]]
 */
function grafico_barras(array $cats, array $series, callable $corto, callable $fmt): string
{
    $W = 760; $H = 300; $ml = 64; $mr = 12; $mt = 14; $mb = 34;
    $todos = array_merge(...array_map(fn($s) => $s['valores'], $series));
    $max = max(0.0, ...$todos); $min = min(0.0, ...$todos);
    if ($max == $min) $max = 1;
    // escala "linda"
    $rango = $max - $min; $paso0 = $rango / 4; $mag = 10 ** floor(log10($paso0));
    $paso = $mag * (($paso0 / $mag) <= 1 ? 1 : (($paso0 / $mag) <= 2 ? 2 : (($paso0 / $mag) <= 2.5 ? 2.5 : (($paso0 / $mag) <= 5 ? 5 : 10))));
    $top = ceil($max / $paso) * $paso; $bot = floor($min / $paso) * $paso;
    $y = fn(float $v) => $mt + ($top - $v) / ($top - $bot) * ($H - $mt - $mb);
    $n = count($cats); $ancho = ($W - $ml - $mr) / max(1, $n);
    $ns = count($series); $gap = 2;
    $bw = min(26, ($ancho * 0.7 - $gap * ($ns - 1)) / $ns);
    $o = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" role="img" class="graf" preserveAspectRatio="xMidYMid meet">';
    for ($v = $bot; $v <= $top + $paso / 2; $v += $paso) {
        $yy = round($y($v), 1);
        $o .= '<line x1="' . $ml . '" x2="' . ($W - $mr) . '" y1="' . $yy . '" y2="' . $yy . '" stroke="' . (abs($v) < 1e-9 ? '#b8c1cc' : '#edf0f3') . '" stroke-width="1"/>';
        $o .= '<text x="' . ($ml - 8) . '" y="' . ($yy + 4) . '" text-anchor="end" class="eje">' . h($corto($v)) . '</text>';
    }
    $y0 = $y(0);
    foreach ($cats as $i => $cat) {
        $cx = $ml + $ancho * ($i + 0.5);
        $x = $cx - ($bw * $ns + $gap * ($ns - 1)) / 2;
        foreach ($series as $s) {
            $v = (float)($s['valores'][$i] ?? 0);
            if (abs($v) >= 0.005) {
                $yv = $y($v); $h = abs($yv - $y0); $r = min(4, $h, $bw / 2);
                $x1 = round($x, 1); $x2 = round($x + $bw, 1);
                if ($v >= 0) { $a = round($yv, 1); $b = round($y0, 1);
                    $d = "M$x1 $b V" . ($a + $r) . " Q$x1 $a " . ($x1 + $r) . " $a H" . ($x2 - $r) . " Q$x2 $a $x2 " . ($a + $r) . " V$b Z";
                } else { $a = round($y0, 1); $b = round($yv, 1);
                    $d = "M$x1 $a V" . ($b - $r) . " Q$x1 $b " . ($x1 + $r) . " $b H" . ($x2 - $r) . " Q$x2 $b $x2 " . ($b - $r) . " V$a Z";
                }
                $o .= '<path d="' . $d . '" fill="' . $s['color'] . '"/>';
            }
            $x += $bw + $gap;
        }
        $o .= '<text x="' . round($cx, 1) . '" y="' . ($H - 12) . '" text-anchor="middle" class="eje">' . h($cat['etiqueta']) . '</text>';
        // zona de hover (más grande que la barra)
        $tip = '<b>' . h($cat['tip']) . '</b>';
        foreach ($series as $s) $tip .= '<div><i style="background:' . $s['color'] . '"></i>' . h($s['nombre']) . ': <b>' . h($fmt((float)($s['valores'][$i] ?? 0))) . '</b></div>';
        if ($ns === 2) $tip .= '<div class="dif">Diferencia: <b>' . h($fmt((float)($series[0]['valores'][$i] ?? 0) - (float)($series[1]['valores'][$i] ?? 0))) . '</b></div>';
        $o .= '<rect class="hit" x="' . round($ml + $ancho * $i, 1) . '" y="' . $mt . '" width="' . round($ancho, 1) . '" height="' . ($H - $mt - $mb) . '" data-tip="' . h($tip) . '"/>';
    }
    return $o . '</svg>';
}

$cats = []; $ventas = []; $compras = []; $filas = [];
$col = ['iva' => 'signo*iva', 'neto' => 'signo*neto_gravado', 'total' => 'signo*total'][$medida];

if ($vista === 'mensual') {
    $rows = Db::all("SELECT DATE_FORMAT(fecha,'%Y-%m') AS mes, origen, COUNT(*) AS n, SUM($col) AS v
        FROM mc_comprobantes WHERE cliente_id=? AND fecha >= DATE_SUB(DATE_FORMAT(CURDATE(),'%Y-%m-01'), INTERVAL 11 MONTH)
        GROUP BY mes, origen", [$id]);
    $m = [];
    foreach ($rows as $r) $m[$r['mes']][$r['origen']] = $r;
    $ini = new DateTimeImmutable('first day of this month');
    for ($k = 11; $k >= 0; $k--) {
        $d = $ini->modify("-$k month"); $key = $d->format('Y-m');
        $ve = (float)($m[$key]['emitido']['v'] ?? 0); $co = (float)($m[$key]['recibido']['v'] ?? 0);
        $cats[] = ['etiqueta' => $MESES[(int)$d->format('n')] . ($d->format('n') === '1' || $k === 11 ? ' ' . $d->format('y') : ''), 'tip' => ucfirst($MESES_L[(int)$d->format('n')]) . ' ' . $d->format('Y')];
        $ventas[] = $ve; $compras[] = $co;
        $filas[] = ['etq' => ucfirst($MESES_L[(int)$d->format('n')]) . ' ' . $d->format('Y'), 've' => $ve, 'co' => $co,
            'nv' => (int)($m[$key]['emitido']['n'] ?? 0), 'nc' => (int)($m[$key]['recibido']['n'] ?? 0)];
    }
    $titulo = $mono ? 'Ventas vs. compras por mes · últimos 12 meses' : "$nomMedida ventas vs. $nomMedida compras por mes · últimos 12 meses";
} else {
    $mesSel = preg_match('/^\d{4}-\d{2}$/', $_GET['mes'] ?? '') ? $_GET['mes'] : date('Y-m');
    $d1 = new DateTimeImmutable($mesSel . '-01'); $dN = $d1->modify('last day of this month');
    $rows = Db::all("SELECT fecha, origen, COUNT(*) AS n, SUM($col) AS v FROM mc_comprobantes
        WHERE cliente_id=? AND fecha BETWEEN ? AND ? GROUP BY fecha, origen", [$id, $d1->format('Y-m-d'), $dN->format('Y-m-d')]);
    // semanas de lunes a domingo, recortadas al mes
    $semanas = []; $d = $d1;
    while ($d <= $dN) {
        $fin = $d->modify('sunday this week'); if ($fin > $dN) $fin = $dN;
        $semanas[] = [$d, $fin]; $d = $fin->modify('+1 day');
    }
    $acV = $acC = 0.0;
    foreach ($semanas as $i => [$a, $b]) {
        $ve = $co = 0.0; $nv = $nc = 0;
        foreach ($rows as $r) {
            if ($r['fecha'] < $a->format('Y-m-d') || $r['fecha'] > $b->format('Y-m-d')) continue;
            if ($r['origen'] === 'emitido') { $ve += (float)$r['v']; $nv += (int)$r['n']; } else { $co += (float)$r['v']; $nc += (int)$r['n']; }
        }
        $acV += $ve; $acC += $co;
        $rango = $a->format('j') . ($a != $b ? '–' . $b->format('j') : '');
        $cats[] = ['etiqueta' => $rango . ' ' . $MESES[(int)$a->format('n')], 'tip' => 'Semana ' . ($i + 1) . ' · ' . $rango . ' de ' . $MESES_L[(int)$a->format('n')]];
        $ventas[] = $ve; $compras[] = $co;
        $filas[] = ['etq' => 'Semana ' . ($i + 1) . ' (' . $rango . ')', 've' => $ve, 'co' => $co, 'nv' => $nv, 'nc' => $nc, 'av' => $acV, 'ac' => $acC,
            'futura' => $a->format('Y-m-d') > date('Y-m-d')];
    }
    $prev = $d1->modify('-1 month')->format('Y-m'); $next = $d1->modify('+1 month')->format('Y-m');
    $titulo = ($mono ? 'Ventas vs. compras' : "$nomMedida ventas vs. $nomMedida compras") . ' por semana · ' . $MESES_L[(int)$d1->format('n')] . ' ' . $d1->format('Y');
}

$totV = array_sum($ventas); $totC = array_sum($compras);
$hayDatos = $totV != 0.0 || $totC != 0.0;
$AZUL = '#257de0'; $NARANJA = '#f47230';
$nomV = $mono ? 'Ventas' : ($medida === 'iva' ? 'IVA ventas (débito)' : "$nomMedida ventas");
$nomC = $mono ? 'Compras' : ($medida === 'iva' ? 'IVA compras (crédito)' : "$nomMedida compras");
$q = fn(array $extra) => 'facturacion.php?' . h(http_build_query(array_merge(['id' => $id, 'vista' => $vista, 'medida' => $mono ? null : $medida, 'mes' => $_GET['mes'] ?? null], $extra)));

layout_top('Evolución de facturación', $user); ?>
<style>
  .graf { width:100%; height:auto; display:block }
  .graf .eje { font-size:11px; fill:#5b6673 }
  .graf .hit { fill:transparent; cursor:default }
  .graf .hit:hover { fill:rgba(31,95,139,.05) }
  .tip { position:fixed; pointer-events:none; background:#fff; border:1px solid var(--line); border-radius:8px; padding:8px 10px; font-size:13px; box-shadow:0 4px 14px rgba(16,24,40,.12); display:none; z-index:50; min-width:200px }
  .tip i, .leyenda i { display:inline-block; width:10px; height:10px; border-radius:3px; margin-right:6px; vertical-align:-1px }
  .tip .dif { border-top:1px solid var(--line2); margin-top:4px; padding-top:4px; color:var(--mut) }
  .leyenda { display:flex; gap:18px; font-size:13px; color:var(--mut); margin:2px 0 8px }
  .pest { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:14px }
  .pest a { padding:7px 14px; border-radius:8px; border:1px solid var(--line); background:#fff; text-decoration:none; color:var(--mut); font-weight:500 }
  .pest a.on { background:var(--acc-l); color:var(--acc); border-color:#c9d9e8; font-weight:600 }
  .futura td { color:var(--mut2) }
</style>
<?php if (!$esCli): ?><a href="cliente.php?id=<?= $id ?>#facturacion" style="display:inline-flex;align-items:center;gap:4px;text-decoration:none;font-weight:500;margin-bottom:12px"><?= icono('flecha', 16) ?>Volver a <?= h($c['razon_social']) ?></a><?php endif ?>
<div class="cab"><div>
  <h1>Evolución de facturación</h1>
  <p class="sub"><?= h($c['razon_social']) ?> · <span class="cuit"><?= h(fmt_cuit($c['cuit'])) ?></span> · <?= h($c['condicion_iva'] ?: 'Condición IVA sin cargar') ?></p>
</div></div>

<div class="pest">
  <a class="<?= $vista === 'mensual' ? 'on' : '' ?>" href="<?= $q(['vista' => 'mensual', 'mes' => null]) ?>">Evolución mensual</a>
  <a class="<?= $vista === 'semanal' ? 'on' : '' ?>" href="<?= $q(['vista' => 'semanal']) ?>">Evolución semanal</a>
  <?php if (!$mono): ?><span style="flex:1"></span>
    <?php foreach (['iva' => 'IVA', 'neto' => 'Neto', 'total' => 'Total'] as $k => $l): ?><a class="<?= $medida === $k ? 'on' : '' ?>" href="<?= $q(['medida' => $k]) ?>"><?= $l ?></a><?php endforeach ?>
  <?php endif ?>
</div>

<div class="kpis">
  <div class="kpi"><div class="l"><?= h($nomV) ?></div><div class="n"><?= h($fmt($totV)) ?></div><div class="d"><?= $vista === 'mensual' ? 'Últimos 12 meses' : 'En el mes, a la fecha' ?></div></div>
  <div class="kpi"><div class="l"><?= h($nomC) ?></div><div class="n"><?= h($fmt($totC)) ?></div><div class="d"><?= $vista === 'mensual' ? 'Últimos 12 meses' : 'En el mes, a la fecha' ?></div></div>
  <div class="kpi"><div class="l"><?= !$mono && $medida === 'iva' ? 'Saldo técnico estimado' : 'Diferencia' ?></div><div class="n"><?= h($fmt($totV - $totC)) ?></div>
    <div class="d"><?php if (!$mono && $medida === 'iva'): ?><?= $totV - $totC >= 0 ? 'A pagar (sin retenciones ni saldos a favor)' : 'A favor del contribuyente' ?><?php else: ?><?= $totC != 0.0 ? 'Ventas = ' . number_format($totV / $totC * 100, 0, ',', '.') . ' % de las compras' : '—' ?><?php endif ?></div></div>
</div>

<div class="card" style="margin-bottom:18px">
  <div style="display:flex;justify-content:space-between;align-items:baseline;gap:10px;flex-wrap:wrap">
    <b><?= h($titulo) ?></b>
    <?php if ($vista === 'semanal'): ?>
      <span><a href="<?= $q(['mes' => $prev]) ?>">‹ Mes anterior</a><?php if ($next <= date('Y-m')): ?> · <a href="<?= $q(['mes' => $next]) ?>">Mes siguiente ›</a><?php endif ?></span>
    <?php endif ?>
  </div>
  <div class="leyenda"><span><i style="background:<?= $AZUL ?>"></i><?= h($nomV) ?></span><span><i style="background:<?= $NARANJA ?>"></i><?= h($nomC) ?></span></div>
  <?php if ($hayDatos): ?>
    <?= grafico_barras($cats, [['nombre' => $nomV, 'color' => $AZUL, 'valores' => $ventas], ['nombre' => $nomC, 'color' => $NARANJA, 'valores' => $compras]], $corto, $fmt) ?>
  <?php else: ?>
    <p style="color:var(--mut);padding:30px 0;text-align:center">No hay comprobantes cargados para este período.<?php if (!$esCli): ?> <a href="importar.php?cliente=<?= $id ?>">Importar</a><?php endif ?></p>
  <?php endif ?>
  <p class="nota" style="margin-bottom:0">Comprobantes cargados<?= $ultCarga['f'] ? ' hasta el ' . h(date('d/m/Y', strtotime($ultCarga['f']))) : '' ?>. Las notas de crédito restan.<?= !$mono && $medida === 'iva' ? ' El saldo es una estimación sobre los comprobantes: la DDJJ de IVA es la que vale.' : '' ?></p>
</div>

<table>
  <thead><tr><th><?= $vista === 'mensual' ? 'Mes' : 'Semana' ?></th><th class="num"><?= h($nomV) ?></th><th class="num"><?= h($nomC) ?></th><th class="num">Diferencia $</th><th class="num">Diferencia %</th>
    <?php if ($vista === 'semanal'): ?><th class="num">Acum. ventas</th><th class="num">Acum. compras</th><?php endif ?><th class="num">Cbtes. V / C</th></tr></thead>
  <tbody>
  <?php foreach ($filas as $f): $dif = $f['ve'] - $f['co']; ?>
    <tr class="<?= !empty($f['futura']) ? 'futura' : '' ?>"><td><?= h($f['etq']) ?></td><td class="num"><?= h($fmt($f['ve'])) ?></td><td class="num"><?= h($fmt($f['co'])) ?></td>
      <td class="num"><?= h($fmt($dif)) ?></td><td class="num"><?= $f['co'] != 0.0 ? h(number_format($dif / $f['co'] * 100, 1, ',', '.')) . ' %' : '—' ?></td>
      <?php if ($vista === 'semanal'): ?><td class="num"><?= h($fmt($f['av'])) ?></td><td class="num"><?= h($fmt($f['ac'])) ?></td><?php endif ?>
      <td class="num"><?= $f['nv'] ?> / <?= $f['nc'] ?></td></tr>
  <?php endforeach ?>
  <tr style="font-weight:600"><td>Total</td><td class="num"><?= h($fmt($totV)) ?></td><td class="num"><?= h($fmt($totC)) ?></td><td class="num"><?= h($fmt($totV - $totC)) ?></td>
    <td class="num"><?= $totC != 0.0 ? h(number_format(($totV - $totC) / $totC * 100, 1, ',', '.')) . ' %' : '—' ?></td><?php if ($vista === 'semanal'): ?><td></td><td></td><?php endif ?>
    <td class="num"><?= array_sum(array_column($filas, 'nv')) ?> / <?= array_sum(array_column($filas, 'nc')) ?></td></tr>
  </tbody>
</table>

<div class="tip" id="tip"></div>
<script>
(function () {
  var tip = document.getElementById('tip');
  document.querySelectorAll('.graf .hit').forEach(function (r) {
    r.addEventListener('mousemove', function (e) {
      tip.innerHTML = r.getAttribute('data-tip'); tip.style.display = 'block';
      var x = e.clientX + 14, y = e.clientY + 14;
      if (x + tip.offsetWidth > innerWidth - 8) x = e.clientX - tip.offsetWidth - 14;
      if (y + tip.offsetHeight > innerHeight - 8) y = e.clientY - tip.offsetHeight - 14;
      tip.style.left = x + 'px'; tip.style.top = y + 'px';
    });
    r.addEventListener('mouseleave', function () { tip.style.display = 'none'; });
    r.addEventListener('click', function (e) { r.dispatchEvent(new MouseEvent('mousemove', e)); });
  });
})();
</script>
<?php layout_bottom();
