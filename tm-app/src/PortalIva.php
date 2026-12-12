<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Importación del PDF de la DDJJ de IVA (F.2051) que descarga Portal IVA.
 * Convención de saldo: positivo = a pagar (a favor de ARCA); negativo = saldo técnico a favor del contribuyente.
 */
final class PortalIva
{
    public static function asegurarColumnas(): void
    {
        $cols = array_column(Db::all('SHOW COLUMNS FROM portal_iva_periodos'), 'Field');
        $nuevas = [
            'secuencia'              => 'VARCHAR(20) NULL',
            'secuencia_nro'          => 'INT NOT NULL DEFAULT 0',
            'fecha_presentacion'     => 'DATE NULL',
            'nro_transaccion'        => 'VARCHAR(30) NULL',
            'saldo_tecnico_anterior' => 'DECIMAL(16,2) NULL',
            'saldo_libre_anterior'   => 'DECIMAL(16,2) NULL',
            'retenciones'            => 'DECIMAL(16,2) NULL',
            'saldo_libre'            => 'DECIMAL(16,2) NULL',
            'saldo_a_pagar'          => 'DECIMAL(16,2) NULL',
            'detalle'                => 'TEXT NULL',
        ];
        foreach ($nuevas as $c => $def) {
            if (!in_array($c, $cols, true)) Db::exec("ALTER TABLE portal_iva_periodos ADD COLUMN `$c` $def");
        }
    }

    public static function esDdjj(array $items): bool
    {
        $txt = implode(' ', array_column($items, 't'));
        return str_contains($txt, 'F.2051') || (str_contains($txt, 'IMPUESTO AL VALOR') && str_contains($txt, 'débito fiscal'));
    }

    private static function num(string $v): float
    {
        $neg = str_contains($v, '-');
        $v = preg_replace('/[^\d,]/', '', $v);
        $n = (float)str_replace(',', '.', $v);
        return $neg ? -$n : $n;
    }

    /** Valor ubicado debajo de un rótulo (encabezado del formulario). */
    private static function debajo(array $items, string $rotulo): ?string
    {
        $r = null;
        foreach ($items as $i) if (mb_strtolower($i['t']) === mb_strtolower($rotulo)) { $r = $i; break; }
        if (!$r) return null;
        $mejor = null;
        foreach ($items as $i) {
            if (abs($i['x'] - $r['x']) < 3 && $i['y'] > $r['y'] + 1 && ($mejor === null || $i['y'] < $mejor['y'])) $mejor = $i;
        }
        return $mejor['t'] ?? null;
    }

    /** Lee el PDF y devuelve los datos de la DDJJ. */
    public static function leer(string $pdfBytes): array
    {
        $items = PdfTexto::items($pdfBytes);
        if (!$items || !self::esDdjj($items)) throw new RuntimeException('El PDF no parece una DDJJ de IVA (F.2051) de Portal IVA.');

        $d = [
            'cuit'        => preg_replace('/\D/', '', (string)self::debajo($items, 'CUIT')),
            'denominacion'=> self::debajo($items, 'Denominación'),
            'periodo'     => preg_replace('/\D/', '', (string)self::debajo($items, 'Período')),
            'secuencia'   => self::debajo($items, 'Secuencia') ?? 'Original',
            'fecha'       => self::debajo($items, 'Fecha de Presentación'),
            'transaccion' => self::debajo($items, 'Nro. de Transacción'),
            'debito' => null, 'credito' => null, 'st_anterior' => null, 'saldo' => null,
            'libre_anterior' => null, 'retenciones' => null, 'saldo_libre' => null, 'a_pagar' => null,
            'detalle' => [],
        ];
        if (strlen($d['cuit']) !== 11 || !preg_match('/^\d{6}$/', $d['periodo'])) throw new RuntimeException('No se pudieron leer la CUIT o el período de la DDJJ.');

        // Filas "rótulo .... $ importe": el importe y el rótulo están a la misma altura
        $seccion = '';
        usort($items, fn($a, $b) => [$a['pagina'], $a['y'], $a['x']] <=> [$b['pagina'], $b['y'], $b['x']]);
        foreach ($items as $it) {
            if (preg_match('/^Determinación/u', $it['t'])) { $seccion = $it['t']; continue; }
            if (!preg_match('/^-?\s*\$\s*-?[\d.]+,\d{2}$/', $it['t'])) continue;
            $rot = null;
            foreach ($items as $o) {
                if ($o['pagina'] === $it['pagina'] && abs($o['y'] - $it['y']) < 2 && $o['x'] < $it['x'] - 50 && ($rot === null || $o['x'] < $rot['x'])) $rot = $o;
            }
            if (!$rot) continue;
            $label = $rot['t'];
            $v = self::num($it['t']);
            $d['detalle'][] = ['seccion' => $seccion, 'rotulo' => $label, 'importe' => $v];
            $l = mb_strtolower($label);

            if (str_contains($l, 'débito fiscal del período')) $d['debito'] ??= $v;
            elseif (str_contains($l, 'crédito fiscal del período')) $d['credito'] ??= $v;
            elseif (str_contains($l, 'saldo técnico a favor del contribuyente del período anterior')) $d['st_anterior'] ??= $v;
            elseif (preg_match('/^saldo técnico a favor del contribuyente$/u', $l)) $d['saldo'] ??= -$v;
            elseif (preg_match('/saldo técnico a favor de (arca|afip|la afip)/u', $l)) $d['saldo'] ??= $v;
            elseif (str_contains($l, 'libre disponibilidad del período anterior')) $d['libre_anterior'] ??= $v;
            elseif (str_contains($l, 'retenciones, percepciones')) $d['retenciones'] ??= $v;
            elseif (str_contains($l, 'saldo de libre disponibilidad a favor del contribuyente')) $d['saldo_libre'] ??= $v;
            elseif (preg_match('/(saldo|impuesto).*(a favor de (arca|afip|la afip)|a pagar|a ingresar)/u', $l)) $d['a_pagar'] ??= $v;
        }
        if ($d['debito'] === null && $d['credito'] === null) throw new RuntimeException('No se encontraron débito ni crédito fiscal en el PDF.');
        return $d;
    }

