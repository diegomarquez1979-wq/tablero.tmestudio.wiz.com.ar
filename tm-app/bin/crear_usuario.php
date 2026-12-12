<?php
// Uso: php bin/crear_usuario.php email@estudio.com "Nombre Apellido" admin
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

use TM\Db;

[$_, $email, $nombre, $rol] = $argv + [null, null, null, 'operador'];
if (!$email || !$nombre) exit("Uso: php bin/crear_usuario.php EMAIL \"NOMBRE\" [admin|operador|lectura]\n");

echo "Contraseña (no se muestra): ";
system('stty -echo');
$pass = trim((string)fgets(STDIN));
system('stty echo');
echo "\n";
if (strlen($pass) < 10) exit("Usá al menos 10 caracteres.\n");

Db::exec('INSERT INTO usuarios (email, nombre, password_hash, rol) VALUES (?,?,?,?)',
    [$email, $nombre, password_hash($pass, PASSWORD_DEFAULT), $rol]);
echo "Usuario creado.\n";
