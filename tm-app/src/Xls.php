<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Lector mínimo de .xls (Excel 97-2003, BIFF8) sin librerías: primera hoja, valores de celda.
 * Alcanza para las exportaciones de ARCA (Cuentas Tributarias).
 */
final class Xls
{
    /** @return array<int, array<int, string|float>> filas (desde 0) => columnas (desde 0) */
    public static function filas(string $path): array
    {
        $wb = self::stream((string)file_get_contents($path));
        return self::biff($wb);
    }

    /** Es un archivo OLE2 (Excel viejo)? */
    public static function esXls(string $path): bool
    {
        $h = @file_get_contents($path, false, null, 0, 8);
        return $h === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    }

    /** Convierte la primera hoja a CSV (separado por comas, todo entre comillas). */
    public static function aCsv(string $path, string $destino): void
    {
        $fh = fopen($destino, 'w');
        foreach (self::filas($path) as $r) {
            if (!$r) { fwrite($fh, "\n"); continue; }
            $max = max(array_keys($r));
            $out = [];
            for ($i = 0; $i <= $max; $i++) {
                $v = $r[$i] ?? '';
                if (is_float($v)) $v = floor($v) == $v && abs($v) < 1e15 ? (string)(int)$v : rtrim(rtrim(sprintf('%.6F', $v), '0'), '.');
                $out[] = $v;
            }
            // primera línea de ARCA (CUIT - Fecha de emisión...) va sola, sin comillas
            if (count($out) === 1) fwrite($fh, $out[0] . "\n");
            else fputcsv($fh, $out, ',', '"', '');
        }
        fclose($fh);
    }

    // ---------- OLE2 (Compound File) ----------

