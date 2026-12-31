<?php
declare(strict_types=1);
/**
 * Resumen impositivo compartido por link (WhatsApp): no pide ingresar, pero el link va firmado y vence.
 * compartido.php?c=ID&p=AAAAMM&v=VENCE(unix)&t=FIRMA → página con el logo para la vista previa, que pasa sola al PDF (&pdf=1).
 */
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';

$c = (int)($_GET['c'] ?? 0);
$p = preg_match('/^\d{6}$/', (string)($_GET['p'] ?? '')) ? (string)$_GET['p'] : '';
$v = (int)($_GET['v'] ?? 0);
$t = (string)($_GET['t'] ?? '');
// El hosting tiene nginx con caché adelante: sin esto guardaba la página de WhatsApp (sin el PDF) y se la daba a todos
header('Cache-Control: private, no-store, no-cache, max-age=0');
header('X-Accel-Expires: 0');
header('Vary: User-Agent');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
if (!$c || $p === '' || !hash_equals(TM\Crypto::firmar("resumen|$c|$p|$v"), $t)) { http_response_code(404); exit('Link inválido: revisá que esté completo (a veces WhatsApp corta el final).'); }
if ($v < time()) { http_response_code(410); exit('Este link venció. Pedile al estudio que te lo vuelva a mandar, o entrá a tu portal.'); }
$cli = TM\Db::one('SELECT razon_social FROM clientes WHERE id=?', [$c]);
if (!$cli) { http_response_code(404); exit('No se encontró el resumen.'); }

// Con &pdf=1: el PDF. Sin él: una página mínima con el logo y el título (WhatsApp, también el de la PC y el Web, la lee
// para armar la vista previa) que en el navegador pasa sola al PDF.
if (($_GET['pdf'] ?? '') === '1') {
    try {
        $rep = TM\ResumenPdf::generar($c, $p);
    } catch (Throwable $e) {
        TM\Db::log('resumen_compartido', $c, false, 'No se pudo generar el PDF compartido del resumen ' . $p . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        http_response_code(500); exit('No se pudo generar el resumen. Avisale al estudio.');
    }
    TM\Db::log('resumen_compartido', $c, true, 'Se abrió el PDF compartido del resumen ' . $p);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $rep['nombre'] . '"');
    header('Content-Length: ' . strlen($rep['pdf']));
    echo $rep['pdf'];
    exit;
}

$host = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'clientes.tmestudio.com.ar');
$mes = mb_strtolower(TM\Resumen::mesCierre($p));
$nombre = TM\EnvioEvolucion::nombre((string)$cli['razon_social']);
$titulo = 'Resumen impositivo · cierre de ' . $mes;
$e = fn($x) => htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8');
header('Content-Type: text/html; charset=UTF-8');
?><!DOCTYPE html>
<html lang="es"><head>
<meta charset="utf-8">
<meta name="robots" content="noindex, nofollow">
<title><?= $e($titulo . ' · ' . $nombre) ?></title>
<meta property="og:type" content="website">
<meta property="og:site_name" content="Tablado Marquez · Estudio Contable">
<meta property="og:title" content="<?= $e($titulo) ?>">
<meta property="og:description" content="<?= $e($nombre . ' · Tablado Marquez · Estudio Contable') ?>">
<meta property="og:image" content="<?= $e($host) ?>/img/og-logo.jpg">
<meta property="og:image:width" content="600"><meta property="og:image:height" content="600">
<meta property="og:locale" content="es_AR">
<meta name="twitter:card" content="summary">
<script>location.replace(<?= json_encode('?' . http_build_query(['c' => $c, 'p' => $p, 'v' => $v, 't' => $t, 'pdf' => 1])) ?>);</script>
</head><body style="font-family:sans-serif;color:#13283f;padding:24px"><p>Abriendo el resumen… Si no se abre, <a href="?<?= $e(http_build_query(['c' => $c, 'p' => $p, 'v' => $v, 't' => $t, 'pdf' => 1])) ?>">tocá acá</a>.</p></body></html>
