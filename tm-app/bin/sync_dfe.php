<?php
// Cron de cPanel: /usr/local/bin/php /home/USUARIO/tm-app/bin/sync_dfe.php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
if (!modulo_dfe()) { echo "Módulo DFE apagado (las comunicaciones llegan por Aconpy).\n"; exit(0); }

do {
    $r = TM\SyncDfe::run(20);
    foreach ($r['lineas'] as $l) echo date('H:i:s') . " $l\n";
} while ($r['pendientes'] > 0 && $r['procesados'] > 0);
echo "Listo.\n";
