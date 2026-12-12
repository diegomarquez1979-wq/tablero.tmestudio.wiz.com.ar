<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Drive;

$user = Auth::require();
if ($user['rol'] === 'lectura') { http_response_code(403); exit('Sin permiso.'); }
Drive::asegurarTablas();
$msg = ''; $err = ''; $res = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    try {
        if (($_POST['accion'] ?? '') === 'config' && $user['rol'] === 'admin') {
            $json = null;
            if (!empty($_FILES['cuenta']['tmp_name']) && is_uploaded_file($_FILES['cuenta']['tmp_name'])) {
                $json = (string)file_get_contents($_FILES['cuenta']['tmp_name']);
                @unlink($_FILES['cuenta']['tmp_name']);
            }
            Drive::guardarConfig($json, (string)($_POST['carpeta'] ?? ''), (string)($_POST['carpeta_comp'] ?? ''));
            $msg = 'Configuración guardada.';
        }
        if (($_POST['accion'] ?? '') === 'sync') {
            @set_time_limit(300);
            $res = Drive::sincronizar(15);
        }
        if (($_POST['accion'] ?? '') === 'reintentar' && $user['rol'] === 'admin') {
            Db::exec("DELETE FROM drive_archivos WHERE estado='error'");
            $msg = 'Los archivos con error se van a volver a procesar en la próxima sincronización.';
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

// Vuelta del alta de un cliente nuevo: se sigue con la importación
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['continuar'])) {
    $msg = $_SESSION['flash_drive'] ?? '';
    unset($_SESSION['flash_drive']);
    try { @set_time_limit(300); $res = Drive::sincronizar(15); } catch (Throwable $e) { $err = $e->getMessage(); }
}

$cfg = Drive::config();
$pendAlta = Drive::clientesNuevos();
$log = Db::all('SELECT d.*, c.razon_social FROM drive_archivos d LEFT JOIN clientes c ON c.id=d.cliente_id ORDER BY d.procesado DESC LIMIT 60');
$ult = Db::one("SELECT creado, detalle, ok FROM sync_log WHERE proceso='drive' ORDER BY id DESC LIMIT 1");

layout_top('Drive', $user); ?>
<div class="cab"><div>
  <h1>Archivos desde Google Drive</h1>
  <p class="sub">El dashboard revisa la carpeta e importa los archivos nuevos o modificados. No mueve ni borra nada de tu Drive.</p>
</div>
<?php if ($cfg['cuenta'] && $cfg['carpeta']): ?>
  <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><button name="accion" value="sync"><?= icono('sync', 16) ?>Sincronizar Drive</button></form>
<?php endif ?>
</div>

