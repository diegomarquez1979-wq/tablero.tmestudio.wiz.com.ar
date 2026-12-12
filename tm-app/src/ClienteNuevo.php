<?php
declare(strict_types=1);

namespace TM;

/** Se encontró un archivo de una CUIT que todavía no es cliente: hay que darla de alta y reintentar. */
final class ClienteNuevo extends \RuntimeException
{
    public function __construct(public readonly string $cuit, public readonly string $nombre = '')
    {
        parent::__construct("La CUIT $cuit todavía no es cliente del dashboard" . ($nombre !== '' ? " ($nombre)" : '') . ': dalo de alta para continuar la importación.');
    }
}
