<?php
declare(strict_types=1);

namespace TM;

/**
 * Envío por mail de DDJJ, acuses, VEP y recibos de haberes de un cliente (los PDF se bajan de su carpeta de Drive).
 * Lo usan "Enviar DDJJ y VEP", el asistente del mes y el envío masivo de tandas.
 */
final class EnvioComprobantes
{
    public const TIPOS = ['DDJJ' => 'DDJJ', 'ACUSE' => 'Acuse', 'VEP' => 'VEP'];

    /** Filas por impuesto y período con sus comprobantes y el importe a pagar del VEP. */
    public static function filas(int $cid): array
    {
        Liquidaciones::asegurarTablas();
        $cuit = (string)(Db::one('SELECT cuit FROM clientes WHERE id=?', [$cid])['cuit'] ?? '');
        $veps = [];
        foreach (Db::all('SELECT codigo, periodo, fecha, vencimiento, importe, nro_vep FROM obligacion_pagos WHERE cliente_id=?', [$cid]) as $v) $veps[$v['codigo'] . '|' . $v['periodo']] = $v;
        $filas = [];
        foreach (Liquidaciones::archivos($cid) as $cod => $pers) foreach ($pers as $per => $docs) {
            $v = $veps[$cod . '|' . $per] ?? null;
            // Los VEP de ARCA no traen vencimiento (sólo expiración): se toma el del calendario por terminación de CUIT
            if ($v && empty($v['vencimiento']) && $cuit !== '') $v['vencimiento'] = Obligaciones::vencimientoDe((string)$cod, (string)$per, $cuit);
            $filas[] = ['codigo' => $cod, 'periodo' => (string)$per, 'docs' => $docs, 'vep' => $v,
                'pagar' => isset($docs['VEP']) && $v && (float)$v['importe'] > 0 ? (float)$v['importe'] : 0.0];
        }
        $ord = fn(string $p) => strlen($p) === 4 ? $p . '13' : $p;   // las anuales van después de diciembre
        usort($filas, fn($a, $b) => [$ord($b['periodo']), Obligaciones::nombre($a['codigo'])] <=> [$ord($a['periodo']), Obligaciones::nombre($b['codigo'])]);
        return $filas;
    }

    public static function mails(string $para): array
    {
        $mails = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', $para) ?: [])));
        if (!$mails || count($mails) > 5) throw new \RuntimeException('Poné entre 1 y 5 emails.');
        foreach ($mails as $m) if (!filter_var($m, FILTER_VALIDATE_EMAIL)) throw new \RuntimeException("El email «{$m}» no es válido.");
        return $mails;
    }

