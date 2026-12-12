<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Importación de "Mis Comprobantes" (ARCA), formato CSV de la consulta
 * (emitidos o recibidos, montos expresados en pesos, separador ";").
 */
final class Comprobantes
{
    /** Códigos de notas de crédito: restan. */
    private const NOTAS_CREDITO = [3, 8, 13, 53, 110, 112, 113, 114, 203, 208, 213];

    /** Topes anuales vigentes desde 01/08/2026 (se pueden editar en topes.php). */
    private const TOPES_INICIALES = [
        'A' => 12009410.45, 'B' => 17595182.74, 'C' => 24670494.31, 'D' => 30628651.43,
        'E' => 36028231.33, 'F' => 45151659.41, 'G' => 53995798.87, 'H' => 81924660.37,
        'I' => 91699761.90, 'J' => 105012519.20, 'K' => 126610838.75,
    ];

    public static function asegurarTablas(): void
    {
        Db::exec("CREATE TABLE IF NOT EXISTS mc_comprobantes (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            cliente_id INT NOT NULL,
            origen ENUM('emitido','recibido') NOT NULL,
            fecha DATE NOT NULL,
            tipo_cbte SMALLINT NOT NULL,
            pto_vta INT NOT NULL,
            nro_desde BIGINT NOT NULL,
            nro_hasta BIGINT NOT NULL,
            cae VARCHAR(20) NULL,
            doc_contraparte VARCHAR(20) NOT NULL DEFAULT '',
            nombre_contraparte VARCHAR(200) NULL,
            moneda VARCHAR(5) NULL,
            neto_gravado DECIMAL(16,2) NOT NULL DEFAULT 0,
            no_gravado DECIMAL(16,2) NOT NULL DEFAULT 0,
            exento DECIMAL(16,2) NOT NULL DEFAULT 0,
            otros_tributos DECIMAL(16,2) NOT NULL DEFAULT 0,
            iva DECIMAL(16,2) NOT NULL DEFAULT 0,
            total DECIMAL(16,2) NOT NULL DEFAULT 0,
            signo TINYINT NOT NULL DEFAULT 1,
            importado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_cbte (cliente_id, origen, tipo_cbte, pto_vta, nro_desde, doc_contraparte),
            KEY ix_cliente_fecha (cliente_id, origen, fecha),
            FOREIGN KEY (cliente_id) REFERENCES clientes(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        Db::exec("CREATE TABLE IF NOT EXISTS mono_topes (
            categoria CHAR(1) PRIMARY KEY,
            tope_anual DECIMAL(16,2) NOT NULL,
            vigente_desde DATE NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if ((int)Db::one('SELECT COUNT(*) AS n FROM mono_topes')['n'] === 0) {
            foreach (self::TOPES_INICIALES as $cat => $tope) {
                Db::exec('INSERT INTO mono_topes (categoria, tope_anual, vigente_desde) VALUES (?,?,?)', [$cat, $tope, '2026-08-01']);
            }
        }
    }

    /** Devuelve las rutas de los CSV a procesar (acepta .csv o el .zip que baja ARCA). */
    public static function extraerCsv(string $tmpPath, string $nombre): array
    {
        if (str_ends_with(strtolower($nombre), '.csv')) return [$tmpPath];
        if (!str_ends_with(strtolower($nombre), '.zip')) throw new RuntimeException('Subí el .zip o el .csv que descarga Mis Comprobantes.');
        if (!class_exists(\ZipArchive::class)) throw new RuntimeException('El hosting no puede abrir .zip: descomprimilo en tu PC y subí el .csv.');
        $zip = new \ZipArchive();
        if ($zip->open($tmpPath) !== true) throw new RuntimeException('No se pudo abrir el .zip.');
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = $zip->getNameIndex($i);
            if (str_ends_with(strtolower($n), '.csv')) {
                $dest = tempnam(sys_get_temp_dir(), 'mc');
                file_put_contents($dest, $zip->getFromIndex($i));
                $out[] = $dest;
            }
        }
        $zip->close();
        if (!$out) throw new RuntimeException('El .zip no tiene ningún .csv.');
        return $out;
    }

    private static function num(?string $s): float
    {
        $s = trim((string)$s);
        if ($s === '') return 0.0;
        return (float)str_replace(',', '.', str_replace('.', '', $s));
    }

    /**
     * Importa un CSV para un cliente. Reemplaza comprobantes repetidos (no duplica).
     * @return array{origen:string, filas:int, nuevos:int, actualizados:int, desde:?string, hasta:?string, avisos:string[]}
     */
    public static function importar(int $clienteId, string $cuitCliente, string $csvPath): array
    {
        $fh = fopen($csvPath, 'r');
        if (!$fh) throw new RuntimeException('No se pudo leer el archivo.');
        $head = fgetcsv($fh, 0, ';', '"', '');
        if (!$head) throw new RuntimeException('Archivo vacío.');
        $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', $head[0]); // BOM
        $col = array_flip(array_map('trim', $head));

        $req = ['Fecha de Emisión', 'Tipo de Comprobante', 'Punto de Venta', 'Número Desde', 'Imp. Total'];
        foreach ($req as $r) if (!isset($col[$r])) throw new RuntimeException("No parece un CSV de Mis Comprobantes (falta la columna \"$r\").");

        $esRecibido = isset($col['Denominación Emisor']);
        $origen = $esRecibido ? 'recibido' : 'emitido';
        $cDoc = $esRecibido ? 'Nro. Doc. Emisor' : 'Nro. Doc. Receptor';
        $cNom = $esRecibido ? 'Denominación Emisor' : 'Denominación Receptor';
        $g = fn(array $row, string $c) => isset($col[$c]) ? ($row[$col[$c]] ?? '') : '';

        $sql = 'INSERT INTO mc_comprobantes (cliente_id, origen, fecha, tipo_cbte, pto_vta, nro_desde, nro_hasta, cae,
                  doc_contraparte, nombre_contraparte, moneda, neto_gravado, no_gravado, exento, otros_tributos, iva, total, signo)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE fecha=VALUES(fecha), nro_hasta=VALUES(nro_hasta), cae=VALUES(cae), nombre_contraparte=VALUES(nombre_contraparte),
                  neto_gravado=VALUES(neto_gravado), no_gravado=VALUES(no_gravado), exento=VALUES(exento), otros_tributos=VALUES(otros_tributos),
                  iva=VALUES(iva), total=VALUES(total), signo=VALUES(signo), importado=NOW()';
        $pdo = Db::pdo();
        $st = $pdo->prepare($sql);

        $filas = $nuevos = $act = 0;
        $desde = $hasta = null;
        $avisos = [];
        $otroCuit = 0;
        $pdo->beginTransaction();
        try {
            while (($r = fgetcsv($fh, 0, ';', '"', '')) !== false) {
                if (count($r) < 5 || trim($r[0]) === '') continue;
                $fecha = trim($g($r, 'Fecha de Emisión'));
                if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $fecha, $m)) $fecha = "$m[3]-$m[2]-$m[1]";
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) continue;
                $tipo = (int)$g($r, 'Tipo de Comprobante');

                if ($esRecibido && isset($col['Nro. Doc. Receptor']) && preg_replace('/\D/', '', $g($r, 'Nro. Doc. Receptor')) !== $cuitCliente) $otroCuit++;

                $st->execute([
                    $clienteId, $origen, $fecha, $tipo, (int)$g($r, 'Punto de Venta'),
                    (int)$g($r, 'Número Desde'), (int)($g($r, 'Número Hasta') ?: $g($r, 'Número Desde')),
                    $g($r, 'Cód. Autorización') ?: null,
                    preg_replace('/\D/', '', $g($r, $cDoc)), mb_substr($g($r, $cNom), 0, 200) ?: null, $g($r, 'Moneda') ?: null,
                    self::num($g($r, 'Imp. Neto Gravado Total')), self::num($g($r, 'Imp. Neto No Gravado')),
                    self::num($g($r, 'Imp. Op. Exentas')), self::num($g($r, 'Otros Tributos')),
                    self::num($g($r, 'Total IVA')), self::num($g($r, 'Imp. Total')),
                    in_array($tipo, self::NOTAS_CREDITO, true) ? -1 : 1,
                ]);
                $rc = $st->rowCount();
                if ($rc === 1) $nuevos++; elseif ($rc === 2) $act++;
                $filas++;
                if ($desde === null || $fecha < $desde) $desde = $fecha;
                if ($hasta === null || $fecha > $hasta) $hasta = $fecha;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        } finally {
            fclose($fh);
        }

