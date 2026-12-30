<?php
declare(strict_types=1);

namespace TM;

/**
 * Envío automático de la evolución de facturación (Mis Comprobantes) a los clientes que lo eligen.
 * - Todos los lunes: la semana anterior (lunes a domingo), con las 8 últimas semanas para ver la tendencia.
 * - El primer lunes de cada mes, en el mismo mail: el mes anterior, con los 12 últimos meses cerrados.
 * Siempre ventas y compras. Lo dispara bin/envio_evolucion.php (cron de lunes a miércoles: si el lunes Mis Comprobantes
 * todavía no se actualizó, se manda el día que se actualice).
 * Cada envío queda registrado (cliente, tipo, período) para no mandarlo dos veces.
 */
final class EnvioEvolucion
{
    public static function asegurarTablas(): void
    {
        if (!Db::one("SHOW COLUMNS FROM clientes LIKE 'envio_evolucion'")) {
            Db::exec("ALTER TABLE clientes ADD COLUMN envio_evolucion TINYINT(1) NOT NULL DEFAULT 0");
        }
        Db::exec("CREATE TABLE IF NOT EXISTS evolucion_envios (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cliente_id INT NOT NULL,
            tipo VARCHAR(10) NOT NULL,
            periodo VARCHAR(10) NOT NULL,
            destinatarios VARCHAR(500) NOT NULL,
            enviado DATETIME NOT NULL,
            UNIQUE KEY uk_envio (cliente_id, tipo, periodo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function activar(int $clienteId, bool $si): void
    {
        self::asegurarTablas();
        Db::exec('UPDATE clientes SET envio_evolucion=? WHERE id=?', [$si ? 1 : 0, $clienteId]);
    }

    /** Último envío de un cliente (para mostrar en la ficha). */
    public static function ultimo(int $clienteId): ?array
    {
        self::asegurarTablas();
        return Db::one('SELECT tipo, periodo, enviado, destinatarios FROM evolucion_envios WHERE cliente_id=? ORDER BY enviado DESC LIMIT 1', [$clienteId]);
    }

    /**
     * Qué corresponde mandar en una fecha (un lunes): la semana anterior y, si es el primer lunes del mes, el mes anterior.
     * @return array{semana: array{periodo:string,desde:string,hasta:string,titulo:string}, mes: ?array{periodo:string,desde:string,hasta:string,titulo:string}}
     */
    public static function periodos(\DateTimeImmutable $hoy): array
    {
        $lunes = $hoy->modify('monday this week');
        $semIni = $lunes->modify('-7 day'); $semFin = $lunes->modify('-1 day');
        $M = EvolucionFacturacion::MESES; $ML = EvolucionFacturacion::MESES_L;
        $tSem = 'semana del ' . $semIni->format('j') . ($semIni->format('n') !== $semFin->format('n') ? ' de ' . $ML[(int)$semIni->format('n')] : '')
              . ' al ' . $semFin->format('j') . ' de ' . $ML[(int)$semFin->format('n')];
        $out = ['semana' => ['periodo' => $semIni->format('o-\WW'), 'desde' => $semIni->format('Y-m-d'), 'hasta' => $semFin->format('Y-m-d'), 'titulo' => $tSem], 'mes' => null];
        if ((int)$lunes->format('j') <= 7) {
            $mIni = $lunes->modify('first day of last month');
            $out['mes'] = ['periodo' => $mIni->format('Y-m'), 'desde' => $mIni->format('Y-m-d'), 'hasta' => $mIni->modify('last day of this month')->format('Y-m-d'),
                'titulo' => $ML[(int)$mIni->format('n')] . ' ' . $mIni->format('Y')];
        }
        return $out;
    }

    /**
     * Arma el PDF de un tipo: 'semanal' (8 semanas hasta el domingo) o 'mensual' (12 meses cerrados).
     * @return array{nombre:string, pdf:string, d:array, p:array}
     */
    private static function informe(array $c, string $tipo, array $per): array
    {
        $fin = new \DateTimeImmutable($per['hasta']);
        $desde = $tipo === 'semanal'
            ? (new \DateTimeImmutable($per['desde']))->modify('-7 week')->format('Y-m-d')
            : $fin->modify('first day of this month')->modify('-11 month')->format('Y-m-d');
        $p = EvolucionFacturacion::parametros($c, ['vista' => 'rango', 'desde' => $desde, 'hasta' => $per['hasta'],
            'agrupar' => $tipo === 'semanal' ? 'semana' : 'mes', 'medida' => 'total', 'serie' => 'ambas']);
        $d = EvolucionFacturacion::datos((int)$c['id'], $p);
        $r = EvolucionFacturacion::pdf($c, $p, $d);
        $cuit = (string)$c['cuit'];
        $r['nombre'] = $tipo === 'semanal'
            ? "Evolucion semanal {$cuit} al " . $fin->format('d-m-Y') . '.pdf'
            : "Evolucion mensual {$cuit} " . $fin->format('m-Y') . '.pdf';
        return $r + ['d' => $d, 'p' => $p];
    }

    /** Totales del último período del informe y del anterior (para el cuerpo del mail). */
    private static function resumen(array $d): array
    {
        $b = $d['baldes']; $n = count($b);
        $u = $b[$n - 1] ?? ['ve' => 0, 'co' => 0, 'nv' => 0, 'nc' => 0];
        $a = $b[$n - 2] ?? null;
        return ['ve' => (float)$u['ve'], 'co' => (float)$u['co'], 'nv' => (int)$u['nv'], 'nc' => (int)$u['nc'],
                've_ant' => $a ? (float)$a['ve'] : null];
    }

    private static function plata(float $v): string { return '$ ' . number_format($v, 2, ',', '.'); }

    private static function variacion(float $hoy, ?float $antes): string
    {
        if ($antes === null || abs($antes) < 0.01) return '';
        $pct = ($hoy - $antes) / abs($antes) * 100;
        return ' (' . ($pct >= 0 ? '+' : '') . number_format($pct, 1, ',', '.') . '%)';
    }

    /**
     * Envía (o simula) el mail de un cliente para la fecha dada.
     * $para: si viene, se manda solo ahí (prueba) y no se registra ni se controla el duplicado.
     * @return array{estado:string, detalle:string}  estado: enviado | ya_enviado | pendiente | sin_datos | sin_email | simulado
     */
    public static function enviarCliente(array $c, \DateTimeImmutable $hoy, ?string $para = null, bool $simular = false, bool $forzar = false): array
    {
        self::asegurarTablas();
        $pers = self::periodos($hoy);
        $cid = (int)$c['id'];
        $prueba = $para !== null;
        $mails = $prueba ? [$para] : Acceso::emailsReporte($cid);
        if (!$mails) return ['estado' => 'sin_email', 'detalle' => 'El cliente no tiene email.'];

        $tipos = ['semanal' => $pers['semana']];
        if ($pers['mes']) $tipos['mensual'] = $pers['mes'];
        if (!$prueba && !$forzar) {
            foreach ($tipos as $t => $per) {
                if (Db::one('SELECT id FROM evolucion_envios WHERE cliente_id=? AND tipo=? AND periodo=?', [$cid, $t, $per['periodo']])) unset($tipos[$t]);
            }
            if (!$tipos) return ['estado' => 'ya_enviado', 'detalle' => 'Ya se había enviado.'];
        }

        // Mis Comprobantes tiene que haberse importado después de que terminó la semana (el robot baja los lunes).
        // Si todavía no, no se manda ni se registra: el cron vuelve a probar al día siguiente (corre de lunes a miércoles).
        $ultImp = Db::one("SELECT MAX(creado) AS f FROM sync_log WHERE proceso='mis_comprobantes' AND cliente_id=? AND ok=1", [$cid])['f'] ?? null;
        $alDia = $ultImp && substr((string)$ultImp, 0, 10) > $pers['semana']['hasta'];
        if (!$alDia && !$prueba) {
            return ['estado' => 'pendiente', 'detalle' => 'Mis Comprobantes no se actualizó después del ' . date('d/m', strtotime($pers['semana']['hasta']))
                . ($ultImp ? ' (última importación: ' . date('d/m', strtotime((string)$ultImp)) . ')' : ' (nunca se importó)') . '. Se manda cuando se actualice.'];
        }

        $adj = []; $datos = []; $ultima = null; $hayDatos = false;
        foreach ($tipos as $t => $per) {
            $r = self::informe($c, $t, $per);
            $ultima = $r['d']['ultima'] ?? $ultima;
            if (abs($r['d']['totV']) > 0.004 || abs($r['d']['totC']) > 0.004) $hayDatos = true;
            $s = self::resumen($r['d']);
            $rot = $t === 'semanal' ? 'Semana' : ucfirst($per['titulo']);
            $datos["Ventas · $rot"] = self::plata($s['ve']) . self::variacion($s['ve'], $s['ve_ant']);
            $datos["Compras · $rot"] = self::plata($s['co']);
            $adj[] = [$r['nombre'], 'application/pdf', $r['pdf']];
        }
        if (!$hayDatos) return ['estado' => 'sin_datos', 'detalle' => 'No hay comprobantes en Mis Comprobantes para el período.'];

        $conMes = isset($tipos['mensual']);
        $tSem = $pers['semana']['titulo'];
        $asunto = 'Evolución de tu facturación: ' . (isset($tipos['semanal']) ? $tSem : '') . ($conMes ? (isset($tipos['semanal']) ? ' y ' : '') . $pers['mes']['titulo'] : '');
        $parrafos = [($conMes && isset($tipos['semanal'])
                ? "Te enviamos la evolución de ventas y compras de la $tSem y el resumen de {$pers['mes']['titulo']}."
                : ($conMes ? "Te enviamos el resumen de ventas y compras de {$pers['mes']['titulo']}." : "Te enviamos la evolución de ventas y compras de la $tSem."))
            . ' En el PDF adjunto vas a ver ' . ($conMes ? 'las últimas semanas y los últimos 12 meses' : 'las últimas 8 semanas') . ' para comparar.'];
        $nota = ($prueba && !$alDia ? 'ATENCIÓN (solo en la prueba): Mis Comprobantes de este cliente no está actualizado después del ' . date('d/m', strtotime($pers['semana']['hasta'])) . '; el envío automático espera a que se actualice. ' : '')
              . 'Datos de Mis Comprobantes de ARCA' . ($ultima ? ', con comprobantes registrados hasta el ' . date('d/m/Y', strtotime($ultima)) : '') . '.'
              . ' La variación de ventas se compara con el período anterior. Los importes incluyen IVA.';
        $host = ($_SERVER['HTTP_HOST'] ?? '') ?: 'clientes.tmestudio.com.ar';

        if ($simular) return ['estado' => 'simulado', 'detalle' => 'A ' . implode(', ', $mails) . ' · ' . $asunto . ' · ' . count($adj) . ' PDF'];

        Correo::html(implode(', ', $mails), ($prueba ? '[Prueba] ' : '') . $asunto, [
            'titulo' => 'Evolución de tu facturación',
            'preencabezado' => $parrafos[0],
            'parrafos' => $parrafos,
            'datos' => $datos, 'datos_ancho' => 150,
            'boton' => ['Ver en el portal', 'https://' . $host . '/login.php'],
            'nota' => $nota,
        ], $adj);

        if (!$prueba) {
            foreach ($tipos as $t => $per) {
                Db::exec('INSERT INTO evolucion_envios (cliente_id, tipo, periodo, destinatarios, enviado) VALUES (?,?,?,?,NOW())
                    ON DUPLICATE KEY UPDATE destinatarios=VALUES(destinatarios), enviado=VALUES(enviado)', [$cid, $t, $per['periodo'], substr(implode(', ', $mails), 0, 500)]);
            }
            Db::log('evolucion', $cid, true, 'Evolución enviada a ' . implode(', ', $mails) . ': ' . $asunto);
        }
        return ['estado' => 'enviado', 'detalle' => 'A ' . implode(', ', $mails) . ' · ' . $asunto];
    }

    /** Corrida del cron: todos los clientes activos que eligieron el envío. */
    public static function correr(\DateTimeImmutable $hoy, bool $simular = false, bool $forzar = false, ?int $soloCliente = null): array
    {
        self::asegurarTablas();
        $w = $soloCliente ? ' AND id=' . (int)$soloCliente : '';
        $lineas = []; $cuenta = ['enviado' => 0, 'ya_enviado' => 0, 'pendiente' => 0, 'sin_datos' => 0, 'sin_email' => 0, 'simulado' => 0, 'error' => 0];
        foreach (Db::all("SELECT * FROM clientes WHERE activo=1 AND envio_evolucion=1$w ORDER BY razon_social") as $c) {
            try {
                $r = self::enviarCliente($c, $hoy, null, $simular, $forzar);
            } catch (\Throwable $e) {
                $r = ['estado' => 'error', 'detalle' => $e->getMessage()];
                Db::log('evolucion', (int)$c['id'], false, 'No se pudo enviar la evolución: ' . $e->getMessage());
            }
            $cuenta[$r['estado']]++;
            $lineas[] = $c['razon_social'] . ': ' . $r['estado'] . ' · ' . $r['detalle'];
        }
        return ['cuenta' => $cuenta, 'lineas' => $lineas];
    }
}
