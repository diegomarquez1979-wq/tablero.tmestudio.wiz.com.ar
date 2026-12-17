<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * PDF del "Resumen impositivo" con el mismo diseño que el reporte de la planilla
 * (logo, barras azul marino, total destacado). Lo usa el mail y el botón "Descargar PDF" del portal.
 */
final class ResumenPdf
{
    private const L = 30;            // margen izquierdo
    private const R = 565;           // borde derecho
    private const NAVY = '#13283f';
    private const AZUL = '#3a78b5';
    private const CLARO = '#e9f0f8';
    private const HEAD = '#edf2f8';
    private const GRIS = '#4f5e6e';
    private const LINEA = '#e3e7ec';
    private const VERDE = '#1a7e44';
    private const ROJO = '#b5291e';

    private Pdf $pdf;
    private float $y = 0;

    /** @return array{nombre:string, pdf:string, cliente:array, periodo:string, etiqueta:string} */
    public static function generar(int $clienteId, ?string $periodo = null): array
    {
        $c = Db::one('SELECT * FROM clientes WHERE id=?', [$clienteId]);
        if (!$c) throw new RuntimeException('Cliente inexistente');
        $r = Resumen::obtener($clienteId, $periodo);
        if (!$r) throw new RuntimeException('No se pudo armar el resumen del cliente.');

        $o = new self();
        $o->pdf = new Pdf();
        $o->dibujar($r, $c);
        $etq = 'cierre ' . Resumen::mesCierre($r['periodo']);
        $base = 'Resumen impositivo - ' . $c['razon_social'] . ' - ' . $etq;
        $nombre = trim(preg_replace('/[^A-Za-z0-9 ,.\-]+/', '', (string)iconv('UTF-8', 'ASCII//TRANSLIT', $base))) . '.pdf';
        return ['nombre' => $nombre, 'pdf' => $o->pdf->output(), 'cliente' => $c, 'periodo' => $r['periodo'], 'etiqueta' => $etq];
    }

    private function salto(float $h): void
    {
        if ($this->y + $h > Pdf::H - 34) { $this->pdf->addPage(); $this->y = 36; }
    }

    private function dibujar(array $r, array $c): void
    {
        $p = $this->pdf;
        $p->addPage();

        // Encabezado: logo, título a la derecha, regla azul
        $logo = __DIR__ . '/../assets/logo-reporte.jpg';
        if (is_file($logo)) $p->jpeg(self::L, 30, 150, (string)file_get_contents($logo));
        $tit = array_values(array_filter(array_map('trim', explode("\n", $r['titulo'] ?: 'RESUMEN IMPOSITIVO'))));
        foreach ($tit as $i => $t) $p->text(self::R, 44 + $i * 11, $t, 8.5, true, self::GRIS, 'R');
        $p->rect(self::L, 76, self::R - self::L, 2.2, self::AZUL);

        $p->text(self::L, 102, $r['nombre'] ?: $c['razon_social'], 16, true, self::NAVY);
        $p->text(self::L, 116, ($r['cuit'] ?: 'CUIT ' . $c['cuit']) . (!empty($c['condicion_iva']) ? '  ·  ' . $c['condicion_iva'] : ''), 9, false, self::GRIS);
        $this->y = 132;
        // Mismos datos que el reporte detallado: domicilio, actividad e impuestos inscriptos
        foreach (Resumen::datosFiscales($c) as [$k, $v]) {
            $p->text(self::L, $this->y, $k . ':', 8.3, true, self::GRIS);
            $this->y = $p->paragraph(self::L + 110, $this->y, self::R - self::L - 110, $v, 8.3, '#1d2733');
            $this->y += 2;
        }
        if (Resumen::datosFiscales($c)) $this->y += 8;

        // Monotributistas: recuadros y evolución de ventas y compras (igual que la página)
        if ($mr = Resumen::monotributo($c)) $this->monotributo($mr);

        foreach ($r['secciones'] as $s) $this->seccion($s);

        // Pie
        $this->salto(30);
        $this->y += 10;
        $p->line(self::L, $this->y, self::R, $this->y, '#d6dde5');
        $p->text((self::L + self::R) / 2, $this->y + 13, $r['pie'] ?? 'Tablado Marquez · Estudio Contable · Montos en pesos.', 7, false, '#7a8591', 'C');
    }

