<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Obligaciones as O;

$user = Auth::require();
TM\Padron::asegurarColumnas();
TM\PortalIva::asegurarColumnas();
O::asegurarTablas();
$puede = in_array($user['rol'], ['admin', 'operador'], true);
$MESES_L = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

// Mes de vencimientos
$mSel = preg_match('/^\d{4}-\d{2}$/', $_GET['m'] ?? '') ? $_GET['m'] : date('Y-m');
$d1 = new DateTimeImmutable($mSel . '-01');
$anio = (int)$d1->format('Y'); $mes = (int)$d1->format('n');
$esActual = $mSel === date('Y-m');

$todas = O::delMes($anio, $mes);
// Tareas de sueldos (novedades y recibos): van en el mismo calendario
if ($sue = TM\Sueldos::delMes($anio, $mes)) {
    $todas = array_merge($todas, $sue);
    $ord = ['vencida' => 0, 'proxima' => 1, 'sin_fecha' => 2, 'pendiente' => 3, 'programado' => 4, 'cumplida' => 5];
    usort($todas, fn($a, $b) => [$ord[$a['estado']], $a['fecha'] ?? '9999', $a['razon_social']] <=> [$ord[$b['estado']], $b['fecha'] ?? '9999', $b['razon_social']]);
}
$hoy = date('Y-m-d');
$cuenta = array_count_values(array_column($todas, 'estado'));
$vencidas = $cuenta['vencida'] ?? 0; $proximas = $cuenta['proxima'] ?? 0;
$cumplidas = $cuenta['cumplida'] ?? 0; $sinFecha = $cuenta['sin_fecha'] ?? 0;
$total = count($todas);
$sinImp = (int)(Db::one('SELECT COUNT(*) AS n FROM clientes c WHERE c.activo=1 AND NOT EXISTS (SELECT 1 FROM cliente_impuestos ci WHERE ci.cliente_id=c.id)')['n'] ?? 0);
$nClientes = (int)(Db::one('SELECT COUNT(*) AS n FROM clientes WHERE activo=1')['n'] ?? 0);


// Filtros
$filtro = $_GET['f'] ?? 'pend';
$imp = (string)($_GET['imp'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
$filtros = [
    'pend'      => ['Pendientes', fn($f) => !in_array($f['estado'], ['cumplida', 'programado'], true)],
    'vencida'   => ['Vencidos', fn($f) => $f['estado'] === 'vencida'],
    'proxima'   => ['Por vencer', fn($f) => $f['estado'] === 'proxima'],
    'cumplida'  => ['Presentados', fn($f) => $f['estado'] === 'cumplida'],
    'todas'     => ['Todas', fn($f) => true],
];
if (!isset($filtros[$filtro])) $filtro = 'pend';
$lista = array_filter($todas, $filtros[$filtro][1]);
if ($imp !== '') $lista = array_filter($lista, fn($f) => $f['codigo'] === $imp);
if ($q !== '') {
    $qn = mb_strtolower($q); $qd = preg_replace('/\D/', '', $q);
    $lista = array_filter($lista, fn($f) => str_contains(mb_strtolower($f['razon_social']), $qn) || ($qd !== '' && str_contains($f['cuit'], $qd)));
}
$impsMes = array_unique(array_column($todas, 'codigo'));
// Día elegido en el calendario: el detalle muestra sólo ese día
$dia = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['d'] ?? '')) && substr($_GET['d'], 0, 7) === $mSel ? $_GET['d'] : '';
if ($dia !== '') $lista = array_filter($lista, fn($f) => $f['fecha'] === $dia);
$url = fn(array $x) => 'index.php?' . h(http_build_query(array_filter(array_merge(['m' => $mSel, 'f' => $filtro, 'imp' => $imp, 'q' => $q, 'd' => $dia], $x), fn($v) => $v !== '' && $v !== null)));

