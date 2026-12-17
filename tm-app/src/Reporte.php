<?php
declare(strict_types=1);

namespace TM;

/** Reporte PDF de situación fiscal de un cliente. */
final class Reporte
{
    private const M = 30;            // margen
    private const NAVY = '#13283f';
    private const AZUL = '#3a78b5';
    private const CLARO = '#e9f0f8';
    private const HEAD = '#edf2f8';
    private const GRIS = '#4f5e6e';
    private const ROJO = '#b5291e';
    private const TXT = '#1d2733';
    private const MESES = ['', 'ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

    private Pdf $pdf;
    private float $y = 0;
    private array $c;

    public static function generar(int $clienteId): array
    {
        Padron::asegurarColumnas();
        Comprobantes::asegurarTablas();
        $c = Db::one('SELECT * FROM clientes WHERE id=?', [$clienteId]);
        if (!$c) throw new \RuntimeException('Cliente inexistente');
        $r = new self();
        $r->c = $c;
        $r->pdf = new Pdf();
        $r->construir();
        $nombre = trim(preg_replace('/[^A-Za-z0-9 ,.\-]+/', '', (string)iconv('UTF-8', 'ASCII//TRANSLIT', 'Reporte detallado - ' . $c['razon_social'] . ' - ' . date('d-m-Y')))) . '.pdf';
        return ['nombre' => $nombre, 'pdf' => $r->pdf->output(), 'cliente' => $c];
    }

    private static function money(?float $v): string
    {
        return $v === null ? '-' : '$ ' . number_format($v, 2, ',', '.');
    }

    private function nuevaPagina(): void
    {
        $this->pdf->addPage();
        $p = $this->pdf;
        $logo = __DIR__ . '/../assets/logo-reporte.jpg';
        if (is_file($logo)) $p->jpeg(self::M, 30, 150, (string)file_get_contents($logo));
        $p->text(Pdf::W - self::M, 44, 'REPORTE DETALLADO', 8.5, true, self::GRIS, 'R');
        $p->text(Pdf::W - self::M, 55, self::MESES[(int)date('n')] . ' ' . date('Y'), 8.5, true, self::GRIS, 'R');
        $p->rect(self::M, 76, Pdf::W - 2 * self::M, 2.2, self::AZUL);
        $this->y = 100;
    }

    private function espacio(float $h): void
    {
        if ($this->y + $h > Pdf::H - 40) $this->nuevaPagina();
    }

    private function titulo(string $t): void
    {
        // título + encabezado de tabla + un par de filas: si no entran, la sección empieza en la hoja siguiente
        $this->espacio(120);
        $p = $this->pdf;
        $this->y += 10;
        $p->rect(self::M, $this->y, Pdf::W - 2 * self::M, 20, self::NAVY);
        $p->rect(self::M, $this->y, 2.6, 20, self::AZUL);
        $p->text(self::M + 7, $this->y + 13.4, mb_strtoupper($t), 8.3, true, '#ffffff');
        $this->y += 34;
    }

    /** Tabla: $cols = [[titulo, ancho, 'L'|'R'], ...]; $rows = [[valores...], ...]; $rojo = callback(fila, idxCol) => bool */
    private function tabla(array $cols, array $rows, ?callable $rojo = null, ?array $total = null, float $fs = 9): void
    {
        $p = $this->pdf;
        $x0 = self::M;
        // Las columnas ocupan todo el ancho útil
        $sum = array_sum(array_column($cols, 1));
        $k = (Pdf::W - 2 * self::M - 8) / max(1, $sum);
        foreach ($cols as &$cc) $cc[1] *= $k;
        unset($cc);
        $head = function () use ($p, $cols, $x0) {
            $p->rect($x0, $this->y - 11, Pdf::W - 2 * self::M, 17, self::HEAD);
            $p->line($x0, $this->y + 6, Pdf::W - self::M, $this->y + 6, self::AZUL, 0.8);
            $x = $x0 + 4;
            foreach ($cols as [$t, $w, $al]) {
                $p->text($al === 'R' ? $x + $w - 12 : $x, $this->y + 0.5, $t, 7.5, true, self::GRIS, $al);
                $x += $w;
            }
            $this->y += 19;
        };
        $this->espacio(40);
        $head();
        $todas = $rows;
        if ($total) $todas[] = $total;
        foreach ($todas as $ri => $row) {
            if ($this->y + 16 > Pdf::H - 40) { $this->nuevaPagina(); $head(); }
            $esTotal = $total && $ri === count($todas) - 1;
            if ($esTotal) {
                $this->y += 3;
                $p->rect($x0, $this->y - 12, Pdf::W - 2 * self::M, 19, '#f7f9fb');
                $p->line($x0, $this->y - 12, Pdf::W - self::M, $this->y - 12, self::NAVY, 1.8);
            }
            $x = $x0 + 4;
            foreach ($cols as $i => [$t, $w, $al]) {
                $v = $p->fit((string)($row[$i] ?? ''), $w - 14, $fs, $esTotal);
                $color = ($rojo && $rojo($row, $i)) ? self::ROJO : ($esTotal && $i === 0 ? self::NAVY : self::TXT);
                $p->text($al === 'R' ? $x + $w - 12 : $x, $this->y, $v, $fs, $esTotal, $color, $al);
                $x += $w;
            }
            $this->y += 6;
            if (!$esTotal) $p->line($x0, $this->y, Pdf::W - self::M, $this->y, '#e3e7ec');
            $this->y += 10;
        }
        $this->y += 4;
    }

    /** Fecha de la última importación, a la derecha dentro de la barra de la sección. */
    private function stamp(string $t): void
    {
        $this->pdf->text(Pdf::W - self::M - 7, $this->y - 20.6, $t, 7.2, false, '#c9d6e6', 'R');
    }

    private function nota(string $t): void
    {
        $this->espacio(30);
        $this->y = $this->pdf->paragraph(self::M, $this->y, Pdf::W - 2 * self::M, $t, 7.6, self::GRIS);
        $this->y += 4;
    }

    private function pagos(int $cid): void
    {
        $pag = Pagos::delCliente($cid);
        $pend = Veps::sinPago(365, $cid);
        $etq = fn($cod, $per) => $cod ? Obligaciones::corto($cod) . ($per ? ' ' . Obligaciones::etiquetaPeriodo((string)$per) : '') : '';
        $this->titulo('Pagos · último año (ARCA y ARBA)');
        $stamp = [];
        if ($u = Veps::ultimaImportacion()) $stamp[] = 'ARCA: consulta de VEPs del ' . date('d/m/Y', strtotime($u));
        if ($av = Arba::ultimoAviso($cid)) $stamp[] = 'ARBA: aviso de deudas al ' . date('d/m/Y', strtotime($av['fecha']));
        if ($stamp) $this->stamp(implode(' · ', $stamp));
        if (!$pag) { $this->nota('Sin pagos registrados en el último año.'); }
        else {
            $rows = []; $tot = 0.0;
            foreach ($pag as $pg) {
                $cub = ($pg['tipo'] ?? '') === 'cubierto';
                if (!$cub) $tot += (float)$pg['importe'];
                $rows[] = [$pg['organismo'], $etq($pg['codigo'], $pg['periodo']) ?: (string)($pg['descripcion'] ?? ''),
                    $pg['fecha'] ? date('d/m/Y', strtotime($pg['fecha'])) : '-',
                    $pg['comprobante'],
                    $cub ? 'Sin pago' : self::money((float)$pg['importe']) . (($pg['tipo'] ?? '') === 'creditos' ? ' *' : ''),
                    $pg['saldo'] ? 'Debe ' . self::money((float)$pg['saldo']) : ($cub ? 'Cubierto (ret./saldo)' : (string)($pg['medio'] ?? ($pg['organismo'] === 'ARBA' ? 'Cta. cte. ARBA' : '-')))];
            }
            $this->tabla([['Org.', 40, 'L'], ['Impuesto', 140, 'L'], ['Fecha pago', 62, 'L'], ['Comprobante', 122, 'L'], ['Importe', 84, 'R'], ['Medio / situación', 92, 'L']],
                $rows, fn($r, $i) => $i === 5 && str_starts_with($r[5], 'Debe'), ['Total', '', '', '', self::money($tot), ''], 8.2);
            $this->nota('ARCA: VEP pagados según la consulta de VEPs. ARBA: lo imputado a cada período de Ingresos Brutos según el estado de cuenta del último aviso de deudas, menos retenciones, percepciones y saldo a favor de la DDJJ (ARBA no informa la fecha del pago: se toma lo imputado al ' . ($av ? date('d/m/Y', strtotime($av['fecha'])) : 'último aviso') . ').'
                . (array_filter($pag, fn($x) => ($x['tipo'] ?? '') === 'creditos') ? ' * Sin DDJJ cargada: el importe incluye retenciones y percepciones.' : ''));
        }
        if ($pend) {
            $this->espacio(50);
            $this->pdf->text(self::M, $this->y + 4, 'VEP y boletas emitidos sin pago registrado', 9, true, self::NAVY);
            $this->y += 18;
            $rows = [];
            foreach ($pend as $e) {
                $sit = ($e['verif'] ?? null) === 'impago' ? 'Impago según ARBA al ' . date('d/m/Y', strtotime($e['verif_fecha']))
                    : (in_array($e['codigo'], ['IIBB_ARBA', 'ARBA_ANUAL'], true) ? 'Sin aviso de deudas posterior' : 'Sin pago en la consulta de VEPs');
                $rows[] = [$e['fecha'] ? date('d/m/Y', strtotime($e['fecha'])) : '-', $etq($e['codigo'], $e['periodo']), (string)($e['nro_vep'] ?? '-'), self::money($e['importe'] !== null ? (float)$e['importe'] : null), $sit];
            }
            $this->tabla([['Emitido', 58, 'L'], ['Impuesto', 130, 'L'], ['VEP / boleta', 110, 'L'], ['Importe', 84, 'R'], ['Situación', 158, 'L']],
                $rows, fn($r, $i) => $i === 4 && str_starts_with($r[4], 'Impago'), null, 8.2);
        }
    }

    private function convenio(int $cid): void
    {
        ConvenioMultilateral::asegurarTablasDdjj();
        $p = $this->pdf;
        $per = fn(string $x) => substr($x, 4, 2) . '/' . substr($x, 0, 4);
        $jur = fn($k) => ConvenioMultilateral::JURISDICCIONES[(string)$k] ?? (string)$k;
        $dj = Db::all('SELECT * FROM cm_ddjj WHERE cliente_id=? ORDER BY periodo DESC LIMIT 12', [$cid]);
        $cfg = ConvenioMultilateral::vigente($cid, $dj[0]['periodo'] ?? null);

        $this->titulo('IIBB Convenio Multilateral · DDJJ CM03 presentadas');
        if ($cfg) $this->stamp((ConvenioMultilateral::REGIMENES[$cfg['regimen']] ?? $cfg['regimen']) . ($cfg['sede'] ? ' · sede ' . $jur($cfg['sede']) : ''));
        if (!$dj) { $this->nota('Todavía no hay DDJJ CM03 cargadas.'); return; }

        $jj = [];
        foreach (Db::all('SELECT * FROM cm_ddjj_jur WHERE cliente_id=? AND periodo IN (' . implode(',', array_fill(0, count($dj), '?')) . ') ORDER BY jurisdiccion', array_merge([$cid], array_column($dj, 'periodo'))) as $x)
            $jj[$x['periodo']][] = $x;
        $sum = fn(string $pe, string $k) => array_sum(array_map(fn($x) => (float)$x[$k], $jj[$pe] ?? []));
        $rows = [];
        foreach ($dj as $d) {
            $pe = $d['periodo'];
            $pag = $d['total_pagar'] !== null ? (float)$d['total_pagar'] : $sum($pe, 'pagar');
            $fav = $sum($pe, 'favor_contrib');
            $rows[] = [$per($pe), $d['presentada'] ? date('d/m/Y', strtotime($d['presentada'])) : '-', self::money($sum($pe, 'determinado')),
                $sum($pe, 'restan') > 0 ? self::money($sum($pe, 'restan')) : '-', $fav > 0.005 ? self::money($fav) : '-', $pag > 0.005 ? self::money($pag) : '-'];
        }
        $this->tabla([['Período', 50, 'L'], ['Presentada', 65, 'L'], ['Impuesto determinado', 105, 'R'], ['Valores que restan', 100, 'R'], ['A favor', 90, 'R'], ['A pagar', 95, 'R']],
            $rows, fn($r, $i) => $i === 5 && $r[5] !== '-');

        // Última DDJJ, por jurisdicción (con el coeficiente vigente)
        $ult = $dj[0]['periodo'];
        $coef = [];
        foreach ($cfg['jurisdicciones'] ?? [] as $x) $coef[(string)$x['jurisdiccion']] = $x;
        $this->espacio(60);
        $p->text(self::M, $this->y + 4, 'Por jurisdicción · DDJJ ' . $per($ult), 9, true, self::NAVY);
        $this->y += 18;
        $rows = [];
        foreach ($jj[$ult] ?? [] as $x) {
            $k = (string)$x['jurisdiccion'];
            $cf = isset($coef[$k]) && (float)$coef[$k]['coeficiente'] > 0 ? number_format((float)$coef[$k]['coeficiente'], 4, ',', '.') : '-';
            $al = isset($coef[$k]) && $coef[$k]['alicuota'] !== null ? rtrim(rtrim(number_format((float)$coef[$k]['alicuota'], 2, ',', '.'), '0'), ',') . '%' : '-';
            $rows[] = [$jur($k), $cf, $al, self::money((float)$x['determinado']), (float)$x['restan'] > 0 ? self::money((float)$x['restan']) : '-',
                (float)$x['pagar'] > 0.005 ? self::money((float)$x['pagar']) . ' a pagar' : ((float)$x['favor_contrib'] > 0.005 ? self::money((float)$x['favor_contrib']) . ' a favor' : 'sin saldo')];
        }
        $this->tabla([['Jurisdicción', 110, 'L'], ['Coeficiente', 60, 'R'], ['Alícuota', 50, 'R'], ['Determinado', 90, 'R'], ['Valores que restan', 95, 'R'], ['Saldo', 100, 'R']],
            $rows, fn($r, $i) => $i === 5 && str_ends_with($r[5], 'a pagar'));
        $this->nota('Según las DDJJ CM03 presentadas. Valores que restan: retenciones, percepciones, recaudaciones bancarias y saldo a favor anterior. El saldo a favor de cada jurisdicción se toma en la DDJJ del mes siguiente.');
    }

    private function construir(): void
    {
        $c = $this->c;
        $p = $this->pdf;
        $this->nuevaPagina();

        // Datos del cliente
        $p->text(self::M, $this->y + 2, $c['razon_social'], 16, true, self::NAVY);
        $this->y += 16;
        $cuit = preg_replace('/^(\d{2})(\d{8})(\d)$/', '$1-$2-$3', $c['cuit']);
        $p->text(self::M, $this->y, 'CUIT ' . $cuit . (!empty($c['condicion_iva']) ? '  ·  ' . $c['condicion_iva'] : ''), 9, false, self::GRIS);
        $this->y += 16;
        foreach ([['Domicilio fiscal', $c['domicilio_fiscal'] ?? null], ['Actividad principal', $c['actividad'] ?? null],
                  ['Impuestos inscriptos', implode(' · ', json_decode((string)($c['impuestos'] ?? ''), true) ?: [])]] as [$k, $v]) {
            if (!$v) continue;
            $p->text(self::M, $this->y, $k . ':', 8.3, true, self::GRIS);
            $this->y = $p->paragraph(self::M + 110, $this->y, Pdf::W - 2 * self::M - 110, (string)$v, 8.3, self::TXT);
            $this->y += 2;
        }

        // Vencimientos del mes (seguimiento del dashboard)
        Obligaciones::asegurarTablas();
        $obl = Obligaciones::delMes((int)date('Y'), (int)date('n'), (int)$c['id']);
        if ($obl) {
            $this->titulo('Vencimientos de ' . mb_strtolower(self::MESES[(int)date('n')]) . ' ' . date('Y'));
            $pend = 0.0;
            foreach ($obl as $o) if (Obligaciones::pendientePago($o)) $pend += (float)$o['importe'];
            if ($pend > 0) {
                $p->rect(self::M, $this->y - 14, Pdf::W - 2 * self::M, 40, self::CLARO);
                $p->rect(self::M, $this->y - 14, 2.6, 40, self::AZUL);
                $p->text(Pdf::W / 2, $this->y - 1, 'PENDIENTE DE PAGO EN EL MES', 7.5, true, self::GRIS, 'C');
                $p->text(Pdf::W / 2, $this->y + 18, self::money($pend), 17, true, self::NAVY, 'C');
                $this->y += 42;
            }
            $est = ['cumplida' => 'Cumplido', 'vencida' => 'Vencido', 'proxima' => 'Por vencer', 'pendiente' => 'En fecha', 'sin_fecha' => 'Sin fecha', 'programado' => 'Débito automático'];
            $this->tabla([['Impuesto', 170, 'L'], ['Período', 80, 'L'], ['Vence', 65, 'L'], ['Importe', 85, 'R'], ['Estado', 115, 'L']],
                array_map(fn($o) => [Obligaciones::nombre($o['codigo']), Obligaciones::etiquetaPeriodo($o['periodo']), $o['fecha'] ? date('d/m/Y', strtotime($o['fecha'])) : '-',
                    $o['importe'] === null ? '-' : ((float)$o['importe'] > 0 ? self::money((float)$o['importe']) : 'Sin pago'),
                    $o['estado'] === 'cumplida' ? (Obligaciones::esPago($o['codigo']) ? ((($o['verif'] ?? null) === 'pagado' || ($o['verif_fuente'] ?? null) === 'vep') ? 'Pagado' : 'VEP emitido') : 'Presentado') : $est[$o['estado']]], $obl),
                fn($r, $i) => $i === 4 && $r[4] === 'Vencido');
        }

        // Domicilio Fiscal Electrónico (solo si el módulo está prendido)
        $dfe = !modulo_dfe() ? null : Db::all('SELECT * FROM dfe_comunicaciones WHERE cliente_id=? AND fecha_publicacion >= DATE_SUB(NOW(), INTERVAL 90 DAY)
                        ORDER BY revisada_en IS NULL DESC, fecha_publicacion DESC LIMIT 15', [$c['id']]);
        if ($dfe === null) {
            // módulo apagado: no va la sección
        } elseif ($dfe) {
            $this->titulo('Domicilio Fiscal Electrónico (últimos 90 días)');
            $rows = array_map(fn($d) => [
                $d['fecha_publicacion'] ? date('d/m/Y', strtotime($d['fecha_publicacion'])) : '',
                $d['sistema_publicador'] ?? '', $d['asunto'] ?? '',
                $d['fecha_vencimiento'] ? date('d/m/Y', strtotime($d['fecha_vencimiento'])) : '-',
                $d['revisada_en'] ? 'Revisada' : 'Pendiente',
            ], $dfe);
            $this->tabla([['Publicada', 62, 'L'], ['Organismo', 110, 'L'], ['Asunto', 223, 'L'], ['Vence', 60, 'L'], ['Estado', 60, 'L']],
                $rows, fn($r, $i) => $i === 4 && $r[4] === 'Pendiente');
        } else {
            $this->titulo('Domicilio Fiscal Electrónico (últimos 90 días)');
            $this->nota('Sin comunicaciones registradas en los últimos 90 días.');
        }

        // Facturación
        $mono = Comprobantes::controlMonotributo($c);
        $res = Comprobantes::resumenMensual((int)$c['id'], 12);
        $sync = Resumen::sincronizaciones((int)$c['id']);
        $this->titulo('Facturación · últimos 12 meses (Mis Comprobantes)');
        $this->stamp(Resumen::etiquetaSync($sync['comprobantes']));
        if ($mono) {
            $this->espacio(50);
            $boxW = (Pdf::W - 2 * self::M - 20) / 3;
            $pct = $mono['porcentaje'];
            $alerta = $mono['excluye'] || ($pct !== null && $pct >= 100);
            foreach ([
                ['Facturado 12 meses', self::money($mono['facturado']), false],
                ['Categoría · tope', ($mono['categoria'] ?? '?') . ' · ' . self::money($mono['tope'] ?: null), false],
                ['Uso del tope', $pct === null ? '-' : number_format($pct, 1, ',', '.') . ' %', $alerta],
            ] as $i => [$k, $v, $rojo]) {
                $x = self::M + $i * ($boxW + 10);
                $p->rect($x, $this->y - 10, $boxW, 38, self::CLARO);
                $p->rect($x, $this->y - 10, 2.6, 38, self::AZUL);
                $p->text($x + 8, $this->y + 2, $k, 7.5, true, self::GRIS);
                $p->text($x + 8, $this->y + 19, $p->fit($v, $boxW - 16, 11, true), 11, true, $rojo ? self::ROJO : self::NAVY);
            }
            $this->y += 42;
            $this->nota($mono['excluye'] ? 'La facturación supera el tope de la categoría K: riesgo de exclusión del régimen.'
                : 'Por facturación corresponde la categoría ' . $mono['corresponde'] . '. La recategorización también evalúa superficie, energía y alquileres.');

            $rows = [];
            $tv = $tc = 0.0;
            foreach ($res as $mes => $r) {
                $v = (float)($r['emitido']['total'] ?? 0); $cp = (float)($r['recibido']['total'] ?? 0); $d = $v - $cp;
                $tv += $v; $tc += $cp;
                $rows[] = [substr($mes, 5, 2) . '/' . substr($mes, 0, 4), self::money($v), self::money($cp), self::money($d),
                           $v != 0.0 ? number_format($d / $v * 100, 1, ',', '.') . ' %' : '-', $d < 0];
            }
            $dt = $tv - $tc;
            $total = ['Total', self::money($tv), self::money($tc), self::money($dt), $tv != 0.0 ? number_format($dt / $tv * 100, 1, ',', '.') . ' %' : '-', $dt < 0];
            if ($rows) {
                $this->tabla([['Mes', 70, 'L'], ['Ventas', 115, 'R'], ['Compras', 115, 'R'], ['Diferencia', 115, 'R'], ['Diferencia %', 100, 'R']],
                    $rows, fn($r, $i) => $i >= 3 && $r[5], $total);
                $this->nota('Montos totales de comprobantes; las notas de crédito restan. Diferencia % = (ventas - compras) / ventas.');
            }
        } elseif ($res) {
            $rows = [];
            $t = array_fill(0, 6, 0.0);
            $num = fn(?float $v) => $v === null ? '-' : number_format($v, 2, ',', '.');
            foreach ($res as $mes => $r) {
                $e = $r['emitido']; $rc = $r['recibido'];
                // Venta bruta = total sin IVA (neto gravado + no gravado + exento + otros tributos): bruta + IVA = total
                $vals = [$e ? (float)$e['total'] - (float)$e['iva'] : null, $e ? (float)$e['iva'] : null, $e ? (float)$e['total'] : null,
                         $rc ? (float)$rc['neto'] : null, $rc ? (float)$rc['iva'] : null, (float)($e['iva'] ?? 0) - (float)($rc['iva'] ?? 0)];
                foreach ($vals as $i => $v) $t[$i] += (float)$v;
                $rows[] = array_merge([substr($mes, 5, 2) . '/' . substr($mes, 0, 4)], array_map($num, $vals));
            }
            $total = array_merge(['Total'], array_map($num, $t));
            $this->tabla([['Mes', 58, 'L'], ['Venta bruta', 80, 'R'], ['IVA débito', 76, 'R'], ['Total ventas', 80, 'R'], ['Neto compras', 80, 'R'], ['IVA crédito', 76, 'R'], ['Débito - crédito', 80, 'R']], $rows, null, $total, 8.2);
            $this->nota('Importes en pesos. Venta bruta: ventas sin IVA (neto gravado, no gravado, exento y otros tributos); venta bruta + IVA = total ventas. Las notas de crédito restan. Débito - crédito es una estimación a partir de los comprobantes: no incluye retenciones, percepciones ni saldos de períodos anteriores.');
        }
        if (!$res) $this->nota('Sin comprobantes importados.');

        // Evolución de IVA (mismo gráfico que el resumen) - todos los que presentan IVA
        if (!$mono && !sin_ddjj_iva($c)) {
            $this->titulo('Evolución de IVA · últimos 12 meses');
            $iv = Resumen::ivaAnual($c);
            if ($iv && $iv['hay_evo']) {
                $this->espacio(200);
                $this->y = ResumenPdf::graficoIva($this->pdf, $this->y - 14, $iv);
            } else {
                $this->nota('Sin datos para mostrar: todavía no hay DDJJ de IVA importadas de los últimos 12 meses.');
            }
        }

        // DDJJ de IVA (Portal IVA) - solo responsables inscriptos
        if (!$mono && !sin_ddjj_iva($c)) {
            PortalIva::asegurarColumnas();
            $iva = Db::all('SELECT * FROM portal_iva_periodos WHERE cliente_id=? ORDER BY periodo DESC LIMIT 12', [$c['id']]);
            if ($iva) {
                $this->titulo('IVA · declaraciones juradas presentadas');
                $this->stamp(Resumen::etiquetaSync($sync['iva']));
                $rows = array_map(function ($p) {
                    $st = $p['saldo'] === null ? null : (float)$p['saldo'];
                    return [substr($p['periodo'], 4, 2) . '/' . substr($p['periodo'], 0, 4), (string)$p['estado'],
                        !empty($p['fecha_presentacion']) ? date('d/m/Y', strtotime($p['fecha_presentacion'])) : '-',
                        self::money($p['debito'] === null ? null : (float)$p['debito']), self::money($p['credito'] === null ? null : (float)$p['credito']),
                        $st === null ? '-' : ($st < 0 ? self::money(-$st) . ' a favor' : self::money($st)),
                        !empty($p['saldo_a_pagar']) && (float)$p['saldo_a_pagar'] > 0 ? self::money((float)$p['saldo_a_pagar']) : '-'];
                }, $iva);
                $this->tabla([['Período', 45, 'L'], ['Estado', 62, 'L'], ['Presentada', 58, 'L'], ['Débito', 70, 'R'], ['Crédito', 75, 'R'], ['Saldo técnico', 125, 'R'], ['A pagar', 70, 'R']],
                    $rows, fn($r, $i) => $i === 6 && $r[6] !== '-');
            }
        }

        // IIBB ARBA: DDJJ presentadas (R-606M)
        $arba = Arba::ddjj((int)$c['id'], 12);
        if ($arba) {
            $this->titulo('IIBB ARBA · declaraciones juradas presentadas');
            $this->stamp('cargadas el ' . date('d/m/Y H:i', strtotime(max(array_column($arba, 'registrado')))));
            $per = fn($a) => substr($a['periodo'], 4, 2) . '/' . substr($a['periodo'], 0, 4);
            $rows = array_map(function ($a) use ($per) {
                $sc = $a['saldo_cierre'] === null ? null : (float)$a['saldo_cierre'];
                return [$per($a), !empty($a['fecha_presentacion']) ? date('d/m/Y', strtotime($a['fecha_presentacion'])) : '-',
                    self::money($a['ingresos'] === null ? null : (float)$a['ingresos']), (string)($a['alicuota'] ?? '-'),
                    self::money($a['impuesto'] === null ? null : (float)$a['impuesto']),
                    $sc === null ? '-' : ($sc > 0 ? self::money($sc) . ' a pagar' : self::money(-$sc) . ' a favor')];
            }, $arba);
            $this->tabla([['Período', 50, 'L'], ['Presentada', 65, 'L'], ['Ingresos gravados', 105, 'R'], ['Alícuota', 50, 'R'], ['Impuesto determinado', 105, 'R'], ['Saldo', 130, 'R']],
                $rows, fn($r, $i) => $i === 5 && str_ends_with($r[5], 'a pagar'));
            $this->espacio(60);
            $p->text(self::M, $this->y + 4, 'Deducciones de cada DDJJ', 9, true, self::NAVY);
            $this->y += 18;
            $mo = fn($v) => self::money($v === null ? null : (float)$v);
            $this->tabla([['Período', 50, 'L'], ['Retenciones', 85, 'R'], ['Ret. bancarias', 85, 'R'], ['Percepciones', 85, 'R'], ['Perc. aduaneras', 85, 'R'], ['Saldo a favor anterior', 115, 'R']],
                array_map(fn($a) => [$per($a), $mo($a['retenciones']), $mo($a['retenciones_banco']), $mo($a['percepciones']), $mo($a['percepciones_aduana']), $mo($a['saldo_favor_anterior'])], $arba));
            $this->nota('Importes en pesos, según el comprobante de DDJJ de ARBA. Saldo = impuesto − retenciones − percepciones − saldo a favor anterior.');
        }

        // IIBB ARBA: estado de cuenta (Aviso de Deudas)
        $av = Arba::ultimoAviso((int)$c['id']);
        if ($av) {
            $this->titulo('IIBB ARBA · estado de cuenta al ' . date('d/m/Y', strtotime($av['fecha'])));
            $this->stamp('deuda total ' . self::money((float)$av['total']));
            $this->tabla([['Período', 60, 'L'], ['Débitos', 95, 'R'], ['Créditos', 95, 'R'], ['Saldo', 90, 'R'], ['Deuda actualizada', 105, 'R']],
                array_map(fn($f) => [substr($f['periodo'], 4, 2) . '/' . substr($f['periodo'], 0, 4), self::money($f['debitos'] === null ? null : (float)$f['debitos']),
                    self::money($f['creditos'] === null ? null : (float)$f['creditos']), (float)$f['saldo'] > 0 ? self::money((float)$f['saldo']) : 'Cancelado',
                    (float)$f['saldo'] > 0 ? self::money((float)$f['deuda_actualizada']) : '-'], $av['filas']),
                fn($r, $i) => $i >= 3 && $r[3] !== 'Cancelado', ['Total adeudado', '', '', '', self::money((float)$av['total'])]);
            $this->nota('Según el Aviso de Deudas de ARBA. Saldo a favor: ' . self::money((float)$av['saldo_favor']) . '.');
        }

        // IIBB Convenio Multilateral: DDJJ CM03 presentadas y detalle por jurisdicción
        if (ConvenioMultilateral::aplica((int)$c['id'])) {
            $this->convenio((int)$c['id']);
        }

        // Pagos del último año, de todos los organismos (mismo criterio que la ficha)
        $this->pagos((int)$c['id']);

        // Cuentas Tributarias
        $sctD = Sct::ultima((int)$c['id']);
        if ($sctD['filas']) {
            $t = $sctD['totales'];
            $this->titulo('Cuentas Tributarias · datos al ' . date('d/m/Y', strtotime($sctD['fecha'])));
            $this->stamp(Resumen::etiquetaSync($sync['sct']));
            $rows = [];
            foreach ($sctD['por_impuesto'] as $imp => $pi) {
                $rows[] = [$imp, (string)$pi['cant'], $pi['desde'] ? date('d/m/Y', strtotime($pi['desde'])) : '-',
                           self::money($pi['saldo']), self::money($pi['intereses']), self::money($pi['total'])];
            }
            $this->tabla([['Impuesto', 150, 'L'], ['Conceptos', 52, 'R'], ['Más antiguo', 62, 'L'], ['Saldo', 92, 'R'], ['Intereses', 88, 'R'], ['Total', 92, 'R']],
                $rows, fn($r, $i) => $i === 5, ['Total', '', '', self::money($t['saldo']), self::money($t['resarcitorio'] + $t['punitorio']), self::money($t['total'])]);
            $evo = Sct::evolucion((int)$c['id'], 12);
            if (count($evo) >= 2) {
                $mc = ['', 'Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
                $this->espacio(60);
                $p->text(self::M, $this->y + 4, 'Evolución de la deuda (cada SCT importado)', 9, true, self::NAVY);
                $this->y += 18;
                $this->tabla([['Datos al', 70, 'L'], ['Comparación', 110, 'L'], ['Capital', 85, 'R'], ['Intereses', 95, 'R'], ['Total', 100, 'R'], ['Variación', 105, 'R']],
                    array_map(fn($e) => [date('d/m/Y', strtotime($e['fecha'])), $e['prev_fecha'] ? date('d/m', strtotime($e['prev_fecha'])) . ' vs. ' . date('d/m', strtotime($e['fecha'])) : '-',
                        self::money($e['capital']), self::money($e['intereses']), self::money($e['total']),
                        $e['var'] === null ? '-' : ($e['var'] < 0 ? 'bajó ' : ($e['var'] > 0 ? 'subió ' : '')) . self::money(abs($e['var']))], array_reverse($evo)),
                    fn($r, $i) => $i === 5 && str_starts_with($r[5], 'subió'));
            }
            $this->nota('Según la exportación de Cuentas Tributarias de ARCA; intereses resarcitorios y punitorios calculados al '
                . date('d/m/Y', strtotime($sctD['filas'][0]['fecha_intereses'] ?? $sctD['fecha'])) . '. El detalle por período está disponible en el portal.');
        }

        // Pie
        $this->espacio(50);
        $this->y += 6;
        $this->nota('Reporte informativo con datos de ARCA (' . (modulo_dfe() ? 'Domicilio Fiscal Electrónico, ' : '') . 'Constancia de Inscripción, Mis Comprobantes, Cuentas Tributarias y Portal IVA) y de ARBA'
            . (!empty($c['padron_actualizado']) ? '. Datos fiscales actualizados al ' . date('d/m/Y', strtotime($c['padron_actualizado'])) : '')
            . '. No reemplaza las declaraciones juradas presentadas.');
        $this->y += 4;
        $p->line(self::M, $this->y, Pdf::W - self::M, $this->y, '#d6dde5');
        $p->text(Pdf::W / 2, $this->y + 13, 'Tablado Marquez · Estudio Contable · Montos en pesos. Ante cualquier duda, consultanos. · Preparado el ' . date('d/m/Y'), 7, false, '#7a8591', 'C');
    }

    /** Envía el PDF por mail con mail() del hosting. */
    public static function enviar(array $rep, string $para, string $de, string $mensaje, ?string $asunto = null): void
    {
        $asunto ??= 'Reporte de situación fiscal - ' . $rep['cliente']['razon_social'];
        // El mensaje que escribió el estudio, en párrafos; el saludo y la firma los pone la plantilla
        $lineas = preg_split('/\R{2,}/', trim($mensaje));
        $saludo = 'Hola,';
        if ($lineas && preg_match('/^(hola|buen[oa]s?|estimad)/iu', $lineas[0]) && mb_strlen($lineas[0]) < 60) $saludo = array_shift($lineas);
        if ($lineas && preg_match('/^(saludos|abrazo|cordialmente|atte)/iu', end($lineas))) array_pop($lineas);
        $detallado = str_starts_with((string)$rep['nombre'], 'Reporte detallado');
        Correo::html($para, $asunto, [
            'titulo' => $detallado ? 'Tu reporte detallado' : 'Tu resumen impositivo',
            'preencabezado' => 'Te adjuntamos tu ' . ($detallado ? 'reporte detallado' : 'resumen impositivo') . ' de ' . $rep['cliente']['razon_social'] . '.',
            'saludo' => $saludo,
            'parrafos' => $lineas ?: ['Te adjuntamos tu situación fiscal.'],
            'datos' => ['Contribuyente' => $rep['cliente']['razon_social'], 'Adjunto' => $rep['nombre']],
            'boton' => ['Ver en el portal', 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/login.php'],
        ], [[$rep['nombre'], 'application/pdf', $rep['pdf']]]);
    }
}
