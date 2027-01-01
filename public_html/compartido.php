<?php
declare(strict_types=1);
/**
 * Resumen impositivo compartido por link (WhatsApp): no pide ingresar, pero el link va firmado y vence.
 * compartido.php?c=ID&p=AAAAMM&v=VENCE(unix)&t=FIRMA → página con el logo para la vista previa, que pasa sola al PDF (&pdf=1).
 */
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';

$c = (int)($_GET['c'] ?? 0);
$k = in_array($_GET['k'] ?? '', ['evo', 'sem'], true) ? (string)$_GET['k'] : 'resumen';
$fs = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['f'] ?? '')) ? (string)$_GET['f'] : '';
$p = preg_match('/^\d{6}$/', (string)($_GET['p'] ?? '')) ? (string)$_GET['p'] : '';
$qe = preg_match('/^[A-Za-z0-9_-]{1,600}$/', (string)($_GET['q'] ?? '')) ? (string)$_GET['q'] : '';
$v = (int)($_GET['v'] ?? 0);
$t = (string)($_GET['t'] ?? '');
// El hosting tiene nginx con caché adelante: sin esto guardaba la página de WhatsApp (sin el PDF) y se la daba a todos
header('Cache-Control: private, no-store, no-cache, max-age=0');
header('X-Accel-Expires: 0');
header('Vary: User-Agent');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
$dato = $k === 'evo' ? "evo|$c|$qe|$v" : ($k === 'sem' ? "sem|$c|$fs|$v" : "resumen|$c|$p|$v");
if (!$c || ($k === 'evo' ? $qe === '' : ($k === 'sem' ? $fs === '' : $p === '')) || !hash_equals(TM\Crypto::firmar($dato), $t)) { http_response_code(404); exit('Link inválido: revisá que esté completo (a veces WhatsApp corta el final).'); }
if ($v < time()) { http_response_code(410); exit('Este link venció. Pedile al estudio que te lo vuelva a mandar, o entrá a tu portal.'); }
$cli = TM\Db::one('SELECT razon_social FROM clientes WHERE id=?', [$c]);
if (!$cli) { http_response_code(404); exit('No se encontró el resumen.'); }

// Con &pdf=1: el PDF. Sin él: una página mínima con el logo y el título (WhatsApp, también el de la PC y el Web, la lee
// para armar la vista previa) que en el navegador pasa sola al PDF.
// Evolución semanal: la misma pieza del mail, como página (no hay PDF)
if ($k === 'sem') {
    $cliS = TM\Db::one('SELECT * FROM clientes WHERE id=?', [$c]);
    $rS = $cliS ? TM\EnvioEvolucion::armar($cliS, new DateTimeImmutable($fs)) : ['estado' => 'x'];
    if (($rS['estado'] ?? '') !== 'armado') { http_response_code(404); exit('No hay datos de esa semana.'); }
    [, $htmlS] = TM\Correo::plantilla($rS['m']);
    $hostS = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'clientes.tmestudio.com.ar');
    $og = '<meta name="robots" content="noindex, nofollow"><meta property="og:type" content="website"><meta property="og:site_name" content="Tablado Marquez · Estudio Contable">'
        . '<meta property="og:title" content="' . htmlspecialchars('Evolución de facturación · ' . preg_replace('/^.* - Evolución de facturación: /', '', $rS['asunto']), ENT_QUOTES, 'UTF-8') . '">'
        . '<meta property="og:description" content="' . htmlspecialchars(TM\EnvioEvolucion::nombre((string)$cliS['razon_social']) . ' · Tablado Marquez · Estudio Contable', ENT_QUOTES, 'UTF-8') . '">'
        . '<meta property="og:image" content="' . $hostS . '/img/og-logo.jpg"><meta property="og:image:width" content="600"><meta property="og:image:height" content="600"><meta name="twitter:card" content="summary">';
    $htmlS = str_replace(['cid:logo@tm', '</head>'], [$hostS . '/img/logo-reporte.jpg', $og . '</head>'], $htmlS);
    TM\Db::log('resumen_compartido', $c, true, 'Se abrió la evolución semanal compartida (' . $fs . ')');
    header('Content-Type: text/html; charset=UTF-8');
    echo $htmlS;
    exit;
}

// Una persona que toca el link (navegación hecha por el usuario: Sec-Fetch-User ?1) recibe el PDF directo. Lo que arma
// la vista previa (WhatsApp, también el de la PC y el Web, que cargan la página de fondo) recibe la página con el logo.
$porPersona = ($_SERVER['HTTP_SEC_FETCH_USER'] ?? '') === '?1' && ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document') === 'document';
if (($_GET['pdf'] ?? '') === '1' || $porPersona) {
    try {
        if ($k === 'evo') {
            $cliE = TM\Db::one('SELECT * FROM clientes WHERE id=?', [$c]);
            $PE = TM\EvolucionFacturacion::parametros($cliE, TM\Compartir::decodificarEvo($qe));
            $rep = TM\EvolucionFacturacion::pdf($cliE, $PE, TM\EvolucionFacturacion::datos($c, $PE));
        } else {
            $rep = TM\ResumenPdf::generar($c, $p);
        }
    } catch (Throwable $e) {
        TM\Db::log('resumen_compartido', $c, false, 'No se pudo generar el PDF compartido (' . $k . ' ' . ($p ?: $qe) . '): ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        http_response_code(500); exit('No se pudo generar el resumen. Avisale al estudio.');
    }
    TM\Db::log('resumen_compartido', $c, true, 'Se abrió el PDF compartido: ' . ($k === 'evo' ? 'evolución de facturación' : 'resumen ' . $p));
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $rep['nombre'] . '"');
    header('Content-Length: ' . strlen($rep['pdf']));
    echo $rep['pdf'];
    exit;
}

$host = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'clientes.tmestudio.com.ar');
$nombre = TM\EnvioEvolucion::nombre((string)$cli['razon_social']);
if ($k === 'evo') {
    $cliE = TM\Db::one('SELECT * FROM clientes WHERE id=?', [$c]);
    $PE = TM\EvolucionFacturacion::parametros($cliE, TM\Compartir::decodificarEvo($qe));
    $titulo = 'Evolución de facturación · ' . (TM\EvolucionFacturacion::datos($c, $PE)['periodo'] ?? '');
} else {
    $titulo = 'Resumen impositivo · cierre de ' . mb_strtolower(TM\Resumen::mesCierre($p));
}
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
<script>if (document.visibilityState === 'visible' && document.hasFocus()) location.replace(<?= json_encode('?' . http_build_query(array_filter(['k' => $k === 'evo' ? 'evo' : null, 'c' => $c, 'p' => $p ?: null, 'q' => $qe ?: null, 'v' => $v, 't' => $t, 'pdf' => 1]))) ?>);</script>
</head><body style="font-family:sans-serif;color:#13283f;padding:24px"><p>Abriendo el resumen… Si no se abre, <a style="font-weight:700" href="?<?= $e(http_build_query(array_filter(['k' => $k === 'evo' ? 'evo' : null, 'c' => $c, 'p' => $p ?: null, 'q' => $qe ?: null, 'v' => $v, 't' => $t, 'pdf' => 1]))) ?>">tocá acá</a>.</p></body></html>