    private static function plata(?float $v): string
    {
        return $v === null ? '-' : '$ ' . number_format($v, 2, ',', '.');
    }

    private function monotributo(array $mr): void
    {
        $p = $this->pdf;
        $mono = $mr['mono']; $sct = $mr['sct'];
        // Tres recuadros
        $gap = 9; $w = (self::R - self::L - 2 * $gap) / 3; $h = 50; $y = $this->y;
        $pct = $mono['porcentaje'];
        $cajas = [
            ['DEUDA CON ARCA', $sct['filas'] || $mr['planes'] ? self::plata((float)$sct['totales']['total'] + $mr['planes']) : '-',
                ($sct['fecha'] ? 'SCT al ' . date('d/m/Y', strtotime($sct['fecha'])) : 'sin datos de SCT') . ($mr['planes'] > 0 ? ' · incluye planes' : ''),
                (float)$sct['totales']['total'] + $mr['planes'] > 0 ? self::ROJO : self::NAVY],
            ['MONOTRIBUTO · CATEGORÍA ' . ($mono['categoria'] ?? '?'), $pct === null ? '-' : number_format($pct, 1, ',', '.') . ' %', 'del tope · facturado ' . self::plata((float)$mono['facturado']),
                $pct !== null && $pct >= 100 ? self::ROJO : ($pct !== null && $pct >= 80 ? '#b54708' : self::NAVY)],
            ['FACTURADO ÚLTIMOS 12 MESES', $mr['fact12'] ? self::plata($mr['fact12']) : '-', 'según Mis Comprobantes', self::NAVY],
        ];
        foreach ($cajas as $i => [$l, $n, $d, $col]) {
            $x = self::L + $i * ($w + $gap);
            $p->rect($x, $y, $w, $h, '#d9e0e8'); $p->rect($x + 0.6, $y + 0.6, $w - 1.2, $h - 1.2, '#ffffff');
            $p->text($x + 9, $y + 13, $p->fit($l, $w - 18, 6.8, true), 6.8, true, self::GRIS);
            $p->text($x + 9, $y + 31, $p->fit($n, $w - 18, 14, true), 14, true, $col);
            $p->text($x + 9, $y + 43, $p->fit($d, $w - 18, 7, false), 7, false, '#6b7785');
        }
        $this->y = $y + $h + 10;
        if (!$mr['hay_evo']) return;

        $this->grafico($mr['serie'], 'Cómo venís vendiendo y comprando', 'últimos 12 meses', 'Ventas', 'Compras');
    }

    /** Dibuja el gráfico de evolución de IVA en otro PDF (reporte detallado), desde $y; devuelve la nueva altura. */
    public static function graficoIva(Pdf $pdf, float $y, array $iv): float
    {
        $o = new self();
        $o->pdf = $pdf;
        $o->y = $y;
        $o->iva($iv);
        return $o->y;
    }

    /** Evolución de IVA: barras de débito y crédito fiscal y tres datos del año. */
    private function iva(array $iv): void
    {
        if (!$iv['hay_evo']) return;
        $p = $this->pdf;
        $this->salto(112 + 30 + 40);
        $this->grafico($iv['serie'], 'Evolución de IVA', 'últimos 12 meses · ' . $iv['presentadas'] . ' DDJJ, la última de ' . Planilla::etiquetaPeriodo($iv['ultimo']), 'Débito fiscal', 'Crédito fiscal', 34);
        // Tres datos debajo del gráfico, dentro del mismo recuadro
        $y = $this->y - 10 - 34; $w = (self::R - self::L - 18) / 3;
        $p->line(self::L + 9, $y, self::R - 9, $y, '#edf1f5', 0.5);
        $datos = [['IVA pagado o a pagar en el año', $iv['pagar'] > 0 ? self::plata($iv['pagar']) : '-', self::NAVY],
                  ['Saldo técnico a favor (última DDJJ)', $iv['favor'] > 0 ? self::plata($iv['favor']) : '-', $iv['favor'] > 0 ? '#1a7e44' : self::NAVY],
                  ['Saldo de libre disponibilidad', $iv['libre'] > 0 ? self::plata($iv['libre']) : '-', $iv['libre'] > 0 ? '#1a7e44' : self::NAVY]];
        foreach ($datos as $i => [$l, $v, $col]) {
            $x = self::L + 9 + $i * $w;
            $p->text($x, $y + 12, $p->fit($l, $w - 8, 6.8, false), 6.8, false, '#6b7785');
            $p->text($x, $y + 26, $v, 10.5, true, $col);
        }
    }

