<?php
declare(strict_types=1);
/** Envíos del mes: en qué tanda está cada cliente, alertas de plazo y envío masivo por tanda. */
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Auth;
use TM\Db;
use TM\Tandas;

$user = Auth::require();
if (Auth::esCliente($user)) { header('Location: panel.php'); exit; }
TM\Obligaciones::asegurarTablas();
TM\Acceso::asegurarTablas();
Tandas::asegurarTablas();
$puede = TM\Acceso::puedeEditar($user);
$esAdmin = ($user['rol'] ?? '') === 'admin';

$mes = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['m'] ?? $_POST['m'] ?? '')) ? (string)($_GET['m'] ?? $_POST['m']) : date('Y-m');
$d1 = new DateTimeImmutable($mes . '-01');
$MESES_L = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$fmt = fn($v) => '$ ' . number_format((float)$v, 2, ',', '.');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $puede) {
    Auth::checkCsrf();
    $acc = (string)($_POST['accion'] ?? '');
    if ($acc === 'mapa' && $esAdmin) {
        Tandas::guardarMapa((array)($_POST['tanda_de'] ?? []));
        $_SESSION['flash_msg'] = 'Tandas de cada impuesto guardadas.';
    } elseif ($acc === 'enviar') {
        @set_time_limit(900);
        $t = in_array((int)($_POST['tanda'] ?? 0), [1, 2, 3, 11], true) ? (int)$_POST['tanda'] : 1;
        $ids = array_map('intval', (array)($_POST['sel'][$t] ?? []));
        $ok = []; $mal = [];
        foreach ($ids as $cid) {
            $c = Db::one('SELECT razon_social FROM clientes WHERE id=? AND activo=1', [$cid]);
            if (!$c) continue;
            try {
                $tw = Tandas::delCliente($cid, $mes)[$t];
                $arch = Tandas::archivosDeTanda($tw);
                if (!$arch) throw new RuntimeException('no tiene comprobantes en Drive para esta tanda');
                $mails = TM\Acceso::emailsReporte($cid);
                if (!$mails) throw new RuntimeException('no tiene email');
                [$asunto, $msj] = TM\EnvioComprobantes::textoTanda($t, $mes, $c['razon_social'], (float)$tw['total'], count($tw['recibos']), (int)$tw['docs'] - count($tw['recibos']));
                TM\EnvioComprobantes::enviar($cid, $arch, $mails, $asunto, $msj, (string)$user['nombre'], $mes, $t);
                $ok[] = $c['razon_social'];
            } catch (Throwable $e) { $mal[] = $c['razon_social'] . ': ' . $e->getMessage(); }
        }
 if ($ok) $_SESSION['flash_msg'] = 'Tanda ' . Tandas::num($t) . ' enviada a ' . count($ok) . ' cliente(s): ' . implode(', ', $ok) . '.';
        if ($mal) $_SESSION['flash_err'] = 'No se envió a: ' . implode(' · ', $mal);
        if (!$ids) $_SESSION['flash_err'] = 'No elegiste ningún cliente de la tanda ' . Tandas::num($t) . '.';
    }
    header('Location: envios.php?m=' . $mes);
    exit;
}

