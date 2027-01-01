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

$P = TM\EvolucionFacturacion::parametros($c, $_GET);
$vista = $P['vista']; $mono = $P['mono']; $medida = $P['medida']; $serie = $P['serie'];
$verV = $serie !== 'compras'; $verC = $serie !== 'ventas';
$D = TM\EvolucionFacturacion::datos($id, $P);
// Compartir por email: el PDF con los filtros de la pantalla, a los mails del cliente
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'evo_mail' && !$esCli) {
    Auth::checkCsrf();
    $volver = 'facturacion.php?' . http_build_query($_GET);
    try {
        if (!TM\Acceso::puedeEditar($user)) throw new RuntimeException('Sin permiso.');
        $mails = TM\Acceso::emailsReporte($id);
        if (!$mails) throw new RuntimeException('El cliente no tiene email cargado.');
        $out = TM\EvolucionFacturacion::pdf($c, $P, $D);
        TM\Correo::html(implode(', ', $mails), 'Evolución de facturación · ' . $D['periodo'] . ' - ' . $c['razon_social'], [
            'titulo' => 'Evolución de tu facturación',
            'saludo' => 'Hola ' . TM\EnvioEvolucion::nombre((string)$c['razon_social']) . ',',
            'parrafos' => ['Te compartimos la evolución de tu facturación ' . $D['periodo'] . '. Va adjunta en PDF.'],
            'boton' => ['Ver en el portal', 'https://' . (($_SERVER['HTTP_HOST'] ?? '') ?: 'clientes.tmestudio.com.ar') . '/login.php'],
        ], [[$out['nombre'], 'application/pdf', $out['pdf']]]);
        Db::log('evolucion', $id, true, 'Evolución de facturación (' . $D['periodo'] . ') enviada a ' . implode(', ', $mails) . ' por ' . $user['nombre']);
        $_SESSION['flash_msg'] = 'Evolución de facturación enviada a ' . implode(', ', $mails) . '.';
    } catch (Throwable $e) { $_SESSION['flash_err'] = 'No se pudo enviar: ' . $e->getMessage(); }
    header('Location: ' . $volver); exit;
}
if (!empty($_GET['pdf'])) {
    $out = TM\EvolucionFacturacion::pdf($c, $P, $D);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $out['nombre'] . '"');
    echo $out['pdf'];
    exit;
}
$MESES = TM\EvolucionFacturacion::MESES;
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
    $todos = array_merge([0.0], ...array_map(fn($s) => $s['valores'], $series));
    $max = max(0.0, ...$todos); $min = min(0.0, ...$todos);
    if ($max == $min) $max = 1;
    // escala "linda"
    $rango = $max - $min; $paso0 = $rango / 4; $mag = 10 ** floor(log10($paso0));
    $paso = $mag * (($paso0 / $mag) <= 1 ? 1 : (($paso0 / $mag) <= 2 ? 2 : (($paso0 / $mag) <= 2.5 ? 2.5 : (($paso0 / $mag) <= 5 ? 5 : 10))));
    $top = ceil($max / $paso) * $paso; $bot = floor($min / $paso) * $paso;
    $y = fn(float $v) => $mt + ($top - $v) / ($top - $bot) * ($H - $mt - $mb);
    $n = count($cats); $ancho = ($W - $ml - $mr) / max(1, $n);
    $ns = count($series); $gap = 2;
    $largo = max(array_map(fn($c) => mb_strlen((string)$c['etiqueta']), $cats) ?: [1]);
    $cada = max(1, (int)ceil(($largo * 6.4 + 10) / max(1, $ancho)));   // etiquetas del eje: que no se pisen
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
                $o .= '<path d="' . $d . '" fill="' . (isset($s['iva']) ? $s['colorIva'] : $s['color']) . '"/>';
                // Total apilado: el neto (sin IVA) abajo, en el color fuerte; el IVA queda arriba en el color claro
                $iva = (float)($s['iva'][$i] ?? 0);
                if (isset($s['iva'])) {
                    if ($v > 0 && $iva > 0 && $iva < $v) { $yn = round($y($v - $iva), 1); $o .= '<rect x="' . $x1 . '" y="' . $yn . '" width="' . round($bw, 1) . '" height="' . round($y0 - $yn, 1) . '" fill="' . $s['color'] . '"/>'; }
                    elseif (!($v > 0 && $iva > 0)) $o .= '<path d="' . $d . '" fill="' . $s['color'] . '"/>';
                }
            }
            $x += $bw + $gap;
        }
        if ($i % $cada === 0) $o .= '<text x="' . round($cx, 1) . '" y="' . ($H - 12) . '" text-anchor="middle" class="eje">' . h($cat['etiqueta']) . '</text>';
        // zona de hover (más grande que la barra)
        $tip = '<b>' . h($cat['tip']) . '</b>';
        foreach ($series as $s) {
            $tip .= '<div><i style="background:' . $s['color'] . '"></i>' . h($s['nombre']) . ': <b>' . h($fmt((float)($s['valores'][$i] ?? 0))) . '</b></div>';
            if (isset($s['iva'])) $tip .= '<div style="padding-left:16px;color:var(--mut)">Neto ' . h($fmt((float)($s['valores'][$i] ?? 0) - (float)($s['iva'][$i] ?? 0))) . ' · IVA ' . h($fmt((float)($s['iva'][$i] ?? 0))) . '</div>';
        }
        if ($ns === 2) $tip .= '<div class="dif">Diferencia: <b>' . h($fmt((float)($series[0]['valores'][$i] ?? 0) - (float)($series[1]['valores'][$i] ?? 0))) . '</b></div>';
        $o .= '<rect class="hit" x="' . round($ml + $ancho * $i, 1) . '" y="' . $mt . '" width="' . round($ancho, 1) . '" height="' . ($H - $mt - $mb) . '" data-tip="' . h($tip) . '"/>';
    }
    return $o . '</svg>';
}

