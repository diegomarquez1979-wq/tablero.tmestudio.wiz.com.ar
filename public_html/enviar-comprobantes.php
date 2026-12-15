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
$TIPOS = ['DDJJ' => 'DDJJ', 'ACUSE' => 'Acuse', 'VEP' => 'VEP'];

// Lo que hay en las carpetas, con el importe a pagar de cada VEP
$arch = TM\Liquidaciones::archivos($id);
$veps = [];
foreach (Db::all('SELECT codigo, periodo, fecha, vencimiento, importe, nro_vep FROM obligacion_pagos WHERE cliente_id=?', [$id]) as $v) $veps[$v['codigo'] . '|' . $v['periodo']] = $v;
$filas = [];
foreach ($arch as $cod => $pers) foreach ($pers as $per => $docs) {
    $v = $veps[$cod . '|' . $per] ?? null;
    $filas[] = ['codigo' => $cod, 'periodo' => (string)$per, 'docs' => $docs, 'vep' => $v,
        'pagar' => isset($docs['VEP']) && $v && (float)$v['importe'] > 0 ? (float)$v['importe'] : 0.0];
}
usort($filas, fn($a, $b) => [per_orden($b['periodo']), O::nombre($a['codigo'])] <=> [per_orden($a['periodo']), O::nombre($b['codigo'])]);
function per_orden(string $p): string { return strlen($p) === 4 ? $p . '13' : $p; }   // las anuales van después de diciembre
$ultimo = $filas ? $filas[0]['periodo'] : null;
$etq = fn(array $f) => O::nombre($f['codigo']) . ' · ' . O::etiquetaPeriodo($f['periodo']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    @set_time_limit(300);
    $sel = array_values(array_unique(array_map('strval', (array)($_POST['f'] ?? []))));
    $para = trim((string)($_POST['para'] ?? ''));
    $mails = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', $para))));
    try {
        if (!$sel) throw new RuntimeException('Elegí al menos un comprobante.');
        if (!$mails || count($mails) > 5) throw new RuntimeException('Poné entre 1 y 5 emails.');
        foreach ($mails as $m) if (!filter_var($m, FILTER_VALIDATE_EMAIL)) throw new RuntimeException("El email «{$m}» no es válido.");
        // Sólo archivos de este cliente que estén en la lista
        $validos = [];
        foreach ($filas as $f) foreach ($f['docs'] as $tipo => $d) $validos[$d['id']] = ['fila' => $f, 'tipo' => $tipo, 'nombre' => $d['nombre']];
        $adj = []; $detalle = []; $total = 0.0; $porFila = [];
        foreach ($sel as $fid) {
            if (!isset($validos[$fid])) throw new RuntimeException('Uno de los comprobantes no es de este cliente.');
            $x = $validos[$fid];
            $bytes = TM\Drive::descargar(['id' => $fid, 'name' => $x['nombre'], 'mimeType' => 'application/pdf']);
            if (!str_starts_with(ltrim(substr($bytes, 0, 20)), '%PDF')) throw new RuntimeException("«{$x['nombre']}» no es un PDF.");
            $adj[] = [preg_replace('/[^\w.\- ]/u', '_', $x['nombre']), 'application/pdf', $bytes];
            $k = $x['fila']['codigo'] . '|' . $x['fila']['periodo'];
            $porFila[$k]['fila'] = $x['fila'];
            $porFila[$k]['tipos'][] = $TIPOS[$x['tipo']];
        }
        foreach ($porFila as $pf) {
            $f = $pf['fila'];
            $conVep = in_array('VEP', $pf['tipos'], true);
            $txt = implode(', ', $pf['tipos']);
            if ($conVep && $f['pagar'] > 0) {
                $total += $f['pagar'];
                $txt .= ' · a pagar ' . $fmt($f['pagar']) . (!empty($f['vep']['vencimiento']) ? ' · vence ' . date('d/m/Y', strtotime($f['vep']['vencimiento'])) : '');
            } elseif (!$conVep) {
                $txt .= ' · nada a pagar';
            }
            $detalle[O::corto($f['codigo']) . ' ' . O::etiquetaPeriodo($f['periodo'])] = $txt;
        }
        $detalle['Total a pagar'] = $total > 0 ? $fmt($total) : 'Nada a pagar';
        $mensaje = trim((string)($_POST['mensaje'] ?? ''));
        $lineas = preg_split('/\R{2,}/', $mensaje) ?: [];
        $saludo = 'Hola,';
        if ($lineas && preg_match('/^(hola|buen[oa]s?|estimad)/iu', $lineas[0]) && mb_strlen($lineas[0]) < 60) $saludo = array_shift($lineas);
        if ($lineas && preg_match('/^(saludos|abrazo|cordialmente|atte)/iu', (string)end($lineas))) array_pop($lineas);
        TM\Correo::html(implode(', ', $mails), trim((string)($_POST['asunto'] ?? '')) ?: 'DDJJ y VEP - ' . $c['razon_social'], [
            'titulo' => $total > 0 ? 'Tus VEP para pagar' : 'Tus declaraciones juradas',
            'preencabezado' => $total > 0 ? 'Total a pagar: ' . $fmt($total) . '.' : 'Te adjuntamos las DDJJ presentadas.',
            'saludo' => $saludo,
            'parrafos' => $lineas ?: ['Te adjuntamos los comprobantes.'],
            'datos' => $detalle, 'datos_ancho' => 150,
            'boton' => ['Ver en el portal', 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/login.php'],
        ], $adj);
        Db::log('envio_comprobantes', $id, true, count($adj) . ' adjunto(s) a ' . implode(', ', $mails) . ($total > 0 ? ' · a pagar ' . $fmt($total) : ' · nada a pagar') . ' · ' . implode('; ', array_keys(array_diff_key($detalle, ['Total a pagar' => 1]))) . ' · por ' . $user['nombre']);
        $_SESSION['flash_msg'] = 'Enviado a ' . implode(', ', $mails) . ': ' . count($adj) . ' adjunto(s)' . ($total > 0 ? ', total a pagar ' . $fmt($total) : ', nada a pagar') . '.';
    } catch (Throwable $e) {
        $_SESSION['flash_err'] = 'No se envió: ' . $e->getMessage();
        $_SESSION['flash_sel'] = $sel;
    }
    header('Location: enviar-comprobantes.php?id=' . $id);
    exit;
}

$msg = $_SESSION['flash_msg'] ?? ''; $err = $_SESSION['flash_err'] ?? ''; $selPrev = $_SESSION['flash_sel'] ?? null;
unset($_SESSION['flash_msg'], $_SESSION['flash_err'], $_SESSION['flash_sel']);
$envios = Db::all("SELECT creado, detalle FROM sync_log WHERE proceso='envio_comprobantes' AND ok=1 AND cliente_id=? ORDER BY id DESC LIMIT 5", [$id]);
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
<p style="margin:0 0 6px"><a href="cliente.php?id=<?= $id ?>">‹ Volver a la ficha</a></p>
<div class="cab"><div><h1>Enviar DDJJ y VEP</h1>
  <p class="sub"><?= h($c['razon_social']) ?> · CUIT <?= h(fmt_cuit($c['cuit'])) ?><?= copiar_cuit($c['cuit']) ?> · comprobantes leídos de su carpeta de Drive</p></div></div>
<?php if ($msg): ?><div class="aviso ok"><?= h($msg) ?></div><?php endif ?>
<?php if ($err): ?><div class="aviso error"><?= h($err) ?></div><?php endif ?>

<?php if (!$filas): ?>
  <div class="card">No hay DDJJ, acuses ni VEP leídos para este cliente. Cargá la carpeta de comprobantes en la ficha (Configuración) y tocá <b>Sincronizar</b>.</div>
<?php else: ?>
<form method="post" id="fc">
<input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= $id ?>">
<div class="tabla"><div class="scroll">
<table class="comp">
  <thead><tr><th style="width:30px"></th><th>Impuesto</th><th>Comprobantes</th><th class="num">A pagar</th></tr></thead>
  <tbody>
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
  <label>Asunto<input name="asunto" type="text" id="asunto" value="" style="width:100%"></label>
  <label>Mensaje<textarea name="mensaje" rows="6" style="width:100%">Hola,

Te adjuntamos las declaraciones juradas y los VEP del mes. Abajo tenés el detalle de lo que hay que pagar y sus vencimientos.

Cualquier consulta, estamos a disposición.

Saludos,
Tablado Marquez · Estudio Contable</textarea></label>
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
  const asunto = document.getElementById('asunto'); let asuntoTocado = false;
  asunto.addEventListener('input', () => asuntoTocado = true);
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
    if (!asuntoTocado) asunto.value = (total > 0 ? 'VEP a pagar ' + plata(total) : 'Declaraciones juradas') + ' - ' + razon;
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
