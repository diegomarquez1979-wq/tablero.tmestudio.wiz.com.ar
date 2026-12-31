<?php
if (!isset($user) || ($user["rol"] ?? "") !== "admin") { http_response_code(403); exit; }
/**
 * Reportes estudio › Tandas por cliente: para un mes, el estado de cada tanda de cada cliente (completa o pendiente),
 * con la fecha y quién la envió. Se incluye desde reportes.php (ya validó que es administrador).
 */
use TM\Db;
use TM\Tandas;

$mesT = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['m'] ?? '')) ? (string)$_GET['m'] : date('Y-m');
$cliT = (int)($_GET['cliente'] ?? 0);
$estT = (string)($_GET['estado'] ?? '');   // '' todos · completos · pendientes · atrasados
$d1 = new DateTimeImmutable($mesT . '-01');
$MESES = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$lista = Tandas::delMesLista($mesT);

$porCli = [];
foreach (TM\Obligaciones::delMes((int)$d1->format('Y'), (int)$d1->format('n'), $cliT ?: null) as $o) $porCli[(int)$o['id']][] = $o;
$filas = [];
foreach (Db::all('SELECT id, cuit, razon_social FROM clientes WHERE activo=1' . ($cliT ? ' AND id=' . $cliT : '') . ' ORDER BY razon_social') as $c) {
    $tw = Tandas::delCliente((int)$c['id'], $mesT, $porCli[(int)$c['id']] ?? []);
    $con = array_filter($tw, fn($t) => $t['estado'] !== 'nada');
    if (!$con) continue;
    $pend = array_filter($con, fn($t) => $t['estado'] !== 'enviada');
    $filas[] = $c + ['tandas' => $tw, 'total' => count($con), 'hechas' => count($con) - count($pend), 'atraso' => (bool)array_filter($pend, fn($t) => $t['alerta'])];
}
$todas = $filas;
if ($estT === 'completos') $filas = array_filter($filas, fn($f) => $f['hechas'] === $f['total']);
elseif ($estT === 'pendientes') $filas = array_filter($filas, fn($f) => $f['hechas'] < $f['total']);
elseif ($estT === 'atrasados') $filas = array_filter($filas, fn($f) => $f['atraso']);

$nCli = count($todas);
$nComp = count(array_filter($todas, fn($f) => $f['hechas'] === $f['total']));
$nAtr = count(array_filter($todas, fn($f) => $f['atraso']));
$porTanda = [];
foreach ($lista as $t) {
    $con = array_filter($todas, fn($f) => ($f['tandas'][$t]['estado'] ?? 'nada') !== 'nada');
    $porTanda[$t] = ['con' => count($con), 'env' => count(array_filter($con, fn($f) => $f['tandas'][$t]['estado'] === 'enviada'))];
}
$celda = function (array $tw): array {
    // [texto, clase, detalle]
    $e = $tw['estado'];
    if ($e === 'nada') return ['—', '', ''];
    if ($e === 'enviada') {
        $env = $tw['enviado'] ?? [];
        $f = !empty($env['enviado']) ? date('d/m', strtotime($env['enviado'])) : '';
        return ['Completa', 't-ok', trim($f . (!empty($env['usuario']) ? ' · ' . $env['usuario'] : ''))];
    }
    [$etq] = Tandas::ETQ_ESTADO[$e];
    return [$tw['alerta'] ? 'Atrasada' : 'Pendiente', $tw['alerta'] ? 't-red' : 't-amb', $etq . ' · vence ' . date('d/m', strtotime($tw['limite']))];
};

