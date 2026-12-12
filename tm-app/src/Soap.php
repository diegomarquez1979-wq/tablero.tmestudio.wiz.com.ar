<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;
use DOMDocument;
use DOMXPath;

/**
 * Cliente SOAP mínimo con cURL (no requiere la extensión ext-soap).
 * Devuelve el XML de respuesta como DOMXPath para leer campos sin depender de prefijos.
 */
final class Soap
{
    public static function call(string $url, string $envelope, bool $soap12 = true, string $action = ''): DOMXPath
    {
        $headers = $soap12
            ? ['Content-Type: application/soap+xml; charset=utf-8' . ($action ? "; action=\"$action\"" : '')]
            : ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "' . $action . '"'];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $envelope,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($body === false) throw new RuntimeException("Error de conexión con $url: $err");

        // Respuestas MTOM vienen como multipart: nos quedamos con la parte XML
        if (!str_starts_with(ltrim($body), '<')) {
            if (preg_match('/(<\?xml.*?<\/[^>]*Envelope>)/s', $body, $m)) $body = $m[1];
        }

        $dom = new DOMDocument();
        if (!@$dom->loadXML($body)) throw new RuntimeException("Respuesta no XML (HTTP $http): " . substr($body, 0, 500));
        $xp = new DOMXPath($dom);

        $fault = $xp->query('//*[local-name()="Fault"]');
        if ($fault->length) {
            throw new RuntimeException('SOAP Fault: ' . trim(preg_replace('/\s+/', ' ', $fault->item(0)->textContent)));
        }
        return $xp;
    }

    /** Texto del primer nodo con ese nombre local (o null). */
    public static function val(DOMXPath $xp, string $name, ?\DOMNode $ctx = null): ?string
    {
        $n = $xp->query('.//*[local-name()="' . $name . '"]', $ctx ?? $xp->document->documentElement);
        return $n->length ? trim($n->item(0)->textContent) : null;
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
