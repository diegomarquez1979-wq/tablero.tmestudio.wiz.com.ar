<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Impuestos de cada cliente, calendario anual de vencimientos (por terminación de CUIT)
 * y seguimiento de presentaciones / pagos.
 *
 * Período: 'AAAAMM' para obligaciones mensuales, 'AAAA' para anuales.
 */
final class Obligaciones
{
    /**
     * codigo => [nombre, organismo, frecuencia, desfase, tipo]
     * desfase: período = mes de vencimiento + desfase (IVA vence en diciembre por el período noviembre: -1).
     * tipo: 'ddjj' se presenta; 'pago' se paga (monotributo, autónomos).
     */
    public const BASE = [
        'IVA'         => ['IVA', 'ARCA', 'mensual', -1, 'ddjj'],
        'MONOTRIBUTO' => ['Monotributo', 'ARCA', 'mensual', 0, 'pago'],
        'AUTONOMOS'   => ['Autónomos', 'ARCA', 'mensual', -1, 'pago'],
        'RECATEG'     => ['Recategorización de monotributo', 'ARCA', 'evento', 0, 'ddjj'],
        'F931'        => ['EMPLEADOR-APORTES SEG. SOCIAL (F.931)', 'ARCA', 'mensual', -1, 'ddjj'],
        'SICORE'      => ['Retenciones y percepciones (SICORE / SIRE)', 'ARCA', 'mensual', -1, 'ddjj'],
        'SICORE_Q1'   => ['SICORE 1ª quincena', 'ARCA', 'mensual', 0, 'pago'],
        'IIBB_ARBA'   => ['Ingresos Brutos ARBA', 'ARBA', 'mensual', -1, 'ddjj'],
        'ARBA_ANUAL'  => ['Ingresos Brutos ARBA DDJJ anual', 'ARBA', 'anual', 0, 'ddjj'],
        'ARBA_PERC'   => ['Agente de recaudación ARBA · percepciones', 'ARBA', 'mensual', -1, 'ddjj'],
        'ARBA_RET'    => ['Agente de recaudación ARBA · retenciones (mensual / 2ª quincena)', 'ARBA', 'mensual', -1, 'ddjj'],
        'ARBA_RET_Q1' => ['Agente de recaudación ARBA · retenciones 1ª quincena', 'ARBA', 'mensual', 0, 'pago'],
        'IIBB_CM'     => ['Ingresos Brutos Convenio Multilateral', 'COMARB', 'mensual', -1, 'ddjj'],
        'CM05'        => ['Convenio Multilateral DDJJ anual (CM05)', 'COMARB', 'anual', 0, 'ddjj'],
        'IIBB_CABA'   => ['Ingresos Brutos CABA', 'AGIP', 'mensual', -1, 'ddjj'],
        'GAN_PH'      => ['Ganancias personas humanas', 'ARCA', 'anual', 0, 'ddjj'],
        'BP'          => ['Bienes Personales', 'ARCA', 'anual', 0, 'ddjj'],
        'GAN_SOC'     => ['Ganancias sociedades', 'ARCA', 'anual', 0, 'ddjj'],
        'BP_ACC'      => ['Bienes Personales acciones y participaciones', 'ARCA', 'anual', 0, 'ddjj'],
        'ANT_GAN'     => ['Anticipos de Ganancias', 'ARCA', 'evento', 0, 'pago'],
        'ANT_BP'      => ['Anticipos de Bienes Personales', 'ARCA', 'evento', 0, 'pago'],
        'EECC_PUB'    => ['Estados contables (PUB)', 'ARCA', 'anual', 0, 'ddjj'],
    ];

    /** Obligaciones cuyo vencimiento sale de un dato del cliente (no del calendario por terminación de CUIT). */
    public const POR_CLIENTE = ['EECC_PUB'];
    /** Meses de anticipación del aviso en el calendario. */
    public const AVISO_EECC_MESES = 2;

    /** SRL, SAS y SA (por la razón social o el tipo societario). */
    public static function esSociedadComercial(?string $razon): bool
    {
        $r = mb_strtoupper(preg_replace('/[.\s]+/', '', (string)$razon));
        return (bool)preg_match('/(SRL|SAS|SA|SOCIEDADANONIMA|SOCIEDADDERESPONSABILIDADLIMITADA|SOCIEDADPORACCIONESSIMPLIFICADA|SAU|SACIF|SACI|SAIC|SAICF)$/', $r);
    }

    /** Vencimiento de los EECC: 6 meses después del cierre (si cierra a fin de mes, vence a fin de mes). */
    public static function vencimientoEecc(string $cierre): string
    {
        $d = new \DateTimeImmutable($cierre);
        $finDeMes = $d->format('d') === $d->format('t');
        $v = $d->modify('first day of this month')->modify('+6 month');
        return $finDeMes ? $v->format('Y-m-t') : $v->format('Y-m-') . str_pad((string)min((int)$d->format('d'), (int)$v->format('t')), 2, '0', STR_PAD_LEFT);
    }

    /** Cierre de ejercicio (AAAA-MM-DD) de un año dado, a partir de la fecha de balance cargada (se usa día y mes). */
    public static function cierreDelAnio(string $fechaBalance, int $anio): string
    {
        $m = (int)substr($fechaBalance, 5, 2); $dd = (int)substr($fechaBalance, 8, 2);
        $ult = (int)date('t', mktime(0, 0, 0, $m, 1, $anio));
        $finDeMes = $dd === (int)date('t', strtotime($fechaBalance));
        return sprintf('%04d-%02d-%02d', $anio, $m, $finDeMes ? $ult : min($dd, $ult));
    }

    /** Fecha del aviso: 2 meses antes del vencimiento (fin de mes si vence a fin de mes). */
    public static function avisoEecc(string $venc): string
    {
        $d = new \DateTimeImmutable($venc);
        $a = $d->modify('first day of this month')->modify('-' . self::AVISO_EECC_MESES . ' month');
        return $d->format('d') === $d->format('t') ? $a->format('Y-m-t') : $a->format('Y-m-') . str_pad((string)min((int)$d->format('d'), (int)$a->format('t')), 2, '0', STR_PAD_LEFT);
    }

    /** Inicio de actividades: los períodos anteriores no generan vencimientos. */
    public static function guardarInicio(int $clienteId, ?string $fecha): void
    {
        $fecha = trim((string)$fecha);
        if ($fecha !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) throw new RuntimeException('La fecha de inicio de actividades no es válida.');
        Db::exec('UPDATE clientes SET inicio_actividades=? WHERE id=?', [$fecha ?: null, $clienteId]);
    }

    /** ¿El período ya corresponde, según el inicio de actividades? (mensual, anual, semestre, anticipo o cierre de EECC) */
    public static function corresponde(?string $inicio, string $periodo, ?string $vencimiento = null): bool
    {
        if (!$inicio) return true;
        $mesIni = substr(str_replace('-', '', $inicio), 0, 6);
        if (preg_match('/^\d{6}$/', $periodo)) return $periodo >= $mesIni;                         // mensual / cierre de EECC
        if (preg_match('/^(\d{4})S([12])$/', $periodo, $m)) return $m[1] . ($m[2] === '1' ? '06' : '12') >= $mesIni;   // semestre: su último mes
        if (preg_match('/^\d{4}A\d{1,2}$/', $periodo)) return !$vencimiento || $vencimiento >= $inicio;   // anticipo: si vence después del inicio
        if (preg_match('/^\d{4}$/', $periodo)) return $periodo >= substr($inicio, 0, 4);           // anual
        return true;
    }

    public static function guardarFechaBalance(int $clienteId, ?string $fecha): void
    {
        $fecha = trim((string)$fecha);
        if ($fecha !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) throw new RuntimeException('La fecha de balance no es válida.');
        Db::exec('UPDATE clientes SET fecha_balance=? WHERE id=?', [$fecha ?: null, $clienteId]);
    }