<?php if ($msg): ?><div class="aviso ok"><?= h($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="aviso error"><?= h($err) ?></div><?php endif ?>
<?php if ($res): ?>
  <div class="aviso <?= $res['error'] ? '' : 'ok' ?>" style="display:block">
    <b><?= (int)$res['nuevos'] ?> archivos nuevos · <?= (int)$res['ok'] ?> importados · <?= (int)$res['error'] ?> con error · <?= (int)$res['ignorado'] ?> ignorados</b>
    <?= $res['pendientes'] ? ' · quedan ' . (int)$res['pendientes'] . ' para la próxima sincronización' : '' ?>
    <ul style="margin:8px 0 0;padding-left:18px"><?php foreach ($res['lineas'] as $l): ?><li><?= h($l) ?></li><?php endforeach ?></ul>
  </div>
<?php endif ?>

<?php if ($pendAlta): ?>
  <div class="card" style="margin-bottom:18px;border-color:#fedf89;background:#fffaeb">
    <b>Clientes nuevos en Drive</b>
    <p class="nota" style="margin:4px 0 10px">Hay carpetas con una CUIT que todavía no está dada de alta. Sus archivos quedan en espera: dalos de alta y la importación continúa sola.</p>
    <table style="background:transparent">
      <?php foreach ($pendAlta as $cuit => $p): $cuit = (string)$cuit; ?>
        <tr><td style="white-space:nowrap"><span class="cuit"><?= h(fmt_cuit($cuit)) ?></span></td>
          <td><?= h($p['nombre'] ?: '(sin nombre)') ?></td>
          <td style="color:var(--mut)"><?= (int)$p['archivos'] ?> archivo(s) en espera</td>
          <td style="text-align:right"><?php if ($user['rol'] === 'admin'): ?><a class="btn" href="clientes.php?<?= h(http_build_query(['alta' => $cuit, 'nombre' => $p['nombre'], 'volver' => 'drive'])) ?>#alta">Dar de alta</a><?php else: ?><span class="nota">Lo da de alta un administrador</span><?php endif ?></td></tr>
      <?php endforeach ?>
    </table>
  </div>
<?php endif ?>

<div class="kpis">
  <div class="kpi"><div class="l">Estado</div><div class="n" style="font-size:18px"><?= $cfg['cuenta'] && $cfg['carpeta'] ? '<span class="tag t-ok">Conectado</span>' : '<span class="tag t-mut">Sin configurar</span>' ?></div>
    <div class="d"><?= $cfg['email'] ? 'Cuenta: ' . h($cfg['email']) : 'Falta la cuenta de servicio' ?></div></div>
  <div class="kpi"><div class="l">Última sincronización</div><div class="n" style="font-size:18px"><?= $ult ? h(date('d/m H:i', strtotime($ult['creado']))) : '—' ?></div><div class="d"><?= h($ult['detalle'] ?? '') ?></div></div>
</div>

<?php if ($user['rol'] === 'admin'): ?>
<details class="card" style="margin-bottom:18px" <?= $cfg['cuenta'] && $cfg['carpeta'] ? '' : 'open' ?>>
  <summary style="font-weight:600;color:var(--acc)">Configuración</summary>
  <ol style="color:var(--mut);padding-left:20px">
    <li>En <b>console.cloud.google.com</b>, proyecto "TM Dashboard": <b>APIs y servicios › Biblioteca › Google Drive API › Habilitar</b>.</li>
    <li><b>IAM y administración › Cuentas de servicio › Crear</b> (por ejemplo "tm-importador"). Entrá a la cuenta › <b>Claves › Agregar clave › JSON</b>: se descarga un archivo.</li>
    <li>En Drive, compartí la carpeta de entrada con el email de la cuenta (termina en <code>.iam.gserviceaccount.com</code>) como <b>Lector</b>.</li>
    <li>Subí acá el JSON y pegá el link de la carpeta.</li>
  </ol>
  <form method="post" enctype="multipart/form-data" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="accion" value="config">
    <label>Clave JSON de la cuenta de servicio<?= $cfg['cuenta'] ? ' (dejalo vacío para mantener la actual)' : '' ?><br><input type="file" name="cuenta" accept=".json"></label>
    <label style="flex:1;min-width:280px">Link o ID de la carpeta de entrada (<code>__TMDASHBOARD</code>)<br><input name="carpeta" required value="<?= h($cfg['carpeta'] ?? '') ?>" placeholder="https://drive.google.com/drive/folders/…" style="width:100%"></label>
    <label style="flex:1;min-width:280px">Carpeta general de comprobantes (opcional: es más rápido cargar la de cada cliente en su ficha)<br><input name="carpeta_comp" value="<?= h($cfg['comprobantes'] ?? '') ?>" placeholder="https://drive.google.com/drive/folders/…" style="width:100%"></label>
    <button type="submit">Guardar</button>
  </form>
  <p class="nota">La clave se guarda cifrada. La cuenta solo tiene permiso de lectura y solo ve la carpeta que le compartís.</p>
</details>
<?php endif ?>

<div class="card" style="margin-bottom:18px">
  <b>Cómo organizar la carpeta</b>
  <ul style="color:var(--mut);margin:8px 0 0;padding-left:20px">
    <li>Una subcarpeta por cliente cuyo nombre <b>empiece con la CUIT</b>: <code>27246696409 - DEL CASTILLO</code>. Adentro, los archivos tal como se descargan (podés usar más subcarpetas).</li>
    <li>Formatos que entiende hoy: Mis Comprobantes (.zip o .csv de ARCA, o los Excel "Comprobantes de ventas / compras" de Aconpy), Cuentas Tributarias (.csv) y DDJJ de IVA F.2051 (.pdf). Los demás quedan como "ignorados" hasta que se agreguen.</li>
    <li>Si reemplazás un archivo por una versión nueva, se vuelve a importar. Repetir datos no duplica: se actualizan.</li>
    <li>Los Excel de Aconpy reemplazan los comprobantes de su período (Desde–Hasta): el último que subas de ese mes es el que vale.</li>
    <li>Si aparece una carpeta con una CUIT que no es cliente, sus archivos esperan hasta que la des de alta.</li>
  </ul>
  <b style="display:block;margin-top:12px">Carpeta de comprobantes de liquidación</b>
  <ul style="color:var(--mut);margin:8px 0 0;padding-left:20px">
    <li>En la <b>ficha de cada cliente</b> pegás el link de su carpeta (<code>CUIT - Razón social</code>, compartida con la cuenta como <b>Lector</b>). La revisión entra solo en esas carpetas y en las de este año y el anterior: <code>IVA / 2026 / f2051-30719331714-DDJJ-1126.pdf</code>. Desde la ficha, "Sincronizar" lee solo la de ese cliente.</li>
    <li>Adentro, una subcarpeta por impuesto: <?= h(implode(', ', array_map(fn($k, $v) => $k . ' (' . implode(' + ', array_map([TM\Obligaciones::class, 'corto'], $v)) . ')', array_keys(TM\Liquidaciones::SUBCARPETAS), TM\Liquidaciones::SUBCARPETAS))) ?>. Solo se revisan las de los impuestos que el cliente tiene cargados.</li>
    <li>El nombre dice todo: formulario, CUIT, <b>DDJJ</b> o <b>VEP</b> y período (MMAA). La DDJJ marca la obligación como presentada (fecha, n° de transacción, saldo a pagar); el VEP registra el pago (importe, n° de VEP, fecha).</li>
    <li>Formularios que reconoce hoy: <?= h(implode(', ', array_map(fn($f, $c) => 'F.' . $f . ' ' . TM\Obligaciones::corto($c), array_keys(TM\Liquidaciones::FORMULARIOS), TM\Liquidaciones::FORMULARIOS))) ?>. Si no reconoce el formulario, usa el nombre de la carpeta (IVA, IIBB, F931, Monotributo…).</li>
    <li>Los archivos con otro nombre se ignoran. No se mueve ni se borra nada.</li>
  </ul>
</div>

<h2>Archivos procesados
  <?php if ($user['rol'] === 'admin' && array_filter($log, fn($l) => $l['estado'] === 'error')): ?>
    <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><button name="accion" value="reintentar" class="btn-sec" style="min-height:30px;font-size:13px">Reintentar los que dieron error</button></form>
  <?php endif ?>
</h2>
<table>
  <thead><tr><th>Procesado</th><th>Archivo</th><th>Cliente</th><th>Estado</th><th>Detalle</th></tr></thead>
  <tbody>
  <?php foreach ($log as $l): ?>
    <tr><td style="white-space:nowrap"><?= h(date('d/m H:i', strtotime($l['procesado']))) ?></td>
      <td style="font-size:13px"><?= $l['carpeta'] ? '<span class="cuit">' . h($l['carpeta']) . ' /</span><br>' : '' ?><?= h($l['nombre']) ?></td>
      <td><?= $l['cliente_id'] ? '<a class="fila-link" href="cliente.php?id=' . (int)$l['cliente_id'] . '">' . h($l['razon_social']) . '</a>' : '—' ?></td>
      <td><span class="tag <?= ['ok' => 't-ok', 'error' => 't-red', 'ignorado' => 't-mut'][$l['estado']] ?>"><?= h(['ok' => 'Importado', 'error' => 'Error', 'ignorado' => 'Ignorado'][$l['estado']]) ?></span></td>
      <td style="font-size:13px;color:var(--mut)"><?= h($l['detalle']) ?></td></tr>
  <?php endforeach ?>
  <?php if (!$log): ?><tr><td colspan="5" style="color:var(--mut)">Todavía no se procesó ningún archivo.</td></tr><?php endif ?>
  </tbody>
</table>
<?php layout_bottom();
