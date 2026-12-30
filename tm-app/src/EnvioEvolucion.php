<?php
declare(strict_types=1);

namespace TM;

/**
 * Envío automático de la evolución de facturación (Mis Comprobantes) a los clientes que lo eligen.
 * - Todos los lunes: la semana anterior (lunes a domingo), el acumulado del mes y el gráfico de las semanas del mes.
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
     * Datos de un tipo: 'semanal' (la semana y la anterior, para la variación) o 'mensual' (12 meses cerrados).
     * @return array{d:array, p:array}
     */
    private static function informe(array $c, string $tipo, array $per): array
    {
        $fin = new \DateTimeImmutable($per['hasta']);
        $desde = $tipo === 'semanal'
            ? (new \DateTimeImmutable($per['desde']))->modify('-1 week')->format('Y-m-d')
            : $fin->modify('first day of this month')->modify('-11 month')->format('Y-m-d');
        $p = self::param($c, $desde, $per['hasta'], $tipo === 'semanal' ? 'semana' : 'mes');
        return ['d' => EvolucionFacturacion::datos((int)$c['id'], $p), 'p' => $p];
    }

    private static function param(array $c, string $desde, string $hasta, string $agrupar): array
    {
        return EvolucionFacturacion::parametros($c, ['vista' => 'rango', 'desde' => $desde, 'hasta' => $hasta, 'agrupar' => $agrupar, 'medida' => 'total', 'serie' => 'ambas']);
    }

    /** Totales del último período y la venta del anterior (para el cuerpo del mail). */
    private static function resumen(array $d): array
    {
        $b = $d['baldes']; $n = count($b);
        $u = $b[$n - 1] ?? ['ve' => 0, 'co' => 0, 'vi' => 0, 'ci' => 0];
        $a = $b[$n - 2] ?? null;
        return ['ve' => (float)$u['ve'], 'co' => (float)$u['co'], 'vi' => (float)$u['vi'], 'ci' => (float)$u['ci'],
                've_ant' => $a ? (float)$a['ve'] : null];
    }

    private static function plata(float $v): string { return '$ ' . number_format($v, 2, ',', '.'); }

    private static function variacion(float $hoy, ?float $antes, string $contra): string
    {
        if ($antes === null || abs($antes) < 0.01) return '';
        $pct = ($hoy - $antes) / abs($antes) * 100;
        return ($pct >= 0 ? '▲ +' : '▼ ') . number_format($pct, 1, ',', '.') . '% ' . $contra;
    }

    private static function pesos(float $v): string { return ($v < 0 ? '−' : '') . '$ ' . number_format(abs($v), 0, ',', '.'); }

    /** Monto corto para las etiquetas del gráfico: $ 1,2 M · $ 845 mil. */
    private static function corto(float $v): string
    {
        $a = abs($v); $sg = $v < 0 ? '−' : '';
        if ($a >= 1e6) return $sg . '$ ' . number_format($a / 1e6, $a >= 1e7 ? 1 : 2, ',', '.') . ' M';
        if ($a >= 1e3) return $sg . '$ ' . number_format($a / 1e3, 0, ',', '.') . ' mil';
        return $sg . '$ ' . number_format($a, 0, ',', '.');
    }

    private const C_V = '#2a65a3';   // ventas (mismos colores que el PDF)
    private const C_C = '#e08a2c';   // compras
    private const C_NAVY = '#13283f';
    private const C_GRIS = '#5b6875';

    /** Resumen: período · ventas · compras · diferencia (tabla con estilos en línea, apta para cualquier cliente de correo). */
    private static function tablaHtml(array $filas, bool $mono): string
    {
        // Período arriba (fila completa) y debajo ventas · compras · diferencia: entra en el ancho de un celular
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $th = 'padding:8px 6px 6px;font-size:11px;color:' . self::C_GRIS . ';font-weight:600;text-transform:uppercase;letter-spacing:.3px;border-bottom:1px solid #e1e8ef';
        $h = '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin:6px 0 18px;background:#f5f8fb;border:1px solid #e1e8ef;border-radius:8px">'
           . '<tr><td width="34%" align="right" style="' . $th . ';padding-left:12px">Ventas</td><td width="33%" align="right" style="' . $th . '">Compras</td><td width="33%" align="right" style="' . $th . ';padding-right:12px">' . ($mono ? 'Diferencia' : 'Dif. de IVA') . '</td></tr>';
        foreach ($filas as $i => [$rot, $v, $c, $var, $difIva]) {
            $dif = $mono ? $v - $c : $difIva;
            $bd = $i < count($filas) - 1 ? 'border-bottom:1px solid #e1e8ef;' : '';
            $val = 'font-size:14px;color:' . self::C_NAVY . ';vertical-align:top;white-space:nowrap';
            $h .= '<tr><td colspan="3" style="padding:10px 12px 2px;font-size:12px;color:' . self::C_GRIS . ';font-weight:600">' . $e($rot) . '</td></tr>'
                . '<tr><td align="right" style="' . $bd . 'padding:2px 6px 10px 12px;' . $val . ';font-weight:700">' . $e(self::pesos($v))
                . ($var !== '' ? '<div style="font-size:11px;font-weight:400;color:' . self::C_GRIS . ';white-space:normal">' . $e($var) . '</div>' : '') . '</td>'
                . '<td align="right" style="' . $bd . 'padding:2px 6px 10px;' . $val . '">' . $e(self::pesos($c)) . '</td>'
                . '<td align="right" style="' . $bd . 'padding:2px 12px 10px 6px;' . $val . ';font-weight:700">' . $e(self::pesos($dif)) . '</td></tr>';
        }
        return $h . '</table>';
    }

    private static function tablaTexto(array $filas, bool $mono): string
    {
        $t = '';
        foreach ($filas as [$rot, $v, $c, $var, $difIva]) {
            $t .= "$rot\n  Ventas: " . self::pesos($v) . ($var !== '' ? " ($var)" : '') . "\n  Compras: " . self::pesos($c)
                . ($mono ? "\n  Diferencia: " . self::pesos($v - $c) : "\n  Diferencia de IVA: " . self::pesos($difIva)) . "\n";
        }
        return rtrim($t);
    }

    /**
     * Gráfico de barras horizontales hecho con tablas (sin imágenes ni scripts: se ve igual en Gmail, Outlook y el celular,
     * aunque el cliente de correo bloquee las imágenes). Dos barras por período: ventas y compras.
     */
    private static function graficoHtml(array $baldes, string $titulo, callable $etq): string
    {
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $max = 0.0;
        foreach ($baldes as $b) $max = max($max, (float)$b['ve'], (float)$b['co']);
        if ($max <= 0) return '';
        $barra = function (float $v, string $color) use ($max, $e): string {
            $pct = $v > 0 ? max(1, (int)round($v / $max * 100)) : 0;
            $b = $pct ? '<table role="presentation" cellpadding="0" cellspacing="0" width="' . $pct . '%" style="width:' . $pct . '%"><tr><td height="9" bgcolor="' . $color . '" style="height:9px;background:' . $color . ';border-radius:0 3px 3px 0;font-size:0;line-height:0">&nbsp;</td></tr></table>' : '';
            return '<tr><td style="padding:1px 0">' . $b . '</td><td width="78" align="right" style="width:78px;padding:1px 0 1px 6px;font-size:11px;color:' . self::C_GRIS . ';white-space:nowrap">' . $e(self::corto($v)) . '</td></tr>';
        };
        $h = '<p style="margin:4px 0 6px;font-size:13px;font-weight:700;color:' . self::C_NAVY . '">' . $e($titulo) . '</p>'
           . '<p style="margin:0 0 8px;font-size:12px;color:' . self::C_GRIS . '">'
           . '<span style="display:inline-block;width:10px;height:10px;background:' . self::C_V . ';border-radius:2px;vertical-align:middle"></span> Ventas &nbsp; '
           . '<span style="display:inline-block;width:10px;height:10px;background:' . self::C_C . ';border-radius:2px;vertical-align:middle"></span> Compras</p>'
           . '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin:0 0 18px">';
        foreach ($baldes as $b) {
            $h .= '<tr><td width="66" style="width:66px;padding:4px 8px 4px 0;font-size:12px;color:' . self::C_NAVY . ';vertical-align:middle;white-space:nowrap;border-bottom:1px solid #eef2f6">' . $e($etq($b)) . '</td>'
                . '<td style="padding:4px 0;border-bottom:1px solid #eef2f6"><table role="presentation" cellpadding="0" cellspacing="0" width="100%">'
                . $barra((float)$b['ve'], self::C_V) . $barra((float)$b['co'], self::C_C) . '</table></td></tr>';
        }
        return $h . '</table>';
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

        $ultima = null; $hayDatos = false; $filas = []; $graf = [];
        $mono = str_starts_with((string)($c['condicion_iva'] ?? ''), 'Monotributo');
        $ML = EvolucionFacturacion::MESES_L; $M = EvolucionFacturacion::MESES;
        foreach ($tipos as $t => $per) {
            $r = self::informe($c, $t, $per);
            $ultima = $r['d']['ultima'] ?? $ultima;
            if (abs($r['d']['totV']) > 0.004 || abs($r['d']['totC']) > 0.004) $hayDatos = true;
            $s = self::resumen($r['d']);
            $a = new \DateTimeImmutable($per['desde']); $b = new \DateTimeImmutable($per['hasta']);
            if ($t === 'semanal') {
                $rot = 'Semana ' . $a->format('j') . ($a->format('n') !== $b->format('n') ? ' ' . $M[(int)$a->format('n')] : '') . '–' . $b->format('j') . ' ' . $M[(int)$b->format('n')];
                $filas[] = [$rot, $s['ve'], $s['co'], self::variacion($s['ve'], $s['ve_ant'], 'vs. semana anterior'), $s['vi'] - $s['ci']];
                // Semanas del mes en el que empieza la semana, del 1 hasta esta (semana 1 = 1 barra, semana 3 = 3 barras).
                // El primer lunes del mes la semana cruza al mes nuevo: queda el mes que cerró, completo por semanas.
                $mIni = $a->modify('first day of this month');
                $mFin = min($b, $a->modify('last day of this month'));
                $dm = EvolucionFacturacion::datos($cid, self::param($c, $mIni->format('Y-m-d'), $mFin->format('Y-m-d'), 'semana'));
                // Acumulado del mes (del 1 al domingo). El primer lunes del mes no va: ahí está el resumen del mes cerrado
                if (!isset($tipos['mensual'])) {
                    $filas[] = ['Acumulado ' . $ML[(int)$b->format('n')] . ' (1 al ' . $b->format('j') . ')', (float)$dm['totV'], (float)$dm['totC'], '', (float)$dm['ivaV'] - (float)$dm['ivaC']];
                }
                $graf[] = self::graficoHtml($dm['baldes'], 'Semanas de ' . $ML[(int)$mIni->format('n')] . ' ' . $mIni->format('Y'), function ($x) use ($M) {
                    $xa = new \DateTimeImmutable($x['a']); $xb = new \DateTimeImmutable($x['b']);
                    return $xa->format('j') . ($xa != $xb ? '–' . $xb->format('j') : '') . ' ' . $M[(int)$xb->format('n')];
                });
            } else {
                $filas[] = [ucfirst($per['titulo']), $s['ve'], $s['co'], self::variacion($s['ve'], $s['ve_ant'], 'vs. mes anterior'), $s['vi'] - $s['ci']];
                $graf[] = self::graficoHtml($r['d']['baldes'], 'Últimos 12 meses', fn($x) => $x['etq']);
            }
        }
        if (!$hayDatos) return ['estado' => 'sin_datos', 'detalle' => 'No hay comprobantes en Mis Comprobantes para el período.'];

        $conMes = isset($tipos['mensual']);
        $tSem = $pers['semana']['titulo'];
        $asunto = 'Evolución de tu facturación: ' . (isset($tipos['semanal']) ? $tSem : '') . ($conMes ? (isset($tipos['semanal']) ? ' y ' : '') . $pers['mes']['titulo'] : '');
        $parrafos = [($conMes && isset($tipos['semanal'])
                ? "Te enviamos la evolución de ventas y compras de la $tSem y el resumen de {$pers['mes']['titulo']}."
                : ($conMes ? "Te enviamos el resumen de ventas y compras de {$pers['mes']['titulo']}." : "Te enviamos la evolución de ventas y compras de la $tSem."))
            . ' Abajo tenés el resumen y el gráfico.'];
        $nota = ($prueba && !$alDia ? 'ATENCIÓN (solo en la prueba): Mis Comprobantes de este cliente no está actualizado después del ' . date('d/m', strtotime($pers['semana']['hasta'])) . '; el envío automático espera a que se actualice. ' : '')
              . 'Datos de Mis Comprobantes de ARCA' . ($ultima ? ', con comprobantes registrados hasta el ' . date('d/m/Y', strtotime($ultima)) : '') . '.'
              . ' Importes con IVA.';
        $notaDif = $mono ? 'Diferencia = ventas − compras.'
            : 'Diferencia de IVA = IVA de ventas (débito) − IVA de compras (crédito). Si es positiva, es un estimado del IVA a pagar, sin considerar retenciones, percepciones ni saldos a favor anteriores. Si es negativa, es saldo a favor.';
        $host = ($_SERVER['HTTP_HOST'] ?? '') ?: 'clientes.tmestudio.com.ar';

        if ($simular) return ['estado' => 'simulado', 'detalle' => 'A ' . implode(', ', $mails) . ' · ' . $asunto . ''];

        Correo::html(implode(', ', $mails), ($prueba ? '[Prueba] ' : '') . $asunto, [
            'titulo' => 'Evolución de tu facturación',
            'preencabezado' => $parrafos[0],
            'parrafos' => $parrafos,
            'extra_html' => self::tablaHtml($filas, $mono)
                . '<p style="margin:-8px 0 18px;font-size:12px;line-height:1.45;color:' . self::C_GRIS . '">' . htmlspecialchars($notaDif, ENT_QUOTES, 'UTF-8') . '</p>'
                . implode('', $graf),
            'extra_texto' => self::tablaTexto($filas, $mono) . "\n\n" . $notaDif,
            'boton' => ['Ver en el portal', 'https://' . $host . '/login.php'],
            'nota' => $nota,
        ]);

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