$cats = []; $ventas = []; $compras = []; $filas = [];
foreach ($D['baldes'] as $bk) {
    $cats[] = ['etiqueta' => $bk['etq'], 'tip' => $bk['tip']];
    $ventas[] = $bk['ve']; $compras[] = $bk['co'];
    $filas[] = ['etq' => $bk['fila'], 've' => $bk['ve'], 'co' => $bk['co'], 'nv' => $bk['nv'], 'nc' => $bk['nc'], 'av' => $bk['av'], 'ac' => $bk['ac'], 'futura' => $bk['futura']];
}
$titulo = $D['titulo'];
$agrupar = $D['agrupar'];
if ($vista === 'semanal') {
    $d1 = new DateTimeImmutable($P['mes'] . '-01');
    $prev = $d1->modify('-1 month')->format('Y-m'); $next = $d1->modify('+1 month')->format('Y-m');
}
$totV = $D['totV']; $totC = $D['totC'];
$hayDatos = ($verV && $totV != 0.0) || ($verC && $totC != 0.0) || array_sum(array_column($filas, 'nv')) + array_sum(array_column($filas, 'nc')) > 0;
$AZUL = '#257de0'; $NARANJA = '#f47230';
$nomV = $D['nomV']; $nomC = $D['nomC'];
$base = ['id' => $id, 'vista' => $vista, 'medida' => $mono ? null : $medida, 'serie' => $serie === 'ambas' ? null : $serie,
    'mes' => $vista === 'semanal' ? $P['mes'] : null,
    'desde' => $vista === 'rango' ? $P['desde'] : null, 'hasta' => $vista === 'rango' ? $P['hasta'] : null, 'agrupar' => $vista === 'rango' && $P['agrupar'] !== 'auto' ? $P['agrupar'] : null];
$q = fn(array $extra) => 'facturacion.php?' . h(http_build_query(array_filter(array_merge($base, $extra), fn($v) => $v !== null)));
$series = [];
$apilar = $D['apilar'];
$ivaV = array_column($D['baldes'], 'vi'); $ivaC = array_column($D['baldes'], 'ci');
if ($verV) $series[] = ['nombre' => $nomV, 'color' => $AZUL, 'valores' => $ventas] + ($apilar ? ['iva' => $ivaV, 'colorIva' => '#9cc5f3'] : []);
if ($verC) $series[] = ['nombre' => $nomC, 'color' => $NARANJA, 'valores' => $compras] + ($apilar ? ['iva' => $ivaC, 'colorIva' => '#f9bd98'] : []);
$acum = $vista !== 'mensual';
$etqKpi = $vista === 'mensual' ? 'Últimos 12 meses' : ($vista === 'semanal' ? 'En el mes, a la fecha' : 'En el rango elegido');

