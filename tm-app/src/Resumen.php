<?php
declare(strict_types=1);

namespace TM;

/**
 * Resumen impositivo del cliente (lo que ve en su portal y recibe por mail), armado con los datos del dashboard:
 * vencimientos e importes del mes, DDJJ de IVA, Mis Comprobantes y Cuentas Tributarias.
 * Formato: titulo, nombre, cuit, secciones[titulo, textos, monto, head, filas, total], pie, periodo.
 */
final class Resumen
{
    private const MESES = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    /** Meses disponibles (AAAAMM): el mes anterior (el que vence en el mes en curso) y los 11 anteriores. */
    public static function periodos(int $clienteId = 0): array
    {
        $p = [];
        $d = new \DateTimeImmutable('first day of last month');
        for ($k = 0; $k < 12; $k++) $p[] = $d->modify("-$k month")->format('Ym');
        return $p;
    }

    /** Mes de cierre del resumen: el de los vencimientos (período liquidado + 1). */
    public static function mesCierre(string $periodo): string
    {
        $d = (new \DateTimeImmutable(substr($periodo, 0, 4) . '-' . substr($periodo, 4, 2) . '-01'))->modify('+1 month');
        return ucfirst(self::MESES[(int)$d->format('n')]) . ' ' . $d->format('Y');
    }

    public static function periodoPorDefecto(int $clienteId = 0): string
    {
        return (new \DateTimeImmutable('first day of last month'))->format('Ym');
    }

    public static function obtener(int $clienteId, ?string $periodo = null): ?array
    {
        return self::desdeDashboard($clienteId, $periodo ?? self::periodoPorDefecto());
    }

    /**
     * Última importación de cada fuente para un cliente (manual o desde Drive).
     * @return array{comprobantes:?string, iva:?string, sct:?string} fecha y hora 'AAAA-MM-DD HH:MM:SS'
     */
    public static function sincronizaciones(int $clienteId): array
    {
        $out = ['comprobantes' => null, 'iva' => null, 'sct' => null];
        foreach (Db::all("SELECT proceso, MAX(creado) AS f FROM sync_log WHERE cliente_id=? AND ok=1 AND proceso IN ('mis_comprobantes','portal_iva','sct') GROUP BY proceso", [$clienteId]) as $r) {
            $out[['mis_comprobantes' => 'comprobantes', 'portal_iva' => 'iva', 'sct' => 'sct'][$r['proceso']]] = $r['f'];
        }
        // Datos importados antes de que existiera el registro
        $out['comprobantes'] ??= Db::one('SELECT MAX(importado) AS f FROM mc_comprobantes WHERE cliente_id=?', [$clienteId])['f'] ?? null;
        if (Db::one("SHOW TABLES LIKE 'portal_iva_periodos'")) $out['iva'] ??= Db::one('SELECT MAX(actualizado) AS f FROM portal_iva_periodos WHERE cliente_id=?', [$clienteId])['f'] ?? null;
        return $out;
    }

    /** "actualizado el 10/12/2026 13:34" (o "sin importar"). */
    public static function etiquetaSync(?string $f): string
    {
        return $f ? 'actualizado el ' . date('d/m/Y H:i', strtotime($f)) : 'sin importar';
    }

    /** Total a pagar del mes en curso (importes cargados de lo que todavía no se pagó). */
    public static function aPagar(int $clienteId): float
    {
        Obligaciones::asegurarTablas();
        $t = 0.0;
        foreach (Obligaciones::delMes((int)date('Y'), (int)date('n'), $clienteId) as $o) {
            if (Obligaciones::pendientePago($o)) $t += (float)$o['importe'];
        }
        // Cuotas de planes de facilidades del mes que todavía no se debitaron (mismo criterio que el resumen)
        foreach (Planes::cuotasDelMes($clienteId, date('Ym')) as $q) {
            if (!in_array($q['estado'], ['pagada', 'debitada'], true)) $t += (float)$q['total'];
        }
        return $t;
    }

    /** Domicilio fiscal, actividad principal e impuestos inscriptos (datos de ARCA), para el encabezado de los reportes. */
    public static function datosFiscales(array $c): array
    {
        return array_values(array_filter([
            ['Domicilio fiscal', trim((string)($c['domicilio_fiscal'] ?? ''))],
            ['Actividad principal', trim((string)($c['actividad'] ?? ''))],
            ['Impuestos inscriptos', implode(' · ', json_decode((string)($c['impuestos'] ?? ''), true) ?: [])],
        ], fn($x) => $x[1] !== ''));
    }

