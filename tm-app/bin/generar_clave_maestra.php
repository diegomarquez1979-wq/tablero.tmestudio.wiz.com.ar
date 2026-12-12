<?php
// Uso: php bin/generar_clave_maestra.php /etc/tm-dashboard/master.key
// Se corre UNA sola vez. Si se pierde este archivo, no se pueden descifrar las credenciales guardadas.
declare(strict_types=1);

$dest = $argv[1] ?? null;
if (!$dest) exit("Uso: php bin/generar_clave_maestra.php RUTA_ARCHIVO\n");
if (file_exists($dest)) exit("Ya existe $dest. No se sobreescribe.\n");

$dir = dirname($dest);
if (!is_dir($dir) && !mkdir($dir, 0700, true)) exit("No se pudo crear $dir\n");

require __DIR__ . '/../src/Crypto.php';
file_put_contents($dest, TM\Crypto::nuevaClaveMaestra() . "\n");
chmod($dest, 0400);
echo "Clave maestra creada en $dest (permisos 0400). Guardá una copia offline en lugar seguro.\n";
