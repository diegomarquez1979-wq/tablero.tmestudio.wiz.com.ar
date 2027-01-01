<?php
declare(strict_types=1);

namespace TM;

/**
 * Envío automático de la evolución de facturación (Mis Comprobantes) a los clientes que lo eligen. Un mail por semana, los lunes:
 * - La semana anterior (lunes a domingo), el acumulado del mes y un gráfico con las semanas del mes hasta esa.
 * - La semana nunca se mezcla con el mes siguiente: si cruza de mes, se informa solo la parte del mes que termina y ese mail
 *   muestra todas las semanas del mes. El envío siguiente arranca de 0 con el mes nuevo (sus primeros días entran en el
 *   acumulado y en el gráfico). No hay resumen mensual: el mes lo cubre el reporte con todos los impuestos que manda el estudio.
 * - Responsables inscriptos (personas humanas y sociedades): además, diferencia de IVA (débito − crédito) como estimado del
 *   IVA a pagar. Monotributo y exentos: solo ventas y compras.
 * Lo dispara bin/envio_evolucion.php (cron de lunes a miércoles: espera a que Mis Comprobantes se actualice después del domingo).
 * Cada envío queda registrado (cliente, semana) para no mandarlo dos veces.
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
     * La semana a informar en una fecha: la anterior al lunes de esa semana, recortada al mes en que empieza.
     * @return array{periodo:string, desde:string, hasta:string, domingo:string, completa:bool, cierre:bool, titulo:string, mes:string}
     */
    public static function periodos(\DateTimeImmutable $hoy): array
    {
        $ML = EvolucionFacturacion::MESES_L;
        $lunes = $hoy->modify('monday this week');
        $ini = $lunes->modify('-7 day'); $dom = $lunes->modify('-1 day');
        $finMes = $ini->modify('last day of this month');
        $fin = $dom > $finMes ? $finMes : $dom;
        $titulo = 'semana del ' . $ini->format('j') . ' al ' . $fin->format('j') . ' de ' . $ML[(int)$fin->format('n')];
        return ['periodo' => $ini->format('Y-m-d'), 'desde' => $ini->format('Y-m-d'), 'hasta' => $fin->format('Y-m-d'), 'domingo' => $dom->format('Y-m-d'),
            'completa' => $fin == $dom, 'cierre' => $fin->format('Y-m-d') === $finMes->format('Y-m-d'), 'titulo' => $titulo,
            'mes' => $ML[(int)$ini->format('n')] . ' ' . $ini->format('Y')];
    }

    private static function param(array $c, string $desde, string $hasta, string $agrupar): array
    {
        return EvolucionFacturacion::parametros($c, ['vista' => 'rango', 'desde' => $desde, 'hasta' => $hasta, 'agrupar' => $agrupar, 'medida' => 'total', 'serie' => 'ambas']);
    }

    /** Razón social para el saludo: «BOCADOS URBANOS SRL» → «Bocados Urbanos SRL» (si viene toda en mayúsculas). */
    public static function nombre(string $rs): string
    {
        $rs = trim(preg_replace('/\s+/', ' ', $rs));
        if ($rs === '' || mb_strtoupper($rs) !== $rs) return $rs;
        $siglas = ['SRL', 'SA', 'SAS', 'SAU', 'SC', 'SH', 'SCA', 'SE', 'UTE', 'S.R.L.', 'S.A.', 'S.A.S.', 'S.H.'];
        $chicas = ['de', 'del', 'la', 'las', 'los', 'y', 'e'];
        $out = [];
        foreach (explode(' ', mb_strtolower($rs)) as $k => $w) {
            if (in_array(mb_strtoupper($w), $siglas, true)) $out[] = mb_strtoupper($w);
            elseif ($k > 0 && in_array($w, $chicas, true)) $out[] = $w;
            else $out[] = mb_convert_case($w, MB_CASE_TITLE);
        }
        return implode(' ', $out);
    }

    /** Responsable inscripto (persona humana o sociedad): es a quien aplica la diferencia de IVA. */
    public static function esRI(array $c): bool
    {
        return str_contains((string)($c['condicion_iva'] ?? ''), 'Responsable Inscripto');
    }

    private static function num(float $v): string { return ($v < 0 ? '−' : '') . number_format(abs($v), 0, ',', '.'); }

    private static function pesos(float $v): string { return ($v < 0 ? '−' : '') . '$ ' . number_format(abs($v), 0, ',', '.'); }

    /** Monto corto para las etiquetas del gráfico: $ 1,2 M · $ 845 mil. */
    private static function corto(float $v): string
    {
        $a = abs($v); $sg = $v < 0 ? '−' : '';
        if ($a >= 1e6) return $sg . '$ ' . number_format($a / 1e6, $a >= 1e7 ? 1 : 2, ',', '.') . ' M';
        if ($a >= 1e3) return $sg . '$ ' . number_format($a / 1e3, 0, ',', '.') . ' mil';
        return $sg . '$ ' . number_format($a, 0, ',', '.');
    }

    private const C_V = '#2a65a3';   // ventas (mismos colores que la pantalla de evolución)
    private const C_C = '#e08a2c';   // compras
    private const C_NAVY = '#13283f';
    private const C_GRIS = '#5b6875';

    /**
     * Resumen con los conceptos en filas y los períodos en columnas (Semana · Acumulado del mes): entra en el ancho de un celular.
     * $cols: [['t1', 't2', 've' total, 'vi', 'co' total, 'ci', 'tend' => [pct|null, 'contra']], ...]
     * RI: ventas brutas, IVA ventas, compras brutas, IVA compras, diferencia de IVA. Otros: ventas y compras (totales).
     */
    private static function filasResumen(bool $ri, array $iibb = []): array
    {
        if (!$ri) return [['Ventas', fn($c) => $c['ve'], 'fuerte'], ['Compras', fn($c) => $c['co'], 'fuerte']];
        $bruto = fn($c) => $c['ve'] - $c['vi'];
        $f = [['Ventas brutas', $bruto, 'fuerte'], ['IVA ventas', fn($c) => $c['vi'], 'normal'],
              ['Compras brutas', fn($c) => $c['co'] - $c['ci'], 'fuerte'], ['IVA compras', fn($c) => $c['ci'], 'normal'],
              ['Posición IVA', fn($c) => $c['vi'] - $c['ci'], 'total']];
        if ($iibb) {
            // Posición IIBB = ventas brutas × alícuota (con CM: × coeficiente × alícuota de cada jurisdicción, y el detalle debajo)
            $tasa = array_sum(array_column($iibb['items'], 1));
            $f[] = ['Posición IIBB' . ($iibb['cm'] ? '' : ' · ' . $iibb['items'][0][0]), fn($c) => $bruto($c) * $tasa, 'iibb'];
            if ($iibb['cm']) foreach ($iibb['items'] as [$rot, $t]) $f[] = [$rot, fn($c) => $bruto($c) * $t, 'sub'];
        }
        return $f;
    }

    private static function fmtPct(float $v): string { return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',') . '%'; }

    /**
     * Alícuotas de IIBB del cliente (solo responsables inscriptos):
     * - Convenio Multilateral: las jurisdicciones de la configuración vigente (coeficiente × alícuota); las que no tienen alícuota no suman.
     * - ARBA local: la alícuota de la última DDJJ de IIBB cargada (si declaró varias actividades, la efectiva: impuesto / ingresos).
     * @return array{cm:bool, items:array<int,array{0:string,1:float}>}|array{}  items: [rótulo, tasa sobre la venta bruta]
     */
    public static function iibb(int $cid, string $periodoYm): array
    {
        if (ConvenioMultilateral::aplica($cid) && ($cfg = ConvenioMultilateral::vigente($cid, $periodoYm))) {
            $items = [];
            foreach ($cfg['jurisdicciones'] as $j) {
                if ($j['alicuota'] === null || (float)$j['coeficiente'] <= 0) continue;
                $nom = ConvenioMultilateral::JURISDICCIONES[$j['jurisdiccion']] ?? $j['jurisdiccion'];
                $items[] = [$nom . ' · ' . self::fmtPct((float)$j['alicuota']), (float)$j['coeficiente'] * (float)$j['alicuota'] / 100];
            }
            return $items ? ['cm' => true, 'items' => $items] : [];
        }
        if (isset(Obligaciones::delCliente($cid)['IIBB_ARBA'])) {
            Arba::asegurarTablas();
            $d = Db::one('SELECT alicuota, ingresos, impuesto FROM iibb_ddjj WHERE cliente_id=? AND ingresos>0 AND impuesto IS NOT NULL ORDER BY periodo DESC LIMIT 1', [$cid]);
            if (!$d) return [];
            $tasa = (float)$d['impuesto'] / (float)$d['ingresos'];
            $una = $d['alicuota'] && !str_contains((string)$d['alicuota'], '/');
            return ['cm' => false, 'items' => [['ARBA ' . ($una ? $d['alicuota'] : self::fmtPct($tasa * 100) . ' efectiva'), $tasa]]];
        }
        return [];
    }

    private static function tendencia(?float $pct): string
    {
        if ($pct === null) return '—';
        return ($pct >= 0 ? '▲ +' : '▼ ') . number_format($pct, 1, ',', '.') . '%';
    }

    private static function pct(float $hoy, ?float $antes): ?float
    {
        return ($antes === null || abs($antes) < 0.01) ? null : ($hoy - $antes) / abs($antes) * 100;
    }

    private static function tablaHtml(array $cols, bool $ri, array $iibb = []): string
    {
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $th = 'padding:8px 6px 6px;font-size:10.5px;color:' . self::C_GRIS . ';font-weight:600;text-transform:uppercase;letter-spacing:.2px;line-height:1.25;border-bottom:1px solid #e1e8ef';
        $h = '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" class="tm-chica" style="margin:6px 0 18px;background:#f5f8fb;border:1px solid #e1e8ef;border-radius:8px">'
           . '<tr><td style="' . $th . ';padding-left:12px"></td>';
        foreach ($cols as $k => $c) $h .= '<td align="right" style="' . $th . ($k === count($cols) - 1 ? ';padding-right:12px' : '') . '">' . $e($c['t1']) . '<br>' . $e($c['t2']) . '</td>';
        $h .= '</tr>';
        foreach (self::filasResumen($ri, $iibb) as [$rot, $f, $est]) {
            $st = match ($est) { 'total' => 'border-top:2px solid ' . self::C_NAVY . ';', 'iibb' => 'border-top:1px solid #e1e8ef;', 'sub' => '', default => 'border-bottom:1px solid #e9eef3;' };
            $w = in_array($est, ['fuerte', 'total', 'iibb'], true) ? 'font-weight:700;' : '';
            $sub = $est === 'sub';
            $pad = $sub ? '3px' : '8px';
            $h .= '<tr><td style="' . $st . 'padding:' . $pad . ' 6px ' . $pad . ' ' . ($sub ? '24px' : '12px') . ';font-size:' . ($sub ? '12px' : '13px') . ';color:' . ($sub ? self::C_GRIS : self::C_NAVY) . ';' . $w . '">' . $e($rot) . '</td>';
            foreach ($cols as $k => $c) $h .= '<td align="right" style="' . $st . 'padding:' . $pad . ' ' . ($k === count($cols) - 1 ? '12px' : '6px') . ' ' . $pad . ' 6px;font-size:' . ($sub ? '12px' : '14px') . ';color:' . ($sub ? self::C_GRIS : self::C_NAVY) . ';white-space:nowrap;' . $w . '">' . $e(self::pesos((float)$f($c))) . '</td>';
            $h .= '</tr>';
        }
        // Tendencia de ventas: ▲ verde / ▼ rojo (la flecha y el signo dicen lo mismo que el color)
        $h .= '<tr><td style="border-top:1px solid #e1e8ef;padding:8px 6px 10px 12px;font-size:13px;color:' . self::C_NAVY . ';font-weight:700">Tendencia de ventas</td>';
        foreach ($cols as $k => $c) {
            [$pct, $contra] = $c['tend'];
            $col = $pct === null ? self::C_GRIS : ($pct >= 0 ? '#1d7a4c' : '#b4321f');
            $h .= '<td align="right" style="border-top:1px solid #e1e8ef;padding:8px ' . ($k === count($cols) - 1 ? '12px' : '6px') . ' 10px 6px;vertical-align:top">'
                . '<div style="font-size:14px;font-weight:700;color:' . $col . ';white-space:nowrap">' . $e(self::tendencia($pct)) . '</div>'
                . '<div style="font-size:11px;color:' . self::C_GRIS . '">' . $e($contra) . '</div></td>';
        }
        return $h . '</tr></table>';
    }

    private static function tablaTexto(array $cols, bool $ri, array $iibb = []): string
    {
        $t = '';
        foreach ($cols as $c) {
            $t .= $c['t1'] . ' ' . $c['t2'] . "\n";
            foreach (self::filasResumen($ri, $iibb) as [$rot, $f, $est]) $t .= ($est === 'sub' ? '    ' : '  ') . "$rot: " . self::pesos((float)$f($c)) . "\n";
            $t .= '  Tendencia de ventas: ' . self::tendencia($c['tend'][0]) . ($c['tend'][0] !== null ? ' ' . $c['tend'][1] : '') . "\n";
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
    /**
     * Lo mismo que el mail, sin mandarlo: para la página web (link de WhatsApp) y el mensaje de WhatsApp.
     * @return array{estado:string, detalle?:string, asunto?:string, m?:array, wa?:string}
     */
    public static function armar(array $c, \DateTimeImmutable $hoy): array
    {
        return self::enviarCliente($c, $hoy, null, false, true, true);
    }

    public static function enviarCliente(array $c, \DateTimeImmutable $hoy, ?string $para = null, bool $simular = false, bool $forzar = false, bool $armar = false): array
    {
        self::asegurarTablas();
        $per = self::periodos($hoy);
        $cid = (int)$c['id'];
        $prueba = $para !== null || $armar;
        $mails = $armar ? ['—'] : ($para !== null ? [$para] : Acceso::emailsReporte($cid));
        if (!$mails) return ['estado' => 'sin_email', 'detalle' => 'El cliente no tiene email.'];
        if (!$prueba && !$forzar && Db::one('SELECT id FROM evolucion_envios WHERE cliente_id=? AND tipo=? AND periodo=?', [$cid, 'semanal', $per['periodo']])) {
            return ['estado' => 'ya_enviado', 'detalle' => 'Ya se había enviado.'];
        }

        // Mis Comprobantes tiene que haberse importado después del domingo (el robot baja los lunes).
        // Si todavía no, no se manda ni se registra: el cron vuelve a probar (corre de lunes a miércoles).
        $ultImp = Db::one("SELECT MAX(creado) AS f FROM sync_log WHERE proceso='mis_comprobantes' AND cliente_id=? AND ok=1", [$cid])['f'] ?? null;
        $alDia = $ultImp && substr((string)$ultImp, 0, 10) > $per['domingo'];
        if (!$alDia && !$prueba) {
            return ['estado' => 'pendiente', 'detalle' => 'Mis Comprobantes no se actualizó después del ' . date('d/m', strtotime($per['domingo']))
                . ($ultImp ? ' (última importación: ' . date('d/m', strtotime((string)$ultImp)) . ')' : ' (nunca se importó)') . '. Se manda cuando se actualice.'];
        }

        $ri = self::esRI($c);
        $M = EvolucionFacturacion::MESES; $ML = EvolucionFacturacion::MESES_L;
        $a = new \DateTimeImmutable($per['desde']); $b = new \DateTimeImmutable($per['hasta']);
        $mIni = $a->modify('first day of this month');

        // Semanas del mes, del 1 a la semana informada (semana 1 = 1 barra, semana 3 = 3 barras)
        $dm = EvolucionFacturacion::datos($cid, self::param($c, $mIni->format('Y-m-d'), $per['hasta'], 'semana'));
        if (abs($dm['totV']) < 0.005 && abs($dm['totC']) < 0.005) return ['estado' => 'sin_datos', 'detalle' => 'No hay comprobantes en Mis Comprobantes para el período.'];
        $sem = end($dm['baldes']);

        $col = fn(array $x) => ['ve' => (float)$x['ve'], 'vi' => (float)$x['vi'], 'co' => (float)$x['co'], 'ci' => (float)$x['ci']];
        // Tendencia de la semana: contra la semana anterior, solo si está completa (una semana recortada por el fin de mes no compara)
        $tSem = [null, $per['completa'] ? 'sin datos de la semana anterior' : 'semana incompleta'];
        if ($per['completa']) {
            $d2 = EvolucionFacturacion::datos($cid, self::param($c, $a->modify('-7 day')->format('Y-m-d'), $per['hasta'], 'semana'));
            if (count($d2['baldes']) > 1 && abs((float)$d2['baldes'][0]['ve']) > 0.01) $tSem = [self::pct((float)$sem['ve'], (float)$d2['baldes'][0]['ve']), 'vs. semana anterior'];
        }
        // Tendencia del acumulado: contra los mismos días del mes anterior (1 al N)
        $pIni = $mIni->modify('-1 month'); $pFin = min($pIni->modify('last day of this month'), $pIni->setDate((int)$pIni->format('Y'), (int)$pIni->format('n'), (int)$b->format('j')));
        $dp = EvolucionFacturacion::datos($cid, self::param($c, $pIni->format('Y-m-d'), $pFin->format('Y-m-d'), 'mes'));
        $tAcu = abs((float)$dp['totV']) > 0.01
            ? [self::pct((float)$dm['totV'], (float)$dp['totV']), 'vs. 1 al ' . $pFin->format('j') . ' ' . $M[(int)$pIni->format('n')]]
            : [null, 'sin datos del mes anterior'];
        $cols = [
            ['t1' => 'Semana', 't2' => $a->format('j') . '–' . $b->format('j') . ' ' . $M[(int)$b->format('n')], 'tend' => $tSem] + $col($sem),
            ['t1' => 'Acumulado', 't2' => $M[(int)$b->format('n')] . ' (1 al ' . $b->format('j') . ')', 'tend' => $tAcu]
                + ['ve' => (float)$dm['totV'], 'vi' => (float)$dm['ivaV'], 'co' => (float)$dm['totC'], 'ci' => (float)$dm['ivaC']],
        ];
        $iibb = $ri ? self::iibb($cid, $b->format('Ym')) : [];
        // Posición anual: de enero al mes anterior al de la semana (en enero no hay)
        $anual = '';
        $anualTxt = '';
        if ((int)$mIni->format('n') > 1) {
            $aIni = $mIni->modify('first day of january this year'); $aFin = $mIni->modify('-1 day');
            $da = EvolucionFacturacion::datos($cid, self::param($c, $aIni->format('Y-m-d'), $aFin->format('Y-m-d'), 'mes'));
            if (abs($da['totV']) > 0.004 || abs($da['totC']) > 0.004) {
                // Resumen semanal liviano: el acumulado del año en un recuadro y el mes a mes en un PDF (link firmado, sin ingresar)
                $rango = $ML[1] . ($aFin->format('n') !== '1' ? ' a ' . $ML[(int)$aFin->format('n')] : '') . ' ' . $aIni->format('Y');
                $pA = self::param($c, $aIni->format('Y-m-d'), $aFin->format('Y-m-d'), 'mes');
                $linkA = Compartir::evolucion($cid, $pA, $da['periodo'] ?? $rango)['link'];
                $vA = (float)$da['totV'] - ($ri ? (float)$da['ivaV'] : 0); $cA = (float)$da['totC'] - ($ri ? (float)$da['ivaC'] : 0);
                $celdas = [[$ri ? 'Ventas brutas' : 'Ventas', $vA], [$ri ? 'Compras brutas' : 'Compras', $cA]];
                if ($ri) $celdas[] = ['Posición IVA', (float)$da['ivaV'] - (float)$da['ivaC']];
                $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
                $anual = '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" class="tm-chica" style="margin:22px 0 18px;border:1px solid #e1e8ef;border-radius:8px;background:#ffffff">'
                    . '<tr><td colspan="' . count($celdas) . '" style="padding:10px 12px 2px;font-size:13px;font-weight:700;color:' . self::C_NAVY . '">Acumulado del año · ' . $e($rango) . '</td></tr><tr>';
                foreach ($celdas as [$rot, $val]) $anual .= '<td style="padding:4px 12px 10px;vertical-align:top"><div style="font-size:11px;color:' . self::C_GRIS . '">' . $e($rot) . '</div><div style="font-size:14px;font-weight:700;color:' . self::C_NAVY . ';white-space:nowrap">' . $e(self::pesos($val)) . '</div></td>';
                $anual .= '</tr><tr><td colspan="' . count($celdas) . '" style="padding:0 12px 12px;font-size:13px"><a href="' . $e($linkA) . '" style="color:#2a65a3;font-weight:600;text-decoration:none">Ver mes a mes (PDF) →</a></td></tr></table>';
                $anualTxt = "\n\nAcumulado del año · $rango: " . implode(' · ', array_map(fn($x) => $x[0] . ' ' . self::pesos($x[1]), $celdas)) . "\nMes a mes (PDF): $linkA";
            }
        }
        $graf = self::graficoHtml($dm['baldes'], 'Semanas de ' . $per['mes'], function ($x) use ($M) {
            $xa = new \DateTimeImmutable($x['a']); $xb = new \DateTimeImmutable($x['b']);
            return $xa->format('j') . ($xa != $xb ? '–' . $xb->format('j') : '') . ' ' . $M[(int)$xb->format('n')];
        });

        $asunto = self::nombre((string)$c['razon_social']) . ' - Evolución de facturación: ' . preg_replace('/^semana del /', '', $per['titulo']);
        $parrafos = ["Te enviamos la evolución de ventas y compras de la {$per['titulo']}."];
        $notaDif = 'Números referenciales: no es una DDJJ mensual definitiva.';
        $nota = ($prueba && !$armar && !$alDia ? 'ATENCIÓN (solo en la prueba): Mis Comprobantes de este cliente no está actualizado después del ' . date('d/m', strtotime($per['domingo'])) . '; el envío automático espera a que se actualice. ' : '')
              . 'Datos de Mis Comprobantes de ARCA' . (($dm['ultima'] ?? null) ? ', con comprobantes registrados hasta el ' . date('d/m/Y', strtotime($dm['ultima'])) : '') . '.'
              . ($ri ? '' : ' Importes totales de los comprobantes.');
        $host = ($_SERVER['HTTP_HOST'] ?? '') ?: 'clientes.tmestudio.com.ar';

        if ($simular) return ['estado' => 'simulado', 'detalle' => 'A ' . implode(', ', $mails) . ' · ' . $asunto];

        $m = [
            'titulo' => 'Evolución de tu facturación',
            'preencabezado' => $parrafos[0],
            'saludo' => 'Hola ' . self::nombre((string)$c['razon_social']) . ',',
            'parrafos' => $parrafos,
            'extra_html' => self::tablaHtml($cols, $ri, $iibb)
                . ('<p style="margin:-8px 0 18px;font-size:12px;line-height:1.45;color:' . self::C_GRIS . '">' . htmlspecialchars($notaDif, ENT_QUOTES, 'UTF-8') . '</p>')
                . $graf . $anual,
            'extra_texto' => self::tablaTexto($cols, $ri, $iibb) . "\n\n" . $notaDif . $anualTxt,
            'boton' => ['Ver en el portal', 'https://' . $host . '/login.php'],
            'nota' => $nota,
        ];
        if ($armar) {
            // Mensaje de WhatsApp: las cifras principales en el chat (con *negrita* de WhatsApp) y el detalle con gráficos en el link
            $wa = '*Evolución de facturación · ' . $per['titulo'] . "*\n" . 'Hola ' . self::nombre((string)$c['razon_social']) . ",\n";
            foreach ($cols as $cc) {
                $wa .= "\n*" . $cc['t1'] . ' ' . $cc['t2'] . "*\n";
                foreach (self::filasResumen($ri, $iibb) as [$rot, $f, $est]) if ($est !== 'normal' && $est !== 'sub') $wa .= '• ' . $rot . ': ' . self::pesos((float)$f($cc)) . "\n";
                if ($cc['tend'][0] !== null) $wa .= '• Tendencia de ventas: ' . self::tendencia($cc['tend'][0]) . ' ' . $cc['tend'][1] . "\n";
            }
            $wa .= "\n_" . $notaDif . '_';
            return ['estado' => 'armado', 'asunto' => $asunto, 'm' => $m, 'wa' => $wa, 'periodo' => $per['periodo']];
        }
        Correo::html(implode(', ', $mails), ($prueba ? '[Prueba] ' : '') . $asunto, $m);

        if (!$prueba) {
            Db::exec('INSERT INTO evolucion_envios (cliente_id, tipo, periodo, destinatarios, enviado) VALUES (?,?,?,?,NOW())
                ON DUPLICATE KEY UPDATE destinatarios=VALUES(destinatarios), enviado=VALUES(enviado)', [$cid, 'semanal', $per['periodo'], substr(implode(', ', $mails), 0, 500)]);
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
