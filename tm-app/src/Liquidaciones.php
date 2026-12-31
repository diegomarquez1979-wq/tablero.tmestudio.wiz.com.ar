<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Comprobantes de liquidación del estudio (DDJJ presentadas y VEP), guardados fuera del dashboard:
 *   CUIT - Razón social / IVA / 2026 / f2051-30719331714-DDJJ-1126.pdf
 *   CUIT - Razón social / IVA / 2026 / f2051-30719331714-VEP-1126.pdf
 * El nombre trae formulario, CUIT, tipo y período (MMAA). Con eso se encuentra la obligación del tablero y se completa:
 * DDJJ -> respalda la presentación (fecha, n° de transacción) + importe a pagar.
 * VEP  -> confirma n° de transacción e importe (VEP emitido). NO confirma el pago: eso lo verifica el SCT posterior al vencimiento.
 *         En lo que se paga (monotributo, autónomos, anticipos) emitir el VEP es la tarea del estudio: queda cumplida.
 */
final class Liquidaciones
{
    /** Formulario -> impuesto del catálogo. */
    public const FORMULARIOS = [
        '2051' => 'IVA', '2002' => 'IVA', '809' => 'IVA',
        '931' => 'F931',
        '744' => 'SICORE', '2004' => 'SICORE',
        '711' => 'GAN_PH', '713' => 'GAN_SOC',
        '762' => 'BP', '2001' => 'BP', '899' => 'BP_ACC',
        '152' => 'MONOTRIBUTO', '184' => 'MONOTRIBUTO',
        '1078' => 'AUTONOMOS',
        // Prefijos por impuesto en lugar de formulario: IIBB-cuit-DDJJ-1126.pdf
        'iibb' => 'IIBB_ARBA', 'arba' => 'IIBB_ARBA', 'cm' => 'IIBB_CM', 'cm03' => 'IIBB_CM', 'fcm03' => 'IIBB_CM', 'cm05' => 'CM05', 'cmm' => 'IIBB_CM', 'cma' => 'CM05', 'agip' => 'IIBB_CABA',
        'perc' => 'ARBA_PERC', 'ret' => 'ARBA_RET', 'iva' => 'IVA', 'aut' => 'AUTONOMOS', 'mon' => 'MONOTRIBUTO',
        'gpf' => 'GAN_PH', 'gpj' => 'GAN_SOC', 'ag' => 'ANT_GAN', 'bp' => 'BP', 'sicore' => 'SICORE',
    ];

    /**
     * Subcarpetas dentro de la carpeta de comprobantes del cliente -> impuestos que cubre.
     * La revisión entra solo en las que corresponden a impuestos que el cliente tiene cargados.
     */
    public const SUBCARPETAS = [
        'IVA' => ['IVA'],
        'AUT' => ['AUTONOMOS'],
        'MON' => ['MONOTRIBUTO', 'RECATEG'],
        'GPF' => ['GAN_PH', 'ANT_GAN'],
        'GPJ' => ['GAN_SOC', 'ANT_GAN'],
        'ARBA IIBB' => ['IIBB_ARBA', 'ARBA_ANUAL'],
        'ARBA PERCEPCIONES' => ['ARBA_PERC'],
        // otras que también reconoce
        'ARBA RETENCIONES' => ['ARBA_RET', 'ARBA_RET_Q1'],
        'BP' => ['BP', 'ANT_BP', 'BP_ACC'],
        'F931' => ['F931'],
        'SUELDOS' => ['F931'],
        'SICORE' => ['SICORE', 'SICORE_Q1'],
        'CM' => ['IIBB_CM', 'CM05'],
        'AGIP' => ['IIBB_CABA'],
    ];

