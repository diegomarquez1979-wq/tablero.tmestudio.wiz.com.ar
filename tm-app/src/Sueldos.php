<?php
declare(strict_types=1);

namespace TM;

/**
 * Circuito de liquidación de sueldos en el calendario (tareas del estudio, no vencimientos de un organismo):
 *  - Mensual (y 2ª quincena): novedades el 28 del mes; recibos del 30 (en febrero, el último día) al 2 del mes siguiente.
 *  - 1ª quincena (clientes que pagan por quincena): novedades el 14; recibos el 15.
 * Si cae sábado o domingo: las novedades pasan al viernes anterior y los recibos al lunes siguiente, salvo que ese lunes
 * sea del mes siguiente (recibos del 30): ahí, al viernes anterior. Nunca se pasa al mes siguiente.
 * Aplica a los clientes con F.931 (EMPLEADOR-APORTES SEG. SOCIAL), salvo que en la ficha se indique que el estudio
 * no liquida sus sueldos; el modo (mensual / quincenal) se elige en la ficha.
 * Lo hecho se guarda en `presentaciones` con estos códigos, igual que una obligación marcada.
 * Los recibos se marcan solos cuando aparecen en Sueldos / año / mes: CUIL.pdf (mensual), CUIL-1.pdf (1ª quincena)
 * y CUIL-2.pdf (2ª quincena).
 */
final class Sueldos
{
    public const HITOS = [
        'SUELDOS_NOV_Q1' => ['Novedades de sueldos · 1ª quincena', 'Novedades 1ª quinc.', 'Recibidas'],
        'SUELDOS_REC_Q1' => ['Recibos de sueldos · 1ª quincena', 'Recibos 1ª quinc.', 'Generados'],
        'SUELDOS_NOV'    => ['Novedades de sueldos', 'Novedades sueldos', 'Recibidas'],
        'SUELDOS_REC'    => ['Recibos de sueldos', 'Recibos sueldos', 'Generados'],
    ];
    public const MODOS = ['mensual' => 'Mensual', 'quincenal' => 'Quincenal (1ª y 2ª quincena)', 'no' => 'No los liquida el estudio'];
    /** El seguimiento arranca con las tareas desde esta fecha (lo anterior no se muestra). */
    public const DESDE = '2026-12';
    public const DESDE_FECHA = '2026-12-28';

    public static function es(string $cod): bool { return isset(self::HITOS[$cod]); }
    public static function nombre(string $cod): string { return self::HITOS[$cod][0] ?? $cod; }
    public static function corto(string $cod): string { return self::HITOS[$cod][1] ?? $cod; }
    public static function hecho(string $cod): string { return self::HITOS[$cod][2] ?? 'Hecho'; }

    public static function asegurarTablas(): void
    {
        static $ok = false; if ($ok) return; $ok = true;
        if (!Db::one("SHOW COLUMNS FROM clientes LIKE 'sueldos_modo'")) {
            Db::exec("ALTER TABLE clientes ADD COLUMN sueldos_modo VARCHAR(10) NULL");
        }
    }

    /** Modo del cliente: el elegido en la ficha o, si no eligió, mensual si tiene F.931. */
    public static function modo(int $cid): string
    {
        self::asegurarTablas();
        $m = (string)(Db::one('SELECT sueldos_modo FROM clientes WHERE id=?', [$cid])['sueldos_modo'] ?? '');
        if (isset(self::MODOS[$m])) return $m;
        return isset(Obligaciones::delCliente($cid)['F931']) ? 'mensual' : 'no';
    }

    public static function guardarModo(int $cid, string $modo): void
    {
        self::asegurarTablas();
        Db::exec('UPDATE clientes SET sueldos_modo=? WHERE id=?', [isset(self::MODOS[$modo]) ? $modo : null, $cid]);
    }

    /** Fecha del día $d del mes AAAA-MM; si cae sábado o domingo, el viernes anterior ($antes) o el lunes siguiente (si sigue en el mes). */
    private static function fecha(string $ym, int $d, bool $antes): string
    {
        $f = new \DateTimeImmutable($ym . '-01');
        $f = $f->setDate((int)$f->format('Y'), (int)$f->format('n'), min($d, (int)$f->format('t')));   // febrero: el 30 es el último día
        $n = (int)$f->format('N');
        if ($n < 6) return $f->format('Y-m-d');
        $lunes = $f->modify('+' . (8 - $n) . ' day');
        // Nunca pasa al mes siguiente: si el lunes ya es otro mes, va al viernes anterior
        if ($antes || $lunes->format('n') !== $f->format('n')) return $f->modify('-' . ($n - 5) . ' day')->format('Y-m-d');
        return $lunes->format('Y-m-d');
    }

