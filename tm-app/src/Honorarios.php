<?php
declare(strict_types=1);

namespace TM;

/**
 * Honorarios del estudio y cuenta corriente de cada cliente (sólo administradores).
 *  - Fee mensual por cliente con vigencia ("desde AAAA-MM"): al aumentarlo queda el historial.
 *  - Cada mes se genera solo el cargo del honorario (una vez por cliente y mes).
 *  - Se registran pagos, cargos extra y ajustes. Saldo > 0 = el cliente debe.
 */
final class Honorarios
{
    public const MEDIOS = ['transferencia' => 'Transferencia', 'efectivo' => 'Efectivo', 'cheque' => 'Cheque', 'mercadopago' => 'Mercado Pago', 'debito' => 'Débito', 'otro' => 'Otro'];
    public const TIPOS = ['honorario' => 'Honorario', 'cargo' => 'Cargo extra', 'pago' => 'Pago', 'ajuste' => 'Ajuste / bonificación'];

    public static function asegurarTablas(): void
    {
        static $ok = false; if ($ok) return; $ok = true;
        Db::exec("CREATE TABLE IF NOT EXISTS hon_fees (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cliente_id INT NOT NULL, desde CHAR(7) NOT NULL, importe DECIMAL(16,2) NOT NULL,
            nota VARCHAR(200) NULL, usuario VARCHAR(120) NULL, creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_fee (cliente_id, desde)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS hon_movimientos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cliente_id INT NOT NULL, fecha DATE NOT NULL, mes CHAR(7) NULL,
            tipo VARCHAR(12) NOT NULL, concepto VARCHAR(200) NOT NULL, importe DECIMAL(16,2) NOT NULL,
            medio VARCHAR(20) NULL, clave VARCHAR(40) NULL, usuario VARCHAR(120) NULL, creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_clave (clave), KEY ix_cli (cliente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Clientes cuyo honorario está incluido en el fee de otro (p. ej. el gerente dentro del fee de la sociedad)
        Db::exec("CREATE TABLE IF NOT EXISTS hon_incluidos (
            cliente_id INT PRIMARY KEY, incluido_en INT NOT NULL, usuario VARCHAR(120) NULL, creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY ix_en (incluido_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** Cliente en cuyo fee está incluido este (id y razón social), o null. */
    public static function incluidoEn(int $cid): ?array
    {
        self::asegurarTablas();
        return Db::one('SELECT c.id, c.razon_social FROM hon_incluidos i JOIN clientes c ON c.id=i.incluido_en WHERE i.cliente_id=?', [$cid]);
    }

    /** Clientes incluidos en el fee de este. */
    public static function incluidos(int $cid): array
    {
        self::asegurarTablas();
        return Db::all('SELECT c.id, c.razon_social FROM hon_incluidos i JOIN clientes c ON c.id=i.cliente_id WHERE i.incluido_en=? ORDER BY c.razon_social', [$cid]);
    }

    public static function incluir(int $cid, int $en, string $usuario): void
    {
        self::asegurarTablas();
        if ($cid === $en) throw new \RuntimeException('Un cliente no puede estar incluido en su propio fee.');
        if (self::incluidoEn($en)) throw new \RuntimeException('Ese cliente ya está incluido en el fee de otro: elegí al que tiene el fee.');
        if (self::incluidos($cid)) throw new \RuntimeException('Este cliente tiene otros incluidos en su fee: sacalos primero.');
        Db::exec('REPLACE INTO hon_incluidos (cliente_id, incluido_en, usuario) VALUES (?,?,?)', [$cid, $en, $usuario]);
    }

    public static function quitarInclusion(int $cid): void
    {
        self::asegurarTablas();
        Db::exec('DELETE FROM hon_incluidos WHERE cliente_id=?', [$cid]);
    }

    /** Sociedades o personas vinculadas (administradores, socios) para sugerir la inclusión. */
    public static function sugerencias(int $cid): array
    {
        return Db::all('SELECT DISTINCT c.id, c.razon_social FROM cliente_vinculos v JOIN clientes c ON c.id = IF(v.persona_id=?, v.sociedad_id, v.persona_id)
                        WHERE (v.persona_id=? OR v.sociedad_id=?) AND c.activo=1 ORDER BY c.razon_social', [$cid, $cid, $cid]);
    }

    /** Fee vigente de un cliente para un mes (AAAA-MM), o null. */
    public static function fee(int $cid, string $mes): ?float
    {
        self::asegurarTablas();
        $r = Db::one('SELECT importe FROM hon_fees WHERE cliente_id=? AND desde<=? ORDER BY desde DESC LIMIT 1', [$cid, $mes]);
        return $r ? (float)$r['importe'] : null;
    }

    public static function historialFees(int $cid): array
    {
        self::asegurarTablas();
        return Db::all('SELECT * FROM hon_fees WHERE cliente_id=? ORDER BY desde DESC', [$cid]);
    }

    /**
     * Define el fee desde un mes. Actualiza los honorarios automáticos de ese mes en adelante
     * (los que ya se generaron), así el cambio impacta enseguida.
     */
    public static function guardarFee(int $cid, string $desde, float $importe, string $usuario, string $nota = ''): void
    {
        self::asegurarTablas();
        if (!preg_match('/^\d{4}-\d{2}$/', $desde)) throw new \RuntimeException('Mes inválido.');
        if ($importe < 0) throw new \RuntimeException('El importe no puede ser negativo.');
        Db::exec('INSERT INTO hon_fees (cliente_id, desde, importe, nota, usuario) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE importe=VALUES(importe), nota=VALUES(nota), usuario=VALUES(usuario)',
            [$cid, $desde, $importe, $nota ?: null, $usuario]);
        foreach (Db::all("SELECT id, mes FROM hon_movimientos WHERE cliente_id=? AND tipo='honorario' AND clave IS NOT NULL AND mes>=?", [$cid, $desde]) as $m) {
            $f = self::fee($cid, $m['mes']);
            if ($f === null || $f <= 0) Db::exec('DELETE FROM hon_movimientos WHERE id=?', [$m['id']]);
            else Db::exec('UPDATE hon_movimientos SET importe=? WHERE id=?', [$f, $m['id']]);
        }
    }

    public static function quitarFee(int $cid, int $feeId): void
    {
        self::asegurarTablas();
        $f = Db::one('SELECT desde FROM hon_fees WHERE id=? AND cliente_id=?', [$feeId, $cid]);
        if (!$f) return;
        Db::exec('DELETE FROM hon_fees WHERE id=?', [$feeId]);
        // Recalcular los honorarios automáticos desde ese mes
        foreach (Db::all("SELECT id, mes FROM hon_movimientos WHERE cliente_id=? AND tipo='honorario' AND clave IS NOT NULL AND mes>=?", [$cid, $f['desde']]) as $m) {
            $v = self::fee($cid, $m['mes']);
            if ($v === null || $v <= 0) Db::exec('DELETE FROM hon_movimientos WHERE id=?', [$m['id']]);
            else Db::exec('UPDATE hon_movimientos SET importe=? WHERE id=?', [$v, $m['id']]);
        }
    }

    /** Genera el cargo del honorario de cada mes, desde el primer fee hasta $hasta (por defecto el mes actual). */
    public static function generar(?int $cid = null, ?string $hasta = null): void
    {
        self::asegurarTablas();
        $hasta ??= date('Y-m');
        $w = $cid ? ' AND f.cliente_id=' . (int)$cid : '';
        foreach (Db::all("SELECT f.cliente_id, MIN(f.desde) AS desde FROM hon_fees f JOIN clientes c ON c.id=f.cliente_id
                          WHERE c.activo=1 AND f.cliente_id NOT IN (SELECT cliente_id FROM hon_incluidos)$w GROUP BY f.cliente_id") as $r) {
            $m = new \DateTimeImmutable($r['desde'] . '-01');
            $fin = new \DateTimeImmutable($hasta . '-01');
            for ($i = 0; $m <= $fin && $i < 120; $m = $m->modify('+1 month'), $i++) {
                $mes = $m->format('Y-m');
                $fee = self::fee((int)$r['cliente_id'], $mes);
                if ($fee === null || $fee <= 0) continue;
                Db::exec("INSERT IGNORE INTO hon_movimientos (cliente_id, fecha, mes, tipo, concepto, importe, clave, usuario) VALUES (?,?,?,'honorario',?,?,?, 'automático')",
                    [(int)$r['cliente_id'], $mes . '-01', $mes, 'Honorarios ' . self::mesTexto($mes), $fee, 'hon:' . $r['cliente_id'] . ':' . $mes]);
            }
        }
    }

    public static function registrar(int $cid, string $tipo, string $fecha, float $importe, string $concepto, ?string $medio, string $usuario, ?string $mes = null): void
    {
        self::asegurarTablas();
        if (!isset(self::TIPOS[$tipo]) || $tipo === 'honorario' && $mes === null) throw new \RuntimeException('Tipo de movimiento inválido.');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) throw new \RuntimeException('Fecha inválida.');
        if ($importe <= 0) throw new \RuntimeException('El importe tiene que ser mayor a cero.');
        if ($medio !== null && !isset(self::MEDIOS[$medio])) $medio = 'otro';
        $concepto = trim($concepto) ?: self::TIPOS[$tipo];
        Db::exec('INSERT INTO hon_movimientos (cliente_id, fecha, mes, tipo, concepto, importe, medio, usuario) VALUES (?,?,?,?,?,?,?,?)',
            [$cid, $fecha, $mes ?: substr($fecha, 0, 7), $tipo, mb_substr($concepto, 0, 200), round($importe, 2), $tipo === 'pago' ? $medio : null, $usuario]);
    }

    /** Tilde "fee pagado": registra el pago del honorario del mes con la fecha del tilde. */
    public static function marcarPagoMes(int $cid, string $mes, string $usuario): float
    {
        self::asegurarTablas();
        self::generar($cid);
        $imp = (float)(Db::one("SELECT COALESCE(SUM(importe),0) s FROM hon_movimientos WHERE cliente_id=? AND mes=? AND tipo='honorario'", [$cid, $mes])['s']);
        if ($imp <= 0) $imp = (float)(self::fee($cid, $mes) ?? 0);
        if ($imp <= 0) throw new \RuntimeException('El cliente no tiene honorario en ' . self::mesTexto($mes) . '.');
        Db::exec("INSERT INTO hon_movimientos (cliente_id, fecha, mes, tipo, concepto, importe, medio, clave, usuario) VALUES (?,?,?,'pago',?,?,'transferencia',?,?)
                  ON DUPLICATE KEY UPDATE fecha=VALUES(fecha), importe=VALUES(importe), usuario=VALUES(usuario)",
            [$cid, date('Y-m-d'), $mes, 'Pago honorarios ' . self::mesTexto($mes), $imp, 'pago:' . $cid . ':' . $mes, $usuario]);
        return $imp;
    }

    public static function desmarcarPagoMes(int $cid, string $mes): void
    {
        self::asegurarTablas();
        Db::exec('DELETE FROM hon_movimientos WHERE clave=?', ['pago:' . $cid . ':' . $mes]);
    }

    public static function borrar(int $cid, int $movId): void
    {
        self::asegurarTablas();
        $m = Db::one('SELECT clave, mes FROM hon_movimientos WHERE id=? AND cliente_id=?', [$movId, $cid]);
        if (!$m) return;
        if ($m['clave'] && str_starts_with($m['clave'], 'pago:')) { Db::exec('DELETE FROM hon_movimientos WHERE id=?', [$movId]); return; }
        if ($m['clave']) {
            // Un honorario automático borrado no se vuelve a generar: queda en 0 como "bonificado"
            Db::exec("UPDATE hon_movimientos SET importe=0, concepto=CONCAT(concepto, ' (bonificado)') WHERE id=?", [$movId]);
            return;
        }
        Db::exec('DELETE FROM hon_movimientos WHERE id=?', [$movId]);
    }

    /** Signo del movimiento en el saldo: cargos suman deuda, pagos y ajustes la restan. */
    public static function signo(string $tipo): int
    {
        return in_array($tipo, ['pago', 'ajuste'], true) ? -1 : 1;
    }

    public static function saldo(int $cid, ?string $hastaFecha = null): float
    {
        self::asegurarTablas();
        $w = $hastaFecha ? ' AND fecha<=?' : '';
        $r = Db::one("SELECT COALESCE(SUM(CASE WHEN tipo IN ('pago','ajuste') THEN -importe ELSE importe END),0) AS s FROM hon_movimientos WHERE cliente_id=?$w",
            $hastaFecha ? [$cid, $hastaFecha] : [$cid]);
        return round((float)$r['s'], 2);
    }

    /** Movimientos con saldo acumulado (del más viejo al más nuevo). */
    public static function cuenta(int $cid): array
    {
        self::asegurarTablas();
        $s = 0.0; $out = [];
        foreach (Db::all('SELECT * FROM hon_movimientos WHERE cliente_id=? ORDER BY fecha, id', [$cid]) as $m) {
            $s += self::signo($m['tipo']) * (float)$m['importe'];
            $out[] = $m + ['saldo' => round($s, 2)];
        }
        return $out;
    }

    /**
     * Resumen del mes para todos los clientes activos.
     * @return array<int, array> cliente + fee, honorario del mes, cargos extra del mes, pagado en el mes, saldo, meses de deuda, estado
     */
    public static function resumenMes(string $mes): array
    {
        self::generar(null, date('Y-m'));   // los cargos se generan hasta el mes actual; un mes futuro se muestra proyectado
        $finMes = date('Y-m-t', strtotime($mes . '-01'));
        $out = [];
        $en = []; $inc = [];
        foreach (Db::all('SELECT i.cliente_id, i.incluido_en, c.razon_social AS en_nombre, d.razon_social AS inc_nombre FROM hon_incluidos i
                          JOIN clientes c ON c.id=i.incluido_en JOIN clientes d ON d.id=i.cliente_id') as $r) {
            $en[(int)$r['cliente_id']] = ['id' => (int)$r['incluido_en'], 'razon_social' => $r['en_nombre']];
            $inc[(int)$r['incluido_en']][] = ['id' => (int)$r['cliente_id'], 'razon_social' => $r['inc_nombre']];
        }
        foreach (Db::all('SELECT id, cuit, razon_social FROM clientes WHERE activo=1 ORDER BY razon_social') as $c) {
            $cid = (int)$c['id'];
            $fee = self::fee($cid, $mes);
            $hon = (float)(Db::one("SELECT COALESCE(SUM(importe),0) s FROM hon_movimientos WHERE cliente_id=? AND mes=? AND tipo='honorario'", [$cid, $mes])['s']);
            if ($mes > date('Y-m') && $fee) $hon = $fee;   // proyectado
            $extras = Db::all("SELECT concepto, importe FROM hon_movimientos WHERE cliente_id=? AND mes=? AND tipo='cargo' AND importe>0 ORDER BY fecha", [$cid, $mes]);
            $extra = array_sum(array_map(fn($x) => (float)$x['importe'], $extras));
            $pag = (float)(Db::one("SELECT COALESCE(SUM(importe),0) s FROM hon_movimientos WHERE cliente_id=? AND tipo='pago' AND fecha BETWEEN ? AND ?", [$cid, $mes . '-01', $finMes])['s']);
            $ult = Db::one("SELECT fecha, importe FROM hon_movimientos WHERE cliente_id=? AND tipo='pago' ORDER BY fecha DESC, id DESC LIMIT 1", [$cid]);
            $saldo = self::saldo($cid, $finMes);
            $tiene = $fee !== null || Db::one('SELECT 1 FROM hon_movimientos WHERE cliente_id=? LIMIT 1', [$cid]);
            $meses = $fee && $fee > 0 && $saldo > 0.5 ? $saldo / $fee : 0;
            if (isset($en[$cid]) && !Db::one('SELECT 1 FROM hon_movimientos WHERE cliente_id=? AND importe>0 LIMIT 1', [$cid])) $estado = 'incluido';
            elseif (!$tiene) $estado = 'sin_fee';
            elseif ($saldo <= 0.5) $estado = $saldo < -0.5 ? 'a_favor' : 'al_dia';
            elseif ($saldo <= $hon + $extra + 0.5) $estado = 'debe_mes';
            else $estado = 'atrasado';
            $out[] = $c + ['fee' => $fee, 'honorario' => $hon, 'extra' => $extra, 'pagado' => $pag, 'saldo' => $saldo, 'meses' => $meses,
                'estado' => $estado, 'ultimo_pago' => $ult, 'incluido_en' => $en[$cid] ?? null, 'incluye' => $inc[$cid] ?? [], 'extras_det' => array_column($extras, 'concepto'),
                'pago_mes' => Db::one('SELECT fecha, importe FROM hon_movimientos WHERE clave=?', ['pago:' . $cid . ':' . $mes])];
        }
        return $out;
    }

    public const ESTADOS = [
        'al_dia' => ['Al día', 't-ok'], 'a_favor' => ['Saldo a favor', 't-ok'], 'debe_mes' => ['Debe 1 mes', 't-amb'],
        'atrasado' => ['Atrasado', 't-red'], 'sin_fee' => ['Sin fee', 't-mut'], 'incluido' => ['Incluido en otro fee', 't-blue'],
    ];

    public static function mesTexto(string $mes): string
    {
        $m = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        return $m[(int)substr($mes, 5, 2)] . ' ' . substr($mes, 0, 4);
    }
}