layout_top('Evolución de facturación', $user); ?>
<?php if ($fm = $_SESSION['flash_msg'] ?? ''): unset($_SESSION['flash_msg']); ?><div class="aviso ok"><?= h($fm) ?></div><?php endif ?>
<?php if ($fe = $_SESSION['flash_err'] ?? ''): unset($_SESSION['flash_err']); ?><div class="aviso error"><?= h($fe) ?></div><?php endif ?>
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
  .pest .wa-menu summary, .pest .btn-pest { padding:7px 14px; border-radius:8px; border:1px solid var(--line); background:#fff; color:var(--mut); font-weight:500; display:inline-flex; gap:6px; align-items:center; cursor:pointer; height:auto; min-height:0; font:inherit; font-weight:500 }
  .pest .wa-op a { border:0; padding:9px 10px; color:var(--tx) }
  .futura td { color:var(--mut2) }
</style>
<?php if (!$esCli): ?><a href="cliente.php?id=<?= $id ?>#facturacion" style="display:inline-flex;align-items:center;gap:4px;text-decoration:none;font-weight:500;margin-bottom:12px"><?= icono('flecha', 16) ?>Volver a <?= h($c['razon_social']) ?></a><?php endif ?>
<div class="cab"><div>
  <h1>Evolución de facturación</h1>
  <p class="sub"><?= h($c['razon_social']) ?> · <span class="cuit"><?= h(fmt_cuit($c['cuit'])) ?></span> · <?= h($c['condicion_iva'] ?: 'Condición IVA sin cargar') ?></p>
</div></div>

<div class="pest">
  <a class="<?= $vista === 'mensual' ? 'on' : '' ?>" href="<?= $q(['vista' => 'mensual', 'mes' => null, 'desde' => null, 'hasta' => null, 'agrupar' => null]) ?>">Por mes</a>
  <a class="<?= $vista === 'semanal' ? 'on' : '' ?>" href="<?= $q(['vista' => 'semanal', 'desde' => null, 'hasta' => null, 'agrupar' => null]) ?>">Por semana</a>
  <a class="<?= $vista === 'rango' ? 'on' : '' ?>" href="<?= $q(['vista' => 'rango', 'mes' => null]) ?>">Rango de fechas</a>
  <?php if (!$mono): ?><span style="flex:1"></span>
    <?php foreach (['iva' => 'IVA', 'neto' => 'Neto', 'total' => 'Total'] as $k => $l): ?><a class="<?= $medida === $k ? 'on' : '' ?>" href="<?= $q(['medida' => $k]) ?>"><?= $l ?></a><?php endforeach ?>
  <?php endif ?>
</div>

<div class="pest" style="align-items:center">
  <?php foreach (['ambas' => 'Ventas y compras', 'ventas' => 'Ventas', 'compras' => 'Compras'] as $k => $l): ?><a class="<?= $serie === $k ? 'on' : '' ?>" href="<?= $q(['serie' => $k === 'ambas' ? null : $k]) ?>"><?= $l ?></a><?php endforeach ?>
  <span style="flex:1"></span>
  <a href="<?= $q(['pdf' => 1]) ?>" target="_blank" style="display:inline-flex;gap:6px;align-items:center"><?= icono('pdf', 15) ?>Exportar PDF</a>
  <?php if (!$esCli): $waE = TM\Compartir::evolucion($id, $P, $D['periodo']); $mailsE = TM\Acceso::emailsReporte($id); echo TM\Compartir::CSS;
    try { $waS = TM\Compartir::semanal($c, new DateTimeImmutable('today')); } catch (Throwable $e) { $waS = null; } ?>
  <details class="wa-menu">
    <summary><?= TM\Compartir::ICONO ?>Compartir por WhatsApp</summary>
    <div class="wa-op" style="width:340px">
      <?php if ($waS): ?>
      <div style="padding:6px 10px 2px;font-size:11px;font-weight:700;color:var(--mut);text-transform:uppercase">Resumen de la última semana (igual que el mail)</div>
      <a href="<?= h(TM\Compartir::urlApp($waS['mensaje'])) ?>"><b>WhatsApp de la PC (app)</b><span>Las cifras de la semana y del mes en el mensaje, y el link al detalle con los gráficos.</span></a>
      <a href="<?= h(TM\Compartir::urlWeb($waS['mensaje'])) ?>" target="whatsapp"><b>WhatsApp Web</b><span>Lo mismo, en WhatsApp Web.</span></a>
      <div style="padding:8px 10px 2px;font-size:11px;font-weight:700;color:var(--mut);text-transform:uppercase;border-top:1px solid var(--line);margin-top:4px">PDF de lo que estás viendo</div>
      <?php endif ?>
      <a href="<?= h(TM\Compartir::urlApp($waE['mensaje'])) ?>"><b>WhatsApp de la PC (app)</b><span>Link al PDF de esta pantalla (vence el <?= date('d/m', $waE['vence']) ?>).</span></a>
      <a href="<?= h(TM\Compartir::urlWeb($waE['mensaje'])) ?>" target="whatsapp"><b>WhatsApp Web</b><span>Lo mismo, en WhatsApp Web.</span></a>
    </div>
  </details>
  <form method="post" action="<?= $q([]) ?>" style="display:inline" onsubmit="return confirm(<?= h(json_encode($mailsE ? '¿Mandar el PDF de la evolución (' . $D['periodo'] . ') a ' . implode(', ', $mailsE) . '?' : 'El cliente no tiene email cargado.', JSON_UNESCAPED_UNICODE)) ?>)<?= $mailsE ? '' : ' && false' ?>">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="accion" value="evo_mail">
    <button type="submit" class="btn-pest"><?= icono('mail', 15) ?>Compartir por email</button>
  </form>
  <?php endif ?>
</div>

<?php if ($vista === 'rango'): ?>
<form method="get" class="card" style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;margin-bottom:14px;padding:12px 14px">
  <?php foreach (['id' => $id, 'vista' => 'rango', 'medida' => $mono ? null : $medida, 'serie' => $serie === 'ambas' ? null : $serie] as $k => $v): if ($v === null) continue; ?><input type="hidden" name="<?= $k ?>" value="<?= h((string)$v) ?>"><?php endforeach ?>
  <label style="font-size:13px;color:var(--mut)">Desde<br><input type="date" name="desde" value="<?= h($P['desde']) ?>" style="padding:6px"></label>
  <label style="font-size:13px;color:var(--mut)">Hasta<br><input type="date" name="hasta" value="<?= h($P['hasta']) ?>" style="padding:6px"></label>
  <label style="font-size:13px;color:var(--mut)">Agrupar por<br><select name="agrupar" style="padding:6px">
    <?php foreach (['auto' => 'Automático', 'dia' => 'Día', 'semana' => 'Semana', 'mes' => 'Mes'] as $k => $l): ?><option value="<?= $k ?>"<?= $P['agrupar'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach ?></select></label>
  <button class="btn">Ver</button>
  <span style="font-size:13px;color:var(--mut)">Atajos:
    <?php $hoy = new DateTimeImmutable('today');
      foreach (['Este mes' => [$hoy->modify('first day of this month'), $hoy], 'Mes anterior' => [$hoy->modify('first day of last month'), $hoy->modify('last day of last month')],
                'Últimos 3 meses' => [$hoy->modify('first day of -2 month'), $hoy], 'Este año' => [$hoy->modify('first day of january this year'), $hoy],
                'Año anterior' => [new DateTimeImmutable(($hoy->format('Y') - 1) . '-01-01'), new DateTimeImmutable(($hoy->format('Y') - 1) . '-12-31')]] as $l => [$x1, $x2]): ?>
      <a href="<?= $q(['desde' => $x1->format('Y-m-d'), 'hasta' => $x2->format('Y-m-d')]) ?>"><?= $l ?></a><?= $l !== 'Año anterior' ? ' · ' : '' ?>
    <?php endforeach ?></span>
</form>
<?php endif ?>

<div class="kpis">
  <?php if ($verV): ?><div class="kpi"><div class="l"><?= h($nomV) ?></div><div class="n"><?= h($fmt($totV)) ?></div><div class="d"><?= $etqKpi ?></div></div><?php endif ?>
  <?php if ($verC): ?><div class="kpi"><div class="l"><?= h($nomC) ?></div><div class="n"><?= h($fmt($totC)) ?></div><div class="d"><?= $etqKpi ?></div></div><?php endif ?>
  <?php if ($verV && $verC): ?>
  <div class="kpi"><div class="l"><?= !$mono && $medida === 'iva' ? 'Saldo técnico estimado' : 'Diferencia' ?></div><div class="n"><?= h($fmt($totV - $totC)) ?></div>
    <div class="d"><?php if (!$mono && $medida === 'iva'): ?><?= $totV - $totC >= 0 ? 'A pagar (sin retenciones ni saldos a favor)' : 'A favor del contribuyente' ?><?php else: ?><?= $totC != 0.0 ? 'Ventas = ' . number_format($totV / $totC * 100, 0, ',', '.') . ' % de las compras' : '—' ?><?php endif ?></div></div>
  <?php else: $nb = count($filas); $nCb = array_sum(array_column($filas, $verV ? 'nv' : 'nc')); ?>
  <div class="kpi"><div class="l">Promedio por <?= ['mes' => 'mes', 'semana' => 'semana', 'dia' => 'día'][$agrupar] ?></div><div class="n"><?= h($fmt(($verV ? $totV : $totC) / max(1, $nb))) ?></div><div class="d"><?= $nCb ?> comprobante<?= $nCb === 1 ? '' : 's' ?></div></div>
  <?php endif ?>
</div>
<?php if (!$mono && $medida !== 'iva'): $ivaV = (float)$D['ivaV']; $ivaC = (float)$D['ivaC']; ?>
<div class="kpis">
  <?php if ($verV): ?><div class="kpi"><div class="l">IVA ventas</div><div class="n"><?= h($fmt($ivaV)) ?></div><div class="d">Débito fiscal · <?= $etqKpi ?></div></div><?php endif ?>
  <?php if ($verC): ?><div class="kpi"><div class="l">IVA compras</div><div class="n"><?= h($fmt($ivaC)) ?></div><div class="d">Crédito fiscal · <?= $etqKpi ?></div></div><?php endif ?>
  <?php if ($verV && $verC): ?><div class="kpi"><div class="l">Diferencia IVA</div><div class="n"<?= $ivaV - $ivaC < 0 ? ' style="color:var(--ok)"' : '' ?>><?= h($fmt($ivaV - $ivaC)) ?></div>
    <div class="d"><?= $ivaV - $ivaC >= 0 ? 'Posible IVA a pagar (sin retenciones ni saldos a favor)' : 'Posible saldo a favor' ?></div></div><?php endif ?>
</div>
<?php endif ?>

<div class="card" style="margin-bottom:18px">
  <div style="display:flex;justify-content:space-between;align-items:baseline;gap:10px;flex-wrap:wrap">
    <b><?= h(ucfirst($titulo)) ?></b>
    <?php if ($vista === 'semanal'): ?>
      <span><a href="<?= $q(['mes' => $prev]) ?>">‹ Mes anterior</a><?php if ($next <= date('Y-m')): ?> · <a href="<?= $q(['mes' => $next]) ?>">Mes siguiente ›</a><?php endif ?></span>
    <?php endif ?>
  </div>
  <div class="leyenda"><?php foreach ($series as $se): ?><?php if (isset($se['iva'])): $qq = $se['valores'] === $ventas ? 'Ventas' : 'Compras'; ?><span><i style="background:<?= $se['color'] ?>"></i><?= $qq ?> netas (sin IVA)</span><span><i style="background:<?= $se['colorIva'] ?>"></i>IVA <?= mb_strtolower($qq) ?></span><?php else: ?><span><i style="background:<?= $se['color'] ?>"></i><?= h($se['nombre']) ?></span><?php endif ?><?php endforeach ?></div>
  <?php if ($hayDatos): ?>
    <?= grafico_barras($cats, $series, $corto, $fmt) ?>
  <?php else: ?>
    <p style="color:var(--mut);padding:30px 0;text-align:center">No hay comprobantes cargados para este período.<?php if (!$esCli): ?> <a href="importar.php?cliente=<?= $id ?>">Importar</a><?php endif ?></p>
  <?php endif ?>
  <p class="nota" style="margin-bottom:0">Comprobantes cargados<?= $ultCarga['f'] ? ' hasta el ' . h(date('d/m/Y', strtotime($ultCarga['f']))) : '' ?>. Las notas de crédito restan.<?= $D['apilar'] ? ' Bruto: sin IVA (neto gravado, no gravado, exento y otros tributos); bruto + IVA = total.' : '' ?><?= !$mono && $medida === 'iva' && $verV && $verC ? ' El saldo es una estimación sobre los comprobantes: la DDJJ de IVA es la que vale.' : '' ?></p>
</div>

<?php $defs = TM\EvolucionFacturacion::columnas($P, $D); $tot = TM\EvolucionFacturacion::filaTotal($D);
  $celda = fn(array $df, array $f, bool $total = false) => $total && $df['acum'] ? '' : ($df['tipo'] === 'plata' ? $fmt((float)($df['v'])($f)) : ($df['v'])($f)); ?>
<table>
  <thead><tr><th><?= ['mes' => 'Mes', 'semana' => 'Semana', 'dia' => 'Día'][$agrupar] ?></th><?php foreach ($defs as $df): ?><th class="num"><?= h($df['t']) ?></th><?php endforeach ?></tr></thead>
  <tbody>
  <?php foreach ($D['baldes'] as $f): ?>
    <tr class="<?= !empty($f['futura']) ? 'futura' : '' ?>"><td><?= h($f['fila']) ?></td><?php foreach ($defs as $df): ?><td class="num"><?= h($celda($df, $f)) ?></td><?php endforeach ?></tr>
  <?php endforeach ?>
  <tr style="font-weight:600"><td>Total</td><?php foreach ($defs as $df): ?><td class="num"><?= h($celda($df, $tot, true)) ?></td><?php endforeach ?></tr>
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
