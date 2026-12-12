<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\SyncDfe;

$user = Auth::require();
if (!modulo_dfe()) { header('Location: index.php'); exit; }
$resultado = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $user['rol'] !== 'lectura') {
    Auth::checkCsrf();
    @set_time_limit(120);
    $resultado = SyncDfe::run(8);   // tandas chicas por el límite de tiempo del hosting
}

layout_top('Sincronizar', $user); ?>
<h1>Sincronizar Domicilio Fiscal Electrónico</h1>
<p style="color:var(--mut)">La revisión corre sola con la tarea programada (cron). Desde acá podés forzarla: procesa de a 8 clientes, empezando por los revisados hace más tiempo.</p>

<?php if ($resultado): ?>
  <div class="aviso">
    <b><?= (int)$resultado['procesados'] ?> clientes revisados, <?= (int)$resultado['nuevas'] ?> comunicaciones nuevas.</b>
    <?= $resultado['pendientes'] ? ' Quedan ' . (int)$resultado['pendientes'] . ' clientes por revisar.' : ' Todos los clientes al día.' ?>
    <ul><?php foreach ($resultado['lineas'] as $l): ?><li><?= h($l) ?></li><?php endforeach ?></ul>
  </div>
<?php endif ?>

<?php if ($user['rol'] !== 'lectura'): ?>
<form method="post">
  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
  <button type="submit"><?= $resultado && $resultado['pendientes'] ? 'Seguir con los siguientes' : 'Sincronizar ahora' ?></button>
  <a href="index.php" class="btn btn-sec" style="margin-left:8px">Volver al tablero</a>
</form>
<?php endif ?>
<?php layout_bottom();
