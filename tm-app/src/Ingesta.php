<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Punto único de entrada de archivos (Drive, y a futuro otras fuentes como Aconpy):
 * identifica el cliente, detecta el tipo de archivo y llama al importador que corresponde.
 */
final class Ingesta
{
    /**
     * CUIT al principio del nombre de alguna carpeta de la ruta, formato "CUIT - Razón social":
     * "27246696409 - DEL CASTILLO, MARIELA / IVA" o "27-24669640-9 - DEL CASTILLO, MARIELA".
     */
    public static function cuitDeCarpeta(string $ruta): ?string
    {
        foreach (explode(' / ', $ruta) as $carpeta) {
            if (!preg_match('/^\s*(\d{2}[-.]?\d{8}[-.]?\d)(?!\d)/u', $carpeta, $m)) continue;
            $d = preg_replace('/\D/', '', $m[1]);
            if (strlen($d) === 11 && Padron::cuitValida($d)) return $d;
        }
        return null;
    }

    /** Razón social que sigue a la CUIT en el nombre de la carpeta ("27246696409 - DEL CASTILLO, MARIELA"). */
    public static function nombreDeCarpeta(string $ruta, string $cuit): string
    {
        foreach (explode(' / ', $ruta) as $carpeta) {
            if (preg_match('/^\s*(\d{2}[-.]?\d{8}[-.]?\d)(?!\d)\s*[-–:]?\s*(.*)$/u', $carpeta, $m) && preg_replace('/\D/', '', $m[1]) === $cuit) {
                return trim($m[2]);
            }
        }
        return '';
    }

    public static function cuitDeNombre(string $nombre): ?string
    {
        if (preg_match_all('/(?<!\d)(\d{11})(?!\d)/', $nombre, $m)) {
            foreach ($m[1] as $c) if (Padron::cuitValida($c)) return $c;
        }
        return null;
    }

    /** @throws ClienteNuevo si la CUIT no está dada de alta */
    /** Aviso de Deudas de ARBA: la CUIT sale del PDF y tiene que coincidir con la carpeta. */
    public static function avisoArba(string $bytes, string $nombre, string $carpeta = ''): array
    {
        $a = Arba::leerAviso($bytes);
        $cuitCarpeta = self::cuitDeCarpeta($carpeta);
        if ($cuitCarpeta && $cuitCarpeta !== $a['cuit']) throw new RuntimeException("El aviso de deudas es de la CUIT {$a['cuit']} pero está en la carpeta de la CUIT $cuitCarpeta.");
        $c = self::cliente($a['cuit'], $cuitCarpeta ? self::nombreDeCarpeta($carpeta, $cuitCarpeta) : '');
        Arba::importarAviso((int)$c['id'], $a, trim($carpeta . ' / ' . $nombre, ' /'));
        $deben = array_filter($a['filas'], fn($f) => (float)$f['saldo'] > 0);
        return ['cliente_id' => (int)$c['id'], 'detalle' => "{$c['razon_social']} · Aviso de deudas ARBA al " . date('d/m/Y', strtotime($a['fecha']))
            . ' · deuda $ ' . number_format((float)$a['total'], 2, ',', '.')
            . ($deben ? ' · adeuda ' . implode(', ', array_map(fn($f) => substr($f['periodo'], 4, 2) . '/' . substr($f['periodo'], 0, 4), $deben)) : ' · sin períodos adeudados')];
    }

    public static function cliente(string $cuit, string $nombre = ''): array
    {
        $c = Db::one('SELECT id, cuit, razon_social, condicion_iva, activo FROM clientes WHERE cuit=?', [$cuit]);
        if (!$c) throw new ClienteNuevo($cuit, $nombre);
        if (!(int)$c['activo']) throw new RuntimeException("La CUIT $cuit está dada de baja en el dashboard: reactivala para importar.");
        return $c;
    }

