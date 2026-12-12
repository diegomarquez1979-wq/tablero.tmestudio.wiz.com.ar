<?php
// Revisa la carpeta de Drive e importa los archivos nuevos.
// Cron sugerido (cada hora en días hábiles):
//   0 8-20 * * 1-5  /usr/local/bin/php /home/USUARIO/tm-app/bin/sync_drive.php >> /home/USUARIO/tm-drive.log 2>&1
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

try {
    do {
        $r = TM\Drive::sincronizar(50);
        foreach ($r['lineas'] as $l) echo date('H:i:s') . " $l\n";
    } while ($r['pendientes'] > 0);
    echo date('H:i:s') . " Listo.\n";
} catch (Throwable $e) {
    echo date('H:i:s') . ' ERROR ' . $e->getMessage() . "\n";
    TM\Db::log('drive', null, false, $e->getMessage());
    exit(1);
}
