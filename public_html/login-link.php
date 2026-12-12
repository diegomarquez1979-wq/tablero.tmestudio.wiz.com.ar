<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';

use TM\Acceso;
use TM\Auth;

Auth::start();
Acceso::asegurarTablas();

$u = Acceso::usarToken((string)($_GET['t'] ?? ''));
if (!$u || !Auth::loginUsuarioId((int)$u['usuario_id'])) {
    $_SESSION['login_error'] = 'El link venció o ya se usó. Pedí uno nuevo.';
    header('Location: login.php');
    exit;
}
header('Location: panel.php');
