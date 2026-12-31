<?php
declare(strict_types=1);
/**
 * Envío por mail de DDJJ, acuses y VEP de un cliente: lista lo que hay en sus carpetas de Drive,
 * suma lo que hay que pagar según los VEP elegidos y manda todo adjunto.
 */
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Acceso;
use TM\Auth;
use TM\Db;
use TM\Obligaciones as O;

$user = Auth::require();
if (Auth::esCliente($user) || !Acceso::puedeEditar($user)) { header('Location: index.php'); exit; }
O::asegurarTablas();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$c = Db::one('SELECT * FROM clientes WHERE id=?', [$id]);
if (!$c) { header('Location: clientes.php'); exit; }

$fmt = fn($v) => '$ ' . number_format((float)$v, 2, ',', '.');
$TIPOS = TM\EnvioComprobantes::TIPOS;
$filas = TM\EnvioComprobantes::filas($id);
$ultimo = $filas ? $filas[0]['periodo'] : null;
$etq = fn(array $f) => O::nombre($f['codigo']) . ' · ' . O::etiquetaPeriodo($f['periodo']);

// Desde el asistente del mes: ?mes=AAAA-MM&tanda=N trae tildada esa tanda (y sus recibos de haberes)
$mesT = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? $_POST['mes'] ?? '')) ? (string)($_GET['mes'] ?? $_POST['mes']) : null;
$tanda = (int)($_GET['tanda'] ?? $_POST['tanda'] ?? 0);
if (!$mesT || !in_array($tanda, [1, 2, 3, 11], true) || ($tanda === 11 && !TM\Tandas::haySac($mesT))) { $mesT = null; $tanda = 0; }
$tandaDatos = $tanda ? TM\Tandas::delCliente($id, $mesT)[$tanda] : null;
$selTanda = $tandaDatos ? TM\Tandas::archivosDeTanda($tandaDatos) : null;
$recibos = [];
foreach (Db::all("SELECT file_id, nombre, carpeta FROM drive_archivos WHERE cliente_id=? AND estado='ok' AND nombre REGEXP '^[0-9]{11}' ORDER BY nombre", [$id]) as $r)
    if (TM\Liquidaciones::esRecibo($r['nombre'], $r['carpeta']) && ($pr = TM\Liquidaciones::periodoDeCarpeta($r['carpeta'])))
        $recibos[$pr . (TM\Liquidaciones::esReciboSac($r['nombre']) ? '|SAC' : '|H')][] = ['id' => $r['file_id'], 'nombre' => $r['nombre']];
krsort($recibos);
$recibos = array_slice($recibos, 0, 4, true);   // los últimos meses (haberes y SAC)

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    @set_time_limit(300);
    $sel = array_values(array_unique(array_map('strval', (array)($_POST['f'] ?? []))));
    try {
        $mails = TM\EnvioComprobantes::mails((string)($_POST['para'] ?? ''));
        $r = TM\EnvioComprobantes::enviar($id, $sel, $mails, (string)($_POST['asunto'] ?? ''), (string)($_POST['mensaje'] ?? ''), (string)$user['nombre'], $mesT, $tanda ?: null);
        $_SESSION['flash_msg'] = 'Enviado a ' . implode(', ', $mails) . ': ' . $r['adjuntos'] . ' adjunto(s)' . ($r['total'] > 0 ? ', total a pagar ' . $fmt($r['total']) : ', nada a pagar') . '.'
            . ($tanda ? ' La tanda ' . TM\Tandas::num($tanda) . ' quedó marcada como enviada.' : '');
        if ($tanda) { header('Location: cliente.php?id=' . $id . '&mes=' . $mesT . '#mes'); exit; }
    } catch (Throwable $e) {
        $_SESSION['flash_err'] = 'No se envió: ' . $e->getMessage();
        $_SESSION['flash_sel'] = $sel;
    }
    header('Location: enviar-comprobantes.php?id=' . $id . ($tanda ? '&mes=' . $mesT . '&tanda=' . $tanda : ''));
    exit;
}

