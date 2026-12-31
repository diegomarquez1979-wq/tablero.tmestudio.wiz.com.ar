<?php
declare(strict_types=1);
/**
 * Reportes estudio: todas las obligaciones y tareas del estudio en un rango de fechas (por vencimiento), con su
 * responsable, la fecha de cierre o si sigue pendiente. Sólo administradores.
 */
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Obligaciones as O;

$user = Auth::require();
if (($user['rol'] ?? '') !== 'admin') { header('Location: index.php'); exit; }
O::asegurarTablas();
TM\Padron::asegurarColumnas();

$fechaOk = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v);
$desde = $fechaOk($_GET['desde'] ?? null) ? (string)$_GET['desde'] : date('Y-m-01');
$hasta = $fechaOk($_GET['hasta'] ?? null) ? (string)$_GET['hasta'] : date('Y-m-t');
if ($hasta < $desde) [$desde, $hasta] = [$hasta, $desde];
// Hasta 12 meses por consulta (cada mes arma el calendario completo)
if ((new DateTimeImmutable($desde))->modify('+12 month')->format('Y-m-d') < $hasta) $hasta = (new DateTimeImmutable($desde))->modify('+12 month -1 day')->format('Y-m-d');
$cli = (int)($_GET['cliente'] ?? 0);
$resp = (string)($_GET['resp'] ?? '');            // '' todos · 'sin' sin responsable · id de usuario
$est = (string)($_GET['estado'] ?? '');           // '' todas · hechas · pendientes · vencidas
$tipo = (string)($_GET['tipo'] ?? '');            // '' todo · codigo de impuesto/tarea

$usuarios = Db::all("SELECT id, nombre FROM usuarios WHERE rol IN ('admin','operador') ORDER BY nombre");
$vista = ($_GET['vista'] ?? '') === 'tandas' ? 'tandas' : 'obligaciones';
$tabs = function () use ($vista) { ?>
  <div style="display:flex;gap:6px;margin:0 0 14px">
    <a href="reportes.php" class="btn <?= $vista === 'obligaciones' ? '' : 'btn-sec' ?>">Obligaciones y tareas</a>
    <a href="reportes.php?vista=tandas" class="btn <?= $vista === 'tandas' ? '' : 'btn-sec' ?>">Tandas por cliente</a>
  </div>
<?php };
if ($vista === 'tandas') { require __DIR__ . '/_reporte_tandas.php'; exit; }
$nomUs = array_column($usuarios, 'nombre', 'id');

// Filas: obligaciones y tareas de sueldos de cada mes del rango, con vencimiento dentro del rango
$filas = [];
for ($m = new DateTimeImmutable(substr($desde, 0, 7) . '-01'); $m->format('Y-m') <= substr($hasta, 0, 7); $m = $m->modify('+1 month')) {
    $y = (int)$m->format('Y'); $mm = (int)$m->format('n');
    foreach (array_merge(O::delMes($y, $mm, $cli ?: null), TM\Sueldos::delMes($y, $mm, $cli ?: null)) as $f) {
        $fv = $f['fecha'] ?? null;
        if ($fv ? ($fv < $desde || $fv > $hasta) : ($m->format('Y-m') !== substr($desde, 0, 7))) continue;
        $p = $f['presentacion'] ?? null;
        $uid = $f['liquidador_id'] ?? null;
        $f['responsable'] = $uid ? ($nomUs[$uid] ?? 'Usuario ' . $uid) : (($p['usuario'] ?? null) ?: null);
        $f['resp_id'] = $uid ?: null;
        $f['cierre'] = $p ? ($p['fecha'] ?? null) : null;
        $f['cierre_origen'] = $p ? (($p['origen'] ?? 'manual') === 'manual' ? 'A mano' . (($p['usuario'] ?? null) ? ' · ' . $p['usuario'] : '') : (string)$p['origen']) : null;
        $f['hecha'] = in_array($f['estado'], ['cumplida', 'programado'], true) && ($p || $f['estado'] === 'programado');
        $filas[] = $f;
    }
}
$tipos = [];
foreach ($filas as $f) $tipos[$f['codigo']] = O::corto($f['codigo']);
asort($tipos);
if ($resp === 'sin') $filas = array_filter($filas, fn($f) => !$f['responsable']);
elseif ($resp !== '') $filas = array_filter($filas, fn($f) => (string)$f['resp_id'] === $resp);
if ($tipo !== '') $filas = array_filter($filas, fn($f) => $f['codigo'] === $tipo);
$base = $filas;   // para los contadores de estado
if ($est === 'hechas') $filas = array_filter($filas, fn($f) => $f['hecha']);
elseif ($est === 'pendientes') $filas = array_filter($filas, fn($f) => !$f['hecha']);
elseif ($est === 'vencidas') $filas = array_filter($filas, fn($f) => $f['estado'] === 'vencida');
usort($filas, fn($a, $b) => [$a['fecha'] ?? '9999', $a['razon_social'], O::corto($a['codigo'])] <=> [$b['fecha'] ?? '9999', $b['razon_social'], O::corto($b['codigo'])]);

