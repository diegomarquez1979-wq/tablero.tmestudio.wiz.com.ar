<?php
declare(strict_types=1);

namespace TM;

/**
 * Comprobantes de IIBB ARBA (R-606M): comprobante de DDJJ, constancia de presentación (acuse) y boleta/VEP.
 * Lee el PDF por posición: cada rótulo se empareja con los valores que están en su mismo renglón.
 */
final class Arba
{
    public static function asegurarTablas(): void
    {
        Db::exec("CREATE TABLE IF NOT EXISTS iibb_ddjj (
            cliente_id INT NOT NULL,
            periodo VARCHAR(6) NOT NULL,
            nro_comprobante VARCHAR(30) NULL,
            tipo_dj VARCHAR(30) NULL,
            fecha_presentacion DATE NULL,
            vencimiento DATE NULL,
            ingresos DECIMAL(16,2) NULL,
            alicuota VARCHAR(60) NULL,
            impuesto DECIMAL(16,2) NULL,
            retenciones DECIMAL(16,2) NULL,
            retenciones_banco DECIMAL(16,2) NULL,
            percepciones DECIMAL(16,2) NULL,
            percepciones_aduana DECIMAL(16,2) NULL,
            otros DECIMAL(16,2) NULL,
            total_deducciones DECIMAL(16,2) NULL,
            saldo_dj DECIMAL(16,2) NULL,
            saldo_favor_anterior DECIMAL(16,2) NULL,
            saldo_cierre DECIMAL(16,2) NULL,
            actividades TEXT NULL,
            archivo VARCHAR(300) NULL,
            registrado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, periodo),
            FOREIGN KEY (cliente_id) REFERENCES clientes(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private static function norm(string $s): string
    {
        return preg_replace('/[^a-z0-9%]/', '', strtolower((string)iconv('UTF-8', 'ASCII//TRANSLIT', $s)));
    }

    private static function esValor(string $t): bool
    {
        return (bool)preg_match('#^\$?\s*-?\$?\s*[\d.,/ ]+$#', trim($t)) && preg_match('/\d/', $t);
    }

    private static function num(?string $t): ?float
    {
        if ($t === null) return null;
        $t = str_replace(['$', ' '], '', $t);
        if (!preg_match('/^-?[\d.]*,\d{1,2}$|^-?\d+$/', $t)) return null;
        return (float)str_replace(['.', ','], ['', '.'], $t);
    }

    private static function fecha(?string $t): ?string
    {
        return $t !== null && preg_match('#(\d{2})/(\d{2})/(\d{4})#', $t, $m) ? "$m[3]-$m[2]-$m[1]" : null;
    }

    /**
     * Valores del renglón de un rótulo (a su derecha, misma altura ±5pt), de izquierda a derecha.
     * $patron se compara contra el rótulo normalizado (sin espacios, acentos ni símbolos).
     */
    private static function valores(array $items, string $patron): array
    {
        foreach ($items as $l) {
            if (self::esValor($l['t']) || !preg_match($patron, self::norm($l['t']))) continue;
            $v = array_filter($items, fn($i) => self::esValor($i['t']) && abs($i['y'] - $l['y']) <= 5 && $i['x'] > $l['x'] && ($i['pagina'] ?? 1) === ($l['pagina'] ?? 1));
            usort($v, fn($a, $b) => $a['x'] <=> $b['x']);
            // sólo hasta el próximo rótulo del mismo renglón ("Fecha de inicio: X   Fecha de envío: Y")
            $sig = array_filter($items, fn($i) => !self::esValor($i['t']) && abs($i['y'] - $l['y']) <= 2 && $i['x'] > $l['x'] + 5);
            if ($sig) { $xs = min(array_column($sig, 'x')); $v = array_filter($v, fn($i) => $i['x'] < $xs); }
            if ($v) return array_values(array_column($v, 't'));
        }
        return [];
    }

    private static function uno(array $items, string $patron, bool $ultimo = false): ?string
    {
        $v = self::valores($items, $patron);
        return $v ? ($ultimo ? end($v) : $v[0]) : null;
    }

    public static function es(string $bytes): bool
    {
        try { $items = PdfTexto::items($bytes); } catch (\Throwable) { return false; }
        $t = self::norm(implode(' ', array_column($items, 't')));
        return (str_contains($t, 'agenciaderecaudacion') && str_contains($t, 'ingresosbrutos')) || self::esPagoElectronico($t);
    }

    /** Constancia de "Pago Electrónico" (Link / Pago Mis Cuentas) que se imprime desde IB Presentaciones. */
    private static function esPagoElectronico(string $todoNorm): bool
    {
        return str_contains($todoNorm, 'pagoelectronico') && str_contains($todoNorm, 'montoapagar') && str_contains($todoNorm, 'presentacionesdedj');
    }

    /** Lee la constancia de pago electrónico: período, monto a pagar, vencimiento y código de pago. */
    private static function leerPagoElectronico(array $items): array
    {
        $per = null; $fecha = null; $codigo = null; $nroDj = null;
        $p = self::uno($items, '/^periodo$/');
        if ($p && preg_match('/^(\d{4})(\d{2})$/', trim($p), $m)) $per = $m[1] . $m[2];
        foreach ($items as $i) {
            $t = trim($i['t']);
            if (!$per && preg_match('/^(\d{4})\s*-\s*(\d{1,2})$/', $t, $m)) $per = $m[1] . str_pad($m[2], 2, '0', STR_PAD_LEFT);
            if (!$fecha && ($i['pagina'] ?? 1) === 1 && $i['y'] < 40 && preg_match('#^\d{2}/\d{2}/\d{4}$#', $t)) $fecha = self::fecha($t);
            if (preg_match('/^\d{12,20}$/', $t)) $codigo = $t;                       // código de pago electrónico (p. ej. 0033 + CUIT)
            if (!$nroDj && preg_match('/^(\d{6,})\s*\(/', $t, $m)) $nroDj = $m[1];  // "193838882 (Cerrada)"
        }
        return ['tipo' => 'vep', 'periodo' => $per, 'fecha' => $fecha,
            'vencimiento' => self::fecha(self::uno($items, '/^fechadevencimiento/')),
            'importe' => self::num(self::uno($items, '/^montoapagar/')),
            'nro_vep' => $codigo, 'nro_comprobante' => $nroDj, 'medio' => 'Pago electrónico (Link / Pago Mis Cuentas)'];
    }

    /**
     * Lee el PDF. Devuelve ['tipo' => ddjj|acuse|vep, 'periodo' => YYYYMM, ...campos] o null si no es un comprobante de ARBA.
     */
    public static function leer(string $bytes): ?array
    {
        try { $items = PdfTexto::items($bytes); } catch (\Throwable) { return null; }
        if (!$items) return null;
        $todo = self::norm(implode(' ', array_column($items, 't')));
        if (self::esPagoElectronico($todo)) return self::leerPagoElectronico($items);
        if (!str_contains($todo, 'agenciaderecaudacion')) return null;

        if (str_contains($todo, 'constanciadepresentacion')) {
            $p = self::uno($items, '/^periodo$/');
            $per = $p && preg_match('#(\d{4})\s*/\s*(\d{1,2})#', $p, $m) ? $m[1] . str_pad($m[2], 2, '0', STR_PAD_LEFT) : null;
            return ['tipo' => 'acuse', 'periodo' => $per,
                'nro_comprobante' => self::uno($items, '/^nrodecomprobante/'),
                'tipo_dj' => null,
                'fecha_presentacion' => self::fecha(self::uno($items, '/^fechadeimputacion/')),
                'saldo_cierre' => self::num(self::uno($items, '/^montoapagar/'))];
        }

        if (str_contains($todo, 'totalapagaral') || str_contains($todo, 'saldoafavorarba')) {
            $mes = self::uno($items, '/^mes$/'); $anio = self::uno($items, '/^ano$/');
            $per = $mes && $anio ? trim($anio) . str_pad(trim($mes), 2, '0', STR_PAD_LEFT) : null;
            $total = self::valores($items, '/^totalapagaral/');
            $imp = null; $venc = null;
            foreach ($total as $v) { if (str_contains($v, '/')) $venc = self::fecha($v); elseif (($n = self::num($v)) !== null) $imp = $n; }
            $nro = null;
            foreach ($items as $i) if (preg_match('/^\d{10,16}$/', trim($i['t']))) { $nro = trim($i['t']); }
            return ['tipo' => 'vep', 'periodo' => $per,
                'fecha' => self::fecha(self::uno($items, '/^fechadeexpedicion/')) ?? self::fecha(self::uno($items, '/^fechadedeposito/')),
                'vencimiento' => $venc ?? self::fecha(self::uno($items, '/^fechadevencimiento/')),
                'importe' => $imp ?? self::num(self::uno($items, '/^saldoafavorarba/')),
                'nro_vep' => $nro,
                'impuesto' => self::num(self::uno($items, '/^impuestodeterminado/')),
                'retenciones' => self::num(self::uno($items, '/^retenciones$/')),
                'retenciones_banco' => self::num(self::uno($items, '/^retencionesbanco/')),
                'percepciones' => self::num(self::uno($items, '/^percepciones$/')),
                'percepciones_aduana' => self::num(self::uno($items, '/^percepcionesaduaneras/')),
                'saldo_favor_anterior' => self::num(self::uno($items, '/^otrospagos/'))];
        }

        if (!str_contains($todo, 'comprobantedeclaracionjurada') && !str_contains($todo, 'totalimpuestodeterminado')) return null;
        $p = self::uno($items, '/^periodo$/');
        $per = $p && preg_match('#(\d{1,2})/(\d{4})#', $p, $m) ? $m[2] . str_pad($m[1], 2, '0', STR_PAD_LEFT) : null;
        // actividades: renglones que empiezan con un código de 6 dígitos
        $act = [];
        foreach ($items as $i) {
            if (!preg_match('/^\d{6}$/', trim($i['t']))) continue;
            $fila = array_filter($items, fn($o) => abs($o['y'] - $i['y']) <= 3 && $o['x'] > $i['x'] && ($o['pagina'] ?? 1) === ($i['pagina'] ?? 1));
            usort($fila, fn($a, $b) => $a['x'] <=> $b['x']);
            $vals = array_values(array_column($fila, 't'));
            if (count($vals) >= 3) $act[] = ['codigo' => trim($i['t']), 'ingresos' => self::num($vals[0]), 'alicuota' => self::num($vals[1]), 'impuesto' => self::num($vals[2])];
        }
        $alic = array_values(array_unique(array_map(fn($a) => rtrim(rtrim(number_format((float)$a['alicuota'], 2, ',', ''), '0'), ','), array_filter($act, fn($a) => ($a['ingresos'] ?? 0) > 0 && $a['alicuota'] !== null))));
        if (!$alic) $alic = array_values(array_unique(array_map(fn($a) => rtrim(rtrim(number_format((float)$a['alicuota'], 2, ',', ''), '0'), ','), array_filter($act, fn($a) => $a['alicuota'] !== null))));
        $comp = self::num(self::uno($items, '/^compensaciones/', true)) ?? 0;
        $otros = self::num(self::uno($items, '/^totaldeotroscreditos/', true)) ?? 0;
        $rect = self::uno($items, '/^rectificativa/');
        $tipoTxt = null;
        foreach ($items as $i) if (preg_match('/^(Original|Rectificativa.*)$/i', trim($i['t']))) { $tipoTxt = trim($i['t']); break; }
        return ['tipo' => 'ddjj', 'periodo' => $per,
            'nro_comprobante' => self::uno($items, '/^nrocomprobante/'),
            'tipo_dj' => $rect && trim($rect) !== '' ? 'Rectificativa ' . trim($rect) : ($tipoTxt ?? 'Original'),
            'fecha_presentacion' => self::fecha(self::uno($items, '/^fechadeenvio/')) ?? self::fecha(self::uno($items, '/^fechadeexpedicion/')),
            'vencimiento' => self::fecha(self::uno($items, '/^fechadevencimiento/')),
            'ingresos' => self::num(self::uno($items, '/^totalingresosgravados/', true)) ?? array_sum(array_column($act, 'ingresos')),
            'alicuota' => $alic ? implode(' / ', $alic) . '%' : null,
            'impuesto' => self::num(self::uno($items, '/^totalimpuestodeterminado/', true)),
            'retenciones' => self::num(self::uno($items, '/^retenciones$/', true)),
            'retenciones_banco' => self::num(self::uno($items, '/^retencionesbanco/', true)),
            'percepciones' => self::num(self::uno($items, '/^percepciones$/', true)),
            'percepciones_aduana' => self::num(self::uno($items, '/^percepcionesaduaneras/', true)),
            'otros' => $comp + $otros,
            'total_deducciones' => self::num(self::uno($items, '/^totaldededuccionescomputadas/', true)) ?? self::num(self::uno($items, '/^totalesdeducciones/', true)),
            'saldo_dj' => self::num(self::uno($items, '/^saldodeladj/', true)),
            'saldo_favor_anterior' => self::num(self::uno($items, '/^saldoafavoranterior/', true)),
            'saldo_cierre' => self::num(self::uno($items, '/^saldoacumuladoalcierre/', true)),
            'actividades' => $act];
    }

    private const CAMPOS = ['nro_comprobante', 'tipo_dj', 'fecha_presentacion', 'vencimiento', 'ingresos', 'alicuota', 'impuesto', 'retenciones', 'retenciones_banco',
        'percepciones', 'percepciones_aduana', 'otros', 'total_deducciones', 'saldo_dj', 'saldo_favor_anterior', 'saldo_cierre', 'actividades', 'archivo'];

    /** Guarda lo leído; los campos que no vienen (null) no pisan lo que ya estaba (la DDJJ completa manda sobre acuse y VEP). */
    public static function guardar(int $clienteId, string $periodo, array $d, string $archivo, bool $completa): void
    {
        self::asegurarTablas();
        $d['archivo'] = mb_substr($archivo, 0, 300);
        if (isset($d['actividades']) && is_array($d['actividades'])) $d['actividades'] = json_encode($d['actividades'], JSON_UNESCAPED_UNICODE);
        $vals = array_map(fn($k) => $d[$k] ?? null, self::CAMPOS);
        $upd = implode(', ', array_map(fn($k) => $completa ? "$k = COALESCE(VALUES($k), $k)" : "$k = COALESCE($k, VALUES($k))", self::CAMPOS));
        Db::exec('INSERT INTO iibb_ddjj (cliente_id, periodo, ' . implode(', ', self::CAMPOS) . ') VALUES (?, ?' . str_repeat(', ?', count(self::CAMPOS)) . ") ON DUPLICATE KEY UPDATE $upd",
            array_merge([$clienteId, $periodo], $vals));
    }

    /** DDJJ del cliente, de la más nueva a la más vieja. */
    public static function ddjj(int $clienteId, int $limite = 12): array
    {
        self::asegurarTablas();
        return Db::all('SELECT * FROM iibb_ddjj WHERE cliente_id=? ORDER BY periodo DESC LIMIT ' . max(1, $limite), [$clienteId]);
    }

    // ---------------------------------------------------------------------------------------------
    // Aviso de Deudas de ARBA (generarAvisoPDFSSO): estado de cuenta de IIBB, equivalente al SCT de ARCA
    // ---------------------------------------------------------------------------------------------

    public static function asegurarTablasAviso(): void
    {
        Db::exec("CREATE TABLE IF NOT EXISTS arba_aviso (
            cliente_id INT NOT NULL,
            fecha DATE NOT NULL,
            total DECIMAL(16,2) NULL,
            saldo_favor DECIMAL(16,2) NULL,
            a_plan DECIMAL(16,2) NULL,
            no_plan DECIMAL(16,2) NULL,
            titulo_ejecutivo DECIMAL(16,2) NULL,
            en_tramite DECIMAL(16,2) NULL,
            archivo VARCHAR(300) NULL,
            registrado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, fecha),
            FOREIGN KEY (cliente_id) REFERENCES clientes(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS arba_aviso_det (
            cliente_id INT NOT NULL,
            fecha DATE NOT NULL,
            periodo VARCHAR(6) NOT NULL,
            debitos DECIMAL(16,2) NULL,
            creditos DECIMAL(16,2) NULL,
            saldo DECIMAL(16,2) NULL,
            deuda_actualizada DECIMAL(16,2) NULL,
            evento VARCHAR(60) NULL,
            PRIMARY KEY (cliente_id, fecha, periodo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function esAviso(string $bytes): bool
    {
        if (!str_starts_with(ltrim($bytes), '%PDF')) return false;
        try { $items = PdfTexto::items($bytes); } catch (\Throwable) { return false; }
        $t = self::norm(implode(' ', array_column(array_slice($items, 0, 40), 't')));
        return str_contains($t, 'avisodedeudas') && str_contains($t, 'deudaactualizadaal');
    }

    /** @return array{cuit:string, fecha:string, total:?float, saldo_favor:?float, a_plan:?float, no_plan:?float, titulo_ejecutivo:?float, en_tramite:?float, filas:array} */
    public static function leerAviso(string $bytes): array
    {
        $items = PdfTexto::items($bytes);
        $f = self::fecha(self::uno($items, '/^deudaactualizadaal/'));
        $cuit = null;
        foreach ($items as $i) if (preg_match('/^(\d{2})-(\d{8})-(\d)$/', trim($i['t']), $m)) { $cuit = $m[1] . $m[2] . $m[3]; break; }
        if (!$f || !$cuit) throw new \RuntimeException('No se pudo leer la fecha o la CUIT del Aviso de Deudas de ARBA.');
        // Totales de la hoja 4: "Deuda total : $ 58124.50" / "Saldo a favor : $ 0.00" (punto decimal)
        $punto = function (string $rot) use ($items): ?float {
            foreach ($items as $i) if (preg_match('/' . $rot . '\s*:\s*\$\s*(-?[\d.,]+)/iu', $i['t'], $m)) {
                $v = $m[1];
                return str_contains($v, ',') ? (float)str_replace(['.', ','], ['', '.'], $v) : (float)$v;
            }
            return null;
        };
        // Rubros de la hoja 1: "(A)" ... "(J)" con el importe a la derecha (vacío = 0)
        $rubro = function (string $letra) use ($items): float {
            foreach ($items as $l) {
                if (($l['pagina'] ?? 1) !== 1 || trim($l['t']) !== "($letra)") continue;
                foreach ($items as $v) if (($v['pagina'] ?? 1) === 1 && abs($v['y'] - $l['y']) <= 3 && $v['x'] > 400 && ($n = self::num($v['t'])) !== null) return $n;
                return 0.0;
            }
            return 0.0;
        };
        // Detalle por período: columnas por la posición x de los encabezados
        $filas = [];
        $cab = [];
        foreach ($items as $i) {
            $n = self::norm($i['t']);
            if (in_array($n, ['debitos', 'creditos', 'saldo', 'deudaactual', 'evento'], true)) $cab[$i['pagina'] ?? 1][$n] = $i['x'];
        }
        foreach ($items as $i) {
            if (!preg_match('#^(\d{2})/(\d{4})$#', trim($i['t']), $m) || $i['x'] > 60) continue;
            $pg = $i['pagina'] ?? 1;
            if (empty($cab[$pg])) continue;
            $cols = $cab[$pg]; asort($cols);
            $fila = ['periodo' => $m[2] . $m[1], 'debitos' => null, 'creditos' => null, 'saldo' => null, 'deudaactual' => null, 'evento' => null];
            foreach ($items as $v) {
                if (($v['pagina'] ?? 1) !== $pg || abs($v['y'] - $i['y']) > 2 || $v['x'] <= $i['x']) continue;
                $col = null;
                foreach ($cols as $k => $x) if ($v['x'] >= $x - 2) $col = $k;
                if ($col === null) continue;
                if ($col === 'evento') $fila['evento'] = trim($fila['evento'] . ' ' . $v['t']);
                else $fila[$col] = self::num($v['t']);
            }
            $filas[$fila['periodo']] = $fila;
        }
        return ['cuit' => $cuit, 'fecha' => $f, 'total' => $punto('Deuda total'), 'saldo_favor' => $punto('Saldo a favor'),
            'a_plan' => $rubro('A') + $rubro('B') + $rubro('C'), 'no_plan' => $rubro('D') + $rubro('E') + $rubro('F') + $rubro('G'),
            'titulo_ejecutivo' => $rubro('H'), 'en_tramite' => $rubro('J'), 'filas' => array_values($filas)];
    }

    /** Guarda el aviso (reemplaza el de la misma fecha). */
    public static function importarAviso(int $clienteId, array $a, string $archivo): void
    {
        self::asegurarTablasAviso();
        Db::exec('REPLACE INTO arba_aviso (cliente_id, fecha, total, saldo_favor, a_plan, no_plan, titulo_ejecutivo, en_tramite, archivo) VALUES (?,?,?,?,?,?,?,?,?)',
            [$clienteId, $a['fecha'], $a['total'], $a['saldo_favor'], $a['a_plan'], $a['no_plan'], $a['titulo_ejecutivo'], $a['en_tramite'], mb_substr($archivo, 0, 300)]);
        Db::exec('DELETE FROM arba_aviso_det WHERE cliente_id=? AND fecha=?', [$clienteId, $a['fecha']]);
        foreach ($a['filas'] as $f) {
            Db::exec('INSERT INTO arba_aviso_det (cliente_id, fecha, periodo, debitos, creditos, saldo, deuda_actualizada, evento) VALUES (?,?,?,?,?,?,?,?)',
                [$clienteId, $a['fecha'], $f['periodo'], $f['debitos'], $f['creditos'], $f['saldo'], $f['deudaactual'], $f['evento']]);
        }
        Db::log('arba', $clienteId, true, 'Aviso de deudas ARBA al ' . date('d/m/Y', strtotime($a['fecha'])) . ' · deuda $ ' . number_format((float)$a['total'], 2, ',', '.'));
    }

    /** Último aviso con su detalle, o null. */
    public static function ultimoAviso(int $clienteId): ?array
    {
        self::asegurarTablasAviso();
        $a = Db::one('SELECT * FROM arba_aviso WHERE cliente_id=? ORDER BY fecha DESC LIMIT 1', [$clienteId]);
        if (!$a) return null;
        $a['filas'] = Db::all('SELECT * FROM arba_aviso_det WHERE cliente_id=? AND fecha=? ORDER BY periodo DESC', [$clienteId, $a['fecha']]);
        $a['anterior'] = Db::one('SELECT fecha, total FROM arba_aviso WHERE cliente_id=? AND fecha<? ORDER BY fecha DESC LIMIT 1', [$clienteId, $a['fecha']]);
        return $a;
    }

    /**
     * Verificación de pago con los avisos: por cliente, fechas de los avisos y períodos con saldo pendiente en cada uno.
     * @return array<int, array{fechas: array<string,bool>, deuda: array<string, array<string,bool>>}>
     */
    public static function verificacion(array $ids): array
    {
        if (!$ids || !Db::one("SHOW TABLES LIKE 'arba_aviso'")) return [];
        $in = implode(',', array_map('intval', $ids));
        $out = [];
        foreach (Db::all("SELECT cliente_id, fecha FROM arba_aviso WHERE cliente_id IN ($in)") as $a) $out[(int)$a['cliente_id']]['fechas'][$a['fecha']] = true;
        foreach (Db::all("SELECT cliente_id, fecha, periodo FROM arba_aviso_det WHERE cliente_id IN ($in) AND COALESCE(saldo,0) > 0") as $d) $out[(int)$d['cliente_id']]['deuda'][$d['fecha']][$d['periodo']] = true;
        return $out;
    }
}
