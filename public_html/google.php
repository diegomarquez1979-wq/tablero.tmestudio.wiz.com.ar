<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\GoogleAuth;

$user = Auth::require();
if ($user['rol'] !== 'admin') { http_response_code(403); exit('Solo administradores.'); }
GoogleAuth::asegurarTablas();
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    $id = trim($_POST['client_id'] ?? '');
    if (!str_ends_with($id, '.apps.googleusercontent.com')) {
        $msg = 'El Client ID tiene que terminar en .apps.googleusercontent.com';
    } elseif (!GoogleAuth::configurado() && trim($_POST['client_secret'] ?? '') === '') {
        $msg = 'Falta el Client Secret.';
    } else {
        GoogleAuth::guardarCredenciales($id, $_POST['client_secret'] ?? null);
        $msg = 'Configuración guardada. Probá cerrar sesión y entrar con Google.';
    }
}
layout_top('Ingreso con Google', $user); ?>
<h1>Ingreso con Google</h1>
<?php if ($msg): ?><div class="aviso"><?= h($msg) ?></div><?php endif ?>
<p>Estado: <?= GoogleAuth::configurado() ? '<span class="tag t-ok">Configurado</span>' : '<span class="tag t-mut">Sin configurar</span>' ?></p>
<p style="color:var(--mut)">En Google Cloud Console, el <b>URI de redireccionamiento autorizado</b> tiene que ser exactamente:</p>
<p><code style="background:#fff;border:1px solid var(--line);padding:6px 10px;border-radius:6px"><?= h(GoogleAuth::redirectUri()) ?></code></p>

<form method="post" style="background:#fff;border:1px solid var(--line);border-radius:8px;padding:16px;max-width:620px">
  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
  <p><label>Client ID<br><input name="client_id" required value="<?= h(GoogleAuth::clientId()) ?>" style="width:100%;padding:8px;box-sizing:border-box"></label></p>
  <p><label>Client Secret<?= GoogleAuth::configurado() ? ' (dejalo vacío para mantener el actual)' : '' ?><br><input name="client_secret" type="password" autocomplete="off" style="width:100%;padding:8px;box-sizing:border-box"></label></p>
  <p style="color:var(--mut);font-size:13px">El Client Secret se guarda cifrado en la base.</p>
  <button type="submit">Guardar</button>
</form>

<h2>Quién puede entrar</h2>
<p style="color:var(--mut)">Solo los emails dados de alta en <a href="clientes.php">Clientes › Usuarios del estudio</a>, con método de ingreso "Google" o "Google y contraseña". Una cuenta de Google que no esté en esa lista no entra.</p>
<?php layout_bottom();
