<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Campana;
use TM\Obligaciones as O;

// Pestañas «Vencimientos» y «Actividad» de la campanita: se cargan al abrir la página, sin demorarla.
$user = Auth::require();
if (Auth::esCliente($user)) { http_response_code(403); exit; }
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    Campana::marcarActividadVista((int)$user['uid']);
    header('Content-Type: application/json');
    exit('{"ok":true}');
}

$v = Campana::vencimientos();
$act = Campana::actividad();
$nuevas = Campana::actividadNueva((int)$user['uid'], $act);
$hoy = date('Y-m-d');
$cuando = function (string $dt) use ($hoy): string {
    $d = substr($dt, 0, 10);
    if ($d === $hoy) return 'hoy ' . substr($dt, 11, 5);
    if ($d === date('Y-m-d', strtotime('-1 day'))) return 'ayer ' . substr($dt, 11, 5);
    return date('d/m H:i', strtotime($dt));
};
$fila = function (array $f, string $extra) { ?>
  <a class="cv" href="cliente.php?id=<?= (int)$f['cliente_id'] ?>#impuestos">
    <b><?= h($f['impuesto']) ?> <span class="per"><?= h(O::etiquetaPeriodo($f['periodo'])) ?></span></b>
    <span class="cl"><?= h($f['cliente']) ?></span>
    <span class="f"><?= $extra ?></span>
  </a>
<?php };

ob_start(); ?>
<div data-tab="venc">
  <?php if (!$v['hoy'] && !$v['vencidas']): ?><p class="vacio">No hay vencimientos de hoy ni vencidos sin cerrar.</p><?php endif ?>
  <?php if ($v['hoy']): ?><div class="sub">Vencen hoy · <?= count($v['hoy']) ?></div>
    <?php foreach ($v['hoy'] as $f) $fila($f, '<span class="tg t-hoy">Hoy</span>' . ($f['responsable'] ? ' · ' . h($f['responsable']) : ' · sin responsable')) ?><?php endif ?>
  <?php if ($v['vencidas']): ?><div class="sub">Vencidos sin cerrar · <?= count($v['vencidas']) ?></div>
    <?php foreach ($v['vencidas'] as $f) $fila($f, '<span class="tg t-venc">Venció el ' . h(date('d/m', strtotime($f['fecha']))) . '</span>' . ($f['responsable'] ? ' · ' . h($f['responsable']) : ' · sin responsable')) ?><?php endif ?>
</div>
<div data-tab="act" hidden>
  <?php if (!$act): ?><p class="vacio">Nadie cerró actividades en los últimos 7 días.</p><?php endif ?>
  <?php foreach ($act as $a) $fila($a, '<span class="tg t-ok">✓ ' . h($a['usuario']) . '</span> · ' . h($cuando($a['registrado']))) ?>
</div>
<?php
$html = ob_get_clean();
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['venc' => count($v['hoy']) + count($v['vencidas']), 'hoy' => count($v['hoy']), 'act' => count($act), 'nuevas' => $nuevas, 'html' => $html], JSON_UNESCAPED_UNICODE);