    /** Importa la DDJJ para el cliente. Una rectificativa reemplaza a la original; una original no pisa a una rectificativa. */
    public static function importar(int $clienteId, string $cuitCliente, string $pdfBytes): array
    {
        self::asegurarColumnas();
        $d = self::leer($pdfBytes);
        if ($d['cuit'] !== $cuitCliente) {
            throw new RuntimeException("La DDJJ es de la CUIT {$d['cuit']} ({$d['denominacion']}) y no coincide con el cliente elegido ($cuitCliente). No se importó nada.");
        }
        $seqNro = preg_match('/(\d+)/', (string)$d['secuencia'], $m) ? (int)$m[1] : 0;
        $prev = Db::one('SELECT secuencia_nro FROM portal_iva_periodos WHERE cliente_id=? AND periodo=?', [$clienteId, $d['periodo']]);
        if ($prev && (int)$prev['secuencia_nro'] > $seqNro && !empty($prev['secuencia_nro'])) {
            return $d + ['omitida' => true];
        }
        $fecha = preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', (string)$d['fecha'], $f) ? "$f[3]-$f[2]-$f[1]" : null;
        $estado = $seqNro > 0 ? "Rectificativa $seqNro" : 'Presentada';

        Db::exec('INSERT INTO portal_iva_periodos (cliente_id, periodo, estado, debito, credito, saldo, secuencia, secuencia_nro, fecha_presentacion,
                    nro_transaccion, saldo_tecnico_anterior, saldo_libre_anterior, retenciones, saldo_libre, saldo_a_pagar, detalle)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                  ON DUPLICATE KEY UPDATE estado=VALUES(estado), debito=VALUES(debito), credito=VALUES(credito), saldo=VALUES(saldo),
                    secuencia=VALUES(secuencia), secuencia_nro=VALUES(secuencia_nro), fecha_presentacion=VALUES(fecha_presentacion),
                    nro_transaccion=VALUES(nro_transaccion), saldo_tecnico_anterior=VALUES(saldo_tecnico_anterior),
                    saldo_libre_anterior=VALUES(saldo_libre_anterior), retenciones=VALUES(retenciones), saldo_libre=VALUES(saldo_libre),
                    saldo_a_pagar=VALUES(saldo_a_pagar), detalle=VALUES(detalle)',
            [$clienteId, $d['periodo'], $estado, $d['debito'], $d['credito'], $d['saldo'], $d['secuencia'], $seqNro, $fecha,
             $d['transaccion'], $d['st_anterior'], $d['libre_anterior'], $d['retenciones'], $d['saldo_libre'], $d['a_pagar'],
             json_encode($d['detalle'], JSON_UNESCAPED_UNICODE)]);

        // Seguimiento de vencimientos: la DDJJ queda presentada
        Obligaciones::asegurarTablas();
        Obligaciones::marcar($clienteId, 'IVA', (string)$d['periodo'], $fecha, $d['transaccion'] ?: null, $estado !== 'Presentada' ? $estado : null, null, 'Portal IVA');

        Db::log('portal_iva', $clienteId, true, "DDJJ IVA {$d['periodo']} ($estado) presentada el {$d['fecha']}, transacción {$d['transaccion']}");
        return $d + ['omitida' => false, 'estado' => $estado];
    }
}
