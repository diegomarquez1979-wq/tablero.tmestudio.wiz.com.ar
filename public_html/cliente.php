<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Ventanilla;

$user = Auth::require();
$esCli = TM\Auth::esCliente($user);
$puede = TM\Acceso::puedeEditar($user);
TM\Acceso::asegurarTablas();
$id = TM\Acceso::clienteVisible($user, (int)($_GET['id'] ?? $_POST['cliente_id'] ?? 0));
TM\Padron::asegurarColumnas();
TM\Comprobantes::asegurarTablas();
TM\Obligaciones::asegurarTablas();
$sync = TM\Resumen::sincronizaciones($id);
$c = Db::one('SELECT * FROM clientes WHERE id=?', [$id]) ?? exit('Cliente inexistente');
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $puede) {
    Auth::checkCsrf();
    $acc = $_POST['accion'] ?? '';
    if ($acc === 'vincular') {
        $otro = (int)($_POST['otro_id'] ?? 0);
        try {
            if (!Db::one('SELECT id FROM clientes WHERE id=?', [$otro])) throw new RuntimeException('Elegí el cliente a vincular.');
            ($_POST['sentido'] ?? '') === 'administra'
                ? TM\Acceso::vincular($otro, $id, (string)$_POST['rol'], !empty($_POST['acceso']))
                : TM\Acceso::vincular($id, $otro, (string)$_POST['rol'], !empty($_POST['acceso']));
            $_SESSION['flash_msg'] = 'Vínculo guardado.';
        } catch (Throwable $e) { $_SESSION['flash_err'] = $e->getMessage(); }
        header('Location: cliente.php?id=' . $id . '#vinculos'); exit;
    }
    if ($acc === 'carpeta_comp' || $acc === 'revisar_comp') {
        try {
            if ($acc === 'carpeta_comp') {
                TM\Drive::guardarCarpetaCliente($id, (string)($_POST['carpeta_comp'] ?? ''));
                $_SESSION['flash_msg'] = trim((string)($_POST['carpeta_comp'] ?? '')) === '' ? 'Carpeta de comprobantes quitada.' : 'Carpeta de comprobantes guardada. Tocá "Sincronizar" para leerla.';
            } else {
                TM\Drive::asegurarTablas();
                if (empty(Db::one('SELECT drive_comprobantes FROM clientes WHERE id=?', [$id])['drive_comprobantes'])) {
                    throw new RuntimeException('Este cliente no tiene carpeta de comprobantes: pegá el link en Configuración (al pie de la ficha).');
                }
                @set_time_limit(300);
                $r = TM\Drive::sincronizar(60, $id);
                $_SESSION['flash_diag'] = $r['diag'] ?? [];
                $_SESSION['flash_msg'] = "Comprobantes sincronizados: {$r['ok']} importados, {$r['error']} con error, {$r['ignorado']} ignorados" . ($r['pendientes'] ? ", {$r['pendientes']} quedan para la próxima" : '') . '.'
                    . ($r['nuevos'] === 0 ? ' No había archivos nuevos.' : '');
            }
        } catch (Throwable $e) { $_SESSION['flash_err'] = $e->getMessage(); }
        header('Location: cliente.php?id=' . $id . ($acc === 'carpeta_comp' ? '#configuracion' : '')); exit;
    }
    if ($acc === 'sueldos_modo') {
        TM\Sueldos::guardarModo($id, (string)($_POST['sueldos_modo'] ?? ''));
        $_SESSION['flash_msg'] = 'Liquidación de sueldos: ' . mb_strtolower(TM\Sueldos::MODOS[TM\Sueldos::modo($id)]) . '.';
        header('Location: cliente.php?id=' . $id . '#sueldos'); exit;
    }
    if ($acc === 'evolucion_guardar' || $acc === 'evolucion_prueba') {
        try {
            if ($acc === 'evolucion_guardar') {
                TM\EnvioEvolucion::activar($id, !empty($_POST['envio_evolucion']));
                $_SESSION['flash_msg'] = !empty($_POST['envio_evolucion']) ? 'Listo: este cliente va a recibir la evolución de facturación los lunes.' : 'Envío de la evolución desactivado para este cliente.';
            } else {
                $yo = (string)(Db::one('SELECT email FROM usuarios WHERE id=?', [(int)$user['uid']])['email'] ?? '');
                if ($yo === '') throw new RuntimeException('Tu usuario no tiene email.');
                @set_time_limit(120);
                $r = TM\EnvioEvolucion::enviarCliente($c, new DateTimeImmutable('today'), $yo);
                if ($r['estado'] !== 'enviado') throw new RuntimeException($r['detalle']);
                $_SESSION['flash_msg'] = 'Prueba enviada a ' . $yo . ' (con los datos que recibiría el lunes).';
            }
        } catch (Throwable $e) { $_SESSION['flash_err'] = $e->getMessage(); }
        header('Location: cliente.php?id=' . $id . '#evolucion'); exit;
    }
    if (in_array($acc, ['marcar', 'desmarcar', 'impuestos', 'importe', 'liquidador'], true)) {
        try {
            if ($acc === 'importe') {
                $v = trim((string)($_POST['importe'] ?? ''));
                TM\Obligaciones::guardarImporte($id, (string)$_POST['codigo'], (string)$_POST['periodo'], $v === '' ? null : (float)TM\Planilla::num($v), (int)$user['uid']);
                $_SESSION['flash_msg'] = 'Importe de ' . TM\Obligaciones::corto((string)$_POST['codigo']) . ' ' . TM\Obligaciones::etiquetaPeriodo((string)$_POST['periodo']) . ' guardado.';
            } elseif ($acc === 'liquidador') {
                $uid = (int)($_POST['liquidador'] ?? 0);
                if ($uid && !in_array($uid, array_map('intval', array_column(TM\Obligaciones::usuariosEstudio(), 'id')), true)) throw new RuntimeException('Usuario inválido.');
                TM\Obligaciones::asignarLiquidador($id, (string)$_POST['codigo'], (string)$_POST['periodo'], $uid ?: null);
                $_SESSION['flash_msg'] = TM\Obligaciones::corto((string)$_POST['codigo']) . ' ' . TM\Obligaciones::etiquetaPeriodo((string)$_POST['periodo']) . ': ' . ($uid ? 'liquidado por ' . (Db::one('SELECT nombre FROM usuarios WHERE id=?', [$uid])['nombre'] ?? '') . '.' : 'sin liquidador asignado.');
            } elseif ($acc === 'marcar') {
                TM\Obligaciones::marcar($id, (string)$_POST['codigo'], (string)$_POST['periodo'], (string)($_POST['fecha'] ?? '') ?: null,
                    trim((string)($_POST['nro'] ?? '')), trim((string)($_POST['nota'] ?? '')), (int)$user['uid']);
                TM\Obligaciones::liquidadorPorDefecto($id, (string)$_POST['codigo'], (string)$_POST['periodo'], (int)$user['uid']);
                $_SESSION['flash_msg'] = TM\Obligaciones::corto((string)$_POST['codigo']) . ' ' . TM\Obligaciones::etiquetaPeriodo((string)$_POST['periodo']) . ' marcado como ' . (TM\Sueldos::es((string)$_POST['codigo']) ? mb_strtolower(TM\Sueldos::hecho((string)$_POST['codigo'])) . '.' : (TM\Obligaciones::esPago((string)$_POST['codigo']) ? 'pagado.' : 'presentado.'));
            } elseif ($acc === 'desmarcar') {
                TM\Obligaciones::desmarcar($id, (string)$_POST['codigo'], (string)$_POST['periodo']);
                $_SESSION['flash_msg'] = TM\Obligaciones::corto((string)$_POST['codigo']) . ' ' . TM\Obligaciones::etiquetaPeriodo((string)$_POST['periodo']) . ' quedó como no ' . (TM\Sueldos::es((string)$_POST['codigo']) ? 'hecho.' : (TM\Obligaciones::esPago((string)$_POST['codigo']) ? 'pagado.' : 'presentado.'));
            } else {
                $arca = array_keys(array_filter(TM\Obligaciones::delCliente($id), fn($o) => $o === 'arca'));
                TM\Obligaciones::guardarCliente($id, array_merge((array)($_POST['imp'] ?? []), TM\Obligaciones::nuevosDesdeForm((array)($_POST['nuevo'] ?? []))), $arca);
                TM\Obligaciones::guardarFormas($id, (array)($_POST['forma'] ?? []));
                if (isset($_POST['fecha_balance'])) TM\Obligaciones::guardarFechaBalance($id, (string)$_POST['fecha_balance']);
                if (isset($_POST['inicio_actividades'])) TM\Obligaciones::guardarInicio($id, (string)$_POST['inicio_actividades']);
                $_SESSION['flash_msg'] = 'Impuestos del cliente guardados.';
            }
        } catch (Throwable $e) { $_SESSION['flash_err'] = $e->getMessage(); }
        $volver = ($_POST['volver'] ?? '') === 'tablero'
            ? 'index.php?' . http_build_query(array_filter(['m' => $_POST['m'] ?? null, 'f' => $_POST['f'] ?? null, 'd' => $_POST['d'] ?? null])) . '#detalle'
            : (($_POST['volver'] ?? '') === 'mes' ? 'cliente.php?id=' . $id . '&mes=' . urlencode((string)($_POST['mes'] ?? '')) . '#mes' : 'cliente.php?id=' . $id . '#impuestos');
        header('Location: ' . $volver); exit;
    }
    if (in_array($acc, ['cm_guardar', 'cm_borrar', 'cm_periodo'], true) && $puede) {
        try {
            if ($acc === 'cm_guardar') {
                $desdeCm = str_replace('-', '', (string)($_POST['cm_desde'] ?? ''));
                $filasCm = [];
                foreach ((array)($_POST['cm_j'] ?? []) as $i => $j) $filasCm[] = ['jurisdiccion' => $j, 'coeficiente' => $_POST['cm_coef'][$i] ?? '', 'alicuota' => $_POST['cm_alic'][$i] ?? ''];
                $r = TM\ConvenioMultilateral::guardar($id, $desdeCm, (string)($_POST['cm_regimen'] ?? 'general'), (string)($_POST['cm_sede'] ?? ''), (string)($_POST['cm_insc'] ?? ''), $filasCm, (string)$user['nombre'], (string)($_POST['cm_nota'] ?? ''));
                $_SESSION['flash_msg'] = 'Convenio Multilateral guardado: ' . $r['jurisdicciones'] . ' jurisdicción(es), coeficientes que suman ' . number_format($r['suma'], 4, ',', '.')
                    . (abs($r['suma'] - 1) > 0.0001 ? ' (ojo: deberían sumar 1).' : '.');
            } elseif ($acc === 'cm_periodo') {
                $perCm = str_replace('-', '', (string)($_POST['cm_per'] ?? ''));
                $nAr = function ($v): float { $t = preg_replace('/[^\d.,-]/', '', (string)$v); if ($t === '') return 0.0; if (str_contains($t, ',')) return (float)str_replace(',', '.', str_replace('.', '', $t)); return preg_match('/^\d+\.\d{1,2}$/', $t) ? (float)$t : (float)str_replace('.', '', $t); };
                $dedCm = [];
                foreach ((array)($_POST['cm_ded'] ?? []) as $j => $x) foreach (array_keys(TM\ConvenioMultilateral::DEDUCCIONES) as $k) $dedCm[$j][$k] = $nAr($x[$k] ?? '');
                TM\ConvenioMultilateral::guardarPeriodo($id, $perCm, $nAr($_POST['cm_base'] ?? ''), $dedCm, (string)$user['nombre']);
                $_SESSION['flash_msg'] = 'Convenio Multilateral: liquidación estimada de ' . TM\Obligaciones::etiquetaPeriodo($perCm) . ' guardada.';
                header('Location: cliente.php?id=' . $id . '&cm_per=' . $perCm . '#cm'); exit;
            } else {
                TM\ConvenioMultilateral::borrar($id, (string)($_POST['cm_desde'] ?? ''));
                $_SESSION['flash_msg'] = 'Configuración de Convenio Multilateral borrada.';
            }
        } catch (Throwable $e) { $_SESSION['flash_err'] = 'Convenio Multilateral: ' . $e->getMessage(); }
        header('Location: cliente.php?id=' . $id . '#cm'); exit;
    }
    if ($acc === 'cierre_enviar' && $puede) {
        // Tanda 4: el resumen de cierre por mail a este cliente (queda como enviada)
        $mesT = preg_match('/^\d{4}-\d{2}$/', (string)($_POST['mes'] ?? '')) ? (string)$_POST['mes'] : date('Y-m');
        $perT = TM\Tandas::periodoLiquidado($mesT);
        try {
            @set_time_limit(120);
            $mailsC = TM\Cierre::enviar($id, $perT, TM\Cierre::mensajePorDefecto(TM\Resumen::mesCierre($perT)), (string)$user['nombre']);
            $_SESSION['flash_msg'] = 'Resumen de cierre enviado a ' . implode(', ', $mailsC) . '.';
        } catch (Throwable $e) { $_SESSION['flash_err'] = 'No se pudo enviar el cierre: ' . $e->getMessage(); }
        header('Location: cliente.php?id=' . $id . '&mes=' . $mesT . '#mes'); exit;
    }
    if (($acc === 'tanda_marcar' || $acc === 'tanda_desmarcar') && $puede) {
        // Tanda enviada por otro medio (WhatsApp, en mano) o marcada por error
        $mesT = preg_match('/^\d{4}-\d{2}$/', (string)($_POST['mes'] ?? '')) ? (string)$_POST['mes'] : date('Y-m');
        $tN = in_array((int)($_POST['tanda'] ?? 1), [1, 2, 3, 11], true) ? (int)$_POST['tanda'] : 1;
        $tNum = TM\Tandas::num($tN);
        if ($acc === 'tanda_marcar') { TM\Tandas::registrar($id, $mesT, $tN, (string)$user['nombre'], [], 0, 0.0, 'Marcada a mano como enviada'); $_SESSION['flash_msg'] = "Tanda $tNum marcada como enviada."; }
        else { TM\Tandas::asegurarTablas(); Db::exec('DELETE FROM tanda_envios WHERE cliente_id=? AND mes=? AND tanda=?', [$id, $mesT, $tN]); $_SESSION['flash_msg'] = "Tanda $tNum vuelve a quedar sin enviar."; }
        header('Location: cliente.php?id=' . $id . '&mes=' . $mesT . '#mes'); exit;
    }
    if ($acc === 'desvincular' || $acc === 'acceso_vinculo') {
        $v = Db::one('SELECT * FROM cliente_vinculos WHERE id=? AND (sociedad_id=? OR persona_id=?)', [(int)($_POST['vinculo_id'] ?? 0), $id, $id]);
        if ($v) {
            $acc === 'desvincular'
                ? Db::exec('DELETE FROM cliente_vinculos WHERE id=?', [$v['id']])
                : Db::exec('UPDATE cliente_vinculos SET acceso=1-acceso WHERE id=?', [$v['id']]);
        }
        header('Location: cliente.php?id=' . $id . '#vinculos'); exit;
    }
    $idCom = modulo_dfe() ? ($_POST['id_comunicacion'] ?? '') : '';
    $com = Db::one('SELECT * FROM dfe_comunicaciones WHERE id_comunicacion=? AND cliente_id=?', [$idCom, $id]);
    if ($com && ($_POST['accion'] ?? '') === 'leer') {
        // Acción deliberada: trae el texto completo desde ARCA (puede quedar como leída allá)
        try {
            $r = Ventanilla::consumir($c['cuit'], $idCom);
            Db::exec('UPDATE dfe_comunicaciones SET mensaje=?, estado=?, estado_desc=? WHERE id_comunicacion=?',
                [$r['mensaje'], $r['estado'], $r['estadoDesc'], $idCom]);
        } catch (Throwable $e) { $msg = 'Error ARCA: ' . $e->getMessage(); }
    }
    if ($com && ($_POST['accion'] ?? '') === 'revisada') {
        Db::exec('UPDATE dfe_comunicaciones SET revisada_por=?, revisada_en=NOW() WHERE id_comunicacion=?', [$user['uid'], $idCom]);
    }
}

