<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Comprobantes;
use TM\Sct;
use TM\PortalIva;

$user = Auth::require();
Comprobantes::asegurarTablas();
Sct::asegurarColumnas();
PortalIva::asegurarColumnas();
$resultados = [];
$err = '';
$clienteSel = (int)($_POST['cliente_id'] ?? $_GET['cliente'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $user['rol'] !== 'lectura') {
    Auth::checkCsrf();
    @set_time_limit(300);
    $c = Db::one('SELECT id, cuit, razon_social, condicion_iva FROM clientes WHERE id=?', [$clienteSel]);
    // Se aceptan varios archivos a la vez (por ejemplo, las 12 DDJJ de IVA del año)
    $ups = [];
    if (!empty($_FILES['archivo']['name']) && is_array($_FILES['archivo']['name'])) {
        foreach ($_FILES['archivo']['name'] as $i => $n) {
            $ups[] = ['name' => $n, 'tmp_name' => $_FILES['archivo']['tmp_name'][$i], 'error' => $_FILES['archivo']['error'][$i]];
        }
    }
    $ups = array_values(array_filter($ups, fn($u) => $u['name'] !== ''));
    $errores = [];
    // La consulta de VEPs no necesita cliente: cada fila trae su CUIT
    $soloVeps = $ups && !array_filter($ups, fn($u) => !(is_uploaded_file($u['tmp_name']) && (
        (preg_match('/\.csv$/i', $u['name']) && TM\Veps::detectar($u['tmp_name']))
        || (preg_match('/\.pdf$/i', $u['name']) && (TM\Planes::es($bp = (string)file_get_contents($u['tmp_name'])) || TM\Planes::esPagos($bp)))
        || (preg_match('/\.(pdf|do)$/i', $u['name']) && TM\Arba::esAviso((string)file_get_contents($u['tmp_name']))))));
    if (!$c && !$soloVeps) {
        $err = 'Elegí el cliente.';
    } elseif (!$ups) {
        $err = 'No llegó ningún archivo. Si son muy grandes, probá con menos archivos o un rango de fechas más corto.';
    } else {
        foreach ($ups as $up) {
            try {
                if ($up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) throw new RuntimeException('no llegó completo (¿muy grande?).');
                // Consulta de VEPs: el nombre trae la CUIT del usuario que la bajó (puede ser el administrador); cada fila trae la del contribuyente
                if (preg_match('/\.csv$/i', $up['name']) && TM\Veps::detectar($up['tmp_name'])) {
                    $rv = TM\Veps::importar($up['tmp_name']);
                    $resultados[] = ['origen' => 'veps', 'archivo' => $up['name']] + $rv;
                    continue;
                }
                // El nombre que pone ARCA suele traer la CUIT: si no coincide con el cliente, no se importa
                if (preg_match('/(?:_|-)(\d{11})(?:_|-)/', $up['name'], $m) && $m[1] !== $c['cuit']) {
                    throw new RuntimeException("es de la CUIT {$m[1]} y elegiste a {$c['razon_social']} ({$c['cuit']}). No se importó.");
                }
                if (str_ends_with(strtolower($up['name']), '.xls') && TM\Xls::esXls($up['tmp_name'])) {
                    // Excel viejo de ARCA (p. ej. Cuentas Tributarias): se convierte a CSV
                    $tmpCsv = tempnam(sys_get_temp_dir(), 'xls');
                    TM\Xls::aCsv($up['tmp_name'], $tmpCsv);
                    $up = ['name' => preg_replace('/\.xls$/i', '.csv', $up['name']), 'tmp_name' => $tmpCsv] + $up;
                    register_shutdown_function(fn() => @unlink($tmpCsv));
                }
                if (str_ends_with(strtolower($up['name']), '.xlsx')) {
                    $d = Comprobantes::leerAconpy($up['tmp_name']);
                    if ($d === null) throw new RuntimeException('Excel no reconocido: por ahora se importan los "Comprobantes de ventas / compras" de Aconpy.');
                    if ($d['cuit'] && $d['cuit'] !== $c['cuit']) throw new RuntimeException("es de la CUIT {$d['cuit']} ({$d['empresa']}) y elegiste a {$c['razon_social']} ({$c['cuit']}). No se importó.");
                    $resultados[] = Comprobantes::importarAconpy($c, $d);
                    continue;
                }
                if (preg_match('/\.pdf$/i', $up['name']) && TM\Planes::esPagos($bytesPg = (string)file_get_contents($up['tmp_name']))) {
                    $d = TM\Planes::leerPagos($bytesPg);
                    $cPl = Db::one('SELECT id, razon_social FROM clientes WHERE cuit=?', [$d['cuit']]);
                    if (!$cPl) throw new RuntimeException("el detalle de pagos del plan {$d['nro_plan']} es de la CUIT {$d['cuit']}, que no es cliente del dashboard. Dalo de alta y volvé a subirlo.");
                    TM\Planes::importarPagos((int)$cPl['id'], $d, $up['name']);
                    $resultados[] = ['origen' => 'plan', 'archivo' => $up['name'], 'plan' => $d['nro_plan'] . ' · detalle de pagos', 'cuotas' => count($d['pagos']), 'total' => array_sum(array_column($d['pagos'], 'total')), 'cid' => (int)$cPl['id'], 'cliente' => $cPl['razon_social']];
                    continue;
                }
                if (preg_match('/\.pdf$/i', $up['name']) && TM\Planes::es($bytesPl = (string)file_get_contents($up['tmp_name']))) {
                    $pl = TM\Planes::leer($bytesPl);
                    $cPl = Db::one('SELECT id, razon_social FROM clientes WHERE cuit=?', [$pl['cuit']]);
                    if (!$cPl) throw new RuntimeException("el plan {$pl['nro_plan']} es de la CUIT {$pl['cuit']} ({$pl['nombre']}), que no es cliente del dashboard. Dalo de alta y volvé a subirlo.");
                    TM\Planes::importar((int)$cPl['id'], $pl, $up['name']);
                    $resultados[] = ['origen' => 'plan', 'archivo' => $up['name'], 'plan' => $pl['nro_plan'], 'cuotas' => count($pl['cuotas']), 'total' => $pl['total'], 'cid' => (int)$cPl['id'], 'cliente' => $cPl['razon_social']];
                    continue;
                }
                if (preg_match('/\.(pdf|do)$/i', $up['name']) && TM\Arba::esAviso($bytesUp = (string)file_get_contents($up['tmp_name']))) {
                    // El aviso trae la CUIT: se carga al cliente que corresponda, sin tener que elegirlo
                    $a = TM\Arba::leerAviso($bytesUp);
                    $cAv = Db::one('SELECT id, cuit, razon_social FROM clientes WHERE cuit=?', [$a['cuit']]);
                    if (!$cAv) throw new RuntimeException("el aviso de deudas es de la CUIT {$a['cuit']}, que no es cliente del dashboard. No se importó.");
                    if ($c && $a['cuit'] !== $c['cuit']) throw new RuntimeException("el aviso de deudas es de la CUIT {$a['cuit']} ({$cAv['razon_social']}) y elegiste a {$c['razon_social']} ({$c['cuit']}). No se importó.");
                    TM\Arba::importarAviso((int)$cAv['id'], $a, $up['name']);
                    $resultados[] = ['origen' => 'arba_aviso', 'archivo' => $up['name'], 'fecha' => $a['fecha'], 'total' => $a['total'], 'cid' => (int)$cAv['id'], 'cliente' => $cAv['razon_social']];
                    continue;
                }
                if (str_ends_with(strtolower($up['name']), '.pdf')) {
                    $resultados[] = ['origen' => 'portal_iva', 'archivo' => $up['name']] + PortalIva::importar((int)$c['id'], $c['cuit'], (string)file_get_contents($up['tmp_name']));
                    continue;
                }
                foreach (Comprobantes::extraerCsv($up['tmp_name'], $up['name']) as $csv) {
                    $resultados[] = Sct::detectar($csv)
                        ? ['origen' => 'sct'] + Sct::importar((int)$c['id'], $c['cuit'], $csv)
                        : Comprobantes::importar((int)$c['id'], $c['cuit'], $csv);
                }
            } catch (Throwable $e) {
                $errores[] = $up['name'] . ': ' . $e->getMessage();
            }
        }
        if ($errores) $err = implode("\n", $errores);
    }
}

$clientes = Db::all('SELECT id, razon_social, cuit FROM clientes WHERE activo=1 ORDER BY razon_social');
$ultimas = Db::all("SELECT l.creado, l.detalle, c.razon_social FROM sync_log l JOIN clientes c ON c.id=l.cliente_id
                    WHERE l.proceso IN ('mis_comprobantes','sct','portal_iva') ORDER BY l.id DESC LIMIT 10");

layout_top('Importar', $user); ?>
<h1>Importar archivos de ARCA</h1>
<p class="sub" style="margin-bottom:12px">También podés dejarlos en Drive y el dashboard los toma solo: <a href="drive.php">Archivos desde Drive</a>.</p>
<p style="color:var(--mut)"><b>Mis Comprobantes:</b> Emitidos o Recibidos › consultá el rango de fechas › Descargar CSV. Subí el .zip tal como se baja (o el .csv). Si subís el mismo período otra vez, se actualiza: no se duplica.<br>
<b>Cuentas Tributarias:</b> consulta de deudas › Exportar (CSV). Cada archivo es una foto al día de emisión y reemplaza la anterior de esa fecha.<br>
<b>Portal IVA:</b> el PDF de la DDJJ presentada (F.2051). Podés subir varios meses juntos; una rectificativa reemplaza a la original.<br>
<b>Consulta de VEPs</b> (pagos): el CSV de ARCA; no hace falta elegir cliente, cada pago se asigna por su CUIT aunque lo haya bajado el administrador.<br>
<b>Plan de facilidades</b>: los PDF de Mis Facilidades, el cronograma de cuotas y el detalle de pagos; no hace falta elegir cliente, van a la CUIT del plan.<br>
<b>ARBA:</b> el Aviso de Deudas de Ingresos Brutos (se descarga como <code>generarAvisoPDFSSO.do</code>; se puede subir así o renombrado a .pdf).</p>

<?php if ($err): ?><div class="aviso" style="background:#fef3f2;border-color:#fecdca;white-space:pre-line"><?= h($err) ?></div><?php endif ?>
<?php foreach ($resultados as $r): ?>
  <?php if ($r['origen'] === 'plan'): ?>
  <div class="aviso" style="background:#ecfdf3;border-color:#abefc6"><b>Plan de facilidades <?= h($r['plan']) ?>:</b> <?= (int)$r['cuotas'] ?> cuotas por $ <?= number_format((float)$r['total'], 2, ',', '.') ?> · <?= h($r['cliente']) ?>
    · <a href="cliente.php?id=<?= (int)$r['cid'] ?>#planes">Ver en la ficha</a></div>
  <?php continue; endif ?>
  <?php if ($r['origen'] === 'veps'): ?>
  <div class="aviso" style="background:#ecfdf3;border-color:#abefc6"><b>Consulta de VEPs:</b> <?= (int)$r['filas'] ?> VEP (<?= (int)$r['pagados'] ?> pagados)
    <?= $r['clientes'] ? ' de ' . h(implode(', ', $r['clientes'])) : '' ?><?= $r['sin_cliente'] ? ' · CUIT que no son clientes: ' . h(implode(', ', $r['sin_cliente'])) : '' ?>
</div>
  <?php continue; endif ?>
  <?php if ($r['origen'] === 'arba_aviso'): ?>
  <div class="aviso" style="background:#ecfdf3;border-color:#abefc6"><b>Aviso de deudas ARBA al <?= h(date('d/m/Y', strtotime($r['fecha']))) ?> · <?= h($r['cliente'] ?? '') ?>:</b> deuda $ <?= number_format((float)$r['total'], 2, ',', '.') ?>
    · <a href="cliente.php?id=<?= (int)($r['cid'] ?? $clienteSel) ?>#pagos">Ver los pagos</a></div>
  <?php continue; endif ?>
  <?php if ($r['origen'] === 'portal_iva'): ?>
  <div class="aviso" style="background:<?= $r['omitida'] ? '#fffaeb;border-color:#fedf89' : '#ecfdf3;border-color:#abefc6' ?>">
    <b>DDJJ IVA <?= h(substr($r['periodo'], 4, 2) . '/' . substr($r['periodo'], 0, 4)) ?></b> (<?= h($r['secuencia']) ?>, presentada el <?= h((string)$r['fecha']) ?>):
    <?php if ($r['omitida']): ?>no se importó porque ya hay una rectificativa posterior cargada.
    <?php else: ?>débito $ <?= number_format((float)$r['debito'], 2, ',', '.') ?> · crédito $ <?= number_format((float)$r['credito'], 2, ',', '.') ?>
      · <?= $r['saldo'] !== null && $r['saldo'] < 0 ? 'saldo técnico a favor $ ' . number_format(-$r['saldo'], 2, ',', '.') : 'saldo $ ' . number_format((float)$r['saldo'], 2, ',', '.') ?>
      <?php if ($r['a_pagar']): ?> · <b>a pagar $ <?= number_format((float)$r['a_pagar'], 2, ',', '.') ?></b><?php endif ?>
    <?php endif ?>
  </div>
  <?php continue; endif ?>
  <?php if ($r['origen'] === 'sct'): ?>
  <div class="aviso" style="background:#ecfdf3;border-color:#abefc6">
    <b>Cuentas Tributarias al <?= h(date('d/m/Y', strtotime($r['fecha']))) ?>:</b> <?= (int)$r['filas'] ?> conceptos ·
    saldo $ <?= number_format($r['saldo'], 2, ',', '.') ?> + intereses $ <?= number_format($r['intereses'], 2, ',', '.') ?>
    = <b>$ <?= number_format($r['total'], 2, ',', '.') ?></b>
    <br><a href="cliente.php?id=<?= $clienteSel ?>#sct">Ver en la ficha del cliente</a>
  </div>
  <?php continue; endif ?>
  <div class="aviso" style="background:#ecfdf3;border-color:#abefc6">
    <b><?= h(ucfirst($r['origen'])) ?>s:</b> <?= (int)$r['filas'] ?> comprobantes del <?= h(date('d/m/Y', strtotime($r['desde']))) ?> al <?= h(date('d/m/Y', strtotime($r['hasta']))) ?>
    · <?= (int)$r['nuevos'] ?> nuevos · <?= (int)$r['actualizados'] ?> actualizados
    <?php foreach ($r['avisos'] as $a): ?><br><span class="tag t-amb"><?= h($a) ?></span><?php endforeach ?>
    <br><a href="cliente.php?id=<?= $clienteSel ?>#facturacion">Ver el resumen del cliente</a>
  </div>
<?php endforeach ?>

<?php if ($user['rol'] !== 'lectura'): ?>
<form method="post" enctype="multipart/form-data" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;background:#fff;border:1px solid var(--line);border-radius:8px;padding:16px">
  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
  <label>Cliente<br><select name="cliente_id" style="padding:7px;min-width:280px"><option value="">Elegí…</option>
    <?php foreach ($clientes as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $c['id'] == $clienteSel ? 'selected' : '' ?>><?= h($c['razon_social']) ?> · <?= h($c['cuit']) ?></option><?php endforeach ?>
  </select></label>
  <label>Archivos (.zip, .csv, .xls, .pdf o .xlsx, podés elegir varios)<br><input type="file" name="archivo[]" accept=".zip,.csv,.xls,.pdf,.xlsx,.do" multiple required></label>
  <button type="submit">Importar</button>
</form>
<p style="color:var(--mut);font-size:13px">El sistema detecta solo si es Mis Comprobantes (emitidos o recibidos), Cuentas Tributarias o una DDJJ de IVA, y controla que la CUIT del archivo sea la del cliente.</p>
<?php endif ?>

<h2>Últimas importaciones</h2>
<table><tbody>
<?php foreach ($ultimas as $l): ?><tr><td><?= h(date('d/m H:i', strtotime($l['creado']))) ?></td><td><?= h($l['razon_social']) ?></td><td><?= h($l['detalle']) ?></td></tr><?php endforeach ?>
<?php if (!$ultimas): ?><tr><td style="color:var(--mut)">Todavía no hay importaciones.</td></tr><?php endif ?>
</tbody></table>
<?php layout_bottom();