    /** Nombre para el cliente (corto y claro). */
    private const NOMBRE_CLIENTE = [
        'IVA' => 'IVA', 'MONOTRIBUTO' => 'Monotributo', 'AUTONOMOS' => 'Autónomos', 'F931' => 'EMPLEADOR-APORTES SEG. SOCIAL',
        'SICORE' => 'Retenciones (SICORE)', 'SICORE_Q1' => 'Retenciones 1ª quincena', 'IIBB_ARBA' => 'Ingresos Brutos (ARBA)',
        'IIBB_CM' => 'Ingresos Brutos (Convenio Multilateral)', 'IIBB_CABA' => 'Ingresos Brutos (CABA)', 'ARBA_ANUAL' => 'Ingresos Brutos ARBA anual',
        'CM05' => 'Convenio Multilateral anual', 'ARBA_PERC' => 'Percepciones ARBA (agente)', 'ARBA_RET' => 'Retenciones ARBA (agente)', 'ARBA_RET_Q1' => 'Retenciones ARBA 1ª quincena', 'GAN_PH' => 'Ganancias', 'GAN_SOC' => 'Ganancias', 'BP' => 'Bienes Personales',
        'BP_ACC' => 'Bienes Pers. acciones', 'ANT_GAN' => 'Anticipo de Ganancias', 'ANT_BP' => 'Anticipo de Bienes Pers.',
        'RECATEG' => 'Recategorización',
    ];

    private static function m(float $v): string { return '$ ' . number_format($v, 2, ',', '.'); }

    private static function etqPeriodo(string $p): string
    {
        return strlen($p) === 6 && ctype_digit($p) ? substr($p, 4, 2) . '/' . substr($p, 0, 4) : $p;
    }