if (($_GET['csv'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="tandas-' . $mesT . '.csv"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, array_merge(['Cliente', 'CUIT'], array_map(fn($t) => 'Tanda ' . Tandas::num($t), $lista), ['Completas']), ';');
    foreach ($filas as $f) {
        $r = [$f['razon_social'], fmt_cuit($f['cuit'])];
        foreach ($lista as $t) { [$tx, , $det] = $celda($f['tandas'][$t] ?? ['estado' => 'nada']); $r[] = $tx . ($det ? " ($det)" : ''); }
        $r[] = $f['hechas'] . ' de ' . $f['total'];
        fputcsv($o, $r, ';');
    }
    exit;
}

$clientes = Db::all('SELECT id, razon_social FROM clientes WHERE activo=1 ORDER BY razon_social');
$qT = fn(array $x = []) => 'reportes.php?' . h(http_build_query(array_filter(array_merge(['vista' => 'tandas', 'm' => $mesT, 'cliente' => $cliT ?: null, 'estado' => $estT], $x), fn($v) => $v !== '' && $v !== null)));
layout_top('Reportes estudio', $user); $tabs(); ?>
<style>
  .filtros { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; padding:14px 16px; border-bottom:1px solid var(--line) }
  .filtros label { display:grid; gap:4px; font-size:12px; color:var(--mut); font-weight:600 }
  .filtros input, .filtros select { padding:7px 8px; border:1px solid #c9d2dc; border-radius:8px; font-size:14px; background:#fff; min-width:140px }
  td.tc { text-align:center; white-space:nowrap } td.tc .cuit { display:block; margin-top:3px }
  .barra { height:6px; border-radius:3px; background:var(--line2); margin-top:8px; overflow:hidden } .barra i { display:block; height:100%; background:#1f8a4c }
</style>
<div class="cab">
  <div><h1>Tandas por cliente · <?= h(ucfirst($MESES[(int)$d1->format('n')]) . ' ' . $d1->format('Y')) ?></h1>
    <p class="sub">Estado de los envíos del mes de cada cliente: completa (enviada, con fecha y quién la mandó) o pendiente. Solo lo ven los administradores.</p></div>
  <span><a class="btn btn-sec" href="<?= $qT(['m' => $d1->modify('-1 month')->format('Y-m')]) ?>">‹ <?= h(ucfirst($MESES[(int)$d1->modify('-1 month')->format('n')])) ?></a>
    <a class="btn btn-sec" href="<?= $qT(['m' => $d1->modify('+1 month')->format('Y-m')]) ?>"><?= h(ucfirst($MESES[(int)$d1->modify('+1 month')->format('n')])) ?> ›</a>
    <a class="btn btn-sec" href="<?= $qT(['csv' => '1']) ?>"><?= icono('importar', 16) ?>Exportar a Excel</a></span>
</div>
<div class="kpis">
  <div class="kpi"><div class="l">Clientes con todo enviado</div><div class="n" style="color:var(--ok)"><?= $nComp ?> <span style="font-size:15px;color:var(--mut);font-weight:500">de <?= $nCli ?></span></div>
    <div class="barra"><i style="width:<?= $nCli ? round($nComp / $nCli * 100) : 0 ?>%"></i></div></div>
  <div class="kpi"><div class="l">Con tandas pendientes</div><div class="n"><?= $nCli - $nComp ?></div><div class="d<?= $nAtr ? ' rojo' : '' ?>"><?= $nAtr ? "$nAtr con alguna atrasada" : 'ninguna atrasada' ?></div></div>
  <div class="kpi"><div class="l">Por tanda (enviadas)</div><div class="d" style="font-size:13.5px;line-height:1.7;color:var(--tx)">
    <?php foreach ($porTanda as $t => $x): if (!$x['con']) continue; ?>Tanda <?= Tandas::num($t) ?>: <b><?= $x['env'] ?></b> de <?= $x['con'] ?><br><?php endforeach ?></div></div>
</div>
<div class="tabla">
  <form method="get" class="filtros"><input type="hidden" name="vista" value="tandas">
    <label>Mes<input type="month" name="m" value="<?= h($mesT) ?>"></label>
    <label>Cliente<select name="cliente"><option value="">Todos</option><?php foreach ($clientes as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $cliT === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['razon_social']) ?></option><?php endforeach ?></select></label>
    <label>Estado<select name="estado"><?php foreach (['' => 'Todos', 'completos' => 'Con todo enviado', 'pendientes' => 'Con tandas pendientes', 'atrasados' => 'Con alguna atrasada'] as $k => $l): ?><option value="<?= $k ?>"<?= $estT === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach ?></select></label>
    <button class="btn">Filtrar</button>
  </form>
  <div class="scroll">
  <table>
    <thead><tr><th>Cliente</th><?php foreach ($lista as $t): ?><th style="text-align:center">Tanda <?= Tandas::num($t) ?><div class="cuit" style="font-weight:400;text-transform:none"><?= h(Tandas::TANDAS[$t]['que']) ?></div></th><?php endforeach ?><th style="text-align:center">Completas</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $f): ?>
      <tr>
        <td><a class="fila-link" href="cliente.php?id=<?= (int)$f['id'] ?>&amp;mes=<?= h($mesT) ?>#mes"><?= h($f['razon_social']) ?></a><div class="cuit"><?= h(fmt_cuit($f['cuit'])) ?></div></td>
        <?php foreach ($lista as $t): [$tx, $cls, $det] = $celda($f['tandas'][$t] ?? ['estado' => 'nada']); ?>
          <td class="tc"><?php if ($cls): ?><span class="tag <?= $cls ?>"><?= h($tx) ?></span><?php else: ?><span class="cuit">—</span><?php endif ?><?php if ($det): ?><span class="cuit"><?= h($det) ?></span><?php endif ?></td>
        <?php endforeach ?>
        <td class="tc"><b<?= $f['hechas'] === $f['total'] ? ' style="color:var(--ok)"' : '' ?>><?= $f['hechas'] ?> de <?= $f['total'] ?></b></td>
      </tr>
    <?php endforeach ?>
    <?php if (!$filas): ?><tr><td colspan="<?= count($lista) + 2 ?>" style="color:var(--mut);padding:28px;text-align:center">No hay clientes con estos filtros.</td></tr><?php endif ?>
    </tbody>
  </table>
  </div>
  <div class="nota" style="padding:12px 16px;margin:0;border-top:1px solid var(--line)">«—»: el cliente no tiene nada en esa tanda este mes. Completa: enviada por mail, marcada a mano o (tanda 4) resumen de cierre enviado. Pendiente: falta liquidar, faltan comprobantes en Drive o está lista para enviar; pasa a «Atrasada» desde 2 días hábiles antes del vencimiento.</div>
</div>
<?php layout_bottom();
