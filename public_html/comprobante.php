<?php
declare(strict_types=1);
/**
 * Abre un comprobante (DDJJ, acuse, VEP) guardado en las carpetas de Drive del cliente.
 * Las carpetas sólo están compartidas con la cuenta del dashboard: el archivo se trae por la API y se entrega acá,
 * siempre que quien lo pide pueda ver a ese cliente.
 */
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';

use TM\Acceso;
use TM\Auth;
use TM\Db;
use TM\Drive;

$user = Auth::require();
$fid = (string)($_GET['f'] ?? '');
$no = function (int $code, string $msg) { http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); exit($msg); };
if (!preg_match('/^[A-Za-z0-9_-]{10,100}$/', $fid)) $no(400, 'Comprobante inválido.');

$f = Db::one("SELECT file_id, nombre, cliente_id FROM drive_archivos WHERE file_id=? AND estado='ok'", [$fid]);
if (!$f || !$f['cliente_id']) $no(404, 'No se encontró el comprobante.');
// Un cliente (o el estudio en vista cliente) sólo abre comprobantes de sus cuentas
if (Auth::esCliente($user) && !in_array((int)$f['cliente_id'], Acceso::visibles($user), true)) $no(404, 'No se encontró el comprobante.');

try {
    $bytes = Drive::descargar(['id' => $f['file_id'], 'name' => $f['nombre'], 'mimeType' => 'application/pdf']);
} catch (Throwable $e) {
    $no(502, 'No se pudo traer el archivo de Drive: ' . $e->getMessage());
}
if (!str_starts_with(ltrim(substr($bytes, 0, 20)), '%PDF')) $no(415, 'El archivo no es un PDF.');

$nombre = preg_replace('/[^\w.\- ]/u', '_', (string)$f['nombre']);
header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: inline; filename="' . $nombre . '"');
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
echo $bytes;