    public static function desdeDashboard(int $clienteId, string $periodo): ?array
    {
        $c = Db::one('SELECT * FROM clientes WHERE id=?', [$clienteId]);
        if (!$c) return null;
        Obligaciones::asegurarTablas();
        Comprobantes::asegurarTablas();
        $y = (int)substr($periodo, 0, 4); $mm = (int)substr($periodo, 4, 2);
        $venc = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $mm)))->modify('+1 month');
        $mono = sin_ddjj_iva($c);   // monotributo o consumidor final: sin IVA discriminado ni DDJJ
        $sec = [];
        $sync = self::sincronizaciones($clienteId);

        // DDJJ de IVA del período (si se importó)
        $iva = Db::one('SELECT * FROM portal_iva_periodos WHERE cliente_id=? AND periodo=?', [$clienteId, $periodo]);
        $ivaUlt = Db::one('SELECT * FROM portal_iva_periodos WHERE cliente_id=? AND periodo<=? ORDER BY periodo DESC LIMIT 1', [$clienteId, $periodo]);

        // 1) Este mes tenés que pagar: obligaciones que vencen en el mes siguiente al período
        $filas = []; $total = 0.0; $hayMontos = false; $liq = 0.0; $vep = 0.0; $deb = 0.0;
        foreach (Obligaciones::delMes((int)$venc->format('Y'), (int)$venc->format('n'), $clienteId) as $o) {
            $cod = $o['codigo'];
            $importe = '';
            if ($o['importe'] !== null) {
                $a = (float)$o['importe'];
                $importe = $a > 0 ? self::m($a) : '-';
                if (Obligaciones::pendientePago($o)) $total += $a;
                $hayMontos = true;
            }
            // Foto de cierre: el pago no se verifica en el mes (se cruza con las deudas del período siguiente).
            // Lo liquidado queda como "VEP emitido"; sólo un VEP que figura "Pagado" en la consulta de VEPs se muestra como pagado.
            if (($o['verif_fuente'] ?? null) === 'vep') $estado = 'Pagado';
            elseif ($o['estado'] === 'programado' || ($o['presentacion']['origen'] ?? '') === 'Débito automático') $estado = 'Débito automático';
            elseif ($o['estado'] === 'cumplida' && Obligaciones::esPago($cod)) $estado = 'VEP emitido';
            elseif ($importe === '-') $estado = $o['estado'] === 'cumplida' ? 'Sin saldo a pagar' : 'No hay que pagar';
            elseif ($o['estado'] === 'cumplida' || !empty($o['pago'])) $estado = 'VEP emitido';
            elseif ($o['estado'] === 'vencida') $estado = 'Vencido sin presentar';
            else $estado = 'Pendiente';
            if ($importe !== '' && $importe !== '-') {
                $liq += (float)$o['importe'];
                if ($estado === 'VEP emitido') $vep += (float)$o['importe'];
                if (in_array($estado, ['Pagado', 'Débito automático'], true)) $deb += (float)$o['importe'];
            }
            $filas[] = [(self::NOMBRE_CLIENTE[$cod] ?? Obligaciones::nombre($cod)) . ($o['periodo'] ? "\n" . Obligaciones::etiquetaPeriodo($o['periodo']) : ''),
                $importe === '' ? (in_array($estado, ['Pendiente', 'Vencido sin presentar'], true) ? 'A confirmar' : '-') : $importe, $o['fecha'] ? date('d/m/Y', strtotime($o['fecha'])) : '-', $estado];
        }
        // Cuotas de planes de facilidades de ARCA que vencen en el mes (se debitan el día 16)
        foreach (Planes::cuotasDelMes($clienteId, $venc->format('Ym')) as $q) {
            $est = ['pagada' => 'Pagado', 'impaga' => 'Impago'][$q['estado']] ?? 'Débito automático';
            $filas[] = ["Plan de pago ARCA {$q['nro_plan']}\ncuota {$q['cuota']} de {$q['total_cuotas']}", self::m((float)$q['total']), date('d/m/Y', strtotime($q['vencimiento'])), $est];
            if (!in_array($q['estado'], ['pagada', 'debitada'], true)) $total += (float)$q['total'];
            $liq += (float)$q['total'];
            if ($est !== 'Impago') $deb += (float)$q['total'];
            $hayMontos = true;
        }
        usort($filas, fn($a, $b) => strcmp(implode('/', array_reverse(explode('/', $a[2]))), implode('/', array_reverse(explode('/', $b[2])))));
        $mesV = self::MESES[(int)$venc->format('n')] . ' ' . $venc->format('Y');
        $txt1 = [];
        if (array_filter($filas, fn($f) => $f[1] === 'A confirmar')) $txt1[] = 'Los importes "A confirmar" todavía no fueron liquidados.';
        $fuentes = array_filter([$iva ? 'IVA según DDJJ' : null]);
        $sec[] = ['titulo' => 'LO QUE SE LIQUIDÓ ESTE MES', 'textos' => $txt1,
            'monto' => $hayMontos ? self::m($liq) : null,
            'head' => $filas ? ['Impuesto', 'Importe', 'Vencimiento', 'Estado'] : null, 'filas' => $filas, 'total' => null,
            'nota' => $fuentes ? implode(' · ', $fuentes) . ' · ' . self::etiquetaSync($sync['iva']) : null];
        if (!$filas) $sec[0]['textos'][] = "No hay vencimientos cargados para $mesV.";

        // 2) Saldos a favor
        $favor = [];
        if (!$mono && $ivaUlt) {
            if ((float)$ivaUlt['saldo'] < 0) $favor[] = ['IVA · saldo técnico', self::m(-(float)$ivaUlt['saldo'])];
            if ((float)($ivaUlt['saldo_libre'] ?? 0) > 0) $favor[] = ['IVA · libre disponibilidad', self::m((float)$ivaUlt['saldo_libre'])];
            if (!$favor) $favor[] = ['IVA', '-'];
        }
        // IIBB ARBA: saldo al cierre de la última DDJJ hasta el período del resumen (negativo = a favor del contribuyente)
        Arba::asegurarTablas();
        $arba = Db::one('SELECT periodo, saldo_cierre, registrado FROM iibb_ddjj WHERE cliente_id=? AND periodo<=? AND saldo_cierre IS NOT NULL ORDER BY periodo DESC LIMIT 1', [$clienteId, $periodo]);
        // Sólo si hay saldo a favor; si la DDJJ cerró a pagar o en 0, no se muestra
        if ($arba && (float)$arba['saldo_cierre'] >= 0) $arba = null;
        if ($arba) $favor[] = ['IIBB ARBA · saldo a favor' . "\n" . 'según DDJJ ' . Obligaciones::etiquetaPeriodo($arba['periodo']), self::m(-(float)$arba['saldo_cierre'])];
        $sct = Sct::ultima($clienteId);
        if ($sct['totales']['favor'] > 0) $favor[] = ['Saldos a favor en ARCA', self::m($sct['totales']['favor'])];
        $notas = array_filter([$ivaUlt ? 'DDJJ de IVA · ' . self::etiquetaSync($sync['iva']) : null,
            $arba ? 'DDJJ de ARBA · cargada el ' . date('d/m/Y', strtotime($arba['registrado'])) : null,
            $sct['totales']['favor'] > 0 ? 'Cuentas Tributarias · ' . self::etiquetaSync($sync['sct']) : null]);
        if ($favor) $sec[] = ['titulo' => 'SALDOS A FAVOR', 'textos' => ['Se descuentan de lo que haya que pagar en los próximos meses.'], 'monto' => null, 'head' => null, 'filas' => $favor, 'total' => null,
            'nota' => implode(' · ', $notas)];

        // 3) Tu actividad del mes (Mis Comprobantes)
        $ant = sprintf('%04d%02d', $mm === 1 ? $y - 1 : $y, $mm === 1 ? 12 : $mm - 1);
        $col = $mono ? 'signo*total' : 'signo*neto_gravado';
        $act = [];
        foreach (Db::all("SELECT DATE_FORMAT(fecha,'%Y%m') AS p, origen, SUM($col) AS v FROM mc_comprobantes
                          WHERE cliente_id=? AND DATE_FORMAT(fecha,'%Y%m') IN (?,?) GROUP BY p, origen", [$clienteId, $periodo, $ant]) as $r) {
            $act[$r['origen']][$r['p']] = (float)$r['v'];
        }
        $ivaA = self::ivaAnual($c);
        if ($ivaA && !$ivaA['hay_evo']) $ivaA = null;
        if ($act || $ivaA) {
            $fila = function (string $etq, string $o) use ($act, $periodo, $ant) {
                $a = $act[$o][$periodo] ?? null; $b = $act[$o][$ant] ?? null;
                return [$etq, $a === null ? '-' : self::m($a), $b === null ? '-' : self::m($b),
                    $a !== null && $b !== null && $b != 0.0 ? sprintf('%+.1f%%', ($a - $b) / abs($b) * 100) : '-'];
            };
            $sufijo = $mono ? '' : ' (sin IVA)';
            // Responsables inscriptos: la actividad del mes va junto con la evolución de IVA de 12 meses
            $sec[] = ['titulo' => $ivaA ? 'ACTIVIDAD DEL MES Y EVOLUCIÓN DE IVA' : 'TU ACTIVIDAD DEL MES', 'textos' => [], 'monto' => null,
                'head' => $act ? ['', 'Este mes', 'Mes anterior', 'Variación'] : null,
                'filas' => $act ? [$fila('Ventas' . $sufijo, 'emitido'), $fila('Compras' . $sufijo, 'recibido')] : [], 'total' => null,
                'nota' => $act ? 'Comprobantes · ' . self::etiquetaSync($sync['comprobantes']) : null, 'iva' => $ivaA];
        }

        // 4) Deudas con ARCA: Cuentas Tributarias + saldo de los planes de facilidades (la deuda que pasa a un plan sale del SCT)
        $planesDeuda = array_values(array_filter(Planes::delCliente($clienteId), fn($pl) => !$pl['sin_cronograma'] && $pl['saldo_pendiente'] > 0));
        if ($sct['fecha'] || $planesDeuda) {
            $fsct = $sct['fecha'] ? date('d/m/Y', strtotime($sct['fecha'])) : null;
            // Comparación con el mes anterior (último SCT de cada mes)
            $compara = null;
            $evo = $sct['fecha'] ? Sct::evolucion($clienteId, 2) : [];
            if (count($evo) === 2 && $evo[1]['var'] !== null) {
                $a = $evo[0]; $v = $evo[1]['var'];
                $compara = 'Comparando el ' . date('d/m/Y', strtotime($a['fecha'])) . ' vs. el ' . date('d/m/Y', strtotime($evo[1]['fecha'])) . ', '
                    . (abs($v) < 0.01 ? 'la deuda en Cuentas Tributarias no cambió.' : 'la deuda en Cuentas Tributarias ' . ($v < 0 ? 'bajó ' : 'subió ') . self::m(abs($v))
                    . ($evo[1]['var_pct'] !== null ? ' (' . number_format(abs($evo[1]['var_pct']), 1, ',', '.') . '%)' : '') . '.');
            }
            $grupos = [];
            foreach ($sct['filas'] as $r) {
                if ((float)$r['deuda'] + (float)$r['int_resarcitorio'] + (float)$r['int_punitorio'] <= 0) continue;
                $k = trim(preg_replace('/^\d+\s*-\s*/', '', (string)$r['impuesto']));
                $g = &$grupos[$k];
                $g ??= ['per' => [], 'cap' => 0.0, 'res' => 0.0, 'pun' => 0.0];
                if ($r['periodo']) $g['per'][] = (string)$r['periodo'];
                $g['cap'] += (float)$r['deuda']; $g['res'] += (float)$r['int_resarcitorio']; $g['pun'] += (float)$r['int_punitorio'];
                unset($g);
            }
            $filasD = []; $tot = [0.0, 0.0, 0.0];
            foreach ($grupos as $imp => $g) {
                $pers = array_values(array_unique($g['per'])); sort($pers);
                $n = count($pers);
                $rango = $n ? "\n" . $n . ($n === 1 ? ' período: ' . self::etqPeriodo($pers[0]) : ' períodos: ' . self::etqPeriodo($pers[0]) . ' a ' . self::etqPeriodo($pers[$n - 1])) : '';
                $nom = preg_replace_callback('/\b(Iva|Arba|Afip|Arca|Sicore|Suss)\b/u', fn($m) => mb_strtoupper($m[1]), mb_convert_case(mb_strtolower($imp), MB_CASE_TITLE));
                $filasD[] = [$nom . $rango,
                    $g['cap'] ? self::m($g['cap']) : '-', $g['res'] ? self::m($g['res']) : '-', $g['pun'] ? self::m($g['pun']) : '-', self::m($g['cap'] + $g['res'] + $g['pun'])];
                $tot[0] += $g['cap']; $tot[1] += $g['res']; $tot[2] += $g['pun'];
            }
            usort($filasD, fn($a, $b) => Planilla::num($b[4]) <=> Planilla::num($a[4]));
            $tSct = array_sum($tot);
            $tPl = 0.0;
            foreach ($planesDeuda as $pl) {
                $intF = max(0, $pl['saldo_pendiente'] - $pl['capital_pendiente']);
                $filasD[] = ["Plan de facilidades {$pl['nro_plan']}\n" . $pl['pendientes'] . ($pl['pendientes'] === 1 ? ' cuota pendiente' : ' cuotas pendientes') . ($pl['impagas'] ? ' (' . count($pl['impagas']) . ' impaga' . (count($pl['impagas']) > 1 ? 's' : '') . ')' : ''),
                    self::m($pl['capital_pendiente']), $intF ? self::m($intF) : '-', '-', self::m($pl['saldo_pendiente'])];
                $tot[0] += $pl['capital_pendiente']; $tot[1] += $intF; $tPl += $pl['saldo_pendiente'];
            }
            $tt = $tSct + $tPl;
            $notaD = trim(($fsct ? 'Cuentas Tributarias · ' . self::etiquetaSync($sync['sct']) : '') . ($planesDeuda ? ($fsct ? ' · ' : '') . 'planes según Mis Facilidades' : ''));
            if ($filasD) {
                if ($planesDeuda && $tSct > 0) $txt = 'Tenés deudas con ARCA por ' . self::m($tt) . ': ' . self::m($tSct) . " en Cuentas Tributarias al $fsct (incluye intereses) y " . self::m($tPl) . ' en planes de facilidades.';
                elseif ($planesDeuda) $txt = ($fsct ? "Según ARCA al $fsct no tenés deudas fuera de los planes. " : '') . 'Te quedan ' . self::m($tPl) . ' por pagar en planes de facilidades.';
                else $txt = "Según ARCA al $fsct, tenés deudas por " . self::m($tt) . ' (incluye intereses). Te recomendamos regularizarlas: consultanos cómo.';
                $sec[] = ['titulo' => 'DEUDAS CON ARCA', 'textos' => array_values(array_filter([$txt, $compara])),
                    'monto' => null, 'head' => ['Impuesto y períodos adeudados', 'Capital', 'Intereses', 'Int. punitorios', 'Total'],
                    'filas' => $filasD, 'total' => ['Total', self::m($tot[0]), self::m($tot[1]), self::m($tot[2]), self::m($tt)],
                    'nota' => $notaD];
            } else {
                $sec[] = ['titulo' => 'DEUDAS CON ARCA', 'textos' => array_values(array_filter(["Según ARCA al $fsct, no tenés deudas.", $compara])), 'monto' => null, 'head' => null, 'filas' => [], 'total' => null,
                    'nota' => $notaD];
            }
        }

        // Planes de facilidades de ARCA (Mis Facilidades)
        $todosPl = Planes::delCliente($clienteId);
        $planes = array_values(array_filter($todosPl, fn($pl) => !$pl['sin_cronograma'] && $pl['pendientes'] > 0));
        // Planes que terminaron en el mes del reporte (última cuota pagada / debitada en el período): se muestran como finalizados
        $finPl = array_values(array_filter($todosPl, function ($pl) use ($periodo) {
            if ($pl['sin_cronograma'] || $pl['pendientes'] > 0) return false;
            $fin = max(array_filter([(string)$pl['ultima'], ...array_map(fn($x) => (string)($x['fecha'] ?? ''), $pl['pagos_lista'])]) ?: ['']);
            return $fin !== '' && date('Ym', strtotime($fin)) === $periodo;
        }));
        if ($planes || $finPl) {
            $filasPl = [];
            foreach ($planes as $pl) {
                $px = $pl['proxima'];
                $filasPl[] = ["Plan {$pl['nro_plan']}" . ($pl['fecha_consolidacion'] ? "\nconsolidado el " . date('d/m/Y', strtotime($pl['fecha_consolidacion'])) : ''),
                    $pl['pagadas'] . ' de ' . $pl['cuotas'],
                    $px ? date('d/m/Y', strtotime($px['vencimiento'])) . " (n° {$px['cuota']})" : '-',
                    $px ? self::m((float)$px['total']) : '-',
                    self::m($pl['saldo_pendiente'])];
            }
            foreach ($finPl as $pl) {
                $filasPl[] = ["Plan {$pl['nro_plan']}" . ($pl['fecha_consolidacion'] ? "\nconsolidado el " . date('d/m/Y', strtotime($pl['fecha_consolidacion'])) : ''),
                    $pl['pagadas'] . ' de ' . $pl['cuotas'], 'Finalizado', '-', self::m(0)];
            }
            $totPl = array_sum(array_column($planes, 'saldo_pendiente'));
            $txPl = $planes ? ['Las cuotas se debitan de tu cuenta el día 16 de cada mes. Si el débito no se hace, se puede pagar hasta el 26 con un pequeño interés.'] : [];
            foreach ($finPl as $pl) $txPl[] = "Plan {$pl['nro_plan']}: finalizado este mes. Se pagaron las {$pl['cuotas']} cuotas y no queda saldo pendiente.";
            foreach ($planes as $pl) if ($pl['impagas']) {
                $txPl[] = "Plan {$pl['nro_plan']}: " . (count($pl['impagas']) === 1 ? 'la cuota ' . $pl['impagas'][0]['cuota'] . ' figura impaga' : 'las cuotas ' . implode(', ', array_column($pl['impagas'], 'cuota')) . ' figuran impagas')
                    . '. Consultanos cómo regularizarla' . (count($pl['impagas']) > 1 ? 's' : '') . ' para no perder el plan.';
            }
            $sec[] = ['titulo' => 'PLANES DE PAGO ARCA', 'textos' => $txPl,
                'monto' => null, 'head' => ['Plan', 'Cuotas pagas', 'Próxima cuota', 'Importe', 'Saldo pendiente'], 'filas' => $filasPl,
                'total' => count($planes) + count($finPl) > 1 ? ['Total', '', '', '', self::m($totPl)] : null,
                'nota' => 'Mis Facilidades de ARCA' . (array_filter([...$planes, ...$finPl], fn($pl) => $pl['con_pagos']) ? ' · pagos según el detalle de pagos del plan' : ' · las cuotas vencidas se toman como debitadas')];
        }

        // Deudas con ARBA (Ingresos Brutos), según el último Aviso de Deudas
        $av = Arba::ultimoAviso($clienteId);
        if ($av) {
            $fav = date('d/m/Y', strtotime($av['fecha']));
            $deben = array_values(array_filter($av['filas'], fn($f) => (float)$f['saldo'] > 0));
            if ((float)$av['total'] > 0) {
                $filasA = []; $cap = 0.0; $tot = 0.0;
                foreach ($deben as $f) {
                    $act = (float)($f['deuda_actualizada'] ?? $f['saldo']);
                    $filasA[] = ["Ingresos Brutos\nperíodo " . self::etqPeriodo($f['periodo']), self::m((float)$f['saldo']), $act > (float)$f['saldo'] ? self::m($act - (float)$f['saldo']) : '-', self::m($act)];
                    $cap += (float)$f['saldo']; $tot += $act;
                }
                $otros = (float)$av['total'] - $tot;
                if ($otros > 0.01) { $filasA[] = ['Planes de pago y multas', '-', '-', self::m($otros)]; $tot += $otros; }
                $sec[] = ['titulo' => 'DEUDAS CON ARBA', 'textos' => ["Según ARBA al $fav, tenés deudas de Ingresos Brutos por " . self::m((float)$av['total']) . ' (incluye recargos).'],
                    'monto' => null, 'head' => ['Impuesto y período adeudado', 'Capital', 'Recargos', 'Total'],
                    'filas' => $filasA, 'total' => ['Total', self::m($cap), $tot - $cap > 0.01 ? self::m($tot - $cap) : '-', self::m((float)$av['total'])],
                    'nota' => 'Aviso de deudas de ARBA al ' . $fav];
            } else {
                $sec[] = ['titulo' => 'DEUDAS CON ARBA', 'textos' => ["Según ARBA al $fav, no tenés deudas de Ingresos Brutos."], 'monto' => null, 'head' => null, 'filas' => [], 'total' => null,
                    'nota' => 'Aviso de deudas de ARBA al ' . $fav];
            }
        }

        // Secciones fijas: si no hay datos, van igual con la leyenda
        $titulos = array_column($sec, 'titulo');
        foreach (['DEUDAS CON ARCA', 'DEUDAS CON ARBA', 'PLANES DE PAGO ARCA', 'PLANES DE PAGO ARBA'] as $t) {
            if (!in_array($t, $titulos, true)) $sec[] = ['titulo' => $t, 'textos' => ['Sin datos para mostrar.'], 'monto' => null, 'head' => null, 'filas' => [], 'total' => null, 'nota' => null];
        }

        // Orden del reporte: pagar, saldos a favor, actividad e IVA, deudas ARCA, deudas ARBA, planes ARCA, planes ARBA
        $ORDEN = ['LO QUE SE LIQUID' => 0, 'ESTE MES' => 0, 'SALDOS' => 1, 'ACTIVIDAD' => 2, 'TU ACTIVIDAD' => 2, 'DEUDAS CON ARCA' => 3, 'DEUDAS CON ARBA' => 4, 'PLANES DE PAGO ARCA' => 5, 'PLANES DE PAGO ARBA' => 6];
        $pos = function (array $x) use ($ORDEN) { foreach ($ORDEN as $k => $v) if (str_starts_with($x['titulo'], $k)) return $v; return 9; };
        $sec = array_map(fn($x, $i) => $x + ['_i' => $i], $sec, array_keys($sec));
        usort($sec, fn($a, $b) => [$pos($a), $a['_i']] <=> [$pos($b), $b['_i']]);
        $sec = array_map(function ($x) { unset($x['_i']); return $x; }, $sec);

        return [
            'titulo' => "RESUMEN IMPOSITIVO\nCIERRE DE " . mb_strtoupper($mesV),
            'nombre' => (string)$c['razon_social'],
            'cuit' => 'CUIT ' . substr($c['cuit'], 0, 2) . '-' . substr($c['cuit'], 2, 8) . '-' . substr($c['cuit'], 10),
            'secciones' => $sec,
            'pie' => 'Tablado Marquez · Estudio Contable · Montos en pesos. Ante cualquier duda, consultanos. · Preparado el ' . date('d/m/Y'),
            'periodo' => $periodo, 'recibido' => date('Y-m-d H:i:s'), 'fuente' => 'dashboard',
        ];
    }

    /** Saldo pendiente de los planes de facilidades del cliente (lo que sigue debiendo en planes). */
    public static function saldoPlanes(int $clienteId): float
    {
        return round(array_sum(array_map(fn($pl) => $pl['sin_cronograma'] ? 0 : $pl['saldo_pendiente'], Planes::delCliente($clienteId))), 2);
    }

    /**
     * Monotributistas: deuda en Cuentas Tributarias, tope de la categoría, facturado de 12 meses y
     * la evolución mensual de ventas y compras. Lo usan la página "Mi situación fiscal" y su PDF. null si no es monotributista.
     */
    public static function monotributo(array $c): ?array
    {
        $mono = Comprobantes::controlMonotributo($c);
        if (!$mono) return null;
        $id = (int)$c['id'];
        $fact12 = (float)(Db::one("SELECT COALESCE(SUM(signo*total),0) AS t FROM mc_comprobantes WHERE cliente_id=? AND origen='emitido' AND fecha > DATE_SUB(CURDATE(), INTERVAL 12 MONTH)", [$id])['t'] ?? 0);
        $mesC = [1 => 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        $evo = [];
        foreach (Db::all("SELECT DATE_FORMAT(fecha,'%Y-%m') AS mes, origen, SUM(signo*total) AS v FROM mc_comprobantes
                          WHERE cliente_id=? AND fecha >= DATE_SUB(DATE_FORMAT(CURDATE(),'%Y-%m-01'), INTERVAL 11 MONTH) GROUP BY mes, origen", [$id]) as $x)
            $evo[$x['mes']][$x['origen']] = (float)$x['v'];
        $serie = [];
        $ini = new \DateTimeImmutable('first day of this month');
        for ($k = 11; $k >= 0; $k--) {
            $d = $ini->modify("-$k month"); $key = $d->format('Y-m');
            $serie[] = ['etq' => $mesC[(int)$d->format('n')], 'anio' => $d->format('y'), 'tip' => $mesC[(int)$d->format('n')] . ' ' . $d->format('Y'),
                        'v' => max(0, $evo[$key]['emitido'] ?? 0), 'c' => max(0, $evo[$key]['recibido'] ?? 0)];
        }
        return ['mono' => $mono, 'sct' => Sct::ultima($id), 'planes' => self::saldoPlanes($id), 'fact12' => $fact12, 'serie' => $serie,
                'hay_evo' => array_sum(array_column($serie, 'v')) + array_sum(array_column($serie, 'c')) > 0];
    }

    /**
     * Evolución de IVA de los últimos 12 períodos (DDJJ de Portal IVA): débito y crédito fiscal por mes,
     * IVA a pagar del año y saldo técnico a favor de la última DDJJ. null si no es responsable inscripto o no hay DDJJ.
     */
    public static function ivaAnual(array $c): ?array
    {
        if (str_starts_with((string)$c['condicion_iva'], 'Monotributo')) return null;
        if (!Db::one("SHOW TABLES LIKE 'portal_iva_periodos'")) return null;
        $id = (int)$c['id'];
        $mesC = [1 => 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        $ini = new \DateTimeImmutable('first day of this month');
        $desde = $ini->modify('-12 month')->format('Ym'); $hasta = $ini->modify('-1 month')->format('Ym');
        $dj = [];
        foreach (Db::all('SELECT periodo, debito, credito, saldo, saldo_a_pagar, saldo_libre FROM portal_iva_periodos WHERE cliente_id=? AND periodo BETWEEN ? AND ? ORDER BY periodo', [$id, $desde, $hasta]) as $x)
            $dj[$x['periodo']] = $x;
        if (!$dj) return null;
        $serie = [];
        for ($k = 12; $k >= 1; $k--) {
            $d = $ini->modify("-$k month"); $per = $d->format('Ym'); $x = $dj[$per] ?? null;
            $serie[] = ['etq' => $mesC[(int)$d->format('n')], 'anio' => $d->format('y'), 'tip' => $mesC[(int)$d->format('n')] . ' ' . $d->format('Y'),
                        'v' => max(0, (float)($x['debito'] ?? 0)), 'c' => max(0, (float)($x['credito'] ?? 0)),
                        'pagar' => max(0, (float)($x['saldo_a_pagar'] ?? 0)), 'dj' => $x !== null];
        }
        $ult = end($dj);
        return [
            'serie' => $serie,
            'debito' => array_sum(array_column($serie, 'v')),
            'credito' => array_sum(array_column($serie, 'c')),
            'pagar' => array_sum(array_column($serie, 'pagar')),
            'favor' => max(0, -(float)$ult['saldo']),              // saldo técnico a favor de la última DDJJ
            'libre' => max(0, (float)($ult['saldo_libre'] ?? 0)),  // saldo de libre disponibilidad
            'ultimo' => (string)array_key_last($dj),
            'presentadas' => count($dj),
            'hay_evo' => array_sum(array_column($serie, 'v')) + array_sum(array_column($serie, 'c')) > 0,
        ];
    }
}