    /** Impuestos que cubre una subcarpeta ("ARBA IIBB", "gpf"...), o [] si no es una de las conocidas. */
    public static function codigosDeSubcarpeta(string $nombre): array
    {
        // Se compara sin espacios, guiones ni símbolos: "ARBA IIBB", "ARBA - IIBB", "ARBA_IIBB", "IIBB ARBA" son lo mismo
        $norm = fn(string $s) => preg_replace('/[^A-Z0-9]/', '', strtoupper((string)iconv('UTF-8', 'ASCII//TRANSLIT', $s)));
        $k = $norm($nombre);
        if ($k === '') return [];
        $alias = ['IIBBARBA' => 'ARBA IIBB', 'INGRESOSBRUTOS' => 'ARBA IIBB', 'INGRESOSBRUTOSARBA' => 'ARBA IIBB', 'ARBAINGRESOSBRUTOS' => 'ARBA IIBB', 'IIBB' => 'ARBA IIBB',
                  'PERCEPCIONESARBA' => 'ARBA PERCEPCIONES', 'ARBAPERCEPCION' => 'ARBA PERCEPCIONES', 'PERCEPCIONES' => 'ARBA PERCEPCIONES',
                  'RETENCIONESARBA' => 'ARBA RETENCIONES', 'AUTONOMOS' => 'AUT', 'MONOTRIBUTO' => 'MON', 'GANANCIAS' => 'GPF', 'GANANCIASPF' => 'GPF', 'GANANCIASPJ' => 'GPJ',
                  'BIENESPERSONALES' => 'BP', 'CONVENIO' => 'CM', 'CONVENIOMULTILATERAL' => 'CM', 'CARGASSOCIALES' => 'F931', '931' => 'F931', 'SUELDO' => 'SUELDOS', 'SUELDOSYJORNALES' => 'SUELDOS', 'EMPLEADOR' => 'SUELDOS'];
        foreach (self::SUBCARPETAS as $nom => $cods) if ($norm($nom) === $k) return $cods;
        return isset($alias[$k]) ? self::SUBCARPETAS[$alias[$k]] : [];
    }

    /** Nombre de carpeta -> impuesto (por si el formulario no alcanza). */
    private const CARPETAS = [
        'iva' => 'IVA', 'f931' => 'F931', '931' => 'F931', 'cargas sociales' => 'F931', 'sicore' => 'SICORE', 'sire' => 'SICORE',
        'ganancias' => 'GAN_PH', 'bienes personales' => 'BP', 'monotributo' => 'MONOTRIBUTO', 'autonomos' => 'AUTONOMOS', 'autónomos' => 'AUTONOMOS',
        'iibb' => 'IIBB_ARBA', 'ingresos brutos' => 'IIBB_ARBA', 'arba' => 'IIBB_ARBA', 'convenio' => 'IIBB_CM', 'cm03' => 'IIBB_CM', 'agip' => 'IIBB_CABA',
        'percepciones' => 'ARBA_PERC', 'retenciones' => 'ARBA_RET',
    ];

    /** Código de impuesto de ARCA (Cuentas Tributarias) -> impuesto del catálogo. */
    public const IMPUESTOS_SCT = [
        30 => 'IVA', 301 => 'F931', 351 => 'F931', 302 => 'F931', 352 => 'F931', 312 => 'F931', 28 => 'F931', 270 => 'F931',
        217 => 'SICORE', 767 => 'SICORE', 11 => 'GAN_PH', 10 => 'GAN_SOC', 180 => 'BP', 181 => 'BP_ACC',
        20 => 'MONOTRIBUTO', 21 => 'MONOTRIBUTO', 24 => 'MONOTRIBUTO', 308 => 'AUTONOMOS',
    ];

    public static function codigoSct(string $impuesto): ?string
    {
        return preg_match('/^\s*(\d+)/', $impuesto, $m) ? (self::IMPUESTOS_SCT[(int)$m[1]] ?? null) : null;
    }