        if ($otroCuit) $avisos[] = "$otroCuit comprobantes recibidos están a nombre de otra CUIT: revisá que el archivo sea de este cliente.";
        Db::log('mis_comprobantes', $clienteId, true, "$origen: $filas filas ($nuevos nuevos, $act actualizados) $desde a $hasta");
        return compact('origen', 'filas', 'nuevos', 'act', 'desde', 'hasta', 'avisos') + ['actualizados' => $act];
    }

    /** Códigos ARCA por prefijo Aconpy y letra. */
    private const ACONPY_TIPOS = [
        'FC'  => ['A' => 1,   'B' => 6,   'C' => 11,  'M' => 51, 'E' => 19],
        'ND'  => ['A' => 2,   'B' => 7,   'C' => 12,  'M' => 52, 'E' => 20],
        'NC'  => ['A' => 3,   'B' => 8,   'C' => 13,  'M' => 53, 'E' => 21],
        'RC'  => ['A' => 4,   'B' => 9,   'C' => 15,  'M' => 54],
        'RE'  => ['A' => 4,   'B' => 9,   'C' => 15,  'M' => 54],
        'FCE' => ['A' => 201, 'B' => 206, 'C' => 211],
        'NDE' => ['A' => 202, 'B' => 207, 'C' => 212],
        'NCE' => ['A' => 203, 'B' => 208, 'C' => 213],
    ];

    /**
     * Lee un Excel "Comprobantes de ventas/compras" exportado de Aconpy.
     * @return array{origen:string, cuit:?string, empresa:string, desde:?string, hasta:?string, filas:array}|null null si no es ese formato
     */
    public static function leerAconpy(string $xlsxPath): ?array
    {
        $rows = Xlsx::filas($xlsxPath);
        $origen = null; $cuit = null; $empresa = ''; $desde = $hasta = null; $hdr = null; $col = [];
        foreach ($rows as $n => $r) {
            $a = is_string($r[0] ?? null) ? trim($r[0]) : '';
            if ($origen === null && preg_match('/^Comprobantes de (ventas|compras)/i', $a, $m)) $origen = strtolower($m[1]) === 'ventas' ? 'emitido' : 'recibido';
            $et = rtrim(strtolower($a), ': ');
            if ($et === 'cuit') $cuit = preg_replace('/\D/', '', (string)($r[1] ?? '')) ?: null;
            if ($et === 'empresa') $empresa = trim((string)($r[1] ?? ''));
            if ($et === 'desde') $desde = Xlsx::fecha($r[1] ?? null);
            if ($et === 'hasta') $hasta = Xlsx::fecha($r[1] ?? null);
            if ($a === 'Fecha' && in_array('Comprobante', $r, true)) {
                $hdr = $n;
                foreach ($r as $i => $v) $col[trim((string)$v)] = $i;
                break;
            }
        }
        if ($origen === null || $hdr === null || !isset($col['Comprobante'], $col['Total'])) return null;

        $g = fn(array $r, string $c) => isset($col[$c]) ? ($r[$col[$c]] ?? null) : null;
        $filas = [];
        foreach ($rows as $n => $r) {
            if ($n <= $hdr) continue;
            $fecha = Xlsx::fecha($g($r, 'Fecha'));
            $cb = trim((string)$g($r, 'Comprobante'));
            if (!$fecha || $cb === '') continue;
            $filas[] = [
                'fecha' => $fecha, 'comprobante' => $cb,
                'nombre' => trim((string)($g($r, 'Cliente') ?? $g($r, 'Proveedor') ?? '')),
                'moneda' => trim((string)$g($r, 'Moneda')) ?: 'PESOS',
                'cotizacion' => Xlsx::num($g($r, 'Cotización')) ?: 1.0,
                'importe' => Xlsx::num($g($r, 'Importe')), 'iva' => Xlsx::num($g($r, 'IVA')),
                'otros' => Xlsx::num($g($r, 'Otros tributos')), 'total' => Xlsx::num($g($r, 'Total')),
            ];
        }
        return compact('origen', 'cuit', 'empresa', 'desde', 'hasta', 'filas');
    }

    /** "FC 0002-00000225", "FC A 0002-00000225", "NCB 00002-00000010" -> [tipo, pto, nro, esNC] */
    private static function parsearCbteAconpy(string $cb, string $origen, float $iva, bool $clienteMono): ?array
    {
        if (!preg_match('/^([A-Z]{2,4})\s*([ABCEM])?\s*(\d{1,5})\s*-\s*(\d{1,8})$/i', trim($cb), $m)) return null;
        if (!isset(self::ACONPY_TIPOS[strtoupper($m[1])]) && ($m[2] ?? '') === '' && preg_match('/^(.+)([ABCEM])$/i', $m[1], $x)) {
            $m[1] = $x[1]; $m[2] = $x[2];   // "FCA", "NCB", "FCEA"
        }
        $pref = strtoupper($m[1]);
        $letra = strtoupper($m[2] ?? '');
        if ($letra === '') {
            // Aconpy no exporta la letra: se deduce
            if ($origen === 'emitido') $letra = $clienteMono ? 'C' : ($iva != 0.0 ? 'A' : 'B');
            else $letra = $iva != 0.0 ? 'A' : 'C';
        }
        $tipo = self::ACONPY_TIPOS[$pref][$letra] ?? 99;
        return [$tipo, (int)$m[3], (int)$m[4], str_starts_with($pref, 'NC')];
    }

    /**
     * Importa un Excel de Aconpy. El archivo manda sobre su período (Desde-Hasta):
     * se reemplazan los comprobantes de ese origen en ese rango, vengan de donde vengan.
     */
    public static function importarAconpy(array $cliente, array $d): array
    {
        $clienteId = (int)$cliente['id'];
        $mono = str_starts_with((string)($cliente['condicion_iva'] ?? ''), 'Monotributo');
        $origen = $d['origen'];
        $fechas = array_column($d['filas'], 'fecha');
        $desde = $d['desde'] ?? ($fechas ? min($fechas) : null);
        $hasta = $d['hasta'] ?? ($fechas ? max($fechas) : null);
        if (!$desde || !$hasta) throw new RuntimeException('El Excel no trae período (Desde/Hasta) ni comprobantes.');

        $pdo = Db::pdo();
        $st = $pdo->prepare('INSERT INTO mc_comprobantes (cliente_id, origen, fecha, tipo_cbte, pto_vta, nro_desde, nro_hasta, cae,
                  doc_contraparte, nombre_contraparte, moneda, neto_gravado, no_gravado, exento, otros_tributos, iva, total, signo)
                VALUES (?,?,?,?,?,?,?,NULL,?,?,?,?,0,0,?,?,?,?)
                ON DUPLICATE KEY UPDATE fecha=VALUES(fecha), nombre_contraparte=VALUES(nombre_contraparte), neto_gravado=VALUES(neto_gravado),
                  otros_tributos=VALUES(otros_tributos), iva=VALUES(iva), total=VALUES(total), signo=VALUES(signo), importado=NOW()');
        $filas = 0; $raros = [];
        $pdo->beginTransaction();
        try {
            $borrados = Db::exec('DELETE FROM mc_comprobantes WHERE cliente_id=? AND origen=? AND fecha BETWEEN ? AND ?', [$clienteId, $origen, $desde, $hasta]);
            foreach ($d['filas'] as $f) {
                $p = self::parsearCbteAconpy($f['comprobante'], $origen, $f['iva'], $mono);
                if (!$p) { $raros[] = $f['comprobante']; continue; }
                [$tipo, $pto, $nro, $esNc] = $p;
                $k = strtoupper($f['moneda']) === 'PESOS' ? 1.0 : $f['cotizacion'];
                $nom = mb_strtoupper(preg_replace('/\s+/', ' ', $f['nombre']));
                // Sin CUIT de la contraparte: se usa una huella del nombre para no pisar comprobantes de distintos proveedores
                $doc = 'N:' . substr(md5($nom), 0, 16);
                $st->execute([$clienteId, $origen, $f['fecha'], $tipo, $pto, $nro, $nro, $doc, mb_substr($f['nombre'], 0, 200) ?: null,
                    mb_substr($f['moneda'], 0, 5), round(abs($f['importe']) * $k, 2), round(abs($f['otros']) * $k, 2),
                    round(abs($f['iva']) * $k, 2), round(abs($f['total']) * $k, 2), $esNc ? -1 : 1]);
                $filas++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $avisos = $raros ? ['No se reconoció el número de ' . count($raros) . ' comprobante(s): ' . implode(', ', array_slice($raros, 0, 5)) . '.'] : [];
        Db::log('mis_comprobantes', $clienteId, true, "Aconpy $origen: $filas comprobantes del " . date('d/m/Y', strtotime($desde)) . ' al ' . date('d/m/Y', strtotime($hasta)));
        return ['origen' => $origen, 'filas' => $filas, 'nuevos' => $filas, 'actualizados' => 0, 'act' => 0, 'desde' => $desde, 'hasta' => $hasta, 'avisos' => $avisos, 'fuente' => 'aconpy'];
    }

    /** Resumen mensual: emitidos y recibidos lado a lado. */
    public static function resumenMensual(int $clienteId, int $meses = 12): array
    {
        $rows = Db::all("SELECT DATE_FORMAT(fecha,'%Y-%m') AS mes, origen, COUNT(*) AS cant,
                SUM(signo*neto_gravado) AS neto, SUM(signo*iva) AS iva, SUM(signo*total) AS total
            FROM mc_comprobantes WHERE cliente_id=? AND fecha >= DATE_SUB(DATE_FORMAT(CURDATE(),'%Y-%m-01'), INTERVAL ? MONTH)
            GROUP BY mes, origen ORDER BY mes DESC", [$clienteId, $meses - 1]);
        $out = [];
        foreach ($rows as $r) {
            $out[$r['mes']] ??= ['emitido' => null, 'recibido' => null];
            $out[$r['mes']][$r['origen']] = $r;
        }
        return $out;
    }

    /**
     * Control de monotributo: facturación de los últimos 12 meses vs. tope de la categoría.
     * @return array|null null si el cliente no es monotributista o no hay categoría.
     */
    public static function controlMonotributo(array $cliente): ?array
    {
        $cond = (string)($cliente['condicion_iva'] ?? '');
        if (!str_starts_with($cond, 'Monotributo')) return null;
        $cat = preg_match('/\(\s*([A-K])\b/i', $cond, $m) ? strtoupper($m[1]) : null;

        $fact = (float)(Db::one("SELECT COALESCE(SUM(signo*total),0) AS t FROM mc_comprobantes
                 WHERE cliente_id=? AND origen='emitido' AND fecha > DATE_SUB(CURDATE(), INTERVAL 12 MONTH)", [$cliente['id']])['t']);
        $topes = array_column(Db::all('SELECT categoria, tope_anual FROM mono_topes ORDER BY categoria'), 'tope_anual', 'categoria');
        $tope = $cat ? (float)($topes[$cat] ?? 0) : 0;

        $corresponde = null;
        foreach ($topes as $c => $t) { if ($fact <= (float)$t) { $corresponde = $c; break; } }

        return [
            'categoria'   => $cat,
            'facturado'   => $fact,
            'tope'        => $tope,
            'porcentaje'  => $tope > 0 ? $fact / $tope * 100 : null,
            'corresponde' => $corresponde,              // null = supera la K: exclusión
            'excluye'     => $corresponde === null,
        ];
    }
}