// Calendario: por día y por impuesto (respeta el filtro de impuesto)
$porDia = []; $hechoDia = [];
foreach ($todas as $f) {
    if (!$f['fecha'] || substr($f['fecha'], 0, 7) !== $mSel || ($imp !== '' && $f['codigo'] !== $imp)) continue;
    // En el calendario solo queda lo que falta: lo presentado, pagado, hecho o por débito automático deja de mostrarse
    $hechoDia[$f['fecha']] = ($hechoDia[$f['fecha']] ?? 0) + (in_array($f['estado'], ['cumplida', 'programado'], true) ? 1 : 0);
    if (in_array($f['estado'], ['cumplida', 'programado'], true)) continue;
    $porDia[$f['fecha']][$f['codigo']][] = $f;
}
// Avisos: estados contables (PUB) que vencen en 2 meses
$avisos = O::avisosMes($anio, $mes);
$avisosDia = [];
foreach ($avisos as $a) if (!$a['presentada'] && ($imp === '' || $imp === 'EECC_PUB')) $avisosDia[$a['aviso']][] = $a;
$peso = ['vencida' => 0, 'proxima' => 1, 'sin_fecha' => 2, 'pendiente' => 3, 'programado' => 4, 'cumplida' => 5];
$peor = function (array $fs) use ($peso) { $e = 'cumplida'; foreach ($fs as $f) if ($peso[$f['estado']] < $peso[$e]) $e = $f['estado']; return $e; };
$CLS = ['vencida' => 'c-red', 'proxima' => 'c-amb', 'pendiente' => 'c-blue', 'programado' => 'c-blue', 'cumplida' => 'c-ok', 'sin_fecha' => 'c-mut'];
$ETQ = ['vencida' => 'Vencido', 'proxima' => 'Por vencer', 'pendiente' => 'En fecha', 'programado' => 'Débito automático', 'cumplida' => 'Presentado', 'sin_fecha' => 'Sin fecha'];
$ESTADO = ['programado' => ['t-blue', 'Débito automático'], 'cumplida' => ['t-ok', 'Presentado'], 'vencida' => ['t-red', 'Vencido'], 'proxima' => ['t-amb', 'Por vencer'], 'pendiente' => ['t-blue', 'En fecha'], 'sin_fecha' => ['t-mut', 'Sin fecha']];
$csrf = h($_SESSION['csrf']);
$estudio = O::usuariosEstudio();
$nomUs = array_column($estudio, 'nombre', 'id');

