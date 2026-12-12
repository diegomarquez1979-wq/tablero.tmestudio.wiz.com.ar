<?php
// Carga o reemplaza credenciales del estudio, cifradas, en la tabla credenciales.
//
//   Certificado ARCA (para webservices):
//     php bin/cargar_credencial.php certificado_arca homologacion certificado.crt clave_privada.key
//
//   Clave fiscal ARCA (para el robot de SCT / Portal IVA, fase 2) - la pide por teclado:
//     php bin/cargar_credencial.php clave_fiscal_arca produccion
//
//   CIT ARBA - la pide por teclado:
//     php bin/cargar_credencial.php cit_arba produccion
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

use TM\Db;
use TM\Crypto;

[$_, $tipo, $amb] = $argv + [null, null, null];
$tipos = ['certificado_arca', 'clave_fiscal_arca', 'cit_arba'];
if (!in_array($tipo, $tipos, true) || !in_array($amb, ['homologacion', 'produccion'], true)) {
    exit("Uso: php bin/cargar_credencial.php {" . implode('|', $tipos) . "} {homologacion|produccion} [cert.crt clave.key]\n");
}
$cuit = config('cuit_estudio');

if ($tipo === 'certificado_arca') {
    [$crtFile, $keyFile] = [$argv[3] ?? '', $argv[4] ?? ''];
    if (!is_file($crtFile) || !is_file($keyFile)) exit("Indicá el .crt y el .key\n");
    $crt = file_get_contents($crtFile);
    $key = file_get_contents($keyFile);
    $info = openssl_x509_parse($crt);
    if (!$info) exit("El certificado no es un PEM válido\n");
    if (!openssl_x509_check_private_key($crt, $key)) exit("La clave privada no corresponde al certificado\n");
    $vence = date('Y-m-d', $info['validTo_time_t']);
    $secreto = $key;
    $usuario = $info['subject']['CN'] ?? null;
} else {
    $usuario = $cuit;
    echo "Ingresá la clave (no se muestra): ";
    system('stty -echo');
    $secreto = trim((string)fgets(STDIN));
    system('stty echo');
    echo "\n";
    $crt = null;
    $vence = null;
}

Db::exec('REPLACE INTO credenciales (tipo, ambiente, cuit, usuario, secreto_cif, certificado, vence, activo)
          VALUES (?,?,?,?,?,?,?,1)', [$tipo, $amb, $cuit, $usuario, Crypto::encrypt($secreto), $crt, $vence]);

echo "Credencial $tipo ($amb) guardada" . ($vence ? ", vence $vence" : '') . ".\n";
if ($tipo === 'certificado_arca') echo "Recomendado: borrar el archivo .key del disco ahora que quedó cifrado en la base.\n";
