<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Cierre;
use TM\Resumen;

$user = Auth::require();
TM\Obligaciones::asegurarTablas();
TM\Acceso::asegurarTablas();
$puede = TM\Acceso::puedeEditar($user);

$mSel = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['m'] ?? $_POST['m'] ?? '')) ? (string)($_GET['m'] ?? $_POST['m']) : date('Y-m');
$d1 = new DateTimeImmutable($mSel . '-01');
$anio = (int)$d1->format('Y'); $mes = (int)$d1->format('n');
$per = Cierre::periodo($anio, $mes);
$mesCierre = Resumen::mesCierre($per);
$MESES_L = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $puede) {
    Auth::checkCsrf();
    // Marcar / desmarcar «no se actualiza» (Cuentas Tributarias o aviso de ARBA) de un cliente
    if (preg_match('/^(sin|con)_(sct|arba):(\d+)$/', (string)($_POST['marca'] ?? ''), $mm)) {
        Cierre::marcarSinControl((int)$mm[3], $mm[2], $mm[1] === 'sin');
        header('Location: cierre.php?m=' . $mSel);
        exit;
    }
    @set_time_limit(600);
    $ids = array_map('intval', (array)($_POST['ids'] ?? []));
    $mensaje = trim((string)($_POST['mensaje'] ?? '')) ?: Cierre::mensajePorDefecto($mesCierre);
    $ok = []; $mal = [];
    foreach ($ids as $cid) {
        $c = TM\Db::one('SELECT razon_social FROM clientes WHERE id=? AND activo=1', [$cid]);
        if (!$c) continue;
        try { Cierre::enviar($cid, $per, $mensaje, (string)$user['nombre']); $ok[] = $c['razon_social']; }
        catch (Throwable $e) { $mal[] = $c['razon_social'] . ': ' . $e->getMessage(); }
    }
    if ($ok) $_SESSION['flash_msg'] = 'Resumen de cierre enviado a ' . count($ok) . ' cliente(s): ' . implode(', ', $ok) . '.';
    if ($mal) $_SESSION['flash_err'] = 'No se pudo enviar a: ' . implode(' · ', $mal);
    if (!$ids) $_SESSION['flash_err'] = 'No elegiste ningún cliente.';
    header('Location: cierre.php?m=' . $mSel);
    exit;
}

