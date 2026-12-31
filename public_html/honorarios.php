<?php
declare(strict_types=1);
/** Honorarios y cuenta corriente de los clientes. Sólo administradores. */
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Honorarios as H;

$user = Auth::require();
if (($user['rol'] ?? '') !== 'admin') { header('Location: index.php'); exit; }
H::asegurarTablas();

$mes = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['m'] ?? $_POST['m'] ?? '')) ? (string)($_GET['m'] ?? $_POST['m']) : date('Y-m');
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$fmt = fn($v) => '$ ' . number_format((float)$v, 2, ',', '.');
// "150.000,50" / "150000,5" / "150000.50" / "$ 150.000" → número
$num = function ($v): float {
    $t = preg_replace('/[^\d.,-]/', '', (string)$v);
    if (str_contains($t, ',')) return (float)str_replace(',', '.', str_replace('.', '', $t));
    if (preg_match('/^\d+\.\d{1,2}$/', $t)) return (float)$t;
    return (float)str_replace('.', '', $t);
};
$volver = fn() => 'honorarios.php?' . http_build_query(array_filter(['m' => $mes, 'id' => $id ?: null]));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    $acc = (string)($_POST['accion'] ?? '');
    // Mail de honorarios: configuración y envío a todos (no son de un cliente)
    if ($acc === 'hon_config' || $acc === 'mail_todos') {
        try {
            if ($acc === 'hon_config') { H::guardarConfig($_POST); $_SESSION['flash_msg'] = 'Vencimiento y datos bancarios guardados.'; }
            else {
                @set_time_limit(300);
                $ok = []; $mal = [];
                foreach (H::resumenMes($mes) as $f) {
                    if (in_array($f['estado'], ['sin_fee', 'incluido'], true) || $f['pago_mes'] || H::ultimoEnvio((int)$f['id'], $mes)) continue;
                    if (H::aCobrar((int)$f['id'], $mes)['total'] <= 0.004) continue;
                    try { H::enviarMail((int)$f['id'], $mes, (string)$user['nombre']); $ok[] = $f['razon_social']; }
                    catch (Throwable $e) { $mal[] = $f['razon_social'] . ': ' . $e->getMessage(); }
                }
                $_SESSION['flash_msg'] = $ok ? count($ok) . ' mail' . (count($ok) > 1 ? 's' : '') . ' de honorarios enviados.' : 'No había mails para enviar (ya enviados, pagados o sin nada a pagar).';
                if ($mal) $_SESSION['flash_err'] = 'No se enviaron: ' . implode(' · ', $mal);
            }
        } catch (Throwable $e) { $_SESSION['flash_err'] = $e->getMessage(); }
        header('Location: honorarios.php?m=' . $mes); exit;
    }
    $cid = (int)($_POST['cliente_id'] ?? 0);
    $c = Db::one('SELECT razon_social FROM clientes WHERE id=?', [$cid]);
    try {
        if (!$c) throw new RuntimeException('Cliente inexistente.');
        $u = (string)$user['nombre'];
        if ($acc === 'fee') {
            $v = trim((string)($_POST['importe'] ?? ''));
            if ($v === '') throw new RuntimeException('Poné el importe del fee.');
            $desde = (string)($_POST['desde'] ?? $mes);
            H::guardarFee($cid, $desde, $num($v), $u, (string)($_POST['nota'] ?? ''));
            H::generar($cid);
            $_SESSION['flash_msg'] = "{$c['razon_social']}: fee de " . $fmt($num($v)) . ' desde ' . H::mesTexto($desde) . '.';
        } elseif ($acc === 'quitar_fee') {
            H::quitarFee($cid, (int)($_POST['fee_id'] ?? 0));
            $_SESSION['flash_msg'] = 'Fee quitado.';
        } elseif ($acc === 'mov') {
            $tipo = (string)($_POST['tipo'] ?? 'pago');
            H::registrar($cid, $tipo, (string)($_POST['fecha'] ?? date('Y-m-d')), $num($_POST['importe'] ?? 0), (string)($_POST['concepto'] ?? ''),
                $tipo === 'pago' ? (string)($_POST['medio'] ?? 'transferencia') : null, $u);
            $_SESSION['flash_msg'] = "{$c['razon_social']}: " . mb_strtolower(H::TIPOS[$tipo]) . ' de ' . $fmt($num($_POST['importe'] ?? 0)) . ' registrado.';
        } elseif ($acc === 'pago_mes') {
            if (!empty($_POST['pagado'])) { $imp = H::marcarPagoMes($cid, $mes, $u); $_SESSION['flash_msg'] = "{$c['razon_social']}: honorario de " . H::mesTexto($mes) . ' pagado (' . $fmt($imp) . ', ' . date('d/m/Y') . ').'; }
            else { H::desmarcarPagoMes($cid, $mes); $_SESSION['flash_msg'] = "{$c['razon_social']}: se quitó el pago del honorario de " . H::mesTexto($mes) . '.'; }
        } elseif ($acc === 'incluir') {
            $en = (int)($_POST['incluido_en'] ?? 0);
            $cEn = Db::one('SELECT razon_social FROM clientes WHERE id=?', [$en]);
            if (!$cEn) throw new RuntimeException('Elegí en qué cliente está incluido.');
            H::incluir($cid, $en, $u);
            $_SESSION['flash_msg'] = "{$c['razon_social']} queda incluido en el fee de {$cEn['razon_social']}.";
        } elseif ($acc === 'quitar_inclusion') {
            H::quitarInclusion($cid);
            $_SESSION['flash_msg'] = "{$c['razon_social']} ya no está incluido en otro fee.";
        } elseif ($acc === 'mail' || $acc === 'mail_prueba') {
            $yo = $acc === 'mail_prueba' ? (string)(Db::one('SELECT email FROM usuarios WHERE id=?', [(int)$user['uid']])['email'] ?? '') : null;
            if ($acc === 'mail_prueba' && $yo === '') throw new RuntimeException('Tu usuario no tiene email.');
            $r = H::enviarMail($cid, $mes, $u, $yo);
            $_SESSION['flash_msg'] = ($yo ? 'Prueba enviada a ' : "{$c['razon_social']}: honorarios de " . H::mesTexto($mes) . ' enviados a ') . $r['para'] . ' (' . $fmt($r['total']) . ').';
        } elseif ($acc === 'borrar') {
            H::borrar($cid, (int)($_POST['mov_id'] ?? 0));
            $_SESSION['flash_msg'] = 'Movimiento borrado.';
        }
    } catch (Throwable $e) { $_SESSION['flash_err'] = $e->getMessage(); }
    header('Location: ' . (($_POST['volver'] ?? '') === 'lista' ? 'honorarios.php?m=' . $mes : $volver()));
    exit;
}

