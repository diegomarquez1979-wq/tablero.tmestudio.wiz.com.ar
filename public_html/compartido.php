<?php
declare(strict_types=1);
/**
 * Resumen impositivo compartido por link (WhatsApp): no pide ingresar, pero el link va firmado y vence.
 * compartido.php?c=ID&p=AAAAMM&v=VENCE(unix)&t=FIRMA → página con el logo (vista previa de WhatsApp) y botón al PDF (&pdf=1).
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
$cli = TM\Db::one('SELECT razon_social FROM clientes WHERE id=?', [$c]);
if (!$cli) { http_response_code(404); exit('No se encontró el resumen.'); }

// Con &pdf=1: el PDF. Sin él: una página con el logo y los datos (es la que lee WhatsApp para armar la vista previa)
if (($_GET['pdf'] ?? '') === '1') {
    try {
        $rep = TM\ResumenPdf::generar($c, $p);
    } catch (Throwable $e) { http_response_code(404); exit('No se encontró el resumen.'); }
    TM\Db::log('resumen_compartido', $c, true, 'Se abrió el PDF compartido del resumen ' . $p);
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (($_GET['bajar'] ?? '') === '1' ? 'attachment' : 'inline') . '; filename="' . $rep['nombre'] . '"');
    header('Content-Length: ' . strlen($rep['pdf']));
    header('Cache-Control: private, no-store');
    echo $rep['pdf'];
    exit;
}

$host = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'clientes.tmestudio.com.ar');
$mes = mb_strtolower(TM\Resumen::mesCierre($p));
$nombre = TM\EnvioEvolucion::nombre((string)$cli['razon_social']);
$titulo = 'Resumen impositivo · cierre de ' . $mes;
$desc = $nombre . ' · Tablado Marquez · Estudio Contable';
$q = http_build_query(['c' => $c, 'p' => $p, 'v' => $v, 't' => $t, 'pdf' => 1]);
$e = fn($x) => htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: private, max-age=300');
?><!DOCTYPE html>
<html lang="es"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $e($titulo . ' · ' . $nombre) ?></title>
<meta property="og:type" content="website">
<meta property="og:site_name" content="Tablado Marquez · Estudio Contable">
<meta property="og:title" content="<?= $e($titulo) ?>">
<meta property="og:description" content="<?= $e($desc) ?>">
<meta property="og:image" content="<?= $e($host) ?>/img/og-logo.jpg">
<meta property="og:image:width" content="600"><meta property="og:image:height" content="600">
<meta property="og:locale" content="es_AR">
<meta name="twitter:card" content="summary">
<link rel="icon" type="image/png" href="/img/favicon-32.png">
<style>
  body { margin:0; background:#eef2f6; font-family:-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:#13283f }
  .c { max-width:460px; margin:40px auto; background:#fff; border:1px solid #dde4ec; border-radius:14px; padding:28px 26px; text-align:center }
  img { width:84px; height:84px } h1 { font-size:21px; margin:16px 0 4px } p { color:#5b6875; margin:4px 0 }
  .btn { display:block; margin:22px 0 10px; background:#2a65a3; color:#fff; text-decoration:none; font-weight:700; padding:14px; border-radius:10px; font-size:16px }
  .sec { color:#2a65a3; font-size:14px } .pie { font-size:12px; margin-top:18px }
</style>
</head><body>
<div class="c">
  <img src="/img/og-logo.jpg" alt="Tablado Marquez · Estudio Contable">
  <h1><?= $e($titulo) ?></h1>
  <p><?= $e($nombre) ?></p>
  <a class="btn" href="?<?= $e($q) ?>">Ver el resumen (PDF)</a>
  <a class="sec" href="?<?= $e($q) ?>&amp;bajar=1">Descargar</a>
  <p class="pie">Link válido hasta el <?= date('d/m/Y', $v) ?>. También lo tenés en tu portal: <a href="<?= $e($host) ?>/"><?= $e(parse_url($host, PHP_URL_HOST)) ?></a></p>
</div>
</body></html>
