<?php
// Lo genera instalar.php como config.php. Este archivo es solo de referencia.
return [
    'db' => [
        'dsn'  => 'mysql:host=localhost;dbname=USUARIO_tm;charset=utf8mb4',
        'user' => 'USUARIO_tm',
        'pass' => 'CAMBIAR',
    ],

    // La clave maestra queda en tm-app/private/, fuera de public_html (no accesible por web).
    'master_key_file' => __DIR__ . '/../private/master.key',

    'ambiente' => 'homologacion',
    'cuit_estudio' => '20XXXXXXXXX',

    'arca' => [
        'homologacion' => [
            'wsaa'       => 'https://wsaahomo.afip.gov.ar/ws/services/LoginCms',
            'ventanilla' => 'https://stable-middleware-tecno-ext.afip.gob.ar/ve-ws/services/veconsumer',
        ],
        'produccion' => [
            'wsaa'       => 'https://wsaa.afip.gov.ar/ws/services/LoginCms',
            'ventanilla' => 'https://infraestructura.afip.gob.ar/ve-ws/services/veconsumer',
        ],
    ],

    'dfe_dias_atras' => 30,
];
