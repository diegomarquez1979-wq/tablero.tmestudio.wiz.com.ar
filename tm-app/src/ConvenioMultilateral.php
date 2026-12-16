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
        // Liquidación mensual estimada: base imponible del período y deducciones por jurisdicción
        Db::exec("CREATE TABLE IF NOT EXISTS cm_periodos (
            cliente_id INT NOT NULL, periodo CHAR(6) NOT NULL, base DECIMAL(16,2) NOT NULL DEFAULT 0,
            usuario VARCHAR(120) NULL, actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, periodo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS cm_deducciones (
            cliente_id INT NOT NULL, periodo CHAR(6) NOT NULL, jurisdiccion CHAR(3) NOT NULL,
            retenciones DECIMAL(16,2) NOT NULL DEFAULT 0, percepciones DECIMAL(16,2) NOT NULL DEFAULT 0,
            bancarias DECIMAL(16,2) NOT NULL DEFAULT 0, saldo_favor DECIMAL(16,2) NOT NULL DEFAULT 0,
            PRIMARY KEY (cliente_id, periodo, jurisdiccion)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    // ---------- DDJJ mensual CM03 (SIFERE) ----------

    public static function asegurarTablasDdjj(): void
    {
        static $ok = false; if ($ok) return; $ok = true;
        self::asegurarTablas();
        Db::exec("CREATE TABLE IF NOT EXISTS cm_ddjj (
            cliente_id INT NOT NULL, periodo CHAR(6) NOT NULL, secuencia VARCHAR(30) NULL, estado VARCHAR(30) NULL,
            sede CHAR(3) NULL, nro_formulario VARCHAR(20) NULL, verificador VARCHAR(20) NULL, transaccion VARCHAR(20) NULL,
            presentada DATETIME NULL, total_pagar DECIMAL(16,2) NULL, archivo VARCHAR(300) NULL, leido DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (cliente_id, periodo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS cm_ddjj_jur (
            cliente_id INT NOT NULL, periodo CHAR(6) NOT NULL, jurisdiccion CHAR(3) NOT NULL,
            determinado DECIMAL(16,2) NOT NULL DEFAULT 0, restan DECIMAL(16,2) NOT NULL DEFAULT 0, suman DECIMAL(16,2) NOT NULL DEFAULT 0,
            favor_contrib DECIMAL(16,2) NOT NULL DEFAULT 0, favor_fisco DECIMAL(16,2) NOT NULL DEFAULT 0, pagar DECIMAL(16,2) NOT NULL DEFAULT 0,
            PRIMARY KEY (cliente_id, periodo, jurisdiccion)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** Código de jurisdicción a partir del nombre que trae la DDJJ ("BUENOS AIRES", "CABA", "SANTA FE"…). */
    public static function codigoJurisdiccion(string $nombre): ?string
    {
        $n = fn(string $x) => preg_replace('/[^A-Z]/', '', strtoupper((string)iconv('UTF-8', 'ASCII//TRANSLIT', $x)));
        $k = $n($nombre);
        $alias = ['CIUDADAUTONOMADEBUENOSAIRES' => '901', 'CAPITALFEDERAL' => '901', 'CIUDADDEBUENOSAIRES' => '901', 'PROVINCIADEBUENOSAIRES' => '902',
                  'TIERRADELFUEGOANTARTIDAEISLASDELATLANTICOSUR' => '923', 'SGODELESTERO' => '922'];
        if (isset($alias[$k])) return $alias[$k];
        foreach (self::JURISDICCIONES as $cod => $nom) if ($n($nom) === $k) return (string)$cod;
        return null;
    }

    public static function esCm03(string $texto): bool
    {
        return (bool)preg_match('/CONVENIO\s+MULTILATERAL/i', $texto) && (bool)preg_match('/\bCM\s*03\b/i', $texto) && str_contains(strtoupper($texto), 'JURISDICCI');
    }

    /** Lee la DDJJ CM03: cabecera y, por jurisdicción, determinado, restan, suman, a favor contribuyente, a favor fisco y a pagar. */
    public static function leerCm03(string $t): ?array
    {
        if (!self::esCm03($t)) return null;
        $num = fn(string $v) => (float)str_replace(',', '.', str_replace('.', '', $v));
        $g = fn(string $re) => preg_match($re, $t, $m) ? trim($m[1]) : null;
        $out = [
            'cuit' => ($c = $g('/CUIT:\s*([\d-]{11,13})/')) ? preg_replace('/\D/', '', $c) : null,
            'periodo' => $g('/Anticipo:\s*(\d{6})/'),
            'sede' => $g('/Sede:\s*(\d{3})/'),
            'secuencia' => $g('/Secuencia:\s*([^\n]+?)\s*(?:\n|$)/'),
            'estado' => $g('/Estado:\s*([A-ZÁÉÍÓÚ ]+?)\s*(?:\n|$)/u'),
            'nro_formulario' => $g('/N.\s*Formulario:\s*(\d+)/u'),
            'verificador' => $g('/Verificador:\s*(\d+)/'),
            'transaccion' => $g('/Transacci[oó]n:\s*(\d+)/u'),
            'presentada' => preg_match('#presentada el (\d{2})/(\d{2})/(\d{4})(?:\s*-\s*(\d{2}:\d{2}(?::\d{2})?))?#i', $t, $m) ? "{$m[3]}-{$m[2]}-{$m[1]}" . (!empty($m[4]) ? ' ' . $m[4] : '') : null,
            'total_pagar' => ($v = $g('/Total a pagar:\s*\$?\s*([\d.]+,\d{2})/i')) !== null ? $num($v) : null,
            'jurisdicciones' => [], 'sin_codigo' => [],
        ];
        // Formato viejo del aplicativo (etiquetas en una línea y valores en la misma, en orden):
        //   "CUIT: Contribuyente: Sede: 30-57681193-0 INDACAR SOCIEDAD DE 902" / "Anticipo: Secuencia: Tipo: 202601 Original Resto"
        if (!$out['cuit'] && preg_match('/\b(\d{2}-\d{8}-\d)\b/', $t, $m)) $out['cuit'] = preg_replace('/\D/', '', $m[1]);
        if (preg_match('/Anticipo:\s*Secuencia:[^\n]*?(\d{6})\s+(\S+)/u', $t, $m)) { $out['periodo'] ??= $m[1]; $out['secuencia'] = $m[2]; }
        if (!$out['sede'] && preg_match('/Sede:[^\n]*?\b(9\d{2})\s*$/mu', $t, $m)) $out['sede'] = $m[1];
        $out['transaccion'] ??= $g('/Transacci[oó]n:?\s*(\d{5,})/u');
        $out['verificador'] ??= $g('/^\s*(\d{4,})\s+CM\s*03\b/mu');
        $out['nro_formulario'] ??= $g('/Formulario\s*\n(?:[^\n]*\n)?\s*(\d{3,5})\s*$/mu');
        if (!$out['estado'] && $out['presentada']) $out['estado'] = 'PRESENTADA';

        $m6 = '\$?\s*(-?[\d.]+,\d{2})';
        $seis = implode('\s+', array_fill(0, 6, $m6));
        $fila = function (string $nom, array $v, ?string $cod = null) use (&$out, $num) {
            $nom = trim($nom);
            if (preg_match('/^TOTAL/i', $nom)) return;
            $cod ??= self::codigoJurisdiccion($nom);
            if (!$cod) { $out['sin_codigo'][] = $nom; return; }
            $out['jurisdicciones'][$cod] = ['nombre' => $nom !== '' ? $nom : (self::JURISDICCIONES[$cod] ?? $cod), 'determinado' => $num($v[0]), 'restan' => $num($v[1]), 'suman' => $num($v[2]),
                'favor_contrib' => $num($v[3]), 'favor_fisco' => $num($v[4]), 'pagar' => $num($v[5])];
        };
        // Formato actual: "CABA $8.566,67 $791.739,91 …"
        if (preg_match_all('/^\s*([A-ZÁÉÍÓÚÑ][A-ZÁÉÍÓÚÑ .]+?)\s+' . $seis . '\s*$/mu', $t, $rows, PREG_SET_ORDER))
            foreach ($rows as $r) $fila($r[1], array_slice($r, 2, 6));
        // Formato viejo: "901 $0,00 $801.884,72 … CABA" (código primero, nombre al final)
        if (preg_match_all('/^\s*(9\d{2})\s+' . $seis . '\s*([^\n$]*?)\s*$/mu', $t, $rows, PREG_SET_ORDER))
            foreach ($rows as $r) {
                $cod = (string)$r[1];
                if (!isset(self::JURISDICCIONES[$cod]) || isset($out['jurisdicciones'][$cod])) continue;
                $fila($r[8] ?? '', array_slice($r, 2, 6), $cod);
            }
        if ($out['total_pagar'] === null && $out['jurisdicciones']) $out['total_pagar'] = round(array_sum(array_column($out['jurisdicciones'], 'pagar')), 2);
        return $out['periodo'] && $out['jurisdicciones'] ? $out : null;
    }

    public static function importarCm03(int $cid, array $d, string $archivo): void
    {
        self::asegurarTablasDdjj();
        Db::exec('REPLACE INTO cm_ddjj (cliente_id, periodo, secuencia, estado, sede, nro_formulario, verificador, transaccion, presentada, total_pagar, archivo) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$cid, $d['periodo'], $d['secuencia'], $d['estado'], $d['sede'], $d['nro_formulario'], $d['verificador'], $d['transaccion'], $d['presentada'], $d['total_pagar'], mb_substr($archivo, 0, 300)]);
        // Sin jurisdicciones cargadas: se arman con las de la DDJJ (coeficientes y alícuotas quedan para completar)
        if (!Db::one('SELECT 1 FROM cm_config WHERE cliente_id=? LIMIT 1', [$cid])) {
            Db::exec('INSERT INTO cm_config (cliente_id, desde, regimen, sede, nota, usuario) VALUES (?,?,?,?,?,?)',
                [$cid, $d['periodo'], 'general', $d['sede'] && isset(self::JURISDICCIONES[$d['sede']]) ? $d['sede'] : null, 'Jurisdicciones tomadas de la CM03: completá coeficientes y alícuotas', 'CM03']);
            foreach (array_keys($d['jurisdicciones']) as $cod) Db::exec('INSERT INTO cm_jurisdicciones (cliente_id, desde, jurisdiccion, coeficiente, alicuota) VALUES (?,?,?,0,NULL)', [$cid, $d['periodo'], (string)$cod]);
        } elseif (($auto = Db::one("SELECT desde FROM cm_config WHERE cliente_id=? AND usuario='CM03' ORDER BY desde LIMIT 1", [$cid])) && $d['periodo'] < $auto['desde']
                  && !Db::one("SELECT 1 FROM cm_config WHERE cliente_id=? AND usuario<>'CM03' LIMIT 1", [$cid])) {
            // La configuración la armó otra CM03 más nueva (y nadie la editó): se corre la vigencia hacia atrás
            Db::exec('UPDATE cm_jurisdicciones SET desde=? WHERE cliente_id=? AND desde=?', [$d['periodo'], $cid, $auto['desde']]);
            Db::exec('UPDATE cm_config SET desde=? WHERE cliente_id=? AND desde=?', [$d['periodo'], $cid, $auto['desde']]);
        }
        Db::exec('DELETE FROM cm_ddjj_jur WHERE cliente_id=? AND periodo=?', [$cid, $d['periodo']]);
        foreach ($d['jurisdicciones'] as $cod => $j)
            Db::exec('INSERT INTO cm_ddjj_jur (cliente_id, periodo, jurisdiccion, determinado, restan, suman, favor_contrib, favor_fisco, pagar) VALUES (?,?,?,?,?,?,?,?,?)',
                [$cid, $d['periodo'], $cod, $j['determinado'], $j['restan'], $j['suman'], $j['favor_contrib'], $j['favor_fisco'], $j['pagar']]);
    }

    /** DDJJ CM03 guardada de un período (cabecera + jurisdicciones), o null. */
    public static function ddjj(int $cid, string $per): ?array
    {
        self::asegurarTablasDdjj();
        $c = Db::one('SELECT * FROM cm_ddjj WHERE cliente_id=? AND periodo=?', [$cid, $per]);
        if (!$c) return null;
        $c['jurisdicciones'] = Db::all('SELECT * FROM cm_ddjj_jur WHERE cliente_id=? AND periodo=? ORDER BY determinado DESC, jurisdiccion', [$cid, $per]);
        return $c;
    }

    public const DEDUCCIONES = ['retenciones' => 'Retenciones', 'percepciones' => 'Percepciones', 'bancarias' => 'Bancarias (SIRCREB)', 'saldo_favor' => 'Saldo a favor anterior'];

    /** Datos guardados de un período: ['base' => float|null, 'ded' => [jur => [retenciones, percepciones, bancarias, saldo_favor]]] */
    public static function periodo(int $cid, string $per): array
    {
        self::asegurarTablas();
        $p = Db::one('SELECT base FROM cm_periodos WHERE cliente_id=? AND periodo=?', [$cid, $per]);
        $ded = [];
        foreach (Db::all('SELECT * FROM cm_deducciones WHERE cliente_id=? AND periodo=?', [$cid, $per]) as $d) $ded[$d['jurisdiccion']] = $d;
        return ['base' => $p ? (float)$p['base'] : null, 'ded' => $ded, 'guardado' => (bool)$p];
    }

    /**
     * Liquidación estimada por jurisdicción: impuesto = base × coeficiente × alícuota;
     * saldo = impuesto − retenciones − percepciones − bancarias − saldo a favor anterior (positivo: a pagar; negativo: a favor).
     */
    public static function liquidar(array $config, float $base, array $ded): array
    {
        $d = self::distribuir($config, $base);
        $tot = ['base' => 0, 'impuesto' => 0, 'deducciones' => 0, 'pagar' => 0, 'favor' => 0];
        foreach ($d['filas'] as &$f) {
            $x = $ded[$f['jurisdiccion']] ?? [];
            $f['retenciones'] = (float)($x['retenciones'] ?? 0); $f['percepciones'] = (float)($x['percepciones'] ?? 0);
            $f['bancarias'] = (float)($x['bancarias'] ?? 0); $f['saldo_favor'] = (float)($x['saldo_favor'] ?? 0);
            $f['deducciones'] = round($f['retenciones'] + $f['percepciones'] + $f['bancarias'] + $f['saldo_favor'], 2);
            $f['saldo'] = round((float)$f['impuesto'] - $f['deducciones'], 2);
            $tot['base'] += $f['base']; $tot['impuesto'] += (float)$f['impuesto']; $tot['deducciones'] += $f['deducciones'];
            if ($f['saldo'] > 0) $tot['pagar'] += $f['saldo']; else $tot['favor'] += -$f['saldo'];
        }
        unset($f);
        return ['filas' => $d['filas'], 'tot' => array_map(fn($v) => round($v, 2), $tot)];
    }

    /** Saldo a favor que deja un período en cada jurisdicción (para proponerlo como "saldo a favor anterior" del siguiente). */
    public static function favorQueDeja(int $cid, string $per): array
    {
        if ($dj = self::ddjj($cid, $per)) {
            $out = [];
            foreach ($dj['jurisdicciones'] as $j) if ((float)$j['favor_contrib'] > 0.005) $out[$j['jurisdiccion']] = (float)$j['favor_contrib'];
            return $out;
        }
        $p = self::periodo($cid, $per);
        $cfg = self::vigente($cid, $per);
        if (!$p['guardado'] || !$cfg) return [];
        $out = [];
        foreach (self::liquidar($cfg, (float)$p['base'], $p['ded'])['filas'] as $f) if ($f['saldo'] < -0.005) $out[$f['jurisdiccion']] = -$f['saldo'];
        return $out;
    }

    public static function guardarPeriodo(int $cid, string $per, float $base, array $ded, string $usuario): void
    {
        self::asegurarTablas();
        if (!preg_match('/^\d{6}$/', $per)) throw new \RuntimeException('Período inválido.');
        if ($base < 0) throw new \RuntimeException('La base imponible no puede ser negativa.');
        Db::exec('INSERT INTO cm_periodos (cliente_id, periodo, base, usuario) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE base=VALUES(base), usuario=VALUES(usuario), actualizado=NOW()', [$cid, $per, $base, $usuario]);
        Db::exec('DELETE FROM cm_deducciones WHERE cliente_id=? AND periodo=?', [$cid, $per]);
        foreach ($ded as $j => $x) {
            if (!isset(self::JURISDICCIONES[$j])) continue;
            $v = array_map(fn($k) => max(0, (float)($x[$k] ?? 0)), array_keys(self::DEDUCCIONES));
            if (array_sum($v) <= 0) continue;
            Db::exec('INSERT INTO cm_deducciones (cliente_id, periodo, jurisdiccion, retenciones, percepciones, bancarias, saldo_favor) VALUES (?,?,?,?,?,?,?)', array_merge([$cid, $per, $j], $v));
        }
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