$nTot = count($base);
$nHechas = count(array_filter($base, fn($f) => $f['hecha']));
$nVenc = count(array_filter($base, fn($f) => $f['estado'] === 'vencida'));
$nPend = $nTot - $nHechas;
// Por responsable
$porResp = [];
foreach ($base as $f) {
    $k = $f['responsable'] ?: 'Sin responsable';
    $porResp[$k] ??= ['tot' => 0, 'hechas' => 0, 'venc' => 0];
    $porResp[$k]['tot']++; if ($f['hecha']) $porResp[$k]['hechas']++; if ($f['estado'] === 'vencida') $porResp[$k]['venc']++;
}
uksort($porResp, fn($a, $b) => [$a === 'Sin responsable', $a] <=> [$b === 'Sin responsable', $b]);

$ETQ = ['vencida' => ['t-red', 'Vencida sin cerrar'], 'proxima' => ['t-amb', 'Por vencer'], 'pendiente' => ['t-blue', 'Pendiente'], 'sin_fecha' => ['t-mut', 'Sin fecha'],
        'programado' => ['t-blue', 'Débito automático'], 'cumplida' => ['t-ok', 'Hecha']];
$etiqueta = function (array $f) use ($ETQ): array {
    if ($f['estado'] === 'cumplida') return ['t-ok', TM\Sueldos::es($f['codigo']) ? TM\Sueldos::hecho($f['codigo']) : (O::esPago($f['codigo']) ? 'Pagada' : 'Presentada')];
    return $ETQ[$f['estado']] ?? ['t-mut', $f['estado']];
};

// Exportar a CSV (Excel)
if (($_GET['csv'] ?? '') === '1') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="reporte-estudio-' . $desde . '-a-' . $hasta . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Vencimiento', 'Cliente', 'CUIT', 'Impuesto / tarea', 'Organismo', 'Período', 'Responsable', 'Estado', 'Fecha de cierre', 'Cómo se cerró'], ';');
    foreach ($filas as $f) {
        fputcsv($o, [$f['fecha'] ? date('d/m/Y', strtotime($f['fecha'])) : '', $f['razon_social'], fmt_cuit($f['cuit']), O::corto($f['codigo']), O::organismo($f['codigo']),
            O::etiquetaPeriodo((string)$f['periodo']), $f['responsable'] ?? '', $etiqueta($f)[1], $f['cierre'] ? date('d/m/Y', strtotime($f['cierre'])) : '', $f['cierre_origen'] ?? ''], ';');
    }
    exit;
}

$clientes = Db::all('SELECT id, razon_social FROM clientes WHERE activo=1 ORDER BY razon_social');
$q = fn(array $x = []) => 'reportes.php?' . h(http_build_query(array_filter(array_merge(['desde' => $desde, 'hasta' => $hasta, 'cliente' => $cli ?: null, 'resp' => $resp, 'estado' => $est, 'tipo' => $tipo], $x), fn($v) => $v !== '' && $v !== null)));
$fmtF = fn(?string $d) => $d ? date('d/m/Y', strtotime($d)) : '';

