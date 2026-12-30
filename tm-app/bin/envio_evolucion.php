<?php
// Envía por mail la evolución de facturación a los clientes que lo eligieron en su ficha.
// Todos los lunes: semana anterior. El primer lunes del mes, además, el mes anterior (en el mismo mail).
// Espera a que Mis Comprobantes se haya importado después del domingo; por eso corre de lunes a miércoles
// y cada cliente recibe el mail una sola vez por semana.
// Cron (el servidor está en UTC: 12:05 UTC = 9:05 de Argentina), lunes a miércoles:
//   5 12 * * 1-3  /usr/local/bin/php /home/tmestudi/tm-app/bin/envio_evolucion.php >> /home/tmestudi/tm-evolucion.log 2>&1
// Opciones:
//   --simular            muestra qué mandaría, sin enviar
//   --forzar             reenvía aunque ya se haya mandado ese período
//   --cliente=ID         solo ese cliente
//   --fecha=AAAA-MM-DD   corre como si fuera ese día (toma el lunes de esa semana)
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$o = getopt('', ['simular', 'forzar', 'cliente:', 'fecha:']);
try {
    $hoy = new DateTimeImmutable(isset($o['fecha']) ? (string)$o['fecha'] : 'today');
    if (!isset($o['fecha']) && (int)$hoy->format('N') > 3) {
        echo date('d/m H:i') . " Solo corre de lunes a miércoles: no se envía nada (usá --fecha para probar).\n";
        exit(0);
    }
    $r = TM\EnvioEvolucion::correr($hoy, isset($o['simular']), isset($o['forzar']), isset($o['cliente']) ? (int)$o['cliente'] : null);
    foreach ($r['lineas'] as $l) echo date('d/m H:i:s') . " $l\n";
    $c = $r['cuenta'];
    echo date('d/m H:i:s') . " Listo: {$c['enviado']} enviados, {$c['ya_enviado']} ya enviados, {$c['pendiente']} esperando Mis Comprobantes, {$c['sin_datos']} sin datos, {$c['sin_email']} sin email, {$c['error']} con error"
        . ($c['simulado'] ? ", {$c['simulado']} simulados" : '') . ".\n";
    exit($c['error'] ? 1 : 0);
} catch (Throwable $e) {
    echo date('d/m H:i:s') . ' ERROR ' . $e->getMessage() . "\n";
    TM\Db::log('evolucion', null, false, $e->getMessage());
    exit(1);
}