    private static function stream(string $d): string
    {
        if (substr($d, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") throw new RuntimeException('No es un archivo .xls válido.');
        $u = fn(int $o) => unpack('V', substr($d, $o, 4))[1];
        $secSize = 1 << unpack('v', substr($d, 30, 2))[1];
        $miniSize = 1 << unpack('v', substr($d, 32, 2))[1];
        $dirStart = $u(48); $cutoff = $u(56); $miniFatStart = $u(60); $difatStart = $u(68); $nDifat = $u(72);
        $sec = fn(int $n) => substr($d, 512 + $n * $secSize, $secSize);

        // DIFAT -> sectores de la FAT
        $fatSecs = [];
        for ($i = 0; $i < 109; $i++) { $v = $u(76 + 4 * $i); if ($v < 0xFFFFFFFA) $fatSecs[] = $v; }
        for ($s = $difatStart, $k = 0; $s < 0xFFFFFFFA && $k < $nDifat; $k++) {
            $b = $sec($s);
            for ($i = 0; $i < $secSize / 4 - 1; $i++) { $v = unpack('V', substr($b, 4 * $i, 4))[1]; if ($v < 0xFFFFFFFA) $fatSecs[] = $v; }
            $s = unpack('V', substr($b, $secSize - 4, 4))[1];
        }
        $fat = [];
        foreach ($fatSecs as $s) $fat = array_merge($fat, array_values(unpack('V*', $sec($s))));
        $cadena = function (int $s, array $tabla, callable $leer) {
            $o = ''; $vistos = 0;
            while ($s < 0xFFFFFFFA && isset($tabla[$s]) && $vistos++ < 1000000) { $o .= $leer($s); $s = $tabla[$s]; }
            return $o;
        };

        // Directorio
        $dir = $cadena($dirStart, $fat, $sec);
        $root = null; $wb = null;
        for ($o = 0; $o + 128 <= strlen($dir); $o += 128) {
            $len = unpack('v', substr($dir, $o + 64, 2))[1];
            if ($len < 2) continue;
            $nombre = mb_convert_encoding(substr($dir, $o, $len - 2), 'UTF-8', 'UTF-16LE');
            $e = ['tipo' => ord($dir[$o + 66]), 'inicio' => unpack('V', substr($dir, $o + 116, 4))[1], 'tam' => unpack('V', substr($dir, $o + 120, 4))[1]];
            if ($e['tipo'] === 5) $root = $e;
            if ($nombre === 'Workbook' || $nombre === 'Book') $wb = $e;
        }
        if (!$wb) throw new RuntimeException('El .xls no tiene hoja de cálculo.');

        if ($wb['tam'] >= $cutoff) return substr($cadena($wb['inicio'], $fat, $sec), 0, $wb['tam']);

        // Stream chico: está en el mini stream
        $miniStream = $cadena($root['inicio'], $fat, $sec);
        $miniFat = array_values(unpack('V*', $cadena($miniFatStart, $fat, $sec)) ?: []);
        $leerMini = fn(int $n) => substr($miniStream, $n * $miniSize, $miniSize);
        return substr($cadena($wb['inicio'], $miniFat, $leerMini), 0, $wb['tam']);
    }

    // ---------- BIFF8 ----------

    private static function biff(string $b): array
    {
        $n = strlen($b);
        // Registros: [tipo, datos], uniendo CONTINUE al registro anterior como trozos separados
        $recs = [];
        for ($p = 0; $p + 4 <= $n;) {
            ['t' => $t, 'l' => $l] = unpack('vt/vl', substr($b, $p, 4));
            $data = substr($b, $p + 4, $l);
            if ($t === 0x3C && $recs) $recs[count($recs) - 1][1][] = $data;
            else $recs[] = [$t, [$data], $p];
            $p += 4 + $l;
        }

        $sst = []; $hoja1 = null;
        foreach ($recs as [$t, $partes, $pos]) {
            if ($t === 0x85 && $hoja1 === null) $hoja1 = unpack('V', substr($partes[0], 0, 4))[1];   // BOUNDSHEET
            if ($t === 0xFC) $sst = self::sst($partes);
        }

        $filas = []; $enHoja = false; $formulaPend = null;
        foreach ($recs as [$t, $partes, $pos]) {
            if (!$enHoja) {
                if ($t === 0x809 && ($hoja1 === null || $pos === $hoja1)) $enHoja = true;   // BOF de la hoja
                continue;
            }
            $d = $partes[0];
            switch ($t) {
                case 0x0A: break 2;                                                   // EOF
                case 0xFD: ['r' => $r, 'c' => $c, 'i' => $i] = unpack('vr/vc/vx/Vi', $d); $filas[$r][$c] = $sst[$i] ?? ''; break;  // LABELSST
                case 0x203: ['r' => $r, 'c' => $c] = unpack('vr/vc', $d); $filas[$r][$c] = unpack('e', substr($d, 6, 8))[1]; break;  // NUMBER
                case 0x27E: ['r' => $r, 'c' => $c] = unpack('vr/vc', $d); $filas[$r][$c] = self::rk(unpack('V', substr($d, 6, 4))[1]); break;  // RK
                case 0xBD:                                                            // MULRK
                    ['r' => $r, 'c' => $c] = unpack('vr/vc', $d);
                    $k = (strlen($d) - 6) / 6;
                    for ($j = 0; $j < $k; $j++) $filas[$r][$c + $j] = self::rk(unpack('V', substr($d, 4 + $j * 6 + 2, 4))[1]);
                    break;
                case 0x204:                                                           // LABEL
                    ['r' => $r, 'c' => $c] = unpack('vr/vc', $d);
                    $filas[$r][$c] = self::cadenaCorta(substr($d, 6));
                    break;
                case 0x06:                                                            // FORMULA
                    ['r' => $r, 'c' => $c] = unpack('vr/vc', $d);
                    $res = substr($d, 6, 8);
                    if (substr($res, 6, 2) === "\xFF\xFF") {
                        if (ord($res[0]) === 0) $formulaPend = [$r, $c];               // el texto viene en STRING
                    } else {
                        $filas[$r][$c] = unpack('e', $res)[1];
                    }
                    break;
                case 0x207:                                                           // STRING (resultado de fórmula)
                    if ($formulaPend) { $filas[$formulaPend[0]][$formulaPend[1]] = self::cadenaCorta($d); $formulaPend = null; }
                    break;
            }
        }
        ksort($filas);
        foreach ($filas as &$f) ksort($f);
        unset($f);
        return $filas;
    }

    private static function rk(int $v): float
    {
        if ($v & 2) { $sv = ($v & 0x80000000) ? $v - 0x100000000 : $v; $x = (float)($sv >> 2); }
        else $x = unpack('e', "\0\0\0\0" . pack('V', $v & 0xFFFFFFFC))[1];
        return ($v & 1) ? $x / 100 : $x;
    }

    /** Cadena BIFF8 con largo de 16 bits (LABEL, STRING). */
    private static function cadenaCorta(string $d): string
    {
        $len = unpack('v', substr($d, 0, 2))[1];
        $flags = ord($d[2] ?? "\0");
        $o = 3;
        if ($flags & 0x08) $o += 2;
        if ($flags & 0x04) $o += 4;
        return ($flags & 0x01) ? mb_convert_encoding(substr($d, $o, $len * 2), 'UTF-8', 'UTF-16LE')
                               : mb_convert_encoding(substr($d, $o, $len), 'UTF-8', 'ISO-8859-1');
    }

    /** Tabla de cadenas compartidas, respetando los cortes CONTINUE. */
    private static function sst(array $partes): array
    {
        $pi = 0; $p = 8; $cur = $partes[0];
        $tot = unpack('V', substr($cur, 4, 4))[1];
        $leer = function (int $k) use (&$pi, &$p, &$cur, $partes): string {
            $o = '';
            while ($k > 0) {
                if ($p >= strlen($cur)) { $pi++; if (!isset($partes[$pi])) break; $cur = $partes[$pi]; $p = 0; }
                $tomo = min($k, strlen($cur) - $p);
                $o .= substr($cur, $p, $tomo); $p += $tomo; $k -= $tomo;
            }
            return $o;
        };
        $out = [];
        for ($i = 0; $i < $tot; $i++) {
            $hdr = $leer(3);
            if (strlen($hdr) < 3) break;
            $len = unpack('v', substr($hdr, 0, 2))[1];
            $flags = ord($hdr[2]);
            $runs = ($flags & 0x08) ? unpack('v', $leer(2))[1] : 0;
            $ext = ($flags & 0x04) ? unpack('V', $leer(4))[1] : 0;
            $ancho = ($flags & 0x01) ? 2 : 1;
            $s = ''; $faltan = $len;
            while ($faltan > 0) {
                if ($p >= strlen($cur)) {                                // el texto sigue en un CONTINUE: arranca con su propio byte de opciones
                    $pi++; if (!isset($partes[$pi])) break;
                    $cur = $partes[$pi]; $p = 0;
                    $ancho = (ord($cur[$p]) & 0x01) ? 2 : 1; $p++;
                }
                $pueden = intdiv(strlen($cur) - $p, $ancho);
                $tomo = min($faltan, $pueden);
                $chunk = substr($cur, $p, $tomo * $ancho); $p += $tomo * $ancho; $faltan -= $tomo;
                $s .= $ancho === 2 ? mb_convert_encoding($chunk, 'UTF-8', 'UTF-16LE') : mb_convert_encoding($chunk, 'UTF-8', 'ISO-8859-1');
            }
            if ($runs) $leer(4 * $runs);
            if ($ext) $leer($ext);
            $out[] = $s;
        }
        return $out;
    }
}
