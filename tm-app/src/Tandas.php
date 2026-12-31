<?php
declare(strict_types=1);

namespace TM;

/**
 * Circuito mensual de liquidación y envío al cliente, en tandas:
 *  1 · Personales y sueldos (recibos, autónomos, monotributo)   días 1 al 3
 *  2 · Seguridad social y agentes (F931, SICORE, ARBA agente)     días 3 al 8
 *  3 · IVA e IIBB                                                 días 8 al 20
 *  4 · Cierre: resumen impositivo del mes                         último día hábil
 * El "mes" es el de los vencimientos (AAAA-MM); lo liquidado es del período anterior.
 */
final class Tandas
{
    public const TANDAS = [
        // Se muestran sólo por número; 'que' es una ayuda corta de lo que suele ir en cada una
        1 => ['nombre' => 'Tanda 1', 'corto' => 'Tanda 1', 'que' => 'sueldos, autónomos y monotributo', 'desde' => 1, 'hasta' => 3],
        // 1.1: recibos de SAC (aguinaldo), sólo en junio y diciembre; se guarda como 11
        11 => ['nombre' => 'Tanda 1.1', 'corto' => 'Tanda 1.1', 'que' => 'recibos SAC', 'desde' => null, 'hasta' => null],
        2 => ['nombre' => 'Tanda 2', 'corto' => 'Tanda 2', 'que' => 'F931 y agentes de recaudación', 'desde' => 3, 'hasta' => 8],
        3 => ['nombre' => 'Tanda 3', 'corto' => 'Tanda 3', 'que' => 'IVA e Ingresos Brutos', 'desde' => 8, 'hasta' => 20],
        4 => ['nombre' => 'Tanda 4', 'corto' => 'Tanda 4', 'que' => 'resumen de cierre', 'desde' => null, 'hasta' => null],
    ];

    /** Tanda por defecto de cada impuesto (se puede cambiar en Envíos del mes). */
    public const POR_DEFECTO = [
        'AUTONOMOS' => 1, 'MONOTRIBUTO' => 1,
        'F931' => 2, 'SICORE' => 2, 'SICORE_Q1' => 2, 'ARBA_PERC' => 2, 'ARBA_RET' => 2, 'ARBA_RET_Q1' => 2,
        'IVA' => 3, 'IIBB_ARBA' => 3, 'IIBB_CABA' => 3, 'IIBB_CM' => 3,
    ];

    /** Días hábiles antes del vencimiento en que una tanda no enviada pasa a "atención". */
    public const AVISO_DIAS = 2;

