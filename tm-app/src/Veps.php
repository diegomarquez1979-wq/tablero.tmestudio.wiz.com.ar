<?php
declare(strict_types=1);

namespace TM;

/**
 * Pagos de VEP: importa la "Consulta de VEPs" de ARCA (CSV) y la cruza con los VEP emitidos que el dashboard leyó de las carpetas.
 * Un mismo archivo puede traer pagos de varios clientes: cada fila tiene su CUIT.
 */
final class Veps
{
    /** Prefijo de la "Descripción reducida" del VEP → impuesto del catálogo. */
    private const DESCRIPCIONES = [
        'SIJPDJ' => 'F931', 'SIJP' => 'F931', 'SUSS' => 'F931',
        'IVADJ' => 'IVA', 'IVA' => 'IVA',
        'GANSOC' => 'GAN_SOC', 'GANPF' => 'GAN_PH', 'GANDJ' => 'GAN_PH', 'GANANT' => 'ANT_GAN',
        'BPDJ' => 'BP', 'BPANT' => 'ANT_BP', 'BPACC' => 'BP_ACC',
        'AUTON' => 'AUTONOMOS', 'AUTONOMO' => 'AUTONOMOS', 'MONOT' => 'MONOTRIBUTO', 'MONOTRIB' => 'MONOTRIBUTO',
        'SICORE' => 'SICORE',
    ];