    /**
     * Tareas de sueldos que caen en un mes (mismo formato que Obligaciones::delMes, para el panel de control).
     * Novedades 1ª quincena (14), recibos 1ª quincena (15), novedades (28) y recibos (del 30 al 2 del mes siguiente) del período,
     * en el mes en que vencen. 'inicio' = desde cuándo se generan los recibos mensuales.
     */
    public static function delMes(int $anio, int $mes, ?int $clienteId = null): array
    {
        $ym = sprintf('%04d-%02d', $anio, $mes);
        if ($ym < self::DESDE) return [];
        self::asegurarTablas();
        $w = $clienteId ? ' AND c.id=' . (int)$clienteId : '';
        $cls = Db::all("SELECT c.id, c.cuit, c.razon_social, c.inicio_actividades, c.sueldos_modo,
                               EXISTS (SELECT 1 FROM cliente_impuestos ci WHERE ci.cliente_id=c.id AND ci.codigo='F931') AS f931
                        FROM clientes c WHERE c.activo=1$w");
        $per = str_replace('-', '', $ym);
        $perAnt = (new \DateTimeImmutable($ym . '-01'))->modify('-1 month')->format('Ym');
        $ymAnt = substr($perAnt, 0, 4) . '-' . substr($perAnt, 4);
        $filas = [];
        foreach ($cls as $c) {
            $modo = isset(self::MODOS[(string)$c['sueldos_modo']]) ? (string)$c['sueldos_modo'] : ($c['f931'] ? 'mensual' : 'no');
            if ($modo === 'no') continue;
            $base = ['id' => (int)$c['id'], 'cuit' => $c['cuit'], 'razon_social' => $c['razon_social'], 'inicio_actividades' => $c['inicio_actividades'],
                     'forma_pago' => null, 'creado' => self::DESDE . '-01', 'importe' => null, 'importe_origen' => null, 'pago' => null,
                     'verif' => null, 'verif_fecha' => null, 'verif_fuente' => null, 'verif_vep' => null, 'sueldos' => $modo];
            // Períodos del mes anterior y del mes: un recibo del 30 que cae en fin de semana pasa al mes siguiente
            foreach ([[$perAnt, $ymAnt], [$per, $ym]] as [$p, $pm]) {
                if ($modo === 'quincenal') {
                    $filas[] = $base + ['codigo' => 'SUELDOS_NOV_Q1', 'periodo' => $p, 'fecha' => self::fecha($pm, 14, true)];
                    $filas[] = $base + ['codigo' => 'SUELDOS_REC_Q1', 'periodo' => $p, 'fecha' => self::fecha($pm, 15, false)];
                }
                $filas[] = $base + ['codigo' => 'SUELDOS_NOV', 'periodo' => $p, 'fecha' => self::fecha($pm, 28, true)];
                // Recibos mensuales: se generan del 30 al 2 del mes siguiente (el límite es el 2)
                $sig = (new \DateTimeImmutable($pm . '-01'))->modify('+1 month')->format('Y-m');
                $filas[] = $base + ['codigo' => 'SUELDOS_REC', 'periodo' => $p, 'fecha' => self::fecha($sig, 2, false), 'inicio' => self::fecha($pm, 30, true)];
            }
        }
        $filas = array_filter($filas, fn($f) => substr($f['fecha'], 0, 7) === $ym);
        $filas = array_values(array_filter($filas, fn($f) => $f['fecha'] >= self::DESDE_FECHA && Obligaciones::corresponde($f['inicio_actividades'] ?? null, (string)$f['periodo'], $f['fecha'])));
        if (!$filas) return [];

        $ids = implode(',', array_unique(array_map(fn($f) => (int)$f['id'], $filas)));
        $pres = []; $liq = [];
        foreach (Db::all("SELECT p.*, u.nombre AS usuario FROM presentaciones p LEFT JOIN usuarios u ON u.id=p.usuario_id
                          WHERE p.cliente_id IN ($ids) AND p.codigo LIKE 'SUELDOS%'") as $p) $pres[$p['cliente_id'] . '|' . $p['codigo'] . '|' . $p['periodo']] = $p;
        if (Db::one("SHOW TABLES LIKE 'obligacion_liquidador'")) {
            foreach (Db::all("SELECT cliente_id, codigo, periodo, usuario_id FROM obligacion_liquidador WHERE cliente_id IN ($ids) AND codigo LIKE 'SUELDOS%'") as $x)
                $liq[$x['cliente_id'] . '|' . $x['codigo'] . '|' . $x['periodo']] = (int)$x['usuario_id'];
        }
        foreach ($filas as &$f) {
            $k = $f['id'] . '|' . $f['codigo'] . '|' . $f['periodo'];
            $f['presentacion'] = $pres[$k] ?? null;
            // Recibos en Sueldos / año / mes los dan por generados: CUIL.pdf (mensual), CUIL-1.pdf (1ª quincena), CUIL-2.pdf (2ª quincena)
            $q = match (true) { $f['codigo'] === 'SUELDOS_REC_Q1' => 1, $f['codigo'] === 'SUELDOS_REC' => $f['sueldos'] === 'quincenal' ? 2 : 0, default => null };
            if (!$f['presentacion'] && $q !== null && ($r = Liquidaciones::recibos($f['id'], $f['periodo'], false, $q))) {
                $f['presentacion'] = ['fecha' => null, 'nro_transaccion' => null, 'origen' => count($r) . ' recibo' . (count($r) > 1 ? 's' : '') . ' en Drive', 'nota' => null, 'usuario' => null];
            }
            $f['liquidador_id'] = $liq[$k] ?? null;
            $f['estado'] = Obligaciones::estado($f['fecha'], $f['presentacion']);
        }
        unset($f);
        return $filas;
    }

    public static function marcar(int $cid, string $cod, string $periodo, ?string $fecha, ?int $usuarioId): void
    {
        if (!self::es($cod) || !preg_match('/^\d{6}$/', $periodo)) throw new \RuntimeException('Tarea de sueldos inválida.');
        Db::exec('INSERT INTO presentaciones (cliente_id, codigo, periodo, fecha, origen, usuario_id) VALUES (?,?,?,?,?,?)
                  ON DUPLICATE KEY UPDATE fecha=VALUES(fecha), origen=VALUES(origen), usuario_id=VALUES(usuario_id), registrado=NOW()',
            [$cid, $cod, $periodo, $fecha ?: date('Y-m-d'), 'manual', $usuarioId]);
    }
}
