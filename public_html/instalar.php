<?php
// Instalador web de un solo uso (cPanel sin necesidad de consola).
// Crea config.php, la clave maestra, las tablas, el usuario admin y, opcionalmente, carga el certificado.
// Al terminar se bloquea solo. Igual conviene BORRAR este archivo del hosting después de usarlo.
declare(strict_types=1);

require __DIR__ . '/_boot.php';
$base = TM_APP;
$lock = "$base/private/instalado.lock";
if (is_file($lock)) { http_response_code(403); exit('Ya instalado. Borrá instalar.php del hosting.'); }
if (empty($_SERVER['HTTPS']) && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') {
    $aviso = 'Estás entrando por http. Activá el SSL del hosting y entrá por https antes de cargar claves.';
}

$errores = [];
$hecho = false;
$req = ['openssl', 'curl', 'pdo_mysql', 'dom', 'mbstring'];
$faltan = array_values(array_filter($req, fn($e) => !extension_loaded($e)));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$faltan) {
    $f = fn($k) => trim((string)($_POST[$k] ?? ''));
    $cuit = preg_replace('/\D/', '', $f('cuit'));
    if (strlen($cuit) !== 11) $errores[] = 'La CUIT del estudio debe tener 11 dígitos.';
    if (!filter_var($f('email'), FILTER_VALIDATE_EMAIL)) $errores[] = 'Email del administrador inválido.';
    if (strlen($_POST['admin_pass'] ?? '') < 10) $errores[] = 'La contraseña del administrador debe tener al menos 10 caracteres.';

    if (!$errores) {
        try {
            $dsn = "mysql:host={$f('db_host')};dbname={$f('db_name')};charset=utf8mb4";
            $pdo = new PDO($dsn, $f('db_user'), $_POST['db_pass'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            // 1. Tablas
            $sql = file_get_contents("$base/sql/schema.sql");
            $sql = preg_replace('/^--.*$/m', '', $sql);
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
                $pdo->exec(str_replace('CREATE TABLE ', 'CREATE TABLE IF NOT EXISTS ', $stmt));
            }

            // 2. Clave maestra (AES-256-GCM vía OpenSSL)
            require_once $base . '/src/Crypto.php';
            $keyFile = "$base/private/master.key";
            if (!is_file($keyFile)) file_put_contents($keyFile, \TM\Crypto::nuevaClaveMaestra() . "\n");
            @chmod($keyFile, 0400);
            \TM\Crypto::setKeyHex(file_get_contents($keyFile));
            $cifrar = fn(string $plain): string => \TM\Crypto::encrypt($plain);

            // 3. config.php
            $ambiente = $f('ambiente') === 'produccion' ? 'produccion' : 'homologacion';
            $cfg = require "$base/config/config.example.php";
            $cfg['db'] = ['dsn' => $dsn, 'user' => $f('db_user'), 'pass' => $_POST['db_pass'] ?? ''];
            $cfg['master_key_file'] = '__MASTER__';
            $cfg['ambiente'] = $ambiente;
            $cfg['cuit_estudio'] = $cuit;
            $php = "<?php\nreturn " . var_export($cfg, true) . ";\n";
            $php = str_replace("'__MASTER__'", "__DIR__ . '/../private/master.key'", $php);
            file_put_contents("$base/config/config.php", $php);

            // 4. Usuario administrador
            $st = $pdo->prepare('INSERT INTO usuarios (email, nombre, password_hash, rol) VALUES (?,?,?,\'admin\')
                                 ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash), rol=\'admin\', activo=1');
            $st->execute([$f('email'), $f('nombre') ?: 'Administrador', password_hash($_POST['admin_pass'], PASSWORD_DEFAULT)]);

            // 5. Certificado ARCA (opcional)
            $crtUp = $_FILES['crt']['tmp_name'] ?? '';
            $keyUp = $_FILES['key']['tmp_name'] ?? '';
            if ($crtUp && $keyUp && is_uploaded_file($crtUp) && is_uploaded_file($keyUp)) {
                $crt = file_get_contents($crtUp);
                $key = file_get_contents($keyUp);
                $info = openssl_x509_parse($crt);
                if (!$info) throw new RuntimeException('El certificado no es un PEM válido.');
                if (!openssl_x509_check_private_key($crt, $key)) throw new RuntimeException('La clave privada no corresponde al certificado.');
                $st = $pdo->prepare('REPLACE INTO credenciales (tipo, ambiente, cuit, usuario, secreto_cif, certificado, vence, activo)
                                     VALUES (\'certificado_arca\',?,?,?,?,?,?,1)');
                $st->execute([$ambiente, $cuit, $info['subject']['CN'] ?? null, $cifrar($key), $crt, date('Y-m-d', $info['validTo_time_t'])]);
                @unlink($crtUp); @unlink($keyUp);
            }

            file_put_contents($lock, date('c'));
            $hecho = true;
        } catch (Throwable $e) {
            $errores[] = $e->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Instalación · TM Estudio</title>
<style>
 body{margin:0;font:14px/1.5 system-ui,sans-serif;background:#f4f6f8;color:#18212b}
 form,.box{max-width:560px;margin:32px auto;background:#fff;border:1px solid #e3e7ec;border-radius:10px;padding:24px}
 h1{font-size:20px;margin:0 0 4px} h2{font-size:14px;margin:22px 0 8px;color:#1f5f8b;text-transform:uppercase;letter-spacing:.05em}
 label{display:block;margin:10px 0 4px;font-weight:500} input,select{width:100%;box-sizing:border-box;padding:9px;border:1px solid #c9d2dc;border-radius:7px;font:inherit}
 button{margin-top:20px;background:#1f5f8b;color:#fff;border:0;border-radius:8px;padding:11px 18px;font:inherit;font-weight:600;cursor:pointer}
 .err{background:#fde7e5;color:#a3241a;padding:10px 12px;border-radius:7px;margin-bottom:8px} .warn{background:#fff8e6;border:1px solid #f3d58a;padding:10px 12px;border-radius:7px} .mut{color:#5b6673;font-size:13px}
</style></head><body>
<?php if ($hecho): ?>
  <div class="box"><h1>Listo</h1>
    <p>Se crearon la configuración, la clave maestra, las tablas y el usuario administrador.</p>
    <p class="warn"><b>Ahora borrá <code>instalar.php</code> del hosting</b> por el administrador de archivos.</p>
    <p>Entrá al <a href="login.php">dashboard</a> y cargá tus clientes desde el menú Clientes.</p></div>
<?php else: ?>
<form method="post" enctype="multipart/form-data">
  <h1>Instalación del dashboard</h1>
  <p class="mut">Se usa una sola vez. Creá antes la base y su usuario en cPanel › Bases de datos MySQL (asigná el usuario a la base con todos los privilegios).</p>
  <?php if (!empty($aviso)): ?><p class="warn"><?= htmlspecialchars($aviso) ?></p><?php endif ?>
  <?php if ($faltan): ?><p class="err">Faltan extensiones de PHP: <?= htmlspecialchars(implode(', ', $faltan)) ?>. Activalas en el panel (versión de PHP) antes de seguir.</p><?php endif ?>
  <?php foreach ($errores as $e): ?><p class="err"><?= htmlspecialchars($e) ?></p><?php endforeach ?>

  <h2>Base de datos</h2>
  <label for="db_host">Servidor MySQL</label><input id="db_host" name="db_host" placeholder="localhost" required value="<?= htmlspecialchars($_POST['db_host'] ?? '') ?>">
  <label for="db_name">Nombre de la base</label><input id="db_name" name="db_name" placeholder="usuario_tm" required value="<?= htmlspecialchars($_POST['db_name'] ?? '') ?>">
  <label for="db_user">Usuario</label><input id="db_user" name="db_user" placeholder="usuario_tm" required value="<?= htmlspecialchars($_POST['db_user'] ?? '') ?>">
  <label for="db_pass">Contraseña</label><input id="db_pass" name="db_pass" type="password" required>

  <h2>Estudio</h2>
  <label for="cuit">CUIT del estudio (titular del certificado)</label><input id="cuit" name="cuit" inputmode="numeric" required value="<?= htmlspecialchars($_POST['cuit'] ?? '') ?>">
  <label for="ambiente">Ambiente de ARCA</label>
  <select id="ambiente" name="ambiente"><option value="homologacion">Homologación (pruebas)</option><option value="produccion">Producción</option></select>

  <h2>Administrador</h2>
  <label for="nombre">Nombre</label><input id="nombre" name="nombre" required value="<?= htmlspecialchars($_POST['nombre'] ?? '') ?>">
  <label for="email">Email</label><input id="email" name="email" type="email" required value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
  <label for="admin_pass">Contraseña (mínimo 10 caracteres)</label><input id="admin_pass" name="admin_pass" type="password" minlength="10" required>

  <h2>Certificado ARCA (opcional, se puede cargar después)</h2>
  <label for="crt">Certificado (.crt / .pem)</label><input id="crt" name="crt" type="file" accept=".crt,.pem,.cer">
  <label for="key">Clave privada (.key)</label><input id="key" name="key" type="file" accept=".key,.pem">
  <p class="mut">La clave privada queda cifrada en la base y no se guarda como archivo.</p>

  <button type="submit" <?= $faltan ? 'disabled' : '' ?>>Instalar</button>
</form>
<?php endif ?>
</body></html>