    public static function asegurarTablas(): void
    {
        static $ok = false; if ($ok) return; $ok = true;
        Liquidaciones::asegurarTablas();   // obligacion_pagos.vencimiento y demás columnas que se leen acá
        Db::exec("CREATE TABLE IF NOT EXISTS tanda_impuesto (codigo VARCHAR(20) PRIMARY KEY, tanda TINYINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS tanda_envios (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cliente_id INT NOT NULL, mes CHAR(7) NOT NULL, tanda TINYINT NOT NULL,
            enviado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, usuario VARCHAR(120) NULL, para VARCHAR(400) NULL,
            adjuntos INT NOT NULL DEFAULT 0, total DECIMAL(16,2) NULL, detalle VARCHAR(1000) NULL,
            KEY (cliente_id, mes, tanda)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** @return array<string,int> codigo => tanda (1..3) */
    public static function mapa(): array
    {
        self::asegurarTablas();
        $m = [];
        foreach (array_keys(Obligaciones::catalogo()) as $cod) $m[$cod] = self::POR_DEFECTO[$cod] ?? 3;
        foreach (Db::all('SELECT codigo, tanda FROM tanda_impuesto') as $r) if (isset($m[$r['codigo']])) $m[$r['codigo']] = max(1, min(3, (int)$r['tanda']));
        return $m;
    }

    public static function guardarMapa(array $m): void
    {
        self::asegurarTablas();
        foreach ($m as $cod => $t) {
            if (!isset(Obligaciones::catalogo()[$cod])) continue;
            $t = max(1, min(3, (int)$t));
            if ((self::POR_DEFECTO[$cod] ?? 3) === $t) Db::exec('DELETE FROM tanda_impuesto WHERE codigo=?', [$cod]);
            else Db::exec('REPLACE INTO tanda_impuesto (codigo, tanda) VALUES (?, ?)', [$cod, $t]);
        }
    }

    /** "2026-12" → período liquidado "202611". */
    public static function periodoLiquidado(string $mes): string
    {
        return (new \DateTimeImmutable($mes . '-01'))->modify('-1 month')->format('Ym');
    }

    /** Número para mostrar: 1, 1.1, 2, 3, 4. */
    public static function num(int $t): string
    {
        return $t === 11 ? '1.1' : (string)$t;
    }

    /** ¿Hay tanda de SAC este mes? (junio y diciembre) */
    public static function haySac(string $mes): bool
    {
        return in_array(substr($mes, 5, 2), ['06', '12'], true);
    }

    /** Plazo de la tanda de SAC: 30/06 (1ª cuota) o 18/12 (2ª cuota). */
    public static function limiteSac(string $mes): string
    {
        return substr($mes, 5, 2) === '06' ? substr($mes, 0, 4) . '-06-30' : substr($mes, 0, 4) . '-12-18';
    }

    /** Tandas que corresponden al mes, en orden. */
    public static function delMesLista(string $mes): array
    {
        return self::haySac($mes) ? [1, 11, 2, 3, 4] : [1, 2, 3, 4];
    }

    public static function rango(string $mes, int $t): string
    {
        if ($t === 11) return 'hasta el ' . date('d/m', strtotime(self::limiteSac($mes)));
        $d = self::TANDAS[$t];
        if ($d['desde'] === null) return 'último día hábil';
        return 'del ' . $d['desde'] . ' al ' . $d['hasta'];
    }

    /** Último día hábil del mes (lunes a viernes). */
    public static function ultimoHabil(string $mes): string
    {
        $d = new \DateTimeImmutable(date('Y-m-t', strtotime($mes . '-01')));
        while ((int)$d->format('N') > 5) $d = $d->modify('-1 day');
        return $d->format('Y-m-d');
    }

    /**
     * Estado de las 4 tandas de un cliente en un mes.
     * @param array|null $oblMes obligaciones del mes de ese cliente (de Obligaciones::delMes), para no repetir consultas
     * @return array<int, array> tanda => items, recibos, estado (nada|falta|lista|enviada), alerta, enviado, limite, total, docs
     */
    public static function delCliente(int $cid, string $mes, ?array $oblMes = null, ?array $archivos = null): array
    {
        self::asegurarTablas();
        $anio = (int)substr($mes, 0, 4); $m = (int)substr($mes, 5, 2);
        $per = self::periodoLiquidado($mes);
        $mapa = self::mapa();
        $oblMes ??= array_values(array_filter(Obligaciones::delMes($anio, $m), fn($o) => (int)$o['id'] === $cid));
        $archivos ??= Liquidaciones::archivos($cid);
        $veps = [];
        foreach (Db::all('SELECT codigo, periodo, importe, vencimiento, fecha FROM obligacion_pagos WHERE cliente_id=?', [$cid]) as $v) $veps[$v['codigo'] . '|' . $v['periodo']] = $v;
        $envios = [];
        foreach (Db::all('SELECT tanda, enviado, para, total, usuario FROM tanda_envios WHERE cliente_id=? AND mes=? ORDER BY id', [$cid, $mes]) as $e) $envios[(int)$e['tanda']] = $e;
        $hoy = date('Y-m-d');
        $out = [];
        foreach ([1, 2, 3] as $t) {
            $items = [];
            foreach ($oblMes as $o) {
                if (($mapa[$o['codigo']] ?? 3) !== $t) continue;
                $docs = $archivos[$o['codigo']][$o['periodo']] ?? [];
                $v = $veps[$o['codigo'] . '|' . $o['periodo']] ?? null;
                $items[] = [
                    'codigo' => $o['codigo'], 'periodo' => $o['periodo'], 'vence' => $o['fecha'], 'estado' => $o['estado'],
                    'liquidado' => in_array($o['estado'], ['cumplida', 'programado'], true),
                    'debito' => $o['estado'] === 'programado' || ($o['forma_pago'] ?? '') === 'debito',
                    'docs' => $docs, 'vep' => isset($docs['VEP']) ? $v : null,
                    'pagar' => isset($docs['VEP']) && $v && (float)$v['importe'] > 0 ? (float)$v['importe'] : 0.0,
                    'vep_sin_importe' => isset($docs['VEP']) && (!$v || $v['importe'] === null),
                ];
            }
            $recibos = $t === 1 ? Liquidaciones::recibos($cid, $per) : [];
            $nDocs = count($recibos) + array_sum(array_map(fn($i) => count($i['docs']), $items));
            $limite = sprintf('%s-%02d', $mes, self::TANDAS[$t]['hasta']);
            $vtos = array_filter(array_column($items, 'vence'));
            if ($vtos) $limite = min($limite, self::restarHabiles(min($vtos), self::AVISO_DIAS));
            $env = $envios[$t] ?? null;
            // Lo que va por débito automático y no tiene comprobantes no hay que mandarlo
            $aEnviar = array_filter($items, fn($i) => !($i['debito'] && !$i['docs']));
            if (!$aEnviar && !$recibos) $estado = 'nada';
            elseif ($env) $estado = 'enviada';
            elseif (array_filter($items, fn($i) => !$i['liquidado'])) $estado = 'falta';
            elseif ($nDocs === 0) $estado = 'sin_docs';
            else $estado = 'lista';
            $out[$t] = ['items' => $items, 'recibos' => $recibos, 'docs' => $nDocs, 'estado' => $estado, 'enviado' => $env,
                'limite' => $limite, 'alerta' => !$env && !in_array($estado, ['nada', 'enviada'], true) && $hoy >= $limite,
                'total' => array_sum(array_column($items, 'pagar')),
                'sin_importe' => array_values(array_filter($items, fn($i) => $i['vep_sin_importe']))];
        }
        // 1.1 · recibos de SAC (junio y diciembre): los CUILSAC.pdf de la carpeta de Sueldos de ese mismo mes
        $rs = self::haySac($mes) ? Liquidaciones::recibos($cid, str_replace('-', '', $mes), true) : [];
        // Sólo para quien tiene empleados (F931) o ya tiene recibos SAC en la carpeta
        if (self::haySac($mes) && ($rs || isset(Obligaciones::delCliente($cid)['F931']))) {
            $env = $envios[11] ?? null;
            $lim = self::limiteSac($mes);
            $est = !$rs ? 'nada' : ($env ? 'enviada' : 'lista');
            $out[11] = ['items' => [], 'recibos' => $rs, 'docs' => count($rs), 'estado' => $est, 'enviado' => $env, 'limite' => $lim,
                'alerta' => $est === 'lista' && $hoy >= self::restarHabiles($lim, self::AVISO_DIAS), 'total' => 0.0, 'sin_importe' => [], 'sac' => true];
        }
        // 4 · cierre
        $envC = Db::one("SELECT creado FROM sync_log WHERE proceso='reporte_cierre' AND ok=1 AND cliente_id=? AND detalle LIKE ? ORDER BY id DESC LIMIT 1", [$cid, $per . '%']);
        $lim = self::ultimoHabil($mes);
        $out[4] = ['items' => [], 'recibos' => [], 'docs' => 0, 'estado' => $envC ? 'enviada' : ($oblMes ? 'lista' : 'nada'),
            'enviado' => $envC ? ['enviado' => $envC['creado']] : null, 'limite' => $lim, 'alerta' => !$envC && $oblMes && $hoy >= $lim, 'total' => 0.0, 'sin_importe' => []];
        // Orden de muestra: 1, 1.1, 2, 3, 4
        $ord = [];
        foreach (self::delMesLista($mes) as $k) if (isset($out[$k])) $ord[$k] = $out[$k];
        return $ord;
    }

    /** IDs de Drive de todos los comprobantes de una tanda (para mandarla entera). */
    public static function archivosDeTanda(array $tanda): array
    {
        $ids = array_column($tanda['recibos'], 'id');
        foreach ($tanda['items'] as $i) foreach ($i['docs'] as $d) $ids[] = $d['id'];
        return $ids;
    }

    public static function registrar(int $cid, string $mes, int $t, string $usuario, array $mails, int $adjuntos, float $total, string $detalle): void
    {
        self::asegurarTablas();
        Db::exec('INSERT INTO tanda_envios (cliente_id, mes, tanda, usuario, para, adjuntos, total, detalle) VALUES (?,?,?,?,?,?,?,?)',
            [$cid, $mes, $t, mb_substr($usuario, 0, 120), mb_substr(implode(', ', $mails), 0, 400), $adjuntos, $total, mb_substr($detalle, 0, 1000)]);
    }

    private static function restarHabiles(string $fecha, int $n): string
    {
        $d = new \DateTimeImmutable($fecha);
        while ($n > 0) { $d = $d->modify('-1 day'); if ((int)$d->format('N') <= 5) $n--; }
        return $d->format('Y-m-d');
    }

    public const ETQ_ESTADO = [
        'nada' => ['Sin nada este mes', 't-mut'], 'falta' => ['Falta liquidar', 't-amb'], 'sin_docs' => ['Sin comprobantes en Drive', 't-amb'],
        'lista' => ['Lista para enviar', 't-blue'], 'enviada' => ['Enviada', 't-ok'],
    ];
}
