<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;

$user = Auth::require();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    $acc = (string)($_POST['accion'] ?? '');
    if ($acc === 'salir') {
        $cid = Auth::salirVista();
        header('Location: ' . ($cid ? 'cliente.php?id=' . $cid : 'index.php'));
        exit;
    }
    if ($acc === 'entrar') {
        try {
            Auth::entrarVista((int)($_POST['cliente_id'] ?? 0));
            header('Location: panel.php');
            exit;
        } catch (Throwable $e) { $err = $e->getMessage(); }
    }
}

// En vista (o si entra un cliente de verdad) esta página no tiene nada que elegir
if (Auth::esCliente($user)) { header('Location: panel.php'); exit; }

$q = trim((string)($_GET['q'] ?? ''));
$clientes = Db::all("SELECT c.id, c.razon_social, c.cuit, u.email, u.ultimo_login
                     FROM clientes c LEFT JOIN usuarios u ON u.cliente_id=c.id AND u.rol='cliente' AND u.activo=1
                     WHERE c.activo=1 ORDER BY c.razon_social");
if ($q !== '') {
    $qq = mb_strtolower($q); $qd = preg_replace('/\D/', '', $q);
    $clientes = array_values(array_filter($clientes, fn($c) => str_contains(mb_strtolower($c['razon_social']), $qq) || ($qd !== '' && str_contains($c['cuit'], $qd))));
}
$csrf = h($_SESSION['csrf']);

layout_top('Vista cliente', $user); ?>
<style>
  .vc-lista { display:grid; grid-template-columns:repeat(auto-fill, minmax(300px, 1fr)); gap:10px; margin-top:14px }
  .vc-item { display:flex; align-items:center; gap:12px; background:#fff; border:1px solid var(--line); border-radius:var(--r); padding:12px 14px }
  .vc-item form { margin-left:auto }
  .vc-item .avatar { flex:none }
  .vc-item small { color:var(--mut); display:block; line-height:1.35 }
</style>
<h1 style="margin-bottom:4px">Vista cliente</h1>
<p class="nota" style="margin-top:0">Elegí un cliente para ver el portal exactamente como lo ve él con su acceso: su resumen, su facturación, su situación fiscal y las cuentas vinculadas que puede seleccionar. Mientras estés en la vista no se puede modificar nada; para volver usá el botón de la barra de arriba.</p>
<?php if (!empty($err)): ?><div class="aviso error"><?= h($err) ?></div><?php endif ?>
<form method="get" style="margin:12px 0 0;max-width:420px"><input name="q" value="<?= h($q) ?>" placeholder="Buscar por nombre o CUIT" autofocus style="width:100%;padding:9px 12px;border:1px solid var(--line);border-radius:8px"></form>
<div class="vc-lista">
  <?php foreach ($clientes as $c): ?>
  <div class="vc-item">
    <span class="avatar"><?= h(iniciales((string)$c['razon_social'])) ?></span>
    <div style="min-width:0"><b><?= h($c['razon_social']) ?></b>
      <small><?= h(fmt_cuit($c['cuit'])) ?> · <?= $c['email'] ? h($c['email']) . ($c['ultimo_login'] ? ' · entró el ' . h(date('d/m/Y', strtotime($c['ultimo_login']))) : ' · todavía no entró') : '<span style="color:var(--amb)">sin acceso al portal</span>' ?></small></div>
    <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="cliente_id" value="<?= (int)$c['id'] ?>">
      <button name="accion" value="entrar" class="btn-sec" style="white-space:nowrap">Ver como cliente</button></form>
  </div>
  <?php endforeach ?>
  <?php if (!$clientes): ?><p class="nota">No hay clientes que coincidan con «<?= h($q) ?>».</p><?php endif ?>
</div>
<?php layout_bottom();
