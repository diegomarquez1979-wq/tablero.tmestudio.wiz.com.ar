<?php
declare(strict_types=1);

namespace TM;

/**
 * Generador de PDF mínimo (A4, Helvetica, texto, rectángulos y líneas), sin dependencias.
 * Coordenadas en puntos desde la esquina superior izquierda.
 */
final class Pdf
{
    public const W = 595.28;
    public const H = 841.89;

    private array $pages = [];
    private string $cur = '';
    private array $imgs = [];       // [ [ancho, alto, bytes JPEG] ]
    private array $pageImgs = [];   // imágenes usadas por página

    // Anchos AFM de Helvetica (1/1000 em) para ASCII 32..126
    private const WIDTHS = [
        ' ' => 278, '!' => 278, '"' => 355, '#' => 556, '$' => 556, '%' => 889, '&' => 667, "'" => 191, '(' => 333, ')' => 333,
        '*' => 389, '+' => 584, ',' => 278, '-' => 333, '.' => 278, '/' => 278, ':' => 278, ';' => 278, '<' => 584, '=' => 584,
        '>' => 584, '?' => 556, '@' => 1015, '[' => 278, '\\' => 278, ']' => 278, '^' => 469, '_' => 556, '`' => 333,
        'A' => 667, 'B' => 667, 'C' => 722, 'D' => 722, 'E' => 667, 'F' => 611, 'G' => 778, 'H' => 722, 'I' => 278, 'J' => 500,
        'K' => 667, 'L' => 556, 'M' => 833, 'N' => 722, 'O' => 778, 'P' => 667, 'Q' => 778, 'R' => 722, 'S' => 667, 'T' => 611,
        'U' => 722, 'V' => 667, 'W' => 944, 'X' => 667, 'Y' => 667, 'Z' => 611,
        'a' => 556, 'b' => 556, 'c' => 500, 'd' => 556, 'e' => 556, 'f' => 278, 'g' => 556, 'h' => 556, 'i' => 222, 'j' => 222,
        'k' => 500, 'l' => 222, 'm' => 833, 'n' => 556, 'o' => 556, 'p' => 556, 'q' => 556, 'r' => 333, 's' => 500, 't' => 278,
        'u' => 556, 'v' => 500, 'w' => 722, 'x' => 500, 'y' => 500, 'z' => 500, '{' => 334, '|' => 260, '}' => 334, '~' => 584,
    ];

    public function addPage(): void
    {
        if ($this->cur !== '') { $this->pages[] = $this->cur; }
        $this->cur = "0.5 w\n";
    }

    private static function rgb(string $hex): string
    {
        $hex = ltrim($hex, '#');
        return sprintf('%.3F %.3F %.3F', hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255);
    }

    private static function enc(string $s): string
    {
        $s = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s);
        return strtr((string)$s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }

    public function width(string $s, float $size, bool $bold = false): float
    {
        $plain = (string)@iconv('UTF-8', 'ASCII//TRANSLIT', $s);
        $w = 0;
        foreach (str_split($plain) as $ch) $w += self::WIDTHS[$ch] ?? 556;
        return $w * $size / 1000 * ($bold ? 1.06 : 1.0);
    }

    /** Recorta el texto con "…" para que entre en $max puntos. */
    public function fit(string $s, float $max, float $size, bool $bold = false): string
    {
        if ($this->width($s, $size, $bold) <= $max) return $s;
        while (mb_strlen($s) > 1 && $this->width($s . '...', $size, $bold) > $max) $s = mb_substr($s, 0, -1);
        return rtrim($s) . '...';
    }

    public function text(float $x, float $y, string $s, float $size = 10, bool $bold = false, string $color = '#18212b', string $align = 'L', bool $italic = false): void
    {
        if ($align === 'R') $x -= $this->width($s, $size, $bold);
        if ($align === 'C') $x -= $this->width($s, $size, $bold) / 2;
        $this->cur .= sprintf("BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            self::rgb($color), $italic ? 'F3' : ($bold ? 'F2' : 'F1'), $size, $x, self::H - $y, self::enc($s));
    }

    /** Imagen JPEG en (x, y) con ancho w; el alto sale de la proporción. Devuelve el alto. */
    public function jpeg(float $x, float $y, float $w, string $bytes): float
    {
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info[2] !== IMAGETYPE_JPEG) return 0;
        $i = count($this->imgs);
        $this->imgs[] = [$info[0], $info[1], $bytes, ($info['channels'] ?? 3) === 1 ? 'DeviceGray' : 'DeviceRGB'];
        $h = $w * $info[1] / $info[0];
        $this->cur .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /Im%d Do Q\n", $w, $h, $x, self::H - $y - $h, $i);
        return $h;
    }

    public function rect(float $x, float $y, float $w, float $h, string $fill): void
    {
        $this->cur .= sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", self::rgb($fill), $x, self::H - $y - $h, $w, $h);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color = '#e3e7ec', float $ancho = 0.5): void
    {
        $this->cur .= sprintf("%.2F w %s RG %.2F %.2F m %.2F %.2F l S 0.5 w\n", $ancho, self::rgb($color), $x1, self::H - $y1, $x2, self::H - $y2);
    }

    /** Párrafo con salto de línea automático; devuelve la nueva Y. */
    public function paragraph(float $x, float $y, float $maxW, string $s, float $size = 9, string $color = '#5b6673', float $lh = 1.35): float
    {
        $line = '';
        foreach (preg_split('/\s+/', trim($s)) as $word) {
            $try = $line === '' ? $word : "$line $word";
            if ($this->width($try, $size) > $maxW && $line !== '') {
                $this->text($x, $y, $line, $size, false, $color);
                $y += $size * $lh;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '') { $this->text($x, $y, $line, $size, false, $color); $y += $size * $lh; }
        return $y;
    }

    public function output(): string
    {
        if ($this->cur !== '') { $this->pages[] = $this->cur; $this->cur = ''; }
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objs[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';
        $kids = [];
        $n = 6;
        $xo = '';
        foreach ($this->imgs as $i => [$iw, $ih, $bytes, $cs]) {
            $objs[$n] = "<< /Type /XObject /Subtype /Image /Width $iw /Height $ih /ColorSpace /$cs /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($bytes) . " >>\nstream\n$bytes\nendstream";
            $xo .= "/Im$i $n 0 R ";
            $n++;
        }
        $xo = $xo !== '' ? " /XObject << $xo>>" : '';
        foreach ($this->pages as $content) {
            $data = function_exists('gzcompress') ? gzcompress($content) : $content;
            $filter = function_exists('gzcompress') ? ' /Filter /FlateDecode' : '';
            $objs[$n] = "<< /Length " . strlen($data) . "$filter >>\nstream\n$data\nendstream";
            $objs[$n + 1] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >>' . $xo . ' >> /Contents %d 0 R >>', self::W, self::H, $n);
            $kids[] = ($n + 1) . ' 0 R';
            $n += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objs);

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[$i] = strlen($out);
            $out .= "$i 0 obj\n$o\nendobj\n";
        }
        $xref = strlen($out);
        $max = max(array_keys($objs));
        $out .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) $out .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        $out .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
        return $out;
    }
}
