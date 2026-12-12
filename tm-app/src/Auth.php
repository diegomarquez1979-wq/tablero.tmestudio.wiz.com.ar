<?php
declare(strict_types=1);

namespace TM;

/**
 * Login: contraseña, Google o link por mail (clientes).
 * Los usuarios con rol "cliente" solo pueden ver su propia ficha y descargar su reporte.
 */
final class Auth
{
    /** Páginas que puede abrir un usuario cliente. */
    private const PAGINAS_CLIENTE = ['panel.php', 'cliente.php', 'facturacion.php', 'resumen.php', 'reporte.php', 'logout.php'];

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            // Lax (no Strict): la vuelta desde Google y los links por mail son navegaciones entre sitios
            session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']), 'samesite' => 'Lax']);
            session_start();
        }
    }

    public static function login(string $email, string $password): bool
    {
        self::start();
        $u = Db::one('SELECT * FROM usuarios WHERE LOWER(email)=? AND activo=1', [strtolower(trim($email))]);
        $metodo = $u['metodo_ingreso'] ?? 'ambos';
        if (!$u || $metodo === 'google' || !password_verify($password, $u['password_hash'])) {
            usleep(400000); // frena intentos de fuerza bruta
            return false;
        }
        self::iniciarSesion($u);
        return true;
    }

    /** Ingreso con un email ya validado por Google. */
    public static function loginGoogle(string $email): bool
    {
        self::start();
        $u = Db::one('SELECT * FROM usuarios WHERE LOWER(email)=? AND activo=1', [strtolower($email)]);
        if (!$u || ($u['metodo_ingreso'] ?? 'ambos') === 'password') return false;
        self::iniciarSesion($u);
        return true;
    }

    /** Ingreso por link de un solo uso (ya validado). */
    public static function loginUsuarioId(int $id): bool
    {
        self::start();
        $u = Db::one('SELECT * FROM usuarios WHERE id=? AND activo=1', [$id]);
        if (!$u) return false;
        self::iniciarSesion($u);
        return true;
    }

    private static function iniciarSesion(array $u): void
    {
        session_regenerate_id(true);
        $_SESSION['uid']  = (int)$u['id'];
        $_SESSION['rol']  = $u['rol'];
        $_SESSION['nombre'] = $u['nombre'];
        $_SESSION['cliente_id'] = isset($u['cliente_id']) ? (int)$u['cliente_id'] : null;
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        Db::exec('UPDATE usuarios SET ultimo_login=NOW() WHERE id=?', [$u['id']]);
    }

    public static function require(): array
    {
        self::start();
        if (empty($_SESSION['uid'])) { header('Location: login.php'); exit; }

        if (($_SESSION['rol'] ?? '') === 'cliente') {
            $pagina = basename($_SERVER['SCRIPT_NAME'] ?? '');
            if (empty($_SESSION['cliente_id'])) { self::logout(); header('Location: login.php'); exit; }
            if (!in_array($pagina, self::PAGINAS_CLIENTE, true)) {
                header('Location: panel.php');
                exit;
            }
        }
        return $_SESSION;
    }

    public static function esCliente(array $s): bool
    {
        return ($s['rol'] ?? '') === 'cliente';
    }

    public static function checkCsrf(): void
    {
        if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(400); exit('CSRF inválido'); }
    }

    public static function logout(): void
    {
        self::start();
        $_SESSION = [];
        session_destroy();
    }
}
