<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';

use TM\Auth;
use TM\Db;
use TM\GoogleAuth;

Auth::start();
GoogleAuth::asegurarTablas();

$volver = function (string $msg): never {
    $_SESSION['login_error'] = $msg;
    header('Location: login.php');
    exit;
};

if (!GoogleAuth::configurado()) $volver('El ingreso con Google todavía no está configurado.');

// 1) Ida: mandar a Google
if (!isset($_GET['code']) && !isset($_GET['error'])) {
    $_SESSION['g_state'] = bin2hex(random_bytes(16));
    $_SESSION['g_nonce'] = bin2hex(random_bytes(16));
    header('Location: ' . GoogleAuth::urlIngreso($_SESSION['g_state'], $_SESSION['g_nonce']));
    exit;
}

// 2) Vuelta desde Google
if (isset($_GET['error'])) $volver('Se canceló el ingreso con Google.');
$state = $_SESSION['g_state'] ?? '';
$nonce = $_SESSION['g_nonce'] ?? '';
unset($_SESSION['g_state'], $_SESSION['g_nonce']);
if ($state === '' || !hash_equals($state, (string)($_GET['state'] ?? ''))) $volver('La sesión de ingreso venció. Probá de nuevo.');

try {
    $g = GoogleAuth::validarCodigo((string)$_GET['code'], $nonce);
} catch (Throwable $e) {
    Db::log('login_google', null, false, $e->getMessage());
    $volver('No se pudo validar el ingreso con Google.');
}

if (!Auth::loginGoogle($g['email'])) {
    Db::log('login_google', null, false, 'Email no habilitado: ' . $g['email']);
    $volver("La cuenta {$g['email']} no está habilitada para ingresar. Pedile al administrador que la dé de alta.");
}

Db::log('login_google', null, true, $g['email']);
header('Location: index.php');
