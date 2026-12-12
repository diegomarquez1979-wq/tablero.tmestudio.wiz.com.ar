<?php
declare(strict_types=1);

namespace TM;

use Throwable;

/**
 * Sincroniza el Domicilio Fiscal Electrónico.
 * Procesa por tandas (los clientes revisados hace más tiempo primero) para no pasar
 * el límite de tiempo de ejecución del hosting cuando se dispara desde el navegador.
 */
final class SyncDfe
{
    /** @return array{lineas: string[], procesados: int, pendientes: int, nuevas: int} */
    public static function run(int $limite = 8): array
    {
        $hasta = date('Y-m-d');
        $desde = date('Y-m-d', strtotime('-' . min(30, (int)(config('dfe_dias_atras') ?? 30)) . ' days'));

        // Clientes no revisados en la última hora, los más atrasados primero
        $clientes = Db::all("
            SELECT c.id, c.cuit, c.razon_social,
                   (SELECT MAX(l.creado) FROM sync_log l WHERE l.cliente_id=c.id AND l.proceso='dfe') AS ultima
            FROM clientes c WHERE c.activo=1
            HAVING ultima IS NULL OR ultima < (NOW() - INTERVAL 1 HOUR)
            ORDER BY ultima IS NOT NULL, ultima");
        $tanda = array_slice($clientes, 0, $limite);

        $lineas = [];
        $nuevasTotal = 0;
        foreach ($tanda as $c) {
            try {
                $items = Ventanilla::listar($c['cuit'], $desde, $hasta);
                $nuevas = 0;
                foreach ($items as $it) {
                    if (!$it['idComunicacion']) continue;
                    $n = Db::exec(
                        'INSERT INTO dfe_comunicaciones
                           (id_comunicacion, cliente_id, fecha_publicacion, fecha_vencimiento, sistema_publicador,
                            estado, estado_desc, asunto, prioridad, tiene_adjunto)
                         VALUES (?,?,?,?,?,?,?,?,?,?)
                         ON DUPLICATE KEY UPDATE estado=VALUES(estado), estado_desc=VALUES(estado_desc)',
                        [
                            $it['idComunicacion'], $c['id'],
                            $it['fechaPublicacion'] ? date('Y-m-d H:i:s', strtotime($it['fechaPublicacion'])) : null,
                            $it['fechaVencimiento'] ? date('Y-m-d H:i:s', strtotime($it['fechaVencimiento'])) : null,
                            $it['sistemaPublicadorDesc'], $it['estado'], $it['estadoDesc'],
                            $it['asunto'], $it['prioridad'],
                            in_array($it['tieneAdjunto'], ['true', '1'], true) ? 1 : 0,
                        ]);
                    if ($n === 1) $nuevas++;
                }
                $nuevasTotal += $nuevas;
                Db::log('dfe', (int)$c['id'], true, count($items) . " comunicaciones, $nuevas nuevas");
                $lineas[] = "{$c['razon_social']}: " . count($items) . " comunicaciones ($nuevas nuevas)";
            } catch (Throwable $e) {
                // Error 105 = el cliente no delegó el servicio en la CUIT del estudio
                Db::log('dfe', (int)$c['id'], false, $e->getMessage());
                $lineas[] = "ERROR {$c['razon_social']}: " . $e->getMessage();
            }
            usleep(300000);
        }

        return [
            'lineas'     => $lineas,
            'procesados' => count($tanda),
            'pendientes' => max(0, count($clientes) - count($tanda)),
            'nuevas'     => $nuevasTotal,
        ];
    }
}