    /**
     * Procesa un archivo.
     * @return array{cliente_id:int, detalle:string}
     */
    public static function procesar(string $path, string $nombre, string $carpeta = '', ?string $modificado = null): array
    {
        $ext0 = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
        // Consulta de VEPs de ARCA: el nombre trae la CUIT del USUARIO que la bajó (p. ej. el administrador de la relación),
        // no la del contribuyente; cada fila trae su CUIT. Se reconoce por el contenido y no se compara con la carpeta.
        if ($ext0 === 'csv' && Veps::detectar($path)) {
            $r = Veps::importar($path);
            return ['cliente_id' => null, 'detalle' => "Consulta de VEPs · {$r['filas']} VEP ({$r['pagados']} pagados, {$r['nuevos']} nuevos)"
                . ($r['clientes'] ? ' · ' . implode(', ', $r['clientes']) : '')
                . ($r['sin_cliente'] ? ' · CUIT que no son clientes: ' . implode(', ', $r['sin_cliente']) : '')];
        }
        // Detalle de pagos de un plan (MISFACILIDADES-MMAA.pdf): se cruza con el cronograma
        if ($ext0 === 'pdf' && filesize($path) < 5_000_000 && Planes::esPagos($bytesPg = (string)file_get_contents($path))) {
            $d = Planes::leerPagos($bytesPg);
            $c = self::cliente($d['cuit'], $d['nombre']);
            Planes::importarPagos((int)$c['id'], $d, trim($carpeta . ' / ' . $nombre, ' /'), $modificado ? substr($modificado, 0, 10) : null);
            $ok = array_filter($d['pagos'], fn($x) => Planes::pagoOk($x['estado']));
            $sit = current(array_filter(Planes::delCliente((int)$c['id']), fn($x) => $x['nro_plan'] === $d['nro_plan']));
            return ['cliente_id' => (int)$c['id'], 'detalle' => "{$c['razon_social']} · Plan {$d['nro_plan']} · detalle de pagos: " . count($ok) . ' pago(s) por $ ' . number_format(array_sum(array_column($ok, 'total')), 2, ',', '.')
                . ($sit && $sit['sin_cronograma'] ? ' · falta el cronograma de cuotas (MIS_FACILIDADES.pdf)' : '')
                . ($sit && $sit['impagas'] ? ' · cuotas impagas: ' . implode(', ', array_column($sit['impagas'], 'cuota')) : '')];
        }
        // Plan de facilidades de ARCA (Mis Facilidades): la CUIT es la del PDF (puede estar en la carpeta del administrador)
        if ($ext0 === 'pdf' && filesize($path) < 5_000_000 && Planes::es($bytesPl = (string)file_get_contents($path))) {
            $pl = Planes::leer($bytesPl);
            $c = self::cliente($pl['cuit'], $pl['nombre']);
            Planes::importar((int)$c['id'], $pl, trim($carpeta . ' / ' . $nombre, ' /'));
            $sit = Planes::delCliente((int)$c['id']);
            $act = current(array_filter($sit, fn($x) => $x['nro_plan'] === $pl['nro_plan']));
            return ['cliente_id' => (int)$c['id'], 'detalle' => "{$c['razon_social']} · Plan de facilidades {$pl['nro_plan']} · " . count($pl['cuotas']) . ' cuotas · total $ ' . number_format($pl['total'], 2, ',', '.')
                . ($act && $act['proxima'] ? ' · próxima cuota ' . date('d/m/Y', strtotime($act['proxima']['vencimiento'])) : '')];
        }
        // Aviso de Deudas de ARBA (llega como generarAvisoPDFSSO.do o renombrado): se reconoce por el contenido
        if (in_array($ext0, ['pdf', 'do'], true) && filesize($path) < 5_000_000 && Arba::esAviso($head = (string)file_get_contents($path))) {
            return self::avisoArba($head, $nombre, $carpeta);
        }
        // Comprobantes de liquidación del estudio: IMPUESTO-CUIT-DDJJ|VEP-MMAA.pdf
        if (Liquidaciones::nombre($nombre)) return Liquidaciones::procesar($path, $nombre, $carpeta, $modificado);

        Comprobantes::asegurarTablas();
        Sct::asegurarColumnas();
        PortalIva::asegurarColumnas();

        $cuitCarpeta = self::cuitDeCarpeta($carpeta);
        $cuitNombre = self::cuitDeNombre($nombre);
        if ($cuitCarpeta && $cuitNombre && $cuitCarpeta !== $cuitNombre) {
            throw new RuntimeException("El archivo es de la CUIT $cuitNombre pero está en la carpeta de la CUIT $cuitCarpeta.");
        }
        $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
        $nomCarpeta = $cuitCarpeta ? self::nombreDeCarpeta($carpeta, $cuitCarpeta) : '';

        // Excel: comprobantes de ventas/compras exportados de Aconpy
        // Excel viejo (.xls) de ARCA, p. ej. Cuentas Tributarias: se pasa a CSV y sigue como cualquier CSV
        if ($ext === 'xls' || ($ext !== 'xlsx' && Xls::esXls($path))) {
            $tmpCsv = tempnam(sys_get_temp_dir(), 'xls') . '.csv';
            try {
                Xls::aCsv($path, $tmpCsv);
                return self::procesar($tmpCsv, preg_replace('/\.xls$/i', '', $nombre) . '.csv', $carpeta);
            } finally {
                @unlink($tmpCsv);
            }
        }

        if ($ext === 'xlsx') {
            $d = Comprobantes::leerAconpy($path);
            if ($d === null) throw new RuntimeException('Excel no reconocido: por ahora se importan los "Comprobantes de ventas" y "Comprobantes de compras" de Aconpy.');
            $cuit = $cuitCarpeta ?? $cuitNombre ?? $d['cuit'];
            if (!$cuit) throw new RuntimeException('No se pudo identificar el cliente: poné el archivo dentro de la subcarpeta del cliente.');
            if ($d['cuit'] && $d['cuit'] !== $cuit) throw new RuntimeException("El Excel es de la CUIT {$d['cuit']} ({$d['empresa']}) pero está en la carpeta de la CUIT $cuit.");
            $c = self::cliente($cuit, $nomCarpeta ?: $d['empresa']);
            $r = Comprobantes::importarAconpy($c, $d);
            $tipo = $r['origen'] === 'emitido' ? 'ventas' : 'compras';
            return ['cliente_id' => (int)$c['id'], 'detalle' => "{$c['razon_social']} · Aconpy $tipo del " . date('d/m/Y', strtotime($r['desde'])) . ' al ' . date('d/m/Y', strtotime($r['hasta'])) . " · {$r['filas']} comprobantes" . ($r['avisos'] ? ' · ' . implode(' ', $r['avisos']) : '')];
        }

        // PDF: DDJJ de IVA (la CUIT sale del propio PDF)
        if ($ext === 'pdf') {
            $bytes = (string)file_get_contents($path);
            $d = PortalIva::leer($bytes);
            $cuit = $cuitCarpeta ?? $d['cuit'];
            if ($cuit !== $d['cuit']) throw new RuntimeException("La DDJJ es de la CUIT {$d['cuit']} pero está en la carpeta de la CUIT $cuit.");
            $c = self::cliente($cuit, $nomCarpeta);
            $r = PortalIva::importar((int)$c['id'], $c['cuit'], $bytes);
            $per = substr($r['periodo'], 4, 2) . '/' . substr($r['periodo'], 0, 4);
            return ['cliente_id' => (int)$c['id'], 'detalle' => "{$c['razon_social']} · DDJJ IVA $per" . ($r['omitida'] ? ' (omitida: ya hay una rectificativa posterior)' : " ({$r['estado']})")];
        }

        // CSV / ZIP: SCT o Mis Comprobantes
        $partes = [];
        $clienteId = 0;
        foreach (Comprobantes::extraerCsv($path, $nombre) as $csv) {
            // Consulta de VEPs de ARCA: trae la CUIT en cada fila (puede ser de varios clientes)
            if (Veps::detectar($csv)) {
                $r = Veps::importar($csv);
                $partes[] = "Consulta de VEPs · {$r['filas']} VEP ({$r['pagados']} pagados, {$r['nuevos']} nuevos)"
                    . ($r['sin_cliente'] ? ' · CUIT que no son clientes: ' . implode(', ', $r['sin_cliente']) : '');
                continue;
            }
            $sct = Sct::detectar($csv);
            $cuit = $cuitCarpeta ?? $cuitNombre ?? ($sct[0] ?? null);
            if (!$cuit) throw new RuntimeException('No se pudo identificar el cliente: poné el archivo dentro de la subcarpeta del cliente (nombre que empiece con su CUIT).');
            $c = self::cliente($cuit, $nomCarpeta);
            $clienteId = (int)$c['id'];
            if ($sct) {
                // Se pueden dejar todos los archivos en la carpeta: el más nuevo es el vigente y los anteriores quedan como historial (comparativo mes a mes)
                $ult = Db::one('SELECT MAX(fecha) AS f FROM sct_snapshots WHERE cliente_id=?', [$clienteId])['f'] ?? null;
                $r = Sct::importar($clienteId, $c['cuit'], $csv);
                $partes[] = "{$c['razon_social']} · SCT al " . date('d/m/Y', strtotime($r['fecha'])) . ' · total $ ' . number_format($r['total'], 2, ',', '.')
                    . ($ult && $r['fecha'] < $ult ? ' · guardado como historial (el vigente es el del ' . date('d/m/Y', strtotime($ult)) . ')' : '');
            } else {
                $r = Comprobantes::importar($clienteId, $c['cuit'], $csv);
                $partes[] = "{$c['razon_social']} · Mis Comprobantes {$r['origen']}s · {$r['filas']} comprobantes ({$r['nuevos']} nuevos)" . ($r['avisos'] ? ' · ' . implode(' ', $r['avisos']) : '');
            }
        }
        return ['cliente_id' => $clienteId ?: null, 'detalle' => implode(' | ', $partes)];
    }
}
