<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Extractor de texto de PDF sin dependencias, pensado para los PDF que genera ARCA
 * (fuentes Type0/Identity-H con ToUnicode, objetos comprimidos en ObjStm).
 * Devuelve los textos con su posición (x, y desde arriba) para poder ubicarlos por fila/columna.
 */
final class PdfTexto
{
    /** @var array<int,string> */
    private array $objs = [];

    public static function items(string $pdf): array
    {
        $p = new self();
        $p->cargar($pdf);
        return self::unirFragmentos($p->extraer());
    }

    /**
     * Algunos PDF (p. ej. páginas impresas desde Chrome) guardan el texto en pedacitos ("C", "o", "mp"...).
     * Une los fragmentos de una misma línea que están pegados; deja separadas las columnas.
     */
    private static function unirFragmentos(array $items): array
    {
        // quitar duplicados exactos (mismo texto en la misma posición)
        $vistos = [];
        $items = array_values(array_filter($items, function ($i) use (&$vistos) {
            $k = $i['pagina'] . '|' . $i['x'] . '|' . $i['y'] . '|' . $i['t'];
            if (isset($vistos[$k])) return false;
            return $vistos[$k] = true;
        }));
        usort($items, fn($a, $b) => [$a['pagina'], round($a['y']), $a['x']] <=> [$b['pagina'], round($b['y']), $b['x']]);
        $out = [];
        foreach ($items as $it) {
            $fs = max(1.0, (float)($it['fs'] ?? 10));
            $n = count($out);
            if ($n) {
                $prev = &$out[$n - 1];
                $mismaLinea = $prev['pagina'] === $it['pagina'] && abs($prev['y'] - $it['y']) < max(1.5, $fs * 0.25);
                if ($mismaLinea) {
                    $finPrev = $prev['x_fin'];
                    $gap = $it['x'] - $finPrev;
                    if ($gap < $fs * 0.9 && $gap > -$fs * 2) {
                        $prev['t'] .= ($gap > $fs * 0.22 ? ' ' : '') . $it['t'];
                        $prev['x_fin'] = $it['x'] + self::ancho($it['t'], $fs);
                        unset($prev);
                        continue;
                    }
                }
                unset($prev);
            }
            $it['x_fin'] = $it['x'] + self::ancho($it['t'], $fs);
            $out[] = $it;
        }
        foreach ($out as &$o) { $o['t'] = trim(preg_replace('/\s+/u', ' ', $o['t'])); unset($o['x_fin']); }
        return array_values(array_filter($out, fn($o) => $o['t'] !== ''));
    }

    /** Ancho aproximado de un texto (Helvetica/Arial promedio). */
    private static function ancho(string $t, float $fs): float
    {
        $w = 0.0;
        foreach (preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            $w += match (true) {
                $ch === ' ' => 0.28, str_contains('iIl.,:;!|\'', $ch) => 0.25, str_contains('fjrt()-', $ch) => 0.33,
                str_contains('mwMW', $ch) => 0.85, ctype_upper($ch) => 0.68, ctype_digit($ch) => 0.56, default => 0.53,
            };
        }
        return $w * $fs;
    }

    private function cargar(string $pdf): void
    {
        if (!str_starts_with($pdf, '%PDF')) throw new RuntimeException('El archivo no es un PDF.');
        preg_match_all('/(\d+)\s+0\s+obj\b(.*?)\bendobj/s', $pdf, $m, PREG_SET_ORDER);
        foreach ($m as $o) $this->objs[(int)$o[1]] = $o[2];
        // Objetos guardados dentro de object streams
        foreach ($this->objs as $body) {
            if (!preg_match('#/Type\s*/ObjStm#', $body)) continue;
            $data = $this->stream($body);
            if ($data === null) continue;
            preg_match('#/First\s+(\d+)#', $body, $f);
            preg_match('#/N\s+(\d+)#', $body, $n);
            $first = (int)($f[1] ?? 0);
            $nums = preg_split('/\s+/', trim(substr($data, 0, $first)));
            $pares = [];
            for ($i = 0; $i + 1 < count($nums) && $i / 2 < (int)($n[1] ?? 0); $i += 2) $pares[] = [(int)$nums[$i], (int)$nums[$i + 1]];
            foreach ($pares as $k => [$num, $off]) {
                $fin = isset($pares[$k + 1]) ? $pares[$k + 1][1] : strlen($data) - $first;
                $this->objs[$num] ??= substr($data, $first + $off, $fin - $off);
            }
        }
    }

