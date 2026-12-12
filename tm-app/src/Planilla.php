<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Recepción de la "Planilla de Consolidado Impositivo" de cada cliente (Google Sheets).
 * La planilla manda (menú Impuestos › Enviar al dashboard) sus hojas como filas de texto;
 * acá se guardan tal cual y se interpretan por rótulos, así un cambio de diseño no rompe nada.
 */
final class Planilla
{
    public static function asegurarTablas(): void
    {
        GoogleAuth::asegurarTablas(); // crea la tabla ajustes
        Db::exec("CREATE TABLE IF NOT EXISTS planilla_envios (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cliente_id INT NOT NULL,
            periodo CHAR(6) NOT NULL,
            actualizado_planilla VARCHAR(40) NULL,
            planilla_url VARCHAR(300) NULL,
            datos MEDIUMTEXT NOT NULL,
            recibido DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_cli_per (cliente_id, periodo),
            FOREIGN KEY (cliente_id) REFERENCES clientes(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    // ---------- Token de la API ----------

    public static function nuevoToken(): string
    {
        $t = 'tm_' . bin2hex(random_bytes(24));
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('planilla_token_hash', ?)", [hash('sha256', $t)]);
        return $t;
    }

    public static function tokenConfigurado(): bool
    {
        return (bool)(Db::one("SELECT valor FROM ajustes WHERE clave='planilla_token_hash'")['valor'] ?? null);
    }

    public static function tokenValido(string $t): bool
    {
        $h = Db::one("SELECT valor FROM ajustes WHERE clave='planilla_token_hash'")['valor'] ?? '';
        return $h !== '' && $t !== '' && hash_equals($h, hash('sha256', $t));
    }

    // ---------- Recepción ----------

    private const MESES = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7,
        'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];

    /** "Noviembre 2026" → 202611 */
    public static function periodoDeTexto(string $t): ?string
    {
        if (preg_match('/([a-záéíóú]+)\s+(\d{4})/iu', $t, $m) && isset(self::MESES[mb_strtolower($m[1])])) {
            return $m[2] . str_pad((string)self::MESES[mb_strtolower($m[1])], 2, '0', STR_PAD_LEFT);
        }
        return null;
    }

    /**
     * Guarda un envío. $p = ['cuit','periodo'(texto u AAAAMM),'actualizado','url','hojas'=>[nombre=>filas[][]]]
     * @return array{cliente:string, cliente_id:int, periodo:string}
     */
    public static function recibir(array $p): array
    {
        self::asegurarTablas();
        $cuit = preg_replace('/\D/', '', (string)($p['cuit'] ?? ''));
        if (strlen($cuit) !== 11) throw new RuntimeException('Falta la CUIT del cliente (hoja Inicio).');
        $c = Db::one('SELECT id, razon_social FROM clientes WHERE cuit=? AND activo=1', [$cuit]);
        if (!$c) throw new RuntimeException("La CUIT $cuit no está dada de alta como cliente activo en el dashboard.");

        $hojas = $p['hojas'] ?? null;
        if (!is_array($hojas) || empty($hojas['Posición mensual'])) throw new RuntimeException('Falta la hoja "Posición mensual".');
        $per = preg_match('/^\d{6}$/', (string)($p['periodo'] ?? '')) ? (string)$p['periodo'] : self::periodoDeTexto((string)($p['periodo'] ?? ''));
        if (!$per) $per = self::periodoDeTexto(implode(' ', array_map(fn($r) => implode(' ', $r), array_slice($hojas['Posición mensual'], 0, 4))));
        if (!$per) throw new RuntimeException('No se pudo leer el período de la planilla.');

        $json = json_encode(['hojas' => $hojas], JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 4_000_000) throw new RuntimeException('El envío es demasiado grande.');
        Db::exec('INSERT INTO planilla_envios (cliente_id, periodo, actualizado_planilla, planilla_url, datos) VALUES (?,?,?,?,?)
                  ON DUPLICATE KEY UPDATE actualizado_planilla=VALUES(actualizado_planilla), planilla_url=VALUES(planilla_url), datos=VALUES(datos), recibido=NOW()',
            [$c['id'], $per, mb_substr((string)($p['actualizado'] ?? ''), 0, 40), mb_substr((string)($p['url'] ?? ''), 0, 300), $json]);
        Db::log('planilla', (int)$c['id'], true, 'Planilla recibida · período ' . substr($per, 4, 2) . '/' . substr($per, 0, 4));
        return ['cliente' => $c['razon_social'], 'cliente_id' => (int)$c['id'], 'periodo' => $per];
    }

    // ---------- Lectura e interpretación ----------

    /** Número desde texto de planilla: "1,234.56" (en_US), "1.234,56" (es_AR), "-", "$ 1,2", "-55.0%". */
    public static function num(?string $v): ?float
    {
        $v = trim(str_replace(['$', ' ', "\xC2\xA0", '%'], '', (string)$v));
        if ($v === '' || $v === '-' || $v === '—') return null;
        $neg = str_starts_with($v, '-') || str_starts_with($v, '−') || (str_starts_with($v, '(') && str_ends_with($v, ')'));
        $v = ltrim($v, '-−+(');
        $v = rtrim($v, ')');
        if (preg_match('/^\d{1,3}(,\d{3})*(\.\d+)?$/', $v) || preg_match('/^\d+\.\d+$/', $v)) $n = (float)str_replace(',', '', $v);
        elseif (preg_match('/^\d{1,3}(\.\d{3})*(,\d+)?$/', $v) || preg_match('/^\d+,\d+$/', $v)) $n = (float)str_replace(',', '.', str_replace('.', '', $v));
        elseif (is_numeric($v)) $n = (float)$v;
        else return null;
        return $neg ? -$n : $n;
    }

    /** Filas sin la primera columna vacía y sin celdas vacías al final. */
    private static function limpiar(array $filas): array
    {
        $out = [];
        foreach ($filas as $f) {
            $f = array_map(fn($x) => trim((string)$x), (array)$f);
            if ($f && $f[0] === '' && count(array_filter($f, fn($x) => $x !== '')) > 0) array_shift($f);
            while ($f && end($f) === '') array_pop($f);
            $out[] = $f;
        }
        return $out;
    }

    /**
     * Divide un reporte en secciones: título en mayúsculas, (subtítulo), encabezado, filas; un renglón vacío
     * termina la sección salvo que siga un renglón "Total…".
     */
    public static function secciones(array $filas): array
    {
        $f = self::limpiar($filas);
        $sec = [];
        $n = count($f);
        for ($i = 0; $i < $n; $i++) {
            $row = $f[$i];
            if (count($row) !== 1 || $row[0] === '' || mb_strtoupper($row[0]) !== $row[0] || !preg_match('/[A-ZÁÉÍÓÚ]{3}/u', $row[0])) continue;
            $titulo = $row[0];
            $j = $i + 1;
            $sub = null;
            if (isset($f[$j]) && count($f[$j]) === 1 && isset($f[$j + 1]) && count($f[$j + 1]) > 1) { $sub = $f[$j][0]; $j++; }
            $head = $f[$j] ?? [];
            $rows = [];
            $total = null;
            for ($k = $j + 1; $k < $n; $k++) {
                if (!$f[$k]) {
                    if (isset($f[$k + 1][0]) && str_starts_with($f[$k + 1][0], 'Total')) { $total = $f[$k + 1]; $k++; }
                    break;
                }
                if (str_starts_with($f[$k][0], 'Total')) $total = $f[$k]; else $rows[] = $f[$k];
            }
            $sec[$titulo] = ['sub' => $sub, 'head' => $head, 'rows' => $rows, 'total' => $total];
            $i = $k;
        }
        return $sec;
    }

    /** Último envío (o el de un período) interpretado para mostrar. */
    public static function posicion(int $clienteId, ?string $periodo = null): ?array
    {
        self::asegurarTablas();
        $e = $periodo
            ? Db::one('SELECT * FROM planilla_envios WHERE cliente_id=? AND periodo=?', [$clienteId, $periodo])
            : Db::one('SELECT * FROM planilla_envios WHERE cliente_id=? ORDER BY periodo DESC LIMIT 1', [$clienteId]);
        if (!$e) return null;
        $hojas = json_decode($e['datos'], true)['hojas'] ?? [];
        $pm = self::limpiar($hojas['Posición mensual'] ?? []);
        $sec = self::secciones($hojas['Posición mensual'] ?? []);

        // Indicadores de cabecera: fila de rótulos con "Total a pagar del período" y la fila siguiente con valores
        $kpi = [];
        foreach ($pm as $i => $r) {
            if (in_array('Total a pagar del período', $r, true) && isset($pm[$i + 1])) {
                foreach ($r as $k => $lbl) $kpi[$lbl] = $pm[$i + 1][$k] ?? null;
                break;
            }
        }
        $comparado = null;
        foreach ($pm as $r) foreach ($r as $cel) if (str_starts_with($cel, 'Comparado con')) $comparado = $cel;

        // Resumen por impuesto
        $imp = [];
        foreach ($sec['RESUMEN POR IMPUESTO']['rows'] ?? [] as $r) {
            $imp[] = ['impuesto' => $r[0], 'determinado' => self::num($r[1] ?? null), 'retenciones' => self::num($r[2] ?? null),
                'saldo_anterior' => self::num($r[3] ?? null), 'a_pagar' => self::num($r[4] ?? null),
                'traslada' => self::num($r[5] ?? null), 'estado' => $r[6] ?? ''];
        }
        $totalPagar = self::num($kpi['Total a pagar del período'] ?? null)
            ?? self::num(($sec['RESUMEN POR IMPUESTO']['total'] ?? [])[4] ?? null);

        // Vencimientos del período (hoja Vencimientos: Impuesto, Período "Nov-26", Fecha)
        $mesCorto = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $mesEs = ['', 'Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
        $m = (int)substr($e['periodo'], 4, 2); $yy = substr($e['periodo'], 2, 2);
        $venc = [];
        foreach (self::limpiar($hojas['Vencimientos'] ?? []) as $r) {
            if (count($r) >= 3 && in_array($r[1], [$mesCorto[$m] . '-' . $yy, $mesEs[$m] . '-' . $yy], true)) $venc[$r[0]] = $r[2];
        }

        // Deudas
        $deu = [];
        foreach ($sec['POSICIÓN DEUDAS (ARCA Y ARBA)']['rows'] ?? [] as $r) {
            $deu[] = ['impuesto' => $r[0], 'capital' => self::num($r[1] ?? null), 'resarcitorio' => self::num($r[2] ?? null),
                'punitorio' => self::num($r[3] ?? null), 'total' => self::num($r[4] ?? null)];
        }
        $deuT = $sec['POSICIÓN DEUDAS (ARCA Y ARBA)']['total'] ?? null;

        // Planes
        $planes = [];
        foreach ($sec['PLANES DE PAGO ARCA']['rows'] ?? [] as $r) {
            $planes[] = ['plan' => $r[0], 'regimen' => $r[1] ?? '', 'cuotas' => $r[2] ?? '', 'cuota' => self::num($r[3] ?? null),
                'vence' => $r[4] ?? '', 'saldo' => self::num($r[5] ?? null), 'estado' => $r[6] ?? ''];
        }

        // Tablas "concepto / período / mes anterior / variación"
        $tabla = function (string $t) use ($sec) {
            $o = [];
            foreach ($sec[$t]['rows'] ?? [] as $r) $o[] = ['concepto' => $r[0], 'periodo' => $r[1] ?? '', 'anterior' => $r[2] ?? '', 'variacion' => $r[3] ?? '', 'var_pct' => $r[4] ?? ''];
            return $o;
        };

        return [
            'periodo' => $e['periodo'], 'recibido' => $e['recibido'], 'actualizado' => $e['actualizado_planilla'], 'url' => $e['planilla_url'],
            'comparado' => $comparado, 'total_pagar' => $totalPagar, 'kpi' => $kpi,
            'impuestos' => $imp, 'vencimientos' => $venc,
            'ventas_compras' => $tabla('VENTAS Y COMPRAS DEL MES'), 'iva' => $tabla('POSICIÓN IVA'), 'iibb' => $tabla('POSICIÓN IIBB ARBA'),
            'deudas' => $deu, 'deudas_fecha' => $sec['POSICIÓN DEUDAS (ARCA Y ARBA)']['sub'] ?? null,
            'deudas_total' => $deuT ? self::num($deuT[4] ?? null) : null,
            'planes' => $planes, 'planes_sub' => $sec['PLANES DE PAGO ARCA']['sub'] ?? null,
            'planes_total_cuota' => ($t = $sec['PLANES DE PAGO ARCA']['total'] ?? null) ? self::num($t[3] ?? null) : null,
        ];
    }

    /** Vencimiento de un impuesto del resumen ("IVA · 2ª parte…" → "IVA", "IIBB ARBA"). */
    public static function vencimientoDe(array $pos, string $impuesto): ?string
    {
        foreach ($pos['vencimientos'] as $k => $v) {
            if (stripos($impuesto, $k) === 0 || stripos($impuesto, explode(' ', $k)[0]) === 0) return $v;
        }
        return null;
    }

    /**
     * Lee la hoja "Resumen cliente" tal como está armada en la planilla (lo que ve el cliente).
     * Respeta las columnas: cada sección trae textos, encabezado, filas y total.
     * @return array{titulo:string, nombre:string, cuit:string, secciones:array, pie:?string, periodo:string, recibido:string}|null
     */
    public static function resumenCliente(int $clienteId, ?string $periodo = null): ?array
    {
        self::asegurarTablas();
        $e = $periodo
            ? Db::one('SELECT * FROM planilla_envios WHERE cliente_id=? AND periodo=?', [$clienteId, $periodo])
            : Db::one('SELECT * FROM planilla_envios WHERE cliente_id=? ORDER BY periodo DESC LIMIT 1', [$clienteId]);
        if (!$e) return null;
        $hoja = json_decode($e['datos'], true)['hojas']['Resumen cliente'] ?? null;
        if (!$hoja) return null;

        // Filas normalizadas: sin la columna A vacía, sin vacías al final (se respetan los huecos del medio)
        $f = [];
        foreach ($hoja as $r) {
            $r = array_map(fn($x) => trim((string)$x), (array)$r);
            if ($r && $r[0] === '') array_shift($r);
            while ($r && end($r) === '') array_pop($r);
            $f[] = $r;
        }
        $llenas = fn(array $r) => array_values(array_filter($r, fn($x) => $x !== ''));
        $esNum = fn(string $x) => $x === '-' || $x === '—' || self::num($x) !== null;
        $esTitulo = function (array $r) use ($llenas) {
            $l = $llenas($r);
            return count($l) === 1 && !str_contains($l[0], "\n") && mb_strtoupper($l[0]) === $l[0] && preg_match('/[A-ZÁÉÍÓÚÑ]{4}/u', $l[0]) && self::num($l[0]) === null;
        };

        $out = ['titulo' => '', 'nombre' => '', 'cuit' => '', 'secciones' => [], 'pie' => null, 'periodo' => $e['periodo'], 'recibido' => $e['recibido']];
        $sec = null;
        foreach ($f as $r) {
            $l = $llenas($r);
            if (!$l) continue;
            if (str_starts_with($l[0], 'Tablado Marquez') || str_contains($l[0], 'Preparado el')) { $out['pie'] = preg_replace('/\s{2,}/', ' ', implode(' ', $l)); continue; }
            if ($sec === null && $out['cuit'] === '') {
                // cabecera: título del reporte, nombre, CUIT
                if (str_contains($l[0], "\n") || str_starts_with(mb_strtoupper($l[0]), 'RESUMEN')) $out['titulo'] = $l[0];
                elseif (str_starts_with($l[0], 'CUIT')) $out['cuit'] = $l[0];
                elseif ($out['nombre'] === '') $out['nombre'] = $l[0];
                continue;
            }
            if ($esTitulo($r)) {
                if ($sec) $out['secciones'][] = $sec;
                $sec = ['titulo' => $l[0], 'textos' => [], 'monto' => null, 'head' => null, 'filas' => [], 'total' => null];
                continue;
            }
            if (count($l) === 1 && count($r) <= 2) {
                if ($sec['monto'] === null && !$sec['filas'] && preg_match('/^\$?\s?-?[\d.,]+$/', $l[0])) $sec['monto'] = $l[0];
                else $sec['textos'][] = preg_replace_callback('/\$\s?[\d,]+\.\d{2}/', fn($m) => self::aAr($m[0]), $l[0]);
                continue;
            }
            $resto = array_slice($r, 1);
            $esHead = !$sec['filas'] && $sec['head'] === null && !array_filter($resto, fn($x) => $x !== '' && $esNum($x));
            if ($esHead) { $sec['head'] = $r; continue; }
            if (preg_match('/^Total/i', $r[0] ?? '')) { $sec['total'] = $r; continue; }
            $sec['filas'][] = $r;
        }
        if ($sec) $out['secciones'][] = $sec;
        return $out['secciones'] ? $out : null;
    }

    /** Valor de la planilla en formato argentino: "$ 405,344.78" → "$ 405.344,78"; "-55.0%" → "-55,0 %". */
    public static function aAr(string $v): string
    {
        $t = trim($v);
        if ($t === '' || $t === '-' || $t === '—') return $t === '' ? '' : '–';
        if (preg_match('/^[+\-−]?[\d.,]+\s?%$/', $t)) {
            $n = self::num($t);
            return $n === null ? $t : (($n > 0 && str_starts_with($t, '+')) ? '+' : '') . number_format($n, 1, ',', '.') . '%';
        }
        if (preg_match('/^-?\$\s?-?[\d.,]+$/', $t) || preg_match('/^-?\d{1,3}(,\d{3})+\.\d{2}$/', $t)) {
            $n = self::num($t);
            return $n === null ? $t : ($n < 0 ? '-' : '') . (str_contains($t, '$') ? '$ ' : '') . number_format(abs($n), 2, ',', '.');
        }
        return $t;
    }

    public static function periodos(int $clienteId): array
    {
        self::asegurarTablas();
        return array_column(Db::all('SELECT periodo FROM planilla_envios WHERE cliente_id=? ORDER BY periodo DESC', [$clienteId]), 'periodo');
    }

    public static function etiquetaPeriodo(string $p): string
    {
        $n = array_flip(array_slice(array_keys(self::MESES), 0, 12));
        $nombres = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        return ucfirst($nombres[(int)substr($p, 4, 2)] ?? '') . ' ' . substr($p, 0, 4);
    }
}
