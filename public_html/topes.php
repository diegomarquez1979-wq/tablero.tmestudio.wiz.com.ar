<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Comprobantes;

$user = Auth::require();
Comprobantes::asegurarTablas();
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $user['rol'] === 'admin') {
    Auth::checkCsrf();
    $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['vigente_desde'] ?? '') ? $_POST['vigente_desde'] : date('Y-m-d');
    foreach ($_POST['tope'] ?? [] as $cat => $valor) {
        $v = (float)str_replace(',', '.', str_replace('.', '', (string)$valor));
        if (preg_match('/^[A-K]$/', $cat) && $v > 0) {
            Db::exec('REPLACE INTO mono_topes (categoria, tope_anual, vigente_desde) VALUES (?,?,?)', [$cat, $v, $desde]);
        }
    }
    $msg = 'Topes actualizados.';
}

$topes = Db::all('SELECT * FROM mono_topes ORDER BY categoria');
layout_top('Topes monotributo', $user); ?>
<h1>Topes de monotributo</h1>
<p style="color:var(--mut)">Ingresos brutos anuales máximos por categoría. ARCA los actualiza en febrero y agosto: cuando cambien, cargá los nuevos valores acá.</p>
<?php if ($msg): ?><div class="aviso"><?= h($msg) ?></div><?php endif ?>
<form method="post" style="max-width:520px">
  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
  <table>
    <thead><tr><th>Categoría</th><th class="num">Tope anual ($)</th></tr></thead>
    <tbody>
    <?php foreach ($topes as $t): ?>
      <tr><td><b><?= h($t['categoria']) ?></b></td>
        <td class="num"><input name="tope[<?= h($t['categoria']) ?>]" value="<?= h(number_format((float)$t['tope_anual'], 2, ',', '.')) ?>" <?= $user['rol'] !== 'admin' ? 'readonly' : '' ?> style="padding:6px;text-align:right;width:180px"></td></tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php if ($user['rol'] === 'admin'): ?>
  <p><label>Vigentes desde<br><input type="date" name="vigente_desde" value="<?= h($topes[0]['vigente_desde'] ?? date('Y-m-d')) ?>" style="padding:6px"></label></p>
  <button type="submit">Guardar topes</button>
  <?php endif ?>
</form>
<?php layout_bottom();
