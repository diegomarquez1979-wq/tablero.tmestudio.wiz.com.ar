<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Cifrado simétrico con OpenSSL AES-256-GCM (autenticado).
 * Formato guardado: "v2" + IV (12 bytes) + TAG (16 bytes) + texto cifrado.
 * La clave maestra (32 bytes en hex) vive en un archivo fuera de la base y de public_html:
 * si alguien se lleva un backup de la base, las claves y la clave privada del certificado siguen cifradas.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'v2';
    private static ?string $key = null;

    /** Genera una clave maestra nueva (hex de 64 caracteres). */
    public static function nuevaClaveMaestra(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function setKeyHex(string $hex): void
    {
        $k = @hex2bin(trim($hex));
        if ($k === false || strlen($k) !== 32) throw new RuntimeException('Clave maestra inválida');
        self::$key = $k;
    }

    private static function key(): string
    {
        if (self::$key === null) {
            $file = config('master_key_file');
            if (!is_readable($file)) throw new RuntimeException("No se puede leer la clave maestra: $file");
            self::setKeyHex(file_get_contents($file));
        }
        return self::$key;
    }

    /** Firma corta (HMAC con la clave maestra) para links públicos que vencen, p. ej. el PDF compartido por WhatsApp. */
    public static function firmar(string $dato): string
    {
        return substr(rtrim(strtr(base64_encode(hash_hmac('sha256', $dato, self::key(), true)), '+/', '-_'), '='), 0, 32);
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) throw new RuntimeException('No se pudo cifrar: ' . openssl_error_string());
        return self::PREFIX . $iv . $tag . $cipher;
    }

    public static function decrypt(string $blob): string
    {
        if (!str_starts_with($blob, self::PREFIX) || strlen($blob) < 30) {
            throw new RuntimeException('Dato cifrado con formato desconocido');
        }
        $iv = substr($blob, 2, 12);
        $tag = substr($blob, 14, 16);
        $cipher = substr($blob, 30);
        $plain = openssl_decrypt($cipher, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) throw new RuntimeException('No se pudo descifrar (clave maestra incorrecta o dato alterado)');
        return $plain;
    }

    /** Busca una credencial activa del estudio y devuelve el secreto descifrado + datos. */
    public static function credencial(string $tipo, ?string $ambiente = null): array
    {
        $ambiente ??= config('ambiente');
        $row = Db::one('SELECT * FROM credenciales WHERE tipo=? AND ambiente=? AND cuit=? AND activo=1',
            [$tipo, $ambiente, config('cuit_estudio')]);
        if (!$row) throw new RuntimeException("No hay credencial '$tipo' ($ambiente) para la CUIT del estudio");
        $row['secreto'] = self::decrypt($row['secreto_cif']);
        unset($row['secreto_cif']);
        return $row;
    }
}
