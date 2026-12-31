<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Padron;

$user = Auth::require();
$esAdmin = $user['rol'] === 'admin';
Padron::asegurarColumnas();
TM\Acceso::asegurarTablas();
TM\Obligaciones::asegurarTablas();
$msg = '';
$err = '';
$previa = null;          // datos traídos de ARCA antes de guardar
$linkGen = null; $passGen = null;
$cuitForm = '';
$volver = ($_REQUEST['volver'] ?? '') === 'drive' ? 'drive' : '';
$nombreSugerido = trim((string)($_REQUEST['nombre'] ?? ''));

// Llegada desde Drive con un cliente nuevo: se consulta ARCA directamente
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $esAdmin && !empty($_GET['alta'])) {
    $cuitForm = preg_replace('/\D/', '', (string)$_GET['alta']);
    try {
        $previa = Padron::consultar($cuitForm);
        $_SESSION['padron'][$cuitForm] = $previa;
    } catch (Throwable $e) {
        $err = 'No se pudieron traer los datos de ARCA: ' . $e->getMessage() . ' Podés cargar la razón social a mano.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $esAdmin) {
    Auth::checkCsrf();
    $accion = $_POST['accion'] ?? '';
    $cuitForm = preg_replace('/\D/', '', $_POST['cuit'] ?? '');

    if ($accion === 'consultar') {
        try {
            $previa = Padron::consultar($cuitForm);
            $_SESSION['padron'][$cuitForm] = $previa;
        } catch (Throwable $e) {
            $err = 'No se pudieron traer los datos de ARCA: ' . $e->getMessage() . ' Podés cargar la razón social a mano.';
        }
    }

    if ($accion === 'alta') {
        $razon = trim($_POST['razon_social'] ?? '');
        $resp = (int)($_POST['responsable_id'] ?? 0) ?: null;
        $emailCli = strtolower(trim($_POST['email_cliente'] ?? ''));
        $malMail = array_filter(array_map('trim', preg_split('/[,;\s]+/', $emailCli) ?: []), fn($m) => $m !== '' && !filter_var($m, FILTER_VALIDATE_EMAIL));
        if (!Padron::cuitValida($cuitForm) || $razon === '') {
            $err = 'Revisá la CUIT (dígito verificador) y la razón social.';
        } elseif ($malMail) {
            $err = 'El email «' . reset($malMail) . '» no es válido.';
        } else {
            Db::exec('INSERT INTO clientes (cuit, razon_social, responsable_id, activo) VALUES (?,?,?,1)
                      ON DUPLICATE KEY UPDATE razon_social=VALUES(razon_social), responsable_id=VALUES(responsable_id), activo=1',
                [$cuitForm, $razon, $resp]);
            $id = (int)Db::one('SELECT id FROM clientes WHERE cuit=?', [$cuitForm])['id'];
            $pp = $_SESSION['padron'][$cuitForm] ?? null;
            $impSel = array_merge((array)($_POST['imp'] ?? []), TM\Obligaciones::nuevosDesdeForm((array)($_POST['nuevo'] ?? [])));
            TM\Obligaciones::guardarCliente($id, $impSel, $pp ? TM\Obligaciones::desdePadron($pp['impuestos'], $pp['condicion_iva'], $razon) : []);
            if (isset($_POST['fecha_balance'])) TM\Obligaciones::guardarFechaBalance($id, (string)$_POST['fecha_balance']);
            if (isset($_POST['inicio_actividades'])) TM\Obligaciones::guardarInicio($id, (string)$_POST['inicio_actividades']);
            if ((int)($_POST['admin_id'] ?? 0) > 0) {
                TM\Acceso::vincular($id, (int)$_POST['admin_id'], (string)($_POST['admin_rol'] ?? 'Administrador'), true);
            }
            if (!empty($_SESSION['padron'][$cuitForm])) {
                Padron::guardar($id, $_SESSION['padron'][$cuitForm]);
                unset($_SESSION['padron'][$cuitForm]);
            }
            if ($emailCli !== '') {
                $msg = "Cliente $razon guardado. " . TM\Acceso::guardarUsuarioCliente($id, $emailCli, $razon);
            } else {
                $msg = "Cliente $razon guardado sin email propio. Si es una sociedad, vinculá a su administrador desde la ficha para que la vea en su portal.";
            }
            if ($emailCli !== '' && !empty($_POST['invitar']) && ($mailAcc = TM\Acceso::emailAcceso($id))) {
                try { TM\Acceso::enviarLink($mailAcc, true); $msg .= ' Se le envió la invitación por mail.'; }
                catch (Throwable $e) { $err = 'El cliente se guardó, pero no se pudo enviar la invitación: ' . $e->getMessage(); }
            }
            if ($volver === 'drive' && !$err) {
                $_SESSION['flash_drive'] = "Cliente $razon dado de alta. Continúo con la importación de sus archivos.";
                header('Location: drive.php?continuar=1');
                exit;
            }
            $cuitForm = '';
        }
    }

    if ($accion === 'actualizar_padron') {
        $c = Db::one('SELECT id, cuit, razon_social FROM clientes WHERE id=?', [(int)($_POST['id'] ?? 0)]);
        if ($c) {
            try {
                $pp = Padron::consultar($c['cuit']);
                Padron::guardar((int)$c['id'], $pp);
                // suma los impuestos nuevos que aparezcan en ARCA (no saca los cargados a mano)
                $nuevos = array_diff(TM\Obligaciones::desdePadron($pp['impuestos'], $pp['condicion_iva'], $c['razon_social']), array_keys(TM\Obligaciones::delCliente((int)$c['id'])));
                foreach ($nuevos as $cod) Db::exec("INSERT IGNORE INTO cliente_impuestos (cliente_id, codigo, origen) VALUES (?,?,'arca')", [$c['id'], $cod]);
                $msg = "Datos fiscales de {$c['razon_social']} actualizados desde ARCA." . ($nuevos ? ' Impuestos agregados: ' . implode(', ', array_map([TM\Obligaciones::class, 'corto'], $nuevos)) . '.' : '');
            } catch (Throwable $e) { $err = "{$c['razon_social']}: " . $e->getMessage(); }
        }
    }

    if ($accion === 'email_cliente') {
        $cl = Db::one('SELECT id, razon_social FROM clientes WHERE id=?', [(int)($_POST['id'] ?? 0)]);
        try {
            if (!$cl) throw new RuntimeException('Cliente inexistente.');
            $msg = $cl['razon_social'] . ': ' . TM\Acceso::guardarUsuarioCliente((int)$cl['id'], (string)($_POST['email_cliente'] ?? ''), $cl['razon_social']);
        } catch (Throwable $e) { $err = $e->getMessage(); }
    }

    if ($accion === 'invitar' || $accion === 'link') {
        $cl = Db::one('SELECT id, razon_social FROM clientes WHERE id=?', [(int)($_POST['id'] ?? 0)]);
        try {
            $mailAcc = $cl ? TM\Acceso::emailAcceso((int)$cl['id']) : null;
            if (!$mailAcc) throw new RuntimeException('El cliente no tiene email de acceso propio al portal.');
            $l = TM\Acceso::generarLink($mailAcc, true, 2880, false);
            if (!$l) throw new RuntimeException('No se pudo generar el link: revisá que el cliente esté activo.');
            $linkGen = ['cliente' => $cl['razon_social'], 'email' => $l['email'], 'link' => $l['link']];
            if ($accion === 'invitar') {
                try {
                    TM\Acceso::mailLink($l);
                    Db::log('acceso_link', null, true, 'Invitación enviada a ' . $l['email']);
                    $msg = "Invitación enviada a {$l['email']}. Si no le llega, mandale el link de abajo por WhatsApp.";
                } catch (Throwable $e) {
                    Db::log('acceso_link', null, false, 'No salió el mail a ' . $l['email'] . ': ' . $e->getMessage());
                    $err = "El hosting no pudo mandar el mail a {$l['email']}. Mandale el link de abajo por WhatsApp.";
                }
            }
        } catch (Throwable $e) { $err = $e->getMessage(); }
    }

    if ($accion === 'password') {
        $cl = Db::one('SELECT razon_social FROM clientes WHERE id=?', [(int)($_POST['id'] ?? 0)]);
        try {
            if (!$cl) throw new RuntimeException('Cliente inexistente.');
            $pass = trim((string)($_POST['pass_cliente'] ?? '')) ?: TM\Acceso::passwordAleatoria();
            $email = TM\Acceso::fijarPassword((int)$_POST['id'], $pass);
            $passGen = ['cliente' => $cl['razon_social'], 'email' => $email, 'pass' => $pass];
            $msg = "Contraseña de acceso de {$cl['razon_social']} guardada.";
            if (!empty($_POST['mail_pass'])) {
                try { TM\Acceso::enviarPassword((int)$_POST['id'], $pass); $msg .= " Se la mandamos por mail a $email."; }
                catch (Throwable $e) { $err = "La contraseña se guardó, pero no salió el mail a $email: " . $e->getMessage() . ' Pasásela con el mensaje de abajo.'; }
            }
        } catch (Throwable $e) { $err = $e->getMessage(); }
    }

    if ($accion === 'responsable') {
        $rid = (int)($_POST['responsable_id'] ?? 0);
        if ($rid && !Db::one("SELECT 1 FROM usuarios WHERE id=? AND rol<>'cliente'", [$rid])) $rid = 0;
        Db::exec('UPDATE clientes SET responsable_id=? WHERE id=?', [$rid ?: null, (int)($_POST['id'] ?? 0)]);
    }

    if ($accion === 'baja' || $accion === 'reactivar') {
        Db::exec('UPDATE clientes SET activo=? WHERE id=?', [$accion === 'reactivar' ? 1 : 0, (int)($_POST['id'] ?? 0)]);
        Db::exec("UPDATE usuarios SET activo=? WHERE rol='cliente' AND cliente_id=?", [$accion === 'reactivar' ? 1 : 0, (int)($_POST['id'] ?? 0)]);
    }

    if ($accion === 'usuario') {
        $email = strtolower(trim($_POST['email'] ?? ''));
        $pass = $_POST['pass'] ?? '';
        $rol = in_array($_POST['rol'] ?? '', ['admin', 'operador', 'lectura'], true) ? $_POST['rol'] : 'operador';
        $metodo = in_array($_POST['metodo'] ?? '', ['password', 'google', 'ambos'], true) ? $_POST['metodo'] : 'google';
        $existe = Db::one('SELECT id, rol FROM usuarios WHERE LOWER(email)=?', [$email]);
        if ($existe && $existe['rol'] === 'cliente') {
            $err = 'Ese email es el acceso de un cliente: no puede ser usuario del estudio.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err = 'Email inválido.';
        } elseif ($pass !== '' && strlen($pass) < 10) {
            $err = 'La contraseña debe tener al menos 10 caracteres.';
        } elseif ($pass === '' && $metodo !== 'google' && !$existe) {
            $err = 'Para ingresar con contraseña, cargá una de al menos 10 caracteres.';
        } else {
            $nombre = trim($_POST['nombre'] ?? '') ?: $email;
            $nuevo = !$existe;
            if ($existe) {
                Db::exec('UPDATE usuarios SET nombre=?, rol=?, metodo_ingreso=?, activo=1 WHERE id=?', [$nombre, $rol, $metodo, $existe['id']]);
                if ($pass !== '') Db::exec('UPDATE usuarios SET password_hash=? WHERE id=?', [password_hash($pass, PASSWORD_DEFAULT), $existe['id']]);
            } else {
                // Sin contraseña (solo Google): se guarda un hash aleatorio que nadie conoce
                $hash = password_hash($pass !== '' ? $pass : bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
                Db::exec('INSERT INTO usuarios (email, nombre, password_hash, rol, metodo_ingreso) VALUES (?,?,?,?,?)', [$email, $nombre, $hash, $rol, $metodo]);
            }
            $msg = "Usuario $email " . ($nuevo ? 'creado.' : 'actualizado.');
            if (!empty($_POST['avisar'])) {
                try { TM\Acceso::bienvenidaEstudio($email, $nombre, $metodo, $rol); $msg .= " Le mandamos el mail con su acceso" . ($metodo !== 'google' ? ' (la contraseña pasásela vos: no va en el mail).' : '.'); }
                catch (Throwable $e) { $err = "El usuario se guardó, pero no salió el mail a $email: " . $e->getMessage(); }
            }
        }
    }

    if ($accion === 'correo' || $accion === 'correo_prueba') {
        try {
            if ($accion === 'correo' && isset($_POST['mail_cco'])) TM\Correo::guardarCco((string)$_POST['mail_cco']);
            if ($accion === 'correo') {
                TM\Correo::guardar((string)($_POST['smtp_host'] ?? ''), (int)($_POST['smtp_port'] ?? 465), (string)($_POST['smtp_seguridad'] ?? 'ssl'), (string)($_POST['smtp_usuario'] ?? ''), (string)($_POST['smtp_pass'] ?? ''));
                $msg = TM\Correo::usaSmtp() ? 'Casilla de envío guardada. Probala con "Enviarme un mail de prueba".' : 'Se usa el envío del hosting (sin casilla SMTP).';
            } else {
                $yo = Db::one('SELECT email FROM usuarios WHERE id=?', [(int)$user['uid']])['email'] ?? '';
                TM\Correo::html($yo, 'Prueba de envío · Tablado Marquez', ['titulo' => 'Mail de prueba', 'parrafos' => ['Este es un mail de prueba del dashboard.', 'Si lo recibiste bien, las invitaciones, los avisos de alta, las contraseñas y los reportes van a salir desde ' . TM\Correo::remitente() . '.']]);
                $msg = "Mail de prueba enviado a $yo. Si no llega en unos minutos, revisá spam.";
            }
        } catch (Throwable $e) { $err = $e->getMessage(); }
    }

    if ($accion === 'baja_usuario' && (int)($_POST['id'] ?? 0) !== (int)$user['uid']) {
        Db::exec('UPDATE usuarios SET activo=0 WHERE id=?', [(int)$_POST['id']]);
        $msg = 'Usuario desactivado.';
    }
}

$usuarios = Db::all('SELECT id, nombre, email, rol, metodo_ingreso, ultimo_login FROM usuarios WHERE activo=1 AND rol<>\'cliente\' ORDER BY nombre');
$clientes = Db::all('SELECT c.*, u.nombre AS responsable,
    (SELECT uc.metodo_ingreso FROM usuarios uc WHERE uc.rol=\'cliente\' AND uc.cliente_id=c.id AND uc.activo=1 LIMIT 1) AS metodo_cli,
    (SELECT GROUP_CONCAT(p.razon_social SEPARATOR \', \') FROM cliente_vinculos v JOIN clientes p ON p.id=v.persona_id WHERE v.sociedad_id=c.id AND v.acceso=1) AS admins
  FROM clientes c LEFT JOIN usuarios u ON u.id=c.responsable_id ORDER BY c.activo DESC, c.razon_social');
$csrf = h($_SESSION['csrf']);
$box = 'background:#fff;border:1px solid var(--line);border-radius:8px;padding:14px';

layout_top('Clientes y usuarios', $user); ?>
<div class="cab"><div><h1>Clientes y usuarios</h1><p class="sub">Alta de clientes con datos de ARCA, acceso al portal y usuarios del estudio.</p></div></div>
<?php if ($msg): ?><div class="aviso" style="background:#ecfdf3;border-color:#abefc6"><?= h($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="aviso" style="background:#fef3f2;border-color:#fecdca"><?= h($err) ?></div><?php endif ?>

<?php if ($linkGen || $passGen): $host = (string)($_SERVER['HTTP_HOST'] ?? ''); ?>
<div class="card" style="margin-bottom:18px;border-color:#b2ddff;background:#f5faff">
  <?php if ($linkGen): $txt = "Hola! Te paso el acceso a tu portal de Tablado Marquez, donde ves tu situación fiscal: {$linkGen['link']} (vale 2 días y se usa una vez; después entrás desde https://$host/login.php con tu email {$linkGen['email']})"; ?>
    <b>Link de ingreso para <?= h($linkGen['cliente']) ?></b> <span class="nota">· vale 2 días y se usa una sola vez</span>
  <?php else: $txt = "Hola! Tu acceso al portal de Tablado Marquez: https://$host/login.php · Email: {$passGen['email']} · Contraseña: {$passGen['pass']}"; ?>
    <b>Acceso de <?= h($passGen['cliente']) ?></b> <span class="nota">· copiala ahora: no se vuelve a mostrar</span>
    <div style="margin:8px 0;font-size:15px">Email: <b><?= h($passGen['email']) ?></b> · Contraseña: <b style="font-family:ui-monospace,monospace"><?= h($passGen['pass']) ?></b></div>
  <?php endif ?>
  <textarea id="msj-acceso" rows="3" readonly style="width:100%;margin-top:8px;font:inherit;padding:8px;border:1px solid var(--line);border-radius:8px"><?= h($txt) ?></textarea>
  <div style="display:flex;gap:8px;margin-top:8px;flex-wrap:wrap">
    <button type="button" onclick="navigator.clipboard.writeText(document.getElementById('msj-acceso').value).then(()=>this.textContent='Copiado ✓')">Copiar mensaje</button>
    <a class="btn btn-sec" target="_blank" rel="noopener" href="https://wa.me/?text=<?= h(rawurlencode($txt)) ?>">Abrir en WhatsApp</a>
  </div>
</div>
<?php endif ?>

<?php if ($esAdmin): ?>
<h2 id="alta">Agregar cliente</h2>
<?php if ($volver === 'drive'): ?><div class="aviso" style="background:#eff8ff;border-color:#b2ddff">Encontré archivos de esta CUIT en Drive. Revisá los datos y guardá el cliente: después vuelvo a Drive y continúo la importación.</div><?php endif ?>
<div style="<?= $box ?>">
  <form method="post" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end">
    <input type="hidden" name="csrf" value="<?= $csrf ?>">
    <?php if ($volver): ?><input type="hidden" name="volver" value="drive"><input type="hidden" name="nombre" value="<?= h($nombreSugerido) ?>"><?php endif ?>
    <label>CUIT<br><input name="cuit" required inputmode="numeric" placeholder="30-71234567-8" value="<?= h($cuitForm) ?>" style="padding:7px;width:170px"></label>
    <button type="submit" name="accion" value="consultar">Traer datos de ARCA</button>
  </form>

  <?php if ($previa || $err || $cuitForm): ?>
  <form method="post" style="margin-top:14px;border-top:1px solid var(--line);padding-top:14px">
    <input type="hidden" name="csrf" value="<?= $csrf ?>">
    <input type="hidden" name="cuit" value="<?= h($cuitForm) ?>">
    <?php if ($volver): ?><input type="hidden" name="volver" value="drive"><input type="hidden" name="nombre" value="<?= h($nombreSugerido) ?>"><?php endif ?>
    <?php if ($previa): ?>
      <table style="margin-bottom:12px">
        <tr><th style="width:180px">Tipo / estado</th><td><?= h(($previa['tipo_persona'] ?? '') . ' · ' . ($previa['estado'] ?? '')) ?></td></tr>
        <tr><th>Condición IVA</th><td><?= h($previa['condicion_iva']) ?></td></tr>
        <tr><th>Domicilio fiscal</th><td><?= h($previa['domicilio'] ?? '—') ?></td></tr>
        <tr><th>Actividad principal</th><td><?= h($previa['actividad'] ?? '—') ?></td></tr>
        <tr><th>Impuestos</th><td><?= h(implode(' · ', $previa['impuestos']) ?: '—') ?></td></tr>
        <?php if ($previa['errores']): ?><tr><th>Observaciones ARCA</th><td><span class="tag t-amb"><?= h(implode(' / ', $previa['errores'])) ?></span></td></tr><?php endif ?>
      </table>
    <?php endif ?>
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end">
      <label>Razón social<br><input name="razon_social" required value="<?= h($_POST['razon_social'] ?? $previa['razon_social'] ?? $nombreSugerido) ?>" style="padding:7px;min-width:320px"></label>
      <label>Email (acceso y reportes; opcional en sociedades)<br><input name="email_cliente" type="text" inputmode="email" value="<?= h($_POST['email_cliente'] ?? '') ?>" placeholder="uno o varios, separados por coma" style="padding:7px;min-width:240px"></label>
      <label>Responsable<br><select name="responsable_id" style="padding:7px"><option value="">—</option>
        <?php foreach ($usuarios as $u): ?><option value="<?= (int)$u['id'] ?>"><?= h($u['nombre']) ?></option><?php endforeach ?></select></label>
      <label title="Los impuestos de períodos anteriores no aparecen como vencidos. Si se consultó ARCA, viene sugerida del alta más antigua de sus impuestos.">Inicio de actividades<br><input name="inicio_actividades" type="date" value="<?= h($_POST['inicio_actividades'] ?? $previa['inicio'] ?? '') ?>" style="padding:7px"></label>
      <label title="Cierre de ejercicio. Para SRL, SAS y SA: los estados contables (PUB) vencen 6 meses después">Fecha de balance (cierre de ejercicio)<br><input name="fecha_balance" type="date" value="<?= h($_POST['fecha_balance'] ?? '') ?>" style="padding:7px"></label>
      <label style="align-self:center"><input type="checkbox" name="invitar" value="1"<?= $_SERVER['REQUEST_METHOD'] !== 'POST' || !empty($_POST['invitar']) ? ' checked' : '' ?>> Enviarle la invitación por mail (si tiene email)</label>
    </div>
    <?php $razonPrev = $_POST['razon_social'] ?? $previa['razon_social'] ?? $nombreSugerido;
      $detect = $previa ? TM\Obligaciones::desdePadron($previa['impuestos'], $previa['condicion_iva'], $razonPrev) : (TM\Obligaciones::esSociedadComercial($razonPrev) ? ['EECC_PUB'] : []); $marc = isset($_POST['imp']) ? (array)$_POST['imp'] : $detect; ?>
    <fieldset style="border:1px solid var(--line);border-radius:8px;margin:12px 0;padding:10px 14px">
      <legend style="font-weight:600;padding:0 6px">Impuestos que le controlamos</legend>
      <p class="nota" style="margin:0 0 8px"><?= $detect ? 'Marcados los que figuran en ARCA. Sumá los provinciales (ARBA, AGIP, Convenio) y, si falta alguno, agregalo en su grupo.' : 'Marcá los impuestos del cliente.' ?> Con esto el panel de control arma sus vencimientos.</p>
      <?= checklist_impuestos($marc, $detect) ?>
    </fieldset>
    <?php $otros = Db::all('SELECT id, razon_social, cuit FROM clientes WHERE activo=1 AND cuit<>? ORDER BY razon_social', [$cuitForm]); ?>
    <fieldset style="border:1px solid var(--line);border-radius:8px;margin:0 0 12px;padding:10px 14px">
      <legend style="font-weight:600;padding:0 6px">Administrador designado</legend>
      <p class="nota" style="margin:0 0 8px">Para sociedades: quién la administra (otro cliente, persona física o jurídica). Desde el portal, cada uno puede ver la situación del otro.</p>
      <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <label style="font-size:13px;color:var(--mut)">Cliente<br><select name="admin_id" style="padding:7px;min-width:300px">
          <option value="">— Sin administrador designado —</option>
          <?php foreach ($otros as $o): ?><option value="<?= (int)$o['id'] ?>"<?= (int)($_POST['admin_id'] ?? 0) === (int)$o['id'] ? ' selected' : '' ?>><?= h($o['razon_social']) ?> · <?= h(fmt_cuit($o['cuit'])) ?></option><?php endforeach ?>
        </select></label>
        <label style="font-size:13px;color:var(--mut)">Rol<br><select name="admin_rol" style="padding:7px">
          <?php foreach (TM\Acceso::ROLES_VINCULO as $rv): ?><option<?= ($_POST['admin_rol'] ?? '') === $rv ? ' selected' : '' ?>><?= h($rv) ?></option><?php endforeach ?>
        </select></label>
      </div>
    </fieldset>
    <button type="submit" name="accion" value="alta">Guardar cliente</button>
  </form>
  <?php endif ?>
</div>
<?php endif ?>

<h2>Clientes (<?= count($clientes) ?>)</h2>
<div style="overflow-x:auto">
<table>
  <thead><tr><th>Razón social</th><th>CUIT</th><th>Condición IVA</th><th>Email de acceso</th><th>Contraseña de acceso</th><th>Responsable</th><th>Estado</th></tr></thead>
  <tbody>
  <?php foreach ($clientes as $c): ?>
    <tr>
      <td><a class="fila-link" href="cliente.php?id=<?= (int)$c['id'] ?>"><?= h($c['razon_social']) ?></a></td>
      <td style="white-space:nowrap;font-variant-numeric:tabular-nums"><?= h(fmt_cuit($c['cuit'])) ?><?= copiar_cuit($c['cuit']) ?></td>
      <td><?= h($c['condicion_iva'] ?? '—') ?></td>
      <td style="font-size:13px"><?php if ($esAdmin): ?><form method="post" style="display:flex;flex-wrap:wrap;gap:4px;width:218px">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
        <input name="email_cliente" type="text" inputmode="email" value="<?= h($c['email'] ?? '') ?>" placeholder="<?= $c['admins'] ? 'acceso vía administrador' : 'sin email' ?>" style="padding:5px;width:170px" title="Uno o varios separados por coma. Vacío y ✓ le saca el email.">
        <button name="accion" value="email_cliente" class="btn-sec" title="Guardar (vacío = sacarle el email)"<?= !empty($c['email']) ? ' onclick="if(this.form.email_cliente.value.trim()===\'\')return confirm(\'¿Sacarle el email a ' . h(addslashes($c['razon_social'])) . '? Deja de recibir mails y pierde su acceso propio al portal.\')"' : '' ?>>✓</button>
        <?php if (!empty($c['email'])): ?><button name="accion" value="invitar" class="btn-sec" onclick="return confirm('¿Enviar link de acceso a <?= h($c['email']) ?>?')">Invitar</button>
          <button name="accion" value="link" class="btn-sec" title="Genera un link de ingreso para copiar y mandar por WhatsApp (vale 2 días)">Link</button><?php endif ?>
      </form><?php if (empty($c['email']) && $c['admins']): ?><div class="cuit" style="margin-top:4px">Lo ve: <?= h($c['admins']) ?></div><?php endif ?><?php else: ?><?= h($c['email'] ?? '—') ?><?php endif ?></td>
      <td style="font-size:13px;white-space:nowrap"><?php if (empty($c['email'])): ?><span class="cuit">primero el email</span>
        <?php elseif ($esAdmin): ?><form method="post" style="display:flex;gap:4px;align-items:center">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
          <input name="pass_cliente" type="text" autocomplete="off" minlength="8" placeholder="<?= in_array($c['metodo_cli'], ['password', 'ambos'], true) ? '•••••• (definida)' : 'vacío = generar' ?>" style="padding:5px;width:100px">
          <label title="Mandarle por mail la dirección del portal, su email y esta contraseña" style="font-size:12px;color:var(--mut);display:flex;gap:3px;align-items:center"><input type="checkbox" name="mail_pass" value="1">mail</label>
          <button name="accion" value="password" class="btn-sec" title="Guardar la contraseña (si lo dejás vacío se genera una)">✓</button>
        </form><?php else: ?><?= in_array($c['metodo_cli'], ['password', 'ambos'], true) ? 'Definida' : '—' ?><?php endif ?></td>
      <td><?php if ($esAdmin): ?><form method="post" style="margin:0">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="accion" value="responsable">
        <select name="responsable_id" onchange="this.form.submit()" style="padding:4px;width:130px;font-size:13px" title="Quién gestiona este cliente en el estudio"><option value="">—</option>
          <?php $enLista = false; foreach ($usuarios as $u): $sel = (int)$u['id'] === (int)$c['responsable_id']; $enLista = $enLista || $sel; ?><option value="<?= (int)$u['id'] ?>"<?= $sel ? ' selected' : '' ?>><?= h($u['nombre']) ?></option><?php endforeach ?>
          <?php if (!$enLista && $c['responsable_id']): ?><option value="<?= (int)$c['responsable_id'] ?>" selected><?= h(($c['responsable'] ?? '?') . ' (inactivo)') ?></option><?php endif ?>
        </select><noscript><button class="btn-sec">✓</button></noscript></form>
      <?php else: ?><?= h($c['responsable'] ?? '—') ?><?php endif ?></td>
      <td style="white-space:nowrap"><?= $c['activo'] ? '<span class="tag t-ok">Activo</span>' : '<span class="tag t-mut">Inactivo</span>' ?>
        <?php if ($esAdmin): ?><form method="post" style="display:flex;flex-direction:column;gap:4px;margin-top:6px;align-items:flex-start">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
        <button name="accion" value="actualizar_padron" class="btn-sec" title="<?= $c['padron_actualizado'] ? 'Última: ' . h(date('d/m/Y', strtotime($c['padron_actualizado']))) : 'Nunca consultado' ?>">Actualizar ARCA</button>
        <button name="accion" value="<?= $c['activo'] ? 'baja' : 'reactivar' ?>" class="btn-sec"><?= $c['activo'] ? 'Desactivar' : 'Reactivar' ?></button>
      </form><?php endif ?></td>
    </tr>
  <?php endforeach ?>
  <?php if (!$clientes): ?><tr><td colspan="7" style="color:var(--mut)">Todavía no hay clientes.</td></tr><?php endif ?>
  </tbody>
</table>
</div>

<?php if ($esAdmin): ?>
<h2>Usuarios del estudio</h2>
<?php $metNom = ['password' => 'Contraseña', 'google' => 'Google', 'ambos' => 'Google y contraseña']; ?>
<table><thead><tr><th>Nombre</th><th>Email</th><th>Rol</th><th>Ingreso</th><th>Último ingreso</th><th></th></tr></thead><tbody>
<?php foreach ($usuarios as $u): ?><tr><td><?= h($u['nombre']) ?></td><td><?= h($u['email']) ?></td><td><?= h($u['rol']) ?></td>
  <td><?= h($metNom[$u['metodo_ingreso']] ?? $u['metodo_ingreso']) ?></td>
  <td><?= $u['ultimo_login'] ? h(date('d/m/Y H:i', strtotime($u['ultimo_login']))) : '—' ?></td>
  <td><?php if ((int)$u['id'] !== (int)$user['uid']): ?><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><button name="accion" value="baja_usuario" class="btn-sec" onclick="return confirm('¿Desactivar este usuario?')">Desactivar</button></form><?php endif ?></td></tr><?php endforeach ?>
</tbody></table>
<form method="post" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;<?= $box ?>;margin-top:10px">
  <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="accion" value="usuario">
  <label>Nombre<br><input name="nombre" style="padding:7px"></label>
  <label>Email<br><input name="email" type="email" required style="padding:7px"></label>
  <label>Ingreso<br><select name="metodo" style="padding:7px"><option value="google">Google</option><option value="ambos">Google y contraseña</option><option value="password">Contraseña</option></select></label>
  <label>Contraseña (opcional si es solo Google)<br><input name="pass" type="password" minlength="10" style="padding:7px"></label>
  <label>Rol<br><select name="rol" style="padding:7px"><option>operador</option><option>lectura</option><option>admin</option></select></label>
  <label style="align-self:center"><input type="checkbox" name="avisar" value="1" checked> Avisarle por mail</label>
  <button type="submit">Crear / actualizar usuario</button>
  <p style="width:100%;color:var(--mut);font-size:13px;margin:4px 0 0">Para cambiar el ingreso o el rol de alguien, cargá su mismo email: se actualiza. Con Gmail, el email tiene que ser exactamente el de su cuenta de Google.</p>
</form>

<?php $cc = TM\Correo::config(); ?>
<h2 id="correo">Envío de mails</h2>
<form method="post" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;<?= $box ?>">
  <input type="hidden" name="csrf" value="<?= $csrf ?>">
  <p style="width:100%;margin:0 0 4px;font-size:14px">Ahora se envía <?= TM\Correo::usaSmtp() ? '<b>por SMTP desde ' . h($cc['usuario']) . '</b>' : '<b>con el correo del hosting</b> (sin autenticar: suele caer en spam o no llegar)' ?>.
    Para que lleguen bien, creá una casilla en cPanel › Cuentas de correo (p. ej. <code>reportes@<?= h(preg_replace(['/^(www|clientes)\./', '/:\d+$/'], '', (string)($_SERVER['HTTP_HOST'] ?? ''))) ?></code>) y cargala acá. Los datos están en cPanel › Cuentas de correo › Connect Devices.</p>
  <label>Servidor (saliente)<br><input name="smtp_host" value="<?= h($cc['host']) ?>" placeholder="mail.<?= h(preg_replace(['/^(www|clientes)\./', '/:\d+$/'], '', (string)($_SERVER['HTTP_HOST'] ?? 'tudominio'))) ?>" style="padding:7px;width:220px"></label>
  <label>Puerto<br><input name="smtp_port" value="<?= (int)$cc['port'] ?>" inputmode="numeric" style="padding:7px;width:70px"></label>
  <label>Seguridad<br><select name="smtp_seguridad" style="padding:7px"><?php foreach (['ssl' => 'SSL (465)', 'tls' => 'STARTTLS (587)', 'ninguna' => 'Ninguna'] as $k => $v): ?><option value="<?= $k ?>"<?= $cc['seguridad'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach ?></select></label>
  <label>Casilla (usuario)<br><input name="smtp_usuario" type="email" value="<?= h($cc['usuario']) ?>" placeholder="reportes@…" style="padding:7px;width:220px"></label>
  <label>Contraseña de la casilla<br><input name="smtp_pass" type="password" autocomplete="new-password" placeholder="<?= $cc['tiene_pass'] ? '•••••• (guardada)' : '' ?>" style="padding:7px;width:180px"></label>
  <label style="width:100%">Copia oculta (CCO) de todos los mails a clientes<br><input name="mail_cco" value="<?= h(implode(', ', TM\Correo::cco())) ?>" placeholder="tu@mail.com" style="padding:7px;width:360px">
    <span style="display:block;color:var(--mut);font-size:12.5px;margin-top:3px">Te llega una copia de cada mail (reportes, cierres, DDJJ y VEP, recibos, evolución, honorarios) para ver cómo lo recibe el cliente. El cliente no la ve. No incluye los mails de acceso al portal. Dejalo vacío para desactivarlo.</span></label>
  <button name="accion" value="correo">Guardar</button>
  <button name="accion" value="correo_prueba" class="btn-sec">Enviarme un mail de prueba</button>
  <p style="width:100%;color:var(--mut);font-size:13px;margin:4px 0 0">La contraseña se guarda cifrada. Si dejás el servidor vacío, se vuelve al correo del hosting. Desde esta casilla salen las invitaciones, los avisos de alta, las contraseñas y los reportes.</p>
</form>
<?php endif ?>
<?php layout_bottom();
