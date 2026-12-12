<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Planes de facilidades de pago de ARCA (Mis Facilidades): cronograma de cuotas del PDF.
 * El PDF no dice qué cuotas se pagaron: las cuotas se debitan del CBU el día 16, así que una cuota
 * cuyo primer vencimiento ya pasó se toma como debitada.
 */
final class Planes
{
    public static function asegurarTablas(): void
    {
        Db::exec("CREATE TABLE IF NOT EXISTS arca_planes (
            cliente_id INT NOT NULL,
            nro_plan VARCHAR(20) NOT NULL,
            fecha_consolidacion DATE NULL,
            cuotas SMALLINT NOT NULL DEFAULT 0,
            capital DECIMAL(16,2) NULL,
            interes DECIMAL(16,2) NULL,
            total DECIMAL(16,2) NULL,
            archivo VARCHAR(300) NULL,
            registrado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, nro_plan),
            FOREIGN KEY (cliente_id) REFERENCES clientes(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS arca_plan_cuotas (
            cliente_id INT NOT NULL,
            nro_plan VARCHAR(20) NOT NULL,
            cuota SMALLINT NOT NULL,
            capital DECIMAL(16,2) NULL,
            interes DECIMAL(16,2) NULL,
            total DECIMAL(16,2) NULL,
            vencimiento DATE NULL,
            total_2 DECIMAL(16,2) NULL,
            vencimiento_2 DATE NULL,
            PRIMARY KEY (cliente_id, nro_plan, cuota)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** ¿Es el cronograma de un plan de Mis Facilidades? (por el contenido) */
    public static function es(string $bytes): bool
    {
        if (!str_starts_with(ltrim(substr($bytes, 0, 20)), '%PDF')) return false;
        $t = self::texto($bytes);
        return $t !== '' && preg_match('/N[úu]mero de Plan:/iu', $t) && preg_match('/Consolidaci[óo]n:/iu', $t);
    }

    private static function texto(string $bytes): string
    {
        try {
            $m = new \ReflectionMethod(Liquidaciones::class, 'texto');
            $m->setAccessible(true);
            return (string)$m->invoke(null, $bytes);
        } catch (\Throwable) { return ''; }
    }

    /** "80853", "100450,2", "31.110,93" → float */
    private static function num(string $s): float
    {
        $s = trim($s);
        if ($s === '' || $s === '-') return 0.0;
        return (float)str_replace(['.', ','], ['', '.'], $s);
    }

    private static function fecha(string $s): ?string
    {
        return preg_match('#(\d{2})/(\d{2})/(\d{4})#', $s, $m) ? "$m[3]-$m[2]-$m[1]" : null;
    }

    /** @return array{cuit:string, nombre:string, nro_plan:string, fecha_consolidacion:?string, cuotas:array, capital:float, interes:float, total:float} */
    public static function leer(string $bytes): array
    {
        $t = self::texto($bytes);
        if (!preg_match('/CUIT:\s*(\d{2}-?\d{8}-?\d)/', $t, $mc) || !preg_match('/N[úu]mero de Plan:\s*([A-Z0-9-]+)/iu', $t, $mp)) {
            throw new RuntimeException('No se pudo leer la CUIT o el número de plan del PDF de Mis Facilidades.');
        }
        preg_match('/Nombre\s*y\s*Apellido:\s*(.+?)(?:\s{2,}|\n|$)/iu', $t, $mn);
        preg_match('/Consolidaci[óo]n:\s*(\d{2}\/\d{2}\/\d{4})/iu', $t, $mf);
        $lineas = preg_split('/\R/', $t);
        $cuotas = [];
        $num = '[\d.]+(?:,\d+)?';
        foreach ($lineas as $i => $l) {
            // 1 80853 31.110,93 - 111.963,93 16/12/2026
            if (!preg_match("#^\s*(\d{1,3})\s+($num)\s+($num)\s+(-|$num)\s+($num)\s+(\d{2}/\d{2}/\d{4})\s*$#", $l, $m)) continue;
            $c = ['cuota' => (int)$m[1], 'capital' => self::num($m[2]), 'interes' => self::num($m[3]), 'total' => self::num($m[5]), 'vencimiento' => self::fecha($m[6]),
                  'total_2' => null, 'vencimiento_2' => null];
            // renglón siguiente: segundo vencimiento con interés resarcitorio
            if (isset($lineas[$i + 1]) && preg_match("#^\s*($num)\s+($num)\s+($num)\s+(\d{2}/\d{2}/\d{4})\s*$#", $lineas[$i + 1], $m2)) {
                $c['total_2'] = self::num($m2[3]); $c['vencimiento_2'] = self::fecha($m2[4]);
            }
            $cuotas[$c['cuota']] = $c;
        }
        if (!$cuotas) throw new RuntimeException('El PDF del plan no tiene el cronograma de cuotas.');
        ksort($cuotas);
        $cuotas = array_values($cuotas);
        return ['cuit' => preg_replace('/\D/', '', $mc[1]), 'nombre' => trim($mn[1] ?? ''), 'nro_plan' => strtoupper($mp[1]),
                'fecha_consolidacion' => isset($mf[1]) ? self::fecha($mf[1]) : null, 'cuotas' => $cuotas,
                'capital' => round(array_sum(array_column($cuotas, 'capital')), 2), 'interes' => round(array_sum(array_column($cuotas, 'interes')), 2),
                'total' => round(array_sum(array_column($cuotas, 'total')), 2)];
    }

    /** Guarda (o reemplaza) el plan con su cronograma. */
    public static function importar(int $clienteId, array $p, string $archivo): void
    {
        self::asegurarTablas();
        Db::exec('REPLACE INTO arca_planes (cliente_id, nro_plan, fecha_consolidacion, cuotas, capital, interes, total, archivo) VALUES (?,?,?,?,?,?,?,?)',
            [$clienteId, $p['nro_plan'], $p['fecha_consolidacion'], count($p['cuotas']), $p['capital'], $p['interes'], $p['total'], mb_substr($archivo, 0, 300)]);
        Db::exec('DELETE FROM arca_plan_cuotas WHERE cliente_id=? AND nro_plan=?', [$clienteId, $p['nro_plan']]);
        foreach ($p['cuotas'] as $c) {
            Db::exec('INSERT INTO arca_plan_cuotas (cliente_id, nro_plan, cuota, capital, interes, total, vencimiento, total_2, vencimiento_2) VALUES (?,?,?,?,?,?,?,?,?)',
                [$clienteId, $p['nro_plan'], $c['cuota'], $c['capital'], $c['interes'], $c['total'], $c['vencimiento'], $c['total_2'], $c['vencimiento_2']]);
        }
        Db::log('planes', $clienteId, true, "Plan {$p['nro_plan']} · " . count($p['cuotas']) . ' cuotas · $ ' . number_format($p['total'], 2, ',', '.'));
    }

    /**
     * Planes del cliente con su situación a la fecha: cuotas debitadas (vencidas), próxima cuota y saldo pendiente.
     * @return array<int, array>
     */
    public static function delCliente(int $clienteId, ?string $hoy = null): array
    {
        if (!Db::one("SHOW TABLES LIKE 'arca_planes'")) return [];
        $hoy ??= date('Y-m-d');
        $out = [];
        foreach (Db::all('SELECT * FROM arca_planes WHERE cliente_id=? ORDER BY fecha_consolidacion DESC, nro_plan', [$clienteId]) as $p) {
            $cs = Db::all('SELECT * FROM arca_plan_cuotas WHERE cliente_id=? AND nro_plan=? ORDER BY cuota', [$clienteId, $p['nro_plan']]);
            $pend = array_values(array_filter($cs, fn($c) => $c['vencimiento'] && $c['vencimiento'] >= $hoy));
            $p['cuotas_detalle'] = $cs;
            $p['pagadas'] = count($cs) - count($pend);
            $p['pendientes'] = count($pend);
            $p['proxima'] = $pend[0] ?? null;
            $p['capital_pendiente'] = round(array_sum(array_map(fn($c) => (float)$c['capital'], $pend)), 2);
            $p['saldo_pendiente'] = round(array_sum(array_map(fn($c) => (float)$c['total'], $pend)), 2);
            $p['ultima'] = end($cs)['vencimiento'] ?? null;
            $out[] = $p;
        }
        return $out;
    }

    /** Cuotas que vencen (primer vencimiento) en el mes YYYYMM, para "Este mes tenés que pagar". */
    public static function cuotasDelMes(int $clienteId, string $periodoVto): array
    {
        if (!Db::one("SHOW TABLES LIKE 'arca_plan_cuotas'")) return [];
        $d1 = substr($periodoVto, 0, 4) . '-' . substr($periodoVto, 4, 2) . '-01';
        return Db::all("SELECT q.*, p.cuotas AS total_cuotas FROM arca_plan_cuotas q JOIN arca_planes p ON p.cliente_id=q.cliente_id AND p.nro_plan=q.nro_plan
                        WHERE q.cliente_id=? AND q.vencimiento >= ? AND q.vencimiento <= LAST_DAY(?) ORDER BY q.vencimiento, q.nro_plan", [$clienteId, $d1, $d1]);
    }
}
