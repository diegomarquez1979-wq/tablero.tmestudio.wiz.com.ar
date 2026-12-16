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
        $veps = [];
        foreach (Db::all('SELECT codigo, periodo, fecha, vencimiento, importe, nro_vep FROM obligacion_pagos WHERE cliente_id=?', [$cid]) as $v) $veps[$v['codigo'] . '|' . $v['periodo']] = $v;
        $filas = [];
        foreach (Liquidaciones::archivos($cid) as $cod => $pers) foreach ($pers as $per => $docs) {
            $v = $veps[$cod . '|' . $per] ?? null;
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
            $detalle[($tipoR === 'SAC' ? 'Recibos de SAC ' : 'Recibos de haberes ') . Obligaciones::etiquetaPeriodo($perR)] = $n . ' recibo' . ($n > 1 ? 's' : '');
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
            }
            $detalle[Obligaciones::corto($f['codigo']) . ' ' . Obligaciones::etiquetaPeriodo($f['periodo'])] = $txt;
        }
        if ($porFila) $detalle['Total a pagar'] = $total > 0 ? $fmt($total) : 'Nada a pagar';   // sólo recibos: sin renglón de total

        $lineas = preg_split('/\R{2,}/', trim($mensaje)) ?: [];
        $lineas = array_values(array_filter($lineas, fn($l) => trim($l) !== ''));
        $saludo = 'Hola,';
        if ($lineas && preg_match('/^(hola|buen[oa]s?|estimad)/iu', $lineas[0]) && mb_strlen($lineas[0]) < 60) $saludo = array_shift($lineas);
        if ($lineas && preg_match('/^(saludos|abrazo|cordialmente|atte)/iu', (string)end($lineas))) array_pop($lineas);
        $txtR = $soloSac ? self::TXT_SAC : self::TXT_RECIBOS;
        if ($recibos && !preg_match('/recibo/iu', implode(' ', $lineas))) $lineas[] = $porFila ? 'Además, ' . lcfirst($txtR) : $txtR;
        $titulo = $porFila ? ($total > 0 ? 'Tus DDJJ y VEP para pagar' : 'Tus DDJJ') . ($recibos ? ' y recibos de haberes' : '') : ($soloSac ? 'Recibos de SAC (aguinaldo)' : 'Recibos de haberes');
        Correo::html(implode(', ', $mails), trim($asunto) ?: 'DDJJ y VEP - ' . $c['razon_social'], [
            'titulo' => $titulo,
            'preencabezado' => $total > 0 ? 'Total a pagar: ' . $fmt($total) . '.' : ($recibos && !$porFila ? 'Recibos de haberes para imprimir, firmar y archivar.' : 'Te adjuntamos los comprobantes.'),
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

    public const TXT_RECIBOS = 'Compartimos los recibos de haberes del personal para su impresión, firma y archivo.';
    public const TXT_SAC = 'Compartimos los recibos de SAC (aguinaldo) del personal para su impresión, firma y archivo.';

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
            $cuota = substr($mes, 5, 2) === '06' ? 'primera cuota' : 'segunda cuota';
            return ["Recibos de SAC (aguinaldo) · $mesSac - $razon",
                "Hola,\n\n" . str_replace('(aguinaldo) del personal', "(aguinaldo, $cuota $mesSac) del personal", self::TXT_SAC) . "\n\nCualquier consulta, estamos a disposición.\n\nSaludos,\nTablado Marquez · Estudio Contable"];
        }
        // Texto genérico (el cliente no ve la palabra "tanda"); los recibos de haberes van aparte
        $que = $recibos && $otros ? 'DDJJ, VEP y recibos de haberes' : ($recibos ? 'Recibos de haberes' : 'DDJJ y VEP');
        $asunto = $que . ' · ' . $mesLiq . ($total > 0 ? ' · a pagar ' . $fmt : '') . ' - ' . $razon;
        $par = [];
        if ($otros) $par[] = "Te adjuntamos las DDJJ y VEP correspondientes a $mesLiq." . ($total > 0 ? ' Abajo tenés el detalle de lo que hay que pagar y sus vencimientos.' : ' Abajo tenés el detalle.');
        if ($recibos) $par[] = $otros ? 'Además, ' . lcfirst(self::TXT_RECIBOS) : str_replace('del personal', "del personal de $mesLiq", self::TXT_RECIBOS);
        $msj = "Hola,\n\n" . implode("\n\n", $par) . "\n\nCualquier consulta, estamos a disposición.\n\nSaludos,\nTablado Marquez · Estudio Contable";
        return [$asunto, $msj];
    }
}