$dfe = Db::all('SELECT d.*, u.nombre AS revisor FROM dfe_comunicaciones d LEFT JOIN usuarios u ON u.id=d.revisada_por
                WHERE d.cliente_id=? ORDER BY d.fecha_publicacion DESC LIMIT 100', [$id]);
TM\PortalIva::asegurarColumnas();
$iva = Db::all('SELECT * FROM portal_iva_periodos WHERE cliente_id=? ORDER BY periodo DESC LIMIT 12', [$id]);
$log = Db::all('SELECT * FROM sync_log WHERE cliente_id=? ORDER BY id DESC LIMIT 5', [$id]);

// Vínculos: quién administra esta sociedad / qué sociedades administra esta persona
$admins = Db::all('SELECT v.*, p.razon_social, p.cuit, p.email FROM cliente_vinculos v JOIN clientes p ON p.id=v.persona_id WHERE v.sociedad_id=? ORDER BY v.rol, p.razon_social', [$id]);
$socs   = Db::all('SELECT v.*, s.razon_social, s.cuit FROM cliente_vinculos v JOIN clientes s ON s.id=v.sociedad_id WHERE v.persona_id=? ORDER BY s.razon_social', [$id]);
$visiblesCli = $esCli ? TM\Acceso::visibles($user) : [];


// Resumen para la cabecera
$monoR = TM\Comprobantes::controlMonotributo($c);
$sctR = TM\Sct::ultima((int)$c['id']);
$dfePend = count(array_filter($dfe, fn($d) => !$d['revisada_en']));
$dfeProx = null;
foreach ($dfe as $d) if (!$d['revisada_en'] && $d['fecha_vencimiento'] && strtotime($d['fecha_vencimiento']) >= time() && ($dfeProx === null || $d['fecha_vencimiento'] < $dfeProx)) $dfeProx = $d['fecha_vencimiento'];
$fact12 = (float)(Db::one("SELECT COALESCE(SUM(signo*total),0) AS t FROM mc_comprobantes WHERE cliente_id=? AND origen='emitido' AND fecha > DATE_SUB(CURDATE(), INTERVAL 12 MONTH)", [$c['id']])['t'] ?? 0);
$ivaUlt = $iva[0] ?? null;
$imps = json_decode((string)($c['impuestos'] ?? ''), true) ?: [];
$fMsg = $_SESSION['flash_msg'] ?? ''; $fErr = $_SESSION['flash_err'] ?? ''; unset($_SESSION['flash_msg'], $_SESSION['flash_err']);

layout_top($c['razon_social'], $user); ?>
<?php if (!$esCli): ?><a href="index.php" style="display:inline-flex;align-items:center;gap:4px;text-decoration:none;font-weight:500;margin-bottom:12px"><?= icono('flecha', 16) ?>Volver al tablero</a>
<?php elseif (count($visiblesCli) > 1): ?><a href="panel.php" style="display:inline-flex;align-items:center;gap:4px;text-decoration:none;font-weight:500;margin-bottom:12px"><?= icono('flecha', 16) ?>Volver a mis sociedades</a><?php endif ?>

<div class="cab" style="align-items:flex-start">
  <div style="min-width:0">
    <h1><?= h($c['razon_social']) ?></h1>
    <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px">
      <span class="tag t-mut">CUIT <?= h(fmt_cuit($c['cuit'])) ?><?= copiar_cuit($c['cuit']) ?></span>
      <?php if (!empty($c['condicion_iva'])): ?><span class="tag t-blue"><?= h($c['condicion_iva']) ?></span><?php endif ?>
      <?php if (!empty($c['estado_clave']) && strtoupper($c['estado_clave']) !== 'ACTIVO'): ?><span class="tag t-red">Clave <?= h($c['estado_clave']) ?></span><?php endif ?>
      <?php foreach ($imps as $i): ?><span class="tag t-mut"><?= h(mb_strlen($i) <= 4 ? $i : mb_convert_case(mb_strtolower($i), MB_CASE_TITLE)) ?></span><?php endforeach ?>
    </div>
    <?php if (!empty($c['domicilio_fiscal']) || !empty($c['actividad'])): ?>
      <p class="sub" style="margin-top:10px;font-size:13px">
        <?= !empty($c['domicilio_fiscal']) ? h($c['domicilio_fiscal']) : '' ?><?= !empty($c['domicilio_fiscal']) && !empty($c['actividad']) ? ' · ' : '' ?><?= !empty($c['actividad']) ? h($c['actividad']) : '' ?>
      </p>
    <?php endif ?>
  </div>
  <div id="reporte" style="display:flex;flex-wrap:wrap;gap:8px;position:relative">
    <a class="btn" href="resumen.php?id=<?= (int)$c['id'] ?>"><?= icono('pdf', 16) ?><?= $esCli ? 'Mi resumen impositivo' : 'Resumen del cliente' ?></a>
    <a class="btn btn-sec" href="reporte.php?id=<?= (int)$c['id'] ?>&amp;detallado=1&amp;ver=1" target="_blank" rel="noopener">Reporte detallado (PDF)</a>
    <?php if (!$esCli): ?><form method="post" action="vista.php" style="margin:0"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= (int)$c['id'] ?>">
      <button name="accion" value="entrar" class="btn-sec" title="Ver el portal como lo ve este cliente">Ver como cliente</button></form><?php endif ?>
    <?php if (!$esCli && $puede): ?>
    <form method="post" style="margin:0" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Sincronizando…'">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>"><input type="hidden" name="accion" value="revisar_comp">
      <button type="submit" class="btn-sec" title="Lee las DDJJ y VEP nuevos de la carpeta de comprobantes del cliente">Sincronizar</button>
    </form>
    <?php endif ?>
    <?php if ($puede): ?>
    <details class="usuario" style="margin:0">
      <summary class="btn btn-sec" style="padding:0 14px;color:var(--acc)"><?= icono('mail', 16) ?>Enviar resumen por mail</summary>
      <form method="post" action="reporte.php" class="menu" style="width:min(420px,90vw);padding:16px">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
        <label style="display:block">Para (hasta 5, separados por coma)<input name="para" type="text" required value="<?= h(implode(', ', TM\Acceso::emailsReporte((int)$c['id']))) ?>" style="width:100%"></label>
        <label style="display:block;margin:10px 0"><input type="checkbox" name="guardar_email" value="1" checked> Guardar como email del cliente</label>
        <label style="display:block">Mensaje<textarea name="mensaje" rows="6" style="width:100%">Hola,

Te enviamos adjunto el resumen impositivo de <?= h($c['razon_social']) ?>.

Cualquier consulta, estamos a disposición.

Saludos,
Tablado Marquez · Estudio Contable</textarea></label>
        <p class="nota" style="margin:6px 0 0">Se adjunta el resumen impositivo del mes (el mismo que ve el cliente en su portal).</p>
        <button type="submit" style="margin-top:12px;width:100%" onclick="return confirm('¿Enviar el resumen a ' + this.form.para.value + '?')">Enviar resumen</button>
      </form>
    </details>
    <?php if (!$esCli): ?><a class="btn btn-sec" href="enviar-comprobantes.php?id=<?= (int)$c['id'] ?>" style="color:var(--acc)" title="Elegí DDJJ, acuses y VEP de su carpeta y mandalos por mail, con el total a pagar"><?= icono('mail', 16) ?>Enviar DDJJ y VEP</a><?php endif ?>
    <?php endif ?>
  </div>
</div>

<?php if ($fMsg): ?><div class="aviso ok"><?= h($fMsg) ?></div><?php endif ?>
<?php if ($fErr): ?><div class="aviso error"><?= h($fErr) ?></div><?php endif ?>
<?php if (!empty($_SESSION['flash_diag'])): $dg = $_SESSION['flash_diag']; unset($_SESSION['flash_diag']); ?>
<details class="card" style="margin:0 0 14px;padding:10px 14px;font-size:13px"><summary style="cursor:pointer"><b>Qué encontró en la carpeta</b></summary>
  <ul style="margin:6px 0 0;padding-left:18px"><?php foreach ($dg as $d): ?><li><?= h($d) ?></li><?php endforeach ?></ul>
</details>
<?php endif ?>
<?php if ($msg): ?><div class="aviso"><?= h($msg) ?></div><?php endif ?>

<div class="kpis">
  <?php if (modulo_dfe()): ?><div class="kpi"><div class="l">Domicilio electrónico</div><div class="n"><?= $dfePend ?></div>
    <div class="d<?= $dfeProx ? ' ambar' : '' ?>"><?= $dfeProx ? 'Próximo vencimiento ' . h(date('d/m', strtotime($dfeProx))) : ($dfePend ? 'sin revisar' : 'sin pendientes') ?></div></div><?php endif ?>
  <?php $plK = TM\Resumen::saldoPlanes((int)$c['id']); $dK = (float)$sctR['totales']['total'] + $plK; ?>
  <div class="kpi"><div class="l">Deuda con ARCA</div>
    <div class="n"<?= $dK > 0 ? ' style="color:var(--red)"' : '' ?>><?= $sctR['filas'] || $plK ? h(fmt_money($dK)) : '—' ?></div>
    <div class="d"><?= $sctR['fecha'] ? 'Cuentas Tributarias al ' . h(date('d/m/Y', strtotime($sctR['fecha']))) : 'sin datos de Cuentas Tributarias' ?><?= $plK > 0 ? ' · incluye ' . h(fmt_money($plK)) . ' en planes' : '' ?></div></div>
  <?php if ($monoR): $pct = $monoR['porcentaje']; ?>
  <div class="kpi"><div class="l">Monotributo · categoría <?= h($monoR['categoria'] ?? '?') ?></div>
    <div class="n"<?= $pct !== null && $pct >= 80 ? ' style="color:' . ($pct >= 100 ? 'var(--red)' : 'var(--amb)') . '"' : '' ?>><?= $pct === null ? '—' : number_format($pct, 1, ',', '.') . ' %' ?></div>
    <div class="d">del tope · facturado <?= h(fmt_money($monoR['facturado'])) ?></div></div>
  <?php endif ?>
  <?php $avK = TM\Arba::ultimoAviso((int)$c['id']); $dA = $avK ? (float)$avK['total'] : 0.0; ?>
  <div class="kpi"><div class="l">Deuda con ARBA</div>
    <div class="n"<?= $dA > 0 ? ' style="color:var(--red)"' : '' ?>><?= $avK ? h(fmt_money($dA)) : '—' ?></div>
    <div class="d"><?= $avK ? 'Aviso de deudas al ' . h(date('d/m/Y', strtotime($avK['fecha']))) . ($dA > 0 ? ' · incluye recargos' : '') : 'sin aviso de deudas de ARBA' ?></div></div>
  <div class="kpi"><div class="l">Facturado últimos 12 meses</div><div class="n"><?= $fact12 ? h(fmt_money($fact12)) : '—' ?></div><div class="d">según Mis Comprobantes</div></div>
</div>

<?php if (!$esCli || $admins || $socs): ?>
<div id="vinculos" class="card" style="margin-bottom:18px">
  <div style="display:flex;flex-wrap:wrap;gap:24px">
    <div style="flex:1 1 300px">
      <div class="kpi" style="border:0;padding:0"><div class="l">Administrada por</div></div>
      <?php if (!$admins): ?><p class="nota" style="margin-top:6px">Sin vínculos.</p><?php endif ?>
      <?php foreach ($admins as $v): ?>
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 0;border-bottom:1px solid var(--line2)">
          <div><a class="fila-link" href="cliente.php?id=<?= (int)$v['persona_id'] ?>"><?= h($v['razon_social']) ?></a>
            <span class="tag t-mut"><?= h($v['rol']) ?></span><?php if (!$esCli): ?> <span class="tag <?= $v['acceso'] ? 't-ok' : 't-mut' ?>"><?= $v['acceso'] ? 've esta sociedad en su portal' : 'sin acceso al portal' ?></span><?php endif ?></div>
          <?php if ($puede): ?><form method="post" style="display:flex;gap:4px"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>"><input type="hidden" name="vinculo_id" value="<?= (int)$v['id'] ?>">
            <button name="accion" value="acceso_vinculo" class="btn-sec" title="Dar o quitar acceso al portal"><?= $v['acceso'] ? 'Quitar acceso' : 'Dar acceso' ?></button>
            <button name="accion" value="desvincular" class="btn-sec" onclick="return confirm('¿Quitar este vínculo?')">Quitar</button></form><?php endif ?>
        </div>
      <?php endforeach ?>
    </div>
    <div style="flex:1 1 300px">
      <div class="kpi" style="border:0;padding:0"><div class="l">Administra a</div></div>
      <?php if (!$socs): ?><p class="nota" style="margin-top:6px">Sin vínculos.</p><?php endif ?>
      <?php foreach ($socs as $v): if ($esCli && !in_array((int)$v['sociedad_id'], $visiblesCli, true)) continue; ?>
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 0;border-bottom:1px solid var(--line2)">
          <div><a class="fila-link" href="cliente.php?id=<?= (int)$v['sociedad_id'] ?>"><?= h($v['razon_social']) ?></a> <span class="tag t-mut"><?= h($v['rol']) ?></span></div>
          <?php if ($puede): ?><form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>"><input type="hidden" name="vinculo_id" value="<?= (int)$v['id'] ?>">
            <button name="accion" value="desvincular" class="btn-sec" onclick="return confirm('¿Quitar este vínculo?')">Quitar</button></form><?php endif ?>
        </div>
      <?php endforeach ?>
    </div>
  </div>
  <?php if ($puede): $otros = Db::all('SELECT id, razon_social, cuit FROM clientes WHERE activo=1 AND id<>? ORDER BY razon_social', [$id]); ?>
  <details style="margin-top:12px">
    <summary style="color:var(--acc);font-weight:600">Agregar vínculo</summary>
    <form method="post" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin-top:10px">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>"><input type="hidden" name="accion" value="vincular">
      <label><?= h($c['razon_social']) ?><br><select name="sentido"><option value="administrada">es administrada por</option><option value="administra">administra a</option></select></label>
      <label>Cliente<br><select name="otro_id" required style="min-width:240px"><option value="">Elegí…</option>
        <?php foreach ($otros as $o): ?><option value="<?= (int)$o['id'] ?>"><?= h($o['razon_social']) ?> · <?= h(fmt_cuit($o['cuit'])) ?></option><?php endforeach ?></select></label>
      <label>Rol<br><select name="rol"><?php foreach (TM\Acceso::ROLES_VINCULO as $r): ?><option><?= h($r) ?></option><?php endforeach ?></select></label>
      <label style="align-self:center"><input type="checkbox" name="acceso" value="1" checked> Que la vea en su portal</label>
      <button type="submit">Vincular</button>
    </form>
    <p class="nota">Ejemplo: en la ficha de la sociedad, "es administrada por" la persona. La persona entra con su email y ve la sociedad en su panel.</p>
  </details>
  <?php endif ?>
</div>
<?php endif ?>


<nav class="secciones" aria-label="Secciones">
  <?php if (!$esCli): ?><a href="#mes">Liquidación del mes</a><?php endif ?><?php if (modulo_dfe()): ?><a href="#dfe">Domicilio electrónico</a><?php endif ?><a href="#impuestos">Impuestos y vencimientos</a><a href="#facturacion">Facturación</a><a href="#sct">Cuentas tributarias</a><?php if (TM\Planes::delCliente($id)): ?><a href="#planes">Planes</a><?php endif ?><?php if (!$monoR && !sin_ddjj_iva($c)): ?><a href="#iva">IVA</a><?php endif ?><?php if (isset(TM\Obligaciones::delCliente($id)['IIBB_ARBA']) || TM\Arba::ddjj($id, 1)): ?><a href="#iibb">IIBB ARBA</a><?php endif ?><?php if (TM\ConvenioMultilateral::aplica($id)): ?><a href="#cm">Convenio Multilateral</a><?php endif ?><a href="#pagos">Pagos</a><?php if (!$esCli && $puede): ?><a href="#configuracion">Configuración</a><?php endif ?>
</nav>
<?php
// ---------- Liquidación del mes: asistente por tandas ----------
if (!$esCli):
  $mesW = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) ? (string)$_GET['mes'] : date('Y-m');
  $dW = new DateTimeImmutable($mesW . '-01');
  try { $tandasW = TM\Tandas::delCliente($id, $mesW); }
  catch (Throwable $e) { $tandasW = null; error_log('Liquidación del mes: ' . $e->getMessage()); }
  $MES_L = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
  $perW = TM\Tandas::periodoLiquidado($mesW);
  $hayAlgo = $tandasW ? array_filter($tandasW, fn($t) => $t['estado'] !== 'nada') : [];
  $fmt = fn($v) => $v === null ? '—' : '$ ' . number_format((float)$v, 2, ',', '.');
