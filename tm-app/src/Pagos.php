<?php
declare(strict_types=1);

namespace TM;

/**
 * Pagos consolidados de un cliente, de todos los organismos:
 *  - ARCA: consulta de VEPs (pagos con fecha, cruzados con los VEP emitidos).
 *  - ARBA: estado de cuenta corriente del último aviso de deudas (créditos imputados a cada período).
 */
final class Pagos
{
    /** @return array<int, array> organismo, codigo, periodo, fecha, comprobante, importe, medio, estado, cruce, emitido, saldo */
    public static function delCliente(int $clienteId, int $dias = 365): array
    {
        $out = [];
        foreach (Veps::pagos($dias, $clienteId) as $p) {
            $out[] = [
                'organismo' => 'ARCA', 'codigo' => $p['codigo'], 'periodo' => $p['periodo'], 'descripcion' => $p['descripcion'] ?? null,
                'fecha' => $p['fecha_pago'], 'comprobante' => 'VEP ' . $p['nro_vep'], 'importe' => $p['importe'],
                'medio' => $p['enviado_a'] ?? null, 'estado' => Veps::esPagado($p['estado']) ? null : $p['estado'],
                'cruce' => $p['cruce'], 'emitido' => $p['emitido'], 'saldo' => null, 'fuente' => 'Consulta de VEPs',
            ];
        }
        $out = array_merge($out, self::arba($clienteId, $dias));
        // Orden: período más reciente primero; dentro del período, por fecha
        usort($out, fn($a, $b) => [(string)($b['periodo'] ?? self::perDeFecha($b['fecha'])), (string)$b['fecha']] <=> [(string)($a['periodo'] ?? self::perDeFecha($a['fecha'])), (string)$a['fecha']]);
        return $out;
    }

    /** Créditos de la cuenta corriente de IIBB según el último aviso de deudas de ARBA. */
    public static function arba(int $clienteId, int $dias = 365): array
    {
        $av = Arba::ultimoAviso($clienteId);
        if (!$av) return [];
        $desde = date('Ym', strtotime("-$dias days"));
        $emit = [];
        foreach (Db::all("SELECT * FROM obligacion_pagos WHERE cliente_id=? AND codigo IN ('IIBB_ARBA','ARBA_ANUAL')", [$clienteId]) as $e) $emit[$e['periodo']] = $e;
        $dj = [];
        if (Db::one("SHOW TABLES LIKE 'iibb_ddjj'"))
            foreach (Db::all('SELECT periodo, impuesto, total_deducciones, saldo_favor_anterior FROM iibb_ddjj WHERE cliente_id=?', [$clienteId]) as $d) $dj[$d['periodo']] = $d;
        $out = [];
        foreach ($av['filas'] as $f) {
            if ($f['periodo'] < $desde || (float)$f['creditos'] <= 0) continue;
            $cred = (float)$f['creditos'];
            $saldo = (float)($f['saldo'] ?? 0);
            $d = $dj[$f['periodo']] ?? null;
            // Los créditos de la cuenta corriente incluyen retenciones, percepciones y saldo a favor: con la DDJJ se separa el pago
            if ($d) {
                $cubierto = min($cred, (float)$d['total_deducciones'] + (float)$d['saldo_favor_anterior']);
                $pago = round($cred - $cubierto, 2);
                $tipo = $pago > 0.5 ? 'pago' : 'cubierto';
            } else {
                $pago = $cred; $cubierto = null; $tipo = 'creditos';
            }
            $e = $emit[$f['periodo']] ?? null;
            if ($tipo === 'cubierto') $cruce = $e && (float)$e['importe'] > 0 ? 'impago' : 'sin_pago';
            else $cruce = !$e ? 'sin_vep' : (($e['importe'] !== null && abs((float)$e['importe'] - $pago) > 1) ? 'difiere' : 'coincide');
            if ($tipo === 'cubierto' && $saldo > 0.5) $cruce = 'impago';
            $out[] = [
                'organismo' => 'ARBA', 'codigo' => 'IIBB_ARBA', 'periodo' => $f['periodo'], 'descripcion' => $f['evento'],
                'fecha' => null, 'fecha_estado' => $av['fecha'], 'comprobante' => $e && !empty($e['nro_vep']) ? 'Boleta ' . $e['nro_vep'] : 'Cuenta corriente',
                'importe' => $tipo === 'cubierto' ? null : $pago, 'tipo' => $tipo, 'cubierto' => $cubierto, 'medio' => null,
                'estado' => null, 'saldo' => $saldo > 0.5 ? $saldo : null,
                'cruce' => $cruce, 'emitido' => $e, 'fuente' => 'Aviso de deudas ARBA al ' . date('d/m/Y', strtotime($av['fecha'])),
            ];
        }
        return $out;
    }

    private static function perDeFecha(?string $f): string
    {
        return $f ? date('Ym', strtotime(substr($f, 0, 10) . ' -1 month')) : '';
    }
}
