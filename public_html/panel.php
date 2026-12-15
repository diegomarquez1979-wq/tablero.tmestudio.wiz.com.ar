<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
require __DIR__ . '/_layout.php';

use TM\Acceso;
use TM\Auth;
use TM\Db;

$user = Auth::require();
if (!Auth::esCliente($user)) { header('Location: index.php'); exit; }
Acceso::asegurarTablas();
TM\Sct::asegurarColumnas();
TM\PortalIva::asegurarColumnas();
TM\Padron::asegurarColumnas();

$ids = Acceso::visibles($user);
if (count($ids) <= 1) { header('Location: resumen.php?id=' . (int)($ids[0] ?? 0)); exit; }

$in = implode(',', array_fill(0, count($ids), '?'));
$rows = Db::all("
  SELECT c.id, c.cuit, c.razon_social, c.condicion_iva,
         (SELECT GROUP_CONCAT(DISTINCT v.rol ORDER BY v.rol SEPARATOR ', ') FROM cliente_vinculos v WHERE v.sociedad_id=c.id AND v.persona_id=?) AS roles,
         (SELECT COUNT(*) FROM dfe_comunicaciones d WHERE d.cliente_id=c.id AND d.fecha_publicacion >= DATE_SUB(NOW(), INTERVAL 30 DAY)) AS dfe_30,
         (SELECT MIN(d.fecha_vencimiento) FROM dfe_comunicaciones d WHERE d.cliente_id=c.id AND d.fecha_vencimiento >= NOW()) AS dfe_venc,
         (SELECT SUM(s.deuda + s.int_resarcitorio + s.int_punitorio) FROM sct_snapshots s WHERE s.cliente_id=c.id
            AND s.fecha=(SELECT MAX(fecha) FROM sct_snapshots WHERE cliente_id=c.id)) AS deuda,
         (SELECT CONCAT(p.periodo, '|', p.estado, '|', COALESCE(p.saldo_a_pagar,0)) FROM portal_iva_periodos p WHERE p.cliente_id=c.id ORDER BY p.periodo DESC LIMIT 1) AS iva
  FROM clientes c WHERE c.id IN ($in) AND c.activo=1", array_merge([(int)$user['cliente_id']], $ids));
// El propio primero, después las sociedades por nombre
usort($rows, fn($a, $b) => [(int)$a['id'] !== (int)$user['cliente_id'], $a['razon_social']] <=> [(int)$b['id'] !== (int)$user['cliente_id'], $b['razon_social']]);

// Relación de cada cuenta con la propia: sociedades que administra o sus administradores
$propioId = (int)$user['cliente_id'];
$socIds = array_map('intval', array_column(Db::all('SELECT sociedad_id FROM cliente_vinculos WHERE persona_id=? AND acceso=1', [$propioId]), 'sociedad_id'));
$etiq = [];
foreach (Acceso::cuentas($user) as $cu) $etiq[(int)$cu['id']] = $cu['relacion'] ?? '';
$nSoc = count(array_filter($rows, fn($r) => in_array((int)$r['id'], $socIds, true)));
$nAdm = count($rows) - 1 - $nSoc;
$pl = fn(int $n, string $uno, string $varios) => $n . ' ' . ($n === 1 ? $uno : $varios);
$partes = array_filter([$nSoc ? 'la de ' . ($nSoc === 1 ? 'la sociedad' : 'las ' . $nSoc . ' sociedades') . ' que administrás' : null,
                        $nAdm ? 'la de ' . ($nAdm === 1 ? 'quien la administra' : 'sus ' . $nAdm . ' administradores') : null]);
// Deuda con ARCA = Cuentas Tributarias + saldo de planes de facilidades (lo que pasa a un plan sale del SCT)
foreach ($rows as &$rw) { $rw['planes'] = TM\Resumen::saldoPlanes((int)$rw['id']); } unset($rw);
$deudaTot = array_sum(array_map(fn($r) => (float)$r['deuda'] + $r['planes'], $rows));
$hayPlanes = array_sum(array_column($rows, 'planes')) > 0;
$conVenc = count(array_filter($rows, fn($r) => $r['dfe_venc']));

layout_top('Mi panel', $user); ?>
<div class="cab"><div>
  <?php
    // "APELLIDO, NOMBRE" (persona física) → el nombre; una sociedad → su razón social
    $nomU = trim((string)$user['nombre']);
    if (str_contains($nomU, ',')) {
        $saludo = explode(' ', trim(explode(',', $nomU, 2)[1]))[0] ?? '';
        if ($saludo === mb_strtoupper($saludo)) $saludo = mb_convert_case(mb_strtolower($saludo), MB_CASE_TITLE);
    } else $saludo = $nomU;
  ?>
  <h1>Hola<?= $saludo !== '' ? ', ' . h($saludo) : '' ?></h1>
  <p class="sub">Tu situación fiscal<?= $partes ? ' y ' . h(implode(' y ', $partes)) : '' ?>.</p>
</div></div>

<div class="kpis">
  <div class="kpi"><div class="l">Cuentas</div><div class="n"><?= count($rows) ?></div><div class="d">vos<?= $nSoc ? ' + ' . h($pl($nSoc, 'sociedad', 'sociedades')) : '' ?><?= $nAdm ? ' + ' . h($pl($nAdm, 'administrador', 'administradores')) : '' ?></div></div>
  <div class="kpi"><div class="l">Deuda total con ARCA</div><div class="n"<?= $deudaTot > 0 ? ' style="color:var(--red)"' : '' ?>><?= h(fmt_money($deudaTot)) ?></div><div class="d"><?= $hayPlanes ? 'Cuentas Tributarias + planes de facilidades' : 'según Cuentas Tributarias' ?></div></div>
  <?php if (modulo_dfe()): ?><div class="kpi"><div class="l">Notificaciones con vencimiento</div><div class="n"><?= $conVenc ?></div><div class="d<?= $conVenc ? ' ambar' : '' ?>"><?= $conVenc ? 'revisalas con el estudio' : 'sin vencimientos próximos' ?></div></div>
  <?php else: $pagarTot = 0.0; foreach ($rows as $rr) { $pagarTot += TM\Resumen::aPagar((int)$rr['id']); } ?>
  <div class="kpi"><div class="l">A pagar este mes</div><div class="n"<?= $pagarTot > 0 ? ' style="color:var(--red)"' : '' ?>><?= h(fmt_money($pagarTot)) ?></div><div class="d">entre todas tus cuentas</div></div><?php endif ?>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:14px">
<?php foreach ($rows as $r): $posR = ['total_pagar' => TM\Resumen::aPagar((int)$r['id']), 'periodo' => date('Ym')]; [$per, $est, $pagar] = array_pad(explode('|', (string)$r['iva']), 3, null); $mono = str_starts_with((string)$r['condicion_iva'], 'Monotributo'); $propio = (int)$r['id'] === (int)$user['cliente_id']; ?>
  <a href="resumen.php?id=<?= (int)$r['id'] ?>" class="card" style="display:block;text-decoration:none;color:inherit">
    <div style="display:flex;justify-content:space-between;gap:8px;align-items:flex-start">
      <div style="min-width:0"><div title="<?= h($r['razon_social']) ?>" style="font-weight:700;font-size:16px;line-height:1.3;min-height:2.6em;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden"><?= h($r['razon_social']) ?></div>
        <div class="cuit"><?= h(fmt_cuit($r['cuit'])) ?><?= copiar_cuit($r['cuit']) ?></div></div>
      <span class="tag <?= $propio ? 't-blue' : 't-mut' ?>"><?= $propio ? 'Vos' : h(in_array((int)$r['id'], $socIds, true) ? 'Sociedad' . ($r['roles'] ? ' · ' . $r['roles'] : '') : ($etiq[(int)$r['id']] ?: 'Administrador')) ?></span>
    </div>
    <?php if ($posR): ?><div style="margin-top:12px;padding:10px 12px;border-radius:8px;background:<?= ($posR['total_pagar'] ?? 0) > 0 ? 'var(--red-l)' : 'var(--ok-l)' ?>">
      <div style="font-size:12px;color:var(--mut)">A pagar · <?= h(TM\Planilla::etiquetaPeriodo($posR['periodo'])) ?></div>
      <div style="font-weight:700;font-size:18px;color:<?= ($posR['total_pagar'] ?? 0) > 0 ? 'var(--red)' : 'var(--ok)' ?>"><?= ($posR['total_pagar'] ?? 0) > 0 ? h(fmt_money($posR['total_pagar'])) : 'Nada a pagar' ?></div></div><?php endif ?>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:14px;font-size:13px">
      <?php $dR = (float)$r['deuda'] + $r['planes']; ?>
      <div><div style="color:var(--mut)">Deuda ARCA</div><div style="font-weight:600;<?= $dR > 0 ? 'color:var(--red)' : '' ?>"><?= $r['deuda'] === null && !$r['planes'] ? 'sin datos' : h(fmt_money($dR)) ?></div>
        <?php if ($r['planes'] > 0): ?><div style="font-size:11.5px;color:var(--mut)">incluye <?= h(fmt_money($r['planes'])) ?> en planes</div><?php endif ?></div>
      <div><div style="color:var(--mut)"><?= $mono ? 'Régimen' : 'Última DDJJ IVA' ?></div><div style="font-weight:600"><?= $mono ? 'Monotributo' : ($per ? h(substr($per, 4, 2) . '/' . substr($per, 0, 4)) . ((float)$pagar > 0 ? ' · a pagar' : '') : 'sin datos') ?></div></div>
      <?php if (modulo_dfe()): ?><div><div style="color:var(--mut)">Domicilio electrónico</div><div style="font-weight:600"><?= (int)$r['dfe_30'] ?> en 30 días</div></div>
      <div><div style="color:var(--mut)">Próximo vencimiento</div><div style="font-weight:600;<?= $r['dfe_venc'] ? 'color:var(--amb)' : '' ?>"><?= $r['dfe_venc'] ? h(date('d/m/Y', strtotime($r['dfe_venc']))) : '—' ?></div></div><?php endif ?>
    </div>
    <div style="margin-top:14px;color:var(--acc);font-weight:600;font-size:13px">Ver resumen impositivo →</div>
  </a>
<?php endforeach ?>
</div>
<?php layout_bottom();