    public static function asegurarTablas(): void
    {
        Db::exec("CREATE TABLE IF NOT EXISTS vep_pagos (
            nro_vep VARCHAR(20) NOT NULL PRIMARY KEY,
            cuit CHAR(11) NOT NULL,
            cliente_id INT NULL,
            estado VARCHAR(30) NOT NULL,
            enviado_a VARCHAR(60) NULL,
            importe DECIMAL(16,2) NULL,
            descripcion VARCHAR(60) NULL,
            codigo VARCHAR(20) NULL,
            periodo VARCHAR(8) NULL,
            fecha_pago DATETIME NULL,
            importado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY (cliente_id, fecha_pago), KEY (cuit)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** ¿Es el CSV de "Consulta de VEPs"? */
    /** Acepta el contenido o la ruta del archivo (Comprobantes::extraerCsv devuelve rutas). */
    private static function contenido(string $csv): string
    {
        if (strlen($csv) < 1024 && !str_contains($csv, "\n") && is_file($csv)) $csv = (string)file_get_contents($csv);
        // ARCA a veces exporta en Windows-1252
        return mb_check_encoding($csv, 'UTF-8') ? $csv : (string)mb_convert_encoding($csv, 'UTF-8', 'Windows-1252');
    }

    public static function detectar(string $csv): bool
    {
        $csv = self::contenido($csv);
        $prim = strtolower((string)strtok(ltrim($csv, "\xEF\xBB\xBF"), "\n"));
        return str_contains($prim, 'nro. vep') && str_contains($prim, 'fecha de pago') && str_contains($prim, 'estado');
    }

    /** "SIJPDJ10/26" → ['F931', '202610'] */
    public static function interpretar(string $desc): array
    {
        $d = strtoupper(preg_replace('/\s+/', '', $desc));
        $per = null;
        if (preg_match('#(\d{1,2})/(\d{2})$#', $d, $m)) $per = '20' . $m[2] . str_pad($m[1], 2, '0', STR_PAD_LEFT);
        elseif (preg_match('#(\d{1,2})/(\d{4})$#', $d, $m)) $per = $m[2] . str_pad($m[1], 2, '0', STR_PAD_LEFT);
        elseif (preg_match('#/(\d{4})$#', $d, $m)) $per = $m[1];
        $pref = preg_replace('#[\d/]+$#', '', $d);
        $cod = null;
        $claves = array_keys(self::DESCRIPCIONES);
        usort($claves, fn($a, $b) => strlen($b) <=> strlen($a));   // el prefijo más largo primero
        foreach ($claves as $k) if (str_starts_with($pref, $k)) { $cod = self::DESCRIPCIONES[$k]; break; }
        // Anticipos: «GANANT 3/2027» es el anticipo 3 del período 2027
        if (in_array($cod, ['ANT_GAN', 'ANT_BP'], true) && $per && strlen($per) === 6) $per = substr($per, 0, 4) . 'A' . (int)substr($per, 4, 2);
        return [$cod, $per];
    }

    /** @return array{filas:int, nuevos:int, pagados:int, sin_cliente:array<string>} */
    public static function importar(string $csv): array
    {
        self::asegurarTablas();
        $csv = self::contenido($csv);
        $lineas = preg_split('/\r\n|\n|\r/', ltrim($csv, "\xEF\xBB\xBF"));
        $sep = substr_count($lineas[0] ?? '', ';') > substr_count($lineas[0] ?? '', ',') ? ';' : ',';
        $cab = array_map(fn($x) => strtolower(trim((string)$x)), str_getcsv(array_shift($lineas), $sep, '"', ''));
        $col = fn(string $n) => array_search($n, $cab, true);
        $iE = $col('estado'); $iA = $col('enviado a'); $iN = $col('nro. vep'); $iC = $col('cuit'); $iI = $col('importe'); $iD = $col('descripcion'); $iF = $col('fecha de pago');
        if ($iD === false) $iD = $col('descripción');
        if ($iN === false || $iC === false) throw new \RuntimeException('El archivo no tiene las columnas "Nro. VEP" y "CUIT".');
        $clientes = [];
        foreach (Db::all('SELECT id, cuit FROM clientes') as $c) $clientes[$c['cuit']] = (int)$c['id'];
        $r = ['filas' => 0, 'nuevos' => 0, 'pagados' => 0, 'sin_cliente' => [], 'clientes' => []];
        $nombres = [];
        foreach (Db::all('SELECT id, razon_social FROM clientes') as $c) $nombres[(int)$c['id']] = $c['razon_social'];
        foreach ($lineas as $l) {
            if (trim($l) === '') continue;
            $f = str_getcsv($l, $sep, '"', '');
            $nro = preg_replace('/\D/', '', (string)($f[$iN] ?? ''));
            $cuit = preg_replace('/\D/', '', (string)($f[$iC] ?? ''));
            if ($nro === '' || strlen($cuit) !== 11) continue;
            $imp = trim((string)($iI !== false ? $f[$iI] ?? '' : ''));
            // "647570.7" (punto decimal) o "647.570,70"
            $importe = $imp === '' ? null : (str_contains($imp, ',') ? (float)str_replace(['.', ','], ['', '.'], $imp) : (float)$imp);
            $desc = trim((string)($iD !== false ? $f[$iD] ?? '' : ''));
            [$cod, $per] = self::interpretar($desc);
            $fp = trim((string)($iF !== false ? $f[$iF] ?? '' : ''));
            $fecha = preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}(?::\d{2})?))?/', $fp, $m) ? $m[1] . ' ' . ($m[2] ?? '00:00:00')
                : (preg_match('#^(\d{2})/(\d{2})/(\d{4})(?:\s+(\d{2}:\d{2}(?::\d{2})?))?#', $fp, $m) ? "$m[3]-$m[2]-$m[1] " . ($m[4] ?? '00:00:00') : null);
            $estado = trim((string)($iE !== false ? $f[$iE] ?? '' : ''));
            $cid = $clientes[$cuit] ?? null;
            if ($cid === null) $r['sin_cliente'][$cuit] = $cuit; else $r['clientes'][$cid] = $nombres[$cid] ?? $cuit;
            $existia = Db::one('SELECT 1 FROM vep_pagos WHERE nro_vep=?', [$nro]);
            Db::exec('REPLACE INTO vep_pagos (nro_vep, cuit, cliente_id, estado, enviado_a, importe, descripcion, codigo, periodo, fecha_pago) VALUES (?,?,?,?,?,?,?,?,?,?)',
                [$nro, $cuit, $cid, $estado, trim((string)($iA !== false ? $f[$iA] ?? '' : '')) ?: null, $importe, $desc ?: null, $cod, $per, $fecha]);
            $r['filas']++;
            if (!$existia) $r['nuevos']++;
            if (self::esPagado($estado)) $r['pagados']++;
            if ($cid) Db::log('pagos', $cid, true, "VEP $nro · $estado" . ($importe !== null ? ' $ ' . number_format($importe, 2, ',', '.') : ''));
        }
        $r['sin_cliente'] = array_values($r['sin_cliente']);
        $r['clientes'] = array_values($r['clientes']);
        return $r;
    }

    public static function esPagado(?string $estado): bool
    {
        return str_starts_with(strtolower(trim((string)$estado)), 'pagad');
    }

    /** Pagos registrados (con su cruce): fecha de pago dentro de los últimos $dias. */
    public static function pagos(int $dias = 60, ?int $clienteId = null): array
    {
        self::asegurarTablas();
        Liquidaciones::asegurarTablas();
        $desde = date('Y-m-d', strtotime("-$dias days"));
        $w = $clienteId ? ' AND v.cliente_id=' . (int)$clienteId : '';
        $filas = Db::all("SELECT v.*, c.razon_social FROM vep_pagos v LEFT JOIN clientes c ON c.id=v.cliente_id
                          WHERE v.fecha_pago >= ? $w ORDER BY v.fecha_pago DESC", [$desde]);
        $emit = Db::all('SELECT * FROM obligacion_pagos');
        $porNro = []; $porOblig = [];
        foreach ($emit as $e) {
            if (!empty($e['nro_vep'])) $porNro[preg_replace('/\D/', '', $e['nro_vep'])] = $e;
            $porOblig[$e['cliente_id'] . '|' . $e['codigo'] . '|' . $e['periodo']] = $e;
        }
        foreach ($filas as &$f) {
            $e = $porNro[$f['nro_vep']] ?? null;
            $f['cruce_por'] = $e ? 'nro' : null;
            if (!$e && $f['cliente_id'] && $f['codigo'] && $f['periodo']) {
                $e = $porOblig[$f['cliente_id'] . '|' . $f['codigo'] . '|' . $f['periodo']] ?? null;
                if ($e) $f['cruce_por'] = 'impuesto';
            }
            $f['emitido'] = $e;
            if ($e) { $f['codigo'] ??= $e['codigo']; $f['periodo'] ??= $e['periodo']; }
            if (!$e) $f['cruce'] = 'sin_vep';
            elseif ($e['importe'] !== null && $f['importe'] !== null && abs((float)$e['importe'] - (float)$f['importe']) > 0.01) $f['cruce'] = 'difiere';
            elseif ($f['cruce_por'] === 'impuesto' && !empty($e['nro_vep']) && preg_replace('/\D/', '', $e['nro_vep']) !== $f['nro_vep']) $f['cruce'] = 'otro_vep';
            else $f['cruce'] = 'coincide';
        }
        return $filas;
    }

    /** VEP emitidos (leídos de las carpetas) en los últimos $dias que no aparecen pagados. */
    public static function sinPago(int $dias = 60, ?int $clienteId = null): array
    {
        self::asegurarTablas();
        Liquidaciones::asegurarTablas();
        $desde = date('Y-m-d', strtotime("-$dias days"));
        $w = $clienteId ? ' AND e.cliente_id=' . (int)$clienteId : '';
        $filas = Db::all("SELECT e.*, c.razon_social FROM obligacion_pagos e JOIN clientes c ON c.id=e.cliente_id
                          WHERE e.fecha >= ? AND e.importe > 0 $w ORDER BY e.fecha DESC", [$desde]);
        $pagos = Db::all("SELECT nro_vep, cliente_id, codigo, periodo, estado FROM vep_pagos");
        $nros = []; $obl = [];
        foreach ($pagos as $p) {
            if (!self::esPagado($p['estado'])) continue;
            $nros[$p['nro_vep']] = true;
            if ($p['cliente_id'] && $p['codigo'] && $p['periodo']) $obl[$p['cliente_id'] . '|' . $p['codigo'] . '|' . $p['periodo']] = true;
        }
        $filas = array_values(array_filter($filas, fn($e) => !isset($nros[preg_replace('/\D/', '', (string)$e['nro_vep'])])
            && !isset($obl[$e['cliente_id'] . '|' . $e['codigo'] . '|' . $e['periodo']])));
        // Boletas de ARBA: no están en la consulta de VEPs de ARCA; se verifican con el Aviso de Deudas posterior a la emisión
        $av = Arba::verificacion(array_unique(array_map(fn($e) => (int)$e['cliente_id'], $filas)));
        $out = [];
        foreach ($filas as $e) {
            $e['verif'] = null; $e['verif_fecha'] = null;
            if (in_array($e['codigo'], ['IIBB_ARBA', 'ARBA_ANUAL'], true) && isset($av[(int)$e['cliente_id']])) {
                $desp = array_filter(array_keys($av[(int)$e['cliente_id']]['fechas']), fn($d) => $d >= (string)$e['fecha']);
                if ($desp) {
                    $d = max($desp);
                    if (!isset($av[(int)$e['cliente_id']]['deuda'][$d][$e['periodo']])) continue;   // pagada según ARBA
                    $e['verif'] = 'impago'; $e['verif_fecha'] = $d;
                }
            }
            $out[] = $e;
        }
        return $out;
    }

    /**
     * Pagos confirmados por VEP para un conjunto de clientes: clave "cliente|codigo|periodo" → ['fecha' => ..., 'nro_vep' => ...].
     * Se usa para marcar la obligación como pagada sin esperar el SCT.
     */
    public static function confirmados(array $ids): array
    {
        if (!$ids || !Db::one("SHOW TABLES LIKE 'vep_pagos'")) return [];
        $in = implode(',', array_map('intval', $ids));
        $out = [];
        $emit = [];
        if (Db::one("SHOW TABLES LIKE 'obligacion_pagos'")) {
            foreach (Db::all("SELECT cliente_id, codigo, periodo, nro_vep FROM obligacion_pagos WHERE cliente_id IN ($in) AND nro_vep IS NOT NULL") as $e) $emit[preg_replace('/\D/', '', $e['nro_vep'])] = $e;
        }
        foreach (Db::all("SELECT * FROM vep_pagos WHERE cliente_id IN ($in)") as $p) {
            if (!self::esPagado($p['estado'])) continue;
            $e = $emit[$p['nro_vep']] ?? null;
            $cod = $e['codigo'] ?? $p['codigo']; $per = $e['periodo'] ?? $p['periodo'];
            if (!$cod || !$per) continue;
            $out[$p['cliente_id'] . '|' . $cod . '|' . $per] = ['fecha' => substr((string)$p['fecha_pago'], 0, 10), 'nro_vep' => $p['nro_vep'], 'importe' => $p['importe']];
        }
        return $out;
    }

    public static function ultimaImportacion(): ?string
    {
        self::asegurarTablas();
        return Db::one('SELECT MAX(importado) AS f FROM vep_pagos')['f'] ?? null;
    }
}
