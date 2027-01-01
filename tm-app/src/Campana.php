<?php
declare(strict_types=1);

namespace TM;

/**
 * Campanita del estudio: vencimientos del día / vencidos sin cerrar y actividades cerradas por el equipo.
 * (Las novedades del sistema salen de Novedades.)
 */
final class Campana
{
    private static function asegurarColumna(): void
    {
        static $ok = false;
        if ($ok) return;
        if (!Db::one("SHOW COLUMNS FROM usuarios LIKE 'actividad_vista'")) Db::exec('ALTER TABLE usuarios ADD COLUMN actividad_vista DATETIME NULL');
        $ok = true;
    }

    /**
     * Obligaciones y tareas de sueldos sin cerrar que vencen hoy o ya vencieron (mes actual y anterior).
     * @return array{hoy: array, vencidas: array}
     */
    public static function vencimientos(): array
    {
        $hoy = date('Y-m-d');
        $nom = array_column(Db::all("SELECT id, nombre FROM usuarios"), 'nombre', 'id');
        $out = ['hoy' => [], 'vencidas' => []];
        $vistos = [];
        foreach ([new \DateTimeImmutable('first day of last month'), new \DateTimeImmutable('first day of this month')] as $m) {
            $y = (int)$m->format('Y'); $mm = (int)$m->format('n');
            foreach (array_merge(Obligaciones::delMes($y, $mm), Sueldos::delMes($y, $mm)) as $f) {
                $fv = $f['fecha'] ?? null;
                if (!$fv || $fv > $hoy) continue;
                if (in_array($f['estado'] ?? '', ['cumplida', 'programado'], true)) continue;
                $k = $f['id'] . '|' . $f['codigo'] . '|' . $f['periodo'];
                if (isset($vistos[$k])) continue;
                $vistos[$k] = true;
                $uid = $f['liquidador_id'] ?? null;
                $out[$fv === $hoy ? 'hoy' : 'vencidas'][] = [
                    'cliente_id' => (int)$f['id'], 'cliente' => (string)$f['razon_social'],
                    'codigo' => (string)$f['codigo'], 'impuesto' => Obligaciones::corto((string)$f['codigo']),
                    'periodo' => (string)$f['periodo'], 'fecha' => $fv,
                    'responsable' => $uid ? ($nom[$uid] ?? null) : null,
                ];
            }
        }
        usort($out['hoy'], fn($a, $b) => [$a['cliente'], $a['impuesto']] <=> [$b['cliente'], $b['impuesto']]);
        usort($out['vencidas'], fn($a, $b) => [$b['fecha'], $a['cliente']] <=> [$a['fecha'], $b['cliente']]);
        return $out;
    }

    /** Actividades cerradas a mano por el equipo en los últimos días, la más reciente primero. */
    public static function actividad(int $dias = 7, int $max = 40): array
    {
        $r = Db::all("SELECT p.cliente_id, p.codigo, p.periodo, p.fecha, p.registrado, u.nombre AS usuario, c.razon_social AS cliente
            FROM presentaciones p JOIN usuarios u ON u.id=p.usuario_id JOIN clientes c ON c.id=p.cliente_id
            WHERE p.registrado >= ? ORDER BY p.registrado DESC LIMIT " . (int)$max, [date('Y-m-d H:i:s', strtotime("-$dias days"))]);
        foreach ($r as &$x) $x['impuesto'] = Obligaciones::corto((string)$x['codigo']);
        return $r;
    }

    /** Cantidad de actividades de otros usuarios que este usuario todavía no vio. */
    public static function actividadNueva(int $usuarioId, array $act): int
    {
        self::asegurarColumna();
        $u = Db::one('SELECT nombre, actividad_vista FROM usuarios WHERE id=?', [$usuarioId]);
        $desde = (string)($u['actividad_vista'] ?? '');
        return count(array_filter($act, fn($a) => $a['usuario'] !== ($u['nombre'] ?? '') && ($desde === '' || $a['registrado'] > $desde)));
    }

    public static function marcarActividadVista(int $usuarioId): void
    {
        self::asegurarColumna();
        Db::exec('UPDATE usuarios SET actividad_vista=NOW() WHERE id=?', [$usuarioId]);
    }
}
