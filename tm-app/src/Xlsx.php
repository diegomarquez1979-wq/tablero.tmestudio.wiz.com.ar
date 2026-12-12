<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Lector mínimo de .xlsx (primera hoja) sin librerías externas.
 * Devuelve filas como arrays indexados por columna (0 = A). Celdas vacías se omiten.
 */
final class Xlsx
{
    /** @return array<int, array<int, string|float>> filas indexadas por número de fila (1 = primera) */
    public static function filas(string $path): array
    {
        $partes = self::abrir($path);
        $sheet = self::primeraHoja($partes);
        if ($sheet === null) throw new RuntimeException('El Excel no tiene hojas legibles.');

        $shared = [];
        if (isset($partes['xl/sharedStrings.xml'])) {
            $sx = self::xml($partes['xl/sharedStrings.xml']);
            foreach ($sx->si as $si) {
                if (isset($si->t)) { $shared[] = (string)$si->t; continue; }
                $t = '';
                foreach ($si->r as $r) $t .= (string)$r->t;
                $shared[] = $t;
            }
        }

        $x = self::xml($partes[$sheet]);
        $out = [];
        foreach ($x->sheetData->row as $row) {
            $n = (int)$row['r'];
            $fila = [];
            foreach ($row->c as $c) {
                $tipo = (string)$c['t'];
                if ($tipo === 'inlineStr') { $v = (string)$c->is->t; }
                elseif (!isset($c->v)) { continue; }
                else {
                    $v = (string)$c->v;
                    if ($tipo === 's') $v = $shared[(int)$v] ?? '';
                    elseif ($tipo === '' || $tipo === 'n') $v = (float)$v;
                }
                if ($v === '') continue;
                $fila[self::col((string)$c['r'])] = $v;
            }
            if ($fila) $out[$n] = $fila;
        }
        return $out;
    }

    /** "L12" -> 11 */
    private static function col(string $ref): int
    {
        $letras = preg_replace('/\d/', '', $ref);
        $n = 0;
        foreach (str_split($letras) as $l) $n = $n * 26 + (ord($l) - 64);
        return $n - 1;
    }

    /** Fecha de Excel: acepta "dd/mm/aaaa" o número de serie. Devuelve "aaaa-mm-dd" o null. */
    public static function fecha(string|float|null $v): ?string
    {
        if ($v === null || $v === '') return null;
        if (is_float($v)) return gmdate('Y-m-d', (int)round(($v - 25569) * 86400));
        $v = trim($v);
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $v, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) return substr($v, 0, 10);
        return null;
    }

    /** Número de Excel: float directo, o texto "1.234,56" / "1234.56". */
    public static function num(string|float|null $v): float
    {
        if ($v === null || $v === '') return 0.0;
        if (is_float($v)) return $v;
        $s = preg_replace('/[^\d,.\-]/', '', $v);
        if (str_contains($s, ',')) $s = str_replace(',', '.', str_replace('.', '', $s));
        return (float)$s;
    }

    private static function xml(string $s): \SimpleXMLElement
    {
        $x = simplexml_load_string($s, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        if ($x === false) throw new RuntimeException('El Excel está dañado.');
        return $x;
    }

    private static function primeraHoja(array $partes): ?string
    {
        if (isset($partes['xl/worksheets/sheet1.xml'])) return 'xl/worksheets/sheet1.xml';
        $hojas = array_values(array_filter(array_keys($partes), fn($k) => preg_match('#^xl/worksheets/[^/]+\.xml$#', $k)));
        sort($hojas);
        return $hojas[0] ?? null;
    }

    /** @return array<string,string> nombre => contenido (solo las partes que interesan) */
    private static function abrir(string $path): array
    {
        $quiero = fn(string $n) => $n === 'xl/sharedStrings.xml' || preg_match('#^xl/worksheets/[^/]+\.xml$#', $n);
        $out = [];
        if (class_exists(\ZipArchive::class)) {
            $z = new \ZipArchive();
            if ($z->open($path) !== true) throw new RuntimeException('No se pudo abrir el Excel (¿es un .xlsx?).');
            for ($i = 0; $i < $z->numFiles; $i++) {
                $n = $z->getNameIndex($i);
                if ($quiero($n)) $out[$n] = (string)$z->getFromIndex($i);
            }
            $z->close();
            return $out;
        }
        // Sin ext-zip: lectura directa del directorio central (deflate o sin comprimir)
        $d = (string)file_get_contents($path);
        $eocd = strrpos($d, "PK\x05\x06");
        if ($eocd === false) throw new RuntimeException('No se pudo abrir el Excel (¿es un .xlsx?).');
        $e = unpack('vdisk/vcd_disk/ventries_disk/ventries/Vsize/Voffset', substr($d, $eocd + 4, 16));
        $p = $e['offset'];
        for ($i = 0; $i < $e['entries']; $i++) {
            $h = unpack('Vsig/vver/vneed/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen/vclen/vdisk/viattr/Veattr/Vlocal', substr($d, $p, 46));
            $n = substr($d, $p + 46, $h['nlen']);
            $p += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
            if (!$quiero($n)) continue;
            $l = unpack('vnlen/velen', substr($d, $h['local'] + 26, 4));
            $raw = substr($d, $h['local'] + 30 + $l['nlen'] + $l['elen'], $h['csize']);
            $out[$n] = $h['method'] === 8 ? (string)gzinflate($raw) : $raw;
        }
        return $out;
    }
}
