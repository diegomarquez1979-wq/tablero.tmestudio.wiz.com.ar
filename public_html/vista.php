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
  .vc-tabla td, .vc-tabla th { vertical-align:middle }
  .vc-tabla form { margin:0 }
  .vc-link { background:none; border:0; padding:0; color:var(--acc); font:inherit; font-weight:600; cursor:pointer; white-space:nowrap; display:inline-flex; align-items:center; gap:5px }
  .vc-link:hover { text-decoration:underline }
</style>
<h1 style="margin-bottom:4px">Vista cliente</h1>
<p class="nota" style="margin-top:0">Elegí un cliente para ver el portal exactamente como lo ve él con su acceso: su resumen, su facturación, su situación fiscal y las cuentas vinculadas que puede seleccionar. Mientras estés en la vista no se puede modificar nada; para volver usá el botón de la barra de arriba.</p>
<?php if (!empty($err)): ?><div class="aviso error"><?= h($err) ?></div><?php endif ?>
<form method="get" style="margin:12px 0 0;max-width:420px"><input name="q" value="<?= h($q) ?>" placeholder="Buscar por nombre o CUIT" autofocus style="width:100%;padding:9px 12px;border:1px solid var(--line);border-radius:8px"></form>
<div class="tabla" style="margin-top:14px">
<table class="vc-tabla">
  <thead><tr><th>Cliente</th><th>CUIT</th><th>Acceso al portal</th><th>Último ingreso</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($clientes as $c): ?>
    <tr>
      <td><b><?= h($c['razon_social']) ?></b></td>
      <td class="cuit"><?= h(fmt_cuit($c['cuit'])) ?><?= copiar_cuit($c['cuit']) ?></td>
      <td><?= $c['email'] ? h($c['email']) : '<span style="color:var(--amb)">sin acceso</span>' ?></td>
      <td><?= $c['email'] ? ($c['ultimo_login'] ? h(date('d/m/Y H:i', strtotime($c['ultimo_login']))) : '<span style="color:var(--mut)">todavía no entró</span>') : '—' ?></td>
      <td style="text-align:right"><form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="cliente_id" value="<?= (int)$c['id'] ?>">
        <button name="accion" value="entrar" class="vc-link"><?= icono('ojo', 15) ?>Ver como cliente</button></form></td>
    </tr>
  <?php endforeach ?>
  <?php if (!$clientes): ?><tr><td colspan="5" style="color:var(--mut)">No hay clientes que coincidan con «<?= h($q) ?>».</td></tr><?php endif ?>
  </tbody>
</table>
</div>
<?php layout_bottom();
