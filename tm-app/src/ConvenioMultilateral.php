<?php
declare(strict_types=1);

namespace TM;

/**
 * Convenio Multilateral (IIBB) de cada cliente: régimen, jurisdicción sede y, por jurisdicción,
 * coeficiente unificado y alícuota. Cada configuración tiene un "vigente desde" (AAAAMM): al cargar los
 * coeficientes del año nuevo (CM05) queda el historial.
 */
final class ConvenioMultilateral
{
    /** Jurisdicciones con su código de Convenio Multilateral. */
    public const JURISDICCIONES = [
        '901' => 'CABA', '902' => 'Buenos Aires', '903' => 'Catamarca', '904' => 'Córdoba', '905' => 'Corrientes', '906' => 'Chaco',
        '907' => 'Chubut', '908' => 'Entre Ríos', '909' => 'Formosa', '910' => 'Jujuy', '911' => 'La Pampa', '912' => 'La Rioja',
        '913' => 'Mendoza', '914' => 'Misiones', '915' => 'Neuquén', '916' => 'Río Negro', '917' => 'Salta', '918' => 'San Juan',
        '919' => 'San Luis', '920' => 'Santa Cruz', '921' => 'Santa Fe', '922' => 'Santiago del Estero', '923' => 'Tierra del Fuego', '924' => 'Tucumán',
    ];

    public const REGIMENES = [
        'general' => 'Régimen general (art. 2)',
        'art6' => 'Construcción (art. 6)', 'art7' => 'Seguros (art. 7)', 'art8' => 'Entidades financieras (art. 8)',
        'art9' => 'Transporte (art. 9)', 'art10' => 'Profesiones liberales (art. 10)', 'art11' => 'Rematadores / comisionistas (art. 11)',
        'art12' => 'Prestamistas (art. 12)', 'art13' => 'Actividades primarias e industriales (art. 13)', 'art14' => 'Inicio de actividades (art. 14)',
    ];

