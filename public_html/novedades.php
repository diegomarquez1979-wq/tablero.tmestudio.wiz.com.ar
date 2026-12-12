<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Novedades;

$user = Auth::require();
if (Auth::esCliente($user)) { header('Location: panel.php'); exit; }

// La campanita avisa que se abrieron las novedades
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    Novedades::marcarVistas((int)$user['uid']);
    header('Content-Type: application/json');
    exit('{"ok":true}');
}

$vista = Novedades::vista((int)$user['uid']);
Novedades::marcarVistas((int)$user['uid']);
$MESES = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

layout_top('Novedades', $user); ?>
<style>
  .nov { max-width:820px }
  .nov-v { background:#fff; border:1px solid var(--line); border-radius:var(--r); padding:16px 20px; margin-bottom:12px }
  .nov-v h2 { margin:0 0 2px; font-size:17px; display:flex; gap:10px; align-items:center; flex-wrap:wrap }
  .nov-v .f { color:var(--mut); font-size:13px }
  .nov-v ul { margin:10px 0 0; padding-left:20px; line-height:1.55 }
  .nov-v li { margin-bottom:4px }
</style>
<div class="nov">
  <h1 style="margin-bottom:4px">Novedades del tablero</h1>
  <p class="nota" style="margin-top:0">Versión actual: <b><?= h(Novedades::actual()) ?></b>. Lo que se fue sumando en cada versión, de la más nueva a la más vieja.</p>
  <?php foreach (Novedades::LISTA as [$ver, $fecha, $titulo, $items]): $nueva = $vista === null || version_compare($ver, (string)$vista, '>'); $d = strtotime($fecha); ?>
  <div class="nov-v">
    <h2>Versión <?= h($ver) ?> · <?= h($titulo) ?><?php if ($nueva): ?> <span class="tag t-blue">Nueva</span><?php endif ?></h2>
    <div class="f"><?= (int)date('j', $d) ?> de <?= $MESES[(int)date('n', $d)] ?> de <?= date('Y', $d) ?></div>
    <ul><?php foreach ($items as $it): ?><li><?= h($it) ?></li><?php endforeach ?></ul>
  </div>
  <?php endforeach ?>
</div>
<?php layout_bottom();