layout_top('Panel de control', $user); ?>
<style>
  .t-vence { white-space:nowrap; font-variant-numeric:tabular-nums }
  .t-pres { text-align:center; white-space:nowrap }
  .t-quien { font-size:13px; white-space:nowrap }
  .t-quien form { margin:0 }
  .sel-liq { padding:4px 6px; font-size:13px; border:1px solid var(--line); border-radius:6px; background:#fff; max-width:170px }
  .sel-liq.vacio { color:var(--mut2) }
  .t-pres form { margin:0 }
  .chk { display:inline-flex; flex-direction:column; align-items:center; gap:3px; cursor:pointer; font-size:12px; color:var(--tx) }
  .chk input { width:18px; height:18px; accent-color:var(--ok); cursor:pointer; margin:0 }
  .chk input:disabled { cursor:default }
  .marcar summary { list-style:none; cursor:pointer; color:var(--acc); font-weight:500; font-size:13px }
  .marcar summary::-webkit-details-marker { display:none }
  .marcar { position:relative; display:inline-block }
  .marcar.imp summary { font-weight:400 }
  .marcar[open] form { position:absolute; right:0; top:24px; text-align:left; z-index:20; background:#fff; border:1px solid var(--line); border-radius:8px; padding:12px; box-shadow:0 6px 18px rgba(16,24,40,.14); display:grid; gap:8px; width:220px }
  .marcar form input { width:100%; padding:6px; font-size:13px }
  .cal { display:grid; grid-template-columns:repeat(7, minmax(0, 1fr)); border:1px solid var(--line); border-radius:var(--r); overflow:hidden; background:#fff }
  .cal .dh { background:#f6f8fa; color:var(--mut); font-size:12px; font-weight:600; text-transform:uppercase; letter-spacing:.04em; padding:8px 10px; border-bottom:1px solid var(--line) }
  .cal .dd { min-height:100px; border-right:1px solid var(--line2); border-bottom:1px solid var(--line2); padding:6px 7px 8px; text-decoration:none; color:inherit; display:block }
  .cal .dd:nth-child(7n) { border-right:0 }
  .cal a.dd:hover { background:#f8fafc }
  .cal .dd.fuera { background:#fafbfc } .cal .dd.fuera .n { color:#c3cad3 }
  .cal .dd.finde { background:#fcfcfd }
  .cal .dd.sel { box-shadow:inset 0 0 0 2px var(--acc); background:#f5f9fd }
  .cal .n { font-size:13px; font-weight:600; color:var(--mut); margin-bottom:4px; display:flex; justify-content:space-between; align-items:center }
  .cal .dd.hoy .n b { background:var(--acc); color:#fff; border-radius:12px; padding:1px 8px }
  .chip { display:flex; justify-content:space-between; gap:6px; font-size:12px; font-weight:600; border-radius:5px; padding:3px 6px; margin-top:3px; white-space:nowrap; overflow:hidden }
  .chip span { overflow:hidden; text-overflow:ellipsis }
  .c-red { background:#fde8e6; color:#b42318 } .c-amb { background:#fff3dc; color:#b54708 } .c-blue { background:#e8f0fa; color:#1f5596 }
  .c-aviso { background:#f1eafa; color:#5b3891 }
  .avisos-eecc { margin:12px 0 4px; padding:12px 16px; border:1px solid #d9c9ef; background:#f8f4fd; border-radius:10px; font-size:14px }
  .avisos-eecc .tit { font-weight:700; color:#5b3891; margin-bottom:6px } .avisos-eecc .it { padding:3px 0 } .avisos-eecc .cuit { display:inline; margin-left:4px }
  .c-ok { background:#e7f5ec; color:#1a7e44 } .c-mut { background:#f0f2f4; color:#6b7785 }
  .mas { font-size:11.5px; color:var(--mut); margin-top:3px }
  .cal .n .listo { color:#1a7e44; font-size:13px; font-weight:700 }
  .leyenda { display:flex; flex-wrap:wrap; gap:12px; font-size:12.5px; color:var(--mut); margin:10px 0 22px; align-items:center }
  .leyenda i { display:inline-block; width:10px; height:10px; border-radius:3px; margin-right:5px; vertical-align:-1px }
  .seccion-t { display:flex; justify-content:space-between; align-items:baseline; gap:10px; flex-wrap:wrap; margin:6px 0 10px }
  .seccion-t h2 { margin:0 }
  @media (max-width: 720px) {
    .cal .dd { min-height:58px; padding:4px } .chip { font-size:10px; padding:1px 3px } .chip b { display:none }
    .cal .dh { padding:6px 2px; font-size:10px; text-align:center } .cal .n { font-size:11px } .cal .n span { display:none }
  }
  .barra { height:6px; border-radius:3px; background:var(--line2); margin-top:8px; overflow:hidden }
  .barra i { display:block; height:100%; background:#1f8a4c; border-radius:3px }
</style>
<div class="cab">
  <div>
    <h1>Panel de control · <?= h($MESES_L[$mes] . ' ' . $anio) ?></h1>
    <p class="sub"><?= h(strftime_es()) ?> · <?= $nClientes ?> clientes activos · <?= $total ?> obligaciones en el mes</p>
  </div>
  <span><a class="btn" href="envios.php?m=<?= h($mSel) ?>" title="Tandas de DDJJ y VEP a los clientes y resumen de cierre"><?= icono('mail', 16) ?>Envíos del mes</a>
    <a class="btn btn-sec" href="<?= $url(['m' => $d1->modify('-1 month')->format('Y-m')]) ?>">‹ <?= h(ucfirst($MESES_L[(int)$d1->modify('-1 month')->format('n')])) ?></a>
    <?php if (!$esActual): ?><a class="btn btn-sec" href="<?= $url(['m' => date('Y-m')]) ?>">Este mes</a><?php endif ?>
    <a class="btn btn-sec" href="<?= $url(['m' => $d1->modify('+1 month')->format('Y-m')]) ?>"><?= h(ucfirst($MESES_L[(int)$d1->modify('+1 month')->format('n')])) ?> ›</a></span>
</div>

<?php if ($fm = $_SESSION['flash_msg'] ?? ''): unset($_SESSION['flash_msg']); ?><div class="aviso ok"><?= h($fm) ?></div><?php endif ?>
<?php if ($fe = $_SESSION['flash_err'] ?? ''): unset($_SESSION['flash_err']); ?><div class="aviso error"><?= h($fe) ?></div><?php endif ?>
<?php if ($sinImp): ?><div class="aviso"><?= $sinImp ?> cliente<?= $sinImp > 1 ? 's' : '' ?> sin impuestos cargados: no aparecen en el panel. Cargalos desde la ficha de cada cliente, en "Impuestos y vencimientos".</div><?php endif ?>
<?php if ($sinFecha): ?><div class="aviso"><?= $sinFecha ?> obligaciones sin fecha porque falta cargar el calendario. <a href="vencimientos.php?anio=<?= $anio ?>">Completar el calendario <?= $anio ?></a></div><?php endif ?>

<div class="kpis">
  <div class="kpi"><div class="l">Vencidos sin presentar</div><div class="n"<?= $vencidas ? ' style="color:var(--red)"' : '' ?>><?= $vencidas ?></div>
    <div class="d<?= $vencidas ? ' rojo' : '' ?>"><?= $vencidas ? 'Revisar hoy' : 'Nada vencido' ?></div></div>
  <div class="kpi"><div class="l">Por vencer (2 días)</div><div class="n"<?= $proximas ? ' style="color:var(--amb)"' : '' ?>><?= $proximas ?></div>
    <div class="d<?= $proximas ? ' ambar' : '' ?>"><?= $proximas ? 'sin presentar todavía' : 'sin vencimientos cercanos' ?></div></div>
  <div class="kpi"><div class="l">Cumplidas del mes</div><div class="n"><?= $cumplidas ?> <span style="font-size:15px;color:var(--mut);font-weight:500">de <?= $total ?></span></div>
    <div class="barra"><i style="width:<?= $total ? round($cumplidas / $total * 100) : 0 ?>%"></i></div></div>
</div>

<div class="seccion-t"><h2>Calendario de vencimientos</h2></div>
<div class="cal">
  <?php foreach (['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'] as $dn): ?><div class="dh"><?= $dn ?></div><?php endforeach ?>
  <?php
    $ini = $d1->modify('-' . ((int)$d1->format('N') - 1) . ' days');
    $finM = $d1->modify('last day of this month'); $finM = $finM->modify('+' . (7 - (int)$finM->format('N')) . ' days');
    for ($dd = $ini; $dd <= $finM; $dd = $dd->modify('+1 day')):
      $ds = $dd->format('Y-m-d'); $fuera = substr($ds, 0, 7) !== $mSel; $grupos = $porDia[$ds] ?? [];
      $cl = ($fuera ? ' fuera' : '') . ($ds === $hoy ? ' hoy' : '') . ((int)$dd->format('N') >= 6 ? ' finde' : '') . ($ds === $dia ? ' sel' : '');
  ?>
    <?php if ($fuera): ?><div class="dd<?= $cl ?>"><div class="n"><b><?= $dd->format('j') ?></b></div></div>
    <?php else: ?>
    <a class="dd<?= $cl ?>" href="<?= $ds === $dia ? $url(['d' => null]) : $url(['d' => $ds, 'f' => 'todas']) ?>#detalle" title="<?= $ds === $dia ? 'Ver todo el mes' : 'Ver los vencimientos de este día' ?>">
      <div class="n"><b><?= $dd->format('j') ?></b><?php if ($grupos): ?><span style="font-size:11px;font-weight:500" title="Pendientes del día"><?= array_sum(array_map('count', $grupos)) ?></span><?php elseif (!empty($hechoDia[$ds])): ?><span class="listo" title="<?= (int)$hechoDia[$ds] ?> hecha(s): todo cerrado">✓</span><?php endif ?></div>
      <?php $k = 0; foreach ($grupos as $cod => $fs): if (++$k > 4) break; $e = $peor($fs); ?>
        <div class="chip <?= $CLS[$e] ?>" title="<?= h(O::nombre($cod) . ': ' . count($fs) . ' pendiente(s) · ' . $ETQ[$e]) ?>"><span><?= h(O::corto($cod)) ?></span><b><?= count($fs) ?></b></div>
      <?php endforeach ?>
      <?php if (count($grupos) > 4): ?><div class="mas">+<?= count($grupos) - 4 ?> más</div><?php endif ?>
      <?php if (!empty($avisosDia[$ds])): ?><div class="chip c-aviso" title="<?= h('Aviso: estados contables (PUB) que vencen en ' . O::AVISO_EECC_MESES . ' meses · ' . implode(', ', array_column($avisosDia[$ds], 'razon_social'))) ?>"><span>⚑ Aviso EECC</span><b><?= count($avisosDia[$ds]) ?></b></div><?php endif ?>
    </a>
    <?php endif ?>
  <?php endfor ?>
</div>
<div class="leyenda">
  <span><i style="background:#b42318"></i>Vencido sin presentar</span><span><i style="background:#dc8a1e"></i>Por vencer</span><span><i style="background:#3a78b5"></i>En fecha</span><span style="color:#1a7e44;font-weight:700">✓</span><span style="margin-left:-8px">Día cerrado</span>
  <span><i style="background:#7a4fb5"></i>Aviso EECC (vence en <?= O::AVISO_EECC_MESES ?> meses)</span>
  <span>· El calendario muestra solo lo pendiente: lo que se cierra deja de aparecer. Tocá un día para ver todo su detalle abajo.</span>
</div>
<?php $avLista = array_merge(...array_values($dia !== '' ? array_intersect_key($avisosDia, [$dia => 1]) : $avisosDia)); if ($avLista): ?>
<div class="avisos-eecc">
  <div class="tit">⚑ Avisos · estados contables (PUB) que vencen en <?= O::AVISO_EECC_MESES ?> meses</div>
  <?php foreach ($avLista as $a): ?>
    <div class="it"><a href="cliente.php?id=<?= (int)$a['id'] ?>#impuestos"><b><?= h($a['razon_social']) ?></b></a> <span class="cuit"><?= h(fmt_cuit($a['cuit'])) ?></span>
      — balance al <?= h(date('d/m/Y', strtotime($a['cierre']))) ?>, vence el <b><?= h(date('d/m/Y', strtotime($a['fecha']))) ?></b></div>
  <?php endforeach ?>
</div>
<?php endif ?>

<div class="seccion-t" id="detalle"><h2>Detalle<?= $dia !== '' ? ' del ' . h((int)substr($dia, 8, 2) . ' de ' . $MESES_L[(int)substr($dia, 5, 2)]) : ' del mes' ?></h2>
  <?php if ($dia !== ''): ?><a href="<?= $url(['d' => null]) ?>#detalle" style="font-size:13px">✕ Ver todo el mes</a><?php endif ?></div>
<div class="tabla">
  <form method="get" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;padding:14px 16px;border-bottom:1px solid var(--line)">
    <div style="display:flex;flex-wrap:wrap;gap:6px">
      <?php $baseDia = $dia !== '' ? array_filter($todas, fn($f) => $f['fecha'] === $dia) : $todas;
        foreach ($filtros as $k => [$lbl, $fn]): $n = count(array_filter($baseDia, $fn)); ?>
        <a href="<?= $url(['f' => $k]) ?>#detalle" class="btn <?= $filtro === $k ? '' : 'btn-sec' ?>" style="min-height:34px;padding:0 13px"><?= h($lbl) ?> <span style="opacity:.75;font-weight:500"><?= $n ?></span></a>
      <?php endforeach ?>
    </div>
    <input type="hidden" name="m" value="<?= h($mSel) ?>"><input type="hidden" name="f" value="<?= h($filtro) ?>"><?php if ($dia !== ''): ?><input type="hidden" name="d" value="<?= h($dia) ?>"><?php endif ?>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <select name="imp" onchange="this.form.submit()" style="padding:8px;border:1px solid #c9d2dc;border-radius:8px" aria-label="Impuesto">
        <option value="">Todos los impuestos</option>
        <?php foreach (array_merge(array_keys(O::catalogo()), array_keys(TM\Sueldos::HITOS)) as $k): if (!in_array($k, $impsMes, true)) continue; ?><option value="<?= $k ?>"<?= $imp === $k ? ' selected' : '' ?>><?= h(O::corto($k)) ?></option><?php endforeach ?>
      </select>
      <label style="display:flex;align-items:center;gap:8px;border:1px solid #c9d2dc;border-radius:8px;padding:0 10px;min-width:240px;background:#fff">
        <?= icono('buscar', 16) ?><input name="q" value="<?= h($q) ?>" placeholder="Buscar por nombre o CUIT" aria-label="Buscar cliente" style="border:0;outline:none;flex:1;margin:0;padding:8px 0">
      </label>
    </div>
  </form>
  <div class="scroll">
  <table>
    <thead><tr><th>Cliente</th><th>Impuesto</th><th>Período</th><th>Vencimiento</th><th>Estado</th><th style="text-align:center">Presentado</th><th>Liquidado por</th></tr></thead>
    <tbody>
    <?php foreach ($lista as $f): [$cls, $txt] = $ESTADO[$f['estado']]; $p = $f['presentacion']; $pago = O::esPago($f['codigo']);
      $esSue = TM\Sueldos::es($f['codigo']);
      if ($f['estado'] === 'cumplida') $txt = $esSue ? TM\Sueldos::hecho($f['codigo']) : ($pago ? 'Pagado' : 'Presentado'); ?>
      <tr>
        <td><a class="fila-link" href="cliente.php?id=<?= (int)$f['id'] ?>#impuestos"><?= h($f['razon_social']) ?></a><div class="cuit"><?= h(fmt_cuit($f['cuit'])) ?></div></td>
        <td><?= h(O::corto($f['codigo'])) ?><div class="cuit"><?= h(O::organismo($f['codigo'])) ?></div></td>
        <td><?= $f['codigo'] === 'EECC_PUB' ? ($f['fecha'] ? 'Balance ' . h(O::etiquetaPeriodo($f['periodo'])) : '<span class="cuit">Falta la fecha de balance</span>') : h(O::etiquetaPeriodo($f['periodo'])) ?></td>
        <td class="t-vence"><?php if ($f['fecha']): ?><b<?= $f['estado'] === 'vencida' ? ' style="color:var(--red)"' : '' ?>><?= h(date('d/m/Y', strtotime($f['fecha']))) ?></b>
<?php if (!empty($f['inicio'])): ?><div class="cuit">desde el <?= h(date('d/m', strtotime($f['inicio']))) ?></div><?php endif ?>
          <div class="cuit"><?php $dd = (int)round((strtotime($f['fecha']) - strtotime($hoy)) / 86400); echo $f['estado'] === 'cumplida' ? '' : ($dd === 0 ? 'hoy' : ($dd > 0 ? "en $dd días" : 'hace ' . -$dd . ' días')); ?></div>
          <?php else: ?><span class="tag t-mut">sin fecha</span><?php endif ?></td>
        <td><span class="tag <?= $cls ?>"><?= h($txt) ?></span></td>
        <td class="t-pres"><?php $auto = $p && ($p['origen'] ?? 'manual') !== 'manual'; $debito = $f['estado'] === 'programado' || ($p && ($p['origen'] ?? '') === 'Débito automático');
            $drive = $esSue && $p && str_contains((string)($p['origen'] ?? ''), 'en Drive'); ?>
          <form method="post" action="cliente.php"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="cliente_id" value="<?= (int)$f['id'] ?>">
            <input type="hidden" name="volver" value="tablero"><input type="hidden" name="m" value="<?= h($mSel) ?>"><input type="hidden" name="f" value="<?= h($filtro) ?>"><input type="hidden" name="d" value="<?= h($dia) ?>">
            <input type="hidden" name="codigo" value="<?= h($f['codigo']) ?>"><input type="hidden" name="periodo" value="<?= h($f['periodo']) ?>">
            <input type="hidden" name="fecha" value="<?= $hoy ?>"><input type="hidden" name="accion" value="">
            <label class="chk" title="<?= $debito ? 'Débito automático' : ($drive ? $p['origen'] : ($p ? 'Desmarcar' : 'Marcar como ' . ($esSue ? mb_strtolower(TM\Sueldos::hecho($f['codigo'])) : ($pago ? 'pagado' : 'presentado')) . ' hoy')) ?>">
              <input type="checkbox"<?= $p || $debito ? ' checked' : '' ?><?= !$puede || $debito || $drive ? ' disabled' : '' ?>
                onchange="if(!this.checked && <?= $auto ? 'true' : 'false' ?> && !confirm('Esta presentación se cargó sola desde un archivo. ¿Desmarcarla igual?')){this.checked=true;return;}this.form.accion.value=this.checked?'marcar':'desmarcar';this.form.submit()">
              <?php if ($p && !$debito && $p['fecha']): ?><span><?= h(date('d/m/Y', strtotime($p['fecha']))) ?></span><?php elseif ($drive): ?><span><?= h($p['origen']) ?></span><?php endif ?>
            </label></form></td>
        <td class="t-quien"><?php if ($debito): ?><span class="cuit">Débito automático</span>
          <?php elseif ($puede): ?>
          <form method="post" action="cliente.php"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="cliente_id" value="<?= (int)$f['id'] ?>">
            <input type="hidden" name="volver" value="tablero"><input type="hidden" name="m" value="<?= h($mSel) ?>"><input type="hidden" name="f" value="<?= h($filtro) ?>"><input type="hidden" name="d" value="<?= h($dia) ?>">
            <input type="hidden" name="codigo" value="<?= h($f['codigo']) ?>"><input type="hidden" name="periodo" value="<?= h($f['periodo']) ?>"><input type="hidden" name="accion" value="liquidador">
            <select name="liquidador" onchange="this.form.submit()" class="sel-liq<?= $f['liquidador_id'] ? '' : ' vacio' ?>">
              <option value="">—</option>
              <?php foreach ($estudio as $us): ?><option value="<?= (int)$us['id'] ?>"<?= (int)$us['id'] === $f['liquidador_id'] ? ' selected' : '' ?>><?= h($us['nombre']) ?></option><?php endforeach ?>
            </select></form>
          <?php else: ?><?= h($nomUs[$f['liquidador_id']] ?? '') ?><?php endif ?></td>
      </tr>
    <?php endforeach ?>
    <?php if (!$lista): ?><tr><td colspan="7" style="color:var(--mut);padding:28px;text-align:center">
      <?= $todas ? 'Nada para mostrar con este filtro.' : ($nClientes ? 'No hay vencimientos este mes: cargá los impuestos de cada cliente y el <a href="vencimientos.php">calendario</a>.' : 'Todavía no hay clientes. <a href="clientes.php">Agregá el primero</a>.') ?></td></tr><?php endif ?>
    </tbody>
  </table>
  </div>
  <div class="nota" style="padding:12px 16px;margin:0;border-top:1px solid var(--line)">Ordenado por urgencia: vencidos, por vencer (hasta 2 días antes), sin fecha y después por fecha. Tildá la casilla para marcar la obligación como presentada con la fecha de hoy; destildala para volverla a no presentada. Las DDJJ, acuses y VEP que están en las carpetas de comprobantes se marcan solos al sincronizar. Importes, pagos y deuda están en la ficha de cada cliente.</div>
</div>
<?php layout_bottom();

function strftime_es(): string
{
    $d = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $m = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return ucfirst($d[(int)date('w')]) . ' ' . date('j') . ' de ' . $m[(int)date('n')];
}