    public static function asegurarTablas(): void
    {
        Obligaciones::asegurarTablas();
        Db::exec("CREATE TABLE IF NOT EXISTS obligacion_pagos (
            cliente_id INT NOT NULL,
            codigo VARCHAR(20) NOT NULL,
            periodo VARCHAR(8) NOT NULL,
            fecha DATE NULL,
            importe DECIMAL(16,2) NULL,
            nro_vep VARCHAR(40) NULL,
            archivo VARCHAR(300) NULL,
            origen VARCHAR(30) NOT NULL DEFAULT 'VEP',
            vencimiento DATE NULL,
            registrado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, codigo, periodo),
            FOREIGN KEY (cliente_id) REFERENCES clientes(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if (!Db::one("SHOW COLUMNS FROM obligacion_pagos LIKE 'vencimiento'")) Db::exec('ALTER TABLE obligacion_pagos ADD COLUMN vencimiento DATE NULL AFTER origen');
    }

    /**
     * "f2051-30719331714-DDJJ-1126.pdf" -> [formulario, cuit, tipo, periodo]. También acepta período anual ("-2025").
     * @return array{form:string, cuit:string, tipo:string, periodo:string}|null
     */
    public static function nombre(string $archivo): ?array
    {
        // Anticipo de Ganancias: AG-nro-VEP-aaaa.pdf (n° de anticipo y período fiscal; la CUIT sale de la carpeta del cliente)
        if (preg_match('/^AG[-_ ](\d{1,2})(?:[-_ ](VEP|PAGO))?[-_ ](20\d{2})(?:\D.*)?\.pdf$/i', trim($archivo), $m) && (int)$m[1] >= 1 && (int)$m[1] <= 10)
            return ['form' => 'ag', 'cuit' => null, 'tipo' => 'VEP', 'periodo' => $m[3] . 'A' . (int)$m[1]];
        if (!preg_match('/^(?:f\.?(?=\d))?([A-Za-z0-9]{2,8})[-_ ](\d{11})[-_ ](?:(DDJJ|VEP|PAGO|ACUSE|DEUDA|AVISO)(?:[ _][A-Za-zÀ-ÿ]+)*[-_ ])?(\d{4}|\d{6})(?:\D.*)?\.pdf$/i', trim($archivo), $m)) return null;
        // Sin tipo en el nombre (mon-CUIT-MMAA.pdf): en monotributo y autónomos es el VEP
        if ($m[3] === '') { if (!in_array(strtolower($m[1]), ['mon', 'aut'], true)) return null; $m[3] = 'VEP'; }
        $p = $m[4];
        if (strlen($p) === 4) $per = (int)substr($p, 0, 2) >= 1 && (int)substr($p, 0, 2) <= 12 && !str_starts_with($p, '20') ? '20' . substr($p, 2, 2) . substr($p, 0, 2) : $p;  // MMAA o AAAA
        else $per = str_starts_with($p, '20') ? $p : substr($p, 2, 4) . substr($p, 0, 2);                                                          // AAAAMM o MMAAAA
        $tipo = strtoupper($m[3]);
        return ['form' => strtolower($m[1]), 'cuit' => $m[2], 'tipo' => $tipo === 'ACUSE' ? 'DDJJ' : ($tipo === 'PAGO' ? 'VEP' : $tipo), 'periodo' => $per];
    }

    /**
     * Recibo de haberes dentro de la carpeta de Sueldos: CUIL.pdf (mensual), CUIL-1.pdf / CUIL-2.pdf (1ª y 2ª quincena)
     * o CUILSAC.pdf (aguinaldo).
     */
    public static function esRecibo(string $archivo, string $carpeta): bool
    {
        return (bool)preg_match('/^\d{11}(\s*-?\s*SAC|\s*-\s*[12])?\.pdf$/i', trim($archivo)) && (bool)preg_match('#/\s*sueldos?\b#i', '/' . $carpeta);
    }

    /** Quincena de un recibo: 1 (CUIL-1.pdf), 2 (CUIL-2.pdf) o null (mensual / SAC). */
    public static function quincenaRecibo(string $archivo): ?int
    {
        return preg_match('/^\d{11}\s*-\s*([12])\.pdf$/i', trim($archivo), $m) ? (int)$m[1] : null;
    }

    public static function esReciboSac(string $archivo): bool
    {
        return (bool)preg_match('/^\d{11}\s*-?\s*SAC\.pdf$/i', trim($archivo));
    }

    /**
     * Período (AAAAMM) de una carpeta de Sueldos. Acepta «… / Sueldos / 2026 / 11-Nov», «… / 2026 / 11», «… / 2026 / Noviembre»,
     * «… / Sueldos / 2026-11», «… / 11-2026» y «… / 11.2026».
     */
    public static function periodoDeCarpeta(string $carpeta): ?string
    {
        static $meses = ['ENE' => 1, 'FEB' => 2, 'MAR' => 3, 'ABR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AGO' => 8, 'SEP' => 9, 'SET' => 9, 'OCT' => 10, 'NOV' => 11, 'DIC' => 12];
        $anio = null; $mes = null;
        foreach (array_map('trim', explode('/', $carpeta)) as $seg) {
            if (preg_match('/^(20\d{2})\s*[-_.\/ ]\s*(\d{1,2})\b/', $seg, $m) && (int)$m[2] >= 1 && (int)$m[2] <= 12) { $anio = $m[1]; $mes = (int)$m[2]; continue; }
            if (preg_match('/^(\d{1,2})\s*[-_.\/ ]\s*(20\d{2})$/', $seg, $m) && (int)$m[1] >= 1 && (int)$m[1] <= 12) { $anio = $m[2]; $mes = (int)$m[1]; continue; }
            if (preg_match('/^(20\d{2})$/', $seg, $m)) { $anio = $m[1]; continue; }
            if (!$anio) continue;
            if (preg_match('/^(\d{1,2})\b/', $seg, $m) && (int)$m[1] >= 1 && (int)$m[1] <= 12) $mes = (int)$m[1];
            else {
                $k = strtoupper(substr((string)iconv('UTF-8', 'ASCII//TRANSLIT', $seg), 0, 3));
                if (isset($meses[$k])) $mes = $meses[$k];
            }
        }
        return $anio && $mes ? $anio . str_pad((string)$mes, 2, '0', STR_PAD_LEFT) : null;
    }

    /** Recibos de haberes leídos de Drive para un período: [['id','nombre','cuil'], …] */
    /** $quincena: null = todos los recibos de haberes del período; 0 = solo los mensuales (CUIL.pdf); 1 / 2 = los de esa quincena. */
    public static function recibos(int $clienteId, string $periodo, bool $sac = false, ?int $quincena = null): array
    {
        if (!Db::one("SHOW TABLES LIKE 'drive_archivos'")) return [];
        $out = [];
        foreach (Db::all("SELECT file_id, nombre, carpeta FROM drive_archivos WHERE cliente_id=? AND estado='ok' AND nombre REGEXP '^[0-9]{11}' ORDER BY nombre", [$clienteId]) as $f) {
            if (!self::esRecibo($f['nombre'], $f['carpeta']) || self::esReciboSac($f['nombre']) !== $sac || self::periodoDeCarpeta($f['carpeta']) !== $periodo) continue;
            $q = self::quincenaRecibo($f['nombre']);
            if ($quincena !== null && ($q ?? 0) !== $quincena) continue;
            $out[] = ['id' => $f['file_id'], 'nombre' => $f['nombre'], 'cuil' => substr($f['nombre'], 0, 11), 'quincena' => $q];
        }
        return $out;
    }

    /** Subcarpeta de planes de facilidades de ARCA ("PARCA", "Planes", "Mis Facilidades"...): se revisa siempre. */
    public static function esSubcarpetaPlanes(string $nombre): bool
    {
        $k = preg_replace('/[^A-Z0-9]/', '', strtoupper((string)iconv('UTF-8', 'ASCII//TRANSLIT', $nombre)));
        return in_array($k, ['PARCA', 'PLANESARCA', 'PLANES', 'PLANESDEPAGO', 'PLANESDEFACILIDADES', 'MISFACILIDADES', 'FACILIDADES', 'PLANARCA'], true);
    }

    /**
     * Archivos de liquidación ya leídos de las carpetas de Drive del cliente:
     * [codigo][periodo]['DDJJ'|'ACUSE'|'VEP'] => ['id' => file_id de Drive, 'nombre' => ...]
     */
    public static function archivos(int $clienteId): array
    {
        if (!Db::one("SHOW TABLES LIKE 'drive_archivos'")) return [];
        $out = [];
        foreach (Db::all("SELECT file_id, nombre, carpeta, modificado FROM drive_archivos WHERE cliente_id=? AND estado='ok' ORDER BY modificado", [$clienteId]) as $f) {
            $n = self::nombre($f['nombre']);
            if (!$n) continue;
            $tipo = preg_match('/[-_ ](DDJJ|VEP|PAGO|ACUSE)/i', $f['nombre'], $m) ? (['PAGO' => 'VEP'][strtoupper($m[1])] ?? strtoupper($m[1])) : $n['tipo'];
            $cod = self::codigoDe($n['form'], (string)$f['carpeta']);
            if (!$cod) continue;
            if ($cod === 'IIBB_ARBA' && strlen($n['periodo']) === 4) $cod = 'ARBA_ANUAL';
            $out[$cod][$n['periodo']][$tipo] = ['id' => $f['file_id'], 'nombre' => $f['nombre']];   // el más nuevo pisa al anterior
        }
        return $out;
    }

    private static function etqForm(string $f): string
    {
        return ctype_digit($f) ? 'F.' . $f : strtoupper($f);
    }

    public static function codigoDe(string $form, string $carpeta): ?string
    {
        // La subcarpeta del cliente manda (IVA, AUT, MON, GPF, GPJ, ARBA IIBB, ARBA Percepciones...)
        $sub = null;
        foreach (explode(' / ', $carpeta) as $seg) if (self::codigosDeSubcarpeta($seg)) $sub = self::codigosDeSubcarpeta($seg);
        if ($sub) {
            $porForm = self::FORMULARIOS[$form] ?? null;
            return $porForm && in_array($porForm, $sub, true) ? $porForm : $sub[0];
        }
        if (isset(self::FORMULARIOS[$form])) return self::FORMULARIOS[$form];
        foreach (array_reverse(explode(' / ', mb_strtolower($carpeta))) as $seg) {
            $seg = trim(preg_replace('/^\d{11}\s*-\s*/', '', $seg));
            if ($seg !== '' && isset(self::CARPETAS[$seg])) return self::CARPETAS[$seg];
            foreach (self::CARPETAS as $k => $v) if (str_contains($seg, (string)$k)) return $v;
        }
        return null;
    }

    /** Texto plano del PDF, renglón por renglón. */
    private static function texto(string $bytes): string
    {
        try { $items = PdfTexto::items($bytes); } catch (\Throwable) { return ''; }
        usort($items, fn($a, $b) => [round($a['y']), $a['x']] <=> [round($b['y']), $b['x']]);
        $lineas = []; $y = null;
        foreach ($items as $i) {
            if ($y === null || abs($i['y'] - $y) > 2) { $lineas[] = ''; $y = $i['y']; }
            $lineas[count($lineas) - 1] .= ($lineas[count($lineas) - 1] === '' ? '' : ' ') . $i['t'];
        }
        return implode("\n", $lineas);
    }

    private static function fecha(string $t, array $rotulos): ?string
    {
        foreach ($rotulos as $r) {
            if (preg_match('/' . $r . '[^\d\n]{0,25}(\d{2})[\/-](\d{2})[\/-](\d{4})/iu', $t, $m)) return "$m[3]-$m[2]-$m[1]";
            if (preg_match('/' . $r . '[^\d\n]{0,25}(\d{4})-(\d{2})-(\d{2})\b/iu', $t, $m)) return "$m[1]-$m[2]-$m[3]";
        }
        return null;
    }

    private static function procesarArba(array $a, array $n, int $cid, array $c, string $cod, string $per, string $fArch, string $ruta): array
    {
        $aviso = '';
        if ($cod === 'IIBB_ARBA' && !empty($a['periodo']) && $a['periodo'] !== $per) {
            $aviso = ' · ojo: el nombre dice ' . Obligaciones::etiquetaPeriodo($per) . ' pero el PDF es de ' . Obligaciones::etiquetaPeriodo($a['periodo']) . ' (se usó el del PDF)';
            $per = $a['periodo'];
        }
        $etq = Obligaciones::corto($cod) . ' ' . Obligaciones::etiquetaPeriodo($per);
        $plata = fn(?float $v) => '$ ' . number_format(abs((float)$v), 2, ',', '.');
        if ($a['tipo'] === 'vep') {
            $fecha = $a['fecha'] ?? $fArch;
            Db::exec('REPLACE INTO obligacion_pagos (cliente_id, codigo, periodo, fecha, importe, nro_vep, archivo, origen, vencimiento) VALUES (?,?,?,?,?,?,?,?,?)',
                [$cid, $cod, $per, $fecha, $a['importe'], $a['nro_vep'], mb_substr($ruta, 0, 300), !empty($a['medio']) ? 'Pago electrónico ARBA' : 'Boleta ARBA', $a['vencimiento'] ?? null]);
            if ($a['importe'] !== null) Obligaciones::guardarImporte($cid, $cod, $per, max(0.0, (float)$a['importe']), null);
            if (Obligaciones::esPago($cod)) Obligaciones::marcar($cid, $cod, $per, $fecha, $a['nro_vep'], 'VEP emitido: el pago lo verifica el SCT', null, 'Boleta ARBA');
            Arba::guardar($cid, $per, array_diff_key($a, ['vencimiento' => 1]), $ruta, false);   // el vencimiento del VEP no es el de la DDJJ
            Db::log('liquidaciones', $cid, true, "$etq · boleta ARBA" . ($a['importe'] !== null ? ' ' . $plata($a['importe']) : ''));
            return ['cliente_id' => $cid, 'detalle' => "{$c['razon_social']} · $etq · boleta/VEP emitido" . ($a['nro_vep'] ? " · n° {$a['nro_vep']}" : '')
                . ($a['importe'] !== null ? ' · ' . $plata($a['importe']) : '') . (!empty($a['vencimiento']) ? ' · vence ' . date('d/m/Y', strtotime($a['vencimiento'])) : ' · ' . date('d/m/Y', strtotime($fecha))) . $aviso];
        }
        // DDJJ completa o constancia de presentación
        $fecha = $a['fecha_presentacion'] ?? $fArch;
        $orig = $a['tipo'] === 'ddjj' ? 'DDJJ ARBA' : 'acuse ARBA';
        Obligaciones::marcar($cid, $cod, $per, $fecha, $a['nro_comprobante'] ?? null, $fecha === $fArch ? 'fecha tomada del archivo' : null, null, $orig);
        $saldo = $a['saldo_cierre'] ?? null;
        if ($saldo !== null) Obligaciones::guardarImporte($cid, $cod, $per, max(0.0, (float)$saldo), null);
        Arba::guardar($cid, $per, $a, $ruta, $a['tipo'] === 'ddjj');
        return ['cliente_id' => $cid, 'detalle' => "{$c['razon_social']} · $etq · DDJJ presentada el " . date('d/m/Y', strtotime($fecha))
            . (!empty($a['nro_comprobante']) ? " · comprobante {$a['nro_comprobante']}" : '')
            . ($saldo === null ? '' : ($saldo > 0 ? ' · a pagar ' . $plata($saldo) : ' · saldo a favor ' . $plata($saldo))) . $aviso];
    }

    private static function importe(string $t, array $rotulos): ?float
    {
        foreach ($rotulos as $r) {
            if (preg_match('/' . $r . '[^\d\n$]{0,40}\$?\s*(-?[\d.]+,\d{2}|-?[\d,]+\.\d{2})/iu', $t, $m)) return Planilla::num($m[1]);
        }
        return null;
    }

    /**
     * Procesa un comprobante. $modificado: fecha del archivo (se usa si el PDF no trae la fecha).
     * @return array{cliente_id:int, detalle:string}
     */
    public static function procesar(string $path, string $archivo, string $carpeta, ?string $modificado = null): array
    {
        self::asegurarTablas();
        $n = self::nombre($archivo);
        if (!$n) throw new RuntimeException('El nombre no tiene el formato IMPUESTO-CUIT-DDJJ|VEP-MMAA.pdf.');
        $cuitCarpeta = Ingesta::cuitDeCarpeta($carpeta);
        // Nombres sin CUIT (AG-3-VEP-2026.pdf): es la del cliente de la carpeta
        if (!$n['cuit']) {
            if (!$cuitCarpeta) throw new RuntimeException('El nombre no trae CUIT: tiene que estar dentro de la carpeta del cliente («CUIT - Razón social / GPF»).');
            $n['cuit'] = $cuitCarpeta;
        }
        if ($cuitCarpeta && $cuitCarpeta !== $n['cuit']) throw new RuntimeException("El archivo es de la CUIT {$n['cuit']} pero está en la carpeta de la CUIT $cuitCarpeta.");
        $c = Ingesta::cliente($n['cuit'], $cuitCarpeta ? Ingesta::nombreDeCarpeta($carpeta, $cuitCarpeta) : '');
        $cid = (int)$c['id'];
        $cod = self::codigoDe($n['form'], $carpeta);
        if (!$cod || !isset(Obligaciones::catalogo()[$cod])) throw new RuntimeException("No sé a qué impuesto corresponde «" . self::etqForm($n['form']) . "»: avisame y lo sumo.");
        // "IIBB" genérico: el régimen que tiene el cliente (ARBA, Convenio o CABA)
        if (in_array($cod, ['IIBB_ARBA', 'IIBB_CM', 'IIBB_CABA'], true)) {
            $tiene = Obligaciones::delCliente($cid);
            if (!isset($tiene[$cod])) foreach (['IIBB_CM', 'IIBB_ARBA', 'IIBB_CABA'] as $alt) if (isset($tiene[$alt])) { $cod = $alt; break; }
        }
        // IIBB ARBA con período anual (IIBB-cuit-DDJJ-2026.pdf) es la DDJJ anual
        if ($cod === 'IIBB_ARBA' && strlen($n['periodo']) === 4 && isset(Obligaciones::catalogo()['ARBA_ANUAL'])) $cod = 'ARBA_ANUAL';
        $per = preg_match('/^\d{4}A\d{1,2}$/', $n['periodo']) ? $n['periodo'] : (Obligaciones::esAnual($cod) ? substr($n['periodo'], 0, 4) : $n['periodo']);
        $etq = Obligaciones::corto($cod) . ' ' . Obligaciones::etiquetaPeriodo($per);
        if (preg_match('/^\d{4}A\d{1,2}$/', $per)) $etq = Obligaciones::etiquetaPeriodo($per) . ' de ' . ($cod === 'ANT_BP' ? 'Bienes Personales' : 'Ganancias');
        $bytes = (string)file_get_contents($path);
        $fArch = $modificado ? date('Y-m-d', strtotime($modificado)) : date('Y-m-d');

        // IIBB ARBA: lector propio del R-606M (DDJJ, constancia de presentación y boleta/VEP)
        if (in_array($cod, ['IIBB_ARBA', 'ARBA_ANUAL'], true) && ($a = Arba::leer($bytes))) {
            return self::procesarArba($a, $n, $cid, $c, $cod, $per, $fArch, $carpeta . ' / ' . $archivo);
        }

        // Convenio Multilateral: la CM03 se guarda por jurisdicción (y sigue con la marca de presentación general)
        $notaCm = ''; $fechaCm = null;
        if ($n['tipo'] === 'DDJJ' && $cod === 'IIBB_CM' && ($cm = ConvenioMultilateral::leerCm03(self::texto($bytes)))) {
            if ($cm['cuit'] && $cm['cuit'] !== $n['cuit']) throw new RuntimeException("La CM03 es de la CUIT {$cm['cuit']} y el archivo dice {$n['cuit']}.");
            ConvenioMultilateral::importarCm03($cid, $cm, $carpeta . ' / ' . $archivo);
            $per = $cm['periodo'];
            $fechaCm = $cm['presentada'] ? substr($cm['presentada'], 0, 10) : null;
            $etq = Obligaciones::corto($cod) . ' ' . Obligaciones::etiquetaPeriodo($per);
            $notaCm = ' · CM03 por jurisdicción: ' . implode(', ', array_map(fn($k) => ConvenioMultilateral::JURISDICCIONES[$k] ?? $k, array_keys($cm['jurisdicciones'])))
                . ($cm['sin_codigo'] ? ' · no reconocí: ' . implode(', ', $cm['sin_codigo']) : '');
        }

        if ($n['tipo'] === 'DDJJ') {
            // F.2051 (Portal IVA): lector completo, ya marca la presentación y el saldo a pagar
            if ($cod === 'IVA') {
                try {
                    $r = PortalIva::importar($cid, $c['cuit'], $bytes);
                    return ['cliente_id' => $cid, 'detalle' => "{$c['razon_social']} · $etq · DDJJ presentada ({$r['estado']})" . ($r['omitida'] ? ' · omitida: hay una rectificativa posterior' : '')];
                } catch (\Throwable) { /* otro formato de IVA: sigue con la lectura general */ }
            }
            $t = self::texto($bytes);
            $fechaPdf = self::fecha($t, ['Fecha de presentaci[oó]n', 'Presentaci[oó]n', 'Fecha de recepci[oó]n', 'Fecha']);
            $fecha = $fechaCm ?? $fechaPdf ?? $fArch;
            // primero el n° de transacción; el verificador sólo si no hay transacción
            $nro = preg_match('/Transacci[oó]n[^\d\n]{0,20}(\d{5,})/iu', $t, $m) ? $m[1] : (preg_match('/Verificador[^\d\n]{0,20}(\d{5,})/iu', $t, $m) ? $m[1] : null);
            $imp = $cod === 'F931' ? null : self::importe($t, ['Saldo a (?:pagar|ingresar)', 'Importe a (?:pagar|ingresar)', 'Total a (?:pagar|ingresar)', 'Saldo de impuesto a favor de AFIP', 'Saldo a favor (?:de )?(?:AFIP|ARCA|ARBA)']);
            // F.931: la DDJJ no trae saldo; el importe es la suma de la sección VIII "Montos que se ingresan"
            if ($imp === null && $cod === 'F931' && preg_match_all('/\b(301|302|351|352|360|312|028|270|935)\s*-\s*[^\d\n]+?([\d.]+,\d{2})/u', $t, $mm, PREG_SET_ORDER)) {
                $vistos = [];
                foreach ($mm as $x) $vistos[$x[1]] ??= Planilla::num($x[2]);
                $imp = round(array_sum($vistos), 2);
            }
            // Una DDJJ sin fecha ni transacción (la impresión del F.931) no pisa la presentación que ya cargó el acuse
            $yaEsta = !$fechaPdf && !$nro && Db::one('SELECT 1 FROM presentaciones WHERE cliente_id=? AND codigo=? AND periodo=?', [$cid, $cod, $per]);
            if (!$yaEsta) Obligaciones::marcar($cid, $cod, $per, $fecha, $nro, $fecha === $fArch ? 'fecha tomada del archivo' : null, null, 'acuse ' . self::etqForm($n['form']));
            if ($imp !== null) Obligaciones::guardarImporte($cid, $cod, $per, $imp, null);
            return ['cliente_id' => $cid, 'detalle' => "{$c['razon_social']} · $etq · DDJJ presentada el " . date('d/m/Y', strtotime($fecha))
                . ($nro ? " · transacción $nro" : '') . ($imp !== null ? ' · a pagar $ ' . number_format($imp, 2, ',', '.') : '') . $notaCm];
        }

        // VEP: confirma n° de transacción e importe (no el pago)
        $t = self::texto($bytes);
        $nroVep = preg_match('/(?:N[°ºro.]*\s*de\s*transacci[oó]n|Transacci[oó]n|VEP|Volante)[^\d\n]{0,25}(\d{6,})/iu', $t, $m) ? $m[1] : null;
        $imp = self::importe($t, ['Importe total', 'Total a pagar', 'Importe a pagar', 'Total', 'Importe']);
        $fecha = self::fecha($t, ['Fecha de generaci[oó]n', 'Fecha de emisi[oó]n', 'Generado el', 'Fecha']) ?? $fArch;
        $vto = self::fecha($t, ['Fecha de expiraci[oó]n', 'Fecha de vencimiento', 'V[aá]lido hasta', 'Vencimiento']);
        Db::exec('REPLACE INTO obligacion_pagos (cliente_id, codigo, periodo, fecha, importe, nro_vep, archivo, origen, vencimiento) VALUES (?,?,?,?,?,?,?,?,?)',
            [$cid, $cod, $per, $fecha, $imp, $nroVep, mb_substr($carpeta . ' / ' . $archivo, 0, 300), 'VEP ' . self::etqForm($n['form']), $vto]);
        // El VEP confirma el monto: es el importe a pagar de la obligación
        if ($imp !== null) Obligaciones::guardarImporte($cid, $cod, $per, $imp, null);
        // En lo que se paga, emitir el VEP es la tarea del estudio
        if (Obligaciones::esPago($cod)) Obligaciones::marcar($cid, $cod, $per, $fecha, $nroVep, 'VEP emitido: el pago lo verifica el SCT', null, 'VEP ' . self::etqForm($n['form']));
        Db::log('liquidaciones', $cid, true, "$etq · VEP emitido" . ($imp !== null ? ' $ ' . number_format($imp, 2, ',', '.') : ''));
        return ['cliente_id' => $cid, 'detalle' => "{$c['razon_social']} · $etq · VEP emitido" . ($nroVep ? " · VEP n° $nroVep" : '')
            . ($imp !== null ? ' · $ ' . number_format($imp, 2, ',', '.') : ' · importe no encontrado en el PDF') . ' · ' . date('d/m/Y', strtotime($fecha))];
    }
}
