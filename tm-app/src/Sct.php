<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Importación del CSV de deudas de "Sistema de Cuentas Tributarias" (ARCA).
 * Formato: 1ª línea "CUIT - Fecha de emisión: dd/mm/aaaa -  Fecha Intereses: dd/mm/aaaa",
 * luego encabezado y filas separadas por coma con valores tipo ="..." .
 * Cada importación es una foto completa: reemplaza la foto de esa fecha.
 */
final class Sct
{
    public static function asegurarColumnas(): void
    {
        $cols = array_column(Db::all('SHOW COLUMNS FROM sct_snapshots'), 'Field');
        $nuevas = [
            'establecimiento'  => 'VARCHAR(20) NULL',
            'subconcepto'      => 'VARCHAR(200) NULL',
            'ant_cuota'        => 'VARCHAR(20) NULL',
            'vencimiento'      => 'DATE NULL',
            'int_resarcitorio' => 'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'int_punitorio'    => 'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'fecha_intereses'  => 'DATE NULL',
        ];
        foreach ($nuevas as $c => $def) {
            if (!in_array($c, $cols, true)) Db::exec("ALTER TABLE sct_snapshots ADD COLUMN `$c` $def");
        }
    }

    /** ¿El archivo es una exportación de SCT? Devuelve [cuit, fechaEmision, fechaIntereses] o null. */
    public static function detectar(string $path): ?array
    {
        $fh = fopen($path, 'r');
        if (!$fh) return null;
        $l = (string)fgets($fh);
        fclose($fh);
        $l = preg_replace('/^\xEF\xBB\xBF/', '', $l);
        if (!preg_match('/^(\d{11})\s*-\s*Fecha de emisi.n:\s*(\d{2})\/(\d{2})\/(\d{4})(?:.*Fecha Intereses:\s*(\d{2})\/(\d{2})\/(\d{4}))?/u', $l, $m)) return null;
        return [$m[1], "$m[4]-$m[3]-$m[2]", isset($m[7]) ? "$m[7]-$m[6]-$m[5]" : null];
    }

    private static function limpiar(string $v): string
    {
        $v = trim($v);
        if (preg_match('/^="(.*)"$/s', $v, $m)) $v = $m[1];
        return trim($v);
    }

    private static function num(string $v): float
    {
        $v = str_replace(['$', ' ', "\xC2\xA0"], '', self::limpiar($v));
        if ($v === '') return 0.0;
        $neg = str_starts_with($v, '-') || (str_starts_with($v, '(') && str_ends_with($v, ')'));
        $v = trim($v, '-()');
        $n = (float)str_replace(',', '.', str_replace('.', '', $v));
        return $neg ? -$n : $n;
    }