    /**
     * Manda los archivos elegidos. Sólo acepta archivos de ese cliente.
     * @param string[] $ids file_id de Drive
     * @return array{adjuntos:int, total:float, detalle:array<string,string>}
     */
    public static function enviar(int $cid, array $ids, array $mails, string $asunto, string $mensaje, string $usuario, ?string $mes = null, ?int $tanda = null): array
    {
        $c = Db::one('SELECT razon_social FROM clientes WHERE id=?', [$cid]);
        if (!$c) throw new \RuntimeException('Cliente inexistente.');
        $ids = array_values(array_unique(array_map('strval', $ids)));
        if (!$ids) throw new \RuntimeException('Elegí al menos un comprobante.');
        $fmt = fn($v) => '$ ' . number_format((float)$v, 2, ',', '.');
        $validos = [];
        foreach (self::filas($cid) as $f) foreach ($f['docs'] as $tipo => $d) $validos[$d['id']] = ['fila' => $f, 'tipo' => $tipo, 'nombre' => $d['nombre']];
        // Recibos de haberes (CUIL.pdf en Sueldos), de cualquier período
        foreach (Db::all("SELECT file_id, nombre, carpeta FROM drive_archivos WHERE cliente_id=? AND estado='ok' AND nombre REGEXP '^[0-9]{11}'", [$cid]) as $r)
            if (Liquidaciones::esRecibo($r['nombre'], $r['carpeta'])) $validos[$r['file_id']] = ['recibo' => true, 'sac' => Liquidaciones::esReciboSac($r['nombre']), 'periodo' => Liquidaciones::periodoDeCarpeta($r['carpeta']), 'nombre' => $r['nombre']];

        $adj = []; $porFila = []; $recibos = [];
        foreach ($ids as $fid) {
            if (!isset($validos[$fid])) throw new \RuntimeException('Uno de los comprobantes no es de este cliente.');
            $x = $validos[$fid];
            $bytes = Drive::descargar(['id' => $fid, 'name' => $x['nombre'], 'mimeType' => 'application/pdf']);
            if (!str_starts_with(ltrim(substr($bytes, 0, 20)), '%PDF')) throw new \RuntimeException("«{$x['nombre']}» no es un PDF.");
            if (!empty($x['recibo'])) {
                $adj[] = [($x['sac'] ? 'Recibo SAC ' : 'Recibo ') . $x['nombre'], 'application/pdf', $bytes];
                $kR = ($x['sac'] ? 'SAC|' : 'H|') . $x['periodo'];
                $recibos[$kR] = ($recibos[$kR] ?? 0) + 1;
                continue;
            }
            $adj[] = [preg_replace('/[^\w.\- ]/u', '_', $x['nombre']), 'application/pdf', $bytes];
            $k = $x['fila']['codigo'] . '|' . $x['fila']['periodo'];
            $porFila[$k]['fila'] = $x['fila'];
            $porFila[$k]['tipos'][] = self::TIPOS[$x['tipo']];
        }
        $detalle = []; $total = 0.0;
        foreach ($recibos as $kR => $n) {
            [$tipoR, $perR] = explode('|', (string)$kR, 2);
            $detalle[($tipoR === 'SAC' ? 'Recibos SAC ' : 'Recibos de sueldo ') . Obligaciones::etiquetaPeriodo($perR)] = $n . ' recibo' . ($n > 1 ? 's' : '');
        }
        $soloSac = $recibos && !array_filter(array_keys($recibos), fn($k) => str_starts_with((string)$k, 'H|'));
        foreach ($porFila as $pf) {
            $f = $pf['fila'];
            $conVep = in_array('VEP', $pf['tipos'], true);
            $txt = implode(', ', $pf['tipos']);
            if ($conVep && $f['pagar'] > 0) {
                $total += $f['pagar'];
                $txt .= ' · a pagar ' . $fmt($f['pagar']) . (!empty($f['vep']['vencimiento']) ? ' · vence ' . date('d/m/Y', strtotime($f['vep']['vencimiento'])) : '');
            } elseif (!$conVep) {
                $txt .= ' · nada a pagar';
            } else {
                $txt .= ' · importe en el VEP adjunto' . (!empty($f['vep']['vencimiento']) ? ' · vence ' . date('d/m/Y', strtotime($f['vep']['vencimiento'])) : '');
            }
            $detalle[Obligaciones::corto($f['codigo']) . ' ' . Obligaciones::etiquetaPeriodo($f['periodo'])] = $txt;
        }
        if ($porFila) $detalle['Total a pagar'] = $total > 0 ? $fmt($total) : 'Nada a pagar';   // sólo recibos: sin renglón de total

        $lineas = preg_split('/\R{2,}/', trim($mensaje)) ?: [];
        $lineas = array_values(array_filter($lineas, fn($l) => trim($l) !== ''));
        $saludo = 'Hola,';
        if ($lineas && preg_match('/^(hola|buen[oa]s?|estimad)/iu', $lineas[0]) && mb_strlen($lineas[0]) < 100) $saludo = array_shift($lineas);
        if ($lineas && preg_match('/^(saludos|abrazo|cordialmente|atte)/iu', (string)end($lineas))) array_pop($lineas);
        $perH = array_map(fn($k) => substr((string)$k, 2), array_filter(array_keys($recibos), fn($k) => str_starts_with((string)$k, 'H|')));
        $txtR = $soloSac ? self::TXT_SAC : self::txtRecibos(count($perH) === 1 ? self::mesTexto((string)reset($perH)) : '');
        if ($recibos && !preg_match('/recibo/iu', implode(' ', $lineas))) $lineas[] = $porFila ? 'Además, ' . lcfirst($txtR) : $txtR;
        $tiposSel = array_merge([], ...array_map(fn($pf) => $pf['tipos'], array_values($porFila)));
        $docsSel = self::queDocs((bool)array_intersect($tiposSel, ['DDJJ', 'Acuse']), in_array('VEP', $tiposSel, true));
        $titulo = $porFila ? 'Tus ' . $docsSel . ($total > 0 ? ' para pagar' : '') . ($recibos ? ' y recibos de sueldo' : '') : ($soloSac ? 'Recibos SAC' : 'Recibos de sueldo');
        Correo::html(implode(', ', $mails), trim($asunto) ?: ($docsSel ?: 'Comprobantes') . ' - ' . $c['razon_social'], [
            'titulo' => $titulo,
            'preencabezado' => $total > 0 ? 'Total a pagar: ' . $fmt($total) . '.' : ($recibos && !$porFila ? ($soloSac ? 'Recibos SAC para imprimir, firmar y archivar.' : $txtR) : 'Te adjuntamos los comprobantes.'),
            'saludo' => $saludo,
            'parrafos' => $lineas ?: ['Te adjuntamos los comprobantes.'],
            'datos' => $detalle, 'datos_ancho' => 150,
            'boton' => ['Ver en el portal', 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/login.php'],
        ], $adj);
        $resumen = count($adj) . ' adjunto(s) a ' . implode(', ', $mails) . ($total > 0 ? ' · a pagar ' . $fmt($total) : ' · nada a pagar')
            . ' · ' . implode('; ', array_keys(array_diff_key($detalle, ['Total a pagar' => 1]))) . ' · por ' . $usuario;
        Db::log('envio_comprobantes', $cid, true, ($tanda ? 'Tanda ' . $tanda . ' ' . $mes . ' · ' : '') . $resumen);
        if ($tanda && $mes) Tandas::registrar($cid, $mes, $tanda, $usuario, $mails, count($adj), $total, $resumen);
        return ['adjuntos' => count($adj), 'total' => $total, 'detalle' => $detalle];
    }

    public const TXT_RECIBOS = 'Compartimos los recibos de sueldo.';

    /** «Compartimos los recibos de sueldo período diciembre 2026.» */
    public static function txtRecibos(string $mesLiq): string
    {
        return 'Compartimos los recibos de sueldo' . ($mesLiq !== '' ? " período $mesLiq" : '') . '.';
    }

    /** «diciembre 2026» de un período AAAAMM. */
    public static function mesTexto(string $per): string
    {
        $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        return preg_match('/^(\d{4})(\d{2})$/', $per, $m) ? $meses[(int)$m[2]] . ' ' . $m[1] : '';
    }

    /** Mail de solo recibos de sueldo: asunto y mensaje. */
    public static function textoRecibos(string $mesLiq, string $razon): array
    {
        return ['Recibos de sueldo' . ($mesLiq !== '' ? " · $mesLiq" : '') . " - $razon",
            'Hola ' . EnvioEvolucion::nombre($razon) . ",

" . self::txtRecibos($mesLiq) . "

Saludos,
Tablado Marquez · Estudio Contable"];
    }
    public const TXT_SAC = 'Compartimos los recibos SAC del personal para su impresión, firma y archivo.';

    /** «DDJJ y VEP», «DDJJ» o «VEP» según lo que se adjunta (el acuse cuenta como DDJJ). */
    public static function queDocs(bool $ddjj, bool $vep): string
    {
        return $ddjj && $vep ? 'DDJJ y VEP' : ($vep ? 'VEP' : ($ddjj ? 'DDJJ' : ''));
    }

    /**
     * Asunto y mensaje según lo elegido (la pantalla de envío hace lo mismo en el navegador al tildar).
     * @param bool $sac los recibos son sólo de SAC
     */
    public static function textos(bool $ddjj, bool $vep, int $recibos, bool $sac, string $mesLiq, string $razon, float $total): array
    {
        $fmt = '$ ' . number_format($total, 2, ',', '.');
        $docs = self::queDocs($ddjj, $vep);
        if ($recibos && !$sac && $docs === '') return self::textoRecibos($mesLiq, $razon);
        $rec = $sac ? 'recibos SAC' : 'recibos de sueldo';
        $que = $docs !== '' ? ($recibos ? ($docs === 'DDJJ y VEP' ? 'DDJJ, VEP y ' : $docs . ' y ') . $rec : $docs) : ($recibos ? ucfirst($rec) : 'Comprobantes');
        $asunto = $que . ($mesLiq !== '' ? ' · ' . $mesLiq : '') . ($total > 0 ? ' · a pagar ' . $fmt : '') . ' - ' . $razon;
        $art = ['DDJJ y VEP' => 'las DDJJ y los VEP', 'DDJJ' => 'las DDJJ', 'VEP' => 'los VEP'][$docs] ?? '';
        $par = [];
        if ($art !== '') $par[] = "Te adjuntamos $art " . ($mesLiq !== '' ? "correspondientes a $mesLiq" : 'del mes') . '.' . ($total > 0 ? ' Abajo tenés el detalle de lo que hay que pagar y sus vencimientos.' : ' Abajo tenés el detalle.');
        $txtR = $sac ? self::TXT_SAC : self::txtRecibos($mesLiq);
        if ($recibos) $par[] = $art !== '' ? 'Además, ' . lcfirst($txtR) : $txtR;
        if (!$par) $par[] = 'Te adjuntamos los comprobantes.';
        return [$asunto, "Hola,\n\n" . implode("\n\n", $par) . "\n\nCualquier consulta, estamos a disposición.\n\nSaludos,\nTablado Marquez · Estudio Contable"];
    }

    /** Mes que se liquida en una tanda, en texto («noviembre 2026»). */
    public static function mesLiquidado(string $mes): string
    {
        $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        $perLiq = Tandas::periodoLiquidado($mes);
        return $meses[(int)substr($perLiq, 4, 2)] . ' ' . substr($perLiq, 0, 4);
    }

    /** Asunto y mensaje por defecto de una tanda, según lo que lleva (recibos, DDJJ y VEP). */
    public static function textoTanda(int $t, string $mes, string $razon, float $total, int $recibos = 0, int $otros = 1): array
    {
        $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        $perLiq = Tandas::periodoLiquidado($mes);
        $mesLiq = $meses[(int)substr($perLiq, 4, 2)] . ' ' . substr($perLiq, 0, 4);
        $fmt = '$ ' . number_format($total, 2, ',', '.');
        if ($t === 11) {
            // SAC: es del mismo mes (junio o diciembre), no del período anterior
            $mesSac = $meses[(int)substr($mes, 5, 2)] . ' ' . substr($mes, 0, 4);
            return ["Recibos SAC · $mesSac - $razon",
                "Hola,\n\n" . self::TXT_SAC . "\n\nCualquier consulta, estamos a disposición.\n\nSaludos,\nTablado Marquez · Estudio Contable"];
        }
        // Texto genérico (el cliente no ve la palabra "tanda"); los recibos de sueldo van aparte
        if ($recibos && !$otros) return self::textoRecibos($mesLiq, $razon);
        $que = $recibos ? 'DDJJ, VEP y recibos de sueldo' : 'DDJJ y VEP';
        $asunto = $que . ' · ' . $mesLiq . ($total > 0 ? ' · a pagar ' . $fmt : '') . ' - ' . $razon;
        $par = [];
        if ($otros) $par[] = "Te adjuntamos las DDJJ y VEP correspondientes a $mesLiq." . ($total > 0 ? ' Abajo tenés el detalle de lo que hay que pagar y sus vencimientos.' : ' Abajo tenés el detalle.');
        if ($recibos) $par[] = 'Además, ' . lcfirst(self::txtRecibos($mesLiq));
        $msj = "Hola,\n\n" . implode("\n\n", $par) . "\n\nCualquier consulta, estamos a disposición.\n\nSaludos,\nTablado Marquez · Estudio Contable";
        return [$asunto, $msj];
    }
}