?>
<style>
  /* las tarjetas pasan a otra fila cuando no entran con al menos 215px (en junio y diciembre son 5) */
  .pasos-mes { display:grid; grid-template-columns:repeat(auto-fit, minmax(215px, 1fr)); gap:12px; margin:6px 0 18px }
  @media (max-width:640px) { .pasos-mes { grid-template-columns:1fr } }
  .paso { background:#fff; border:1px solid var(--line); border-radius:var(--r); padding:14px; display:flex; flex-direction:column; border-top:4px solid #cfd8e3 }
  .paso.p-lista { border-top-color:#2a65a3 } .paso.p-enviada { border-top-color:#1a7e44; background:#fbfdfb } .paso.p-falta, .paso.p-sin_docs { border-top-color:#d4a017 }
  .paso.p-nada { opacity:.65 } .paso.alerta { border-top-color:#c0392b; box-shadow:0 0 0 1px #f1c4bf inset }
  .paso-cab { display:flex; gap:10px; align-items:flex-start }
  .paso-cab .num { flex:none; min-width:26px; height:26px; padding:0 7px; box-sizing:border-box; border-radius:13px; background:#eef2f6; color:#344054; display:inline-flex; align-items:center; justify-content:center; font-weight:700; font-size:13px; white-space:nowrap }
  .paso.p-enviada .num { background:#1a7e44; color:#fff } .paso.p-lista .num { background:#2a65a3; color:#fff }
  .paso .items { list-style:none; margin:0; padding:0; font-size:13.5px; flex:1 }
  .paso .items li { padding:6px 0; border-top:1px solid #f0f2f5 }
  .paso .ok-i { color:#1a7e44; display:inline-flex; vertical-align:-1px } .paso .no-i { color:#98a2b3; display:inline-block; width:12px; text-align:center }
  .paso .docs-i { margin:3px 0 0 18px; display:flex; gap:8px; flex-wrap:wrap; align-items:center; font-size:12.5px }
  .paso-pie { margin-top:10px; padding-top:10px; border-top:1px solid var(--line); display:flex; gap:8px; align-items:center; flex-wrap:wrap }
  .paso-pie .tot { width:100%; font-weight:700 } .paso-pie .tot.cero { color:var(--ok) }
  .paso-pie .btn { height:34px; font-size:13.5px }
  .alerta-txt { color:#b42318; font-size:12.5px; margin-top:6px; font-weight:600 }
  .paso .cuit { white-space:normal }   /* en las tarjetas el texto chico sí puede pasar de línea */
  .paso { min-width:0; overflow-wrap:anywhere }
  .paso .items li.grupo { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:#667085; border-top:0; padding:10px 0 2px }
  .paso .items li.grupo + li { border-top:0 }
  .paso .items li.desc-cierre { color:var(--mut); font-size:13px; white-space:normal; line-height:1.45 }
  .paso-pie .btn { white-space:nowrap }
  /* Tanda 4: los tres botones del mismo ancho, uno debajo del otro */
  .pie-cierre { display:grid; gap:8px; width:100% }
  .pie-cierre > .btn, .pie-cierre form, .pie-cierre form .btn, .pie-cierre .wa-menu, .pie-cierre .wa-menu summary { width:100%; display:flex; justify-content:center; box-sizing:border-box }
  .pie-cierre .wa-menu { display:block }
  .link-btn { background:none; border:0; padding:0; color:var(--acc); font-size:12.5px; cursor:pointer; text-decoration:underline; height:auto; min-height:0 }
</style>
<h2 id="mes">Liquidación del mes
  <span style="font-size:13px;font-weight:400;margin-left:8px">
    <a href="?id=<?= $id ?>&amp;mes=<?= $dW->modify('-1 month')->format('Y-m') ?>#mes">‹</a>
    <b style="margin:0 6px"><?= h(ucfirst($MES_L[(int)$dW->format('n')]) . ' ' . $dW->format('Y')) ?></b>
    <a href="?id=<?= $id ?>&amp;mes=<?= $dW->modify('+1 month')->format('Y-m') ?>#mes">›</a>
    <span style="color:var(--mut);margin-left:6px">· liquidación de <?= h($MES_L[(int)substr($perW, 4, 2)] . ' ' . substr($perW, 0, 4)) ?></span>
  </span></h2>
<?php if ($tandasW === null): ?>
  <div class="aviso error">No se pudo armar la liquidación del mes (el detalle quedó en el registro de errores del servidor). El resto de la ficha funciona normal.</div>
<?php elseif (!$hayAlgo): ?>
  <p style="color:var(--mut)">No hay vencimientos este mes para este cliente.</p>
<?php else: ?>
<div class="pasos-mes" style="--n:<?= count($tandasW) ?>">
<?php foreach ($tandasW as $tN => $tw): $def = TM\Tandas::TANDAS[$tN]; [$etqE, $clsE] = TM\Tandas::ETQ_ESTADO[$tw['estado']]; ?>
  <div class="paso p-<?= h($tw['estado']) ?><?= $tw['alerta'] ? ' alerta' : '' ?>">
    <div class="paso-cab">
      <span class="num"><?= $tw['estado'] === 'enviada' ? icono('ok', 14) : TM\Tandas::num($tN) ?></span>
      <div><b><?= h($def['nombre']) ?></b><div class="cuit"><?= h(TM\Tandas::rango($mesW, $tN)) ?><?= $tN === 4 ? ' · ' . h(date('d/m', strtotime($tw['limite']))) : '' ?></div><div class="cuit" style="white-space:normal"><?= h(ucfirst($def['que'])) ?></div></div>
    </div>
    <div style="margin:8px 0">
      <span class="tag <?= $clsE ?>"><?= h($etqE) ?></span>
      <?php if ($tw['enviado'] && !empty($tw['enviado']['enviado'])): ?><span class="cuit" style="margin-left:4px"><?= h(date('d/m H:i', strtotime($tw['enviado']['enviado']))) ?></span><?php endif ?>
      <?php if ($tw['alerta']): ?><div class="alerta-txt">⚠ <?= $tw['limite'] < date('Y-m-d') ? 'Venció el plazo' : 'Se vence el plazo' ?> (<?= h(date('d/m', strtotime($tw['limite']))) ?>) y no se envió</div><?php endif ?>
    </div>
    <?php if ($tN !== 4): ?>
    <ul class="items">
      <?php if ($tN === 11): ?>
        <li class="grupo">Recibos SAC</li>
        <?php if ($tw['recibos']): ?><li><span class="ok-i"><?= icono('ok', 12) ?></span> <?= count($tw['recibos']) ?> recibo<?= count($tw['recibos']) > 1 ? 's' : '' ?> <span class="cuit"><?= substr($mesW, 5, 2) === '06' ? '1ª cuota' : '2ª cuota' ?></span>
          <div class="docs-i"><?php foreach ($tw['recibos'] as $rc): ?><a href="comprobante.php?f=<?= h(rawurlencode($rc['id'])) ?>" target="_blank" rel="noopener" title="CUIL <?= h(fmt_cuit($rc['cuil'])) ?>"><?= h(substr($rc['cuil'], 2, 8)) ?></a><?php endforeach ?></div>
          <div class="cuit" style="white-space:normal;margin-left:18px">Para imprimir, firmar y archivar</div></li>
        <?php else: ?><li><span class="no-i">○</span> <span class="cuit" style="white-space:normal">Sin recibos SAC (CUILSAC.pdf) en Sueldos / <?= h(substr($mesW, 0, 4)) ?> / <?= h(substr($mesW, 5, 2)) ?></span></li><?php endif ?>
      <?php endif ?>
      <?php if ($tN === 1 && ($tw['recibos'] || isset(TM\Obligaciones::delCliente($id)['F931']))): ?>
        <li class="grupo">Recibos de haberes</li>
        <?php if ($tw['recibos']): ?><li><span class="ok-i"><?= icono('ok', 12) ?></span> <?= count($tw['recibos']) ?> recibo<?= count($tw['recibos']) > 1 ? 's' : '' ?> <span class="cuit"><?= h(TM\Obligaciones::etiquetaPeriodo(TM\Tandas::periodoLiquidado($mesW))) ?></span>
          <div class="docs-i"><?php foreach ($tw['recibos'] as $rc): ?><a href="comprobante.php?f=<?= h(rawurlencode($rc['id'])) ?>" target="_blank" rel="noopener" title="CUIL <?= h(fmt_cuit($rc['cuil'])) ?>"><?= h(substr($rc['cuil'], 2, 8)) ?></a><?php endforeach ?></div>
          <div class="cuit" style="white-space:normal;margin-left:18px">Para imprimir, firmar y archivar</div></li>
        <?php else: ?><li><span class="no-i">○</span> <span class="cuit">Sin recibos en la carpeta Sueldos</span></li><?php endif ?>
        <?php if ($tw['items']): ?><li class="grupo">Monotributo y autónomos</li><?php endif ?>
      <?php endif ?>
      <?php foreach ($tw['items'] as $it): ?>
        <li>
          <span class="<?= $it['liquidado'] ? 'ok-i' : 'no-i' ?>"><?= $it['liquidado'] ? icono('ok', 12) : '○' ?></span>
          <?= h(TM\Obligaciones::corto($it['codigo'])) ?> <span class="cuit"><?= h(TM\Obligaciones::etiquetaPeriodo($it['periodo'])) ?><?= $it['vence'] ? ' · vence ' . h(date('d/m', strtotime($it['vence']))) : '' ?></span>
          <div class="docs-i">
            <?php foreach (['DDJJ', 'ACUSE', 'VEP'] as $tp): if (!empty($it['docs'][$tp])): ?><a href="comprobante.php?f=<?= h(rawurlencode($it['docs'][$tp]['id'])) ?>" target="_blank" rel="noopener"><?= $tp === 'ACUSE' ? 'Acuse' : $tp ?></a><?php endif; endforeach ?>
            <?php if ($it['pagar'] > 0): ?><b><?= $fmt($it['pagar']) ?></b><?php elseif ($it['vep_sin_importe']): ?><span style="color:#b54708">VEP sin importe leído</span><?php elseif ($it['debito']): ?><span class="cuit">débito automático</span><?php elseif ($it['liquidado'] && !isset($it['docs']['VEP'])): ?><span class="cuit">nada a pagar</span><?php endif ?>
            <?php if (!$it['liquidado'] && $puede): ?>
              <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="accion" value="marcar"><input type="hidden" name="volver" value="mes"><input type="hidden" name="mes" value="<?= h($mesW) ?>">
                <input type="hidden" name="codigo" value="<?= h($it['codigo']) ?>"><input type="hidden" name="periodo" value="<?= h($it['periodo']) ?>">
                <button type="submit" class="link-btn" title="Marcar como <?= TM\Obligaciones::esPago($it['codigo']) ? 'pagado' : 'presentado' ?> hoy">marcar</button></form>
            <?php endif ?>
          </div>
        </li>
      <?php endforeach ?>
      <?php if (!$tw['items'] && !$tw['recibos'] && $tN !== 11): ?><li class="cuit">Nada en esta tanda</li><?php elseif ($tw['estado'] === 'nada' && $tw['items']): ?><li class="cuit">Todo por débito automático: no hay nada que enviar</li><?php endif ?>
    </ul>
    <?php if ($tw['estado'] !== 'nada'): ?>
      <div class="paso-pie">
        <?php if ($tN === 11): ?><div class="tot">Vence el pago del SAC: <?= h(date('d/m', strtotime($tw['limite']))) ?></div>
        <?php elseif (!empty($tw['sin_importe'])): ?><div class="tot" style="color:#b54708"><?= $tw['total'] > 0 ? 'A pagar ' . $fmt($tw['total']) . ' + ' : '' ?>VEP sin importe leído (<?= h(implode(', ', array_map(fn($i) => TM\Obligaciones::corto($i['codigo']), $tw['sin_importe']))) ?>)</div>
          <div class="cuit" style="white-space:normal;width:100%;margin-top:-4px">Tocá «Sincronizar» arriba para volver a leerlo.</div>
        <?php elseif ($tw['total'] > 0): ?><div class="tot">A pagar <?= $fmt($tw['total']) ?></div><?php else: ?><div class="tot cero">Nada a pagar</div><?php endif ?>
        <?php if ($puede): ?>
          <?php if ($tw['estado'] !== 'enviada'): ?>
            <a class="btn<?= $tw['estado'] === 'lista' ? '' : ' btn-sec' ?>" href="enviar-comprobantes.php?id=<?= $id ?>&amp;mes=<?= h($mesW) ?>&amp;tanda=<?= $tN ?>"><?= icono('mail', 15) ?>Enviar tanda <?= TM\Tandas::num($tN) ?></a>
            <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="accion" value="tanda_marcar"><input type="hidden" name="mes" value="<?= h($mesW) ?>"><input type="hidden" name="tanda" value="<?= $tN ?>">
              <button type="submit" class="link-btn" title="Si la mandaste por otro medio (WhatsApp, en mano)">marcar como enviada</button></form>
          <?php else: ?>
            <a class="btn btn-sec" href="enviar-comprobantes.php?id=<?= $id ?>&amp;mes=<?= h($mesW) ?>&amp;tanda=<?= $tN ?>">Reenviar</a>
            <form method="post" style="display:inline" onsubmit="return confirm('¿Dejar la tanda <?= TM\Tandas::num($tN) ?> como no enviada?')"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="accion" value="tanda_desmarcar"><input type="hidden" name="mes" value="<?= h($mesW) ?>"><input type="hidden" name="tanda" value="<?= $tN ?>">
              <button type="submit" class="link-btn">desmarcar</button></form>
          <?php endif ?>
        <?php endif ?>
      </div>
    <?php endif ?>
    <?php else: ?>
      <ul class="items"><li class="desc-cierre">Resumen impositivo del mes con el PDF. Se envía el último día hábil.</li></ul>
      <div class="paso-pie">
        <div class="tot<?= $tw['estado'] === 'enviada' ? ' cero' : '' ?>"><?= $tw['estado'] === 'enviada' ? 'Resumen enviado' . (!empty($tw['enviado']['enviado']) ? ' el ' . h(date('d/m', strtotime($tw['enviado']['enviado']))) : '') : 'Se envía el ' . h(date('d/m', strtotime($tw['limite']))) ?></div>
<div class="pie-cierre">
        <a class="btn btn-sec" href="reporte.php?id=<?= $id ?>&amp;p=<?= h($perW) ?>&amp;ver=1" target="_blank" rel="noopener">Ver PDF</a>
        <?php try { $waC = TM\Compartir::resumen($id, $perW); } catch (Throwable $e) { $waC = null; } if ($waC): echo TM\Compartir::CSS; ?>
        <details class="wa-menu">
          <summary class="btn btn-sec"><?= TM\Compartir::ICONO ?>Compartir por WhatsApp</summary>
          <div class="wa-op">
            <a href="<?= h(TM\Compartir::urlApp($waC['mensaje'])) ?>"><b>WhatsApp de la PC (app)</b><span>Abre la app con el mensaje y el link al PDF (vence el <?= date('d/m', $waC['vence']) ?>). Elegís el chat o grupo.</span></a>
            <a href="<?= h(TM\Compartir::urlWeb($waC['mensaje'])) ?>" target="whatsapp"><b>WhatsApp Web</b><span>Lo mismo, en la pestaña de WhatsApp Web.</span></a>
          </div>
        </details>
        <?php endif ?>
        <?php if ($puede): ?>
        <form method="post" style="display:inline"<?= $tw['estado'] === 'enviada' ? ' onsubmit="return confirm(\'El resumen ya se envió. ¿Reenviarlo por mail?\')"' : '' ?>><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="accion" value="cierre_enviar"><input type="hidden" name="mes" value="<?= h($mesW) ?>">
          <button type="submit" class="btn<?= $tw['estado'] === 'enviada' ? ' btn-sec' : '' ?>" title="Manda el resumen con el PDF a los mails del cliente y deja la tanda 4 como enviada"><?= icono('mail', 15) ?><?= $tw['estado'] === 'enviada' ? 'Reenviar por email' : 'Compartir por email' ?></button></form>
        <?php endif ?>
        </div>
      </div>
    <?php endif ?>
  </div>
<?php endforeach ?>
</div>
<?php endif ?>
<?php endif ?>

<?php
// ---------- Impuestos y vencimientos ----------
$impCli = TM\Obligaciones::delCliente($id);
$mesesImp = (int)($_GET['meses'] ?? 6) === 12 ? 12 : 6;   // por defecto 6 meses; opción de ver 12
$hist = TM\Obligaciones::historial($id, $mesesImp);
$MES_C = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
$celdas = [];   // codigo => [mes => fila]
foreach ($hist as $mes => $filasMes) foreach ($filasMes as $f) $celdas[$f['codigo']][$mes][] = $f;
$formas = TM\Obligaciones::formasPago($id);
$ESTADO = ['programado' => ['t-blue', 'Débito'], 'cumplida' => ['t-ok', ''], 'vencida' => ['t-red', 'Vencido'], 'proxima' => ['t-amb', 'Por vencer'], 'pendiente' => ['t-blue', 'En fecha'], 'sin_fecha' => ['t-mut', 'Sin fecha']];
?>
<h2 id="impuestos">Impuestos y vencimientos
  <span style="font-size:13px;font-weight:400;margin-left:8px">
    <?php foreach ([6, 12] as $mm): ?><?php if ($mm === $mesesImp): ?><b style="margin-right:8px">Últimos <?= $mm ?> meses</b><?php else: ?><a href="?id=<?= $id ?>&amp;meses=<?= $mm ?>#impuestos" style="margin-right:8px">Últimos <?= $mm ?> meses</a><?php endif ?><?php endforeach ?>
  </span>
  <?php if (!$esCli): ?><a href="vencimientos.php" style="font-size:13px;font-weight:400;margin-left:4px">Calendario</a><?php endif ?></h2>
<?php if (!$impCli): ?>
  <p style="color:var(--mut)">No hay impuestos cargados para este cliente.<?= !$esCli && $puede ? ' Marcalos abajo para empezar el seguimiento de vencimientos.' : '' ?></p>
<?php else: ?>
<div class="tabla" style="margin-bottom:10px"><div class="scroll">
<table class="oblig">
  <thead><tr><th>Impuesto</th><?php foreach (array_reverse(array_keys($hist)) as $mes): ?><th style="text-align:center"><?= h($MES_C[(int)substr($mes, 5, 2)] . ' ' . substr($mes, 2, 2)) ?><?= $mes === date('Y-m') ? ' <span class="tag t-blue" style="font-size:10px">hoy</span>' : '' ?></th><?php endforeach ?></tr></thead>
  <tbody>
  <?php foreach (TM\Obligaciones::catalogo() as $cod => $def): if (!isset($impCli[$cod])) continue; ?>
    <tr><td><b><?= h(TM\Obligaciones::corto($cod)) ?></b><div class="cuit"><?= h($def[1]) ?> · <?= TM\Obligaciones::esAnual($cod) ? 'anual' : 'mensual' ?></div>
      <?php if (in_array($cod, TM\Obligaciones::CON_FORMA_PAGO, true)): ?><span class="tag <?= ($formas[$cod] ?? 'vep') === 'debito' ? 't-blue' : 't-mut' ?>" style="font-size:10.5px;margin-top:3px"><?= ($formas[$cod] ?? 'vep') === 'debito' ? 'Débito automático' : 'Paga con VEP' ?></span><?php endif ?></td>
    <?php foreach (array_reverse(array_keys($hist)) as $mes): ?>
      <td style="text-align:center;vertical-align:top">
      <?php foreach ($celdas[$cod][$mes] ?? [] as $f): [$cls, $txt] = $ESTADO[$f['estado']]; $p = $f['presentacion']; ?>
        <div class="celda">
          <div class="cuit"><?= h(TM\Obligaciones::etiquetaPeriodo($f['periodo'])) ?></div>
          <?php if ($p): ?>
            <span class="tag t-ok" title="<?= h(trim(($p['nro_transaccion'] ? 'Transacción ' . $p['nro_transaccion'] . ' · ' : '') . ($p['origen'] === 'manual' ? 'Marcado por ' . ($p['usuario'] ?? '—') : 'Automático: ' . $p['origen']) . ($p['nota'] ? ' · ' . $p['nota'] : ''))) ?>">✓ <?= h($p['fecha'] ? date('d/m', strtotime($p['fecha'])) : '') ?></span>
            <?php if (!$esCli && $puede && $p['origen'] === 'manual'): ?>
              <form method="post" class="mini"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>">
                <input type="hidden" name="codigo" value="<?= h($cod) ?>"><input type="hidden" name="periodo" value="<?= h($f['periodo']) ?>">
                <button name="accion" value="desmarcar" class="link" onclick="return confirm('¿Deshacer la marca?')">deshacer</button></form>
            <?php endif ?>
          <?php else: ?>
            <span class="tag <?= $cls ?>"><?= h($txt) ?><?= $f['fecha'] ? ' ' . h(date('d/m', strtotime($f['fecha']))) : '' ?></span>
            <?php if (!$esCli && $puede): ?>
              <details class="marcar"><summary><?= TM\Obligaciones::esPago($cod) ? 'Marcar pagado' : 'Marcar presentado' ?></summary>
                <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>">
                  <input type="hidden" name="codigo" value="<?= h($cod) ?>"><input type="hidden" name="periodo" value="<?= h($f['periodo']) ?>">
                  <label><?= TM\Obligaciones::esPago($cod) ? 'Fecha de envío del VEP' : 'Fecha de presentación' ?><br><input type="date" name="fecha" value="<?= date('Y-m-d') ?>"></label>
                  <label><?= TM\Obligaciones::esPago($cod) ? 'N° de VEP' : 'N° de transacción' ?><br><input name="nro" maxlength="40"></label>
                  <button name="accion" value="marcar">Guardar</button></form></details>
            <?php endif ?>
          <?php endif ?>
        </div>
      <?php endforeach ?>
      </td>
    <?php endforeach ?></tr>
  <?php endforeach ?>
  </tbody>
</table>
</div></div>
<p class="nota" style="margin-top:0">Las DDJJ de IVA se marcan solas al importar el PDF de Portal IVA. Las fechas salen del calendario por terminación de CUIT (<?= h(substr($c['cuit'], -1)) ?>).<?php if (!empty($c['inicio_actividades'])): ?> Inicio de actividades el <b><?= h(date('d/m/Y', strtotime($c['inicio_actividades']))) ?></b>: no se muestran períodos anteriores.<?php endif ?></p>
<?php if (isset($impCli['EECC_PUB'])): ?>
  <?php if (empty($c['fecha_balance'])): ?>
    <div class="aviso" style="background:#fff7e6;border-color:#f0c36d">Estados contables (PUB): falta la <b>fecha de balance</b> del cliente. Cargala en «Editar impuestos del cliente» para calcular el vencimiento.</div>
  <?php else: $cierreSig = TM\Obligaciones::cierreDelAnio($c['fecha_balance'], (int)date('Y')); if (TM\Obligaciones::vencimientoEecc($cierreSig) < date('Y-m-d')) $cierreSig = TM\Obligaciones::cierreDelAnio($c['fecha_balance'], (int)date('Y') + 1);
    $cierreAnt = TM\Obligaciones::cierreDelAnio($c['fecha_balance'], (int)substr($cierreSig, 0, 4) - 1); $vAnt = TM\Obligaciones::vencimientoEecc($cierreAnt);
    $cierreVer = $vAnt >= date('Y-m-d') ? $cierreAnt : $cierreSig; $vVer = TM\Obligaciones::vencimientoEecc($cierreVer); ?>
    <p class="nota" style="margin-top:0">Estados contables (PUB): cierre de ejercicio el <?= h(date('d/m', strtotime($c['fecha_balance']))) ?>. El balance al <?= h(date('d/m/Y', strtotime($cierreVer))) ?> vence el <b><?= h(date('d/m/Y', strtotime($vVer))) ?></b>; el aviso aparece en el calendario el <?= h(date('d/m/Y', strtotime(TM\Obligaciones::avisoEecc($vVer)))) ?>.</p>
  <?php endif ?>
<?php endif ?>
<?php endif ?>
<?php if (!$esCli && $puede): ?>
<details class="card" style="margin:10px 0 18px"<?= $impCli ? '' : ' open' ?>>
  <summary style="font-weight:600;color:var(--acc)">Editar impuestos del cliente</summary>
  <form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>">
    <?php $detect = TM\Obligaciones::desdePadron(json_decode((string)$c['impuestos'], true) ?: [], $c['condicion_iva'], $c['razon_social']); ?>
    <?= checklist_impuestos(array_keys($impCli), $detect) ?>
    <div style="display:flex;flex-wrap:wrap;gap:14px;margin-top:12px;padding-top:10px;border-top:1px solid var(--line2)">
      <?php foreach (TM\Obligaciones::CON_FORMA_PAGO as $k): $fp = $formas[$k] ?? 'vep'; ?>
        <label style="font-size:13px;color:var(--mut)">Forma de pago · <?= h(TM\Obligaciones::nombre($k)) ?><br>
          <select name="forma[<?= $k ?>]" style="padding:6px"><option value="vep"<?= $fp === 'vep' ? ' selected' : '' ?>>VEP (se marca a mano al enviarlo)</option><option value="debito"<?= $fp === 'debito' ? ' selected' : '' ?>>Débito automático (pagado al vencimiento)</option></select></label>
      <?php endforeach ?>
      <label style="font-size:13px;color:var(--mut)" title="Los impuestos de períodos anteriores no generan vencimientos">Inicio de actividades<br>
        <input type="date" name="inicio_actividades" value="<?= h((string)($c['inicio_actividades'] ?? '')) ?>" style="padding:6px"></label>
      <label style="font-size:13px;color:var(--mut)" title="Se usa el día y mes del cierre. Los estados contables (PUB) vencen 6 meses después.">Fecha de balance (cierre de ejercicio)<br>
        <input type="date" name="fecha_balance" value="<?= h((string)($c['fecha_balance'] ?? '')) ?>" style="padding:6px"></label>
    </div>
    <p style="margin:10px 0 0"><button name="accion" value="impuestos">Guardar impuestos</button></p>
  </form>
</details>
<?php endif ?>
<style>
  h2 .stamp { display:inline-block; margin-left:8px; padding:2px 8px; border-radius:20px; background:#f0f2f4; color:var(--mut); font-size:12px; font-weight:500; vertical-align:middle }
  .oblig td, .oblig th { padding:8px 8px }
  .oblig .celda + .celda { margin-top:6px; padding-top:6px; border-top:1px dashed var(--line2) }
  .oblig .mini { display:block; margin:2px 0 0 }
  .oblig button.link, .oblig summary { background:none; border:0; min-height:0; padding:0; color:var(--acc); font-size:12px; font-weight:500; cursor:pointer; list-style:none; margin-top:3px }
  .oblig summary::-webkit-details-marker { display:none }
  .oblig details.marcar { position:relative }
  .oblig details.marcar[open] form { position:absolute; left:50%; transform:translateX(-50%); top:20px; z-index:20; background:#fff; border:1px solid var(--line); border-radius:8px; padding:10px; box-shadow:0 6px 18px rgba(16,24,40,.14); text-align:left; display:grid; gap:8px; width:200px }
  .oblig details.marcar form input { width:100%; padding:6px; font-size:13px }
</style>

<?php if (modulo_dfe()): ?>
<h2 id="dfe">Domicilio Fiscal Electrónico</h2>
<?php if (!$esCli): ?><div class="aviso">"Leer completo" trae el texto desde ARCA y la comunicación puede quedar como leída (notificada) allá. "Marcar revisada" es solo un control interno del estudio.</div><?php endif ?>
<table>
  <thead><tr><th>Publicada</th><th>Organismo</th><th>Asunto</th><th>Vence</th><th>Estado ARCA</th><?php if (!$esCli): ?><th>Revisión</th><th></th><?php endif ?></tr></thead>
  <tbody>
  <?php foreach ($dfe as $d): ?>
    <tr>
      <td><?= h($d['fecha_publicacion'] ? date('d/m/Y', strtotime($d['fecha_publicacion'])) : '') ?></td>
      <td><?= h($d['sistema_publicador']) ?></td>
      <td><?= h($d['asunto']) ?><?= $d['tiene_adjunto'] ? ' 📎' : '' ?>
        <?php if ($d['mensaje']): ?><details><summary>Ver mensaje</summary><div style="white-space:pre-wrap"><?= h(strip_tags($d['mensaje'])) ?></div></details><?php endif ?>
      </td>
      <td><?= h($d['fecha_vencimiento'] ? date('d/m/Y', strtotime($d['fecha_vencimiento'])) : '—') ?></td>
      <td><?= h($d['estado_desc']) ?></td>
      <?php if (!$esCli): ?>
      <td><?= $d['revisada_en'] ? '<span class="tag t-ok">' . h($d['revisor']) . ' ' . h(date('d/m', strtotime($d['revisada_en']))) . '</span>' : '<span class="tag t-amb">pendiente</span>' ?></td>
      <td style="white-space:nowrap">
        <?php if ($puede): ?>
        <form method="post" style="display:inline">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
          <input type="hidden" name="id_comunicacion" value="<?= h((string)$d['id_comunicacion']) ?>">
          <?php if (!$d['mensaje']): ?><button name="accion" value="leer" class="btn-sec" onclick="return confirm('Puede quedar notificada en ARCA. ¿Continuar?')">Leer completo</button><?php endif ?>
          <?php if (!$d['revisada_en']): ?><button name="accion" value="revisada">Marcar revisada</button><?php endif ?>
        </form>
        <?php endif ?>
      </td>
      <?php endif ?>
    </tr>
  <?php endforeach ?>
  <?php if (!$dfe): ?><tr><td colspan="7" style="color:var(--mut)">Sin comunicaciones registradas.</td></tr><?php endif ?>
  </tbody>
</table>

<?php endif ?>

<h2 id="facturacion">Facturación · Mis Comprobantes <span class="stamp"><?= h(TM\Resumen::etiquetaSync($sync['comprobantes'])) ?></span> <?php if (!$esCli): ?><a href="importar.php?cliente=<?= (int)$c['id'] ?>" style="font-size:13px;font-weight:400;margin-left:8px">Importar</a><?php endif ?>
  <a href="facturacion.php?id=<?= (int)$c['id'] ?>" style="font-size:13px;font-weight:400;margin-left:8px">Evolución de facturación</a></h2>
<?php $mono = TM\Comprobantes::controlMonotributo($c); $fmt = fn($v) => $v === null ? '—' : '$ ' . number_format((float)$v, 2, ',', '.'); ?>
<?php if ($mono): ?>
  <?php $pct = $mono['porcentaje']; $cls = $mono['excluye'] ? 't-red' : ($pct !== null && $pct >= 100 ? 't-red' : ($pct !== null && $pct >= 80 ? 't-amb' : 't-ok')); ?>
  <div class="kpis">
    <div class="kpi"><div class="l">Facturado últimos 12 meses</div><div class="n"><?= $fmt($mono['facturado']) ?></div></div>
    <div class="kpi"><div class="l">Categoría actual</div><div class="n"><?= h($mono['categoria'] ?? '?') ?></div><div class="d">Tope <?= $fmt($mono['tope'] ?: null) ?></div></div>
    <div class="kpi"><div class="l">Uso del tope</div><div class="n"><span class="tag <?= $cls ?>" style="font-size:18px"><?= $pct === null ? '—' : number_format($pct, 1, ',', '.') . ' %' ?></span></div>
      <div class="d"><?= $mono['excluye'] ? 'Supera la categoría K: riesgo de exclusión' : 'Por facturación corresponde: ' . h((string)$mono['corresponde']) ?></div></div>
  </div>
  <p style="color:var(--mut);font-size:13px;margin-top:-8px">Solo considera ingresos brutos (facturación emitida). La recategorización también evalúa superficie, energía y alquileres.</p>
<?php endif ?>
<?php $res = TM\Comprobantes::resumenMensual((int)$c['id'], 12); ?>
<?php if ($mono): /* Monotributo: no hay IVA discriminado, se compara ventas contra compras */ ?>
<?php $pctFmt = fn($v) => $v === null ? '—' : number_format($v, 1, ',', '.') . ' %'; $tv = $tc = 0.0; ?>
<table>
  <thead><tr><th>Mes</th><th class="num">Ventas (cant.)</th><th class="num">Ventas ($)</th><th class="num">Compras (cant.)</th><th class="num">Compras ($)</th><th class="num">Diferencia ($)</th><th class="num">Diferencia (%)</th></tr></thead>
  <tbody>
  <?php foreach ($res as $mes => $r):
      $v = (float)($r['emitido']['total'] ?? 0); $cp = (float)($r['recibido']['total'] ?? 0); $d = $v - $cp; $tv += $v; $tc += $cp;
      $p = $v != 0.0 ? $d / $v * 100 : null; ?>
    <tr><td><?= h(substr($mes, 5, 2) . '/' . substr($mes, 0, 4)) ?></td>
      <td class="num"><?= (int)($r['emitido']['cant'] ?? 0) ?></td><td class="num"><?= $fmt($v) ?></td>
      <td class="num"><?= (int)($r['recibido']['cant'] ?? 0) ?></td><td class="num"><?= $fmt($cp) ?></td>
      <td class="num"><b<?= $d < 0 ? ' style="color:var(--red)"' : '' ?>><?= $fmt($d) ?></b></td>
      <td class="num"<?= $p !== null && $p < 0 ? ' style="color:var(--red)"' : '' ?>><?= $pctFmt($p) ?></td></tr>
  <?php endforeach ?>
  <?php if ($res): $dt = $tv - $tc; $pt = $tv != 0.0 ? $dt / $tv * 100 : null; ?>
    <tr style="background:#fafafa"><td><b>Total</b></td><td></td><td class="num"><b><?= $fmt($tv) ?></b></td><td></td><td class="num"><b><?= $fmt($tc) ?></b></td>
      <td class="num"><b<?= $dt < 0 ? ' style="color:var(--red)"' : '' ?>><?= $fmt($dt) ?></b></td><td class="num"><b><?= $pctFmt($pt) ?></b></td></tr>
  <?php else: ?>
    <tr><td colspan="7" style="color:var(--mut)">Sin comprobantes importados. <?php if (!$esCli): ?><a href="importar.php?cliente=<?= (int)$c['id'] ?>">Importar Mis Comprobantes</a><?php endif ?></td></tr>
  <?php endif ?>
  </tbody>
</table>
<p style="color:var(--mut);font-size:13px">Montos totales de los comprobantes (las notas de crédito restan). Diferencia (%) = (ventas − compras) / ventas. Si las compras superan a las ventas se marca en rojo: ARCA puede usarlo como indicio de ingresos no declarados.</p>
<?php else: ?>
<table>
  <thead><tr><th>Mes</th><th class="num">Neto ventas</th><th class="num">IVA débito</th><th class="num">Total ventas</th><th class="num">Neto compras</th><th class="num">IVA crédito</th><th class="num">Total compras</th><th class="num">Débito − crédito</th></tr></thead>
  <tbody>
  <?php foreach ($res as $mes => $r): $e = $r['emitido']; $rc = $r['recibido']; ?>
    <tr><td><?= h(substr($mes, 5, 2) . '/' . substr($mes, 0, 4)) ?></td>
      <td class="num"><?= $fmt($e['neto'] ?? null) ?></td><td class="num"><?= $fmt($e['iva'] ?? null) ?></td><td class="num"><?= $fmt($e['total'] ?? null) ?></td>
      <td class="num"><?= $fmt($rc['neto'] ?? null) ?></td><td class="num"><?= $fmt($rc['iva'] ?? null) ?></td><td class="num"><?= $fmt($rc['total'] ?? null) ?></td>
      <td class="num"><b><?= $fmt((float)($e['iva'] ?? 0) - (float)($rc['iva'] ?? 0)) ?></b></td></tr>
  <?php endforeach ?>
  <?php if (!$res): ?><tr><td colspan="8" style="color:var(--mut)">Sin comprobantes importados. <?php if (!$esCli): ?><a href="importar.php?cliente=<?= (int)$c['id'] ?>">Importar Mis Comprobantes</a><?php endif ?></td></tr><?php endif ?>
  </tbody>
</table>
<p style="color:var(--mut);font-size:13px">Débito − crédito es una estimación a partir de los comprobantes: no incluye retenciones, percepciones ni saldos de períodos anteriores.</p>
<?php endif ?>

<?php $sctD = TM\Sct::ultima((int)$c['id']); $tS = $sctD['totales']; ?>
<h2 id="sct">Cuentas Tributarias<?php if ($sctD['fecha']): ?> <span style="color:var(--mut);font-weight:400;font-size:13px">· datos al <?= h(date('d/m/Y', strtotime($sctD['fecha']))) ?></span><?php endif ?> <span class="stamp"><?= h(TM\Resumen::etiquetaSync($sync['sct'])) ?></span>
  <?php if (!$esCli): ?><a href="importar.php?cliente=<?= (int)$c['id'] ?>" style="font-size:13px;font-weight:400;margin-left:8px">Importar</a><?php endif ?></h2>
<?php if ($sctD['filas']): ?>
  <div class="kpis">
    <div class="kpi"><div class="l">Saldo (capital)</div><div class="n"><?= $fmt($tS['saldo']) ?></div></div>
    <div class="kpi"><div class="l">Intereses</div><div class="n"><?= $fmt($tS['resarcitorio'] + $tS['punitorio']) ?></div><div class="d">Resarcitorios <?= $fmt($tS['resarcitorio']) ?> · punitorios <?= $fmt($tS['punitorio']) ?></div></div>
    <div class="kpi"><div class="l">Total adeudado</div><div class="n" style="color:<?= $tS['total'] > 0 ? 'var(--red)' : 'var(--ok)' ?>"><?= $fmt($tS['total']) ?></div></div>
  </div>
  <table>
    <thead><tr><th>Impuesto</th><th class="num">Conceptos</th><th>Más antiguo</th><th class="num">Saldo</th><th class="num">Intereses</th><th class="num">Total</th></tr></thead>
    <tbody>
    <?php foreach ($sctD['por_impuesto'] as $imp => $pi): ?>
      <tr><td><?= h($imp) ?></td><td class="num"><?= (int)$pi['cant'] ?></td><td><?= $pi['desde'] ? h(date('d/m/Y', strtotime($pi['desde']))) : '—' ?></td>
        <td class="num"><?= $fmt($pi['saldo']) ?></td><td class="num"><?= $fmt($pi['intereses']) ?></td><td class="num"><b><?= $fmt($pi['total']) ?></b></td></tr>
    <?php endforeach ?>
      <tr style="background:#fafafa"><td><b>Total</b></td><td></td><td></td><td class="num"><b><?= $fmt($tS['saldo']) ?></b></td><td class="num"><b><?= $fmt($tS['resarcitorio'] + $tS['punitorio']) ?></b></td><td class="num"><b><?= $fmt($tS['total']) ?></b></td></tr>
    </tbody>
  </table>
  <?php $evo = TM\Sct::evolucion($id, 12); $MC = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic']; ?>
  <div class="card" style="margin:14px 0">
    <b>Evolución de la deuda</b>
    <?php if (count($evo) < 2): ?>
      <p class="nota" style="margin:6px 0 0">Para comparar hace falta al menos dos SCT con distinta fecha de emisión. Dejá en la carpeta "Cuentas Tributarias" del cliente cada exportación que bajes: el dashboard usa la más nueva y guarda las anteriores para este comparativo.</p>
    <?php else: $ult = end($evo); $max = max(array_column($evo, 'total')) ?: 1; ?>
      <p style="margin:6px 0 10px;font-size:15px">
        <?php $v = $ult['var']; $pv = $ult['var_pct']; $ant = $evo[count($evo) - 2]; ?>
        <b><?= h(date('d/m/Y', strtotime($ant['fecha']))) ?> vs. <?= h(date('d/m/Y', strtotime($ult['fecha']))) ?></b>: la deuda
        <?php if (abs($v) < 0.01): ?><b>no cambió</b>.
        <?php else: ?><b style="color:<?= $v < 0 ? 'var(--ok)' : 'var(--red)' ?>"><?= $v < 0 ? '▼ bajó' : '▲ subió' ?> <?= $fmt(abs($v)) ?><?= $pv !== null ? ' (' . number_format(abs($pv), 1, ',', '.') . ' %)' : '' ?></b>.<?php endif ?>
      </p>
      <svg viewBox="0 0 760 170" style="width:100%;height:auto;display:block" role="img" aria-label="Deuda total por mes">
        <?php $n = count($evo); $w = 760 / $n; foreach ($evo as $i => $e): $h = $e['total'] / $max * 110; $bw = min($w * 0.5, 64); $x = $i * $w + ($w - $bw) / 2; ?>
          <rect x="<?= round($x, 1) ?>" y="<?= round(130 - $h, 1) ?>" width="<?= round($bw, 1) ?>" height="<?= round(max($h, 1), 1) ?>" rx="3" fill="<?= $i === $n - 1 ? '#3a78b5' : '#13283f' ?>" opacity="<?= $i === $n - 1 ? 1 : .75 ?>"><title><?= h(date('d/m/Y', strtotime($e['fecha'])) . ': ' . strip_tags($fmt($e['total']))) ?></title></rect>
          <text x="<?= round($i * $w + $w / 2, 1) ?>" y="<?= round(124 - $h, 1) ?>" text-anchor="middle" font-size="11" fill="#4f5e6e"><?= h($e['total'] >= 1e6 ? number_format($e['total'] / 1e6, 1, ',', '.') . ' M' : number_format($e['total'] / 1e3, 0, ',', '.') . ' mil') ?></text>
          <text x="<?= round($i * $w + $w / 2, 1) ?>" y="150" text-anchor="middle" font-size="11.5" fill="#4f5e6e"><?= h(date('d/m/y', strtotime($e['fecha']))) ?></text>
        <?php endforeach ?>
      </svg>
      <div style="overflow-x:auto;margin-top:8px">
      <table>
        <thead><tr><th>Datos al</th><th class="num">Capital</th><th class="num">Intereses</th><th class="num">Total</th><th>Comparación</th><th class="num">Variación</th><th class="num">%</th></tr></thead>
        <tbody>
        <?php foreach (array_reverse($evo) as $e): ?>
          <tr><td><?= h(date('d/m/Y', strtotime($e['fecha']))) ?></td>
            <td class="num"><?= $fmt($e['capital']) ?></td><td class="num"><?= $fmt($e['intereses']) ?></td><td class="num"><b><?= $fmt($e['total']) ?></b></td>
            <td style="white-space:nowrap"><?= $e['prev_fecha'] ? h(date('d/m/Y', strtotime($e['prev_fecha'])) . ' vs. ' . date('d/m/Y', strtotime($e['fecha']))) : '—' ?></td>
            <td class="num" style="color:<?= $e['var'] === null || abs($e['var']) < 0.01 ? 'var(--mut)' : ($e['var'] < 0 ? 'var(--ok)' : 'var(--red)') ?>"><?= $e['var'] === null ? '—' : ($e['var'] < 0 ? '▼ ' : ($e['var'] > 0 ? '▲ ' : '')) . $fmt(abs($e['var'])) ?></td>
            <td class="num"><?= $e['var_pct'] === null ? '—' : number_format($e['var_pct'], 1, ',', '.') . ' %' ?></td></tr>
        <?php endforeach ?>
        </tbody>
      </table>
      </div>
      <p class="nota" style="margin:6px 0 0">Cada fila es un SCT importado, comparado con el anterior. Los intereses crecen con el tiempo aunque no haya deuda nueva; si la deuda pasa a un plan de facilidades, deja de figurar acá.</p>
    <?php endif ?>
  </div>
  <details style="margin-top:10px">
    <summary style="cursor:pointer;color:var(--acc);font-weight:600">Ver detalle (<?= count($sctD['filas']) ?> conceptos)</summary>
    <div style="overflow-x:auto;margin-top:8px">
    <table>
      <thead><tr><th>Impuesto</th><th>Concepto / subconcepto</th><th>Período</th><th>Vencimiento</th><th class="num">Saldo</th><th class="num">Int. resarc.</th><th class="num">Int. punit.</th><th class="num">Total</th></tr></thead>
      <tbody>
      <?php foreach ($sctD['filas'] as $s): $tot = (float)$s['deuda'] + (float)$s['int_resarcitorio'] + (float)$s['int_punitorio'];
            $per = preg_match('/^(\d{4})(\d{2})$/', (string)$s['periodo'], $pm) ? "$pm[2]/$pm[1]" : $s['periodo']; ?>
        <tr><td style="font-size:13px"><?= h($s['impuesto']) ?></td>
          <td style="font-size:13px"><?= h($s['subconcepto'] && $s['subconcepto'] !== $s['concepto'] ? $s['subconcepto'] : $s['concepto']) ?></td>
          <td><?= h($per) ?></td><td><?= $s['vencimiento'] ? h(date('d/m/Y', strtotime($s['vencimiento']))) : '—' ?></td>
          <td class="num"><?= (float)$s['deuda'] ? $fmt((float)$s['deuda']) : '—' ?></td><td class="num"><?= (float)$s['int_resarcitorio'] ? $fmt((float)$s['int_resarcitorio']) : '—' ?></td>
          <td class="num"><?= (float)$s['int_punitorio'] ? $fmt((float)$s['int_punitorio']) : '—' ?></td><td class="num"><b><?= $fmt($tot) ?></b></td></tr>
      <?php endforeach ?>
      </tbody>
    </table>
    </div>
  </details>
  <p style="color:var(--mut);font-size:13px">Según la exportación de Cuentas Tributarias de ARCA. Los intereses están calculados al <?= h(date('d/m/Y', strtotime($sctD['filas'][0]['fecha_intereses'] ?? $sctD['fecha']))) ?>.</p>
<?php else: ?>
  <p style="color:var(--mut)">Sin datos de Cuentas Tributarias.<?php if (!$esCli): ?> <a href="importar.php?cliente=<?= (int)$c['id'] ?>">Importar exportación de SCT</a><?php endif ?></p>
<?php endif ?>

<?php $planesCli = TM\Planes::delCliente($id); if ($planesCli):
  $ESTC = ['pagada' => ['t-ok', 'Pagada'], 'debitada' => ['t-ok', 'Debitada'], 'impaga' => ['t-red', 'Impaga'], 'sin_confirmar' => ['t-amb', 'A confirmar'], 'proxima' => ['t-blue', 'Próxima'], 'pendiente' => ['t-mut', 'Pendiente']]; ?>
<h2 id="planes">Planes de facilidades (ARCA) <span class="stamp">cargado el <?= h(date('d/m/Y', strtotime(max(array_column($planesCli, 'registrado'))))) ?></span></h2>
<?php foreach ($planesCli as $pl): $px = $pl['proxima']; ?>
<?php if ($pl['sin_cronograma']): ?>
  <div class="aviso" style="margin-bottom:10px"><b>Plan <?= h($pl['nro_plan']) ?>:</b> está cargado el detalle de pagos pero falta el cronograma de cuotas.<?php if (!$esCli): ?> Bajalo de Mis Facilidades (<code>MIS_FACILIDADES.pdf</code>) y dejalo en la subcarpeta <code>PARCA</code>.<?php endif ?></div>
<?php else: ?>
<?php if ($pl['impagas']): ?><div class="aviso error" style="margin-bottom:10px"><b>Plan <?= h($pl['nro_plan']) ?>:</b> <?= count($pl['impagas']) === 1 ? 'la cuota ' . (int)$pl['impagas'][0]['cuota'] . ' figura impaga' : 'las cuotas ' . h(implode(', ', array_column($pl['impagas'], 'cuota'))) . ' figuran impagas' ?> según el detalle de pagos al <?= h(date('d/m/Y', strtotime($pl['pagos_al']))) ?>.</div><?php endif ?>
<div class="kpis" style="margin-bottom:10px">
  <div class="kpi"><div class="l">Plan <?= h($pl['nro_plan']) ?></div><div class="n"><?= (int)$pl['pagadas'] ?> <span style="font-size:15px;color:var(--mut);font-weight:500">de <?= (int)$pl['cuotas'] ?> cuotas pagas</span></div>
    <div class="barra" style="height:6px;background:#eef1f4;border-radius:4px;margin:8px 0 4px"><i style="display:block;height:6px;border-radius:4px;background:var(--ok);width:<?= $pl['cuotas'] ? round(100 * $pl['pagadas'] / $pl['cuotas']) : 0 ?>%"></i></div>
    <div class="d">consolidado el <?= $pl['fecha_consolidacion'] ? h(date('d/m/Y', strtotime($pl['fecha_consolidacion']))) : '—' ?> · última cuota <?= $pl['ultima'] ? h(date('m/Y', strtotime($pl['ultima']))) : '—' ?></div></div>
  <div class="kpi"><div class="l">Próxima cuota</div><div class="n"><?= $px ? $fmt($px['total']) : '—' ?></div>
    <div class="d"><?= $px ? 'cuota ' . (int)$px['cuota'] . ' · se debita el ' . h(date('d/m/Y', strtotime($px['vencimiento']))) : 'sin cuotas por vencer' ?></div></div>
  <div class="kpi"><div class="l">Saldo pendiente</div><div class="n"><?= $fmt($pl['saldo_pendiente']) ?></div>
    <div class="d">capital <?= $fmt($pl['capital_pendiente']) ?> · total del plan <?= $fmt($pl['total']) ?></div></div>
</div>
<?php endif ?>
<?php if ($pl['pagos_cuenta']): $pc = $pl['pagos_cuenta']; ?>
  <p style="margin:0 0 8px;font-size:14px">Pago a cuenta: <b><?= $fmt($pc['total']) ?></b> el <?= $pc['fecha'] ? h(date('d/m/Y', strtotime($pc['fecha']))) : '—' ?> <span class="tag <?= TM\Planes::pagoOk($pc['estado']) ? 't-ok' : 't-amb' ?>"><?= h($pc['estado'] ?: 'Registrado') ?></span></p>
<?php endif ?>
<?php if (!$pl['sin_cronograma']): ?>
<details style="margin-bottom:14px"><summary style="cursor:pointer;font-size:14px;color:var(--acc)">Ver las <?= (int)$pl['cuotas'] ?> cuotas del plan <?= h($pl['nro_plan']) ?></summary>
<div style="overflow-x:auto;margin-top:8px">
<table style="font-size:13.5px">
  <thead><tr><th>Cuota</th><th class="num">Capital</th><th class="num">Interés financiero</th><th class="num">Total (1° venc.)</th><th>1° vencimiento</th><th class="num">Total (2° venc.)</th><th>2° vencimiento</th><th>Estado</th><th>Pago</th></tr></thead>
  <tbody>
  <?php foreach ($pl['cuotas_detalle'] as $q): [$cl, $et] = $ESTC[$q['estado']] ?? ['t-mut', $q['estado']]; ?>
    <tr<?= $q['estado'] === 'proxima' ? ' style="background:var(--acc-l)"' : '' ?>><td><?= (int)$q['cuota'] ?></td><td class="num"><?= $fmt($q['capital']) ?></td><td class="num"><?= $fmt($q['interes']) ?></td>
      <td class="num"><b><?= $fmt($q['total']) ?></b></td><td><?= $q['vencimiento'] ? h(date('d/m/Y', strtotime($q['vencimiento']))) : '—' ?></td>
      <td class="num"><?= $fmt($q['total_2']) ?></td><td><?= $q['vencimiento_2'] ? h(date('d/m/Y', strtotime($q['vencimiento_2']))) : '—' ?></td>
      <td><span class="tag <?= $cl ?>"><?= h($et) ?></span></td>
      <td style="font-size:12.5px;color:var(--mut)"><?= $q['pago'] ? h(($q['pago']['fecha'] ? date('d/m/Y', strtotime($q['pago']['fecha'])) : '') . ' · ' . $fmt($q['pago']['total'])) : '' ?></td></tr>
  <?php endforeach ?>
  </tbody>
</table>
</div>
</details>
<?php endif ?>
<?php endforeach ?>
<p style="color:var(--mut);font-size:13px">Según Mis Facilidades de ARCA: el cronograma de cuotas y el detalle de pagos del plan. Las cuotas se debitan el día 16; si el débito falla, se puede pagar hasta el 26 con interés resarcitorio.
  <?php $sinPg = array_filter($planesCli, fn($pl) => !$pl['con_pagos'] && !$pl['sin_cronograma']); if ($sinPg): ?>Sin detalle de pagos, las cuotas vencidas se toman como debitadas.<?php endif ?>
  <?php if (!$esCli): ?> Los dos PDF van en la subcarpeta <code>PARCA</code> de la carpeta de comprobantes (el detalle de pagos, p. ej. <code>MISFACILIDADES-1226.pdf</code>).<?php endif ?></p>
<?php endif ?>

<?php
  // Links a los comprobantes guardados en las carpetas de Drive del cliente (se abren a través del dashboard)
  $archComp = TM\Liquidaciones::archivos($id);
  $linksComp = function (string $cod, string $per) use ($archComp): string {
      $fs = $archComp[$cod][$per] ?? [];
      if (!$fs) return '<span style="color:var(--mut2)">—</span>';
      $o = [];
      foreach (['DDJJ' => 'DDJJ', 'ACUSE' => 'Acuse', 'VEP' => 'VEP'] as $k => $lbl) {
          if (isset($fs[$k])) $o[] = '<a class="lnk-comp" href="comprobante.php?f=' . rawurlencode($fs[$k]['id']) . '" target="_blank" rel="noopener" title="' . h($fs[$k]['nombre']) . '">' . $lbl . '</a>';
      }
      return '<span class="comp-col">' . implode('', $o) . '</span>';
  };
?>
<style>.lnk-comp{display:inline-block;font-size:12px;font-weight:600;padding:2px 7px;border-radius:5px;background:var(--acc-l);color:var(--acc-d);text-decoration:none;margin:1px 2px 1px 0}.lnk-comp:hover{background:var(--acc);color:#fff}.comp-col{display:inline-flex;flex-direction:column;align-items:flex-start;gap:2px}</style>
<?php if (!$mono && !sin_ddjj_iva($c)): ?>
<h2 id="iva">IVA · DDJJ presentadas (Portal IVA) <span class="stamp"><?= h(TM\Resumen::etiquetaSync($sync['iva'])) ?></span> <?php if (!$esCli): ?><a href="importar.php?cliente=<?= (int)$c['id'] ?>" style="font-size:13px;font-weight:400;margin-left:8px">Importar PDF</a><?php endif ?></h2>
<div style="overflow-x:auto">
<table>
  <thead><tr><th>Período</th><th>Estado</th><th>Presentada</th><th class="num">Débito</th><th class="num">Crédito</th><th class="num">Saldo técnico</th><th class="num">Ret. / percep.</th><th class="num">Libre disponib.</th><th class="num">A pagar</th><th>Comprobantes</th></tr></thead>
  <tbody>
  <?php foreach ($iva as $p): $st = $p['saldo'] === null ? null : (float)$p['saldo']; ?>
    <tr><td><?= h(substr($p['periodo'], 4, 2) . '/' . substr($p['periodo'], 0, 4)) ?></td>
      <td><span class="tag <?= str_starts_with((string)$p['estado'], 'Rectif') ? 't-amb' : 't-ok' ?>"><?= h($p['estado']) ?></span></td>
      <td><?= !empty($p['fecha_presentacion']) ? h(date('d/m/Y', strtotime($p['fecha_presentacion']))) : '—' ?></td>
      <td class="num"><?= $fmt($p['debito']) ?></td><td class="num"><?= $fmt($p['credito']) ?></td>
      <td class="num"><?= $st === null ? '—' : ($st < 0 ? '<span style="color:var(--ok)">' . $fmt(-$st) . ' a favor</span>' : $fmt($st)) ?></td>
      <td class="num"><?= $fmt($p['retenciones'] ?? null) ?></td>
      <td class="num"><?= $fmt($p['saldo_libre'] ?? null) ?></td>
      <td class="num"><?= !empty($p['saldo_a_pagar']) && (float)$p['saldo_a_pagar'] > 0 ? '<b style="color:var(--red)">' . $fmt($p['saldo_a_pagar']) . '</b>' : '—' ?></td>
      <td><?= $linksComp('IVA', $p['periodo']) ?></td></tr>
  <?php endforeach ?>
  <?php if (!$iva): ?><tr><td colspan="10" style="color:var(--mut)">Sin DDJJ de IVA cargadas.<?php if (!$esCli): ?> <a href="importar.php?cliente=<?= (int)$c['id'] ?>">Importar el PDF del F.2051</a><?php endif ?></td></tr><?php endif ?>
  </tbody>
</table>
</div>
<p style="color:var(--mut);font-size:13px">Datos tomados del F.2051 presentado. Saldo técnico "a favor" = crédito fiscal acumulado a favor del contribuyente.</p>
<?php endif ?>

<?php $iibb = TM\Arba::ddjj($id, 12); $verIibb = $iibb || isset($impCli['IIBB_ARBA']); if ($verIibb): ?>
<style>.t-iibb th,.t-iibb td{padding-left:6px;padding-right:6px}.t-iibb th{white-space:normal;line-height:1.2}</style>
<h2 id="iibb">IIBB ARBA · DDJJ presentadas<?php if ($iibb): ?> <span class="stamp">actualizado el <?= h(date('d/m/Y H:i', strtotime(max(array_column($iibb, 'registrado'))))) ?></span><?php endif ?></h2>
<div style="overflow-x:auto">
<table class="t-iibb" style="font-size:13px">
  <thead><tr><th>Período</th><th>Estado</th><th>Presentada</th><th class="num">Ingresos</th><th class="num">Alíc.</th><th class="num">Imp. determinado</th><th class="num">Retenc.</th><th class="num">Ret. bancarias</th><th class="num">Percep.</th><th class="num">Percep. aduaneras</th><th class="num">S. a favor ant.</th><th class="num">Saldo</th><th>Comprobantes</th></tr></thead>
  <tbody>
  <?php foreach ($iibb as $p): $sc = $p['saldo_cierre'] === null ? null : (float)$p['saldo_cierre']; ?>
    <tr><td><?= h(substr($p['periodo'], 4, 2) . '/' . substr($p['periodo'], 0, 4)) ?></td>
      <td><span class="tag <?= str_starts_with((string)$p['tipo_dj'], 'Rectif') ? 't-amb' : 't-ok' ?>"><?= h($p['tipo_dj'] ?: 'Presentada') ?></span></td>
      <td><?= !empty($p['fecha_presentacion']) ? h(date('d/m/Y', strtotime($p['fecha_presentacion']))) : '—' ?></td>
      <td class="num"><?= $fmt($p['ingresos']) ?></td>
      <td class="num"><?= h($p['alicuota'] ?? '—') ?></td>
      <td class="num"><?= $fmt($p['impuesto']) ?></td>
      <td class="num"><?= $fmt($p['retenciones']) ?></td>
      <td class="num"><?= $fmt($p['retenciones_banco']) ?></td>
      <td class="num"><?= $fmt($p['percepciones']) ?></td>
      <td class="num"><?= $fmt($p['percepciones_aduana']) ?></td>
      <td class="num"><?= $fmt($p['saldo_favor_anterior']) ?></td>
      <td class="num"><?= $sc === null ? '—' : ($sc > 0 ? '<b style="color:var(--red);white-space:nowrap">' . $fmt($sc) . '</b><br><small style="color:var(--mut)">a pagar</small>' : '<span style="color:var(--ok);white-space:nowrap">' . $fmt(-$sc) . '</span><br><small style="color:var(--mut)">a favor</small>') ?></td>
      <td><?= $linksComp('IIBB_ARBA', $p['periodo']) ?></td></tr>
  <?php endforeach ?>
  <?php if (!$iibb): ?><tr><td colspan="13" style="color:var(--mut)">Sin DDJJ de IIBB ARBA cargadas.<?php if (!$esCli): ?> Guardá los PDFs en la subcarpeta <code>ARBA IIBB</code> de la carpeta de comprobantes (<code>IIBB-<?= h($c['cuit']) ?>-DDJJ-1126.pdf</code>) y tocá Sincronizar.<?php endif ?></td></tr><?php endif ?>
  </tbody>
</table>
</div>
<p style="color:var(--mut);font-size:13px">Datos tomados del comprobante de DDJJ de ARBA (R-606M). Saldo = impuesto determinado − retenciones (comunes y bancarias) − percepciones (comunes y aduaneras) − saldo a favor anterior.</p>

<?php endif ?>

<?php
// ---------- Convenio Multilateral ----------
if (TM\ConvenioMultilateral::aplica($id)):
  $CMJ = TM\ConvenioMultilateral::JURISDICCIONES;
  $cmV = TM\ConvenioMultilateral::vigente($id);
  $cmHist = TM\ConvenioMultilateral::historial($id);
  $fmtCm = fn($v) => '$ ' . number_format((float)$v, 2, ',', '.');
  $coefTxt = fn($v) => number_format((float)$v, 4, ',', '.');
  TM\ConvenioMultilateral::asegurarTablasDdjj();
  $djLista = Db::all('SELECT * FROM cm_ddjj WHERE cliente_id=? ORDER BY periodo DESC LIMIT 12', [$id]);
  $perPend = date('Ym', strtotime('first day of last month'));
  if ($djLista) { $sigDj = (new DateTimeImmutable(substr($djLista[0]['periodo'], 0, 4) . '-' . substr($djLista[0]['periodo'], 4, 2) . '-01'))->modify('+1 month')->format('Ym'); if ($sigDj < $perPend) $perPend = $sigDj; elseif ($sigDj > $perPend) $perPend = $sigDj; }
  $perCm = preg_match('/^\d{6}$/', (string)($_GET['cm_per'] ?? '')) ? (string)$_GET['cm_per'] : $perPend;
  $dPerCm = new DateTimeImmutable(substr($perCm, 0, 4) . '-' . substr($perCm, 4, 2) . '-01');
  $perAntCm = $dPerCm->modify('-1 month')->format('Ym');
  $datPer = !$esCli ? TM\ConvenioMultilateral::periodo($id, $perCm) : ['base' => null, 'ded' => [], 'guardado' => false];
  $sug = !$esCli ? TM\ConvenioMultilateral::baseSugerida($id) : null;
  $baseCm = $datPer['base'] ?? ($sug && $sug['periodo'] === $perCm ? $sug['neto'] : (Db::one("SELECT SUM(signo*neto_gravado) n FROM mc_comprobantes WHERE cliente_id=? AND origen='emitido' AND DATE_FORMAT(fecha,'%Y%m')=?", [$id, $perCm])['n'] ?? 0));
  $baseCm = (float)$baseCm;
  // Saldo a favor anterior: si el período no está guardado, se propone el que dejó el mes anterior
  $dedCm = $datPer['ded'];
  if (!$datPer['guardado'] && !$esCli) foreach (TM\ConvenioMultilateral::favorQueDeja($id, $perAntCm) as $j => $v) $dedCm[$j]['saldo_favor'] = $v;
?>
<h2 id="cm">Convenio Multilateral<?php if ($cmV): ?> <span class="stamp">vigente desde <?= h(TM\Obligaciones::etiquetaPeriodo($cmV['desde'])) ?></span><?php endif ?></h2>
<?php if (!$cmV): ?>
  <p style="color:var(--mut)">Todavía no hay jurisdicciones cargadas.<?= $puede && !$esCli ? ' Cargalas abajo con su coeficiente unificado y su alícuota.' : '' ?></p>
<?php else: $okSuma = abs($cmV['suma'] - 1) <= 0.0001; $dist = TM\ConvenioMultilateral::distribuir($cmV, 0); ?>
  <p style="margin:0 0 10px;font-size:14px">
    <b><?= h(TM\ConvenioMultilateral::REGIMENES[$cmV['regimen']] ?? $cmV['regimen']) ?></b>
    <?php if ($cmV['sede']): ?> · Sede: <?= h($CMJ[$cmV['sede']] ?? $cmV['sede']) ?><?php endif ?>
    <?php if ($cmV['nro_inscripcion']): ?> · Inscripción CM <?= h($cmV['nro_inscripcion']) ?><?php endif ?>
    · Coeficientes: <span class="tag <?= $okSuma ? 't-ok' : 't-amb' ?>">suman <?= $coefTxt($cmV['suma']) ?></span><?= $okSuma ? '' : ' <span style="color:#b54708;font-size:13px">deberían sumar 1</span>' ?>
    <?php if ($cmV['nota']): ?><br><span class="cuit"><?= h($cmV['nota']) ?></span><?php endif ?>
  </p>
  <table style="font-size:13.5px">
    <thead><tr><th>Jurisdicción</th><th class="num">Coeficiente</th><th class="num">Alícuota</th></tr></thead>
    <tbody>
    <?php foreach ($dist['filas'] as $j): ?>
      <tr><td><?= h($j['nombre']) ?> <span class="cuit"><?= h($j['jurisdiccion']) ?></span><?= $j['jurisdiccion'] === $cmV['sede'] ? ' <span class="tag t-blue">sede</span>' : '' ?></td>
        <td class="num"><?= $coefTxt($j['coeficiente']) ?></td>
        <td class="num"><?= $j['alicuota'] !== null ? number_format((float)$j['alicuota'], 2, ',', '.') . ' %' : '<span class="cuit">sin cargar</span>' ?></td>
</tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <h3 style="margin:18px 0 6px;font-size:15px">DDJJ CM03 presentadas</h3>
  <div style="overflow-x:auto">
  <table style="font-size:13.5px">
    <thead><tr><th>Período</th><th>Estado</th><th>Presentada</th><th class="num">Imp. determinado</th><th class="num">Valores que restan</th><th class="num">Valores que suman</th><th class="num">A favor</th><th class="num">A pagar</th><th>Comprobantes</th></tr></thead>
    <tbody>
    <?php foreach ($djLista as $dj): $jj = Db::all('SELECT * FROM cm_ddjj_jur WHERE cliente_id=? AND periodo=? ORDER BY jurisdiccion', [$id, $dj['periodo']]);
      $sum = fn($k) => array_sum(array_map(fn($x) => (float)$x[$k], $jj)); $fav = $sum('favor_contrib'); $pag = $dj['total_pagar'] !== null ? (float)$dj['total_pagar'] : $sum('pagar'); ?>
      <tr><td><?= h(TM\Obligaciones::etiquetaPeriodo($dj['periodo'])) ?></td>
        <td><span class="tag <?= stripos((string)$dj['secuencia'], 'rect') !== false ? 't-amb' : 't-ok' ?>"><?= h($dj['secuencia'] ?: 'Original') ?></span></td>
        <td><?= $dj['presentada'] ? h(date('d/m/Y', strtotime($dj['presentada']))) : '—' ?><?php if ($dj['transaccion']): ?><div class="cuit">trans. <?= h($dj['transaccion']) ?></div><?php endif ?></td>
        <td class="num"><?= $fmtCm($sum('determinado')) ?></td>
        <td class="num"><?= $sum('restan') > 0 ? '−' . $fmtCm($sum('restan')) : '—' ?></td>
        <td class="num"><?= $sum('suman') > 0 ? $fmtCm($sum('suman')) : '—' ?></td>
        <td class="num"><?= $fav > 0.005 ? '<span style="color:var(--ok)">' . $fmtCm($fav) . '</span>' : '—' ?></td>
        <td class="num"><?= $pag > 0.005 ? '<b style="color:var(--red)">' . $fmtCm($pag) . '</b>' : '—' ?></td>
        <td><?= $linksComp('IIBB_CM', $dj['periodo']) ?></td></tr>
      <tr><td></td><td colspan="8" class="cuit" style="white-space:normal;padding-top:0">
        <?= implode(' · ', array_map(fn($x) => h($CMJ[$x['jurisdiccion']] ?? $x['jurisdiccion']) . ': ' . ((float)$x['pagar'] > 0.005 ? 'a pagar ' . $fmtCm($x['pagar']) : ((float)$x['favor_contrib'] > 0.005 ? 'a favor ' . $fmtCm($x['favor_contrib']) : 'sin saldo')), $jj)) ?></td></tr>
    <?php endforeach ?>
    <?php if (!$djLista): ?><tr><td colspan="9" style="color:var(--mut)">Sin DDJJ CM03 leídas. Se toman de la carpeta CM (CMM-CUIT-DDJJ-MMAA.pdf) al sincronizar.</td></tr><?php endif ?>
    </tbody>
  </table>
  </div>
  <?php // Archivos CMM-…-DDJJ que pasaron por el sync pero no están en el cuadro: qué dijo el lector
    $leidosCm = array_flip(array_column(Db::all('SELECT periodo FROM cm_ddjj WHERE cliente_id=?', [$id]), 'periodo'));
    $faltanCm = [];
    try {
      foreach (Db::all("SELECT nombre, estado, detalle, procesado FROM drive_archivos WHERE nombre LIKE ? ORDER BY nombre", ['CMM-' . $c['cuit'] . '-DDJJ-%']) as $fa) {
        $nn = TM\Liquidaciones::nombre($fa['nombre']);
        if ($nn && !isset($leidosCm[$nn['periodo']])) $faltanCm[$nn['periodo']] = $fa;
      }
    } catch (\Throwable) {}
    krsort($faltanCm);
    if ($faltanCm): ?>
    <div class="nota" style="margin:8px 0;font-size:13px;white-space:normal">
      <b>DDJJ de la carpeta CM que no entraron al cuadro</b> (se vuelven a leer en la próxima sincronización):
      <ul style="margin:4px 0 0 18px;padding:0">
        <?php foreach ($faltanCm as $fa): ?><li><?= h($fa['nombre']) ?> · <?= h(strtoupper($fa['estado'])) ?> · <?= h(mb_strimwidth((string)$fa['detalle'], 0, 220, '…')) ?></li><?php endforeach ?>
      </ul>
    </div>
  <?php endif ?>
  <p style="color:var(--mut);font-size:13px">Datos de la DDJJ CM03. «Valores que restan»: retenciones, percepciones, recaudaciones bancarias y saldo a favor anterior. El saldo a favor de cada jurisdicción se propone como saldo a favor anterior del mes siguiente.</p>
  <?php if (!$esCli): $liq = TM\ConvenioMultilateral::liquidar($cmV, $baseCm, $dedCm); $MESCM = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre']; ?>
  <?php $djCm = TM\ConvenioMultilateral::ddjj($id, $perCm); ?>
 <h3 style="margin:18px 0 6px;font-size:15px">Liquidación estimada · <?= h(ucfirst($MESCM[(int)$dPerCm->format('n')]) . ' ' . $dPerCm->format('Y')) ?>
    <span style="font-weight:400;font-size:13px;margin-left:8px"><a href="?id=<?= $id ?>&amp;cm_per=<?= $perAntCm ?>#cm">‹ anterior</a> · <a href="?id=<?= $id ?>&amp;cm_per=<?= $dPerCm->modify('+1 month')->format('Ym') ?>#cm">siguiente ›</a></span>
    <?php if ($djCm): ?><span class="tag t-ok" style="margin-left:6px">presentada</span><?php elseif (!$datPer['guardado']): ?><span class="tag t-mut" style="margin-left:6px">sin guardar</span><?php endif ?></h3>
  <?php if ($djCm): ?>
    <p style="margin:0 0 10px;font-size:13.5px;color:var(--mut)">La CM03 de este período ya está presentada: está en el cuadro «DDJJ CM03 presentadas» de arriba.</p>
  <?php else: ?>
  <p class="cuit" style="white-space:normal;margin:0 0 6px">Base imponible <?= $fmtCm($baseCm) ?><?= !$datPer['guardado'] && $baseCm > 0 ? ' (ventas netas del período según Mis Comprobantes)' : '' ?></p>
  <table style="font-size:13.5px">
    <thead><tr><th>Jurisdicción</th><th class="num">Base atribuible</th><th class="num">Impuesto</th><th class="num">Retenciones, percepciones y bancarias</th><th class="num">Saldo a favor anterior</th><th class="num">Saldo</th></tr></thead>
    <tbody>
    <?php foreach ($liq['filas'] as $j): $rpb = $j['retenciones'] + $j['percepciones'] + $j['bancarias']; ?>
      <tr><td><?= h($j['nombre']) ?></td>
        <td class="num"><?= $fmtCm($j['base']) ?><div class="cuit"><?= $coefTxt($j['coeficiente']) ?> × <?= $j['alicuota'] !== null ? number_format((float)$j['alicuota'], 2, ',', '.') . ' %' : '—' ?></div></td>
        <td class="num"><?= $j['impuesto'] !== null ? $fmtCm($j['impuesto']) : '<span class="cuit">sin alícuota</span>' ?></td>
        <td class="num"><?= $rpb > 0 ? '−' . $fmtCm($rpb) : '—' ?><?php if ($rpb > 0): ?><div class="cuit"><?= h(implode(' · ', array_filter([$j['retenciones'] > 0 ? 'ret. ' . $fmtCm($j['retenciones']) : null, $j['percepciones'] > 0 ? 'perc. ' . $fmtCm($j['percepciones']) : null, $j['bancarias'] > 0 ? 'banc. ' . $fmtCm($j['bancarias']) : null]))) ?></div><?php endif ?></td>
        <td class="num"><?= $j['saldo_favor'] > 0 ? '−' . $fmtCm($j['saldo_favor']) : '—' ?></td>
        <td class="num"><?php if ($j['saldo'] > 0.005): ?><b><?= $fmtCm($j['saldo']) ?></b><div class="cuit">a pagar</div><?php elseif ($j['saldo'] < -0.005): ?><b style="color:#1a7e44"><?= $fmtCm(-$j['saldo']) ?></b><div class="cuit">a favor</div><?php else: ?>$ 0,00<?php endif ?></td></tr>
    <?php endforeach ?>
    </tbody>
    <tfoot><tr><td><b>Total</b></td><td class="num"><b><?= $fmtCm($liq['tot']['base']) ?></b></td><td class="num"><b><?= $fmtCm($liq['tot']['impuesto']) ?></b></td><td></td><td></td>
      <td class="num"><b><?= $fmtCm($liq['tot']['pagar']) ?></b><div class="cuit">a pagar</div><?php if ($liq['tot']['favor'] > 0.005): ?><div class="cuit" style="color:#1a7e44">+ <?= $fmtCm($liq['tot']['favor']) ?> a favor</div><?php endif ?></td></tr></tfoot>
  </table>
  <p class="nota">Estimado: base × coeficiente × alícuota, menos retenciones, percepciones, recaudaciones bancarias y saldo a favor de cada jurisdicción. Un saldo a favor no compensa otra jurisdicción. El impuesto real sale de la DDJJ CM03.</p>
  <?php endif ?>
  <?php if ($puede && !$djCm): ?>
  <details class="card"<?= !$datPer['guardado'] ? ' open' : '' ?>>
    <summary style="font-weight:600;color:var(--acc)">Cargar base y deducciones de <?= h($MESCM[(int)$dPerCm->format('n')] . ' ' . $dPerCm->format('Y')) ?></summary>
    <form method="post" style="margin-top:12px">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="accion" value="cm_periodo"><input type="hidden" name="cm_per" value="<?= h($perCm) ?>">
      <label style="font-size:13px">Base imponible del período <input name="cm_base" inputmode="decimal" value="<?= h(number_format($baseCm, 2, ',', '.')) ?>" style="width:170px;padding:6px;text-align:right;margin-left:6px"></label>
      <table style="font-size:13px;margin-top:10px">
        <thead><tr><th>Jurisdicción</th><?php foreach (TM\ConvenioMultilateral::DEDUCCIONES as $lbl): ?><th class="num"><?= h($lbl) ?></th><?php endforeach ?></tr></thead>
        <tbody>
        <?php foreach ($cmV['jurisdicciones'] as $j): $x = $dedCm[$j['jurisdiccion']] ?? []; ?>
          <tr><td><?= h($CMJ[$j['jurisdiccion']] ?? $j['jurisdiccion']) ?></td>
          <?php foreach (array_keys(TM\ConvenioMultilateral::DEDUCCIONES) as $k): $vv = (float)($x[$k] ?? 0); ?>
            <td class="num"><input name="cm_ded[<?= h($j['jurisdiccion']) ?>][<?= $k ?>]" inputmode="decimal" value="<?= $vv > 0 ? h(number_format($vv, 2, ',', '.')) : '' ?>" placeholder="0,00" style="width:110px;padding:5px;text-align:right"></td>
          <?php endforeach ?></tr>
        <?php endforeach ?>
        </tbody>
      </table>
      <p class="nota" style="margin:8px 0">Bancarias: SIRCREB. El saldo a favor anterior se propone con el que quedó en el mes anterior; revisalo contra la CM03.</p>
      <button type="submit">Guardar liquidación de <?= h($MESCM[(int)$dPerCm->format('n')]) ?></button>
    </form>
  </details>
  <?php endif ?>
  <?php endif ?>
<?php endif ?>

<?php if ($puede && !$esCli):
  $cmBase = $cmV ? $cmV['jurisdicciones'] : [];
  $filasForm = array_merge($cmBase, array_fill(0, max(2, 4 - count($cmBase)), ['jurisdiccion' => '', 'coeficiente' => '', 'alicuota' => null])); ?>
<style>#cm ~ details .x, #cmTabla .x { background:none; border:0; color:#98a2b3; cursor:pointer; font-size:15px; padding:0 4px; height:auto } #cmTabla .x:hover { color:var(--red) }</style>
<details class="card" style="margin-top:10px"<?= $cmV ? '' : ' open' ?>>
  <summary style="font-weight:600;color:var(--acc)"><?= $cmV ? 'Editar o cargar coeficientes nuevos' : 'Cargar jurisdicciones' ?></summary>
  <form method="post" id="cmForm" style="margin-top:12px">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="accion" value="cm_guardar">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:10px;font-size:13px">
      <label>Vigente desde<input type="month" name="cm_desde" required value="<?= h($cmV ? substr($cmV['desde'], 0, 4) . '-' . substr($cmV['desde'], 4, 2) : date('Y-m')) ?>" style="width:100%;padding:6px"></label>
      <label>Régimen<select name="cm_regimen" style="width:100%;padding:6px"><?php foreach (TM\ConvenioMultilateral::REGIMENES as $k => $l): ?><option value="<?= $k ?>"<?= ($cmV['regimen'] ?? 'general') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach ?></select></label>
      <label>Jurisdicción sede<select name="cm_sede" style="width:100%;padding:6px"><option value="">—</option><?php foreach ($CMJ as $k => $l): ?><option value="<?= $k ?>"<?= ($cmV['sede'] ?? '') === (string)$k ? ' selected' : '' ?>><?= $k ?> · <?= h($l) ?></option><?php endforeach ?></select></label>
      <label>N.º de inscripción CM<input name="cm_insc" value="<?= h($cmV['nro_inscripcion'] ?? '') ?>" style="width:100%;padding:6px"></label>
    </div>
    <table style="font-size:13.5px;margin-top:12px" id="cmTabla">
      <thead><tr><th>Jurisdicción</th><th class="num">Coeficiente unificado</th><th class="num">Alícuota %</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($filasForm as $fj): ?>
        <tr><td><select name="cm_j[]" style="padding:5px;width:100%"><option value="">— elegir —</option><?php foreach ($CMJ as $k => $l): ?><option value="<?= $k ?>"<?= (string)$fj['jurisdiccion'] === (string)$k ? ' selected' : '' ?>><?= $k ?> · <?= h($l) ?></option><?php endforeach ?></select></td>
          <td class="num"><input name="cm_coef[]" class="cm-coef" inputmode="decimal" placeholder="0,0000" value="<?= $fj['coeficiente'] !== '' ? h(number_format((float)$fj['coeficiente'], 4, ',', '')) : '' ?>" style="width:110px;padding:5px;text-align:right"></td>
          <td class="num"><input name="cm_alic[]" inputmode="decimal" placeholder="3,5" value="<?= $fj['alicuota'] !== null ? h(rtrim(rtrim(number_format((float)$fj['alicuota'], 4, ',', ''), '0'), ',')) : '' ?>" style="width:80px;padding:5px;text-align:right"></td>
          <td><button type="button" class="x" title="Quitar" onclick="const tr=this.closest('tr');tr.querySelectorAll('input').forEach(i=>i.value='');tr.querySelector('select').value='';cmSuma()">×</button></td></tr>
      <?php endforeach ?>
      </tbody>
      <tfoot><tr><td><button type="button" class="btn-sec" style="height:30px;font-size:13px" onclick="cmAgregar()">+ Agregar jurisdicción</button></td><td class="num"><b id="cmSuma"></b></td><td colspan="2"></td></tr></tfoot>
    </table>
    <label style="font-size:13px;display:block;margin-top:8px">Nota<input name="cm_nota" value="<?= h($cmV['nota'] ?? '') ?>" placeholder="Ej.: coeficientes según CM05 2025" style="width:100%;padding:6px"></label>
    <p class="nota" style="margin:8px 0">El coeficiente va como decimal (0,4523) o en porcentaje (45,23%). La alícuota, en porcentaje (3,5). Si cambiás el "vigente desde", queda una configuración nueva y la anterior se guarda en el historial.</p>
    <button type="submit">Guardar Convenio Multilateral</button>
  </form>
  <?php if (count($cmHist) > 1 || ($cmHist && !$cmV)): ?>
    <table style="font-size:13px;margin-top:14px"><thead><tr><th>Vigente desde</th><th>Régimen</th><th class="num">Jurisdicciones</th><th class="num">Suma coef.</th><th></th></tr></thead><tbody>
    <?php foreach ($cmHist as $hh): ?><tr><td><?= h(TM\Obligaciones::etiquetaPeriodo($hh['desde'])) ?></td><td><?= h(TM\ConvenioMultilateral::REGIMENES[$hh['regimen']] ?? $hh['regimen']) ?></td><td class="num"><?= (int)$hh['n'] ?></td><td class="num"><?= $coefTxt($hh['suma']) ?></td>
      <td><form method="post" onsubmit="return confirm('¿Borrar la configuración desde <?= h(TM\Obligaciones::etiquetaPeriodo($hh['desde'])) ?>?')"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="accion" value="cm_borrar"><input type="hidden" name="cm_desde" value="<?= h($hh['desde']) ?>"><button class="x" title="Borrar">×</button></form></td></tr><?php endforeach ?>
    </tbody></table>
  <?php endif ?>
</details>
<script>
function cmNum(v){ v=(v||'').trim().replace(/\s/g,''); if(!v) return 0; const pct=v.endsWith('%'); v=v.replace('%',''); if(v.includes(',')) v=v.replace(/\./g,'').replace(',','.'); let n=parseFloat(v)||0; if(pct||n>1) n/=100; return n; }
function cmSuma(){ const s=[...document.querySelectorAll('#cmTabla .cm-coef')].reduce((a,i)=>a+cmNum(i.value),0); const b=document.getElementById('cmSuma'); b.textContent='Suma: '+s.toLocaleString('es-AR',{minimumFractionDigits:4,maximumFractionDigits:4}); b.style.color=Math.abs(s-1)<=0.0001?'#1a7e44':'#b54708'; }
function cmAgregar(){ const tb=document.querySelector('#cmTabla tbody'); const tr=tb.rows[tb.rows.length-1].cloneNode(true); tr.querySelectorAll('input').forEach(i=>i.value=''); tr.querySelector('select').value=''; tb.appendChild(tr); }
document.getElementById('cmForm').addEventListener('input', e => { if (e.target.classList.contains('cm-coef')) cmSuma(); });
cmSuma();
</script>
<?php endif ?>
<?php endif ?>

<?php $pagCli = TM\Pagos::delCliente($id); $pendCli = TM\Veps::sinPago(365, $id); $etqImpP = fn($cod, $per) => $cod ? TM\Obligaciones::corto($cod) . ($per ? ' ' . TM\Obligaciones::etiquetaPeriodo($per) : '') : '';
      $avP = TM\Arba::ultimoAviso($id); ?>
<h2 id="pagos">Pagos
  <?php if ($u = TM\Veps::ultimaImportacion()): ?> <span class="stamp">ARCA: consulta de VEPs del <?= h(date('d/m/Y', strtotime($u))) ?></span><?php endif ?>
  <?php if ($avP): ?> <span class="stamp">ARBA: aviso de deudas al <?= h(date('d/m/Y', strtotime($avP['fecha']))) ?></span><?php endif ?>
</h2>
<div style="overflow-x:auto">
<table style="font-size:13.5px">
  <thead><tr><th>Organismo</th><th>Impuesto</th><th>Fecha de pago</th><th>Comprobante</th><th class="num">Importe</th><th>Medio</th><?php if (!$esCli): ?><th>Cruce con lo emitido</th><?php endif ?></tr></thead>
  <tbody>
  <?php foreach ($pagCli as $pg): ?>
    <tr><td><span class="tag <?= $pg['organismo'] === 'ARBA' ? 't-amb' : 't-blue' ?>"><?= h($pg['organismo']) ?></span></td>
      <td><?= h($etqImpP($pg['codigo'], $pg['periodo'])) ?: '<span style="color:var(--mut)">' . h($pg['descripcion'] ?? '') . '</span>' ?></td>
      <td><?php if ($pg['fecha']): ?><?= h(date('d/m/Y H:i', strtotime($pg['fecha']))) ?>
        <?php else: ?><span style="color:var(--mut)" title="ARBA no informa la fecha del pago en el aviso de deudas">Imputado al <?= h(date('d/m/Y', strtotime($pg['fecha_estado']))) ?></span><?php endif ?></td>
      <td><?= h($pg['comprobante']) ?><?= $pg['estado'] && $pg['estado'] !== 'parcial' ? ' <span class="tag t-mut">' . h($pg['estado']) . '</span>' : '' ?></td>
      <td class="num"><?php if (($pg['tipo'] ?? '') === 'cubierto'): ?><span style="color:var(--mut)" title="Cancelado con retenciones, percepciones y saldo a favor por <?= h($fmt($pg['cubierto'])) ?>">Sin pago</span>
        <?php else: ?><?= $fmt($pg['importe']) ?><?php if (($pg['tipo'] ?? '') === 'creditos'): ?><div style="font-size:11px;color:var(--mut)">incluye retenciones y percepciones</div><?php endif ?><?php endif ?>
        <?php if ($pg['saldo']): ?><div><span class="tag t-red">Debe <?= $fmt($pg['saldo']) ?></span></div><?php endif ?></td>
      <td><?= h($pg['medio'] ?? ($pg['organismo'] === 'ARBA' ? 'Cta. cte. ARBA' : '—')) ?></td>
      <?php if (!$esCli): ?><td><?= ['coincide' => '<span class="tag t-ok">Coincide</span>', 'difiere' => '<span class="tag t-amb">Importe distinto</span> <small style="color:var(--mut)">emitido ' . $fmt($pg['emitido']['importe'] ?? null) . '</small>',
          'otro_vep' => '<span class="tag t-amb">Otro VEP</span> <small style="color:var(--mut)">emitido ' . h($pg['emitido']['nro_vep'] ?? '') . '</small>', 'sin_vep' => '<span class="tag t-mut">' . ($pg['organismo'] === 'ARBA' ? 'Sin boleta en la carpeta' : 'Sin VEP en la carpeta') . '</span>',
          'impago' => '<span class="tag t-red">Boleta impaga</span>' . (!empty($pg['emitido']['importe']) ? ' <small style="color:var(--mut)">emitida ' . $fmt($pg['emitido']['importe']) . '</small>' : ''),
          'sin_pago' => '<span class="tag t-mut">Cubierto con retenciones y saldo a favor</span>'][$pg['cruce']] ?></td><?php endif ?></tr>
  <?php endforeach ?>
  <?php if (!$pagCli): ?><tr><td colspan="7" style="color:var(--mut)">Sin pagos registrados en el último año.<?php if (!$esCli): ?> Importá la consulta de VEPs de ARCA y el aviso de deudas de ARBA desde <a href="importar.php">Importar archivos</a>, o dejalos en la carpeta de Drive del cliente.<?php endif ?></td></tr><?php endif ?>
  </tbody>
</table>
</div>
<?php if ($pendCli): ?>
<h3 style="margin:16px 0 6px;font-size:15px">VEP y boletas emitidos sin pago registrado</h3>
<div style="overflow-x:auto">
<table style="font-size:13.5px">
  <thead><tr><th>Emitido</th><th>Impuesto</th><th>VEP / boleta</th><th class="num">Importe</th><th>Situación</th></tr></thead>
  <tbody>
  <?php foreach ($pendCli as $e): ?>
    <tr><td><?= $e['fecha'] ? h(date('d/m/Y', strtotime($e['fecha']))) : '—' ?></td><td><?= h($etqImpP($e['codigo'], $e['periodo'])) ?></td><td><?= h($e['nro_vep'] ?? '—') ?></td>
      <td class="num"><?= $fmt($e['importe']) ?></td>
      <td><?php if (($e['verif'] ?? null) === 'impago'): ?><span class="tag t-red">Impago según ARBA al <?= h(date('d/m/Y', strtotime($e['verif_fecha']))) ?></span>
        <?php elseif (in_array($e['codigo'], ['IIBB_ARBA', 'ARBA_ANUAL'], true)): ?><span class="tag t-mut">Sin aviso de deudas de ARBA posterior</span>
        <?php else: ?><span class="tag t-mut">No figura pagado en la consulta de VEPs</span><?php endif ?></td></tr>
  <?php endforeach ?>
  </tbody>
</table>
</div>
<?php endif ?>
<p style="color:var(--mut);font-size:13px">Pagos del último año de todos los organismos. ARCA: VEP pagados según la consulta de VEPs. ARBA: lo imputado a cada período de Ingresos Brutos según el estado de cuenta del último aviso de deudas, menos las retenciones, percepciones y saldo a favor de la DDJJ (ARBA no informa la fecha del pago). Si la DDJJ no está cargada, el importe incluye las retenciones y percepciones.</p>

<?php if (!$esCli && $puede): TM\Drive::asegurarTablas(); $cc = Db::one('SELECT drive_comprobantes FROM clientes WHERE id=?', [$id])['drive_comprobantes'] ?? null; ?>
<h2 id="configuracion">Configuración</h2>
<div class="card" id="comprobantes" style="margin:10px 0 18px">
  <b>Carpeta de comprobantes de liquidación</b>
  <?php $subEsp = array_keys(array_filter(TM\Liquidaciones::SUBCARPETAS, fn($cods) => array_intersect($cods, array_keys($impCli)))); ?>
  <p class="nota" style="margin:4px 0 8px">La carpeta de Drive de este cliente donde guardás las DDJJ y los VEP (<code>IVA / 2026 / f2051-<?= h($c['cuit']) ?>-DDJJ-1126.pdf</code>, <code>ARBA IIBB / 2026 / IIBB-<?= h($c['cuit']) ?>-VEP-1126.pdf</code>). Compartila con la cuenta del dashboard como Lector. Se leen este año y el anterior; para leerla usá <b>Sincronizar</b> arriba.<br>
    Según sus impuestos, entra en las subcarpetas: <?= $subEsp ? implode(' ', array_map(fn($x) => '<code>' . h($x) . '</code>', $subEsp)) : '<i>ninguna (cargale los impuestos en Impuestos y vencimientos)</i>' ?>. Las demás no las revisa.</p>
  <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>">
    <input name="carpeta_comp" value="<?= $cc ? h('https://drive.google.com/drive/folders/' . $cc) : '' ?>" placeholder="https://drive.google.com/drive/folders/…" style="flex:1;min-width:280px;padding:7px">
    <button name="accion" value="carpeta_comp" class="btn-sec">Guardar</button>
    <?php if ($cc): ?><a class="btn btn-sec" target="_blank" rel="noopener" href="<?= h('https://drive.google.com/drive/folders/' . $cc) ?>">Abrir en Drive</a><?php endif ?>
  </form>
</div>
<?php $sueModo = TM\Sueldos::modo($id); $sueHoy = TM\Sueldos::delMes((int)date('Y'), (int)date('n'), $id); ?>
<div class="card" id="sueldos" style="margin:10px 0 18px">
  <b>Liquidación de sueldos</b>
  <p class="nota" style="margin:4px 0 8px">Aparece en el panel de control como tarea del estudio. Mensual: novedades el 28 y recibos del 30 al 2 del mes siguiente (en febrero, desde el último día). Quincenal: además, novedades de la 1ª quincena el 14 y recibos el 15. Si cae sábado o domingo, las novedades pasan al viernes anterior y los recibos al lunes siguiente, salvo a fin de mes: nunca se pasan al mes siguiente. Por defecto es mensual para los clientes con F.931.</p>
  <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>">
    <select name="sueldos_modo" style="padding:7px;border:1px solid #c9d2dc;border-radius:8px">
      <?php foreach (TM\Sueldos::MODOS as $k => $lbl): ?><option value="<?= $k ?>"<?= $sueModo === $k ? ' selected' : '' ?>><?= h($lbl) ?></option><?php endforeach ?>
    </select>
    <button name="accion" value="sueldos_modo" class="btn-sec">Guardar</button>
  </form>
  <?php if ($sueHoy): ?><div class="nota" style="margin-top:8px">Este mes: <?= implode(' · ', array_map(fn($t) => h(TM\Sueldos::corto($t['codigo']) . ' ' . date('d/m', strtotime($t['fecha'])) . ': ' . ($t['presentacion'] ? mb_strtolower(TM\Sueldos::hecho($t['codigo'])) : ($t['estado'] === 'vencida' ? 'atrasado' : 'pendiente'))), $sueHoy)) ?></div><?php endif ?>
</div>
<?php TM\EnvioEvolucion::asegurarTablas(); $evoSi = !empty(Db::one('SELECT envio_evolucion FROM clientes WHERE id=?', [$id])['envio_evolucion']); $evoUlt = TM\EnvioEvolucion::ultimo($id); $evoMails = TM\Acceso::emailsReporte($id); ?>
<div class="card" id="evolucion" style="margin:10px 0 18px">
  <b>Evolución de facturación por mail</b>
  <p class="nota" style="margin:4px 0 8px">Los lunes a la mañana le llega un mail con ventas y compras de la semana anterior, el acumulado del mes y un gráfico con las semanas del mes (responsables inscriptos: también la diferencia de IVA). La semana no se mezcla con el mes siguiente: la última del mes muestra todas sus semanas y el envío siguiente arranca de 0. No hay resumen mensual (lo cubre el reporte del estudio). Sale de Mis Comprobantes: espera a que se importe después del domingo (si el lunes no está, prueba hasta el miércoles) y si no hay comprobantes, no se manda.<br>
    Se envía a: <?= $evoMails ? h(implode(', ', $evoMails)) : '<i>el cliente no tiene email cargado</i>' ?>
    <?php if ($evoUlt): ?> · Último envío: <?= h(date('d/m/Y', strtotime($evoUlt['enviado']))) ?> (semana del <?= h(date('d/m', strtotime($evoUlt['periodo']))) ?>)<?php endif ?></p>
  <?php try { $waS = TM\Compartir::semanal($c, new DateTimeImmutable('today')); } catch (Throwable $e) { $waS = null; } if ($waS) echo TM\Compartir::CSS; ?>
  <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>">
    <label><input type="checkbox" name="envio_evolucion" value="1" <?= $evoSi ? 'checked' : '' ?>> Enviarle la evolución de facturación</label>
    <button name="accion" value="evolucion_guardar" class="btn-sec">Guardar</button>
    <button name="accion" value="evolucion_prueba" class="btn-sec" style="display:inline-flex;align-items:center;gap:6px" title="Te manda a vos el mail que recibiría el próximo lunes"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>Enviar prueba</button>
    <?php if ($waS): ?>
    <details class="wa-menu">
      <summary class="btn btn-sec" title="Mensaje de WhatsApp con el link a lo mismo que el mail de la última semana"><?= TM\Compartir::ICONO ?>Enviar prueba</summary>
      <div class="wa-op" style="left:0;right:auto">
        <a href="<?= h(TM\Compartir::urlApp($waS['mensaje'])) ?>"><b>WhatsApp de la PC (app)</b><span>Un mensaje corto con el link a lo mismo que el mail de la última semana (vence el <?= date('d/m', $waS['vence']) ?>).</span></a>
        <a href="<?= h(TM\Compartir::urlWeb($waS['mensaje'])) ?>" target="whatsapp"><b>WhatsApp Web</b><span>Lo mismo, en la pestaña de WhatsApp Web.</span></a>
      </div>
    </details>
    <?php endif ?>
  </form>
</div>
<?php endif ?>

<?php if (!$esCli): ?>
<h2>Últimas sincronizaciones</h2>
<table><tbody>
<?php foreach ($log as $l): ?>
  <tr><td><?= h(date('d/m H:i', strtotime($l['creado']))) ?></td><td><?= h($l['proceso']) ?></td>
    <td><?= $l['ok'] ? '<span class="tag t-ok">OK</span>' : '<span class="tag t-red">Error</span>' ?></td><td><?= h($l['detalle']) ?></td></tr>
<?php endforeach ?>
</tbody></table>
<?php endif ?>
<?php layout_bottom();