    private static function fecha(string $v): ?string
    {
        $v = self::limpiar($v);
        return preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m) ? "$m[3]-$m[2]-$m[1]" : null;
    }

    /**
     * Evolución de la deuda: cada SCT importado (por fecha de emisión) comparado con el anterior, de la más vieja a la más nueva.
     * @return array<int, array{mes:string, fecha:string, capital:float, intereses:float, total:float, favor:float, por_impuesto:array<string,float>, var:?float, var_pct:?float}>
     */
    public static function evolucion(int $clienteId, int $meses = 12): array
    {
        self::asegurarColumnas();
        $fotos = Db::all('SELECT DISTINCT fecha AS f FROM sct_snapshots WHERE cliente_id=? ORDER BY f DESC LIMIT ' . (int)$meses, [$clienteId]);
        $fechas = array_reverse(array_column($fotos, 'f'));
        if (!$fechas) return [];
        $in = implode(',', array_fill(0, count($fechas), '?'));
        $tot = [];
        foreach (Db::all("SELECT fecha, impuesto, SUM(deuda) AS cap, SUM(int_resarcitorio + int_punitorio) AS it, SUM(saldo_favor) AS fav
                          FROM sct_snapshots WHERE cliente_id=? AND fecha IN ($in) GROUP BY fecha, impuesto", array_merge([$clienteId], $fechas)) as $r) {
            $t = &$tot[$r['fecha']];
            $t ??= ['capital' => 0.0, 'intereses' => 0.0, 'favor' => 0.0, 'por_impuesto' => []];
            $t['capital'] += (float)$r['cap']; $t['intereses'] += (float)$r['it']; $t['favor'] += (float)$r['fav'];
            $imp = trim(preg_replace('/^\d+\s*-\s*/', '', (string)$r['impuesto']));
            $t['por_impuesto'][$imp] = ($t['por_impuesto'][$imp] ?? 0) + (float)$r['cap'] + (float)$r['it'];
            unset($t);
        }
        $out = []; $prev = null; $prevF = null;
        foreach ($fechas as $f) {
            $t = $tot[$f] ?? ['capital' => 0.0, 'intereses' => 0.0, 'favor' => 0.0, 'por_impuesto' => []];
            $total = $t['capital'] + $t['intereses'];
            $out[] = ['mes' => substr($f, 0, 7), 'fecha' => $f, 'capital' => $t['capital'], 'intereses' => $t['intereses'], 'total' => $total,
                'favor' => $t['favor'], 'por_impuesto' => $t['por_impuesto'],
                'var' => $prev === null ? null : $total - $prev, 'var_pct' => $prev ? ($total - $prev) / $prev * 100 : null, 'prev_fecha' => $prevF];
            $prev = $total; $prevF = $f;
        }
        return $out;
    }

    /** @return array{filas:int, fecha:string, saldo:float, intereses:float, total:float} */
    public static function importar(int $clienteId, string $cuitCliente, string $path): array
    {
        self::asegurarColumnas();
        $info = self::detectar($path);
        if (!$info) throw new RuntimeException('No parece una exportación de Cuentas Tributarias.');
        [$cuit, $fEmision, $fInt] = $info;
        if ($cuit !== $cuitCliente) throw new RuntimeException("El archivo de SCT es de la CUIT $cuit y no coincide con el cliente elegido ($cuitCliente). No se importó nada.");

        $fh = fopen($path, 'r');
        fgets($fh);                                        // línea de CUIT y fechas
        $head = fgetcsv($fh, 0, ',', '"', '');
        $col = array_flip(array_map(fn($h) => self::limpiar((string)$h), $head ?: []));
        foreach (['Impuesto', 'Concepto', 'Período', 'Vencimiento', 'Saldo'] as $r) {
            if (!isset($col[$r])) { fclose($fh); throw new RuntimeException("Falta la columna \"$r\" en el archivo de SCT."); }
        }
        $g = fn(array $row, string $c) => isset($col[$c]) ? (string)($row[$col[$c]] ?? '') : '';

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            Db::exec('DELETE FROM sct_snapshots WHERE cliente_id=? AND fecha=?', [$clienteId, $fEmision]);
            $st = $pdo->prepare('INSERT INTO sct_snapshots (cliente_id, fecha, establecimiento, impuesto, concepto, subconcepto, periodo, ant_cuota,
                    vencimiento, deuda, saldo_favor, int_resarcitorio, int_punitorio, vencido, fecha_intereses)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $filas = 0; $saldo = 0.0; $int = 0.0;
            while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
                if (count($r) < 5 || self::limpiar((string)$r[0]) === '' && self::limpiar((string)($r[1] ?? '')) === '') continue;
                $s = self::num($g($r, 'Saldo'));
                $ir = self::num($g($r, 'Int.Resarcitorio'));
                $ip = self::num($g($r, 'Int.Punitorio'));
                $venc = self::fecha($g($r, 'Vencimiento'));
                $st->execute([
                    $clienteId, $fEmision, (self::limpiar($g($r, 'Establecimiento')) !== '' ? self::limpiar($g($r, 'Establecimiento')) : null),
                    mb_substr(self::limpiar($g($r, 'Impuesto')), 0, 120), mb_substr(self::limpiar($g($r, 'Concepto')), 0, 200),
                    mb_substr(self::limpiar($g($r, 'Subconcepto')), 0, 200) ?: null, mb_substr(self::limpiar($g($r, 'Período')), 0, 10),
                    (self::limpiar($g($r, 'Ant/Cuota')) !== '' ? self::limpiar($g($r, 'Ant/Cuota')) : null), $venc,
                    max($s, 0), $s < 0 ? -$s : 0, $ir, $ip,
                    ($venc !== null && $venc < $fEmision) ? 1 : 0, $fInt,
                ]);
                $filas++; $saldo += $s; $int += $ir + $ip;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        } finally {
            fclose($fh);
        }

        Db::log('sct', $clienteId, true, sprintf('%d conceptos al %s · saldo $ %s + intereses $ %s', $filas, date('d/m/Y', strtotime($fEmision)),
            number_format($saldo, 2, ',', '.'), number_format($int, 2, ',', '.')));
        return ['filas' => $filas, 'fecha' => $fEmision, 'saldo' => $saldo, 'intereses' => $int, 'total' => $saldo + $int];
    }

    /** Última foto de SCT del cliente: detalle, totales por impuesto y totales generales. */
    public static function ultima(int $clienteId): array
    {
        self::asegurarColumnas();
        $rows = Db::all('SELECT * FROM sct_snapshots WHERE cliente_id=? AND fecha=(SELECT MAX(fecha) FROM sct_snapshots WHERE cliente_id=?)
                         ORDER BY impuesto, periodo, vencimiento', [$clienteId, $clienteId]);
        $porImp = [];
        $tot = ['saldo' => 0.0, 'resarcitorio' => 0.0, 'punitorio' => 0.0, 'total' => 0.0, 'favor' => 0.0];
        foreach ($rows as $r) {
            $k = $r['impuesto'];
            $porImp[$k] ??= ['cant' => 0, 'saldo' => 0.0, 'intereses' => 0.0, 'total' => 0.0, 'desde' => null];
            $i = (float)$r['int_resarcitorio'] + (float)$r['int_punitorio'];
            $porImp[$k]['cant']++;
            $porImp[$k]['saldo'] += (float)$r['deuda'];
            $porImp[$k]['intereses'] += $i;
            $porImp[$k]['total'] += (float)$r['deuda'] + $i;
            if ($r['vencimiento'] && ($porImp[$k]['desde'] === null || $r['vencimiento'] < $porImp[$k]['desde'])) $porImp[$k]['desde'] = $r['vencimiento'];
            $tot['saldo'] += (float)$r['deuda'];
            $tot['resarcitorio'] += (float)$r['int_resarcitorio'];
            $tot['punitorio'] += (float)$r['int_punitorio'];
            $tot['favor'] += (float)$r['saldo_favor'];
        }
        $tot['total'] = $tot['saldo'] + $tot['resarcitorio'] + $tot['punitorio'];
        uasort($porImp, fn($a, $b) => $b['total'] <=> $a['total']);
        return ['fecha' => $rows[0]['fecha'] ?? null, 'filas' => $rows, 'por_impuesto' => $porImp, 'totales' => $tot];
    }
}
