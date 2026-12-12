<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Crypto;
use TM\Db;

$user = Auth::require();
if ($user['rol'] !== 'admin') { http_response_code(403); exit('Solo administradores.'); }
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    $amb = ($_POST['ambiente'] ?? '') === 'produccion' ? 'produccion' : 'homologacion';
    $crtUp = $_FILES['crt']['tmp_name'] ?? '';
    $keyUp = $_FILES['key']['tmp_name'] ?? '';
    if (!$crtUp || !$keyUp || !is_uploaded_file($crtUp) || !is_uploaded_file($keyUp)) {
        $msg = 'Subí el certificado (.crt) y la clave privada (.key).';
    } else {
        $crt = file_get_contents($crtUp);
        $key = file_get_contents($keyUp);
        @unlink($crtUp); @unlink($keyUp);
        $info = openssl_x509_parse($crt);
        if (!$info) $msg = 'El certificado no es un PEM válido.';
        elseif (!openssl_x509_check_private_key($crt, $key)) $msg = 'La clave privada no corresponde al certificado.';
        else {
            Db::exec('REPLACE INTO credenciales (tipo, ambiente, cuit, usuario, secreto_cif, certificado, vence, activo)
                      VALUES (\'certificado_arca\',?,?,?,?,?,?,1)',
                [$amb, config('cuit_estudio'), $info['subject']['CN'] ?? null, Crypto::encrypt($key), $crt, date('Y-m-d', $info['validTo_time_t'])]);
            Db::exec('DELETE FROM wsaa_tickets WHERE ambiente=?', [$amb]);
            $msg = "Certificado de $amb guardado. Vence el " . date('d/m/Y', $info['validTo_time_t']) . '.';
        }
    }
}

$certs = Db::all("SELECT ambiente, usuario, vence, actualizado FROM credenciales WHERE tipo='certificado_arca' AND activo=1");
layout_top('Certificado ARCA', $user); ?>
<h1>Certificado ARCA</h1>
<?php if ($msg): ?><div class="aviso"><?= h($msg) ?></div><?php endif ?>
<p style="color:var(--mut)">Ambiente configurado: <b><?= h(config('ambiente')) ?></b> · CUIT del estudio: <b><?= h(config('cuit_estudio')) ?></b></p>
<table><thead><tr><th>Ambiente</th><th>Alias (CN)</th><th>Vence</th><th>Cargado</th></tr></thead><tbody>
<?php foreach ($certs as $c): ?><tr><td><?= h($c['ambiente']) ?></td><td><?= h($c['usuario']) ?></td><td><?= h(date('d/m/Y', strtotime($c['vence']))) ?></td><td><?= h(date('d/m/Y H:i', strtotime($c['actualizado']))) ?></td></tr><?php endforeach ?>
<?php if (!$certs): ?><tr><td colspan="4" style="color:var(--mut)">Todavía no hay certificado cargado.</td></tr><?php endif ?>
</tbody></table>

<h2>Cargar o reemplazar</h2>
<form method="post" enctype="multipart/form-data" style="background:#fff;border:1px solid var(--line);border-radius:8px;padding:16px;max-width:520px">
  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
  <p><label>Ambiente<br><select name="ambiente" style="padding:7px"><option value="homologacion">Homologación</option><option value="produccion">Producción</option></select></label></p>
  <p><label>Certificado (.crt / .pem)<br><input type="file" name="crt" accept=".crt,.pem,.cer" required></label></p>
  <p><label>Clave privada (.key)<br><input type="file" name="key" accept=".key,.pem" required></label></p>
  <p style="color:var(--mut);font-size:13px">La clave privada se guarda cifrada en la base; no queda como archivo en el servidor.</p>
  <p style="color:var(--mut);font-size:13px">En WSASS autorizá para este certificado los servicios <b>veconsumerws</b> (Domicilio Electrónico) y <b>ws_sr_constancia_inscripcion</b> (datos fiscales en el alta de clientes).</p>
  <button type="submit">Guardar certificado</button>
</form>
<?php layout_bottom();
