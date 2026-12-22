<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Obligaciones as O;

$user = Auth::require();
O::asegurarTablas();
$puede = $user['rol'] === 'admin';   // cargar el calendario es tarea del administrador
$anio = max(2020, min(2100, (int)($_GET['anio'] ?? $_POST['anio'] ?? date('Y'))));
$cod = (string)($_GET['imp'] ?? $_POST['imp'] ?? 'IVA');
if (!isset(O::catalogo()[$cod]) || in_array($cod, O::POR_CLIENTE, true)) $cod = 'IVA';
$anual = O::esAnual($cod);
$msg = ''; $err = '';
$MESES_L = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

// Columnas: grupos de terminación ("0-1", "0-3", "0-9"…); en el formulario cada grupo vale para todas sus terminaciones
$expandir = function (string $g): array {
    if (!preg_match('/^(\d)(?:-(\d))?$/', $g, $m)) return [];
    return range((int)$m[1], (int)($m[2] ?? $m[1]));
};
$detalle = !empty($_GET['detalle']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $puede) {
    Auth::checkCsrf();
    try {
        if (($_POST['accion'] ?? '') === 'rapida') {
            $dias = array_fill(0, 10, 0);
            foreach ((array)($_POST['dia'] ?? []) as $g => $v) foreach ($expandir((string)$g) as $t) $dias[$t] = (int)$v;
            if (!array_filter($dias)) throw new RuntimeException('Completá al menos un día.');
            $n = O::cargaRapida($cod, $anio, $dias, (int)($_POST['mes_anual'] ?? 6));
            $msg = "Se cargaron $n fechas. Los que caían sábado o domingo pasaron al lunes: revisá los feriados y corregilos en la grilla.";
        }
        if (($_POST['accion'] ?? '') === 'grilla') {
            $n = 0;
            foreach ((array)($_POST['f'] ?? []) as $per => $ts) {
                foreach ((array)$ts as $g => $fecha) foreach ($expandir((string)$g) as $t) { O::guardarFecha($cod, (string)$per, $t, trim((string)$fecha) ?: null); $n++; }
            }
            $msg = 'Calendario guardado.';
        }
        if (($_POST['accion'] ?? '') === 'copiar') {
            // Copia los días del año anterior (mismo día del mes por terminación, tomado de enero o del mes anual)
            $prev = O::calendario($cod, $anio - 1);
            if (!$prev) throw new RuntimeException('El año ' . ($anio - 1) . ' no tiene fechas cargadas para este impuesto.');
            $dias = array_fill(0, 10, 0); $mesA = 6;
            foreach ($prev as $ts) { foreach ($ts as $t => $f) { if (!$dias[$t]) { $dias[$t] = (int)substr($f, 8, 2); $mesA = (int)substr($f, 5, 2); } } }
            $n = O::cargaRapida($cod, $anio, $dias, $mesA);
            $msg = "Se copiaron los días del año anterior ($n fechas). Revisá feriados.";
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

$cal = O::calendario($cod, $anio);
// filas de la grilla: un mes de vencimiento por fila (mensuales) o el período anual
$filas = [];
if (O::esEvento($cod)) {
    foreach ($cal as $p => $ts) $filas[] = ['per' => (string)$p, 'etq' => O::etiquetaPeriodo((string)$p), 'sub' => ''];
    if (!$filas) $filas[] = ['per' => $cod === 'RECATEG' ? $anio . 'S1' : $anio . 'A1', 'etq' => O::etiquetaPeriodo($cod === 'RECATEG' ? $anio . 'S1' : $anio . 'A1'), 'sub' => 'cargá las fechas'];
} elseif ($anual) {
    $per = (string)($anio - 1);
    if ($cod !== 'GAN_SOC') $filas[] = ['per' => $per, 'etq' => 'Período fiscal ' . $per, 'sub' => 'vence en ' . $anio];
    $otros = array_map('strval', array_keys($cal)); sort($otros);
    // Ganancias sociedades: el período es el mes de cierre del ejercicio
    foreach ($otros as $p) if ($p !== $per || $cod === 'GAN_SOC') $filas[] = ['per' => $p, 'etq' => strlen($p) === 6 ? 'Cierre ' . O::etiquetaPeriodo($p) : 'Período fiscal ' . $p, 'sub' => ''];
    if (!$filas) $filas[] = ['per' => $anio . '12', 'etq' => 'Cierre 12/' . $anio, 'sub' => 'cargá las fechas'];
} else {
    for ($m = 1; $m <= 12; $m++) {
        $per = O::periodoDeVencimiento($cod, $anio, $m);
        $filas[] = ['per' => $per, 'etq' => ucfirst($MESES_L[$m]), 'sub' => 'período ' . O::etiquetaPeriodo($per)];
    }
}
// Grupos: terminaciones contiguas con la misma fecha en todos los períodos; sin fechas, el agrupamiento habitual del impuesto
$porDefecto = match (true) {
    in_array($cod, ['IVA', 'IIBB_ARBA', 'ARBA_PERC', 'ARBA_RET', 'ARBA_RET_Q1', 'IIBB_CABA'], true) => [[0, 1], [2, 3], [4, 5], [6, 7], [8, 9]],
    in_array($cod, ['IIBB_CM'], true) => [[0, 1, 2], [3, 4, 5], [6, 7], [8, 9]],
    in_array($cod, ['MONOTRIBUTO', 'RECATEG', 'CM05', 'ARBA_ANUAL'], true) => [range(0, 9)],
    default => [[0, 1, 2, 3], [4, 5, 6], [7, 8, 9]],
};
$grupos = [];
if ($detalle) {
    foreach (range(0, 9) as $t) $grupos[] = [$t];
} elseif (!$cal) {
    $grupos = $porDefecto;
} else {
    $act = [0];
    for ($t = 1; $t <= 9; $t++) {
        $igual = true;
        foreach ($filas as $f) if (($cal[$f['per']][$t] ?? '') !== ($cal[$f['per']][$t - 1] ?? '')) { $igual = false; break; }
        if ($igual) $act[] = $t; else { $grupos[] = $act; $act = [$t]; }
    }
    $grupos[] = $act;
}
$gKey = fn(array $g) => count($g) > 1 ? $g[0] . '-' . end($g) : (string)$g[0];
$gEtq = fn(array $g) => count($g) === 10 ? 'Todas las terminaciones' : 'Term. ' . implode(', ', $g);

$cargados = Db::all('SELECT codigo, COUNT(*) AS n FROM vencimientos_calendario WHERE YEAR(fecha)=? GROUP BY codigo', [$anio]);
$cargados = array_column($cargados, 'n', 'codigo');
$enUso = array_column(Db::all('SELECT codigo, COUNT(*) AS n FROM cliente_impuestos ci JOIN clientes c ON c.id=ci.cliente_id AND c.activo=1 GROUP BY codigo'), 'n', 'codigo');
$csrf = h($_SESSION['csrf']);

layout_top('Calendario de vencimientos', $user); ?>
<style>
  .imps { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:16px }
  .imps a { padding:6px 12px; border-radius:8px; border:1px solid var(--line); background:#fff; text-decoration:none; color:var(--mut); font-size:13px; font-weight:500 }
  .imps a.on { background:var(--acc-l); color:var(--acc); border-color:#c9d9e8; font-weight:600 }
  .imps a small { opacity:.7 }
  .grilla input[type=date] { padding:4px 6px; font-size:12.5px; width:128px; border:1px solid var(--line); border-radius:6px }
  .grilla td, .grilla th { padding:6px 6px }
  .dias input { width:52px; padding:6px; text-align:center }
</style>
<div class="cab"><div>
  <h1>Calendario de vencimientos <?= $anio ?></h1>
  <p class="sub">Fechas por terminación de CUIT. Con esto el panel de control calcula qué vence cada mes para cada cliente.</p>
</div>
  <span><a class="btn btn-sec" href="?anio=<?= $anio - 1 ?>&amp;imp=<?= h($cod) ?>">‹ <?= $anio - 1 ?></a> <a class="btn btn-sec" href="?anio=<?= $anio + 1 ?>&amp;imp=<?= h($cod) ?>"><?= $anio + 1 ?> ›</a></span>
</div>
<div class="pest" style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:16px">
  <a href="index.php" style="padding:7px 14px;border-radius:8px;border:1px solid var(--line);background:#fff;text-decoration:none;color:var(--mut);font-weight:500">Volver al panel de control</a>
  <a href="vencimientos.php?anio=<?= $anio ?>" style="padding:7px 14px;border-radius:8px;border:1px solid #c9d9e8;background:var(--acc-l);text-decoration:none;color:var(--acc);font-weight:600">Fechas por terminación de CUIT</a>
</div>
<?php if ($msg): ?><div class="aviso ok"><?= h($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="aviso error"><?= h($err) ?></div><?php endif ?>

<?php $porOrg = []; foreach (O::catalogo() as $k => $def) if (!in_array($k, O::POR_CLIENTE, true)) $porOrg[$def[1]][$k] = $def; ?>
<?php foreach (O::ORGANISMOS as $org => $tit): if (empty($porOrg[$org])) continue; ?>
<div class="imps" style="align-items:center;margin-bottom:8px">
  <span style="font-size:11.5px;font-weight:700;color:var(--mut);text-transform:uppercase;letter-spacing:.04em;min-width:86px"><?= h($org === 'COMARB' ? 'Convenio' : $org) ?></span>
  <?php foreach ($porOrg[$org] as $k => $def): ?>
    <a class="<?= $k === $cod ? 'on' : '' ?>" href="?anio=<?= $anio ?>&amp;imp=<?= h($k) ?>"><?= h(O::corto($k)) ?>
      <small><?= !empty($cargados[$k]) ? '✓' : (!empty($enUso[$k]) ? '· falta' : '') ?></small></a>
  <?php endforeach ?>
</div>
<?php endforeach ?>
<div style="height:8px"></div>

<div class="card" style="margin-bottom:18px">
  <b><?= h(O::nombre($cod)) ?></b> <span class="tag t-mut"><?= h(O::catalogo()[$cod][1]) ?></span> <span class="tag t-mut"><?= O::esEvento($cod) ? 'Por fecha' : ($anual ? 'Anual' : 'Mensual') ?></span>
  <?php if (!empty($enUso[$cod])): ?><span class="tag t-blue"><?= (int)$enUso[$cod] ?> clientes</span><?php endif ?>
  <?php if ($puede && !O::esEvento($cod)): ?>
  <form method="post" style="margin-top:12px">
    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="anio" value="<?= $anio ?>"><input type="hidden" name="imp" value="<?= h($cod) ?>">
    <div class="nota" style="margin:0 0 8px">Carga rápida: poné el día de vencimiento de cada terminación de CUIT <?= $anual ? 'y el mes' : 'y se completan los 12 meses' ?>. Si cae sábado o domingo pasa al lunes; los feriados los corregís en la grilla.</div>
    <div class="dias" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end">
      <?php foreach ($grupos as $g): ?><label style="text-align:center;font-size:12px;color:var(--mut)"><?= h($gEtq($g)) ?><br><input name="dia[<?= $gKey($g) ?>]" inputmode="numeric" maxlength="2"></label><?php endforeach ?>
      <?php if ($anual): ?><label style="font-size:12px;color:var(--mut)">Mes<br><select name="mes_anual"><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>"<?= $m === 6 ? ' selected' : '' ?>><?= ucfirst($MESES_L[$m]) ?></option><?php endfor ?></select></label><?php endif ?>
      <button name="accion" value="rapida">Completar <?= $anio ?></button>
      <button name="accion" value="copiar" class="btn-sec" onclick="return confirm('Se toman los días de <?= $anio - 1 ?> y se reemplazan las fechas de <?= $anio ?>. ¿Seguir?')">Copiar días de <?= $anio - 1 ?></button>
    </div>
  </form>
  <?php endif ?>
</div>

<form method="post">
  <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="anio" value="<?= $anio ?>"><input type="hidden" name="imp" value="<?= h($cod) ?>">
  <div class="tabla"><div class="scroll">
  <table class="grilla">
    <thead><tr><th><?= $anual ? 'Período' : 'Vence en' ?></th><?php foreach ($grupos as $g): ?><th><?= h($gEtq($g)) ?></th><?php endforeach ?></tr></thead>
    <tbody>
    <?php foreach ($filas as $f): ?>
      <tr><td style="white-space:nowrap"><b><?= h($f['etq']) ?></b><div class="cuit"><?= h($f['sub']) ?></div></td>
        <?php foreach ($grupos as $g): $v = $cal[$f['per']][$g[0]] ?? ''; ?>
          <td><input type="date" name="f[<?= h($f['per']) ?>][<?= $gKey($g) ?>]" value="<?= h($v) ?>"<?= $puede ? '' : ' disabled' ?>></td>
        <?php endforeach ?></tr>
    <?php endforeach ?>
    </tbody>
  </table>
  </div></div>
  <p style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><?php if ($puede): ?><button name="accion" value="grilla">Guardar cambios</button> <span class="nota" style="margin:0">Cada fecha vale para todas las terminaciones de su columna. Dejá una celda vacía para borrarla.</span><?php endif ?>
    <span style="flex:1"></span>
    <?php if ($detalle): ?><a href="?anio=<?= $anio ?>&amp;imp=<?= h($cod) ?>">Ver agrupado</a><?php else: ?><a href="?anio=<?= $anio ?>&amp;imp=<?= h($cod) ?>&amp;detalle=1" title="Una columna por cada terminación de CUIT, para separar una que tenga fecha distinta">Ver por terminación</a><?php endif ?></p>
</form>
<?php layout_bottom();
