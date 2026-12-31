<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Lectura de una carpeta de Google Drive con una cuenta de servicio (solo lectura).
 * No mueve ni borra nada: registra en drive_archivos qué versión de cada archivo ya se procesó.
 */
final class Drive
{
    private const API = 'https://www.googleapis.com/drive/v3';
    private static ?string $token = null;
    /** Versión del lector: al subirla, los archivos que antes quedaron ignorados o con error se vuelven a intentar. */
    private const LECTOR = 7;   // 7: CM03 formato viejo y relectura de las CMM ya cargadas; 6: CMM/CMA de Convenio Multilateral (CM03); 5: VEP sin importe; 4: recibos y mon-CUIT-MMAA.pdf; 3: pago electrónico ARBA

    public static function asegurarTablas(): void
    {
        GoogleAuth::asegurarTablas(); // tabla ajustes
        Db::exec("CREATE TABLE IF NOT EXISTS drive_archivos (
            file_id VARCHAR(80) NOT NULL,
            modificado VARCHAR(40) NOT NULL,
            nombre VARCHAR(300) NOT NULL,
            carpeta VARCHAR(300) NULL,
            cliente_id INT NULL,
            estado ENUM('ok','error','ignorado') NOT NULL,
            detalle TEXT NULL,
            procesado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (file_id, modificado),
            KEY ix_procesado (procesado)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if (!Db::one("SHOW COLUMNS FROM drive_archivos LIKE 'lector'")) {
            Db::exec("ALTER TABLE drive_archivos ADD COLUMN lector SMALLINT NOT NULL DEFAULT 0");
        }
        if (!Db::one("SHOW COLUMNS FROM clientes LIKE 'drive_comprobantes'")) {
            Db::exec("ALTER TABLE clientes ADD COLUMN drive_comprobantes VARCHAR(80) NULL");
        }
    }

    /** Carpeta de comprobantes de un cliente (link o ID de Drive; vacío la quita). */
    public static function guardarCarpetaCliente(int $clienteId, string $link): void
    {
        self::asegurarTablas();
        $link = trim($link);
        if (preg_match('#/folders/([A-Za-z0-9_-]+)#', $link, $m)) $link = $m[1];
        if ($link !== '' && !preg_match('/^[A-Za-z0-9_-]{10,}$/', $link)) throw new RuntimeException('Pegá el link de la carpeta de Drive (https://drive.google.com/drive/folders/…).');
        Db::exec('UPDATE clientes SET drive_comprobantes=? WHERE id=?', [$link ?: null, $clienteId]);
    }

    // ---------- Configuración ----------

    public static function guardarConfig(?string $jsonCuenta, string $carpeta, ?string $carpetaComp = null): array
    {
        if ($carpetaComp !== null) {
            $carpetaComp = trim($carpetaComp);
            if (preg_match('#/folders/([A-Za-z0-9_-]+)#', $carpetaComp, $m)) $carpetaComp = $m[1];
            if ($carpetaComp !== '' && !preg_match('/^[A-Za-z0-9_-]{10,}$/', $carpetaComp)) throw new RuntimeException('El link de la carpeta de comprobantes no es válido.');
            Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('drive_carpeta_comprobantes', ?)", [$carpetaComp]);
        }
        if (preg_match('#/folders/([A-Za-z0-9_-]+)#', $carpeta, $m)) $carpeta = $m[1];
        if (!preg_match('/^[A-Za-z0-9_-]{10,}$/', $carpeta)) throw new RuntimeException('Pegá el link o el ID de la carpeta de Drive.');
        if ($jsonCuenta !== null && trim($jsonCuenta) !== '') {
            $j = json_decode($jsonCuenta, true);
            if (!is_array($j) || ($j['type'] ?? '') !== 'service_account' || empty($j['private_key']) || empty($j['client_email'])) {
                throw new RuntimeException('El archivo no es la clave JSON de una cuenta de servicio de Google.');
            }
            Db::exec("REPLACE INTO ajustes (clave, valor_cif) VALUES ('drive_cuenta', ?)", [Crypto::encrypt($jsonCuenta)]);
            Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('drive_cuenta_email', ?)", [$j['client_email']]);
        }
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('drive_carpeta', ?)", [$carpeta]);
        return ['carpeta' => $carpeta];
    }

    public static function config(): array
    {
        $g = fn(string $k) => Db::one('SELECT valor FROM ajustes WHERE clave=?', [$k])['valor'] ?? null;
        $tiene = (bool)(Db::one("SELECT valor_cif FROM ajustes WHERE clave='drive_cuenta'")['valor_cif'] ?? null);
        return ['carpeta' => $g('drive_carpeta'), 'comprobantes' => $g('drive_carpeta_comprobantes') ?: null, 'email' => $g('drive_cuenta_email'), 'cuenta' => $tiene];
    }

    // ---------- Autenticación (JWT de cuenta de servicio) ----------

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function token(): string
    {
        if (self::$token) return self::$token;
        $r = Db::one("SELECT valor_cif FROM ajustes WHERE clave='drive_cuenta'");
        if (empty($r['valor_cif'])) throw new RuntimeException('Falta cargar la cuenta de servicio de Google (menú Drive).');
        $sa = json_decode(Crypto::decrypt($r['valor_cif']), true);
        $now = time();
        $jwt = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . self::b64(json_encode([
            'iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/drive.readonly',
            'aud' => $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3000,
        ]));
        if (!openssl_sign($jwt, $sig, $sa['private_key'], OPENSSL_ALGO_SHA256)) throw new RuntimeException('No se pudo firmar el pedido a Google.');
        $jwt .= '.' . self::b64($sig);
        $j = self::http('POST', $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token',
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]), false);
        $d = json_decode($j, true);
        if (empty($d['access_token'])) throw new RuntimeException('Google rechazó la cuenta de servicio: ' . ($d['error_description'] ?? $d['error'] ?? $j));
        return self::$token = $d['access_token'];
    }

    private static function http(string $metodo, string $url, ?string $body = null, bool $auth = true): string
    {
        $ch = curl_init($url);
        $h = $auth ? ['Authorization: Bearer ' . self::token()] : ['Content-Type: application/x-www-form-urlencoded'];
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => $h, CURLOPT_SSL_VERIFYPEER => true]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new RuntimeException("No se pudo conectar con Google: $err");
        if ($code >= 400) {
            $j = json_decode($res, true);
            $msg = $j['error']['message'] ?? $j['error_description'] ?? substr($res, 0, 200);
            if ($code === 404) $msg .= ' (¿compartiste la carpeta con el email de la cuenta de servicio?)';
            throw new RuntimeException("Google respondió $code: $msg");
        }
        return $res;
    }

    // ---------- Lectura ----------

    /** Lista archivos de la carpeta y sus subcarpetas (hasta 3 niveles). 'carpeta' = ruta de subcarpetas, p. ej. "27246696409 DEL CASTILLO / IVA". */
    /** Carpeta de pagos: «Pagos ARCA», «Pagos ARBA», «Pagos», «VEPs»… (sin importar mayúsculas, espacios ni guiones). */
    public static function esCarpetaPagos(string $nombre): bool
    {
        $k = preg_replace('/[^A-Z0-9]/', '', strtoupper((string)iconv('UTF-8', 'ASCII//TRANSLIT', $nombre)));
        return in_array($k, ['PAGOS', 'PAGOSARCA', 'PAGOSAFIP', 'PAGOSARBA', 'ARCAPAGOS', 'ARBAPAGOS', 'VEPS', 'CONSULTAVEPS', 'PAGOSYDEUDAS', 'DEUDAS'], true);
    }

    public static function listar(?string $carpetaId = null, string $nombreCarpeta = '', int $nivel = 0, ?int $desdeAnio = null): array
    {
        $carpetaId ??= self::config()['carpeta'];
        if (!$carpetaId) throw new RuntimeException('Falta configurar la carpeta de Drive.');
        $out = [];
        $page = null;
        do {
            $q = http_build_query([
                'q' => "'" . $carpetaId . "' in parents and trashed=false",
                'fields' => 'nextPageToken,files(id,name,mimeType,modifiedTime,size)',
                'pageSize' => 1000, 'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true',
            ] + ($page ? ['pageToken' => $page] : []));
            $d = json_decode(self::http('GET', self::API . '/files?' . $q), true);
            foreach ($d['files'] ?? [] as $f) {
                if ($f['mimeType'] === 'application/vnd.google-apps.folder') {
                    // Carpetas de años viejos ("2023"): no se recorren
                    if ($desdeAnio && preg_match('/^\s*(\d{4})\s*$/', $f['name'], $ya) && (int)$ya[1] < $desdeAnio) continue;
                    if ($nivel < 4) $out = array_merge($out, self::listar($f['id'], ltrim($nombreCarpeta . ' / ' . $f['name'], ' /'), $nivel + 1, $desdeAnio));
                } else {
                    $out[] = $f + ['carpeta' => $nombreCarpeta];
                }
            }
            $page = $d['nextPageToken'] ?? null;
        } while ($page);
        return $out;
    }

    /** Subcarpetas inmediatas de una carpeta (sin entrar en ellas). */
    public static function subcarpetas(string $carpetaId): array
    {
        $out = []; $page = null;
        do {
            $q = http_build_query([
                'q' => "'" . $carpetaId . "' in parents and trashed=false and mimeType='application/vnd.google-apps.folder'",
                'fields' => 'nextPageToken,files(id,name)', 'pageSize' => 1000, 'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true',
            ] + ($page ? ['pageToken' => $page] : []));
            $d = json_decode(self::http('GET', self::API . '/files?' . $q), true);
            foreach ($d['files'] ?? [] as $f) $out[] = $f;
            $page = $d['nextPageToken'] ?? null;
        } while ($page);
        return $out;
    }

    /** Clientes nuevos encontrados en la última revisión que todavía no se dieron de alta. */
    public static function clientesNuevos(): array
    {
        $j = json_decode((string)(Db::one("SELECT valor FROM ajustes WHERE clave='drive_clientes_nuevos'")['valor'] ?? ''), true) ?: [];
        if (!$j) return [];
        $existen = array_flip(array_column(Db::all('SELECT cuit FROM clientes'), 'cuit'));
        return array_filter($j, fn($c) => !isset($existen[(string)$c]), ARRAY_FILTER_USE_KEY);
    }

    public static function descargar(array $f): string
    {
        if (str_starts_with($f['mimeType'], 'application/vnd.google-apps.')) {
            throw new RuntimeException('Es un archivo de Google (Hojas/Documentos): subí el archivo original (CSV, ZIP o PDF).');
        }
        if ((int)($f['size'] ?? 0) > 40_000_000) throw new RuntimeException('El archivo pesa más de 40 MB.');
        return self::http('GET', self::API . '/files/' . rawurlencode($f['id']) . '?alt=media&supportsAllDrives=true');
    }

    /**
     * Revisa la carpeta e importa los archivos nuevos o modificados.
     * @return array{nuevos:int, ok:int, error:int, ignorado:int, pendientes:int, lineas:string[]}
     */
    /**
     * Revisa Drive: la carpeta de entrada y la carpeta de comprobantes de cada cliente (la que se carga en su ficha).
     * Con $soloCliente revisa únicamente la carpeta de comprobantes de ese cliente (rápido).
     */
    public static function sincronizar(int $max = 25, ?int $soloCliente = null): array
    {
        self::asegurarTablas();
        $desde = (int)date('Y') - 1;   // de los comprobantes, solo este año y el anterior
        $archivos = []; $diag = [];
        if (!$soloCliente) {
            $archivos = array_map(fn($f) => $f + ['raiz' => 'entrada'], self::listar());
            if ($comp = self::config()['comprobantes']) {
                foreach (self::listar($comp, '', 0, $desde) as $f) $archivos[] = $f + ['raiz' => 'comprobantes'];
            }
        }
        $w = $soloCliente ? ' AND id=' . (int)$soloCliente : '';
        foreach (Db::all("SELECT id, cuit, razon_social, drive_comprobantes FROM clientes WHERE activo=1 AND drive_comprobantes IS NOT NULL AND drive_comprobantes<>''$w") as $cl) {
            $pref = $cl['cuit'] . ' - ' . $cl['razon_social'];
            try {
                // Solo las subcarpetas de los impuestos que el cliente tiene cargados (IVA, AUT, MON, GPF, GPJ, ARBA IIBB...)
                $tiene = array_keys(Obligaciones::delCliente((int)$cl['id']));
                $subs = self::subcarpetas($cl['drive_comprobantes']);
                // Archivos sueltos en la carpeta del cliente: consulta de VEPs de ARCA y aviso de deudas de ARBA
                $sueltos = array_values(array_filter(self::listar($cl['drive_comprobantes'], $pref, 4, $desde), fn($f) => preg_match('/consultaveps|aviso|deuda/i', $f['name'])));
                foreach ($sueltos as $f) $archivos[] = $f + ['raiz' => 'comprobantes'];
                if ($sueltos) $diag[] = 'Carpeta principal: ' . count($sueltos) . ' archivo(s) de pagos o deudas (' . implode(', ', array_map(fn($f) => '«' . $f['name'] . '»', array_slice($sueltos, 0, 3))) . ')';
                if (!$subs && !$sueltos) $diag[] = 'La carpeta no tiene subcarpetas (o la cuenta del dashboard no tiene acceso).';
                foreach ($subs as $sub) {
                    // Pagos ARCA / Pagos ARBA: consulta de VEPs, aviso de deudas de ARBA, Cuentas Tributarias…
                    // Pueden estar en la carpeta del cliente o dentro de la del año (cliente / 2026 / Pagos ARCA)
                    $carpetasPagos = [];
                    if (self::esCarpetaPagos($sub['name'])) $carpetasPagos[] = [$sub, $pref . ' / ' . $sub['name']];
                    elseif (preg_match('/^\s*(\d{4})\s*$/', $sub['name'], $ya)) {
                        if ($desde && (int)$ya[1] < $desde) continue;
                        foreach (self::subcarpetas($sub['id']) as $s2) if (self::esCarpetaPagos($s2['name'])) $carpetasPagos[] = [$s2, $pref . ' / ' . $sub['name'] . ' / ' . $s2['name']];
                        if (!$carpetasPagos) { $diag[] = "«{$sub['name']}»: no tiene carpetas «Pagos ARCA» ni «Pagos ARBA»"; continue; }
                    }
                    if ($carpetasPagos) {
                        foreach ($carpetasPagos as [$cp, $nomCp]) {
                            $lista = array_values(array_filter(self::listar($cp['id'], $nomCp, 2, $desde), fn($f) => in_array(strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)), ['csv', 'pdf', 'do', 'xls', 'xlsx'], true)));
                            $diag[] = "«{$nomCp}»: " . count($lista) . ' archivo(s) de pagos (consulta de VEPs, aviso de deudas ARBA, Cuentas Tributarias)';
                            foreach ($lista as $f) $archivos[] = $f + ['raiz' => 'comprobantes', 'pagos' => true];
                        }
                        continue;
                    }
                    if (Liquidaciones::esSubcarpetaPlanes($sub['name'])) {
                        $lista = array_values(array_filter(self::listar($sub['id'], $pref . ' / ' . $sub['name'], 3, null), fn($f) => strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) === 'pdf'));
                        $diag[] = "«{$sub['name']}»: " . count($lista) . ' PDF de planes de facilidades';
                        foreach ($lista as $f) $archivos[] = $f + ['raiz' => 'comprobantes', 'planes' => true];
                        continue;
                    }
                    $cods = Liquidaciones::codigosDeSubcarpeta($sub['name']);
                    if (!$cods) { $diag[] = "«{$sub['name']}»: no es una subcarpeta conocida (IVA, AUT, MON, GPF, GPJ, ARBA IIBB, ARBA Percepciones, PARCA…)"; continue; }
                    if (!array_intersect($cods, $tiene)) { $diag[] = "«{$sub['name']}»: el cliente no tiene cargado " . implode(' ni ', array_map([Obligaciones::class, 'corto'], $cods)); continue; }
                    $lista = self::listar($sub['id'], $pref . ' / ' . $sub['name'], 2, $desde);
                    $validos = count(array_filter($lista, fn($f) => Liquidaciones::nombre($f['name']) || preg_match('/aviso|deuda/i', $f['name']) || Liquidaciones::esRecibo($f['name'], $f['carpeta'])));
                    $diag[] = "«{$sub['name']}»: " . count($lista) . ' archivo(s), ' . $validos . ' con el formato IMPUESTO-CUIT-DDJJ|VEP-MMAA.pdf'
                        . (count($lista) > $validos ? ' (los demás se ignoran: p. ej. «' . current(array_filter(array_column($lista, 'name'), fn($n) => !Liquidaciones::nombre($n) && !preg_match('/aviso|deuda/i', $n) && !preg_match('/^\d{11}(\s*-?\s*SAC|\s*-\s*[12])?\.pdf$/i', $n))) . '»)' : '');
                    foreach ($lista as $f) $archivos[] = $f + ['raiz' => 'comprobantes'];
                }
            } catch (\Throwable $e) {
                Db::log('drive', (int)$cl['id'], false, 'No se pudo leer la carpeta de comprobantes de ' . $cl['razon_social'] . ': ' . $e->getMessage());
            }
        }
        $hechos = [];
        // Se saltean los ya cargados; los ignorados o con error se reintentan si el lector se actualizó desde entonces
        // Ya procesados: mismo archivo y misma versión. Uno ignorado que se movió de carpeta (p. ej. un recibo al que se le
        // agregó la carpeta del año en Sueldos) se vuelve a leer, aunque Drive no cambie la fecha de modificación.
        foreach (Db::all("SELECT file_id, modificado, IF(estado='ignorado', carpeta, NULL) AS carpeta FROM drive_archivos WHERE (estado='ok' AND NOT (COALESCE(lector,0) < 3 AND nombre REGEXP '^IIBB-[0-9]{11}-(VEP|PAGO)') AND NOT (COALESCE(lector,0) < 7 AND nombre REGEXP '^[Cc][Mm][Mm]-[0-9]{11}-[Dd][Dd][Jj][Jj]')) OR lector >= ?", [self::LECTOR]) as $r) $hechos[$r['file_id'] . '|' . $r['modificado']] = $r['carpeta'];
        // VEP que quedaron sin importe (leídos con un lector viejo): se vuelven a leer una vez por versión del lector
        foreach (Db::all("SELECT DISTINCT cliente_id FROM obligacion_pagos WHERE importe IS NULL") as $r) {
            $cid = (int)$r['cliente_id'];
            $sin = [];
            foreach (Db::all('SELECT codigo, periodo FROM obligacion_pagos WHERE cliente_id=? AND importe IS NULL', [$cid]) as $x) $sin[$x['codigo'] . '|' . $x['periodo']] = true;
            foreach (Liquidaciones::archivos($cid) as $cod => $pers) foreach ($pers as $per => $docs) {
                if (empty($docs['VEP']) || !isset($sin[$cod . '|' . $per])) continue;
                $f = Db::one('SELECT file_id, modificado, COALESCE(lector,0) AS lector FROM drive_archivos WHERE file_id=?', [$docs['VEP']['id']]);
                if ($f && (int)$f['lector'] < self::LECTOR) unset($hechos[$f['file_id'] . '|' . $f['modificado']]);
            }
        }
        $nuevos = array_values(array_filter($archivos, function ($f) use ($hechos) {
            $k = $f['id'] . '|' . $f['modifiedTime'];
            if (!array_key_exists($k, $hechos)) return true;
            return $hechos[$k] !== null && $hechos[$k] !== mb_substr((string)$f['carpeta'], 0, 300);
        }));
        usort($nuevos, fn($a, $b) => strcmp($a['modifiedTime'], $b['modifiedTime']));

        $res = ['diag' => $diag, 'nuevos' => count($nuevos), 'ok' => 0, 'error' => 0, 'ignorado' => 0, 'pendientes' => 0, 'lineas' => [], 'clientes_nuevos' => []];

        // Carpetas de CUIT que todavía no son clientes: esos archivos quedan en espera (no se descargan ni se marcan)
        $conocidas = array_flip(array_column(Db::all('SELECT cuit FROM clientes'), 'cuit'));
        $procesar = [];
        foreach ($nuevos as $f) {
            $cuit = Ingesta::cuitDeCarpeta($f['carpeta']);
            if ($cuit && !isset($conocidas[$cuit])) {
                $res['clientes_nuevos'][$cuit] ??= ['nombre' => Ingesta::nombreDeCarpeta($f['carpeta'], $cuit), 'archivos' => 0];
                $res['clientes_nuevos'][$cuit]['archivos']++;
                continue;
            }
            $procesar[] = $f;
        }
        $res['pendientes'] = max(0, count($procesar) - $max);

        foreach (array_slice($procesar, 0, $max) as $f) {
            $estado = 'ok'; $detalle = ''; $clienteId = null;
            $tmp = null;
            try {
                $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
                if (($f['raiz'] ?? '') === 'comprobantes' && Liquidaciones::esRecibo($f['name'], $f['carpeta'])) {
                    // Recibo de haberes (CUIL.pdf en Sueldos): se registra sin descargarlo, para mandarlo en la tanda 1
                    $cuitCli = Ingesta::cuitDeCarpeta($f['carpeta']);
                    $clienteId = $cuitCli ? (int)(Db::one('SELECT id FROM clientes WHERE cuit=?', [$cuitCli])['id'] ?? 0) ?: null : null;
                    $perR = Liquidaciones::periodoDeCarpeta($f['carpeta']);
                    if (!$clienteId || !$perR) { $estado = 'ignorado'; $detalle = 'Recibo de sueldo: ' . (!$clienteId ? 'no se reconoce el cliente de la carpeta' : 'falta el año o el mes en la carpeta') . ' (va en … / Sueldos / AAAA / MM-Mes, p. ej. Sueldos / 2026 / 12-Dic).'; }
                    else $detalle = (Liquidaciones::esReciboSac($f['name']) ? 'Recibo SAC' : (($q = Liquidaciones::quincenaRecibo($f['name'])) ? "Recibo {$q}ª quincena" : 'Recibo de haberes')) . ' · CUIL ' . substr($f['name'], 0, 11) . ' · ' . Obligaciones::etiquetaPeriodo($perR);
                } elseif (($f['raiz'] ?? '') === 'comprobantes' && !Liquidaciones::nombre($f['name']) && empty($f['planes']) && empty($f['pagos']) && !preg_match('/aviso|deuda|consultaveps|facilidad/i', $f['name'])) {
                    $estado = 'ignorado';
                    $detalle = 'Carpeta de comprobantes: el nombre no tiene el formato IMPUESTO-CUIT-DDJJ|VEP-MMAA.pdf.';
                } elseif (!in_array($ext, ['csv', 'zip', 'pdf', 'xlsx', 'xls', 'do'], true)) {
                    $estado = 'ignorado';
                    $detalle = 'Formato no soportado todavía (.' . $ext . ').';
                } else {
                    $tmp = tempnam(sys_get_temp_dir(), 'drv');
                    file_put_contents($tmp, self::descargar($f));
                    $r = Ingesta::procesar($tmp, $f['name'], $f['carpeta'], $f['modifiedTime'] ?? null);
                    $clienteId = $r['cliente_id'];
                    $detalle = $r['detalle'];
                    if (!empty($r['ignorado'])) $estado = 'ignorado';
                }
            } catch (ClienteNuevo $e) {
                // CUIT detectada en el contenido (archivo suelto): también queda en espera del alta
                if ($tmp) @unlink($tmp);
                $res['clientes_nuevos'][$e->cuit] ??= ['nombre' => $e->nombre, 'archivos' => 0];
                $res['clientes_nuevos'][$e->cuit]['archivos']++;
                continue;
            } catch (\Throwable $e) {
                $estado = 'error';
                $detalle = $e->getMessage();
            } finally {
                if ($tmp && is_file($tmp)) @unlink($tmp);
            }
            Db::exec('REPLACE INTO drive_archivos (file_id, modificado, nombre, carpeta, cliente_id, estado, detalle, lector) VALUES (?,?,?,?,?,?,?,?)',
                [$f['id'], $f['modifiedTime'], mb_substr($f['name'], 0, 300), mb_substr($f['carpeta'], 0, 300), $clienteId, $estado, mb_substr($detalle, 0, 2000), self::LECTOR]);
            $res[$estado]++;
            $res['lineas'][] = ($f['carpeta'] ? $f['carpeta'] . ' / ' : '') . $f['name'] . ': ' . ($estado === 'ok' ? 'OK · ' : strtoupper($estado) . ' · ') . $detalle;
        }
        if (!$soloCliente) Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('drive_clientes_nuevos', ?)", [json_encode($res['clientes_nuevos'], JSON_UNESCAPED_UNICODE)]);
        Db::log('drive', null, $res['error'] === 0, sprintf('%d nuevos · %d ok · %d con error · %d ignorados', $res['nuevos'], $res['ok'], $res['error'], $res['ignorado'])
            . ($res['clientes_nuevos'] ? ' · ' . count($res['clientes_nuevos']) . ' cliente(s) nuevo(s) para dar de alta' : ''));
        return $res;
    }
}
