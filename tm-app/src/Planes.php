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
        // Detalle de pagos del plan (MISFACILIDADES-MMAA.pdf): cuota = número, o 0 para "Pago a cuenta"
        Db::exec("CREATE TABLE IF NOT EXISTS arca_plan_pagos (
            cliente_id INT NOT NULL,
            nro_plan VARCHAR(20) NOT NULL,
            cuota SMALLINT NOT NULL,
            concepto VARCHAR(40) NOT NULL,
            capital DECIMAL(16,2) NULL,
            interes DECIMAL(16,2) NULL,
            resarcitorio DECIMAL(16,2) NULL,
            total DECIMAL(16,2) NULL,
            fecha DATE NULL,
            medio VARCHAR(40) NULL,
            estado VARCHAR(60) NULL,
            PRIMARY KEY (cliente_id, nro_plan, cuota)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if (!Db::one("SHOW COLUMNS FROM arca_planes LIKE 'pagos_al'")) {
            Db::exec("ALTER TABLE arca_planes ADD COLUMN pagos_al DATE NULL, ADD COLUMN pagos_archivo VARCHAR(300) NULL");
        }
    }

    /** ¿Es el cronograma de un plan de Mis Facilidades? (por el contenido) */
    public static function es(string $bytes): bool
    {
        if (!str_starts_with(ltrim(substr($bytes, 0, 20)), '%PDF')) return false;
        $t = self::texto($bytes);
        return $t !== '' && preg_match('/N[úu]mero de Plan:/iu', $t) && preg_match('/Consolidaci[óo]n:/iu', $t) && !preg_match('/Estado de Cuota/iu', $t);
    }

    /** ¿Es el detalle de pagos de un plan (columna "Estado de Cuota")? */
    public static function esPagos(string $bytes): bool
    {
        if (!str_starts_with(ltrim(substr($bytes, 0, 20)), '%PDF')) return false;
        $t = self::texto($bytes);
        return $t !== '' && preg_match('/N[úu]mero de Plan:/iu', $t) && preg_match('/Estado de Cuota/iu', $t);
    }

    /** Lee el detalle de pagos: [cuit, nombre, nro_plan, fecha_consolidacion, pagos => [...]] */
    public static function leerPagos(string $bytes): array
    {
        $t = self::texto($bytes);
        if (!preg_match('/CUIT:\s*(\d{2}-?\d{8}-?\d)/', $t, $mc) || !preg_match('/N[úu]mero de Plan:\s*([A-Z0-9-]+)/iu', $t, $mp)) {
            throw new RuntimeException('No se pudo leer la CUIT o el número de plan del detalle de pagos.');
        }
        preg_match('/Nombre\s*y\s*Apellido:\s*(.+?)(?:\s{2,}|\n|$)/iu', $t, $mn);
        preg_match('/Consolidaci[óo]n:\s*(\d{2}\/\d{2}\/\d{4})/iu', $t, $mf);
        $num = '[\d.]+(?:,\d+)?';
        $pagos = [];
        foreach (preg_split('/\R/', $t) as $l) {
            // "Pago a Cuenta 203.575,02 0,00 0,00 203.575,02 09/12/2026 Pago Cuota Cancelada" / "3 87708,49 ... 16/03/2027 Débito Cuota Cancelada"
            if (!preg_match("#^\s*(Pago a Cuenta|\d{1,3})\s+($num)\s+($num)\s+($num)\s+($num)\s+(\d{2}/\d{2}/\d{4})\s*(.*)$#iu", $l, $m)) continue;
            $resto = preg_split('/\s+/', trim($m[7]), 2);
            $esPc = !ctype_digit($m[1]);
            $pagos[] = ['cuota' => $esPc ? 0 : (int)$m[1], 'concepto' => $esPc ? 'Pago a cuenta' : 'Cuota ' . (int)$m[1],
                'capital' => self::num($m[2]), 'interes' => self::num($m[3]), 'resarcitorio' => self::num($m[4]), 'total' => self::num($m[5]),
                'fecha' => self::fecha($m[6]), 'medio' => $resto[0] ?? null, 'estado' => trim($resto[1] ?? '')];
        }
        return ['cuit' => preg_replace('/\D/', '', $mc[1]), 'nombre' => trim($mn[1] ?? ''), 'nro_plan' => strtoupper($mp[1]),
                'fecha_consolidacion' => isset($mf[1]) ? self::fecha($mf[1]) : null, 'pagos' => $pagos];
    }

    /** Guarda el detalle de pagos; si el cronograma todavía no está, deja el plan registrado sin cuotas. */
    public static function importarPagos(int $clienteId, array $d, string $archivo, ?string $al = null): void
    {
        self::asegurarTablas();
        if (!Db::one('SELECT 1 FROM arca_planes WHERE cliente_id=? AND nro_plan=?', [$clienteId, $d['nro_plan']])) {
            Db::exec('INSERT INTO arca_planes (cliente_id, nro_plan, fecha_consolidacion, cuotas) VALUES (?,?,?,0)', [$clienteId, $d['nro_plan'], $d['fecha_consolidacion']]);
        }
        Db::exec('UPDATE arca_planes SET pagos_al=?, pagos_archivo=? WHERE cliente_id=? AND nro_plan=?', [$al ?? date('Y-m-d'), mb_substr($archivo, 0, 300), $clienteId, $d['nro_plan']]);
        Db::exec('DELETE FROM arca_plan_pagos WHERE cliente_id=? AND nro_plan=?', [$clienteId, $d['nro_plan']]);
        foreach ($d['pagos'] as $p) {
            Db::exec('REPLACE INTO arca_plan_pagos (cliente_id, nro_plan, cuota, concepto, capital, interes, resarcitorio, total, fecha, medio, estado) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [$clienteId, $d['nro_plan'], $p['cuota'], $p['concepto'], $p['capital'], $p['interes'], $p['resarcitorio'], $p['total'], $p['fecha'], $p['medio'], $p['estado']]);
        }
        Db::log('planes', $clienteId, true, "Plan {$d['nro_plan']} · detalle de pagos · " . count($d['pagos']) . ' pago(s)');
    }

    /** Un pago cuenta como hecho si la cuota quedó cancelada / pagada. */
    public static function pagoOk(?string $estado): bool
    {
        $e = mb_strtolower((string)$estado);
        return str_contains($e, 'cancelad') || str_contains($e, 'pagad') || str_contains($e, 'abonad');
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
        // Sin REPLACE: si ya estaba el detalle de pagos, se conserva (pagos_al)
        Db::exec('INSERT INTO arca_planes (cliente_id, nro_plan, fecha_consolidacion, cuotas, capital, interes, total, archivo) VALUES (?,?,?,?,?,?,?,?)
                  ON DUPLICATE KEY UPDATE fecha_consolidacion=VALUES(fecha_consolidacion), cuotas=VALUES(cuotas), capital=VALUES(capital), interes=VALUES(interes), total=VALUES(total), archivo=VALUES(archivo)',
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
        self::asegurarTablas();
        $hoy ??= date('Y-m-d');
        $out = [];
        foreach (Db::all('SELECT * FROM arca_planes WHERE cliente_id=? ORDER BY fecha_consolidacion DESC, nro_plan', [$clienteId]) as $p) {
            $cs = Db::all('SELECT * FROM arca_plan_cuotas WHERE cliente_id=? AND nro_plan=? ORDER BY cuota', [$clienteId, $p['nro_plan']]);
            $pg = [];
            foreach (Db::all('SELECT * FROM arca_plan_pagos WHERE cliente_id=? AND nro_plan=? ORDER BY cuota', [$clienteId, $p['nro_plan']]) as $x) $pg[(int)$x['cuota']] = $x;
            $conPagos = !empty($p['pagos_al']);
            $proxima = null; $pagadas = 0; $impagas = []; $capPend = 0.0; $saldo = 0.0;
            foreach ($cs as &$c) {
                $pago = $pg[(int)$c['cuota']] ?? null;
                $c['pago'] = $pago;
                if ($pago && self::pagoOk($pago['estado'])) { $c['estado'] = 'pagada'; $pagadas++; continue; }
                if ($c['vencimiento'] >= $hoy) {
                    $c['estado'] = $proxima ? 'pendiente' : 'proxima';
                    $proxima ??= $c;
                } elseif ($conPagos && $p['pagos_al'] > ($c['vencimiento_2'] ?: $c['vencimiento'])) {
                    $c['estado'] = 'impaga'; $impagas[] = $c;          // el detalle de pagos es posterior al vencimiento y no la muestra pagada
                } elseif ($conPagos) {
                    $c['estado'] = 'sin_confirmar';                      // venció después de bajar el detalle de pagos
                } else {
                    $c['estado'] = 'debitada'; $pagadas++; continue;     // sin detalle de pagos: se supone debitada
                }
                $capPend += (float)$c['capital']; $saldo += (float)$c['total'];
            }
            unset($c);
            $p['cuotas_detalle'] = $cs;
            $p['pagos_cuenta'] = $pg[0] ?? null;
            $p['pagos_lista'] = array_values($pg);
            $p['con_pagos'] = $conPagos;
            $p['pagadas'] = $pagadas;
            $p['impagas'] = $impagas;
            $p['pendientes'] = count($cs) - $pagadas;
            $p['proxima'] = $proxima;
            $p['capital_pendiente'] = round($capPend, 2);
            $p['saldo_pendiente'] = round($saldo, 2);
            $p['ultima'] = $cs ? end($cs)['vencimiento'] : null;
            $p['sin_cronograma'] = !$cs;
            $out[] = $p;
        }
        return $out;
    }

    /** Cuotas que vencen (primer vencimiento) en el mes YYYYMM, con su estado, para "Este mes tenés que pagar". */
    public static function cuotasDelMes(int $clienteId, string $periodoVto): array
    {
        $ym = substr($periodoVto, 0, 4) . '-' . substr($periodoVto, 4, 2);
        $out = [];
        foreach (self::delCliente($clienteId) as $p) {
            foreach ($p['cuotas_detalle'] as $c) {
                if ($c['vencimiento'] && substr($c['vencimiento'], 0, 7) === $ym) $out[] = $c + ['total_cuotas' => $p['cuotas']];
            }
        }
        usort($out, fn($a, $b) => [$a['vencimiento'], $a['nro_plan']] <=> [$b['vencimiento'], $b['nro_plan']]);
        return $out;
    }
}