$msg = $_SESSION['flash_msg'] ?? ''; $err = $_SESSION['flash_err'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_err']);
$csrf = h($_SESSION['csrf']);
$d1 = new DateTimeImmutable($mes . '-01');
$mesL = ucfirst(H::mesTexto($mes));

layout_top('Honorarios', $user); ?>
<style>
  .kpis-h { display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:12px; margin:0 0 16px }
  .kpis-h div { background:#fff; border:1px solid var(--line); border-radius:var(--r); padding:14px 16px }
  .kpis-h span { display:block; font-size:12.5px; color:var(--mut) } .kpis-h b { font-size:22px; font-variant-numeric:tabular-nums }
  .hon td { vertical-align:middle } .hon .num { white-space:nowrap }
  .fee-in { width:120px; padding:5px; text-align:right }
  .pago-rapido { display:flex; gap:4px; align-items:center }
  .pago-rapido input { width:105px; padding:5px; text-align:right }
  .hon .fee-in { width:105px }
  .chk-pago label { display:inline-flex; gap:6px; align-items:center; cursor:pointer } .chk-pago input { width:17px; height:17px }
  .hon td:first-child { min-width:170px }
  .cc td { vertical-align:top } .cc .neg { color:#1a7e44 } .cc tr.auto td { background:#fafbfc }
  .cc td:nth-child(2) { white-space:normal; min-width:0; width:100% } .cc .cuit { white-space:normal }
  .cc td.num, .cc td:first-child { white-space:nowrap } .cc td:last-child { width:24px; padding-left:0; padding-right:6px }
  .hon-grid > div { min-width:0 }
  .scroll table.cc { min-width:0 }   /* la cuenta corriente se acomoda al ancho, sin scroll */
  .form-mov { display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:10px; align-items:end }
  .form-mov label { font-size:13px; color:var(--mut) } .form-mov input, .form-mov select { width:100%; padding:7px }
  .x { background:none; border:0; color:#98a2b3; cursor:pointer; font-size:15px; padding:0 4px; height:auto }
  .x:hover { color:var(--red) }
  .link-btn { background:none; border:0; padding:0; color:var(--acc); font-size:12.5px; cursor:pointer; text-decoration:underline; height:auto; min-height:0; white-space:normal; text-align:right }
</style>
<?php if ($msg): ?><div class="aviso ok"><?= h($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="aviso error"><?= h($err) ?></div><?php endif ?>

<?php if (!$id):
  // ================= Resumen del mes =================
  $filas = H::resumenMes($mes);
  $conFee = array_filter($filas, fn($f) => !in_array($f['estado'], ['sin_fee', 'incluido'], true));
  $aCobrar = array_sum(array_map(fn($f) => $f['honorario'] + $f['extra'], $conFee));
  $cobrado = array_sum(array_column($filas, 'pagado'));
  $deuda = array_sum(array_map(fn($f) => max(0, $f['saldo']), $filas));
  $atrasados = count(array_filter($filas, fn($f) => $f['estado'] === 'atrasado'));
  $filtro = (string)($_GET['f'] ?? '');
  if ($filtro) $filas = array_filter($filas, fn($f) => $filtro === 'deben' ? in_array($f['estado'], ['debe_mes', 'atrasado'], true) : $f['estado'] === $filtro);
?>
<div class="cab">
  <div><h1>Honorarios · <?= h($mesL) ?></h1>
    <p class="sub">Fee mensual y cuenta corriente de cada cliente. Sólo lo ven los administradores.</p></div>
  <span><a class="btn btn-sec" href="?m=<?= $d1->modify('-1 month')->format('Y-m') ?>">‹ <?= h(ucfirst(H::mesTexto($d1->modify('-1 month')->format('Y-m')))) ?></a>
    <?php if ($mes !== date('Y-m')): ?><a class="btn btn-sec" href="?m=<?= date('Y-m') ?>">Este mes</a><?php endif ?>
    <a class="btn btn-sec" href="?m=<?= $d1->modify('+1 month')->format('Y-m') ?>"><?= h(ucfirst(H::mesTexto($d1->modify('+1 month')->format('Y-m')))) ?> ›</a></span>
</div>
<div class="kpis-h">
  <div><span>A cobrar en <?= h(H::mesTexto($mes)) ?></span><b><?= $fmt($aCobrar) ?></b></div>
  <div><span>Cobrado en el mes</span><b style="color:#1a7e44"><?= $fmt($cobrado) ?></b></div>
  <div><span>Deuda total de clientes</span><b style="color:<?= $deuda > 0 ? 'var(--red)' : 'inherit' ?>"><?= $fmt($deuda) ?></b></div>
  <div><span>Clientes atrasados</span><b><?= $atrasados ?></b> <span style="display:inline">de <?= count($conFee) ?> con fee</span></div>
</div>
<?php $cfgH = H::config(); $sinBanco = $cfgH['cbu'] === '' && $cfgH['alias'] === ''; ?>
<details class="card" style="margin:0 0 14px"<?= $sinBanco ? ' open' : '' ?>>
  <summary style="cursor:pointer;font-weight:700">Mail de honorarios · vencimiento y datos bancarios<?php if (!$sinBanco): ?> <span class="cuit" style="display:inline;font-weight:400">· vence el día <?= (int)$cfgH['dia_vto'] ?> · <?= h($cfgH['alias'] ?: $cfgH['cbu']) ?></span><?php endif ?></summary>
  <form method="post" class="form-mov" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="accion" value="hon_config">
    <label>Vence el día<input name="dia_vto" type="number" min="1" max="28" value="<?= (int)$cfgH['dia_vto'] ?>"></label>
    <label>Titular de la cuenta<input name="titular" value="<?= h($cfgH['titular']) ?>"></label>
    <label>CUIT<input name="cuit" value="<?= h($cfgH['cuit']) ?>"></label>
    <label>Banco<input name="banco" value="<?= h($cfgH['banco']) ?>"></label>
    <label>CBU / CVU<input name="cbu" inputmode="numeric" value="<?= h($cfgH['cbu']) ?>"></label>
    <label>Alias<input name="alias" value="<?= h($cfgH['alias']) ?>"></label>
    <label style="grid-column:1/-1">Texto adicional (opcional)<input name="nota" value="<?= h($cfgH['nota']) ?>" placeholder="Ej.: Enviá el comprobante de la transferencia por WhatsApp."></label>
    <button type="submit" style="grid-column:1/-1">Guardar</button>
  </form>
  <p class="nota" style="margin:8px 0 0">El mail lleva el honorario del mes, los cargos extra, lo de los clientes incluidos en su fee y el saldo anterior (deuda o a favor), con el total, el vencimiento (este día del mes) y estos datos para transferir. Va a los mails de reportes del cliente.</p>
</details>
<?php if ($mes <= date('Y-m', strtotime('+1 month'))): ?>
<form method="post" style="margin:0 0 12px" onsubmit="return confirm('¿Mandar el mail de honorarios de <?= h(H::mesTexto($mes)) ?> a todos los que tienen algo a pagar y todavía no lo recibieron ni pagaron el mes?')">
  <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="accion" value="mail_todos">
  <button class="btn"<?= $sinBanco ? ' disabled title="Cargá primero los datos bancarios"' : '' ?>><?= icono('mail', 16) ?>Enviar mails de honorarios de <?= h(H::mesTexto($mes)) ?></button>
  <span class="cuit" style="display:inline;margin-left:8px">Solo a los que todavía no lo recibieron este mes y no tienen el fee pagado.</span>
</form>
<?php endif ?>
<p style="margin:0 0 10px;font-size:13.5px">Ver:
  <?php foreach (['' => 'Todos', 'deben' => 'Los que deben', 'atrasado' => 'Atrasados', 'al_dia' => 'Al día', 'sin_fee' => 'Sin fee', 'incluido' => 'Incluidos en otro fee'] as $k => $l): ?>
    <a href="?m=<?= h($mes) ?><?= $k ? '&amp;f=' . $k : '' ?>" style="margin-right:10px;<?= $filtro === $k ? 'font-weight:700' : '' ?>"><?= $l ?></a>
  <?php endforeach ?></p>
<div class="tabla"><div class="scroll">
<table class="hon">
  <thead><tr><th>Cliente</th><th class="num">Honorario del mes</th><th>Fee pagado</th><th class="num">Extras</th><th class="num">Cobrado</th><th class="num">Saldo</th><th>Mail</th></tr></thead>
  <tbody>
  <?php foreach ($filas as $f): [$etq, $cls] = H::ESTADOS[$f['estado']]; ?>
    <tr>
      <td><a class="fila-link" href="?m=<?= h($mes) ?>&amp;id=<?= (int)$f['id'] ?>"><?= h($f['razon_social']) ?></a><div class="cuit"><?= h(fmt_cuit($f['cuit'])) ?></div>
        <?php if ($f['incluye']): ?><div class="cuit" style="white-space:normal;color:#1f5596">Incluye: <?= h(implode(', ', array_column($f['incluye'], 'razon_social'))) ?></div><?php endif ?></td>
      <td class="num"><?php if ($f['estado'] === 'incluido'): ?>
          <span style="color:#1f5596;font-size:13px">En el fee de <a href="?m=<?= h($mes) ?>&amp;id=<?= (int)$f['incluido_en']['id'] ?>"><?= h($f['incluido_en']['razon_social']) ?></a></span>
        <?php elseif ($f['fee'] !== null || $f['honorario'] > 0): ?><?= $f['honorario'] > 0 ? $fmt($f['honorario']) : '—' ?>
          <?php if ($f['fee'] !== null && abs($f['fee'] - $f['honorario']) > 0.5): ?><div class="cuit">fee <?= $fmt($f['fee']) ?></div><?php endif ?>
        <?php else: ?><form method="post" style="display:flex;gap:4px;justify-content:flex-end"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="volver" value="lista">
          <input type="hidden" name="accion" value="fee"><input type="hidden" name="cliente_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="desde" value="<?= h($mes) ?>">
          <input name="importe" class="fee-in" inputmode="decimal" placeholder="Definir fee"><button class="btn-sec" title="Guardar fee desde <?= h(H::mesTexto($mes)) ?>">✓</button></form>
          <?php foreach (H::sugerencias((int)$f['id']) as $sg): if (H::incluidoEn((int)$sg['id'])) continue; ?>
            <form method="post" style="margin-top:4px"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="volver" value="lista">
              <input type="hidden" name="accion" value="incluir"><input type="hidden" name="cliente_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="incluido_en" value="<?= (int)$sg['id'] ?>">
              <button class="link-btn" title="Su honorario está dentro del fee de <?= h($sg['razon_social']) ?>">o incluir en el fee de <?= h($sg['razon_social']) ?></button></form>
          <?php endforeach ?><?php endif ?></td>
      <td><?php if ($f['honorario'] > 0 && $mes <= date('Y-m')): ?>
        <form method="post" class="chk-pago"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="volver" value="lista">
          <input type="hidden" name="accion" value="pago_mes"><input type="hidden" name="cliente_id" value="<?= (int)$f['id'] ?>">
          <label title="<?= $f['pago_mes'] ? 'Destildá para quitar el pago' : 'Tildá para registrar el pago del honorario con la fecha de hoy' ?>"><input type="checkbox" name="pagado" value="1"<?= $f['pago_mes'] ? ' checked' : '' ?>
            onchange="if(!this.checked && !confirm('¿Quitar el pago del honorario de <?= h(addslashes($f['razon_social'])) ?>?')){this.checked=true;return} this.form.submit()">
          <?php if ($f['pago_mes']): ?><span class="cuit"><?= h(date('d/m/Y', strtotime($f['pago_mes']['fecha']))) ?></span><?php endif ?></label></form>
      <?php endif ?></td>
      <td class="num"><?= $f['extra'] > 0 ? $fmt($f['extra']) : '—' ?><?php if (!empty($f['extras_det'])): ?><div class="cuit" style="white-space:normal"><?= h(implode(', ', $f['extras_det'])) ?></div><?php endif ?></td>
      <td class="num"><?= $f['pagado'] > 0 ? $fmt($f['pagado']) : '—' ?><?php if ($f['ultimo_pago']): ?><div class="cuit">último: <?= h(date('d/m/Y', strtotime($f['ultimo_pago']['fecha']))) ?></div><?php endif ?></td>
      <td class="num"><?php if ($f['estado'] === 'incluido'): ?><span class="tag <?= $cls ?>">Incluido</span><?php elseif ($f['estado'] === 'sin_fee'): ?><span class="tag <?= $cls ?>"><?= $etq ?></span><?php else: ?><b style="color:<?= $f['saldo'] > 0.5 ? 'var(--red)' : ($f['saldo'] < -0.5 ? '#1a7e44' : 'inherit') ?>"><?= $f['saldo'] < -0.5 ? '−' . $fmt(-$f['saldo']) : $fmt(max(0, $f['saldo'])) ?></b>
        <div style="margin-top:3px"><span class="tag <?= $cls ?>"><?= $etq ?></span><?php if ($f['meses'] >= 1.5): ?> <span class="cuit"><?= number_format($f['meses'], 1, ',', '') ?> meses</span><?php endif ?></div><?php endif ?></td>
      <td><?php if (!in_array($f['estado'], ['sin_fee', 'incluido'], true)): $envH = H::ultimoEnvio((int)$f['id'], $mes); ?>
        <form method="post"<?= $envH ? ' onsubmit="return confirm(\'Ya se envió el ' . date('d/m', strtotime($envH['enviado'])) . '. ¿Reenviar?\')"' : '' ?>><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="volver" value="lista">
          <input type="hidden" name="accion" value="mail"><input type="hidden" name="cliente_id" value="<?= (int)$f['id'] ?>">
          <button class="<?= $envH ? 'link-btn' : 'btn-sec' ?>" style="white-space:nowrap"<?= $sinBanco ? ' disabled' : '' ?>><?= $envH ? 'Reenviar' : 'Enviar' ?></button>
          <?php if ($envH): ?><div class="cuit">enviado <?= h(date('d/m', strtotime($envH['enviado']))) ?></div><?php endif ?></form>
      <?php endif ?></td>
    </tr>
  <?php endforeach ?>
  <?php if (!$filas): ?><tr><td colspan="7" style="text-align:center;color:var(--mut);padding:24px">No hay clientes para mostrar.</td></tr><?php endif ?>
  </tbody>
</table>
</div></div>
<p class="nota">El honorario de cada mes se genera solo con el fee vigente. El saldo es la deuda acumulada al cierre del mes: lo positivo es lo que el cliente debe; con el signo «−», saldo a favor. El tilde «Fee pagado» registra el pago del honorario del mes con la fecha del tilde. Para pagos parciales, de otra fecha o medio, extras o bonificaciones, entrá al cliente.</p>

<?php else:
  // ================= Cuenta corriente de un cliente =================
  $c = Db::one('SELECT id, cuit, razon_social, email FROM clientes WHERE id=?', [$id]);
  if (!$c) { echo '<div class="aviso error">Cliente inexistente.</div>'; layout_bottom(); exit; }
  H::generar($id);
  $cuenta = H::cuenta($id);
  $saldo = H::saldo($id);
  $fees = H::historialFees($id);
  $feeAct = H::fee($id, date('Y-m'));
?>
<p style="margin:0 0 6px"><a href="honorarios.php?m=<?= h($mes) ?>">‹ Volver a honorarios</a></p>
<div class="cab"><div><h1><?= h($c['razon_social']) ?></h1>
  <p class="sub">CUIT <?= h(fmt_cuit($c['cuit'])) ?><?= copiar_cuit($c['cuit']) ?> · <a href="cliente.php?id=<?= $id ?>">Ver ficha</a></p></div></div>
<div class="kpis-h">
  <div><span>Fee vigente</span><b><?= $feeAct !== null ? $fmt($feeAct) : '—' ?></b></div>
  <div><span>Saldo de la cuenta</span><b style="color:<?= $saldo > 0.5 ? 'var(--red)' : '#1a7e44' ?>"><?= $saldo > 0.5 ? $fmt($saldo) : ($saldo < -0.5 ? 'A favor ' . $fmt(-$saldo) : 'Al día') ?></b></div>
  <?php $ultP = null; foreach (array_reverse($cuenta) as $m) if ($m['tipo'] === 'pago') { $ultP = $m; break; } ?>
  <div><span>Último pago</span><b><?= $ultP ? $fmt($ultP['importe']) : '—' ?></b><?php if ($ultP): ?> <span style="display:inline"><?= h(date('d/m/Y', strtotime($ultP['fecha']))) ?></span><?php endif ?></div>
</div>

<div style="display:grid;grid-template-columns:minmax(0,2fr) minmax(280px,1fr);gap:16px;align-items:start" class="hon-grid">
<div>
  <h2 style="margin-top:0">Cuenta corriente</h2>
  <div class="tabla"><div class="scroll">
  <table class="cc">
    <thead><tr><th>Fecha</th><th>Concepto</th><th class="num">Importe</th><th class="num">Saldo</th><th></th></tr></thead>
    <tbody>
    <?php foreach (array_reverse($cuenta) as $m): $neg = H::signo($m['tipo']) < 0; ?>
      <tr class="<?= $m['clave'] ? 'auto' : '' ?>">
        <td style="white-space:nowrap"><?= h(date('d/m/Y', strtotime($m['fecha']))) ?></td>
        <td><?= h($m['concepto']) ?><div class="cuit"><?= h(H::TIPOS[$m['tipo']] ?? $m['tipo']) ?><?= $m['medio'] ? ' · ' . h(H::MEDIOS[$m['medio']] ?? $m['medio']) : '' ?><?= $m['clave'] ? ' · automático' : ($m['usuario'] ? ' · ' . h($m['usuario']) : '') ?></div></td>
        <td class="num<?= $neg ? ' neg' : '' ?>"><?= $neg ? '−' : '' ?><?= $fmt($m['importe']) ?></td>
        <td class="num"><b><?= $m['saldo'] < -0.5 ? '−' . $fmt(-$m['saldo']) : $fmt(max(0, $m['saldo'])) ?></b></td>
        <td><form method="post" onsubmit="return confirm('<?= $m['clave'] ? '¿Bonificar este honorario? Queda en $ 0.' : '¿Borrar este movimiento?' ?>')"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="id" value="<?= $id ?>">
          <input type="hidden" name="accion" value="borrar"><input type="hidden" name="cliente_id" value="<?= $id ?>"><input type="hidden" name="mov_id" value="<?= (int)$m['id'] ?>">
          <?php if ((float)$m['importe'] > 0): ?><button class="x" title="<?= $m['clave'] ? 'Bonificar' : 'Borrar' ?>">×</button><?php endif ?></form></td>
      </tr>
    <?php endforeach ?>
    <?php if (!$cuenta): ?><tr><td colspan="5" style="color:var(--mut);padding:20px;text-align:center">Sin movimientos. Definí el fee mensual a la derecha para que se empiecen a generar los honorarios.</td></tr><?php endif ?>
    </tbody>
  </table>
  </div></div>
</div>

<div>
  <div class="card">
    <h3 style="margin:0 0 10px">Registrar movimiento</h3>
    <form method="post" class="form-mov"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="accion" value="mov"><input type="hidden" name="cliente_id" value="<?= $id ?>">
      <label>Tipo<select name="tipo" onchange="this.form.querySelector('.medio').style.display=this.value==='pago'?'':'none'">
        <option value="pago">Pago</option><option value="cargo">Cargo extra</option><option value="ajuste">Ajuste / bonificación</option></select></label>
      <label>Fecha<input type="date" name="fecha" value="<?= date('Y-m-d') ?>" required></label>
      <label>Importe<input name="importe" inputmode="decimal" required placeholder="0,00"></label>
      <label class="medio">Medio<select name="medio"><?php foreach (H::MEDIOS as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach ?></select></label>
      <label style="grid-column:1/-1">Concepto<input name="concepto" placeholder="Ej.: DDJJ Ganancias anual, pago parcial, bonificación…"></label>
      <button type="submit" style="grid-column:1/-1">Registrar</button>
    </form>
  </div>

  <?php if (!H::incluidoEn($id)): $acH = H::aCobrar($id, $mes); $envH = H::ultimoEnvio($id, $mes); $cfgH = H::config(); ?>
  <div class="card" style="margin-top:14px">
    <h3 style="margin:0 0 8px">Mail de honorarios · <?= h(H::mesTexto($mes)) ?></h3>
    <table style="font-size:13.5px;width:100%"><tbody>
      <?php foreach ($acH['lineas'] as [$rot, $v]): ?><tr><td><?= h($rot) ?></td><td class="num"><?= $fmt($v) ?></td></tr><?php endforeach ?>
      <?php if (abs($acH['anterior']) > 0.5): ?><tr><td><?= $acH['anterior'] > 0 ? 'Saldo anterior pendiente' : 'Saldo a favor' ?></td><td class="num"><?= $acH['anterior'] < 0 ? '−' : '' ?><?= $fmt(abs($acH['anterior'])) ?></td></tr><?php endif ?>
      <tr><td><b>Total a pagar</b></td><td class="num"><b><?= $fmt($acH['total']) ?></b></td></tr>
      <tr><td>Vencimiento</td><td class="num"><?= h(date('d/m/Y', strtotime(H::vencimiento($mes)))) ?></td></tr>
    </tbody></table>
    <?php if ($acH['incluye']): ?><p class="nota" style="margin:6px 0 0">Incluye también a <?= h(implode(', ', $acH['incluye'])) ?>.</p><?php endif ?>
    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="cliente_id" value="<?= $id ?>">
      <button name="accion" value="mail"<?= $acH['total'] <= 0 || ($cfgH['cbu'] === '' && $cfgH['alias'] === '') ? ' disabled' : '' ?><?= $envH ? ' onclick="return confirm(\'Ya se envió el ' . date('d/m', strtotime($envH['enviado'])) . '. ¿Reenviar?\')"' : '' ?>><?= $envH ? 'Reenviar' : 'Enviar' ?> al cliente</button>
      <button name="accion" value="mail_prueba" class="btn-sec"<?= $acH['total'] <= 0 ? ' disabled' : '' ?>>Enviarme una prueba</button>
    </form>
    <p class="nota" style="margin:6px 0 0"><?= $envH ? 'Enviado el ' . h(date('d/m/Y H:i', strtotime($envH['enviado']))) . ' a ' . h($envH['para']) . '.' : 'Va a: ' . (($mm = TM\Acceso::emailsReporte($id)) ? h(implode(', ', $mm)) : 'el cliente no tiene email cargado') . '.' ?>
      <?php if ($cfgH['cbu'] === '' && $cfgH['alias'] === ''): ?> Falta cargar los datos bancarios en <a href="honorarios.php?m=<?= h($mes) ?>">Honorarios</a>.<?php endif ?></p>
  </div>
  <?php endif ?>

  <?php $enW = H::incluidoEn($id); $incW = H::incluidos($id); ?>
  <div class="card" style="margin-top:14px">
    <h3 style="margin:0 0 10px">Fee compartido</h3>
    <?php if ($enW): ?>
      <p style="margin:0 0 8px">Su honorario está incluido en el fee de <a href="?m=<?= h($mes) ?>&amp;id=<?= (int)$enW['id'] ?>"><b><?= h($enW['razon_social']) ?></b></a>: no genera honorarios propios.</p>
      <form method="post" onsubmit="return confirm('¿Sacarlo del fee de <?= h(addslashes($enW['razon_social'])) ?>?')"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="accion" value="quitar_inclusion"><input type="hidden" name="cliente_id" value="<?= $id ?>"><button class="btn-sec">Sacar del fee compartido</button></form>
    <?php else: ?>
      <?php if ($incW): ?>
        <p style="margin:0 0 6px;font-size:13.5px">Este fee también incluye a:</p>
        <table style="font-size:13.5px;margin-bottom:10px"><tbody>
        <?php foreach ($incW as $iw): ?><tr><td><a href="?m=<?= h($mes) ?>&amp;id=<?= (int)$iw['id'] ?>"><?= h($iw['razon_social']) ?></a></td>
          <td style="width:30px"><form method="post" onsubmit="return confirm('¿Sacar a <?= h(addslashes($iw['razon_social'])) ?> de este fee?')"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="accion" value="quitar_inclusion"><input type="hidden" name="cliente_id" value="<?= (int)$iw['id'] ?>"><button class="x" title="Sacar">×</button></form></td></tr><?php endforeach ?>
        </tbody></table>
      <?php endif ?>
      <?php $sugW = array_column(H::sugerencias($id), 'id');
        $candW = array_filter(Db::all('SELECT id, razon_social FROM clientes WHERE activo=1 AND id<>? ORDER BY razon_social', [$id]), fn($x) => !H::incluidoEn((int)$x['id']) && !H::incluidos((int)$x['id']) && !in_array((int)$x['id'], array_column($incW, 'id'), true));
        usort($candW, fn($a, $b) => [!in_array((int)$a['id'], $sugW), $a['razon_social']] <=> [!in_array((int)$b['id'], $sugW), $b['razon_social']]); ?>
      <form method="post" class="form-mov"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="accion" value="incluir"><input type="hidden" name="incluido_en" value="<?= $id ?>">
        <label style="grid-column:1/-1">Incluir en este fee a<select name="cliente_id" required><option value="">Elegí un cliente…</option>
          <?php foreach ($candW as $cw): ?><option value="<?= (int)$cw['id'] ?>"><?= h($cw['razon_social']) ?><?= in_array((int)$cw['id'], $sugW) ? ' (vinculado)' : '' ?></option><?php endforeach ?></select></label>
        <button type="submit" class="btn-sec" style="grid-column:1/-1">Incluir</button>
      </form>
      <p class="nota" style="margin:8px 0 0">Ej.: el gerente o los socios cuyo honorario está dentro del fee de la sociedad. No generan honorarios propios.</p>
    <?php endif ?>
  </div>

  <div class="card" style="margin-top:14px">
    <h3 style="margin:0 0 10px">Fee mensual</h3>
    <form method="post" class="form-mov"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="accion" value="fee"><input type="hidden" name="cliente_id" value="<?= $id ?>">
      <label>Importe<input name="importe" inputmode="decimal" required value="<?= $feeAct !== null ? h(number_format($feeAct, 2, ',', '.')) : '' ?>"></label>
      <label>Desde<input type="month" name="desde" value="<?= h($mes) ?>" required></label>
      <label style="grid-column:1/-1">Nota<input name="nota" placeholder="Ej.: aumento semestral"></label>
      <button type="submit" style="grid-column:1/-1">Guardar fee</button>
    </form>
    <?php if ($fees): ?>
      <table style="font-size:13px;margin-top:12px"><thead><tr><th>Desde</th><th class="num">Fee</th><th></th></tr></thead><tbody>
      <?php foreach ($fees as $fe): ?><tr><td><?= h(ucfirst(H::mesTexto($fe['desde']))) ?><?php if ($fe['nota']): ?><div class="cuit"><?= h($fe['nota']) ?></div><?php endif ?></td><td class="num"><?= $fmt($fe['importe']) ?></td>
        <td><form method="post" onsubmit="return confirm('¿Quitar este fee? Se recalculan los honorarios desde ese mes.')"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="id" value="<?= $id ?>">
          <input type="hidden" name="accion" value="quitar_fee"><input type="hidden" name="cliente_id" value="<?= $id ?>"><input type="hidden" name="fee_id" value="<?= (int)$fe['id'] ?>"><button class="x" title="Quitar">×</button></form></td></tr>
      <?php endforeach ?></tbody></table>
    <?php endif ?>
    <p class="nota" style="margin:8px 0 0">Al cambiar el fee desde un mes, se actualizan los honorarios ya generados de ese mes en adelante.</p>
  </div>
</div>
</div>
<style>@media (max-width:900px) { .hon-grid { grid-template-columns:1fr !important } }</style>
<?php endif ?>
<?php layout_bottom();
