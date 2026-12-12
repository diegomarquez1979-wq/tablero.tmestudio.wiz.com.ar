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
        $etq = Planilla::etiquetaPeriodo($r['periodo']);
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
        $p->text(self::L, 116, $r['cuit'] ?: 'CUIT ' . $c['cuit'], 9, false, self::GRIS);
        $this->y = 132;

        foreach ($r['secciones'] as $s) $this->seccion($s);

        // Pie
        $this->salto(30);
        $this->y += 10;
        $p->line(self::L, $this->y, self::R, $this->y, '#d6dde5');
        $p->text((self::L + self::R) / 2, $this->y + 13, $r['pie'] ?? 'Tablado Marquez · Estudio Contable · Montos en pesos.', 7, false, '#7a8591', 'C');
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
        if (!$s['filas'] && !$s['head']) { $this->notaSync($s); $this->y += 12; return; }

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
        if (str_contains($u, 'no hay') || str_contains($u, 'no corresponde') || str_contains($u, 'sin ')) return ['#f0f2f4', '#7a8591'];
        if (str_contains($u, 'pagad') || str_contains($u, 'al día') || str_contains($u, 'presentad')) return ['#e7f5ec', self::VERDE];
        return ['#fdf0e1', '#c2600d'];
    }
}
