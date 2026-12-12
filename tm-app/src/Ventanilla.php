<?php
declare(strict_types=1);

namespace TM;

/**
 * WS "Consumir Comunicaciones de Ventanilla Electrónica" (servicio veconsumerws).
 * Es la fuente de las comunicaciones del Domicilio Fiscal Electrónico.
 *
 * IMPORTANTE: consultarComunicaciones solo LISTA. consumirComunicacion trae el mensaje
 * completo y probablemente la marca como leída ante ARCA. Por eso el proceso automático
 * solo lista, y "consumir" queda como acción manual de un usuario del estudio.
 */
final class Ventanilla
{
    private const SERVICIO = 'veconsumerws';

    private static function auth(string $cuitRepresentada): string
    {
        $t = Wsaa::ticket(self::SERVICIO);
        return '<authRequest>'
             . '<token>' . Soap::esc($t['token']) . '</token>'
             . '<sign>' . Soap::esc($t['sign']) . '</sign>'
             . '<cuitRepresentada>' . Soap::esc($cuitRepresentada) . '</cuitRepresentada>'
             . '</authRequest>';
    }

    private static function envelope(string $metodo, string $inner): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
             . '<soap:Envelope xmlns:soap="http://www.w3.org/2003/05/soap-envelope" '
             . 'xmlns:typ="http://ve.tecno.afip.gov.ar/domain/service/ws/types">'
             . '<soap:Header/><soap:Body><typ:' . $metodo . '>' . $inner . '</typ:' . $metodo . '></soap:Body></soap:Envelope>';
    }

    private static function url(): string
    {
        return config('arca')[config('ambiente')]['ventanilla'];
    }

    /**
     * Lista las comunicaciones de un CUIT representado entre dos fechas (máx. 31 días).
     * @return array<int, array<string, string|null>>
     */
    public static function listar(string $cuit, string $desde, string $hasta): array
    {
        $items = [];
        $pagina = 1;
        do {
            $filtro = '<filter>'
                    . '<fechaDesde>' . $desde . '</fechaDesde>'
                    . '<fechaHasta>' . $hasta . '</fechaHasta>'
                    . '<pagina>' . $pagina . '</pagina>'
                    . '<resultadosPorPagina>100</resultadosPorPagina>'
                    . '</filter>';
            $xp = Soap::call(self::url(), self::envelope('consultarComunicaciones', self::auth($cuit) . $filtro));

            foreach ($xp->query('//*[local-name()="ComunicacionSimplificada"]') as $n) {
                $items[] = [
                    'idComunicacion'        => Soap::val($xp, 'idComunicacion', $n),
                    'fechaPublicacion'      => Soap::val($xp, 'fechaPublicacion', $n),
                    'fechaVencimiento'      => Soap::val($xp, 'fechaVencimiento', $n),
                    'sistemaPublicadorDesc' => Soap::val($xp, 'sistemaPublicadorDesc', $n),
                    'estado'                => Soap::val($xp, 'estado', $n),
                    'estadoDesc'            => Soap::val($xp, 'estadoDesc', $n),
                    'asunto'                => Soap::val($xp, 'asunto', $n),
                    'prioridad'             => Soap::val($xp, 'prioridad', $n),
                    'tieneAdjunto'          => Soap::val($xp, 'tieneAdjunto', $n),
                ];
            }
            $totalPaginas = (int)(Soap::val($xp, 'totalPaginas') ?? 1);
            $pagina++;
        } while ($pagina <= $totalPaginas);

        return $items;
    }

    /** Trae el texto completo de una comunicación (acción manual: puede marcarla como leída). */
    public static function consumir(string $cuit, string $idComunicacion): array
    {
        $inner = self::auth($cuit)
               . '<idComunicacion>' . Soap::esc($idComunicacion) . '</idComunicacion>'
               . '<incluirAdjuntos>false</incluirAdjuntos>';
        $xp = Soap::call(self::url(), self::envelope('consumirComunicacion', $inner));
        return [
            'asunto'  => Soap::val($xp, 'asunto'),
            'mensaje' => Soap::val($xp, 'mensaje') ?? Soap::val($xp, 'Mensaje'),
            'estado'  => Soap::val($xp, 'estado'),
            'estadoDesc' => Soap::val($xp, 'estadoDesc'),
        ];
    }
}
