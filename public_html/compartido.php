<?php
declare(strict_types=1);
/**
 * PDF del resumen impositivo compartido por link (WhatsApp): no pide ingresar, pero el link va firmado y vence.
 * compartido.php?c=ID&p=AAAAMM&v=VENCE(unix)&t=FIRMA
 */
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';

$c = (int)($_GET['c'] ?? 0);
$p = preg_match('/^\d{6}$/', (string)($_GET['p'] ?? '')) ? (string)$_GET['p'] : '';
$v = (int)($_GET['v'] ?? 0);
$t = (string)($_GET['t'] ?? '');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
if (!$c || $p === '' || !hash_equals(TM\Crypto::firmar("resumen|$c|$p|$v"), $t)) { http_response_code(404); exit('Link inválido.'); }
if ($v < time()) { http_response_code(410); exit('Este link venció. Pedile al estudio que te lo vuelva a mandar, o entrá a tu portal.'); }
try {
    $rep = TM\ResumenPdf::generar($c, $p);
} catch (Throwable $e) { http_response_code(404); exit('No se encontró el resumen.'); }
TM\Db::log('resumen_compartido', $c, true, 'Se abrió el PDF compartido del resumen ' . $p);
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $rep['nombre'] . '"');
header('Content-Length: ' . strlen($rep['pdf']));
header('Cache-Control: private, no-store');
echo $rep['pdf'];
