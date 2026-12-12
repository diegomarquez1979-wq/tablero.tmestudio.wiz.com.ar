<?php
// Ubica la carpeta privada tm-app (fuera de public_html) y define TM_APP.
// Busca: /home/USUARIO/tm-app (recomendado). Si el sitio está en una subcarpeta, sube niveles hasta encontrarla.
if (!defined('TM_APP')) {
    $dir = __DIR__;
    $found = null;
    for ($i = 0; $i < 4; $i++) {
        $dir = dirname($dir);
        if (is_file("$dir/tm-app/src/bootstrap.php")) { $found = "$dir/tm-app"; break; }
    }
    if (!$found) {
        http_response_code(500);
        exit('No se encuentra la carpeta tm-app. Debe estar al lado de public_html (en /home/USUARIO/tm-app).');
    }
    define('TM_APP', $found);
}
// Sin configuración todavía: mandar al instalador
if (!is_file(TM_APP . '/config/config.php') && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'instalar.php') {
    header('Location: instalar.php');
    exit;
}
