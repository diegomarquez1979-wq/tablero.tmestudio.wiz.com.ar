<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Ingreso con Google (OAuth 2.0 / OpenID Connect), solo con PHP + cURL.
 * Solo entran emails que existan y estén activos en la tabla usuarios, con método 'google' o 'ambos'.
 */
final class GoogleAuth
{
    private const AUTH_URL  = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const INFO_URL  = 'https://oauth2.googleapis.com/tokeninfo';

    public static function asegurarTablas(): void
    {
        Db::exec("CREATE TABLE IF NOT EXISTS ajustes (
            clave VARCHAR(60) PRIMARY KEY,
            valor TEXT NULL,
            valor_cif BLOB NULL,
            actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $cols = array_column(Db::all('SHOW COLUMNS FROM usuarios'), 'Field');
        if (!in_array('metodo_ingreso', $cols, true)) {
            Db::exec("ALTER TABLE usuarios ADD COLUMN metodo_ingreso ENUM('password','google','ambos') NOT NULL DEFAULT 'ambos'");
        }
    }

    public static function redirectUri(): string
    {
        return 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/login-google.php';
    }

    public static function configurado(): bool
    {
        try {
            $r = Db::one("SELECT valor FROM ajustes WHERE clave='google_client_id'");
            $s = Db::one("SELECT valor_cif FROM ajustes WHERE clave='google_client_secret'");
            return !empty($r['valor']) && !empty($s['valor_cif']);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function guardarCredenciales(string $clientId, ?string $secret): void
    {
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('google_client_id', ?)", [trim($clientId)]);
        if ($secret !== null && trim($secret) !== '') {
            Db::exec("REPLACE INTO ajustes (clave, valor_cif) VALUES ('google_client_secret', ?)", [Crypto::encrypt(trim($secret))]);
        }
    }

    public static function clientId(): string
    {
        return (string)(Db::one("SELECT valor FROM ajustes WHERE clave='google_client_id'")['valor'] ?? '');
    }

    private static function clientSecret(): string
    {
        $r = Db::one("SELECT valor_cif FROM ajustes WHERE clave='google_client_secret'");
        if (empty($r['valor_cif'])) throw new RuntimeException('Falta configurar el Client Secret de Google.');
        return Crypto::decrypt($r['valor_cif']);
    }

    /** URL a la que se manda al usuario para elegir su cuenta de Google. */
    public static function urlIngreso(string $state, string $nonce): string
    {
        return self::AUTH_URL . '?' . http_build_query([
            'client_id'     => self::clientId(),
            'redirect_uri'  => self::redirectUri(),
            'response_type' => 'code',
            'scope'         => 'openid email profile',
            'state'         => $state,
            'nonce'         => $nonce,
            'prompt'        => 'select_account',
        ]);
    }

    private static function post(string $url, array $data, bool $get = false): array
    {
        $ch = curl_init($get ? $url . '?' . http_build_query($data) : $url);
        curl_setopt_array($ch, $get ? [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true,
        ] : [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) throw new RuntimeException("No se pudo conectar con Google: $err");
        $j = json_decode($body, true);
        if (!is_array($j)) throw new RuntimeException('Respuesta inválida de Google.');
        return $j;
    }

    /**
     * Cambia el código por el id_token y lo valida con Google.
     * @return array{email:string, nombre:?string}
     */
    public static function validarCodigo(string $code, string $nonceEsperado): array
    {
        $tok = self::post(self::TOKEN_URL, [
            'code' => $code, 'client_id' => self::clientId(), 'client_secret' => self::clientSecret(),
            'redirect_uri' => self::redirectUri(), 'grant_type' => 'authorization_code',
        ]);
        if (empty($tok['id_token'])) throw new RuntimeException('Google no devolvió el token: ' . ($tok['error_description'] ?? $tok['error'] ?? 'error desconocido'));

        // Validación del id_token por el endpoint oficial de Google (verifica firma y vencimiento)
        $info = self::post(self::INFO_URL, ['id_token' => $tok['id_token']], true);
        if (isset($info['error_description']) || isset($info['error'])) throw new RuntimeException('Token rechazado por Google.');
        if (($info['aud'] ?? '') !== self::clientId()) throw new RuntimeException('Token emitido para otra aplicación.');
        if (!in_array($info['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)) throw new RuntimeException('Emisor del token inválido.');
        if ((int)($info['exp'] ?? 0) < time()) throw new RuntimeException('Token vencido.');
        if (($info['nonce'] ?? '') !== $nonceEsperado) throw new RuntimeException('Token reutilizado o inválido.');
        if (($info['email_verified'] ?? '') !== 'true' && ($info['email_verified'] ?? null) !== true) throw new RuntimeException('El email de Google no está verificado.');

        return ['email' => strtolower((string)$info['email']), 'nombre' => $info['name'] ?? null];
    }
}