    public static function asegurarTablas(): void
    {
        static $ok = false; if ($ok) return; $ok = true;
        Db::exec("CREATE TABLE IF NOT EXISTS cm_config (
            cliente_id INT NOT NULL, desde CHAR(6) NOT NULL, regimen VARCHAR(10) NOT NULL DEFAULT 'general', sede CHAR(3) NULL,
            nro_inscripcion VARCHAR(20) NULL, nota VARCHAR(200) NULL, usuario VARCHAR(120) NULL, actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, desde)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS cm_jurisdicciones (
            cliente_id INT NOT NULL, desde CHAR(6) NOT NULL, jurisdiccion CHAR(3) NOT NULL,
            coeficiente DECIMAL(10,6) NOT NULL DEFAULT 0, alicuota DECIMAL(7,4) NULL,
            PRIMARY KEY (cliente_id, desde, jurisdiccion)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function aplica(int $cid): bool
    {
        $imp = Obligaciones::delCliente($cid);
        return isset($imp['IIBB_CM']) || isset($imp['CM05']);
    }

    /** Configuración vigente para un período (AAAAMM), con sus jurisdicciones; null si no hay. */
    public static function vigente(int $cid, ?string $periodo = null): ?array
    {
        self::asegurarTablas();
        $periodo ??= date('Ym');
        $c = Db::one('SELECT * FROM cm_config WHERE cliente_id=? AND desde<=? ORDER BY desde DESC LIMIT 1', [$cid, $periodo])
            ?? Db::one('SELECT * FROM cm_config WHERE cliente_id=? ORDER BY desde ASC LIMIT 1', [$cid]);   // si sólo hay una futura, se muestra esa
        if (!$c) return null;
        $c['jurisdicciones'] = Db::all('SELECT jurisdiccion, coeficiente, alicuota FROM cm_jurisdicciones WHERE cliente_id=? AND desde=? ORDER BY coeficiente DESC, jurisdiccion', [$cid, $c['desde']]);
        $c['suma'] = round(array_sum(array_map(fn($j) => (float)$j['coeficiente'], $c['jurisdicciones'])), 6);
        return $c;
    }

    public static function historial(int $cid): array
    {
        self::asegurarTablas();
        return Db::all('SELECT c.desde, c.regimen, c.usuario, c.actualizado, COUNT(j.jurisdiccion) AS n, COALESCE(SUM(j.coeficiente),0) AS suma
                        FROM cm_config c LEFT JOIN cm_jurisdicciones j ON j.cliente_id=c.cliente_id AND j.desde=c.desde
                        WHERE c.cliente_id=? GROUP BY c.desde, c.regimen, c.usuario, c.actualizado ORDER BY c.desde DESC', [$cid]);
    }

    /** Coeficiente: acepta 0,4523 / 0.4523 / 45,23% → 0.4523 */
    public static function numCoef(string $v): ?float
    {
        $t = trim(str_replace(' ', '', $v));
        if ($t === '') return null;
        $pct = str_ends_with($t, '%');
        $t = str_replace('%', '', $t);
        if (str_contains($t, ',')) $t = str_replace(',', '.', str_replace('.', '', $t));
        if (!is_numeric($t)) throw new \RuntimeException("Coeficiente inválido: «{$v}».");
        $n = (float)$t;
        if ($pct || $n > 1) $n /= 100;
        return $n;
    }

    /** Alícuota en %: acepta 3,5 / 3.5 / 3,5% → 3.5 */
    public static function numAlic(string $v): ?float
    {
        $t = trim(str_replace([' ', '%'], '', $v));
        if ($t === '') return null;
        if (str_contains($t, ',')) $t = str_replace(',', '.', str_replace('.', '', $t));
        if (!is_numeric($t)) throw new \RuntimeException("Alícuota inválida: «{$v}».");
        return (float)$t;
    }

    /**
     * Guarda la configuración desde un período. $filas: [['jurisdiccion' => '902', 'coeficiente' => '0,6', 'alicuota' => '3,5'], …]
     * Reemplaza las jurisdicciones de ese "desde".
     */
    public static function guardar(int $cid, string $desde, string $regimen, ?string $sede, ?string $inscripcion, array $filas, string $usuario, string $nota = ''): array
    {
        self::asegurarTablas();
        if (!preg_match('/^\d{6}$/', $desde)) throw new \RuntimeException('Período "desde" inválido.');
        if (!isset(self::REGIMENES[$regimen])) $regimen = 'general';
        if ($sede !== null && $sede !== '' && !isset(self::JURISDICCIONES[$sede])) throw new \RuntimeException('Jurisdicción sede inválida.');
        $limpias = [];
        foreach ($filas as $f) {
            $j = (string)($f['jurisdiccion'] ?? '');
            if ($j === '') continue;
            if (!isset(self::JURISDICCIONES[$j])) throw new \RuntimeException("Jurisdicción inválida: {$j}.");
            if (isset($limpias[$j])) throw new \RuntimeException(self::JURISDICCIONES[$j] . ' está repetida.');
            $coef = self::numCoef((string)($f['coeficiente'] ?? '')) ?? 0.0;
            if ($coef < 0 || $coef > 1) throw new \RuntimeException('El coeficiente de ' . self::JURISDICCIONES[$j] . ' tiene que estar entre 0 y 1.');
            $alic = self::numAlic((string)($f['alicuota'] ?? ''));
            if ($alic !== null && ($alic < 0 || $alic > 20)) throw new \RuntimeException('La alícuota de ' . self::JURISDICCIONES[$j] . ' parece incorrecta (va en %, p. ej. 3,5).');
            $limpias[$j] = [$coef, $alic];
        }
        if (!$limpias) throw new \RuntimeException('Cargá al menos una jurisdicción.');
        Db::exec('INSERT INTO cm_config (cliente_id, desde, regimen, sede, nro_inscripcion, nota, usuario) VALUES (?,?,?,?,?,?,?)
                  ON DUPLICATE KEY UPDATE regimen=VALUES(regimen), sede=VALUES(sede), nro_inscripcion=VALUES(nro_inscripcion), nota=VALUES(nota), usuario=VALUES(usuario), actualizado=NOW()',
            [$cid, $desde, $regimen, $sede ?: null, trim((string)$inscripcion) ?: null, $nota ?: null, $usuario]);
        Db::exec('DELETE FROM cm_jurisdicciones WHERE cliente_id=? AND desde=?', [$cid, $desde]);
        foreach ($limpias as $j => [$coef, $alic])
            Db::exec('INSERT INTO cm_jurisdicciones (cliente_id, desde, jurisdiccion, coeficiente, alicuota) VALUES (?,?,?,?,?)', [$cid, $desde, $j, $coef, $alic]);
        $suma = round(array_sum(array_column($limpias, 0)), 6);
        return ['jurisdicciones' => count($limpias), 'suma' => $suma];
    }

    public static function borrar(int $cid, string $desde): void
    {
        self::asegurarTablas();
        Db::exec('DELETE FROM cm_jurisdicciones WHERE cliente_id=? AND desde=?', [$cid, $desde]);
        Db::exec('DELETE FROM cm_config WHERE cliente_id=? AND desde=?', [$cid, $desde]);
    }

    /** Distribuye una base imponible: por jurisdicción, base atribuible e impuesto (si tiene alícuota). */
    public static function distribuir(array $config, float $base): array
    {
        $filas = []; $tot = 0.0;
        foreach ($config['jurisdicciones'] as $j) {
            $b = round($base * (float)$j['coeficiente'], 2);
            $imp = $j['alicuota'] !== null ? round($b * (float)$j['alicuota'] / 100, 2) : null;
            $tot += (float)$imp;
            $filas[] = $j + ['nombre' => self::JURISDICCIONES[$j['jurisdiccion']] ?? $j['jurisdiccion'], 'base' => $b, 'impuesto' => $imp];
        }
        return ['filas' => $filas, 'total' => round($tot, 2)];
    }

    /** Base imponible sugerida: ventas netas del último mes con comprobantes emitidos. */
    public static function baseSugerida(int $cid): ?array
    {
        $r = Db::one("SELECT DATE_FORMAT(fecha,'%Y%m') AS per, SUM(signo*neto_gravado) AS neto FROM mc_comprobantes
                      WHERE cliente_id=? AND origen='emitido' AND fecha < DATE_FORMAT(CURDATE(),'%Y-%m-01')
                      GROUP BY per ORDER BY per DESC LIMIT 1", [$cid]);
        return $r && (float)$r['neto'] > 0 ? ['periodo' => $r['per'], 'neto' => (float)$r['neto']] : null;
    }
}
