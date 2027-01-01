<?php
declare(strict_types=1);

namespace TM;

/** Links para compartir por WhatsApp (firmados y con vencimiento; los abre compartido.php sin ingresar al portal). */
final class Compartir
{
    public const DIAS = 30;

    /**
     * Resumen impositivo de un período (AAAAMM de la liquidación): link al PDF, mensaje y vencimiento.
     * @return array{link:string, mensaje:string, texto:string, vence:int}
     */
    public static function resumen(int $cid, string $periodo): array
    {
        $host = 'https://' . (($_SERVER['HTTP_HOST'] ?? '') ?: 'clientes.tmestudio.com.ar');
        $vence = time() + self::DIAS * 86400;   // exacto al segundo: cada link es distinto y WhatsApp no reusa una vista previa vieja;
        $link = $host . '/compartido.php?' . http_build_query(['c' => $cid, 'p' => $periodo, 'v' => $vence, 't' => Crypto::firmar("resumen|$cid|$periodo|$vence")]);
        $rs = (string)(Db::one('SELECT razon_social FROM clientes WHERE id=?', [$cid])['razon_social'] ?? '');
        $texto = 'Hola ' . EnvioEvolucion::nombre($rs) . ', te compartimos tu resumen impositivo de cierre de ' . mb_strtolower(Resumen::mesCierre($periodo)) . '.';
        $mensaje = $texto . ' Lo podés ver acá: ' . $link . ' válido hasta el ' . date('d/m/Y', $vence) . '. También lo tenés en tu portal: ' . $host . '/';
        return ['link' => $link, 'mensaje' => $mensaje, 'texto' => $texto, 'vence' => $vence];
    }

    /** Parámetros de la evolución de facturación que viajan en el link (codificados y firmados). */
    private const EVO_CLAVES = ['vista', 'medida', 'serie', 'mes', 'desde', 'hasta', 'agrupar'];

    public static function codificarEvo(array $p): string
    {
        return rtrim(strtr(base64_encode(json_encode(array_intersect_key($p, array_flip(self::EVO_CLAVES)))), '+/', '-_'), '=');
    }

    public static function decodificarEvo(string $q): array
    {
        $j = json_decode((string)base64_decode(strtr($q, '-_', '+/')), true);
        return is_array($j) ? array_intersect_key($j, array_flip(self::EVO_CLAVES)) : [];
    }

    /**
     * Evolución de facturación con los filtros de la pantalla: link al PDF, mensaje y vencimiento.
     * @return array{link:string, mensaje:string, texto:string, vence:int}
     */
    public static function evolucion(int $cid, array $p, string $periodo): array
    {
        $host = 'https://' . (($_SERVER['HTTP_HOST'] ?? '') ?: 'clientes.tmestudio.com.ar');
        $vence = time() + self::DIAS * 86400;   // exacto al segundo: cada link es distinto y WhatsApp no reusa una vista previa vieja;
        $q = self::codificarEvo($p);
        $link = $host . '/compartido.php?' . http_build_query(['k' => 'evo', 'c' => $cid, 'q' => $q, 'v' => $vence, 't' => Crypto::firmar("evo|$cid|$q|$vence")]);
        $rs = (string)(Db::one('SELECT razon_social FROM clientes WHERE id=?', [$cid])['razon_social'] ?? '');
        $texto = 'Hola ' . EnvioEvolucion::nombre($rs) . ', te compartimos la evolución de tu facturación ' . $periodo . '.';
        $mensaje = $texto . ' La podés ver acá: ' . $link . ' válido hasta el ' . date('d/m/Y', $vence) . '. También está disponible en tu portal: ' . $host . '/';
        return ['link' => $link, 'mensaje' => $mensaje, 'texto' => $texto, 'vence' => $vence];
    }

    /**
     * Evolución semanal (lo mismo que el mail de los lunes): mensaje de WhatsApp con las cifras y link a la versión web.
     * @return array{link:string, mensaje:string, vence:int}|null  null si no hay datos
     */
    public static function semanal(array $c, \DateTimeImmutable $hoy): ?array
    {
        $r = EnvioEvolucion::armar($c, $hoy);
        if (($r['estado'] ?? '') !== 'armado') return null;
        $cid = (int)$c['id'];
        $f = $hoy->modify('monday this week')->format('Y-m-d');
        $host = 'https://' . (($_SERVER['HTTP_HOST'] ?? '') ?: 'clientes.tmestudio.com.ar');
        $vence = time() + self::DIAS * 86400;
        $link = $host . '/compartido.php?' . http_build_query(['k' => 'sem', 'c' => $cid, 'f' => $f, 'v' => $vence, 't' => Crypto::firmar("sem|$cid|$f|$vence")]);
        $per = EnvioEvolucion::periodos($hoy);
        $mensaje = 'Hola ' . EnvioEvolucion::nombre((string)$c['razon_social']) . ', te compartimos la evolución de tu facturación de la ' . $per['titulo'] . '. La podés ver acá: ' . $link . ' válido hasta el ' . date('d/m/Y', $vence) . '. También está disponible en tu portal: ' . $host . '/';
        return ['link' => $link, 'mensaje' => $mensaje, 'vence' => $vence];
    }

    public static function urlApp(string $mensaje): string { return 'whatsapp://send?text=' . rawurlencode($mensaje); }
    public static function urlWeb(string $mensaje): string { return 'https://web.whatsapp.com/send?text=' . rawurlencode($mensaje); }

    /** Ícono de WhatsApp (SVG en línea). */
    public const ICONO = '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" style="color:#1f9d55"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2c-1.5 0-3-.4-4.3-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.3-.4.3-.4.7-1.4.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.7 11.8 11.8 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.1-1.2l-.4-.2z"/></svg>';

    /** CSS del menú desplegable (una vez por página). */
    public const CSS = '<style>
      .wa-menu { position:relative; display:inline-block } .wa-menu summary { list-style:none; cursor:pointer; display:inline-flex; align-items:center; gap:6px } .wa-menu summary::-webkit-details-marker { display:none }
      .wa-op { position:absolute; right:0; top:calc(100% + 6px); z-index:30; width:320px; background:#fff; border:1px solid var(--line); border-radius:10px; box-shadow:0 10px 28px rgba(16,24,40,.16); padding:6px; text-align:left }
      .wa-op a, .wa-op button { display:block; width:100%; text-align:left; background:none; border:0; border-radius:7px; padding:9px 10px; color:var(--tx); text-decoration:none; cursor:pointer; height:auto; min-height:0; font:inherit }
      .wa-op a:hover, .wa-op button:hover { background:#f3f7f4 }
      .wa-op b { display:block; font-size:14px } .wa-op span { display:block; font-size:12px; color:var(--mut); font-weight:400; white-space:normal; margin-top:2px }
    </style>';
}