$filas = Cierre::estado($anio, $mes);
$listos = array_filter($filas, fn($f) => $f['listo']);
$enviados = array_filter($filas, fn($f) => $f['enviado']);
$msg = $_SESSION['flash_msg'] ?? ''; $err = $_SESSION['flash_err'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_err']);
$csrf = h($_SESSION['csrf']);
$fecha = fn(?string $f) => $f ? date('d/m', strtotime($f)) : '';

layout_top('Cierre del mes', $user); ?>
<style>
  .ok { color:#1a7e44; font-weight:600 } .mal { color:#b54708; font-weight:600 } .rojo { color:var(--red); font-weight:600 }
  .cierre td { vertical-align:top } .cierre .sub { font-size:12px; color:var(--mut); margin-top:2px }
  .cierre button.lnk { background:none; border:0; padding:0; margin-top:3px; color:var(--acc); font-size:12px; cursor:pointer; text-decoration:underline }
  .cierre tr.enviado td { background:#f6faf7 }
  .pasos { display:grid; grid-template-columns:repeat(auto-fit,minmax(230px,1fr)); gap:10px; margin:0 0 16px }
  .pasos div { background:#fff; border:1px solid var(--line); border-radius:var(--r); padding:12px 14px; font-size:13.5px }
  .pasos b { display:block; margin-bottom:3px }
</style>
<div class="cab">
  <div>
    <h1>Cierre de <?= h($MESES_L[$mes] . ' ' . $anio) ?></h1>
    <p class="sub">Resumen impositivo de cierre: lo liquidado en el mes, deudas y saldos a favor. <?= count($filas) ?> clientes con vencimientos · <?= count($listos) ?> listos · <?= count($enviados) ?> enviados</p>
  </div>
  <span><a class="btn btn-sec" href="?m=<?= $d1->modify('-1 month')->format('Y-m') ?>">‹ <?= h(ucfirst($MESES_L[(int)$d1->modify('-1 month')->format('n')])) ?></a>
    <?php if ($mSel !== date('Y-m')): ?><a class="btn btn-sec" href="?m=<?= date('Y-m') ?>">Este mes</a><?php endif ?>
    <a class="btn btn-sec" href="?m=<?= $d1->modify('+1 month')->format('Y-m') ?>"><?= h(ucfirst($MESES_L[(int)$d1->modify('+1 month')->format('n')])) ?> ›</a></span>
</div>
<?php if ($msg): ?><div class="aviso ok"><?= h($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="aviso error"><?= h($err) ?></div><?php endif ?>

<div class="pasos">
  <div><b>1 · Todo liquidado</b>Cada obligación del mes presentada o marcada (o con débito automático).</div>
  <div><b>2 · Deudas al día</b>Conviene bajar Cuentas Tributarias y el aviso de deudas de ARBA antes de enviar, para que las deudas y saldos a favor salgan actualizados. No frena el envío: el pago de los VEP del mes se confirma el mes que viene.</div>
  <div><b>3 · Enviar</b>El último día hábil del mes. Se marcan solos los clientes listos que todavía no lo recibieron.</div>
</div>

<form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mSel) ?>">
<button type="submit" disabled hidden aria-hidden="true" style="display:none"></button><?php /* evita que Enter dispare el primer botón de la tabla */ ?>
<div class="tabla"><div class="scroll">
<table class="cierre">
  <thead><tr><th style="width:30px"><input type="checkbox" aria-label="Todos" onclick="document.querySelectorAll('input[name=&quot;ids[]&quot;]:not(:disabled)').forEach(x=>x.checked=this.checked)"></th>
    <th>Cliente</th><th>Liquidado</th><th>Cuentas Tributarias</th><th>Aviso ARBA</th><th>Email</th><th>Resumen</th></tr></thead>
  <tbody>
  <?php foreach ($filas as $f): ?>
    <tr class="<?= $f['enviado'] ? 'enviado' : '' ?>">
      <td><input type="checkbox" name="ids[]" value="<?= (int)$f['id'] ?>"<?= !$f['emails'] || !$puede ? ' disabled' : '' ?><?= $f['listo'] && !$f['enviado'] ? ' checked' : '' ?>></td>
      <td><a class="fila-link" href="cliente.php?id=<?= (int)$f['id'] ?>#impuestos"><?= h($f['razon_social']) ?></a><div class="cuit"><?= h(fmt_cuit($f['cuit'])) ?></div>
        <?php if ($f['listo']): ?><span class="tag t-ok" style="margin-top:3px">Listo</span><?php endif ?></td>
      <td><span class="<?= $f['liquidadas'] === $f['total'] ? 'ok' : 'mal' ?>"><?= $f['liquidadas'] ?> de <?= $f['total'] ?></span>
        <?php if ($f['faltan']): ?><div class="sub">Falta: <?= h(implode(', ', array_slice($f['faltan'], 0, 4)) . (count($f['faltan']) > 4 ? '…' : '')) ?></div><?php endif ?></td>
      <?php foreach (['sct' => ['ult_arca', 'sct', 'sct_ok', 'sin_sct'], 'arba' => ['ult_arba', 'arba', 'arba_ok', 'sin_arba']] as $qq => [$kU, $kF, $kOk, $kSin]): ?>
      <td><?php if (!$f[$kU]): ?><span class="sub">—</span>
        <?php elseif ($f[$kSin]): ?><span class="sub">No se actualiza</span>
          <?php if ($puede): ?><div><button class="lnk" name="marca" value="con_<?= $qq ?>:<?= (int)$f['id'] ?>" title="Volver a controlar que esté actualizado">volver a controlar</button></div><?php endif ?>
        <?php else: $okF = $f[$kOk]; ?><span class="<?= $okF ? 'ok' : 'mal' ?>"><?= $okF ? '✓ ' . $fecha($f[$kF]) : ($f[$kF] ? 'Del ' . $fecha($f[$kF]) : 'Sin bajar') ?></span>
          <?php if (!$okF): ?><div class="sub">conviene actualizarlo</div>
            <?php if ($puede): ?><div><button class="lnk" name="marca" value="sin_<?= $qq ?>:<?= (int)$f['id'] ?>" title="Este cliente no tiene <?= $qq === 'sct' ? 'Cuentas Tributarias' : 'aviso de deudas de ARBA' ?> para bajar: deja de controlarse en el cierre">No se actualiza</button></div><?php endif ?>
          <?php endif ?><?php endif ?></td>
      <?php endforeach ?>
      <td style="font-size:13px"><?= $f['emails'] ? h(implode(', ', $f['emails'])) : '<span class="mal">sin email</span><div class="sub">cargalo en la ficha</div>' ?></td>
      <td style="white-space:nowrap"><a href="reporte.php?id=<?= (int)$f['id'] ?>&amp;p=<?= h($per) ?>&amp;ver=1" target="_blank" rel="noopener">Ver PDF</a>
        <?php if ($f['enviado']): ?><div class="sub ok">Enviado el <?= h(date('d/m H:i', strtotime($f['enviado']))) ?></div><?php endif ?></td>
    </tr>
  <?php endforeach ?>
  <?php if (!$filas): ?><tr><td colspan="7" style="text-align:center;color:var(--mut);padding:30px">No hay vencimientos en este mes.</td></tr><?php endif ?>
  </tbody>
</table>
</div></div>
<?php if ($puede && $filas): ?>
<details class="card" style="margin-top:14px">
  <summary style="font-weight:600;color:var(--acc)">Mensaje del mail</summary>
  <textarea name="mensaje" rows="9" style="width:100%;margin-top:10px"><?= h(Cierre::mensajePorDefecto($mesCierre)) ?></textarea>
  <p class="nota" style="margin:4px 0 0">Se adjunta el PDF del resumen de cierre de <?= h(mb_strtolower($mesCierre)) ?>. Asunto: «Resumen impositivo · cierre de <?= h($mesCierre) ?> - (cliente)».</p>
</details>
<p style="margin-top:14px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
  <button type="submit" onclick="const n=this.form.querySelectorAll('input[name=&quot;ids[]&quot;]:checked').length; if(!n){alert('Elegí al menos un cliente.');return false} return confirm('¿Enviar el resumen de cierre a ' + n + ' cliente(s)?')">Enviar resumen de cierre a los seleccionados</button>
  <span class="nota" style="margin:0">Podés mandar también a los que no están listos: el resumen muestra «Pendiente» o «A confirmar» en lo que falte liquidar.</span>
</p>
<?php endif ?>
</form>
<?php layout_bottom();
