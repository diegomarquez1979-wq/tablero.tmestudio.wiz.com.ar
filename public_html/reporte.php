<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';

use TM\Auth;
use TM\Db;
use TM\Reporte;

$user = Auth::require();
TM\Acceso::asegurarTablas();
$id = TM\Acceso::clienteVisible($user, (int)($_GET['id'] ?? $_POST['id'] ?? 0));

// Resumen impositivo (mismo diseño que la planilla); si el cliente no tiene, el reporte detallado
$periodo = preg_match('/^\d{6}$/', (string)($_GET['p'] ?? $_POST['p'] ?? '')) ? (string)($_GET['p'] ?? $_POST['p']) : null;
$generar = function () use ($id, $periodo): array {
    if (empty($_GET['detallado'])) return TM\ResumenPdf::generar($id, $periodo);
    return Reporte::generar($id);
};

// Descargar
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rep = $generar();
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (isset($_GET['ver']) ? 'inline' : 'attachment') . '; filename="' . $rep['nombre'] . '"');
    header('Content-Length: ' . strlen($rep['pdf']));
    echo $rep['pdf'];
    exit;
}

// Enviar por mail
Auth::checkCsrf();
if (!TM\Acceso::puedeEditar($user)) { http_response_code(403); exit('Sin permiso.'); }
$para = array_values(array_filter(array_map('trim', preg_split('/[,;]/', (string)($_POST['para'] ?? '')))));
$validos = array_filter($para, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
$volver = function (string $k, string $msg) use ($id): never {
    $_SESSION['flash_' . $k] = $msg;
    header('Location: cliente.php?id=' . $id . '#reporte');
    exit;
};
if (!$para || count($validos) !== count($para) || count($para) > 5) $volver('err', 'Revisá los emails (hasta 5, separados por coma).');

$de = TM\Correo::remitente();
$mensaje = trim((string)($_POST['mensaje'] ?? '')) ?: "Hola,\n\nTe enviamos adjunto tu resumen impositivo.\n\nSaludos,\nTablado Marquez · Estudio Contable";

try {
    $rep = $generar();
    $asunto = isset($rep['etiqueta']) ? 'Resumen impositivo ' . $rep['etiqueta'] . ' - ' . $rep['cliente']['razon_social'] : null;
    Reporte::enviar($rep, implode(', ', $para), $de, $mensaje, $asunto);
    if (!empty($_POST['guardar_email'])) Db::exec('UPDATE clientes SET email=? WHERE id=?', [implode(', ', $para), $id]);
    Db::log('reporte_mail', $id, true, 'Enviado a ' . implode(', ', $para) . ' por ' . $user['nombre']);
    $volver('msg', 'Reporte enviado a ' . implode(', ', $para) . '.');
} catch (Throwable $e) {
    Db::log('reporte_mail', $id, false, $e->getMessage());
    $volver('err', $e->getMessage());
}