// Estado de cada cliente
$porCli = [];
foreach (TM\Obligaciones::delMes((int)$d1->format('Y'), (int)$d1->format('n')) as $o) $porCli[(int)$o['id']][] = $o;
$filas = [];
foreach (Db::all('SELECT id, cuit, razon_social FROM clientes WHERE activo=1 ORDER BY razon_social') as $c) {
    $obl = $porCli[(int)$c['id']] ?? [];
    $tw = Tandas::delCliente((int)$c['id'], $mes, $obl);
    if (!array_filter($tw, fn($t) => $t['estado'] !== 'nada')) continue;
    $filas[] = $c + ['tandas' => $tw, 'mails' => TM\Acceso::emailsReporte((int)$c['id'])];
}
$cuenta = [];
$lista = Tandas::delMesLista($mes);
foreach ($lista as $t) foreach (['lista', 'enviada', 'falta', 'sin_docs'] as $e) $cuenta[$t][$e] = count(array_filter($filas, fn($f) => ($f['tandas'][$t]['estado'] ?? 'nada') === $e));
$alertas = array_sum(array_map(fn($f) => count(array_filter($f['tandas'], fn($t) => $t['alerta'])), $filas));
$msg = $_SESSION['flash_msg'] ?? ''; $err = $_SESSION['flash_err'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_err']);
$csrf = h($_SESSION['csrf']);
$hoy = (int)date('j'); $esEsteMes = $mes === date('Y-m');

layout_top('Envíos del mes', $user); ?>
<style>
  .env th.t { min-width:170px } .env td { vertical-align:top }
  .celda { display:flex; gap:6px; align-items:flex-start } .celda .sub { font-size:12px; color:var(--mut); margin-top:2px }
  .celda.alerta .tag { box-shadow:0 0 0 2px #f4b4ad } .celda .al { color:#b42318; font-size:12px; font-weight:600 }
  .th-t b { display:block } .th-t span { font-weight:400; font-size:12px; color:var(--mut); text-transform:none; letter-spacing:0 }
  .th-t .btn-t, .th-t a.btn { text-transform:none; letter-spacing:0 }
  .th-t.hoy { background:#eef4fb }
  .env .btn-t { margin-top:6px; height:28px; font-size:12.5px; padding:0 10px }
  .mapa { display:grid; grid-template-columns:repeat(auto-fill,minmax(260px,1fr)); gap:6px 18px; font-size:13.5px }
  .mapa label { display:flex; justify-content:space-between; gap:8px; align-items:center; border-bottom:1px solid #f0f2f5; padding:4px 0 }
</style>
<div class="cab">
  <div><h1>Envíos de <?= h($MESES_L[(int)$d1->format('n')] . ' ' . $d1->format('Y')) ?></h1>
    <p class="sub">DDJJ y VEP al cliente en tres tandas antes de los vencimientos, y el resumen de cierre. <?= count($filas) ?> clientes<?= $alertas ? ' · <b style="color:#b42318">' . $alertas . ' envío(s) con el plazo encima</b>' : '' ?></p></div>
  <span><a class="btn btn-sec" href="?m=<?= $d1->modify('-1 month')->format('Y-m') ?>">‹ <?= h(ucfirst($MESES_L[(int)$d1->modify('-1 month')->format('n')])) ?></a>
    <?php if (!$esEsteMes): ?><a class="btn btn-sec" href="?m=<?= date('Y-m') ?>">Este mes</a><?php endif ?>
    <a class="btn btn-sec" href="?m=<?= $d1->modify('+1 month')->format('Y-m') ?>"><?= h(ucfirst($MESES_L[(int)$d1->modify('+1 month')->format('n')])) ?> ›</a></span>
</div>
<?php if ($msg): ?><div class="aviso ok"><?= h($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="aviso error"><?= h($err) ?></div><?php endif ?>

<form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="accion" value="enviar">
<div class="tabla"><div class="scroll">
<table class="env">
  <thead><tr><th>Cliente</th>
    <?php foreach ($lista as $t): $def = Tandas::TANDAS[$t];
      $actual = $esEsteMes && $def['desde'] !== null && $hoy >= $def['desde'] && $hoy <= $def['hasta']; ?>
      <th class="t th-t<?= $actual ? ' hoy' : '' ?>"><b><?= h($def['nombre']) ?></b><span><?= h(ucfirst($def['que'])) ?><br><?= h(Tandas::rango($mes, $t)) ?><?= $t === 4 ? ' (' . date('d/m', strtotime(Tandas::ultimoHabil($mes))) . ')' : '' ?> · <?= $cuenta[$t]['enviada'] ?> enviadas, <?= $cuenta[$t]['lista'] ?> listas</span>
        <?php if ($t !== 4 && $puede && $cuenta[$t]['lista']): $tn = Tandas::num($t); ?><br><button type="submit" name="tanda" value="<?= $t ?>" class="btn-t" onclick="const n=this.form.querySelectorAll('input[name=&quot;sel[<?= $t ?>][]&quot;]:checked').length; if(!n){alert('Tildá los clientes de la tanda <?= $tn ?>.');return false} return confirm('¿Enviar la tanda <?= $tn ?> a ' + n + ' cliente(s)? Va con todos los comprobantes de la tanda y el mensaje estándar.')">Enviar tanda <?= $tn ?> a los tildados</button>
        <?php elseif ($t === 4): ?><br><a class="btn btn-sec btn-t" href="cierre.php?m=<?= h($mes) ?>">Ir al cierre</a><?php endif ?></th>
    <?php endforeach ?></tr></thead>
  <tbody>
  <?php foreach ($filas as $f): ?>
    <tr><td><a class="fila-link" href="cliente.php?id=<?= (int)$f['id'] ?>&amp;mes=<?= h($mes) ?>#mes"><?= h($f['razon_social']) ?></a><div class="cuit"><?= h(fmt_cuit($f['cuit'])) ?><?= copiar_cuit($f['cuit']) ?></div>
      <?php if (!$f['mails']): ?><div class="cuit" style="color:#b54708">sin email</div><?php endif ?></td>
    <?php foreach ($lista as $t): $tw = $f['tandas'][$t] ?? ['estado' => 'nada', 'items' => []]; [$etq, $cls] = Tandas::ETQ_ESTADO[$tw['estado']]; ?>
      <td><?php if ($tw['estado'] === 'nada'): ?><span class="cuit"><?= $tw['items'] ? 'Débito automático' : '—' ?></span>
      <?php else: ?>
        <div class="celda<?= $tw['alerta'] ? ' alerta' : '' ?>">
          <?php if ($t !== 4 && $tw['estado'] === 'lista' && $puede): ?><input type="checkbox" name="sel[<?= $t ?>][]" value="<?= (int)$f['id'] ?>"<?= $f['mails'] ? ' checked' : ' disabled title="Sin email"' ?>><?php endif ?>
          <div><span class="tag <?= $cls ?>"><?= h($etq) ?></span>
            <?php if ($tw['enviado'] && !empty($tw['enviado']['enviado'])): ?><div class="sub"><?= h(date('d/m H:i', strtotime($tw['enviado']['enviado']))) ?></div><?php endif ?>
            <?php if ($t !== 4 && $t !== 11 && $tw['estado'] !== 'enviada'): $falt = array_filter($tw['items'], fn($i) => !$i['liquidado']); ?>
              <div class="sub"><?= $falt ? 'Falta: ' . h(implode(', ', array_map(fn($i) => TM\Obligaciones::corto($i['codigo']), $falt))) : (!empty($tw['sin_importe']) ? '<span style="color:#b54708">VEP sin importe leído</span>' : ($tw['total'] > 0 ? 'A pagar ' . $fmt($tw['total']) : ($tw['docs'] ? 'Nada a pagar' : ''))) ?></div>
            <?php endif ?>
            <?php if ($tw['alerta']): ?><div class="al">⚠ plazo <?= h(date('d/m', strtotime($tw['limite']))) ?></div><?php endif ?>
          </div>
        </div>
      <?php endif ?></td>
    <?php endforeach ?></tr>
  <?php endforeach ?>
  <?php if (!$filas): ?><tr><td colspan="<?= count($lista) + 1 ?>" style="text-align:center;color:var(--mut);padding:30px">No hay vencimientos este mes.</td></tr><?php endif ?>
  </tbody>
</table>
</div></div>
</form>
<p class="nota">Una tanda está <b>lista</b> cuando todo lo que incluye está liquidado (DDJJ o acuse leído, VEP o débito) y hay comprobantes en Drive. El aviso ⚠ aparece <?= Tandas::AVISO_DIAS ?> días hábiles antes del primer vencimiento de la tanda o al terminar sus días, lo que llegue primero. Para elegir qué adjuntar o cambiar el mensaje, entrá a la ficha del cliente → Liquidación del mes.</p>

<?php if ($esAdmin): $mapa = Tandas::mapa(); ?>
<details class="card" style="margin-top:16px">
  <summary style="font-weight:600;color:var(--acc)">Qué impuesto va en cada tanda</summary>
  <form method="post" style="margin-top:12px">
    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="m" value="<?= h($mes) ?>"><input type="hidden" name="accion" value="mapa">
    <div class="mapa">
    <?php foreach (TM\Obligaciones::catalogo() as $cod => $def): ?>
      <label><span><?= h(TM\Obligaciones::corto($cod)) ?></span>
        <select name="tanda_de[<?= h($cod) ?>]" style="padding:4px"><?php foreach ([1, 2, 3] as $t): ?><option value="<?= $t ?>"<?= $mapa[$cod] === $t ? ' selected' : '' ?>>Tanda <?= $t ?></option><?php endforeach ?></select></label>
    <?php endforeach ?>
    </div>
    <p class="nota">Los recibos de sueldo (CUIL.pdf en la carpeta Sueldos del mes anterior) van siempre en la tanda 1.</p>
    <button type="submit">Guardar</button>
  </form>
</details>
<?php endif ?>
<?php layout_bottom();
