<?php
declare(strict_types=1);

namespace TM;

/**
 * Evolución de facturación (Mis Comprobantes): datos agrupados por mes, semana o día,
 * para la pantalla y para el PDF. Vistas: mensual (12 meses), semanal (un mes) y rango (fechas elegidas).
 */
final class EvolucionFacturacion
{
    public const MESES = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    public const MESES_L = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    private const MAX_BARRAS = 62;

    /** Lee y normaliza los filtros de la URL. */
    public static function parametros(array $c, array $g): array
    {
        $mono = str_starts_with((string)($c['condicion_iva'] ?? ''), 'Monotributo');
        $vista = in_array($g['vista'] ?? '', ['mensual', 'semanal', 'rango'], true) ? $g['vista'] : 'mensual';
        $medida = $mono ? 'total' : (in_array($g['medida'] ?? '', ['iva', 'neto', 'total'], true) ? $g['medida'] : 'iva');
        $serie = in_array($g['serie'] ?? '', ['ventas', 'compras'], true) ? $g['serie'] : 'ambas';
        $mes = preg_match('/^\d{4}-\d{2}$/', $g['mes'] ?? '') ? $g['mes'] : date('Y-m');
        $fecha = fn($x) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$x) && strtotime((string)$x) ? (string)$x : null;
        $desde = $fecha($g['desde'] ?? null) ?? (new \DateTimeImmutable('first day of -2 month'))->format('Y-m-d');
        $hasta = $fecha($g['hasta'] ?? null) ?? date('Y-m-d');
        if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];
        $agrupar = in_array($g['agrupar'] ?? '', ['dia', 'semana', 'mes'], true) ? $g['agrupar'] : 'auto';
        return compact('mono', 'vista', 'medida', 'serie', 'mes', 'desde', 'hasta', 'agrupar');
    }

    /** Arma las barras (períodos) con ventas, compras, cantidades y acumulados. */
    public static function datos(int $cid, array $p): array
    {
        [$baldes, $titPer, $agr] = self::baldes($p);
        $col = ['iva' => 'signo*iva', 'neto' => 'signo*neto_gravado', 'total' => 'signo*total'][$p['medida']];
        $d1 = $baldes[0]['a']; $dN = end($baldes)['b'];
        $rows = Db::all("SELECT fecha, origen, COUNT(*) AS n, SUM($col) AS v, SUM(signo*iva) AS iva FROM mc_comprobantes
            WHERE cliente_id=? AND fecha BETWEEN ? AND ? GROUP BY fecha, origen ORDER BY fecha", [$cid, $d1, $dN]);
        $hoy = date('Y-m-d');
        $acV = $acC = 0.0; $i = 0; $nb = count($baldes);
        foreach ($baldes as &$b) { $b += ['ve' => 0.0, 'co' => 0.0, 'nv' => 0, 'nc' => 0, 'vi' => 0.0, 'ci' => 0.0]; }
        unset($b);
        foreach ($rows as $r) {
            while ($i < $nb - 1 && $r['fecha'] > $baldes[$i]['b']) $i++;
            if ($r['fecha'] < $baldes[$i]['a'] || $r['fecha'] > $baldes[$i]['b']) continue;
            if ($r['origen'] === 'emitido') { $baldes[$i]['ve'] += (float)$r['v']; $baldes[$i]['vi'] += (float)$r['iva']; $baldes[$i]['nv'] += (int)$r['n']; }
            else { $baldes[$i]['co'] += (float)$r['v']; $baldes[$i]['ci'] += (float)$r['iva']; $baldes[$i]['nc'] += (int)$r['n']; }
        }
        foreach ($baldes as &$b) {
            $acV += $b['ve']; $acC += $b['co'];
            $b['av'] = $acV; $b['ac'] = $acC; $b['futura'] = $b['a'] > $hoy;
        }
        unset($b);

        $mono = $p['mono']; $m = $p['medida'];
        $nomMedida = ['iva' => 'IVA', 'neto' => 'Neto', 'total' => 'Total'][$m];
        $nomV = $mono ? 'Ventas' : ($m === 'iva' ? 'IVA ventas (débito)' : "$nomMedida ventas");
        $nomC = $mono ? 'Compras' : ($m === 'iva' ? 'IVA compras (crédito)' : "$nomMedida compras");
        $que = match ($p['serie']) {
            'ventas' => $mono ? 'Ventas' : "$nomMedida ventas",
            'compras' => $mono ? 'Compras' : "$nomMedida compras",
            default => $mono ? 'Ventas vs. compras' : "$nomMedida ventas vs. $nomMedida compras",
        };
        $porQue = ['mes' => 'por mes', 'semana' => 'por semana', 'dia' => 'por día'][$agr];
        return [
            'baldes' => $baldes, 'agrupar' => $agr, 'desde' => $d1, 'hasta' => $dN,
            'titulo' => "$que $porQue · $titPer", 'periodo' => $titPer,
            'nomV' => $nomV, 'nomC' => $nomC,
            'totV' => $acV, 'totC' => $acC,
            'ivaV' => array_sum(array_column($baldes, 'vi')), 'ivaC' => array_sum(array_column($baldes, 'ci')),
            'apilar' => !$mono && $m === 'total',
            'ultima' => Db::one('SELECT MAX(fecha) AS f FROM mc_comprobantes WHERE cliente_id=?', [$cid])['f'] ?? null,
        ];
    }

    /** Períodos de la vista: [[a, b, etq (eje), tip, fila], ...], título del período y agrupación efectiva. */
    private static function baldes(array $p): array
    {
        $M = self::MESES; $ML = self::MESES_L;
        $fd = fn(\DateTimeImmutable $d) => $d->format('Y-m-d');
        if ($p['vista'] === 'mensual') {
            $ini = new \DateTimeImmutable('first day of this month');
            $desde = $ini->modify('-11 month');
            return [self::porMes($desde, $ini->modify('last day of this month'), true), 'últimos 12 meses', 'mes'];
        }
        if ($p['vista'] === 'semanal') {
            $d1 = new \DateTimeImmutable($p['mes'] . '-01');
            return [self::porSemana($d1, $d1->modify('last day of this month')), $ML[(int)$d1->format('n')] . ' ' . $d1->format('Y'), 'semana'];
        }
        // Rango
        $a = new \DateTimeImmutable($p['desde']); $b = new \DateTimeImmutable($p['hasta']);
        $dias = (int)$a->diff($b)->days + 1;
        $agr = $p['agrupar'];
        if ($agr === 'auto') $agr = $dias <= 31 ? 'dia' : ($dias <= 120 ? 'semana' : 'mes');
        if ($agr === 'dia' && $dias > self::MAX_BARRAS) $agr = 'semana';
        if ($agr === 'semana' && $dias / 7 > self::MAX_BARRAS) $agr = 'mes';
        $titulo = 'del ' . $a->format('d/m/Y') . ' al ' . $b->format('d/m/Y');
        if ($agr === 'mes') return [self::porMes($a, $b, false), $titulo, 'mes'];
        if ($agr === 'semana') return [self::porSemana($a, $b), $titulo, 'semana'];
        $out = [];
        for ($d = $a; $d <= $b; $d = $d->modify('+1 day')) {
            $out[] = ['a' => $fd($d), 'b' => $fd($d), 'etq' => $d->format('j/n'),
                'tip' => ucfirst(['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'][(int)$d->format('w')]) . ' ' . $d->format('j') . ' de ' . $ML[(int)$d->format('n')],
                'fila' => $d->format('d/m/Y')];
        }
        return [$out, $titulo, 'dia'];
    }

    private static function porMes(\DateTimeImmutable $a, \DateTimeImmutable $b, bool $completos): array
    {
        $M = self::MESES; $ML = self::MESES_L; $out = [];
        $d = $a->modify('first day of this month'); $k = 0;
        while ($d <= $b) {
            $ini = $completos || $d > $a ? $d : $a;
            $fin = $d->modify('last day of this month'); if (!$completos && $fin > $b) $fin = $b;
            $n = (int)$d->format('n');
            $parcial = !$completos && ($ini->format('j') !== '1' || $fin->format('Y-m-d') !== $d->modify('last day of this month')->format('Y-m-d'));
            $nom = ucfirst($ML[$n]) . ' ' . $d->format('Y') . ($parcial ? ' (' . $ini->format('j') . '–' . $fin->format('j') . ')' : '');
            $out[] = ['a' => $ini->format('Y-m-d'), 'b' => $fin->format('Y-m-d'), 'etq' => $M[$n] . ' ' . $d->format('y'), 'tip' => $nom, 'fila' => $nom];
            $d = $d->modify('first day of next month'); $k++;
        }
        return $out;
    }

    /** Semanas de lunes a domingo, recortadas al rango. */
    private static function porSemana(\DateTimeImmutable $a, \DateTimeImmutable $b): array
    {
        $M = self::MESES; $ML = self::MESES_L; $out = []; $d = $a; $i = 0;
        while ($d <= $b) {
            $fin = $d->modify('sunday this week'); if ($fin > $b) $fin = $b;
            $i++;
            $mismo = $d->format('n') === $fin->format('n');
            $rango = $d->format('j') . ($mismo ? '' : ' ' . $M[(int)$d->format('n')]) . ($d != $fin ? '–' . $fin->format('j') : '') . ' ' . $M[(int)$fin->format('n')];
            if ($d == $fin) $rango = $d->format('j') . ' ' . $M[(int)$d->format('n')];
            $out[] = ['a' => $d->format('Y-m-d'), 'b' => $fin->format('Y-m-d'), 'etq' => $d->format('j/n'),
                'tip' => 'Semana ' . $i . ' · ' . $rango, 'fila' => 'Semana ' . $i . ' (' . $rango . ')'];
            $d = $fin->modify('+1 day');
        }
        return $out;
    }

    /**
     * Columnas de la tabla (pantalla y PDF): [['t' => título, 'v' => fn(fila) => float|string, 'acum' => bool (vacío en el total), 'tipo' => 'plata'|'txt'], ...].
     * Con «Total» (responsables inscriptos) se desglosa bruto (sin IVA), IVA y total.
     */
    public static function columnas(array $p, array $d): array
    {
        $verV = $p['serie'] !== 'compras'; $verC = $p['serie'] !== 'ventas'; $ambas = $verV && $verC;
        $plata = fn(string $t, callable $v, bool $acum = false) => ['t' => $t, 'v' => $v, 'acum' => $acum, 'tipo' => 'plata'];
        $cols = [];
        if ($d['apilar']) {
            if ($verV) { $cols[] = $plata('Venta bruta', fn($f) => $f['ve'] - $f['vi']); $cols[] = $plata($ambas ? 'IVA ventas' : 'IVA', fn($f) => $f['vi']); $cols[] = $plata('Total ventas', fn($f) => $f['ve']); }
            if ($verC) { $cols[] = $plata('Compra bruta', fn($f) => $f['co'] - $f['ci']); $cols[] = $plata($ambas ? 'IVA compras' : 'IVA', fn($f) => $f['ci']); $cols[] = $plata('Total compras', fn($f) => $f['co']); }
            if ($ambas) $cols[] = $plata('Diferencia', fn($f) => $f['ve'] - $f['co']);
        } else {
            if ($verV) $cols[] = $plata($p['mono'] ? 'Ventas' : $d['nomV'], fn($f) => $f['ve']);
            if ($verC) $cols[] = $plata($d['nomC'], fn($f) => $f['co']);
            if ($ambas) {
                $cols[] = $plata('Diferencia', fn($f) => $f['ve'] - $f['co']);
                $cols[] = ['t' => 'Dif. %', 'v' => fn($f) => $f['co'] != 0.0 ? number_format(($f['ve'] - $f['co']) / $f['co'] * 100, 1, ',', '.') . ' %' : '—', 'acum' => false, 'tipo' => 'txt'];
            }
        }
        // Acumulados: por semana/día o rango, y siempre que se ve una sola serie
        if (($p['vista'] !== 'mensual' || !$ambas) && !($ambas && $d['apilar'])) {
            if ($verV) $cols[] = $plata('Acum. ventas', fn($f) => $f['av'], true);
            if ($verC) $cols[] = $plata('Acum. compras', fn($f) => $f['ac'], true);
        }
        $cols[] = ['t' => $ambas ? 'Cbtes. V/C' : 'Cbtes.', 'v' => fn($f) => $ambas ? $f['nv'] . ' / ' . $f['nc'] : (string)($verV ? $f['nv'] : $f['nc']), 'acum' => false, 'tipo' => 'txt'];
        return $cols;
    }

    /** Fila de totales con la misma forma que las filas. */
    public static function filaTotal(array $d): array
    {
        $b = $d['baldes'];
        return ['fila' => 'Total', 've' => $d['totV'], 'co' => $d['totC'], 'vi' => $d['ivaV'], 'ci' => $d['ivaC'], 'av' => 0.0, 'ac' => 0.0,
            'nv' => array_sum(array_column($b, 'nv')), 'nc' => array_sum(array_column($b, 'nc'))];
    }

    // ---------------------------------------------------------------- PDF

    private const L = 30;
    private const NAVY = '#13283f';
    private const AZUL = '#3a78b5';
    private const GRIS = '#4f5e6e';
    private const TXT = '#1d2733';
    private const V = '#2a65a3';
    private const C = '#e08a2c';
    private const VI = '#9dbde0';   // IVA ventas (sobre el neto)
    private const CI = '#f2c493';   // IVA compras

    public static function pdf(array $c, array $p, array $d): array
    {
        $pdf = new Pdf();
        $R = Pdf::W - self::L;
        $y = 0;
        $pagina = function () use ($pdf, &$y) {
            $pdf->addPage();
            $logo = __DIR__ . '/../assets/logo-reporte.jpg';
            if (is_file($logo)) $pdf->jpeg(self::L, 30, 150, (string)file_get_contents($logo));
            $pdf->text(Pdf::W - self::L, 44, 'EVOLUCIÓN DE FACTURACIÓN', 8.5, true, self::GRIS, 'R');
            $pdf->text(Pdf::W - self::L, 55, 'Emitido el ' . date('d/m/Y'), 8.5, false, self::GRIS, 'R');
            $pdf->rect(self::L, 76, Pdf::W - 2 * self::L, 2.2, self::AZUL);
            $y = 100;
        };
        $pagina();
        // Una sección = indicadores, gráfico, tabla y nota de un juego de datos
        $seccion = function (array $p, array $d, ?string $titulo = null) use ($pdf, $c, $R, &$y, $pagina) {
            $plata = fn(float $v) => '$ ' . number_format($v, 2, ',', '.');
            $verV = $p['serie'] !== 'compras'; $verC = $p['serie'] !== 'ventas';

            // Cliente y filtros
            $pdf->text(self::L, $y, $pdf->fit((string)$c['razon_social'], 380, 14, true), 14, true, self::NAVY);
            $pdf->text($R, $y, 'CUIT ' . preg_replace('/^(\d{2})(\d{8})(\d)$/', '$1-$2-$3', (string)$c['cuit']), 9, false, self::GRIS, 'R');
            $y += 15;
            $pdf->text(self::L, $y, $pdf->fit($titulo ?? ucfirst($d['titulo']), $R - self::L, 9.5, $titulo !== null), 9.5, $titulo !== null, $titulo !== null ? self::NAVY : self::GRIS);
            $y += 20;

            // Indicadores
            $kpis = [];
            if ($verV) $kpis[] = [$d['nomV'], $plata($d['totV']), self::V];
            if ($verC) $kpis[] = [$d['nomC'], $plata($d['totC']), self::C];
            if ($verV && $verC) $kpis[] = [!$p['mono'] && $p['medida'] === 'iva' ? 'Saldo técnico estimado' : 'Diferencia', $plata($d['totV'] - $d['totC']), self::NAVY];
            $filasK = [$kpis];
            // Debajo, el IVA (responsables inscriptos, cuando se ve neto o total; con IVA ya está en la fila de arriba)
            if (!$p['mono'] && $p['medida'] !== 'iva') {
                $kI = [];
                if ($verV) $kI[] = ['IVA ventas (débito fiscal)', $plata((float)$d['ivaV']), self::VI];
                if ($verC) $kI[] = ['IVA compras (crédito fiscal)', $plata((float)$d['ivaC']), self::CI];
                if ($verV && $verC) $kI[] = [((float)$d['ivaV'] - (float)$d['ivaC'] >= 0 ? 'Diferencia IVA · posible a pagar' : 'Diferencia IVA · posible saldo a favor'), $plata((float)$d['ivaV'] - (float)$d['ivaC']), self::NAVY];
                $filasK[] = $kI;
            }
            foreach ($filasK as $fk) {
                $kw = ($R - self::L - 10 * (count($fk) - 1)) / count($fk);
                foreach ($fk as $i => [$l, $v, $col]) {
                    $x = self::L + $i * ($kw + 10);
                    $pdf->rect($x, $y, $kw, 44, '#d9e0e8'); $pdf->rect($x + 0.6, $y + 0.6, $kw - 1.2, 42.8, '#f7f9fb');
                    $pdf->rect($x, $y, 2.6, 44, $col);
                    $pdf->text($x + 10, $y + 15, $pdf->fit($l, $kw - 16, 7.5), 7.5, false, self::GRIS);
                    $pdf->text($x + 10, $y + 33, $v, 12, true, self::NAVY);
                }
                $y += 52;
            }
            $y += 6;

            // Gráfico
            $b = $d['baldes']; $n = count($b);
            $alto = 190;
            $pdf->rect(self::L, $y, $R - self::L, $alto + 40, '#d9e0e8'); $pdf->rect(self::L + 0.6, $y + 0.6, $R - self::L - 1.2, $alto + 38.8, '#ffffff');
            $lx = self::L + 10;
            $ley = $d['apilar']
                ? array_filter([$verV ? ['Ventas netas (sin IVA)', self::V] : null, $verV ? ['IVA ventas', self::VI] : null, $verC ? ['Compras netas (sin IVA)', self::C] : null, $verC ? ['IVA compras', self::CI] : null])
                : array_filter([$verV ? [$d['nomV'], self::V] : null, $verC ? [$d['nomC'], self::C] : null]);
            foreach ($ley as [$l, $col]) {
                $pdf->rect($lx, $y + 9, 7, 7, $col); $pdf->text($lx + 11, $y + 15.5, $l, 7.8, false, self::GRIS);
                $lx += 22 + $pdf->width($l, 7.8);
            }
            $gL = self::L + 52; $gR = $R - 10; $gT = $y + 30; $gB = $y + $alto + 18;
            $vals = array_merge($verV ? array_column($b, 've') : [], $verC ? array_column($b, 'co') : []);
            $max = max(0.0, ...$vals ?: [0.0]); $min = min(0.0, ...$vals ?: [0.0]);
            if ($max == $min) $max = 1;
            $paso0 = ($max - $min) / 4; $mag = 10 ** floor(log10($paso0));
            $paso = $mag; foreach ([1, 2, 2.5, 5, 10] as $f) if ($paso0 / $mag <= $f) { $paso = $mag * $f; break; }
            $top = ceil($max / $paso) * $paso; $bot = floor($min / $paso) * $paso;
            $yv = fn(float $v) => $gT + ($top - $v) / ($top - $bot) * ($gB - $gT);
            $corto = fn(float $v) => abs($v) >= 1e6 ? '$' . rtrim(rtrim(number_format($v / 1e6, 1, ',', '.'), '0'), ',') . ' M' : (abs($v) >= 1e3 ? '$' . number_format($v / 1e3, 0, ',', '.') . ' k' : '$' . number_format($v, 0, ',', '.'));
            for ($g = $bot; $g <= $top + $paso / 2; $g += $paso) {
                $yy = $yv($g);
                $pdf->line($gL, $yy, $gR, $yy, abs($g) < 1e-9 ? '#b8c1cc' : '#edf1f5', 0.5);
                $pdf->text($gL - 5, $yy + 2.5, $corto($g), 6.5, false, '#6b7785', 'R');
            }
            $ns = ($verV ? 1 : 0) + ($verC ? 1 : 0);
            $grupo = ($gR - $gL) / max(1, $n); $bw = min(16, ($grupo * 0.72 - ($ns - 1)) / $ns);
            $largo = max(array_map(fn($pt) => $pdf->width($pt['etq'], 6.5), $b) ?: [10]);
            $cada = max(1, (int)ceil(($largo + 6) / max(1, $grupo)));   // etiquetas del eje: que no se pisen
            $y0 = $yv(0);
            foreach ($b as $i => $pt) {
                $cx = $gL + $grupo * ($i + 0.5);
                $x = $cx - ($bw * $ns + ($ns - 1)) / 2;
                foreach (array_filter([$verV ? ['ve', 'vi', self::V, self::VI] : null, $verC ? ['co', 'ci', self::C, self::CI] : null]) as [$k, $ki, $col, $colI]) {
                    $v = (float)$pt[$k];
                    if (abs($v) >= 0.005) {
                        $yy = $yv($v);
                        $iva = (float)$pt[$ki];
                        if ($d['apilar'] && $v > 0 && $iva > 0 && $iva < $v) {
                            $yn = $yv($v - $iva);   // neto abajo, IVA arriba
                            $pdf->rect($x, $yn, $bw, max(0.8, $y0 - $yn), $col);
                            $pdf->rect($x, $yy, $bw, max(0.5, $yn - $yy), $colI);
                        } else $pdf->rect($x, min($yy, $y0), $bw, max(0.8, abs($y0 - $yy)), $col);
                    }
                    $x += $bw + 1;
                }
                if ($i % $cada === 0) $pdf->text($cx, $gB + 10, $pt['etq'], 6.5, false, '#6b7785', 'C');
            }
            $y += $alto + 52;

            // Tabla
            $defs = self::columnas($p, $d);
            $muchas = count($defs) > 6;
            $cols = [[$d['agrupar'] === 'mes' ? 'Mes' : ($d['agrupar'] === 'semana' ? 'Semana' : 'Día'), $muchas ? 108 : 150, 'L']];
            foreach ($defs as $df) $cols[] = [$muchas && $df['t'] === 'Cbtes. V/C' ? 'Cbtes.' : $df['t'], $df['tipo'] === 'plata' ? 100 : ($df['t'] === 'Dif. %' ? 72 : 58), 'R'];
            $k = ($R - self::L - 8) / array_sum(array_column($cols, 1));
            foreach ($cols as &$cc) $cc[1] *= $k;
            unset($cc);
            $fs = count($cols) > 7 ? 7.4 : 8.6;
            $fila = function (array $vals, bool $head = false, bool $total = false) use ($pdf, $cols, &$y, $R, $fs) {
                if ($head) { $pdf->rect(self::L, $y - 11, $R - self::L, 17, '#edf2f8'); $pdf->line(self::L, $y + 6, $R, $y + 6, self::AZUL, 0.8); }
                if ($total) { $y += 3; $pdf->rect(self::L, $y - 12, $R - self::L, 19, '#f7f9fb'); $pdf->line(self::L, $y - 12, $R, $y - 12, self::NAVY, 1.4); }
                $x = self::L + 4;
                foreach ($cols as $i => [$t, $w, $al]) {
                    $sz = $head ? ($fs < 8 ? 6.4 : 7.5) : $fs;
                    $s = $pdf->fit((string)($vals[$i] ?? ''), $w - ($head ? 4 : 8), $sz, $head || $total);
                    $pdf->text($al === 'R' ? $x + $w - 6 : $x, $y + ($head ? 0.5 : 0), $s, $sz, $head || $total, $head ? self::GRIS : self::TXT, $al);
                    $x += $w;
                }
                $y += $head ? 19 : 6;
                if (!$head && !$total) { $pdf->line(self::L, $y, $R, $y, '#e3e7ec'); }
                if (!$head) $y += 10;
            };
            $num = fn(float $v) => ($fs < 8 ? '' : '$ ') . number_format($v, 2, ',', '.');
            $vfila = function (array $pt, bool $total = false) use ($defs, $num, $muchas) {
                // Con muchas columnas, «Semana 2 (2–8 nov)» pasa a «2–8 nov»
                $r = [$muchas ? preg_replace('/^Semana \d+ \((.*)\)$/u', '$1', $pt['fila']) : $pt['fila']];
                foreach ($defs as $df) $r[] = $total && $df['acum'] ? '' : ($df['tipo'] === 'plata' ? $num((float)($df['v'])($pt)) : ($df['v'])($pt));
                return $r;
            };
            $encab = array_column($cols, 0);
            if ($y + 60 > Pdf::H - 40) $pagina();
            $fila($encab, true);
            foreach ($b as $pt) {
                if ($y + 16 > Pdf::H - 50) { $pagina(); $fila($encab, true); }
                $fila($vfila($pt));
            }
            $fila($vfila(self::filaTotal($d), true), false, true);
            $y += 6;
            if ($y + 30 > Pdf::H - 30) $pagina();
            $nota = ($fs < 8 ? 'Importes en pesos. ' : '') . 'Según los comprobantes de Mis Comprobantes de ARCA' . ($d['ultima'] ? ' cargados hasta el ' . date('d/m/Y', strtotime($d['ultima'])) : '') . '. Las notas de crédito restan.'
                . ($d['apilar'] ? ' Bruto: sin IVA (neto gravado, no gravado, exento y otros tributos); bruto + IVA = total.' : '')
                . (!$p['mono'] && $p['medida'] === 'iva' && $verV && $verC ? ' El saldo es una estimación sobre los comprobantes: la DDJJ de IVA es la que vale.' : '');
            $pdf->paragraph(self::L, $y, $R - self::L, $nota, 7.6, self::GRIS);
        };
        $seccion($p, $d);

        // Con la evolución por semana: segunda hoja con la posición anual, de enero al mes anterior al del reporte
        if ($d['agrupar'] === 'semana' && $d['baldes']) {
            $fin = new \DateTimeImmutable((string)(end($d['baldes'])['b'] ?? $p['hasta']));
            if ((int)$fin->format('n') > 1) {
                $aIni = $fin->modify('first day of january this year'); $aFin = $fin->modify('first day of this month')->modify('-1 day');
                $pA = self::parametros($c, ['vista' => 'rango', 'desde' => $aIni->format('Y-m-d'), 'hasta' => $aFin->format('Y-m-d'), 'agrupar' => 'mes', 'medida' => $p['medida'], 'serie' => $p['serie']]);
                $dA = self::datos((int)$c['id'], $pA);
                if (abs((float)$dA['totV']) > 0.004 || abs((float)$dA['totC']) > 0.004) {
                    $pagina();
                    $seccion($pA, $dA, 'Posición anual · ' . self::MESES_L[1] . ((int)$aFin->format('n') > 1 ? ' a ' . self::MESES_L[(int)$aFin->format('n')] : '') . ' ' . $aIni->format('Y') . ' (meses completos hasta el mes anterior)');
                }
            }
        }

        $nombre = trim(preg_replace('/[^A-Za-z0-9 ,.\-]+/', '', (string)iconv('UTF-8', 'ASCII//TRANSLIT', 'Evolucion de facturacion - ' . $c['razon_social'] . ' - ' . date('d-m-Y')))) . '.pdf';
        return ['nombre' => $nombre, 'pdf' => $pdf->output()];
    }
}