    /**
     * Avisos de EECC (PUB) que caen en el mes: 2 meses antes de su vencimiento, si todavía no se presentaron.
     * @return array<int, array> id, cuit, razon_social, periodo, fecha (vencimiento), aviso (fecha del aviso)
     */
    public static function avisosMes(int $anio, int $mes, ?int $clienteId = null): array
    {
        $ini = sprintf('%04d-%02d-01', $anio, $mes); $fin = date('Y-m-t', strtotime($ini));
        $w = $clienteId ? ' AND c.id=' . (int)$clienteId : '';
        $out = [];
        foreach (Db::all("SELECT c.id, c.cuit, c.razon_social, c.fecha_balance FROM cliente_impuestos ci JOIN clientes c ON c.id=ci.cliente_id
                          WHERE c.activo=1 AND ci.codigo='EECC_PUB' AND c.fecha_balance IS NOT NULL$w") as $c) {
            foreach ([$anio - 1, $anio, $anio + 1] as $y) {
                $cierre = self::cierreDelAnio($c['fecha_balance'], $y);
                $venc = self::vencimientoEecc($cierre);
                $aviso = self::avisoEecc($venc);
                if ($aviso < $ini || $aviso > $fin) continue;
                $per = substr(str_replace('-', '', $cierre), 0, 6);
                $pres = Db::one('SELECT fecha FROM presentaciones WHERE cliente_id=? AND codigo=? AND periodo=?', [$c['id'], 'EECC_PUB', $per]);
                $out[] = ['id' => (int)$c['id'], 'cuit' => $c['cuit'], 'razon_social' => $c['razon_social'], 'codigo' => 'EECC_PUB',
                          'periodo' => $per, 'cierre' => $cierre, 'fecha' => $venc, 'aviso' => $aviso, 'presentada' => (bool)$pres];
            }
        }
        usort($out, fn($a, $b) => [$a['aviso'], $a['razon_social']] <=> [$b['aviso'], $b['razon_social']]);
        return $out;
    }

    public const ORGANISMOS = ['ARCA' => 'ARCA', 'ARBA' => 'ARBA · Provincia de Buenos Aires', 'AGIP' => 'AGIP · Ciudad de Buenos Aires', 'COMARB' => 'Convenio Multilateral'];
    private static ?array $cat = null;

    /** Catálogo completo: los de base más los que agregó el estudio (quedan para todos los clientes). */
    public static function catalogo(): array
    {
        if (self::$cat !== null) return self::$cat;
        $c = self::BASE;
        try {
            foreach (Db::all('SELECT * FROM impuestos_extra WHERE activo=1 ORDER BY nombre') as $r) {
                $c['X' . $r['id']] = [$r['nombre'], $r['organismo'], $r['frecuencia'], (int)$r['desfase'], $r['tipo']];
            }
        } catch (\Throwable) { /* tabla todavía no creada */ }
        // Orden: por organismo y, dentro de cada uno, por tema
        $orgs = array_flip(array_keys(self::ORGANISMOS));
        $tema = array_flip(['IVA', 'GAN_PH', 'ANT_GAN', 'BP', 'ANT_BP', 'GAN_SOC', 'BP_ACC', 'MONOTRIBUTO', 'RECATEG', 'AUTONOMOS', 'F931', 'SICORE', 'SICORE_Q1',
            'EECC_PUB',
            'IIBB_ARBA', 'ARBA_ANUAL', 'ARBA_PERC', 'ARBA_RET', 'ARBA_RET_Q1', 'IIBB_CABA', 'IIBB_CM', 'CM05']);
        uksort($c, fn($a, $b) => [($orgs[$c[$a][1]] ?? 9), ($tema[$a] ?? 999), $c[$a][0]] <=> [($orgs[$c[$b][1]] ?? 9), ($tema[$b] ?? 999), $c[$b][0]]);
        return self::$cat = $c;
    }

    /** Agrega un impuesto al catálogo del estudio y devuelve su código. */
    public static function agregarImpuesto(string $nombre, string $organismo, string $frecuencia = 'mensual', string $tipo = 'ddjj', int $desfase = -1): string
    {
        $nombre = trim(preg_replace('/\s+/', ' ', $nombre));
        if (mb_strlen($nombre) < 2) throw new RuntimeException('Poné el nombre del impuesto.');
        if (!isset(self::ORGANISMOS[$organismo])) $organismo = 'ARCA';
        if (!in_array($frecuencia, ['mensual', 'anual', 'evento'], true)) $frecuencia = 'mensual';
        $tipo = $tipo === 'pago' ? 'pago' : 'ddjj';
        foreach (self::catalogo() as $k => $d) {
            if (mb_strtolower($d[0]) === mb_strtolower($nombre) && $d[1] === $organismo) return $k;   // ya existe
        }
        Db::exec('INSERT INTO impuestos_extra (nombre, organismo, frecuencia, desfase, tipo) VALUES (?,?,?,?,?)',
            [mb_substr($nombre, 0, 120), $organismo, $frecuencia, $frecuencia === 'mensual' ? max(-1, min(0, $desfase)) : 0, $tipo]);
        self::$cat = null;
        return 'X' . Db::pdo()->lastInsertId();
    }

    /**
     * Procesa los "¿falta alguno?" de un formulario: crea los impuestos nuevos y devuelve sus códigos.
     * @param array $nuevos organismo => ['nombre' => ..., 'frecuencia' => ..., 'tipo' => ...]
     */
    public static function nuevosDesdeForm(array $nuevos): array
    {
        $out = [];
        foreach ($nuevos as $org => $n) {
            if (trim((string)($n['nombre'] ?? '')) === '') continue;
            $out[] = self::agregarImpuesto((string)$n['nombre'], (string)$org, (string)($n['frecuencia'] ?? 'mensual'), (string)($n['tipo'] ?? 'ddjj'), ($n['vence'] ?? 'siguiente') === 'mismo' ? 0 : -1);
        }
        return $out;
    }

    public static function nombre(string $cod): string { return Sueldos::es($cod) ? Sueldos::nombre($cod) : (self::catalogo()[$cod][0] ?? $cod); }
    /** Organismo para mostrar (las tareas de sueldos son del estudio). */
    public static function organismo(string $cod): string { return Sueldos::es($cod) ? 'Estudio' : (self::catalogo()[$cod][1] ?? ''); }
    public static function corto(string $cod): string
    {
        if (Sueldos::es($cod)) return Sueldos::corto($cod);
        return ['F931' => 'EMPLEADOR-APORTES SEG. SOCIAL', 'SICORE' => 'SICORE', 'IIBB_ARBA' => 'IIBB ARBA', 'IIBB_CM' => 'IIBB CM', 'IIBB_CABA' => 'IIBB CABA',
                'GAN_PH' => 'Ganancias', 'GAN_SOC' => 'Ganancias soc.', 'BP' => 'Bienes Pers.', 'BP_ACC' => 'BP acciones',
                'RECATEG' => 'Recategorización', 'SICORE_Q1' => 'SICORE 1ª quinc.', 'ARBA_ANUAL' => 'IIBB ARBA anual', 'ARBA_PERC' => 'Percepciones ARBA', 'ARBA_RET' => 'Retenciones ARBA', 'ARBA_RET_Q1' => 'Ret. ARBA 1ª quinc.', 'CM05' => 'CM05 anual', 'ANT_GAN' => 'Anticipo Ganancias', 'ANT_BP' => 'Anticipo BP', 'EECC_PUB' => 'EECC (PUB)'][$cod] ?? self::nombre($cod);
    }
    /** Todo lo que no es mensual (anual, anticipos, recategorización) se toma de las fechas cargadas en el calendario. */
    public static function esAnual(string $cod): bool { return (self::catalogo()[$cod][2] ?? 'mensual') !== 'mensual'; }
    public static function esEvento(string $cod): bool { return (self::catalogo()[$cod][2] ?? '') === 'evento'; }
    private const RE_PERIODO = '/^\d{4}(\d{2}|A\d{1,2}|S[12])?$/';
    public static function esPago(string $cod): bool { return (self::catalogo()[$cod][4] ?? '') === 'pago'; }

    /**
     * Carga inicial: vencimientos de IVA 2026 (períodos 12/2025 a 11/2026), por pares de terminación de CUIT
     * (0-1, 2-3, 4-5, 6-7, 8-9). Fuente: estudiodelamo.com/vencimientos-iva. Se carga una sola vez y no pisa fechas existentes.
     */
    private const SEMILLA_IVA_2026 = [
            '202512' => ['2026-01-19', '2026-01-20', '2026-01-21', '2026-01-22', '2026-01-23'],
            '202601' => ['2026-02-18', '2026-02-19', '2026-02-20', '2026-02-23', '2026-02-24'],
            '202602' => ['2026-03-18', '2026-03-19', '2026-03-20', '2026-03-23', '2026-03-25'],
            '202603' => ['2026-04-20', '2026-04-21', '2026-04-22', '2026-04-23', '2026-04-24'],
            '202604' => ['2026-05-18', '2026-05-19', '2026-05-20', '2026-05-21', '2026-05-22'],
            '202605' => ['2026-06-18', '2026-06-19', '2026-06-22', '2026-06-23', '2026-06-24'],
            '202606' => ['2026-07-20', '2026-07-21', '2026-07-22', '2026-07-23', '2026-07-24'],
            '202607' => ['2026-08-18', '2026-08-19', '2026-08-20', '2026-08-21', '2026-08-24'],
            '202608' => ['2026-09-18', '2026-09-21', '2026-09-22', '2026-09-23', '2026-09-24'],
            '202609' => ['2026-10-19', '2026-10-20', '2026-10-21', '2026-10-22', '2026-10-23'],
            '202610' => ['2026-11-18', '2026-11-19', '2026-11-20', '2026-11-24', '2026-11-25'],
            '202611' => ['2026-12-18', '2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24'],
    ];

    /**
     * Carga inicial 2026 (fuente: estudiodelamo.com). Grupos de terminación de CUIT => fecha.
     * Ganancias PH: la página da pago 27/07 y presentación 27/08; se toma la primera fecha (pago).
     * BP acciones: se toma la presentación (la fecha más temprana).
     */
    private const G3 = [[0, 1, 2, 3], [4, 5, 6], [7, 8, 9]];
    private const SEMILLA_2026 = [
        'MONOTRIBUTO' => ['202601' => '2026-01-20', '202602' => '2026-02-20', '202603' => '2026-03-20', '202604' => '2026-04-20',
            '202605' => '2026-05-20', '202606' => '2026-06-22', '202607' => '2026-07-20', '202608' => '2026-08-20',
            '202609' => '2026-09-21', '202610' => '2026-10-20', '202611' => '2026-11-20', '202612' => '2026-12-21'],
        'RECATEG' => ['2026S1' => '2026-02-05', '2026S2' => '2026-08-05'],
        'AUTONOMOS' => ['202512' => ['2026-01-05', '2026-01-06', '2026-01-07'], '202601' => ['2026-02-05', '2026-02-06', '2026-02-09'],
            '202602' => ['2026-03-05', '2026-03-06', '2026-03-09'], '202603' => ['2026-04-06', '2026-04-07', '2026-04-08'],
            '202604' => ['2026-05-05', '2026-05-06', '2026-05-07'], '202605' => ['2026-06-05', '2026-06-08', '2026-06-09'],
            '202606' => ['2026-07-06', '2026-07-07', '2026-07-08'], '202607' => ['2026-08-05', '2026-08-06', '2026-08-07'],
            '202608' => ['2026-09-07', '2026-09-08', '2026-09-09'], '202609' => ['2026-10-05', '2026-10-06', '2026-10-07'],
            '202610' => ['2026-11-05', '2026-11-10', '2026-11-11'], '202611' => ['2026-12-09', '2026-12-10', '2026-12-12']],
        'GAN_PH' => ['2025' => '2026-07-27'],
        'BP' => ['2025' => '2026-07-27'],
        'BP_ACC' => ['2025' => ['2026-06-11', '2026-06-12', '2026-06-15']],
        // Anticipos: el período es el año siguiente (el anticipo 3 que vence en diciembre 2026 es «Anticipo 3° 2027»)
        'ANT_GAN' => ['2026A3' => ['2025-12-15', '2025-12-16', '2025-12-17'], '2026A4' => ['2026-02-13', '2026-02-16', '2026-02-17'],
            '2026A5' => ['2026-04-13', '2026-04-14', '2026-04-15'], '2027A1' => ['2026-09-14', '2026-09-15', '2026-09-16'],
            '2027A2' => ['2026-10-13', '2026-10-14', '2026-10-15'], '2027A3' => ['2026-12-14', '2026-12-15', '2026-12-16']],
        'ANT_BP' => ['2026A3' => ['2025-12-15', '2025-12-16', '2025-12-17'], '2026A4' => ['2026-02-13', '2026-02-16', '2026-02-17'],
            '2026A5' => ['2026-04-13', '2026-04-14', '2026-04-15'], '2027A1' => ['2026-08-13', '2026-08-14', '2026-08-17'],
            '2027A2' => ['2026-10-13', '2026-10-14', '2026-10-15'], '2027A3' => ['2026-12-14', '2026-12-15', '2026-12-16']],
    ];

    /**
     * Una sola vez: los anticipos cargados con el año en curso pasan al año siguiente
     * (calendario, presentaciones, importes, liquidador, VEP). Lo leído de AG-nro-VEP-aaaa.pdf ya trae el año correcto y no se toca.
     */
    private static function anticiposAnioSiguiente(): void
    {
        if (Db::one("SELECT 1 FROM ajustes WHERE clave='anticipos_anio_siguiente'")) return;
        // Anticipo 10 de una sociedad («2027A10») necesita 7 caracteres
        foreach (['vencimientos_calendario' => 'NOT NULL', 'presentaciones' => 'NOT NULL', 'obligacion_importes' => 'NOT NULL', 'obligacion_liquidador' => 'NOT NULL', 'obligacion_pagos' => 'NOT NULL', 'vep_pagos' => 'NULL'] as $t => $nul) {
            if (!Db::one("SHOW TABLES LIKE '$t'")) continue;
            $col = Db::one("SHOW COLUMNS FROM $t LIKE 'periodo'");
            if ($col && preg_match('/\((\d+)\)/', (string)$col['Type'], $m) && (int)$m[1] < 8) Db::exec("ALTER TABLE $t MODIFY periodo VARCHAR(8) $nul");
        }
        // Instalación nueva: la semilla ya viene con el año siguiente
        if (Db::one("SELECT 1 FROM ajustes WHERE clave='semilla_2026'")) {
            $nuevo = "CONCAT(CAST(LEFT(periodo, 4) AS UNSIGNED) + 1, SUBSTRING(periodo, 5))";
            $re = "periodo REGEXP '^[0-9]{4}A[0-9]{1,2}$' AND codigo IN ('ANT_GAN', 'ANT_BP')";
            $excl = [];
            if (Db::one("SHOW TABLES LIKE 'obligacion_pagos'"))
                foreach (Db::all("SELECT cliente_id, codigo, periodo FROM obligacion_pagos WHERE origen LIKE 'VEP AG%'") as $x) $excl[] = [(int)$x['cliente_id'], $x['codigo'], $x['periodo']];
            $sinAg = function (string $tabla) use ($excl): string {
                if (!$excl || $tabla === 'vencimientos_calendario') return '';
                return ' AND NOT (' . implode(' OR ', array_map(fn($e) => '(cliente_id=' . $e[0] . " AND codigo='" . $e[1] . "' AND periodo='" . $e[2] . "')", $excl)) . ')';
            };
            foreach (['vencimientos_calendario', 'presentaciones', 'obligacion_importes', 'obligacion_liquidador', 'obligacion_pagos', 'vep_pagos'] as $t) {
                if (!Db::one("SHOW TABLES LIKE '$t'")) continue;
                $extra = $t === 'obligacion_pagos' ? " AND COALESCE(origen,'') NOT LIKE 'VEP AG%'" : $sinAg($t);
                // de mayor a menor, para no pisar claves al correr el año
                Db::exec("UPDATE IGNORE $t SET periodo=$nuevo WHERE $re$extra ORDER BY periodo DESC");
            }
        }
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('anticipos_anio_siguiente', ?)", [date('Y-m-d H:i')]);
    }

    private static function sembrar2026(): void
    {
        if (Db::one("SELECT 1 FROM ajustes WHERE clave='semilla_2026'")) return;
        foreach (self::SEMILLA_2026 as $cod => $pers) {
            foreach ($pers as $per => $f) {
                $grupos = is_array($f) ? array_combine(array_keys($f), array_map(fn($i) => self::G3[$i], array_keys($f))) : [0 => range(0, 9)];
                foreach ($grupos as $i => $ts) {
                    foreach ($ts as $t) {
                        Db::exec('INSERT IGNORE INTO vencimientos_calendario (codigo, periodo, terminacion, fecha) VALUES (?,?,?,?)', [$cod, (string)$per, $t, is_array($f) ? $f[$i] : $f]);
                    }
                }
            }
        }
        // Los monotributistas suman la recategorización
        Db::exec("INSERT IGNORE INTO cliente_impuestos (cliente_id, codigo, origen, creado) SELECT cliente_id, 'RECATEG', origen, creado FROM cliente_impuestos WHERE codigo='MONOTRIBUTO'");
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('semilla_2026', ?)", [date('Y-m-d H:i')]);
    }

    /** Segunda carga 2026 (estudiodelamo.com): F.931, SICORE y Convenio Multilateral. F.931 octubre: fechas estimadas en la fuente. */
    private const G_CM = [[0, 1, 2], [3, 4, 5], [6, 7], [8, 9]];
    private const SEMILLA_2026_B = [
        'F931' => ['202512' => ['2026-01-09', '2026-01-12', '2026-01-13'], '202601' => ['2026-02-09', '2026-02-10', '2026-02-11'],
            '202602' => ['2026-03-09', '2026-03-10', '2026-03-11'], '202603' => ['2026-04-09', '2026-04-10', '2026-04-13'],
            '202604' => ['2026-05-11', '2026-05-12', '2026-05-13'], '202605' => ['2026-06-09', '2026-06-10', '2026-06-11'],
            '202606' => ['2026-07-13', '2026-07-14', '2026-07-15'], '202607' => ['2026-08-10', '2026-08-11', '2026-08-12'],
            '202608' => ['2026-09-09', '2026-09-10', '2026-09-11'], '202609' => ['2026-10-09', '2026-10-13', '2026-10-14'],
            '202610' => ['2026-11-11', '2026-11-11', '2026-11-12'], '202611' => ['2026-12-09', '2026-12-10', '2026-12-11']],
        'SICORE' => ['202511' => ['2025-12-09', '2025-12-10', '2025-12-11'], '202512' => ['2026-01-09', '2026-01-12', '2026-01-13'],
            '202601' => ['2026-02-09', '2026-02-10', '2026-02-11'], '202602' => ['2026-03-09', '2026-03-10', '2026-03-11'],
            '202603' => ['2026-04-09', '2026-04-10', '2026-04-13'], '202604' => ['2026-05-11', '2026-05-12', '2026-05-13'],
            '202605' => ['2026-06-09', '2026-06-10', '2026-06-11'], '202606' => ['2026-07-13', '2026-07-14', '2026-07-15'],
            '202607' => ['2026-08-10', '2026-08-11', '2026-08-12'], '202608' => ['2026-09-09', '2026-09-10', '2026-09-11'],
            '202609' => ['2026-10-09', '2026-10-13', '2026-10-14'], '202610' => ['2026-11-11', '2026-11-12', '2026-11-13'],
            '202611' => ['2026-12-09', '2026-12-10', '2026-12-11']],
        'SICORE_Q1' => ['202512' => ['2025-12-22', '2025-12-23', '2025-12-24'], '202601' => ['2026-01-21', '2026-01-22', '2026-01-23'],
            '202602' => ['2026-02-20', '2026-02-23', '2026-02-24'], '202603' => ['2026-03-23', '2026-03-25', '2026-03-26'],
            '202604' => ['2026-04-21', '2026-04-22', '2026-04-23'], '202605' => ['2026-05-21', '2026-05-22', '2026-05-26'],
            '202606' => ['2026-06-22', '2026-06-23', '2026-06-24'], '202607' => ['2026-07-21', '2026-07-22', '2026-07-23'],
            '202608' => ['2026-08-21', '2026-08-24', '2026-08-25'], '202609' => ['2026-09-21', '2026-09-22', '2026-09-23'],
            '202610' => ['2026-10-21', '2026-10-22', '2026-10-23'], '202611' => ['2026-11-24', '2026-11-25', '2026-11-26'],
            '202612' => ['2026-12-21', '2026-12-22', '2026-12-23']],
        'IIBB_CM' => ['202512' => ['2026-01-15', '2026-01-16', '2026-01-19', '2026-01-20'], '202601' => ['2026-02-13', '2026-02-18', '2026-02-19', '2026-02-20'],
            '202602' => ['2026-03-13', '2026-03-16', '2026-03-17', '2026-03-18'], '202603' => ['2026-04-15', '2026-04-16', '2026-04-17', '2026-04-20'],
            '202604' => ['2026-05-15', '2026-05-18', '2026-05-19', '2026-05-20'], '202605' => ['2026-06-16', '2026-06-17', '2026-06-18', '2026-06-19'],
            '202606' => ['2026-07-15', '2026-07-16', '2026-07-17', '2026-07-20'], '202607' => ['2026-08-14', '2026-08-18', '2026-08-19', '2026-08-20'],
            '202608' => ['2026-09-15', '2026-09-16', '2026-09-17', '2026-09-18'], '202609' => ['2026-10-15', '2026-10-16', '2026-10-19', '2026-10-20'],
            '202610' => ['2026-11-13', '2026-11-16', '2026-11-17', '2026-11-18'], '202611' => ['2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18'],
            '202612' => ['2027-01-15', '2027-01-18', '2027-01-19', '2027-01-20']],
        'CM05' => ['2025' => '2026-06-30'],
    ];

    private static function sembrar2026b(): void
    {
        if (Db::one("SELECT 1 FROM ajustes WHERE clave='semilla_2026_b'")) return;
        foreach (self::SEMILLA_2026_B as $cod => $pers) {
            $G = $cod === 'IIBB_CM' ? self::G_CM : self::G3;
            foreach ($pers as $per => $f) {
                $grupos = is_array($f) ? $G : [range(0, 9)];
                foreach ($grupos as $i => $ts) foreach ($ts as $t) {
                    Db::exec('INSERT IGNORE INTO vencimientos_calendario (codigo, periodo, terminacion, fecha) VALUES (?,?,?,?)', [$cod, (string)$per, $t, is_array($f) ? $f[$i] : $f]);
                }
            }
        }
        Db::exec("INSERT IGNORE INTO cliente_impuestos (cliente_id, codigo, origen, creado) SELECT cliente_id, 'CM05', origen, creado FROM cliente_impuestos WHERE codigo='IIBB_CM'");
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('semilla_2026_b', ?)", [date('Y-m-d H:i')]);
    }

    /** IIBB ARBA contribuyentes locales 2026 (fuente: web.arba.gov.ar): anticipo N = período 2026-N, pares de terminación. */
    private const G5 = [[0, 1], [2, 3], [4, 5], [6, 7], [8, 9]];
    private const SEMILLA_ARBA_2026 = [
        'IIBB_ARBA' => [
            '202601' => ['2026-02-23', '2026-02-24', '2026-02-25', '2026-02-26', '2026-02-27'],
            '202602' => ['2026-03-25', '2026-03-26', '2026-03-27', '2026-03-30', '2026-03-31'],
            '202603' => ['2026-04-20', '2026-04-21', '2026-04-22', '2026-04-23', '2026-04-24'],
            '202604' => ['2026-05-18', '2026-05-19', '2026-05-20', '2026-05-21', '2026-05-22'],
            '202605' => ['2026-06-22', '2026-06-23', '2026-06-24', '2026-06-25', '2026-06-26'],
            '202606' => ['2026-07-20', '2026-07-21', '2026-07-22', '2026-07-23', '2026-07-24'],
            '202607' => ['2026-08-24', '2026-08-25', '2026-08-26', '2026-08-27', '2026-08-28'],
            '202608' => ['2026-09-21', '2026-09-22', '2026-09-23', '2026-09-24', '2026-09-25'],
            '202609' => ['2026-10-19', '2026-10-20', '2026-10-21', '2026-10-22', '2026-10-23'],
            '202610' => ['2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27', '2026-11-30'],
            '202611' => ['2026-12-21', '2026-12-22', '2026-12-23', '2026-12-28', '2026-12-29'],
            '202612' => ['2027-01-18', '2027-01-19', '2027-01-20', '2027-01-21', '2027-01-22'],
        ],
        'ARBA_ANUAL' => ['2025' => ['2026-04-20', '2026-04-21', '2026-04-22', '2026-04-23', '2026-04-24']],
    ];

    private static function sembrarArba2026(): void
    {
        if (Db::one("SELECT 1 FROM ajustes WHERE clave='semilla_arba_2026'")) return;
        foreach (self::SEMILLA_ARBA_2026 as $cod => $pers) {
            foreach ($pers as $per => $fs) foreach (self::G5 as $i => $ts) foreach ($ts as $t) {
                Db::exec('INSERT IGNORE INTO vencimientos_calendario (codigo, periodo, terminacion, fecha) VALUES (?,?,?,?)', [$cod, (string)$per, $t, $fs[$i]]);
            }
        }
        Db::exec("INSERT IGNORE INTO cliente_impuestos (cliente_id, codigo, origen, creado) SELECT cliente_id, 'ARBA_ANUAL', origen, creado FROM cliente_impuestos WHERE codigo='IIBB_ARBA'");
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('semilla_arba_2026', ?)", [date('Y-m-d H:i')]);
    }

    /** Agentes de recaudación ARBA 2026 (fuente: web.arba.gov.ar): misma fecha para todas las terminaciones. */
    private const SEMILLA_ARBA_AGENTES = [
        'ARBA_PERC'   => ['202601' => '2026-02-10', '202602' => '2026-03-10', '202603' => '2026-04-10', '202604' => '2026-05-11', '202605' => '2026-06-10', '202606' => '2026-07-13', '202607' => '2026-08-10', '202608' => '2026-09-10', '202609' => '2026-10-13', '202610' => '2026-11-12', '202611' => '2026-12-10', '202612' => '2027-01-11'],
        'ARBA_RET'    => ['202601' => '2026-02-10', '202602' => '2026-03-10', '202603' => '2026-04-10', '202604' => '2026-05-11', '202605' => '2026-06-10', '202606' => '2026-07-13', '202607' => '2026-08-10', '202608' => '2026-09-10', '202609' => '2026-10-13', '202610' => '2026-11-12', '202611' => '2026-12-10', '202612' => '2027-01-11'],
        'ARBA_RET_Q1' => ['202602' => '2026-02-24', '202603' => '2026-03-25', '202604' => '2026-04-24', '202605' => '2026-05-26', '202606' => '2026-06-24', '202607' => '2026-07-24', '202608' => '2026-08-24', '202609' => '2026-09-24', '202610' => '2026-10-26', '202611' => '2026-11-24', '202612' => '2026-12-28', '202701' => '2027-01-25'],
    ];

    private static function sembrarArbaAgentes(): void
    {
        if (Db::one("SELECT 1 FROM ajustes WHERE clave='semilla_arba_agentes_2026'")) return;
        foreach (self::SEMILLA_ARBA_AGENTES as $cod => $pers) foreach ($pers as $per => $f) for ($t = 0; $t <= 9; $t++) {
            Db::exec('INSERT IGNORE INTO vencimientos_calendario (codigo, periodo, terminacion, fecha) VALUES (?,?,?,?)', [$cod, (string)$per, $t, $f]);
        }
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('semilla_arba_agentes_2026', ?)", [date('Y-m-d H:i')]);
    }

    /**
     * Calendario 2027 (fuente: estudiodelamo.com, páginas de vencimientos 2027). Cantidad de fechas por período = grupos de terminación:
     * 5 → pares (0-1…8-9), 4 → Convenio (0-1-2, 3-4-5, 6-7, 8-9), 3 → (0-1-2-3, 4-5-6, 7-8-9), 1 → todas.
     * Ganancias PH / BP / BP acciones: fecha de presentación (la más temprana). Anticipos: período = año siguiente.
     * Ganancias sociedades: período = mes de cierre del ejercicio (se muestra según la fecha de balance del cliente).
     */
    private const SEMILLA_2027 = [
        'IVA' => ['202612' => ['2027-01-18', '2027-01-19', '2027-01-20', '2027-01-21', '2027-01-22'], '202701' => ['2027-02-18', '2027-02-19', '2027-02-22', '2027-02-23', '2027-02-24'], '202702' => ['2027-03-18', '2027-03-19', '2027-03-22', '2027-03-23', '2027-03-29'], '202703' => ['2027-04-19', '2027-04-20', '2027-04-21', '2027-04-22', '2027-04-23'], '202704' => ['2027-05-18', '2027-05-19', '2027-05-20', '2027-05-21', '2027-05-24'], '202705' => ['2027-06-18', '2027-06-22', '2027-06-23', '2027-06-24', '2027-06-25'], '202706' => ['2027-07-19', '2027-07-20', '2027-07-21', '2027-07-22', '2027-07-23'], '202707' => ['2027-08-18', '2027-08-19', '2027-08-20', '2027-08-23', '2027-08-24'], '202708' => ['2027-09-20', '2027-09-21', '2027-09-22', '2027-09-23', '2027-09-24'], '202709' => ['2027-10-18', '2027-10-19', '2027-10-20', '2027-10-21', '2027-10-22'], '202710' => ['2027-11-18', '2027-11-19', '2027-11-22', '2027-11-23', '2027-11-24'], '202711' => ['2027-12-20', '2027-12-21', '2027-12-22', '2027-12-23', '2027-12-24']],
        'MONOTRIBUTO' => ['202701' => '2027-01-20', '202702' => '2027-02-22', '202703' => '2027-03-22', '202704' => '2027-04-20', '202705' => '2027-05-20', '202706' => '2027-06-22', '202707' => '2027-07-22', '202708' => '2027-08-20', '202709' => '2027-09-20', '202710' => '2027-10-20', '202711' => '2027-11-22', '202712' => '2027-12-20'],
        'RECATEG' => ['2027S1' => '2027-02-05', '2027S2' => '2027-08-05'],
        'AUTONOMOS' => ['202612' => ['2027-01-05', '2027-01-06', '2027-01-07'], '202701' => ['2027-02-05', '2027-02-10', '2027-02-11'], '202702' => ['2027-03-05', '2027-03-08', '2027-03-09'], '202703' => ['2027-04-05', '2027-04-06', '2027-04-07'], '202704' => ['2027-05-05', '2027-05-06', '2027-05-07'], '202705' => ['2027-06-07', '2027-06-08', '2027-06-09'], '202706' => ['2027-07-05', '2027-07-06', '2027-07-07'], '202707' => ['2027-08-05', '2027-08-06', '2027-08-09'], '202708' => ['2027-09-06', '2027-09-07', '2027-09-08'], '202709' => ['2027-10-05', '2027-10-06', '2027-10-07'], '202710' => ['2027-11-05', '2027-11-08', '2027-11-09'], '202711' => ['2027-12-06', '2027-12-07', '2027-12-09']],
        'F931' => ['202612' => ['2027-01-11', '2027-01-12', '2027-01-13'], '202701' => ['2027-02-10', '2027-02-11', '2027-02-12'], '202702' => ['2027-03-09', '2027-03-10', '2027-03-11'], '202703' => ['2027-04-09', '2027-04-12', '2027-04-13'], '202704' => ['2027-05-10', '2027-05-11', '2027-05-12'], '202705' => ['2027-06-09', '2027-06-10', '2027-06-11'], '202706' => ['2027-07-12', '2027-07-13', '2027-07-14'], '202707' => ['2027-08-09', '2027-08-10', '2027-08-11'], '202708' => ['2027-09-09', '2027-09-10', '2027-09-13'], '202709' => ['2027-10-12', '2027-10-13', '2027-10-14'], '202710' => ['2027-11-09', '2027-11-10', '2027-11-11'], '202711' => ['2027-12-09', '2027-12-10', '2027-12-13']],
        'SICORE' => ['202612' => ['2027-01-11', '2027-01-12', '2027-01-13'], '202701' => ['2027-02-10', '2027-02-11', '2027-02-12'], '202702' => ['2027-03-09', '2027-03-10', '2027-03-11'], '202703' => ['2027-04-09', '2027-04-12', '2027-04-13'], '202704' => ['2027-05-10', '2027-05-11', '2027-05-12'], '202705' => ['2027-06-09', '2027-06-10', '2027-06-11'], '202706' => ['2027-07-12', '2027-07-13', '2027-07-14'], '202707' => ['2027-08-09', '2027-08-10', '2027-08-11'], '202708' => ['2027-09-09', '2027-09-10', '2027-09-13'], '202709' => ['2027-10-12', '2027-10-13', '2027-10-14'], '202710' => ['2027-11-09', '2027-11-10', '2027-11-11'], '202711' => ['2027-12-09', '2027-12-10', '2027-12-13']],
        'SICORE_Q1' => ['202701' => ['2027-01-21', '2027-01-22', '2027-01-25'], '202702' => ['2027-02-22', '2027-02-23', '2027-02-24'], '202703' => ['2027-03-22', '2027-03-23', '2027-03-29'], '202704' => ['2027-04-21', '2027-04-22', '2027-04-23'], '202705' => ['2027-05-21', '2027-05-24', '2027-05-26'], '202706' => ['2027-06-22', '2027-06-23', '2027-06-24'], '202707' => ['2027-07-21', '2027-07-22', '2027-07-23'], '202708' => ['2027-08-23', '2027-08-24', '2027-08-25'], '202709' => ['2027-09-21', '2027-09-22', '2027-09-23'], '202710' => ['2027-10-21', '2027-10-22', '2027-10-25'], '202711' => ['2027-11-22', '2027-11-23', '2027-11-24'], '202712' => ['2027-12-20', '2027-12-21', '2027-12-22']],
        'IIBB_CM' => ['202612' => ['2027-01-15', '2027-01-18', '2027-01-19', '2027-01-20'], '202701' => ['2027-02-15', '2027-02-16', '2027-02-17', '2027-02-18'], '202702' => ['2027-03-15', '2027-03-16', '2027-03-17', '2027-03-18'], '202703' => ['2027-04-15', '2027-04-16', '2027-04-19', '2027-04-20'], '202704' => ['2027-05-14', '2027-05-17', '2027-05-18', '2027-05-19'], '202705' => ['2027-06-15', '2027-06-16', '2027-06-17', '2027-06-18'], '202706' => ['2027-07-15', '2027-07-16', '2027-07-19', '2027-07-20'], '202707' => ['2027-08-17', '2027-08-18', '2027-08-19', '2027-08-20'], '202708' => ['2027-09-15', '2027-09-16', '2027-09-17', '2027-09-20'], '202709' => ['2027-10-15', '2027-10-18', '2027-10-19', '2027-10-20'], '202710' => ['2027-11-16', '2027-11-17', '2027-11-18', '2027-11-19'], '202711' => ['2027-12-15', '2027-12-16', '2027-12-17', '2027-12-20'], '202712' => ['2028-01-18', '2028-01-19', '2028-01-20', '2028-01-21']],
        'CM05' => ['2026' => '2027-06-30'],
        'GAN_PH' => ['2026' => ['2027-06-11', '2027-06-14', '2027-06-15']],
        'BP' => ['2026' => ['2027-06-11', '2027-06-14', '2027-06-15']],
        'BP_ACC' => ['2026' => ['2027-06-11', '2027-06-14', '2027-06-15']],
        'ANT_GAN' => ['2027A4' => ['2027-02-15', '2027-02-16', '2027-02-17'], '2027A5' => ['2027-04-13', '2027-04-14', '2027-04-15'], '2028A1' => ['2027-08-13', '2027-08-17', '2027-08-18'], '2028A2' => ['2027-10-13', '2027-10-14', '2027-10-15'], '2028A3' => ['2027-12-13', '2027-12-14', '2027-12-15']],
        'ANT_BP' => ['2027A4' => ['2027-02-15', '2027-02-16', '2027-02-17'], '2027A5' => ['2027-04-13', '2027-04-14', '2027-04-15'], '2028A1' => ['2027-08-13', '2027-08-17', '2027-08-18'], '2028A2' => ['2027-10-13', '2027-10-14', '2027-10-15'], '2028A3' => ['2027-12-13', '2027-12-14', '2027-12-15']],
        'GAN_SOC' => ['202608' => ['2027-01-13', '2027-01-14', '2027-01-15'], '202609' => ['2027-02-15', '2027-02-16', '2027-02-17'], '202610' => ['2027-03-15', '2027-03-16', '2027-03-17'], '202611' => ['2027-04-13', '2027-04-14', '2027-04-15'], '202612' => ['2027-05-13', '2027-05-14', '2027-05-17'], '202701' => ['2027-06-14', '2027-06-15', '2027-06-16'], '202702' => ['2027-07-13', '2027-07-14', '2027-07-15'], '202703' => ['2027-08-13', '2027-08-17', '2027-08-18'], '202704' => ['2027-09-13', '2027-09-14', '2027-09-15'], '202705' => ['2027-10-13', '2027-10-14', '2027-10-15'], '202706' => ['2027-11-15', '2027-11-16', '2027-11-17'], '202707' => ['2027-12-13', '2027-12-14', '2027-12-15']],
    ];

    private static function sembrar2027(): void
    {
        if (Db::one("SELECT 1 FROM ajustes WHERE clave='semilla_2027'")) return;
        foreach (self::SEMILLA_2027 as $cod => $pers) {
            foreach ($pers as $per => $f) {
                $fs = (array)$f;
                $G = match (count($fs)) { 5 => self::G5, 4 => self::G_CM, 3 => self::G3, default => [range(0, 9)] };
                foreach ($G as $i => $ts) foreach ($ts as $t) {
                    Db::exec('INSERT IGNORE INTO vencimientos_calendario (codigo, periodo, terminacion, fecha) VALUES (?,?,?,?)', [$cod, (string)$per, $t, $fs[$i] ?? $fs[0]]);
                }
            }
        }
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('semilla_2027', ?)", [date('Y-m-d H:i')]);
    }

    private static function sembrar(): void
    {
        self::anticiposAnioSiguiente();
        self::sembrarArbaAgentes();
        self::sembrarArba2026();
        self::sembrar2026();
        self::sembrar2026b();
        self::sembrar2027();
        if (Db::one("SELECT 1 FROM ajustes WHERE clave='semilla_iva_2026'")) return;
        foreach (self::SEMILLA_IVA_2026 as $per => $fechas) {
            foreach ($fechas as $g => $f) {
                foreach ([$g * 2, $g * 2 + 1] as $t) {
                    Db::exec('INSERT IGNORE INTO vencimientos_calendario (codigo, periodo, terminacion, fecha) VALUES (?,?,?,?)', ['IVA', (string)$per, $t, $f]);
                }
            }
        }
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('semilla_iva_2026', ?)", [date('Y-m-d H:i')]);
    }

    public static function asegurarTablas(): void
    {
        // Quién del estudio liquidó cada obligación (se puede asignar antes o después de presentarla)
        Db::exec("CREATE TABLE IF NOT EXISTS obligacion_liquidador (
            cliente_id INT NOT NULL,
            codigo VARCHAR(20) NOT NULL,
            periodo VARCHAR(8) NOT NULL,
            usuario_id INT NOT NULL,
            asignado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, codigo, periodo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Padron::asegurarColumnas();
        if (!Db::one("SHOW COLUMNS FROM clientes LIKE 'fecha_balance'")) {
            Db::exec('ALTER TABLE clientes ADD COLUMN fecha_balance DATE NULL');
            $sumarEecc = true;   // las SRL, SAS y SA que ya están cargadas pasan a tener EECC (PUB)
        }
        GoogleAuth::asegurarTablas(); // tabla ajustes
        $nueva = !Db::one("SHOW TABLES LIKE 'cliente_impuestos'");
        Db::exec("CREATE TABLE IF NOT EXISTS cliente_impuestos (
            cliente_id INT NOT NULL,
            codigo VARCHAR(20) NOT NULL,
            origen ENUM('arca','manual') NOT NULL DEFAULT 'manual',
            creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, codigo),
            FOREIGN KEY (cliente_id) REFERENCES clientes(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS vencimientos_calendario (
            codigo VARCHAR(20) NOT NULL,
            periodo VARCHAR(8) NOT NULL,
            terminacion TINYINT NOT NULL,
            fecha DATE NOT NULL,
            PRIMARY KEY (codigo, periodo, terminacion),
            KEY ix_fecha (fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS presentaciones (
            cliente_id INT NOT NULL,
            codigo VARCHAR(20) NOT NULL,
            periodo VARCHAR(8) NOT NULL,
            fecha DATE NULL,
            nro_transaccion VARCHAR(40) NULL,
            origen VARCHAR(30) NOT NULL DEFAULT 'manual',
            nota VARCHAR(300) NULL,
            usuario_id INT NULL,
            registrado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, codigo, periodo),
            FOREIGN KEY (cliente_id) REFERENCES clientes(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        Db::exec("CREATE TABLE IF NOT EXISTS impuestos_extra (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(120) NOT NULL,
            organismo VARCHAR(10) NOT NULL DEFAULT 'ARCA',
            frecuencia ENUM('mensual','anual','evento') NOT NULL DEFAULT 'mensual',
            desfase TINYINT NOT NULL DEFAULT -1,
            tipo ENUM('ddjj','pago') NOT NULL DEFAULT 'ddjj',
            activo TINYINT(1) NOT NULL DEFAULT 1,
            creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS obligacion_importes (
            cliente_id INT NOT NULL,
            codigo VARCHAR(20) NOT NULL,
            periodo VARCHAR(8) NOT NULL,
            importe DECIMAL(16,2) NOT NULL,
            usuario_id INT NULL,
            registrado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, codigo, periodo),
            FOREIGN KEY (cliente_id) REFERENCES clientes(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if (!Db::one("SHOW COLUMNS FROM cliente_impuestos LIKE 'forma_pago'")) {
            Db::exec("ALTER TABLE cliente_impuestos ADD COLUMN forma_pago ENUM('vep','debito') NULL");
        }
        self::sembrar();
        if (!empty($sumarEecc)) {
            foreach (Db::all('SELECT id, razon_social FROM clientes') as $c) {
                if (self::esSociedadComercial($c['razon_social'])) Db::exec("INSERT IGNORE INTO cliente_impuestos (cliente_id, codigo, origen) VALUES (?, 'EECC_PUB', 'manual')", [$c['id']]);
            }
        }

        if ($nueva) {
            // Primera vez: impuestos desde el padrón ya guardado, y DDJJ de IVA ya importadas
            foreach (Db::all('SELECT id, impuestos, condicion_iva FROM clientes') as $c) {
                $imp = json_decode((string)$c['impuestos'], true) ?: [];
                foreach (self::desdePadron($imp, $c['condicion_iva']) as $cod) {
                    Db::exec("INSERT IGNORE INTO cliente_impuestos (cliente_id, codigo, origen) VALUES (?,?,'arca')", [$c['id'], $cod]);
                }
            }
            if (Db::one("SHOW TABLES LIKE 'portal_iva_periodos'")) {
                Db::exec("INSERT IGNORE INTO presentaciones (cliente_id, codigo, periodo, fecha, nro_transaccion, origen)
                          SELECT cliente_id, 'IVA', periodo, fecha_presentacion, nro_transaccion, 'Portal IVA' FROM portal_iva_periodos");
            }
        }
    }

    /**
     * Impuestos del catálogo que surgen del padrón de ARCA.
     * @param string[] $impuestos descripciones de ARCA ("IVA", "GANANCIAS PERSONAS FISICAS", ...)
     */
    public static function desdePadron(array $impuestos, ?string $condicionIva = null, ?string $razon = null): array
    {
        $out = [];
        foreach ($impuestos as $i) {
            $u = mb_strtoupper($i);
            if ($u === 'IVA' || (str_starts_with($u, 'IVA ') && !str_contains($u, 'EXENTO'))) $out[] = 'IVA';
            if (str_contains($u, 'MONOTRIBUTO')) $out[] = 'MONOTRIBUTO';
            if (str_contains($u, 'AUTONOMO') || str_contains($u, 'AUTÓNOMO')) $out[] = 'AUTONOMOS';
            if (str_contains($u, 'EMPLEADOR')) $out[] = 'F931';
            if (str_contains($u, 'SICORE') || str_contains($u, 'RETENCION')) $out[] = 'SICORE';
            if (str_contains($u, 'GANANCIAS') && (str_contains($u, 'SOCIEDAD') || str_contains($u, 'JURIDICA'))) $out[] = 'GAN_SOC';
            elseif (str_contains($u, 'GANANCIAS') && (str_contains($u, 'FISICA') || str_contains($u, 'HUMANA'))) $out[] = 'GAN_PH';
            if (str_contains($u, 'BIENES PERSONALES') || str_starts_with($u, 'BP')) {
                $out[] = str_contains($u, 'ACCIONES') || str_contains($u, 'PARTICIPACIONES') ? 'BP_ACC' : 'BP';
            }
        }
        if (str_starts_with((string)$condicionIva, 'Monotributo')) $out[] = 'MONOTRIBUTO';
        if (in_array('MONOTRIBUTO', $out, true)) $out[] = 'RECATEG';
        if (self::esSociedadComercial($razon)) $out[] = 'EECC_PUB';
        return array_values(array_intersect(array_keys(self::catalogo()), array_unique($out)));
    }

    /** Impuestos que se pagan con VEP o débito automático. */
    public const CON_FORMA_PAGO = ['MONOTRIBUTO', 'AUTONOMOS'];

    /** @return array<string,string> codigo => forma de pago ('vep' | 'debito') */
    public static function formasPago(int $clienteId): array
    {
        return array_column(Db::all('SELECT codigo, COALESCE(forma_pago, \'vep\') AS f FROM cliente_impuestos WHERE cliente_id=?', [$clienteId]), 'f', 'codigo');
    }

    public static function guardarFormas(int $clienteId, array $formas): void
    {
        foreach (self::CON_FORMA_PAGO as $cod) {
            if (!isset($formas[$cod])) continue;
            Db::exec('UPDATE cliente_impuestos SET forma_pago=? WHERE cliente_id=? AND codigo=?', [$formas[$cod] === 'debito' ? 'debito' : 'vep', $clienteId, $cod]);
        }
    }

    /** @return array<string,string> codigo => origen */
    public static function delCliente(int $clienteId): array
    {
        return array_column(Db::all('SELECT codigo, origen FROM cliente_impuestos WHERE cliente_id=?', [$clienteId]), 'origen', 'codigo');
    }

    /** Reemplaza la lista de impuestos del cliente. $arca: los que vinieron del padrón (para marcar el origen). */
    public static function guardarCliente(int $clienteId, array $codigos, array $arca = []): void
    {
        $codigos = array_values(array_intersect(array_keys(self::catalogo()), $codigos));
        Db::exec('DELETE FROM cliente_impuestos WHERE cliente_id=?' . ($codigos ? ' AND codigo NOT IN (' . implode(',', array_fill(0, count($codigos), '?')) . ')' : ''),
            array_merge([$clienteId], $codigos));
        foreach ($codigos as $cod) {
            Db::exec('INSERT IGNORE INTO cliente_impuestos (cliente_id, codigo, origen) VALUES (?,?,?)', [$clienteId, $cod, in_array($cod, $arca, true) ? 'arca' : 'manual']);
        }
    }

    // ---------- Calendario ----------

    /** Período que vence en un mes dado (obligaciones mensuales). */
    public static function periodoDeVencimiento(string $cod, int $anio, int $mes): string
    {
        $d = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $anio, $mes)))->modify((self::catalogo()[$cod][3] ?? 0) . ' month');
        return $d->format('Ym');
    }

    /** @return array<string, array<int,string>> periodo => [terminacion => fecha] de los vencimientos que caen en el año */
    /** Vencimiento de un impuesto/período para una CUIT según el calendario (null si no está cargado). */
    public static function vencimientoDe(string $cod, string $periodo, string $cuit): ?string
    {
        $r = Db::one('SELECT fecha FROM vencimientos_calendario WHERE codigo=? AND periodo=? AND terminacion=?', [$cod, $periodo, (int)substr($cuit, -1)]);
        return $r['fecha'] ?? null;
    }

    public static function calendario(string $cod, int $anio): array
    {
        $out = [];
        foreach (Db::all('SELECT periodo, terminacion, fecha FROM vencimientos_calendario WHERE codigo=? AND YEAR(fecha)=? ORDER BY fecha', [$cod, $anio]) as $r) {
            $out[$r['periodo']][(int)$r['terminacion']] = $r['fecha'];
        }
        return $out;
    }

    public static function guardarFecha(string $cod, string $periodo, int $term, ?string $fecha): void
    {
        if (!isset(self::catalogo()[$cod]) || $term < 0 || $term > 9 || !preg_match(self::RE_PERIODO, $periodo)) throw new RuntimeException('Dato de calendario inválido.');
        if ($fecha === null || $fecha === '') {
            Db::exec('DELETE FROM vencimientos_calendario WHERE codigo=? AND periodo=? AND terminacion=?', [$cod, $periodo, $term]);
            return;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) throw new RuntimeException("Fecha inválida: $fecha");
        Db::exec('REPLACE INTO vencimientos_calendario (codigo, periodo, terminacion, fecha) VALUES (?,?,?,?)', [$cod, $periodo, $term, $fecha]);
    }

    /**
     * Carga rápida: un día por terminación para los 12 meses del año (mensuales),
     * o una fecha por terminación en el mes indicado (anuales, período = año anterior).
     * Si el día no existe en el mes (31 en febrero) se usa el último día. Feriados: se ajustan a mano después.
     * @param array<int,int> $dias terminacion => día
     * @return int fechas cargadas
     */
    public static function cargaRapida(string $cod, int $anio, array $dias, int $mesAnual = 6): int
    {
        $n = 0;
        $meses = self::esAnual($cod) ? [$mesAnual] : range(1, 12);
        foreach ($meses as $m) {
            $per = self::esAnual($cod) ? (string)($anio - 1) : self::periodoDeVencimiento($cod, $anio, $m);
            $ult = (int)date('t', mktime(0, 0, 0, $m, 1, $anio));
            foreach ($dias as $t => $d) {
                $d = (int)$d;
                if ($d < 1) continue;
                $f = sprintf('%04d-%02d-%02d', $anio, $m, min($d, $ult));
                // si cae sábado o domingo, pasa al lunes
                $dow = (int)date('N', strtotime($f));
                if ($dow >= 6) $f = date('Y-m-d', strtotime($f . ' +' . (8 - $dow) . ' days'));
                self::guardarFecha($cod, $per, (int)$t, $f);
                $n++;
            }
        }
        return $n;
    }

    // ---------- Seguimiento ----------

    public static function marcar(int $clienteId, string $cod, string $periodo, ?string $fecha, ?string $nro, ?string $nota, ?int $usuarioId, string $origen = 'manual'): void
    {
        if (Sueldos::es($cod)) { Sueldos::marcar($clienteId, $cod, $periodo, $fecha, $usuarioId); return; }
        if (!isset(self::catalogo()[$cod]) || !preg_match(self::RE_PERIODO, $periodo)) throw new RuntimeException('Obligación inválida.');
        Db::exec('INSERT INTO presentaciones (cliente_id, codigo, periodo, fecha, nro_transaccion, origen, nota, usuario_id) VALUES (?,?,?,?,?,?,?,?)
                  ON DUPLICATE KEY UPDATE fecha=VALUES(fecha), nro_transaccion=VALUES(nro_transaccion), origen=VALUES(origen), nota=VALUES(nota),
                  usuario_id=VALUES(usuario_id), registrado=NOW()',
            [$clienteId, $cod, $periodo, $fecha ?: date('Y-m-d'), $nro ?: null, $origen, $nota ?: null, $usuarioId]);
    }

    /** Importe a pagar de una obligación (null borra el cargado a mano). */
    public static function guardarImporte(int $clienteId, string $cod, string $periodo, ?float $importe, ?int $usuarioId): void
    {
        if (!isset(self::catalogo()[$cod]) || !preg_match(self::RE_PERIODO, $periodo)) throw new RuntimeException('Obligación inválida.');
        if ($importe === null) { Db::exec('DELETE FROM obligacion_importes WHERE cliente_id=? AND codigo=? AND periodo=?', [$clienteId, $cod, $periodo]); return; }
        Db::exec('REPLACE INTO obligacion_importes (cliente_id, codigo, periodo, importe, usuario_id) VALUES (?,?,?,?,?)', [$clienteId, $cod, $periodo, $importe, $usuarioId]);
    }

    /** ¿Falta pagar? Lo que se paga (monotributo, VEP...) hasta que está cumplido; lo que se presenta (DDJJ) hasta que entra el VEP. */
    public static function pendientePago(array $f): bool
    {
        if (($f['verif'] ?? null) === 'pagado' || $f['importe'] === null || (float)$f['importe'] <= 0 || $f['estado'] === 'programado') return false;
        return true;   // presentada o con VEP emitido: sigue pendiente hasta que el SCT confirme el pago (lo paga el cliente)
    }

    /** Texto del estado del pago: verificado / impago / sin verificar. */
    public static function etiquetaVerif(array $f): ?string
    {
        if ($f['importe'] === null || (float)$f['importe'] <= 0) return null;
        if (($f['verif'] ?? null) === 'pagado' && ($f['verif_fuente'] ?? null) === 'vep') return 'Pagado el ' . date('d/m/Y', strtotime($f['verif_fecha'])) . ' (VEP ' . $f['verif_vep'] . ')';
        $org = ($f['verif_fuente'] ?? null) === 'arba' ? 'ARBA (aviso de deudas)' : 'SCT';
        if (($f['verif'] ?? null) === 'pagado') return 'Pago verificado en ' . $org . ' al ' . date('d/m/Y', strtotime($f['verif_fecha']));
        if (($f['verif'] ?? null) === 'impago') return 'Impago según ' . $org . ' al ' . date('d/m/Y', strtotime($f['verif_fecha']));
        if (in_array($f['codigo'] ?? '', ['IIBB_ARBA', 'ARBA_ANUAL'], true)) return $f['fecha'] && $f['fecha'] < date('Y-m-d') ? 'Pago sin verificar (falta aviso de deudas de ARBA posterior al vencimiento)' : null;
        return $f['fecha'] && $f['fecha'] < date('Y-m-d') ? 'Pago sin verificar (falta SCT posterior al vencimiento)' : null;
    }

    /** Asigna (o quita, con null) quién del estudio liquidó la obligación. */
    public static function asignarLiquidador(int $clienteId, string $cod, string $periodo, ?int $usuarioId): void
    {
        if (!$usuarioId) { Db::exec('DELETE FROM obligacion_liquidador WHERE cliente_id=? AND codigo=? AND periodo=?', [$clienteId, $cod, $periodo]); return; }
        Db::exec('REPLACE INTO obligacion_liquidador (cliente_id, codigo, periodo, usuario_id) VALUES (?,?,?,?)', [$clienteId, $cod, $periodo, $usuarioId]);
    }

    /** Si todavía nadie figura como liquidador, queda el usuario indicado. */
    public static function liquidadorPorDefecto(int $clienteId, string $cod, string $periodo, int $usuarioId): void
    {
        Db::exec('INSERT IGNORE INTO obligacion_liquidador (cliente_id, codigo, periodo, usuario_id) VALUES (?,?,?,?)', [$clienteId, $cod, $periodo, $usuarioId]);
    }

    /** Usuarios del estudio que pueden figurar como liquidadores. */
    public static function usuariosEstudio(): array
    {
        return Db::all("SELECT id, nombre FROM usuarios WHERE activo=1 AND rol IN ('admin','operador') ORDER BY nombre");
    }

    public static function desmarcar(int $clienteId, string $cod, string $periodo): void
    {
        Db::exec('DELETE FROM presentaciones WHERE cliente_id=? AND codigo=? AND periodo=?', [$clienteId, $cod, $periodo]);
    }

    public static function estado(?string $fecha, ?array $pres): string
    {
        if ($pres) return 'cumplida';
        if (!$fecha) return 'sin_fecha';
        $hoy = date('Y-m-d');
        if ($fecha < $hoy) return 'vencida';
        if ($fecha <= date('Y-m-d', strtotime('+2 days'))) return 'proxima';   // por vencer: hasta 2 días antes
        return 'pendiente';
    }

    public static function etiquetaPeriodo(string $p): string
    {
        if (preg_match('/^(\d{4})A(\d{1,2})$/', $p, $m)) return "Anticipo {$m[2]}° {$m[1]}";
        if (preg_match('/^(\d{4})S([12])$/', $p, $m)) return ($m[2] === '1' ? 'Febrero ' : 'Agosto ') . $m[1];
        return strlen($p) === 4 ? "Año $p" : substr($p, 4, 2) . '/' . substr($p, 0, 4);
    }

    /**
     * Obligaciones que vencen en un mes, para todos los clientes activos (o uno).
     * Las mensuales sin fecha en el calendario aparecen igual, como "sin fecha".
     * @return array<int, array> ordenadas por fecha
     */
    public static function delMes(int $anio, int $mes, ?int $clienteId = null): array
    {
        $ini = sprintf('%04d-%02d-01', $anio, $mes);
        $fin = date('Y-m-t', strtotime($ini));
        $w = $clienteId ? ' AND c.id=' . (int)$clienteId : '';
        static $colOk = false;
        if (!$colOk) { Padron::asegurarColumnas(); $colOk = true; }
        $ci = Db::all("SELECT c.id, c.cuit, c.razon_social, c.fecha_balance, c.inicio_actividades, ci.codigo, ci.creado, ci.forma_pago FROM cliente_impuestos ci JOIN clientes c ON c.id=ci.cliente_id WHERE c.activo=1$w");
        if (!$ci) return [];

        $cal = [];
        foreach (Db::all('SELECT codigo, periodo, terminacion, fecha FROM vencimientos_calendario WHERE fecha BETWEEN ? AND ? OR periodo IN (?,?,?)',
                     [$ini, $fin, self::p($anio, $mes, -1), self::p($anio, $mes, 0), self::p($anio, $mes, -1)]) as $r) {
            $cal[$r['codigo']][$r['periodo']][(int)$r['terminacion']] = $r['fecha'];
        }

        // Anticipos que no están en el calendario general (p. ej. los 10 de una sociedad): los define el VEP (su vencimiento o, si no trae, la fecha en que se generó)
        $vepEv = [];
        $evs = array_keys(array_filter(self::catalogo(), fn($x) => ($x[2] ?? '') === 'evento' && ($x[4] ?? '') === 'pago'));
        if ($evs) {
            try {
                foreach (Db::all('SELECT cliente_id, codigo, periodo, COALESCE(vencimiento, fecha) AS vencimiento FROM obligacion_pagos WHERE COALESCE(vencimiento, fecha) BETWEEN ? AND ? AND codigo IN (' . implode(',', array_fill(0, count($evs), '?')) . ')', array_merge([$ini, $fin], $evs)) as $x)
                    $vepEv[$x['cliente_id']][$x['codigo']][$x['periodo']] = $x['vencimiento'];
            } catch (\Throwable) {}
        }

        $filas = [];
        foreach ($ci as $r) {
            $cod = $r['codigo'];
            $term = (int)substr($r['cuit'], -1);
            if ($cod === 'EECC_PUB') {
                // Vence 6 meses después del cierre de ejercicio del cliente
                // Sin fecha de balance: aparece en el mes actual como "sin fecha" para que se cargue
                if (!$r['fecha_balance']) { if (sprintf('%04d-%02d', $anio, $mes) === date('Y-m')) $filas[] = $r + ['periodo' => (string)$anio, 'fecha' => null]; continue; }
                foreach ([$anio - 1, $anio] as $y) {
                    $cierre = self::cierreDelAnio($r['fecha_balance'], $y);
                    $f = self::vencimientoEecc($cierre);
                    if ($f >= $ini && $f <= $fin) $filas[] = $r + ['periodo' => substr(str_replace('-', '', $cierre), 0, 6), 'fecha' => $f];
                }
            } elseif (self::esAnual($cod)) {
                $ya = [];
                foreach ($cal[$cod] ?? [] as $per => $ts) {
                    // Ganancias sociedades: el período es el mes de cierre; sólo el del cierre del cliente (sin fecha de balance: diciembre)
                    if ($cod === 'GAN_SOC' && strlen((string)$per) === 6 && substr((string)$per, 4, 2) !== ($r['fecha_balance'] ? substr($r['fecha_balance'], 5, 2) : '12')) continue;
                    $f = $ts[$term] ?? null;
                    if ($f && $f >= $ini && $f <= $fin) { $filas[] = $r + ['periodo' => (string)$per, 'fecha' => $f]; $ya[(string)$per] = true; }
                }
                foreach ($vepEv[$r['id']][$cod] ?? [] as $per => $f)
                    if (!isset($ya[(string)$per]) && !isset($cal[$cod][(string)$per][$term])) $filas[] = $r + ['periodo' => (string)$per, 'fecha' => $f];
            } else {
                $per = self::periodoDeVencimiento($cod, $anio, $mes);
                $f = $cal[$cod][$per][$term] ?? null;
                $filas[] = $r + ['periodo' => $per, 'fecha' => $f];
            }
        }

        // Inicio de actividades: no hay vencimientos de períodos anteriores
        $filas = array_values(array_filter($filas, fn($f) => self::corresponde($f['inicio_actividades'] ?? null, (string)$f['periodo'], $f['fecha'] ?? null)));

        $pres = [];
        $ids = array_unique(array_column($filas, 'id'));
        if ($ids) {
            foreach (Db::all('SELECT p.*, u.nombre AS usuario FROM presentaciones p LEFT JOIN usuarios u ON u.id=p.usuario_id
                              WHERE p.cliente_id IN (' . implode(',', array_map('intval', $ids)) . ')') as $p) {
                $pres[$p['cliente_id'] . '|' . $p['codigo'] . '|' . $p['periodo']] = $p;
            }
        }
        $liq = [];
        if ($ids && Db::one("SHOW TABLES LIKE 'obligacion_liquidador'")) {
            foreach (Db::all('SELECT cliente_id, codigo, periodo, usuario_id FROM obligacion_liquidador WHERE cliente_id IN (' . implode(',', array_map('intval', $ids)) . ')') as $x)
                $liq[$x['cliente_id'] . '|' . $x['codigo'] . '|' . $x['periodo']] = (int)$x['usuario_id'];
        }
        // Importes: los cargados a mano; para IVA, si no hay, el saldo a pagar de la DDJJ importada
        $imp = []; $ivaDj = [];
        if ($ids) {
            $in = implode(',', array_map('intval', $ids));
            foreach (Db::all("SELECT cliente_id, codigo, periodo, importe FROM obligacion_importes WHERE cliente_id IN ($in)") as $x) $imp[$x['cliente_id'] . '|' . $x['codigo'] . '|' . $x['periodo']] = (float)$x['importe'];
            if (Db::one("SHOW TABLES LIKE 'portal_iva_periodos'")) {
                foreach (Db::all("SELECT cliente_id, periodo, saldo_a_pagar FROM portal_iva_periodos WHERE cliente_id IN ($in)") as $x) $ivaDj[$x['cliente_id'] . '|IVA|' . $x['periodo']] = (float)($x['saldo_a_pagar'] ?? 0);
            }
        }
        $pagos = [];
        if ($ids && Db::one("SHOW TABLES LIKE 'obligacion_pagos'")) {
            foreach (Db::all('SELECT * FROM obligacion_pagos WHERE cliente_id IN (' . implode(',', array_map('intval', $ids)) . ')') as $x) $pagos[$x['cliente_id'] . '|' . $x['codigo'] . '|' . $x['periodo']] = $x;
        }
        // Verificación del pago con Cuentas Tributarias: el primer SCT emitido después del vencimiento
        $sct = [];
        if ($ids && Db::one("SHOW TABLES LIKE 'sct_snapshots'")) {
            foreach (Db::all('SELECT cliente_id, fecha, impuesto, periodo, deuda + int_resarcitorio + int_punitorio AS t FROM sct_snapshots
                              WHERE cliente_id IN (' . implode(',', array_map('intval', $ids)) . ')') as $x) {
                $cx = Liquidaciones::codigoSct((string)$x['impuesto']);
                $sct[(int)$x['cliente_id']]['fechas'][$x['fecha']] = true;
                if ($cx && (float)$x['t'] > 0) $sct[(int)$x['cliente_id']]['deuda'][$x['fecha']][$cx . '|' . preg_replace('/\D/', '', (string)$x['periodo'])] = true;
            }
        }
        // Pagos confirmados por la consulta de VEPs de ARCA (estado "Pagado")
        $vepPag = Veps::confirmados($ids);
        // IIBB ARBA: se verifica con el Aviso de Deudas de ARBA (mismo criterio que el SCT)
        $arbaV = Arba::verificacion($ids);
        foreach ($filas as $i => &$f) {
            $k = $f['id'] . '|' . $f['codigo'] . '|' . $f['periodo'];
            $f['pago'] = $pagos[$k] ?? null;
            $f['verif'] = null; $f['verif_fecha'] = null; $f['verif_fuente'] = null; $f['verif_vep'] = null;
            if ($f['fecha'] && $f['fecha'] < date('Y-m-d') && isset($sct[(int)$f['id']])) {
                $despues = array_filter(array_keys($sct[(int)$f['id']]['fechas']), fn($d) => $d > $f['fecha']);
                if ($despues) {
                    $d = min($despues);
                    $f['verif_fecha'] = $d;
                    $f['verif'] = isset($sct[(int)$f['id']]['deuda'][$d][$f['codigo'] . '|' . $f['periodo']]) ? 'impago' : 'pagado';
                    $f['verif_fuente'] = 'sct';
                }
            }
            if (in_array($f['codigo'], ['IIBB_ARBA', 'ARBA_ANUAL'], true) && $f['fecha'] && $f['fecha'] < date('Y-m-d') && isset($arbaV[(int)$f['id']])) {
                $despues = array_filter(array_keys($arbaV[(int)$f['id']]['fechas']), fn($d) => $d > $f['fecha']);
                if ($despues) {
                    $d = min($despues);
                    $f['verif_fecha'] = $d; $f['verif_fuente'] = 'arba';
                    $f['verif'] = isset($arbaV[(int)$f['id']]['deuda'][$d][$f['periodo']]) ? 'impago' : 'pagado';
                }
            }
            // Un VEP pagado confirma el pago aunque el SCT sea anterior al pago
            if (isset($vepPag[$k])) {
                $f['verif'] = 'pagado'; $f['verif_fecha'] = $vepPag[$k]['fecha']; $f['verif_fuente'] = 'vep'; $f['verif_vep'] = $vepPag[$k]['nro_vep'];
            }
            $f['importe'] = $imp[$k] ?? $ivaDj[$k] ?? null;
            $f['importe_origen'] = isset($imp[$k]) ? 'manual' : (isset($ivaDj[$k]) ? 'DDJJ' : null);
            $f['presentacion'] = $pres[$f['id'] . '|' . $f['codigo'] . '|' . $f['periodo']] ?? null;
            $f['liquidador_id'] = $liq[$k] ?? null;
            $f['estado'] = self::estado($f['fecha'], $f['presentacion']);
            // Débito automático: se da por pagado el día del vencimiento; antes queda "programado"
            if (!$f['presentacion'] && $f['forma_pago'] === 'debito' && $f['fecha']) {
                if ($f['fecha'] <= date('Y-m-d')) {
                    $f['presentacion'] = ['fecha' => $f['fecha'], 'nro_transaccion' => null, 'origen' => 'Débito automático', 'nota' => null, 'usuario' => null];
                    $f['estado'] = 'cumplida';
                } else {
                    $f['estado'] = 'programado';
                }
            }
            // El seguimiento arranca el mes en que se cargó el impuesto: lo anterior solo se muestra si está marcado
            if (!$f['presentacion'] && $fin < substr((string)$f['creado'], 0, 7) . '-01') unset($filas[$i]);
        }
        unset($f);
        $filas = array_values($filas);
        $orden = ['vencida' => 0, 'proxima' => 1, 'sin_fecha' => 2, 'pendiente' => 3, 'programado' => 4, 'cumplida' => 5];
        usort($filas, fn($a, $b) => [$orden[$a['estado']], $a['fecha'] ?? '9999', $a['razon_social']] <=> [$orden[$b['estado']], $b['fecha'] ?? '9999', $b['razon_social']]);
        return $filas;
    }

    private static function p(int $anio, int $mes, int $k): string
    {
        return (new \DateTimeImmutable(sprintf('%04d-%02d-01', $anio, $mes)))->modify("$k month")->format('Ym');
    }

    /** Últimos meses de un cliente: [mes 'AAAA-MM' => filas del mes]. */
    public static function historial(int $clienteId, int $meses = 6): array
    {
        $out = [];
        $d = new \DateTimeImmutable('first day of this month');
        for ($k = -1; $k < $meses - 1; $k++) {   // incluye el mes que viene
            $m = $d->modify((-$k) . ' month');
            $out[$m->format('Y-m')] = self::delMes((int)$m->format('Y'), (int)$m->format('n'), $clienteId);
        }
        return $out;
    }
}