layout_top('Reportes estudio', $user); $tabs(); ?>
<style>
  .filtros { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; padding:14px 16px; border-bottom:1px solid var(--line) }
  .filtros label { display:grid; gap:4px; font-size:12px; color:var(--mut); font-weight:600 }
  .filtros input, .filtros select { padding:7px 8px; border:1px solid #c9d2dc; border-radius:8px; font-size:14px; background:#fff; min-width:140px }
  .rapidos { display:flex; flex-wrap:wrap; gap:6px; padding:10px 16px 0 }
  .rapidos a { font-size:13px }
  .resp td, .resp th { padding:7px 10px }
  td.num, th.num { text-align:right; font-variant-numeric:tabular-nums }
</style>
<div class="cab">
  <div>
    <h1>Reportes estudio</h1>
    <p class="sub">Obligaciones y tareas del estudio con vencimiento del <?= h($fmtF($desde)) ?> al <?= h($fmtF($hasta)) ?>: responsable y fecha de cierre, o si sigue pendiente. Solo lo ven los administradores.</p>
  </div>
  <a class="btn btn-sec" href="<?= $q(['csv' => '1']) ?>"><?= icono('importar', 16) ?>Exportar a Excel</a>
</div>

<div class="kpis">
  <div class="kpi"><div class="l">Total</div><div class="n"><?= $nTot ?></div><div class="d">en el período</div></div>
  <div class="kpi"><div class="l">Hechas</div><div class="n" style="color:var(--ok)"><?= $nHechas ?></div>
    <div class="barra" style="height:6px;border-radius:3px;background:var(--line2);margin-top:8px;overflow:hidden"><i style="display:block;height:100%;background:#1f8a4c;width:<?= $nTot ? round($nHechas / $nTot * 100) : 0 ?>%"></i></div></div>
  <div class="kpi"><div class="l">Pendientes</div><div class="n"><?= $nPend ?></div><div class="d<?= $nVenc ? ' rojo' : '' ?>"><?= $nVenc ? "$nVenc vencidas sin cerrar" : 'ninguna vencida' ?></div></div>
</div>

<div class="tabla">
  <form method="get" class="filtros">
    <label>Desde<input type="date" name="desde" value="<?= h($desde) ?>"></label>
    <label>Hasta<input type="date" name="hasta" value="<?= h($hasta) ?>"></label>
    <label>Cliente<select name="cliente"><option value="">Todos</option><?php foreach ($clientes as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $cli === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['razon_social']) ?></option><?php endforeach ?></select></label>
    <label>Responsable<select name="resp"><option value="">Todos</option><option value="sin"<?= $resp === 'sin' ? ' selected' : '' ?>>Sin responsable</option>
      <?php foreach ($usuarios as $u): ?><option value="<?= (int)$u['id'] ?>"<?= $resp === (string)$u['id'] ? ' selected' : '' ?>><?= h($u['nombre']) ?></option><?php endforeach ?></select></label>
    <label>Impuesto / tarea<select name="tipo"><option value="">Todos</option><?php foreach ($tipos as $k => $t): ?><option value="<?= h($k) ?>"<?= $tipo === $k ? ' selected' : '' ?>><?= h($t) ?></option><?php endforeach ?></select></label>
    <label>Estado<select name="estado"><?php foreach (['' => 'Todas', 'hechas' => 'Hechas', 'pendientes' => 'Pendientes', 'vencidas' => 'Vencidas sin cerrar'] as $k => $t): ?><option value="<?= $k ?>"<?= $est === $k ? ' selected' : '' ?>><?= $t ?></option><?php endforeach ?></select></label>
    <button class="btn">Filtrar</button>
  </form>
  <div class="rapidos">
    <?php $hoy = new DateTimeImmutable('today'); $mesAnt = $hoy->modify('first day of last month');
      foreach (['Este mes' => [$hoy->format('Y-m-01'), $hoy->format('Y-m-t')], 'Mes anterior' => [$mesAnt->format('Y-m-d'), $mesAnt->format('Y-m-t')],
                'Mes que viene' => [$hoy->modify('first day of next month')->format('Y-m-d'), $hoy->modify('last day of next month')->format('Y-m-d')],
                'Últimos 3 meses' => [$hoy->modify('first day of -2 month')->format('Y-m-d'), $hoy->format('Y-m-t')]] as $t => [$a, $b]): ?>
      <a href="<?= $q(['desde' => $a, 'hasta' => $b]) ?>" class="btn <?= $desde === $a && $hasta === $b ? '' : 'btn-sec' ?>" style="min-height:30px;padding:0 11px"><?= $t ?></a>
    <?php endforeach ?>
  </div>
  <div class="scroll" style="margin-top:10px">
  <table>
    <thead><tr><th>Vencimiento</th><th>Cliente</th><th>Impuesto / tarea</th><th>Período</th><th>Responsable</th><th>Estado</th><th>Cierre</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $f): [$cls, $txt] = $etiqueta($f); ?>
      <tr>
        <td style="white-space:nowrap"><?= $f['fecha'] ? '<b' . ($f['estado'] === 'vencida' ? ' style="color:var(--red)"' : '') . '>' . h($fmtF($f['fecha'])) . '</b>' : '<span class="tag t-mut">sin fecha</span>' ?><?php if (!empty($f['inicio'])): ?><div class="cuit">desde el <?= h(date('d/m', strtotime($f['inicio']))) ?></div><?php endif ?></td>
        <td><a class="fila-link" href="cliente.php?id=<?= (int)$f['id'] ?>#impuestos"><?= h($f['razon_social']) ?></a><div class="cuit"><?= h(fmt_cuit($f['cuit'])) ?></div></td>
        <td><?= h(O::corto($f['codigo'])) ?><div class="cuit"><?= h(O::organismo($f['codigo'])) ?></div></td>
        <td><?= h(O::etiquetaPeriodo((string)$f['periodo'])) ?></td>
        <td><?= $f['responsable'] ? h($f['responsable']) : '<span class="cuit">—</span>' ?></td>
        <td><span class="tag <?= $cls ?>"><?= h($txt) ?></span></td>
        <td style="white-space:nowrap"><?= $f['cierre'] ? '<b>' . h($fmtF($f['cierre'])) . '</b>' : '' ?><?php if ($f['cierre_origen']): ?><div class="cuit"><?= h($f['cierre_origen']) ?></div><?php endif ?></td>
      </tr>
    <?php endforeach ?>
    <?php if (!$filas): ?><tr><td colspan="7" style="color:var(--mut);padding:28px;text-align:center">No hay obligaciones ni tareas con estos filtros.</td></tr><?php endif ?>
    </tbody>
  </table>
  </div>
  <div class="nota" style="padding:12px 16px;margin:0;border-top:1px solid var(--line)">Incluye impuestos y tareas de sueldos (novedades y recibos) con vencimiento en el rango. Responsable: quien figura en «Liquidado por» o, si no hay, quien la marcó. Cierre: fecha en que se presentó, pagó o hizo (a mano, por un archivo de Drive o por débito automático).</div>
</div>

<?php if ($porResp): ?>
<h2 style="margin:22px 0 10px">Por responsable</h2>
<div class="tabla"><div class="scroll">
  <table class="resp">
    <thead><tr><th>Responsable</th><th class="num">Total</th><th class="num">Hechas</th><th class="num">Pendientes</th><th class="num">Vencidas sin cerrar</th><th class="num">Avance</th></tr></thead>
    <tbody>
    <?php foreach ($porResp as $n => $r): ?>
      <tr><td><?= h($n) ?></td><td class="num"><?= $r['tot'] ?></td><td class="num"><?= $r['hechas'] ?></td><td class="num"><?= $r['tot'] - $r['hechas'] ?></td>
        <td class="num"<?= $r['venc'] ? ' style="color:var(--red);font-weight:600"' : '' ?>><?= $r['venc'] ?></td><td class="num"><?= $r['tot'] ? round($r['hechas'] / $r['tot'] * 100) : 0 ?>%</td></tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div></div>
<?php endif ?>
<?php layout_bottom();