$msg = $_SESSION['flash_msg'] ?? ''; $err = $_SESSION['flash_err'] ?? ''; $selPrev = $_SESSION['flash_sel'] ?? $selTanda;
unset($_SESSION['flash_msg'], $_SESSION['flash_err'], $_SESSION['flash_sel']);
$envios = Db::all("SELECT creado, detalle FROM sync_log WHERE proceso='envio_comprobantes' AND ok=1 AND cliente_id=? ORDER BY id DESC LIMIT 5", [$id]);
[$asuntoT, $mensajeT] = $tanda ? TM\EnvioComprobantes::textoTanda($tanda, $mesT, $c['razon_social'], (float)$tandaDatos['total'], count($tandaDatos['recibos']), (int)$tandaDatos['docs'] - count($tandaDatos['recibos'])) : ['', "Hola,\n\nTe adjuntamos las declaraciones juradas y los VEP del mes. Abajo tenés el detalle de lo que hay que pagar y sus vencimientos.\n\nCualquier consulta, estamos a disposición.\n\nSaludos,\nTablado Marquez · Estudio Contable"];
$csrf = h($_SESSION['csrf']);

layout_top('Enviar DDJJ y VEP · ' . $c['razon_social'], $user); ?>
<style>
  .comp td { vertical-align:middle } .comp .doc { white-space:nowrap; margin-right:14px; display:inline-flex; align-items:center; gap:5px }
  .comp .doc a { font-size:12px } .comp tr.sep td { background:#f6f8fa; font-weight:700; font-size:13px; color:var(--mut); padding-top:8px; padding-bottom:8px }
  .comp .nada { color:var(--mut); font-size:13px }
  .barra { position:sticky; bottom:0; background:#fff; border:1px solid var(--line); border-radius:var(--r); box-shadow:0 -4px 16px rgba(16,24,40,.06);
    padding:14px 16px; margin-top:14px; display:flex; gap:16px; align-items:center; flex-wrap:wrap; justify-content:space-between }
  .barra .tot { font-size:20px; font-weight:700 } .barra .tot.cero { color:var(--ok) } .barra .sub { font-size:13px; color:var(--mut) }
</style>
<p style="margin:0 0 6px"><a href="cliente.php?id=<?= $id ?><?= $tanda ? '&amp;mes=' . h($mesT) . '#mes' : '' ?>">‹ Volver a la ficha</a></p>
<div class="cab"><div><h1><?= $tanda ? 'Enviar tanda ' . TM\Tandas::num($tanda) : 'Enviar DDJJ y VEP' ?></h1>
  <p class="sub"><?= h($c['razon_social']) ?> · CUIT <?= h(fmt_cuit($c['cuit'])) ?><?= copiar_cuit($c['cuit']) ?> · comprobantes leídos de su carpeta de Drive</p></div></div>
<?php if ($msg): ?><div class="aviso ok"><?= h($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="aviso error"><?= h($err) ?></div><?php endif ?>

<?php if ($tanda): ?><div class="aviso" style="background:#eef4fb;border-color:#c9daf0">Vienen tildados los comprobantes de la tanda <?= TM\Tandas::num($tanda) ?> (<?= h(TM\Tandas::rango($mesT, $tanda)) ?>). Al enviar, la tanda queda marcada como enviada en el asistente del mes.</div><?php endif ?>
<?php if (!$filas && !$recibos): ?>
  <div class="card">No hay DDJJ, acuses ni VEP leídos para este cliente. Cargá la carpeta de comprobantes en la ficha (Configuración) y tocá <b>Sincronizar</b>.</div>
<?php else: ?>
<form method="post" id="fc">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= $id ?>">
<?php if ($tanda): ?><input type="hidden" name="mes" value="<?= h($mesT) ?>"><input type="hidden" name="tanda" value="<?= $tanda ?>"><?php endif ?>
<div class="tabla"><div class="scroll">
<table class="comp">
  <thead><tr><th style="width:30px"></th><th>Impuesto</th><th>Comprobantes</th><th class="num">A pagar</th></tr></thead>
  <tbody>
  <?php foreach ($recibos as $kr => $lista): [$pr, $tr] = explode('|', (string)$kr); $etqR = $tr === 'SAC' ? 'Recibos SAC' : 'Recibos de sueldo'; ?>
    <tr class="sep"><td colspan="4"><?= $etqR ?> · <?= h(O::etiquetaPeriodo($pr)) ?></td></tr>
    <tr data-pagar="0">
      <td><input type="checkbox" class="todos-fila" aria-label="Elegir todos los recibos"></td>
      <td><b><?= $etqR ?></b><div class="cuit"><?= count($lista) ?> empleado<?= count($lista) > 1 ? 's' : '' ?></div></td>
      <td><?php foreach ($lista as $d): $mk = $selPrev !== null ? in_array($d['id'], $selPrev, true) : false; ?>
        <label class="doc"><input type="checkbox" name="f[]" value="<?= h($d['id']) ?>" data-tipo="RECIBO" data-mes="<?= h(TM\EnvioComprobantes::mesTexto($pr)) ?>"<?= $tr === 'SAC' ? ' data-sac="1"' : '' ?><?= $mk ? ' checked' : '' ?>> <?= h(fmt_cuit(substr($d['nombre'], 0, 11))) ?>
          <a href="comprobante.php?f=<?= h(rawurlencode($d['id'])) ?>" target="_blank" rel="noopener">ver</a></label>
      <?php endforeach ?></td>
      <td class="num"><span class="nada">—</span></td>
    </tr>
  <?php endforeach ?>
  <?php $perAnt = null; foreach ($filas as $i => $f):
    if ($f['periodo'] !== $perAnt): $perAnt = $f['periodo']; ?>
    <tr class="sep"><td colspan="4"><?= h(strlen($f['periodo']) === 4 ? 'Anual ' . $f['periodo'] : ucfirst(mb_strtolower(O::etiquetaPeriodo($f['periodo'])))) ?></td></tr>
  <?php endif;
    $marcar = fn(string $fid) => $selPrev !== null ? in_array($fid, $selPrev, true) : $f['periodo'] === $ultimo; ?>
    <tr data-pagar="<?= h(number_format($f['pagar'], 2, '.', '')) ?>">
      <td><input type="checkbox" class="todos-fila" aria-label="Elegir todo <?= h($etq($f)) ?>"></td>
      <td><b><?= h(O::nombre($f['codigo'])) ?></b><div class="cuit"><?= h(O::etiquetaPeriodo($f['periodo'])) ?></div></td>
      <td><?php foreach ($TIPOS as $t => $tl): if (empty($f['docs'][$t])): continue; endif; $d = $f['docs'][$t]; ?>
        <label class="doc"><input type="checkbox" name="f[]" value="<?= h($d['id']) ?>" data-tipo="<?= $t ?>"<?= $marcar($d['id']) ? ' checked' : '' ?>> <?= $tl ?>
          <a href="comprobante.php?f=<?= h(rawurlencode($d['id'])) ?>" target="_blank" rel="noopener" title="<?= h($d['nombre']) ?>">ver</a></label>
      <?php endforeach ?></td>
      <td class="num"><?php if ($f['pagar'] > 0): ?><b><?= $fmt($f['pagar']) ?></b><?php if (!empty($f['vep']['vencimiento'])): ?><div class="cuit">vence <?= h(date('d/m/Y', strtotime($f['vep']['vencimiento']))) ?></div><?php elseif (!empty($f['vep']['fecha'])): ?><div class="cuit">emitido <?= h(date('d/m/Y', strtotime($f['vep']['fecha']))) ?></div><?php endif ?>
        <?php elseif (isset($f['docs']['VEP'])): ?><span class="nada">VEP sin importe leído</span>
        <?php else: ?><span class="nada">Nada a pagar</span><?php endif ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
</div></div>

<div class="card" style="margin-top:14px;display:grid;gap:10px">
  <label>Para (hasta 5, separados por coma)<input name="para" type="text" required value="<?= h(implode(', ', Acceso::emailsReporte($id))) ?>" style="width:100%"></label>
  <label>Asunto<input name="asunto" type="text" id="asunto" value="<?= h($asuntoT) ?>" style="width:100%"></label>
  <label>Mensaje<textarea name="mensaje" id="mensaje" rows="6" style="width:100%"><?= h($mensajeT) ?></textarea></label>
</div>

<div class="barra">
  <div><div class="sub" id="cuenta">Ningún comprobante elegido</div><div class="tot" id="total">Nada a pagar</div><div class="sub" id="detalle"></div></div>
  <button type="submit" id="enviar">Enviar por mail</button>
</div>
</form>
<?php endif ?>

<?php if ($envios): ?>
<h2 style="margin-top:22px">Últimos envíos</h2>
<table style="font-size:13px"><tbody>
<?php foreach ($envios as $e): ?><tr><td style="white-space:nowrap"><?= h(date('d/m/Y H:i', strtotime($e['creado']))) ?></td><td><?= h($e['detalle']) ?></td></tr><?php endforeach ?>
</tbody></table>
<?php endif ?>

<script>
(function () {
  const f = document.getElementById('fc'); if (!f) return;
  const plata = n => '$ ' + n.toLocaleString('es-AR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  const razon = <?= json_encode($c['razon_social'], JSON_UNESCAPED_UNICODE) ?>;
  const mesLiq = <?= json_encode($tanda && $tanda !== 11 ? TM\EnvioComprobantes::mesLiquidado($mesT) : '', JSON_UNESCAPED_UNICODE) ?>;
  const esSac = <?= $tanda === 11 ? 'true' : 'false' ?>;
  // Asunto y mensaje se arman con lo tildado, hasta que se editen a mano (mismo texto que EnvioComprobantes::textos)
  const asunto = document.getElementById('asunto'), mensaje = document.getElementById('mensaje');
  let asuntoTocado = false, mensajeTocado = false;
  asunto.addEventListener('input', () => asuntoTocado = true);
  mensaje.addEventListener('input', () => mensajeTocado = true);
  const TXT_SAC = <?= json_encode(TM\EnvioComprobantes::TXT_SAC, JSON_UNESCAPED_UNICODE) ?>;
  const nombre = <?= json_encode(TM\EnvioEvolucion::nombre((string)$c['razon_social']), JSON_UNESCAPED_UNICODE) ?>;
  const firma = '\n\nSaludos,\nTablado Marquez · Estudio Contable';
  const txtRec = m => 'Compartimos los recibos de sueldo' + (m ? ' período ' + m : '') + '.';
  function textos(ddjj, vep, recibos, sac, total, mesRec) {
    const docs = ddjj && vep ? 'DDJJ y VEP' : (vep ? 'VEP' : (ddjj ? 'DDJJ' : ''));
    const mRec = mesLiq || mesRec;
    if (recibos && !sac && !docs) return ['Recibos de sueldo' + (mRec ? ' · ' + mRec : '') + ' - ' + razon, 'Hola ' + nombre + ',\n\n' + txtRec(mRec) + firma];
    const rec = sac ? 'recibos SAC' : 'recibos de sueldo';
    const que = docs ? (recibos ? (docs === 'DDJJ y VEP' ? 'DDJJ, VEP y ' : docs + ' y ') + rec : docs) : (recibos ? rec[0].toUpperCase() + rec.slice(1) : 'Comprobantes');
    const as = que + (mesLiq ? ' · ' + mesLiq : '') + (total > 0 ? ' · a pagar ' + plata(total) : '') + ' - ' + razon;
    const art = {'DDJJ y VEP': 'las DDJJ y los VEP', 'DDJJ': 'las DDJJ', 'VEP': 'los VEP'}[docs] || '';
    const par = [];
    if (art) par.push('Te adjuntamos ' + art + ' ' + (mesLiq ? 'correspondientes a ' + mesLiq : 'del mes') + '.' + (total > 0 ? ' Abajo tenés el detalle de lo que hay que pagar y sus vencimientos.' : ' Abajo tenés el detalle.'));
    const txtR = sac ? TXT_SAC : txtRec(mRec);
    if (recibos) par.push(art ? 'Además, ' + txtR[0].toLowerCase() + txtR.slice(1) : txtR);
    if (!par.length) par.push('Te adjuntamos los comprobantes.');
    return [as, 'Hola,\n\n' + par.join('\n\n') + '\n\nCualquier consulta, estamos a disposición.' + firma];
  }
  function calcular() {
    let total = 0, n = 0, conVep = 0;
    f.querySelectorAll('tbody tr[data-pagar]').forEach(tr => {
      const cks = [...tr.querySelectorAll('input[name="f[]"]')];
      const sel = cks.filter(x => x.checked);
      n += sel.length;
      const vep = sel.find(x => x.dataset.tipo === 'VEP');
      if (vep) { conVep++; total += parseFloat(tr.dataset.pagar) || 0; }
      const todos = tr.querySelector('.todos-fila');
      todos.checked = sel.length > 0 && sel.length === cks.length; todos.indeterminate = sel.length > 0 && sel.length < cks.length;
      tr.style.background = sel.length ? '#f5f9ff' : '';
    });
    document.getElementById('cuenta').textContent = n ? n + ' comprobante' + (n > 1 ? 's' : '') + ' para adjuntar' : 'Ningún comprobante elegido';
    const t = document.getElementById('total');
    t.textContent = total > 0 ? 'Total a pagar ' + plata(total) : 'Nada a pagar';
    t.classList.toggle('cero', total <= 0);
    document.getElementById('detalle').textContent = conVep && total <= 0 ? 'Los VEP elegidos no tienen importe leído.' : '';
    document.getElementById('enviar').disabled = !n;
    const selT = [...f.querySelectorAll('input[name="f[]"]:checked')];
    const recs = selT.filter(x => x.dataset.tipo === 'RECIBO');
    const [as, ms] = textos(selT.some(x => x.dataset.tipo === 'DDJJ' || x.dataset.tipo === 'ACUSE'), selT.some(x => x.dataset.tipo === 'VEP'),
      recs.length, esSac || (recs.length > 0 && recs.every(x => x.dataset.sac)), total,
      [...new Set(recs.filter(x => !x.dataset.sac).map(x => x.dataset.mes))].length === 1 ? recs.find(x => !x.dataset.sac).dataset.mes : '');
    if (!asuntoTocado && !(esSac && !n)) asunto.value = esSac ? asunto.defaultValue : as;
    if (!mensajeTocado && !esSac) mensaje.value = ms;
  }
  f.addEventListener('change', e => {
    if (e.target.classList.contains('todos-fila')) e.target.closest('tr').querySelectorAll('input[name="f[]"]').forEach(x => x.checked = e.target.checked);
    calcular();
  });
  f.addEventListener('submit', e => {
    const n = f.querySelectorAll('input[name="f[]"]:checked').length;
    if (!confirm('¿Enviar ' + n + ' comprobante(s) a ' + f.para.value + '?')) { e.preventDefault(); return; }
    const b = document.getElementById('enviar'); setTimeout(() => { b.disabled = true; b.textContent = 'Enviando…'; }, 0);
  });
  calcular();
})();
</script>
<?php layout_bottom();