    /** Recuadro con barras agrupadas de 12 meses (v azul, c naranja). $extra: alto adicional al pie del recuadro. */
    private function grafico(array $serie, string $titulo, string $sub, string $la, string $lb, float $extra = 0): void
    {
        $p = $this->pdf;
        $alto = 112;
        $this->salto($alto + 30 + $extra);
        $y0 = $this->y;
        $p->rect(self::L, $y0, self::R - self::L, $alto + 26 + $extra, '#d9e0e8'); $p->rect(self::L + 0.6, $y0 + 0.6, self::R - self::L - 1.2, $alto + 24.8 + $extra, '#ffffff');
        $p->text(self::L + 9, $y0 + 14, $titulo, 8.5, true, self::NAVY);
        $p->text(self::L + 9, $y0 + 24, $p->fit($sub, 250, 6.8, false), 6.8, false, '#6b7785');
        $tv = array_sum(array_column($serie, 'v')); $tc = array_sum(array_column($serie, 'c'));
        $lc = $lb . ' ' . self::plata($tc); $lv = $la . ' ' . self::plata($tv);
        $xc = self::R - 9 - $p->width($lc, 7.5); $xv = $xc - 18 - $p->width($lv, 7.5);
        $p->rect($xv - 10, $y0 + 9, 6, 6, '#2a65a3'); $p->text($xv, $y0 + 14.5, $lv, 7.5, false, self::GRIS);
        $p->rect($xc - 10, $y0 + 9, 6, 6, '#e08a2c'); $p->text($xc, $y0 + 14.5, $lc, 7.5, false, self::GRIS);
        // ejes
        $gL = self::L + 44; $gR = self::R - 10; $gT = $y0 + 34; $gB = $y0 + $alto + 10;
        $max = max(1, max(array_merge(array_column($serie, 'v'), array_column($serie, 'c'))));
        $paso = 10 ** floor(log10($max / 3)); foreach ([1, 2, 2.5, 5, 10] as $f) if ($max / ($paso * $f) <= 3) { $paso *= $f; break; }
        $tope = ceil($max / $paso) * $paso;
        $yv = fn(float $v) => $gB - ($gB - $gT) * $v / $tope;
        $corto = fn(float $v) => $v >= 1e6 ? '$' . rtrim(rtrim(number_format($v / 1e6, 1, ',', '.'), '0'), ',') . ' M' : ($v >= 1e3 ? '$' . number_format($v / 1e3, 0, ',', '.') . ' k' : '$' . number_format($v, 0, ',', '.'));
        for ($g = 0; $g <= $tope + 0.001; $g += $paso) {
            $yy = $yv($g);
            $p->line($gL, $yy, $gR, $yy, $g == 0 ? '#c9d2dc' : '#edf1f5', 0.5);
            $p->text($gL - 5, $yy + 2.5, $corto($g), 6.5, false, '#6b7785', 'R');
        }
        $n = count($serie); $grupo = ($gR - $gL) / $n; $bw = min(11, ($grupo - 8) / 2);
        foreach ($serie as $i => $pt) {
            $cx = $gL + $grupo * $i + $grupo / 2;
            if ($pt['v'] > 0) { $hv = max(0.8, $gB - $yv($pt['v'])); $p->rect($cx - $bw - 0.8, $gB - $hv, $bw, $hv, '#2a65a3'); }
            if ($pt['c'] > 0) { $hc = max(0.8, $gB - $yv($pt['c'])); $p->rect($cx + 0.8, $gB - $hc, $bw, $hc, '#e08a2c'); }
            $p->text($cx, $gB + 9, $pt['etq'] . ($pt['etq'] === 'ene' || $i === 0 ? ' ' . $pt['anio'] : ''), 6.5, false, '#6b7785', 'C');
        }
        $this->y = $y0 + $alto + 26 + $extra + 10;
    }

