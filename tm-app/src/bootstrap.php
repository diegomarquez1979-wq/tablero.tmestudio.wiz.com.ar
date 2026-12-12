<?php
declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    $prefix = 'TM\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) require $file;
    }
});

date_default_timezone_set('America/Argentina/Buenos_Aires');

function config(?string $key = null): mixed
{
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/../config/config.php';
        if (!is_file($file)) {
            if (PHP_SAPI !== 'cli') { header('Location: instalar.php'); exit; }
            throw new RuntimeException('Falta app/config/config.php: correr instalar.php');
        }
        $cfg = require $file;
    }
    return $key === null ? $cfg : ($cfg[$key] ?? null);
}

/**
 * Domicilio Fiscal Electrónico: apagado por defecto (las comunicaciones llegan por Aconpy).
 * Para volver a prenderlo: agregar 'modulo_dfe' => true en config/config.php.
 */
/** Monotributistas y consumidores finales no presentan DDJJ de IVA: se ocultan esas secciones. */
function sin_ddjj_iva(array $c): bool
{
    $ci = mb_strtolower((string)($c['condicion_iva'] ?? ''));
    return str_starts_with($ci, 'monotributo') || str_contains($ci, 'consumidor final') || str_contains($ci, 'no alcanzado');
}

function modulo_dfe(): bool
{
    return (bool)(config('modulo_dfe') ?? false);
}
