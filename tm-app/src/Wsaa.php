<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Autenticación ante ARCA (WSAA). Firma un TRA con el certificado del estudio
 * y obtiene token+sign para un servicio. Cachea el ticket en la tabla wsaa_tickets.
 */
final class Wsaa
{
    /** @return array{token:string, sign:string} */
    public static function ticket(string $servicio): array
    {
        $amb  = config('ambiente');
        $cuit = config('cuit_estudio');

        $cached = Db::one('SELECT token, sign FROM wsaa_tickets
                           WHERE servicio=? AND ambiente=? AND cuit=? AND expira > (NOW() + INTERVAL 5 MINUTE)',
            [$servicio, $amb, $cuit]);
        if ($cached) return $cached;

        $cred = Crypto::credencial('certificado_arca');   // secreto = clave privada PEM
        $cms  = self::firmarTra($servicio, $cred['certificado'], $cred['secreto']);

        $env = '<?xml version="1.0" encoding="UTF-8"?>'
             . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:wsaa="http://wsaa.view.sua.dvadac.desein.afip.gov">'
             . '<soapenv:Body><wsaa:loginCms><wsaa:in0>' . $cms . '</wsaa:in0></wsaa:loginCms></soapenv:Body></soapenv:Envelope>';

        $xp  = Soap::call(config('arca')[$amb]['wsaa'], $env, false, '');
        $ret = Soap::val($xp, 'loginCmsReturn');
        if (!$ret) throw new RuntimeException('WSAA no devolvió loginCmsReturn');

        $ta = simplexml_load_string($ret);
        $token = (string)$ta->credentials->token;
        $sign  = (string)$ta->credentials->sign;
        $exp   = date('Y-m-d H:i:s', strtotime((string)$ta->header->expirationTime));

        Db::exec('REPLACE INTO wsaa_tickets (servicio, ambiente, cuit, token, sign, expira) VALUES (?,?,?,?,?,?)',
            [$servicio, $amb, $cuit, $token, $sign, $exp]);

        return ['token' => $token, 'sign' => $sign];
    }

    private static function firmarTra(string $servicio, string $certPem, string $keyPem): string
    {
        $tra = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><loginTicketRequest version="1.0"/>');
        $h = $tra->addChild('header');
        $h->addChild('uniqueId', (string)time());
        $h->addChild('generationTime', date('c', time() - 60));
        $h->addChild('expirationTime', date('c', time() + 600));
        $tra->addChild('service', $servicio);

        // openssl_pkcs7_sign trabaja con archivos: usamos temporales y los borramos enseguida
        $in  = tempnam(sys_get_temp_dir(), 'tra');
        $out = tempnam(sys_get_temp_dir(), 'cms');
        try {
            file_put_contents($in, $tra->asXML());
            $ok = openssl_pkcs7_sign($in, $out, $certPem, [$keyPem, ''], [], PKCS7_BINARY | PKCS7_NOATTR);
            if (!$ok) throw new RuntimeException('No se pudo firmar el TRA: ' . openssl_error_string());
            $smime = file_get_contents($out);
        } finally {
            @unlink($in); @unlink($out);
        }
        // Quitar los encabezados S/MIME: queda el CMS en base64
        $partes = preg_split("/\r?\n\r?\n/", $smime, 2);
        return preg_replace('/\s+/', '', $partes[1] ?? '');
    }
}
