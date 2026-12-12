<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\GoogleAuth;
use TM\Acceso;

Auth::start();
Acceso::asegurarTablas();
$error = $_SESSION['login_error'] ?? '';
unset($_SESSION['login_error']);

$info = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'link') {
    try { Acceso::enviarLink((string)($_POST['email'] ?? '')); } catch (Throwable $e) { /* no revelar */ }
    $info = 'Si el email está habilitado, te llegará un link de ingreso en unos minutos. Revisá también la carpeta de spam.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::login(trim($_POST['email'] ?? ''), $_POST['password'] ?? '')) { header('Location: index.php'); exit; }
    $error = 'Usuario o contraseña incorrectos';
}
$google = GoogleAuth::configurado();
layout_top('Ingresar'); ?>
<div class="card" style="max-width:400px;margin:48px auto;padding:28px">
  <h1>Ingresar</h1>
  <p class="sub" style="margin-bottom:20px">Dashboard impositivo de TM Estudio</p>
  <?php if ($info): ?><p class="aviso" style="background:#ecfdf3;border-color:#abefc6"><?= h($info) ?></p><?php endif ?>
  <?php if ($error): ?><p class="aviso" style="background:#fef3f2;border-color:#fecdca"><?= h($error) ?></p><?php endif ?>

  <?php if ($google): ?>
    <a href="login-google.php" class="btn btn-sec" style="display:flex;width:100%;align-items:center;justify-content:center;gap:10px;background:#fff;color:#1f1f1f;border:1px solid #c9d2dc;padding:10px 14px;font-weight:600">
      <svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true"><path fill="#FFC107" d="M43.6 20.5H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.8 1.2 7.9 3l5.7-5.7C34 6.1 29.3 4 24 4 12.9 4 4 12.9 4 24s8.9 20 20 20 20-8.9 20-20c0-1.3-.1-2.4-.4-3.5z"/><path fill="#FF3D00" d="m6.3 14.7 6.6 4.8C14.7 15.1 19 12 24 12c3.1 0 5.8 1.2 7.9 3l5.7-5.7C34 6.1 29.3 4 24 4 16.3 4 9.7 8.3 6.3 14.7z"/><path fill="#4CAF50" d="M24 44c5.2 0 9.9-2 13.4-5.2l-6.2-5.2C29.2 35.1 26.7 36 24 36c-5.2 0-9.6-3.3-11.3-8l-6.5 5C9.5 39.6 16.2 44 24 44z"/><path fill="#1976D2" d="M43.6 20.5H42V20H24v8h11.3c-.8 2.2-2.2 4.2-4.1 5.6l6.2 5.2C37 39.2 44 34 44 24c0-1.3-.1-2.4-.4-3.5z"/></svg>
      Ingresar con Google
    </a>
    <p style="text-align:center;color:var(--mut);font-size:13px;margin:16px 0 8px">o con contraseña</p>
  <?php endif ?>

  <form method="post">
    <p><label>Email<br><input name="email" type="email" required style="width:100%;padding:8px;box-sizing:border-box"></label></p>
    <p><label>Contraseña<br><input name="password" type="password" required style="width:100%;padding:8px;box-sizing:border-box"></label></p>
    <button type="submit" style="width:100%" <?= $google ? 'class="btn-sec"' : '' ?>>Entrar</button>
  </form>

  <details style="margin-top:18px;border-top:1px solid var(--line);padding-top:14px">
    <summary style="cursor:pointer;color:var(--acc);font-weight:600">¿Sos cliente? Recibí un link de ingreso por mail</summary>
    <form method="post" style="margin-top:10px">
      <input type="hidden" name="accion" value="link">
      <p><label>Tu email<br><input name="email" type="email" required style="width:100%;padding:8px;box-sizing:border-box"></label></p>
      <button type="submit" class="btn-sec" style="width:100%">Enviarme el link</button>
    </form>
  </details>
</div>
<?php layout_bottom();
