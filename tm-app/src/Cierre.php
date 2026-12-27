<?php
declare(strict_types=1);

namespace TM;

/**
 * Cierre del mes: para cada cliente, si ya está todo liquidado y si los archivos que verifican los pagos
 * (Cuentas Tributarias y aviso de deudas de ARBA) se bajaron después del último vencimiento. Con eso se decide
 * a quién mandarle el resumen impositivo de cierre.
 */
final class Cierre
{
    /** Período liquidado (AAAAMM) del resumen de cierre de un mes de vencimientos. */
    public static function periodo(int $anio, int $mes): string
    {
        return (new \DateTimeImmutable(sprintf('%04d-%02d-01', $anio, $mes)))->modify('-1 month')->format('Ym');
    }

    /** Marcas por cliente: no se baja Cuentas Tributarias / aviso de deudas de ARBA (no se controla en el cierre). */
    public static function asegurarTablas(): void
    {
        if (!Db::one("SHOW COLUMNS FROM clientes LIKE 'cierre_sin_sct'"))
            Db::exec('ALTER TABLE clientes ADD COLUMN cierre_sin_sct TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN cierre_sin_arba TINYINT(1) NOT NULL DEFAULT 0');
    }

    /** Marca o desmarca que a un cliente no se le actualiza Cuentas Tributarias ('sct') o el aviso de ARBA ('arba'). */
    public static function marcarSinControl(int $clienteId, string $que, bool $sin): void
    {
        self::asegurarTablas();
        $col = ['sct' => 'cierre_sin_sct', 'arba' => 'cierre_sin_arba'][$que] ?? null;
        if ($col) Db::exec("UPDATE clientes SET $col=? WHERE id=?", [$sin ? 1 : 0, $clienteId]);
    }

    /** @return array<int, array> una fila por cliente activo con impuestos */
    public static function estado(int $anio, int $mes): array
    {
        $per = self::periodo($anio, $mes);
        $porCli = [];
        foreach (Obligaciones::delMes($anio, $mes) as $o) $porCli[(int)$o['id']][] = $o;
        $hoy = date('Y-m-d');
        $out = [];
        self::asegurarTablas();
        foreach (Db::all('SELECT id, cuit, razon_social, cierre_sin_sct, cierre_sin_arba FROM clientes WHERE activo=1 ORDER BY razon_social') as $c) {
            $sinSct = (bool)$c['cierre_sin_sct']; $sinArba = (bool)$c['cierre_sin_arba'];
            unset($c['cierre_sin_sct'], $c['cierre_sin_arba']);
            $id = (int)$c['id'];
            $obl = $porCli[$id] ?? [];
            if (!$obl) continue;
            $total = count($obl); $liq = 0; $faltan = [];
            $aVerif = 0; $verif = 0; $impagos = 0;
            $ultArca = null; $ultArba = null;
            foreach ($obl as $o) {
                $hecha = in_array($o['estado'], ['cumplida', 'programado'], true);
                if ($hecha) $liq++; else $faltan[] = Obligaciones::corto($o['codigo']);
                $org = Obligaciones::catalogo()[$o['codigo']][1] ?? 'ARCA';
                if ($o['fecha']) {
                    if ($org === 'ARCA') $ultArca = max($ultArca ?? '', $o['fecha']);
                    if ($org === 'ARBA') $ultArba = max($ultArba ?? '', $o['fecha']);
                }
                if ($o['importe'] !== null && (float)$o['importe'] > 0 && $o['estado'] !== 'programado') {
                    $aVerif++;
                    if ($o['verif']) $verif++;
                    if ($o['verif'] === 'impago') $impagos++;
                }
            }
            $sct = Db::one('SELECT MAX(fecha) AS f FROM sct_snapshots WHERE cliente_id=?', [$id])['f'] ?? null;
            $arba = $ultArba ? (Db::one('SELECT MAX(fecha) AS f FROM arba_aviso WHERE cliente_id=?', [$id])['f'] ?? null) : null;
            $sctOk = $sinSct || !$ultArca || ($sct && $sct > $ultArca);
            $arbaOk = $sinArba || !$ultArba || ($arba && $arba > $ultArba);
            $mails = Acceso::emailsReporte($id);
            $env = Db::one("SELECT creado, detalle FROM sync_log WHERE proceso='reporte_cierre' AND ok=1 AND cliente_id=? AND detalle LIKE ? ORDER BY id DESC LIMIT 1", [$id, $per . '%']);
            $out[] = $c + [
                'total' => $total, 'liquidadas' => $liq, 'faltan' => $faltan,
                'a_verificar' => $aVerif, 'verificados' => $verif, 'impagos' => $impagos,
                'ult_arca' => $ultArca, 'sct' => $sct, 'sct_ok' => $sctOk, 'sin_sct' => $sinSct,
                'ult_arba' => $ultArba, 'arba' => $arba, 'arba_ok' => $arbaOk, 'sin_arba' => $sinArba,
                'emails' => $mails,
                'enviado' => $env['creado'] ?? null,
                'listo' => $liq === $total && $mails !== [],
                'vencido_todo' => (!$ultArca || $ultArca < $hoy) && (!$ultArba || $ultArba < $hoy),
            ];
        }
        return $out;
    }

    public static function mensajePorDefecto(string $mesCierre): string
    {
        return "Hola,\n\nTe enviamos tu resumen impositivo de cierre de " . mb_strtolower($mesCierre) . ".\n\n"
            . 'También lo podés ver en tu portal: https://' . (($_SERVER['HTTP_HOST'] ?? '') ?: 'clientes.tmestudio.com.ar') . "/\n\nCualquier consulta, estamos a disposición.\n\nSaludos,\nTablado Marquez · Estudio Contable";
    }

    /** Manda el resumen de cierre a un cliente. Devuelve los destinatarios. */
    public static function enviar(int $clienteId, string $periodo, string $mensaje, string $usuario): array
    {
        $mails = Acceso::emailsReporte($clienteId);
        if (!$mails) throw new \RuntimeException('El cliente no tiene email.');
        $rep = ResumenPdf::generar($clienteId, $periodo);
        $asunto = 'Resumen impositivo · cierre de ' . Resumen::mesCierre($periodo) . ' - ' . $rep['cliente']['razon_social'];
        try {
            Reporte::enviar($rep, implode(', ', $mails), Correo::remitente(), $mensaje, $asunto);
        } catch (\Throwable $e) {
            Db::log('reporte_cierre', $clienteId, false, $periodo . ' · ' . $e->getMessage());
            throw $e;
        }
        Db::log('reporte_cierre', $clienteId, true, $periodo . ' · enviado a ' . implode(', ', $mails) . ' por ' . $usuario);
        return $mails;
    }
}