    private function stream(string $body): ?string
    {
        if (!preg_match('/stream\r?\n(.*)endstream/s', $body, $m)) return null;
        $raw = rtrim($m[1], "\r\n");
        if (preg_match('#/Filter\s*/FlateDecode#', $body) || preg_match('#/Filter\s*\[\s*/FlateDecode\s*\]#', $body)) {
            $d = @gzuncompress($raw);
            if ($d === false) $d = @gzinflate(substr($raw, 2));
            return $d === false ? null : $d;
        }
        return $raw;
    }

    private function ref(string $body, string $key): ?int
    {
        return preg_match('#/' . $key . '\s+(\d+)\s+0\s+R#', $body, $m) ? (int)$m[1] : null;
    }

    /** CMap ToUnicode → [código hex => texto UTF-8] */
    private function cmap(string $data): array
    {
        $map = [];
        $u = fn(string $hex) => mb_convert_encoding((string)hex2bin(strlen($hex) % 4 ? str_pad($hex, (int)ceil(strlen($hex) / 4) * 4, '0', STR_PAD_LEFT) : $hex), 'UTF-8', 'UTF-16BE');
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $data, $bl)) {
            foreach ($bl[1] as $b) {
                preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $b, $pp, PREG_SET_ORDER);
                foreach ($pp as $p) $map[strtoupper($p[1])] = $u($p[2]);
            }
        }
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $data, $bl)) {
            foreach ($bl[1] as $b) {
                preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<([0-9A-Fa-f]+)>|\[([^\]]*)\])/', $b, $pp, PREG_SET_ORDER);
                foreach ($pp as $p) {
                    $len = strlen($p[1]);
                    $a = hexdec($p[1]); $z = hexdec($p[2]);
                    if (!empty($p[4])) {
                        $base = hexdec($p[4]);
                        for ($c = $a; $c <= $z && $c - $a < 65536; $c++) {
                            $map[strtoupper(str_pad(dechex($c), $len, '0', STR_PAD_LEFT))] = $u(str_pad(dechex($base + $c - $a), 4, '0', STR_PAD_LEFT));
                        }
                    } else {
                        preg_match_all('/<([0-9A-Fa-f]+)>/', $p[5] ?? '', $dst);
                        foreach ($dst[1] as $i => $h) $map[strtoupper(str_pad(dechex($a + $i), $len, '0', STR_PAD_LEFT))] = $u($h);
                    }
                }
            }
        }
        return $map;
    }

    /** Nombre de recurso de fuente → [mapa, bytesPorCódigo] */
    private function fuentes(): array
    {
        $porObj = [];
        foreach ($this->objs as $num => $body) {
            if (!preg_match('#/Type\s*/Font\b#', $body) || !($tu = $this->ref($body, 'ToUnicode'))) continue;
            $data = isset($this->objs[$tu]) ? $this->stream($this->objs[$tu]) : null;
            if ($data === null) continue;
            $map = $this->cmap($data);
            $bytes = preg_match('#/Encoding\s*/Identity-H#', $body) ? 2 : 1;
            $porObj[$num] = [$map, $bytes];
        }
        $porNombre = [];
        foreach ($this->objs as $body) {
            // diccionarios /Font << /F1 12 0 R ... >> (directos o referenciados)
            if (preg_match('#/Font\s*<<(.*?)>>#s', $body, $m)) {
                preg_match_all('#/([^\s/<>\[\]]+)\s+(\d+)\s+0\s+R#', $m[1], $pp, PREG_SET_ORDER);
                foreach ($pp as $p) if (isset($porObj[(int)$p[2]])) $porNombre[$p[1]] = $porObj[(int)$p[2]];
            } elseif (preg_match('#/Font\s+(\d+)\s+0\s+R#', $body, $m) && isset($this->objs[(int)$m[1]])) {
                preg_match_all('#/([^\s/<>\[\]]+)\s+(\d+)\s+0\s+R#', $this->objs[(int)$m[1]], $pp, PREG_SET_ORDER);
                foreach ($pp as $p) if (isset($porObj[(int)$p[2]])) $porNombre[$p[1]] = $porObj[(int)$p[2]];
            }
        }
        return $porNombre;
    }

    private function decodificar(string $tok, ?array $font): string
    {
        if ($tok[0] === '<') {
            $hex = strtoupper(preg_replace('/\s+/', '', substr($tok, 1, -1)));
        } else {
            $s = substr($tok, 1, -1);
            $s = preg_replace_callback('/\\\\([0-7]{1,3}|.)/s', function ($m) {
                $e = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f"];
                return ctype_digit($m[1]) ? chr(octdec($m[1])) : ($e[$m[1]] ?? $m[1]);
            }, $s);
            $hex = strtoupper(bin2hex($s));
        }
        if (!$font) return (string)@hex2bin($hex);
        [$map, $bytes] = $font;
        $w = $bytes * 2;
        $out = '';
        for ($i = 0; $i < strlen($hex); $i += $w) {
            $code = substr($hex, $i, $w);
            $out .= $map[$code] ?? '';
        }
        return $out;
    }

    private function extraer(): array
    {
        $fonts = $this->fuentes();
        $items = [];
        $pagina = 0;
        foreach ($this->objs as $body) {
            if (!preg_match('#/Type\s*/Page\b#', $body)) continue;
            $pagina++;
            $refs = [];
            if (preg_match('#/Contents\s*\[([^\]]*)\]#', $body, $m)) {
                preg_match_all('/(\d+)\s+0\s+R/', $m[1], $rr);
                $refs = array_map('intval', $rr[1]);
            } elseif ($c = $this->ref($body, 'Contents')) {
                // puede apuntar a un objeto que es una lista de streams: [ 17 0 R 23 0 R ]
                $cb = $this->objs[$c] ?? '';
                if (!str_contains($cb, 'stream') && preg_match('#^\s*\[([^\]]*)\]#', $cb, $m)) {
                    preg_match_all('/(\d+)\s+0\s+R/', $m[1], $rr);
                    $refs = array_map('intval', $rr[1]);
                } else $refs = [$c];
            }
            $content = '';
            foreach ($refs as $r) $content .= ($this->stream($this->objs[$r] ?? '') ?? '') . "\n";
            $h = preg_match('#/MediaBox\s*\[\s*[\d.\-]+\s+[\d.\-]+\s+[\d.\-]+\s+([\d.\-]+)#', $body, $mb) ? (float)$mb[1] : 842.0;
            foreach ($this->texto($content, $fonts, $h) as $it) $items[] = $it + ['pagina' => $pagina];
        }
        return $items;
    }

    /** Recorre el content stream y devuelve [x, y(desde arriba), texto] por cada bloque de texto. */
    /** Nombre de recurso XObject → número de objeto, sólo los de tipo Form (plantillas con texto). */
    private ?array $formas = null;
    private function formas(): array
    {
        if ($this->formas !== null) return $this->formas;
        $this->formas = [];
        foreach ($this->objs as $body) {
            if (!preg_match('#/XObject\s*<<(.*?)>>#s', $body, $m)) continue;
            preg_match_all('#/([^\s/<>\[\]]+)\s+(\d+)\s+0\s+R#', $m[1], $pp, PREG_SET_ORDER);
            foreach ($pp as $p) {
                $o = $this->objs[(int)$p[2]] ?? '';
                if (preg_match('#/Subtype\s*/Form\b#', $o)) $this->formas[$p[1]] = (int)$p[2];
            }
        }
        return $this->formas;
    }

    private function texto(string $c, array $fonts, float $altoPagina, int $prof = 0): array
    {
        preg_match_all('/<<|>>|\[|\]|<[0-9A-Fa-f\s]*>|\((?:\\\\.|[^\\\\)])*\)|\/[^\s\/\[\]<>()]+|-?[\d.]+|[A-Za-z\'"*]+/s', $c, $m);
        $tokens = $m[0];
        $stack = [];
        $font = null;
        $size = 10.0;
        $tm = [1, 0, 0, 1, 0, 0];
        $lineStart = [0, 0];
        $out = [];
        $buf = '';
        $bx = $by = null;
        $flush = function () use (&$buf, &$bx, &$by, &$out, $altoPagina, &$size, &$tm) {
            if (!mb_check_encoding($buf, 'UTF-8')) $buf = mb_convert_encoding($buf, 'UTF-8', 'Windows-1252');   // fuentes sin ToUnicode (WinAnsi)
            if (trim($buf) !== '') {
                // y en coordenadas PDF (desde abajo) → desde arriba; contempla matrices con escala -1 (WeasyPrint)
                $out[] = ['x' => round($bx, 1), 'y' => round($by, 1), 't' => trim(preg_replace('/\s+/u', ' ', $buf)),
                          'fs' => round($size * max(abs($tm[0]), abs($tm[3]), 0.01), 2)];
            }
            $buf = '';
            $bx = $by = null;
        };
        $pos = function () use (&$tm, $altoPagina) {
            $y = $tm[5];
            $yTop = $tm[3] < 0 ? $y : $altoPagina - $y;   // si la matriz invierte Y, ya viene desde arriba
            return [$tm[4], $yTop];
        };
        $inArray = false;
        $arr = [];
        foreach ($tokens as $t) {
            if ($t === '[') { $inArray = true; $arr = []; continue; }
            if ($t === ']') { $inArray = false; $stack[] = $arr; continue; }
            if ($inArray) { $arr[] = $t; continue; }
            switch ($t) {
                case 'BT': $tm = [1, 0, 0, 1, 0, 0]; $lineStart = [0, 0]; $stack = []; break;
                case 'ET': $flush(); $stack = []; break;
                case 'Tf':
                    $name = ltrim((string)($stack[count($stack) - 2] ?? ''), '/');
                    $size = (float)($stack[count($stack) - 1] ?? 10) ?: 10.0;
                    $font = $fonts[$name] ?? null; $stack = []; break;
                case 'Tm':
                    $flush();
                    $v = array_map('floatval', array_slice($stack, -6));
                    if (count($v) === 6) { $tm = $v; $lineStart = [$v[4], $v[5]]; }
                    $stack = []; break;
                case 'Td': case 'TD':
                    $flush();
                    $v = array_map('floatval', array_slice($stack, -2));
                    if (count($v) === 2) { $lineStart = [$lineStart[0] + $v[0] * $tm[0], $lineStart[1] + $v[1] * $tm[3]]; $tm[4] = $lineStart[0]; $tm[5] = $lineStart[1]; }
                    $stack = []; break;
                case 'T*': $flush(); $stack = []; break;
                case 'Do':
                    // Plantilla (Form XObject): ARBA pone ahí las etiquetas del formulario
                    $nom = ltrim((string)end($stack), '/');
                    $fo = $this->formas()[$nom] ?? null;
                    if ($fo !== null && $prof < 3 && ($cont = $this->stream($this->objs[$fo])) !== null) {
                        $flush();
                        foreach ($this->texto($cont, $fonts, $altoPagina, $prof + 1) as $it) $out[] = $it;
                    }
                    $stack = []; break;
                case 'Tj': case "'": case '"':
                    $s = end($stack);
                    if (is_string($s) && ($s[0] === '<' || $s[0] === '(')) {
                        if ($bx === null) [$bx, $by] = $pos();
                        $buf .= $this->decodificar($s, $font);
                    }
                    $stack = []; break;
                case 'TJ':
                    $a = end($stack);
                    if (is_array($a)) {
                        if ($bx === null) [$bx, $by] = $pos();
                        foreach ($a as $e) {
                            if ($e[0] === '<' || $e[0] === '(') $buf .= $this->decodificar($e, $font);
                            elseif (is_numeric($e) && (float)$e < -250) $buf .= ' ';
                        }
                    }
                    $stack = []; break;
                default:
                    if (preg_match('/^[A-Za-z*]+$/', $t)) { $stack = []; break; } // otro operador
                    $stack[] = $t;
            }
        }
        $flush();
        return $out;
    }
}