    private function barra(string $titulo): void
    {
        $p = $this->pdf;
        $this->salto(60);
        $p->rect(self::L, $this->y, self::R - self::L, 20, self::NAVY);
        $p->rect(self::L, $this->y, 2.6, 20, self::AZUL);
        $p->text(self::L + 7, $this->y + 13.4, mb_strtoupper($titulo), 8.3, true, '#ffffff');
        $this->y += 20;
    }

    /** Bordes derechos de las columnas 1..n (la 0 es el texto a la izquierda). */
    private static function columnas(int $n): array
    {
        $out = [];
        $paso = $n > 5 ? 285 / ($n - 1) : 95;
        for ($i = 1; $i < $n; $i++) $out[$i] = min(self::R - 4, 280 + ($i - 1) * $paso);
        return $out;
    }

    private function seccion(array $s): void
    {
        $p = $this->pdf;
        $tU = mb_strtoupper($s['titulo']);
        $esDeuda = str_contains($tU, 'DEUDA');
        $esFavor = str_contains($tU, 'A FAVOR');
        $this->barra($s['titulo']);

        if ($s['monto'] !== null) {
            $p->rect(self::L, $this->y, self::R - self::L, 41, self::CLARO);
            $p->rect(self::L, $this->y, 2.6, 41, self::AZUL);
            $p->text((self::L + self::R) / 2, $this->y + 28, Planilla::aAr($s['monto']), 21, true, self::NAVY, 'C');
            $this->y += 41;
        }
        foreach ($s['textos'] as $t) {
            $it = $esFavor || str_starts_with($t, 'Cuotas') || str_starts_with($t, 'Se ');
            $this->y += 4;
            if ($it) { $this->y += 9; $p->text(self::L, $this->y, $t, 7.8, false, self::GRIS, 'L', true); $this->y += 3; }
            else { $this->y = $p->paragraph(self::L, $this->y + 10, self::R - self::L, $t, 9, '#1d2733', 1.35) - 6; }
        }
        if (!$s['filas'] && !$s['head']) { $this->notaSync($s); if (!empty($s['iva'])) { $this->y += 8; $this->iva($s['iva']); } $this->y += 12; return; }

        $head = $s['head'] ?? [];
        $n = max(array_merge([count($head), count($s['total'] ?? [])], array_map('count', $s['filas'])));
        $cols = self::columnas($n);
        $centrar = array_keys(array_filter($head, fn($h) => in_array($h, ['Vencimiento', 'Vence', 'Estado', 'Cuotas pagas', 'Variación'], true)));
        $colEstado = array_search('Estado', $head, true);
        $x = function (int $i, string $txt, float $size, bool $bold) use ($cols, $centrar): array {
            if ($i === 0) return [self::L + 4, 'L'];
            if (in_array($i, $centrar, true)) return [$cols[$i] - 47, 'C'];
            return [$cols[$i], 'R'];
        };

        if ($head) {
            $this->salto(40);
            $this->y += 3;
            $p->rect(self::L, $this->y, self::R - self::L, 17, self::HEAD);
            $p->line(self::L, $this->y + 17, self::R, $this->y + 17, self::AZUL, 0.8);
            foreach ($head as $i => $h) { if ($h === '') continue; [$xx, $al] = $x($i, $h, 7.5, true); $p->text($xx, $this->y + 11.5, $h, 7.5, true, self::GRIS, $al); }
            $this->y += 17;
        }

        // Ancho disponible para la primera columna: hasta el importe más ancho de la segunda (alineada a la derecha)
        $w1 = 0.0;
        if ($n > 1 && !in_array(1, $centrar, true)) foreach ($s['filas'] as $f) $w1 = max($w1, $p->width(Planilla::aAr((string)($f[1] ?? '')), 10, true));
        $ancho0 = min($n > 2 ? 185 : 235, $n > 1 && !in_array(1, $centrar, true) ? $cols[1] - $w1 - 12 - (self::L + 4) : 999);
        foreach ($s['filas'] as $f) {
            $lineas = explode("\n", (string)($f[0] ?? ''));
            // Nombre largo en un solo renglón: se parte en dos (en vez de cortarse o pisar el importe)
            $dos = false; $t0 = 10;
            if (count($lineas) === 1 && $p->width($lineas[0], 10) > $ancho0 && $p->width($lineas[0], 8.6) <= $ancho0) $t0 = 8.6;   // entra un poco más chico
            elseif (count($lineas) === 1 && $p->width($lineas[0], 10) > $ancho0) {
                $pal = explode(' ', $lineas[0]); $a = '';
                while ($pal && $p->width(trim($a . ' ' . $pal[0]), 8.6) <= $ancho0) $a = trim($a . ' ' . array_shift($pal));
                if ($a !== '' && $pal) { $lineas = [$a, implode(' ', $pal)]; $dos = true; }
            }
            $alto = count($lineas) > 1 ? 7 + 9.6 * count($lineas) : 18.5;
            $this->salto($alto);
            $medio = $this->y + $alto / 2 + 3.4;
            // primera columna (con renglones secundarios en gris)
            if (count($lineas) > 1) {
                foreach ($lineas as $k => $ln) {
                    $sz = $k && !$dos ? 7.3 : 8.6;
                    $p->text(self::L + 4, $this->y + 10.5 + $k * 9.6, $p->fit($ln, $ancho0, $sz), $sz, false, $k && !$dos ? self::GRIS : '#1d2733');
                }
            } else {
                $p->text(self::L + 4, $medio, $p->fit($lineas[0], $ancho0, $t0), $t0, false, '#1d2733');
            }
            for ($i = 1; $i < $n; $i++) {
                $v = Planilla::aAr((string)($f[$i] ?? ''));
                if ($v === '') continue;
                [$xx, $al] = $x($i, $v, 10, false);
                if ($colEstado !== false && $i === $colEstado) {
                    [$bg, $fg] = self::colorEstado($v);
                    $w = $p->width($v, 9.3, true) + 12;
                    $p->rect($xx - $w / 2, $this->y + 3, $w, $alto - 6, $bg);
                    $p->text($xx, $medio, $v, 9.3, true, $fg, 'C');
                    continue;
                }
                $bold = ($esDeuda && $i === $n - 1) || ($colEstado !== false && $i === 1 && Planilla::num($v));
                $color = $esFavor ? self::VERDE : '#1d2733';
                $p->text($xx, $medio, $v, $esDeuda ? 9.6 : 10, $bold || $esFavor, $color, $al);
            }
            $p->line(self::L, $this->y + $alto, self::R, $this->y + $alto, self::LINEA);
            $this->y += $alto;
        }

        if ($s['total']) {
            $this->salto(28);
            $this->y += $esDeuda ? 6 : 2;
            $p->rect(self::L, $this->y, self::R - self::L, 22, $esDeuda ? '#fbeceb' : '#f7f9fb');
            $p->line(self::L, $this->y, self::R, $this->y, self::NAVY, 2);
            foreach ($s['total'] as $i => $v) {
                $v = Planilla::aAr((string)$v);
                if ($v === '') continue;
                [$xx, $al] = $x($i, $v, 10, true);
                $p->text($xx, $this->y + 14.5, $v, $i === 0 ? 10 : 9.6, true, $i === 0 || !$esDeuda ? self::NAVY : self::ROJO, $al);
            }
            $this->y += 22;
        }
        $this->notaSync($s);
        if (!empty($s['iva'])) { $this->y += 10; $this->iva($s['iva']); $this->y -= 4; }
        $this->y += 9;
    }

    /** Fecha de la última importación de los datos de la sección, en gris a la derecha. */
    private function notaSync(array $s): void
    {
        if (empty($s['nota'])) return;
        $this->y += 9;
        $this->pdf->text(self::R, $this->y, $s['nota'], 6.8, false, '#7a8591', 'R');
        $this->y += 2;
    }

    /** [fondo, texto] según el estado del pago. */
    private static function colorEstado(string $e): array
    {
        $u = mb_strtolower($e);
        if (str_contains($u, 'impago') || str_contains($u, 'vencido')) return ['#fbeceb', self::ROJO];
        if (str_contains($u, 'sin verificar')) return ['#fdf0e1', '#c2600d'];
        if (str_contains($u, 'débit') || str_contains($u, 'sin saldo')) return ['#e7f5ec', self::VERDE];
        if (str_contains($u, 'no hay') || str_contains($u, 'no corresponde') || str_contains($u, 'sin ')) return ['#f0f2f4', '#7a8591'];
        if (str_contains($u, 'pagad') || str_contains($u, 'al día') || str_contains($u, 'presentad')) return ['#e7f5ec', self::VERDE];
        return ['#fdf0e1', '#c2600d'];
    }
}
