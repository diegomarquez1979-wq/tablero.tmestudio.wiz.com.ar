<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Acceso de clientes al portal (solo lectura de su propia situación fiscal).
 * El email del cliente sirve para ingresar (link por mail o Google si es Gmail) y para recibir reportes.
 */
final class Acceso
{
    public const ROLES_EDITAN = ['admin', 'operador'];

    public static function asegurarTablas(): void
    {
        GoogleAuth::asegurarTablas();
        $rol = Db::one("SHOW COLUMNS FROM usuarios LIKE 'rol'");
        if ($rol && !str_contains((string)$rol['Type'], "'cliente'")) {
            Db::exec("ALTER TABLE usuarios MODIFY rol ENUM('admin','operador','lectura','cliente') NOT NULL DEFAULT 'operador'");
        }
        $cols = array_column(Db::all('SHOW COLUMNS FROM usuarios'), 'Field');
        if (!in_array('cliente_id', $cols, true)) {
            Db::exec('ALTER TABLE usuarios ADD COLUMN cliente_id INT NULL, ADD KEY ix_cliente (cliente_id)');
        }
        Db::exec("CREATE TABLE IF NOT EXISTS cliente_vinculos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sociedad_id INT NOT NULL,
            persona_id INT NOT NULL,
            rol VARCHAR(40) NOT NULL DEFAULT 'Administrador',
            acceso TINYINT(1) NOT NULL DEFAULT 1,
            creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_vinculo (sociedad_id, persona_id, rol),
            KEY ix_persona (persona_id),
            FOREIGN KEY (sociedad_id) REFERENCES clientes(id),
            FOREIGN KEY (persona_id) REFERENCES clientes(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::exec("CREATE TABLE IF NOT EXISTS login_tokens (
            token_hash CHAR(64) PRIMARY KEY,
            usuario_id INT NOT NULL,
            expira DATETIME NOT NULL,
            usado DATETIME NULL,
            creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY ix_usuario (usuario_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public const ROLES_VINCULO = ['Administrador', 'Presidente', 'Socio gerente', 'Socio', 'Director', 'Apoderado'];

    /**
     * Clientes que puede ver un usuario cliente: el propio, las sociedades que administra (vínculo con acceso)
     * y, si el propio es una sociedad, sus administradores designados con acceso.
     * @return int[] (el primero es el propio)
     */
    public static function visibles(array $sesion): array
    {
        $propio = (int)($sesion['cliente_id'] ?? 0);
        if (!$propio) return [];
        $soc = array_map('intval', array_column(Db::all(
            'SELECT v.sociedad_id FROM cliente_vinculos v JOIN clientes c ON c.id=v.sociedad_id
             WHERE v.persona_id=? AND v.acceso=1 AND c.activo=1 ORDER BY c.razon_social', [$propio]), 'sociedad_id'));
        $adm = array_map('intval', array_column(Db::all(
            'SELECT v.persona_id FROM cliente_vinculos v JOIN clientes c ON c.id=v.persona_id
             WHERE v.sociedad_id=? AND v.acceso=1 AND c.activo=1 ORDER BY c.razon_social', [$propio]), 'persona_id'));
        return array_values(array_unique(array_merge([$propio], $soc, $adm)));
    }

    /** Cuentas visibles con nombre y relación, para el selector del portal. */
    public static function cuentas(array $sesion): array
    {
        $ids = self::visibles($sesion);
        if (!$ids) return [];
        $propio = $ids[0];
        $rows = Db::all('SELECT id, razon_social, cuit FROM clientes WHERE id IN (' . implode(',', $ids) . ')');
        $por = array_column($rows, null, 'id');
        $rel = [];
        foreach (Db::all('SELECT sociedad_id, persona_id, rol FROM cliente_vinculos WHERE acceso=1 AND (persona_id=? OR sociedad_id=?)', [$propio, $propio]) as $v) {
            if ((int)$v['persona_id'] === $propio) $rel[(int)$v['sociedad_id']] = 'Sociedad · sos ' . mb_strtolower($v['rol']);
            else $rel[(int)$v['persona_id']] = $v['rol'];
        }
        $out = [];
        foreach ($ids as $id) if (isset($por[$id])) $out[] = $por[$id] + ['relacion' => $id === $propio ? 'Tu cuenta' : ($rel[$id] ?? '')];
        return $out;
    }

    /** Id de cliente a mostrar: el pedido si el usuario puede verlo; si no, el propio. */
    public static function clienteVisible(array $sesion, int $pedido): int
    {
        if (!Auth::esCliente($sesion)) return $pedido;
        $vis = self::visibles($sesion);
        return in_array($pedido, $vis, true) ? $pedido : (int)($vis[0] ?? 0);
    }

    public static function vincular(int $sociedadId, int $personaId, string $rol, bool $acceso): void
    {
        if ($sociedadId === $personaId) throw new RuntimeException('Un cliente no puede vincularse consigo mismo.');
        if (!in_array($rol, self::ROLES_VINCULO, true)) $rol = 'Administrador';
        Db::exec('INSERT INTO cliente_vinculos (sociedad_id, persona_id, rol, acceso) VALUES (?,?,?,?)
                  ON DUPLICATE KEY UPDATE acceso=VALUES(acceso)', [$sociedadId, $personaId, $rol, $acceso ? 1 : 0]);
    }

    /** Emails para mandar reportes de un cliente: el propio y, si no tiene, los de quienes lo administran con acceso. */
    public static function emailsReporte(int $clienteId): array
    {
        $c = Db::one('SELECT email FROM clientes WHERE id=?', [$clienteId]);
        $mails = array_filter(array_map('trim', explode(',', (string)($c['email'] ?? ''))));
        if (!$mails) {
            $mails = array_column(Db::all('SELECT p.email FROM cliente_vinculos v JOIN clientes p ON p.id=v.persona_id
                WHERE v.sociedad_id=? AND v.acceso=1 AND p.email IS NOT NULL AND p.email<>\'\'', [$clienteId]), 'email');
        }
        return array_values(array_unique($mails));
    }

    public static function puedeEditar(array $sesion): bool
    {
        return in_array($sesion['rol'] ?? '', self::ROLES_EDITAN, true);
    }

    /** Crea o actualiza el usuario de acceso del cliente. Un email no puede pertenecer al personal del estudio. */
    /**
     * Guarda el o los emails del cliente (separados por coma) sin trabas:
     *  - vacío: se le saca el email y el acceso propio al portal;
     *  - el primero es el usuario del portal; todos reciben los mails;
     *  - un email que usó otro cliente antes (dado de baja) se reasigna;
     *  - si es el acceso vigente de otro cliente, se comparte: con ese mismo email ve los dos clientes en su portal;
     *  - si es de un usuario del estudio, queda sólo para los mails (no puede ser acceso de cliente).
     * Devuelve un mensaje para mostrar.
     */
    public static function guardarUsuarioCliente(int $clienteId, string $email, string $nombre): string
    {
        $mails = array_values(array_unique(array_filter(array_map(fn($m) => strtolower(trim($m)), preg_split('/[,;\s]+/', $email) ?: []))));
        foreach ($mails as $m) if (!filter_var($m, FILTER_VALIDATE_EMAIL)) throw new RuntimeException("El email «{$m}» no es válido.");
        // El vínculo automático por email compartido se rehace cada vez
        Db::exec("DELETE FROM cliente_vinculos WHERE sociedad_id=? AND rol='Mismo email'", [$clienteId]);

        if (!$mails) {
            Db::exec("UPDATE usuarios SET activo=0 WHERE rol='cliente' AND cliente_id=?", [$clienteId]);
            Db::exec('UPDATE clientes SET email=NULL WHERE id=?', [$clienteId]);
            return 'Se le sacó el email: ya no recibe mails ni tiene acceso propio al portal.';
        }
        $acceso = $mails[0];
        $nota = '';
        $existe = Db::one('SELECT id, rol, cliente_id, activo FROM usuarios WHERE LOWER(email)=?', [$acceso]);
        // Los accesos anteriores de este cliente con otro email se dan de baja
        Db::exec("UPDATE usuarios SET activo=0 WHERE rol='cliente' AND cliente_id=? AND LOWER(email)<>?", [$clienteId, $acceso]);
        if ($existe && $existe['rol'] !== 'cliente') {
            $nota = " $acceso es de un usuario del estudio: queda para los mails, sin acceso al portal.";
        } elseif ($existe && (int)$existe['cliente_id'] !== $clienteId && (int)$existe['activo'] === 1 && $existe['cliente_id']) {
            // Mismo email que el acceso vigente de otro cliente: comparte el ingreso y ve los dos
            $otro = Db::one('SELECT razon_social FROM clientes WHERE id=?', [(int)$existe['cliente_id']]);
            Db::exec("INSERT INTO cliente_vinculos (sociedad_id, persona_id, rol, acceso) VALUES (?, ?, 'Mismo email', 1) ON DUPLICATE KEY UPDATE acceso=1", [$clienteId, (int)$existe['cliente_id']]);
            $nota = " $acceso también es el acceso de " . ($otro['razon_social'] ?? 'otro cliente') . ': con ese email ve los dos clientes en su portal.';
        } elseif ($existe) {
            // Era de este cliente, o de otro que ya no lo usa: se reasigna
            Db::exec('UPDATE usuarios SET cliente_id=?, nombre=?, activo=1 WHERE id=?', [$clienteId, $nombre, $existe['id']]);
        } else {
            Db::exec("INSERT INTO usuarios (email, nombre, password_hash, rol, metodo_ingreso, cliente_id) VALUES (?,?,?,'cliente','google',?)",
                [$acceso, $nombre, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), $clienteId]);
        }
        Db::exec('UPDATE clientes SET email=? WHERE id=?', [implode(', ', $mails), $clienteId]);
        return 'Email guardado: ' . implode(', ', $mails) . (count($mails) > 1 ? " (el acceso al portal es $acceso; todos reciben los mails)" : '') . '.' . $nota;
    }

    /** Email con el que el cliente entra al portal (su usuario activo), o null. */
    public static function emailAcceso(int $clienteId): ?string
    {
        return Db::one("SELECT email FROM usuarios WHERE rol='cliente' AND cliente_id=? AND activo=1 ORDER BY id DESC LIMIT 1", [$clienteId])['email'] ?? null;
    }

    public static function remitente(): string
    {
        return Correo::remitente();
    }

    public static function enviarMail(string $para, string $asunto, string $texto): void
    {
        Correo::$sinCco = true;
        try { Correo::texto($para, $asunto, $texto); } finally { Correo::$sinCco = false; }
    }

    private static function urlLogin(): string
    {
        return 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/login.php';
    }

    /** Manda con diseño el link que armó generarLink(). */
    public static function mailLink(array $l): void
    {
        $inv = !empty($l['invitacion']);
        Correo::$sinCco = true;   // mail de acceso: sin copia oculta
        Correo::html($l['email'], $l['asunto'], [
            'titulo' => $inv ? 'Tu acceso al portal' : 'Tu link de ingreso',
            'preencabezado' => $inv ? 'Ya podés ver tu situación fiscal online.' : 'Ingresá al portal con un clic.',
            'parrafos' => $inv
                ? ["Te dimos acceso al portal de Tablado Marquez, donde podés ver la situación fiscal de {$l['quien']}: lo que tenés que pagar cada mes, tus saldos a favor, la facturación y las deudas, siempre actualizado."]
                : ['Pediste ingresar al portal de Tablado Marquez. Tocá el botón para entrar.'],
            'boton' => ['Ingresar al portal', $l['link']],
            'nota' => "El link vale {$l['vale']} y se usa una sola vez. Después podés entrar desde " . self::urlLogin() . (str_ends_with($l['email'], '@gmail.com') ? ' o con tu cuenta de Google.' : ' pidiendo un link nuevo.') . "\nSi no esperabas este mail, ignoralo.",
        ]);
        Correo::$sinCco = false;
    }

    /** Bienvenida a un usuario del estudio. No incluye la contraseña: se la pasa quien lo dio de alta. */
    public static function bienvenidaEstudio(string $email, string $nombre, string $metodo, string $rol): void
    {
        $roles = ['admin' => 'administrador', 'operador' => 'operador', 'lectura' => 'sólo lectura'];
        $como = match ($metodo) {
            'google' => "Ingresá con el botón \"Ingresar con Google\" usando tu cuenta $email.",
            'password' => "Ingresá con tu email ($email) y la contraseña que te pasó quien te dio de alta.",
            default => "Podés ingresar con el botón \"Ingresar con Google\" (cuenta $email) o con tu email y la contraseña que te pasó quien te dio de alta.",
        };
        $texto = "Hola" . ($nombre !== '' && $nombre !== $email ? " $nombre" : '') . ",\n\n"
            . "Te dieron acceso al dashboard de Tablado Marquez · Estudio Contable como usuario " . ($roles[$rol] ?? $rol) . ".\n\n"
            . "Dirección: " . self::urlLogin() . "\n$como\n\n"
            . "Si no esperabas este mail, avisanos.\n\nTablado Marquez · Estudio Contable";
        Correo::$sinCco = true;   // mail de acceso: sin copia oculta
        Correo::html($email, 'Tu acceso al dashboard de Tablado Marquez', [
            'titulo' => 'Bienvenido/a al dashboard',
            'saludo' => 'Hola' . ($nombre !== '' && $nombre !== $email ? " $nombre" : '') . ',',
            'parrafos' => ['Te dieron acceso al dashboard de Tablado Marquez · Estudio Contable como usuario ' . ($roles[$rol] ?? $rol) . '.', $como],
            'datos' => ['Email' => $email, 'Rol' => ucfirst($roles[$rol] ?? $rol)],
            'boton' => ['Entrar al dashboard', self::urlLogin()],
            'nota' => 'Si no esperabas este mail, avisanos.',
        ]);
        Correo::$sinCco = false;
        unset($texto);
        Db::log('acceso_link', null, true, 'Bienvenida enviada a ' . $email);
    }

    /** Manda al cliente su acceso con contraseña (la eligió el estudio al definirla). */
    public static function enviarPassword(int $clienteId, string $pass): string
    {
        $u = Db::one("SELECT u.email, c.razon_social FROM usuarios u JOIN clientes c ON c.id=u.cliente_id WHERE u.rol='cliente' AND u.cliente_id=? AND u.activo=1", [$clienteId]);
        if (!$u) throw new RuntimeException('El cliente no tiene email de acceso.');
        $texto = "Hola,\n\nEste es tu acceso al portal de Tablado Marquez · Estudio Contable, donde ves la situación fiscal de {$u['razon_social']}.\n\n"
            . "Dirección: " . self::urlLogin() . "\nEmail: {$u['email']}\nContraseña: $pass\n\n"
            . "Te recomendamos no compartir este mail.\n\nTablado Marquez · Estudio Contable";
        Correo::$sinCco = true;   // mail de acceso: sin copia oculta
        Correo::html($u['email'], 'Tu acceso al portal de Tablado Marquez', [
            'titulo' => 'Tu acceso al portal',
            'preencabezado' => 'Tus datos para ingresar al portal.',
            'parrafos' => ["Estos son tus datos para entrar al portal de Tablado Marquez, donde ves la situación fiscal de {$u['razon_social']}."],
            'datos' => ['Email' => $u['email'], 'Contraseña' => $pass],
            'boton' => ['Ingresar al portal', self::urlLogin()],
            'nota' => 'Guardá este mail en un lugar seguro y no lo reenvíes.',
        ]);
        Correo::$sinCco = false;
        unset($texto);
        Db::log('acceso_password', $clienteId, true, 'Contraseña enviada por mail a ' . $u['email']);
        return $u['email'];
    }

    /**
     * Genera un link de ingreso de un solo uso (vale 30 minutos) y lo manda por mail.
     * Devuelve false sin revelar nada si el email no corresponde a un cliente activo.
     */
    /**
     * Genera un link de ingreso de un solo uso sin mandarlo (para copiarlo y enviarlo por WhatsApp).
     * @return array{link:string, email:string, texto:string, asunto:string}|null
     */
    public static function generarLink(string $email, bool $invitacion = false, int $minutos = 30, bool $limitar = true): ?array
    {
        $u = Db::one("SELECT u.id, u.email, c.razon_social FROM usuarios u JOIN clientes c ON c.id=u.cliente_id
                      WHERE LOWER(u.email)=? AND u.activo=1 AND u.rol='cliente' AND c.activo=1", [strtolower(trim($email))]);
        if (!$u) return false;

        // Máximo 5 links por hora por usuario
        $n = (int)Db::one('SELECT COUNT(*) AS n FROM login_tokens WHERE usuario_id=? AND creado > (NOW() - INTERVAL 1 HOUR)', [$u['id']])['n'];
        if ($limitar && $n >= 5) return null;

        $token = bin2hex(random_bytes(32));
        Db::exec('INSERT INTO login_tokens (token_hash, usuario_id, expira) VALUES (?,?, NOW() + INTERVAL ? MINUTE)', [hash('sha256', $token), $u['id'], max(5, min(4320, $minutos))]);
        $vale = $minutos >= 1440 ? ($minutos / 1440) . ($minutos >= 2880 ? ' días' : ' día') : "$minutos minutos";
        $link = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/login-link.php?t=' . $token;

        $socs = array_column(Db::all('SELECT c.razon_social FROM cliente_vinculos v JOIN clientes c ON c.id=v.sociedad_id
                 JOIN usuarios u ON u.cliente_id=v.persona_id WHERE u.id=? AND v.acceso=1 AND c.activo=1 ORDER BY c.razon_social', [$u['id']]), 'razon_social');
        $quien = $u['razon_social'] . ($socs ? ' y de ' . implode(', ', $socs) : '');
        $texto = ($invitacion
                ? "Hola,\n\nTablado Marquez · Estudio Contable te dio acceso al portal donde podés ver la situación fiscal de $quien.\n\n"
                : "Hola,\n\nPediste ingresar al portal de Tablado Marquez · Estudio Contable.\n\n")
            . "Ingresá con este link (vale $vale y se usa una sola vez):\n$link\n\n"
            . "Más adelante podés volver a pedir un link desde https://" . ($_SERVER['HTTP_HOST'] ?? '') . "/login.php"
            . (str_ends_with($u['email'], '@gmail.com') ? " o ingresar con tu cuenta de Google." : ".")
            . "\n\nSi no esperabas este mail, ignoralo.\n\nTablado Marquez · Estudio Contable";
        $asunto = $invitacion ? 'Tu acceso al portal de Tablado Marquez' : 'Tu link de ingreso a Tablado Marquez';
        return ['link' => $link, 'email' => $u['email'], 'texto' => $texto, 'asunto' => $asunto, 'quien' => $quien, 'invitacion' => $invitacion, 'vale' => $vale];
    }

    /** Genera el link y lo manda por mail. Devuelve false sin revelar nada si el email no es de un cliente activo. */
    public static function enviarLink(string $email, bool $invitacion = false): bool
    {
        $l = self::generarLink($email, $invitacion, $invitacion ? 2880 : 30);
        if (!$l) return false;
        self::mailLink($l);
        Db::log('acceso_link', null, true, ($invitacion ? 'Invitación' : 'Link') . ' enviado a ' . $l['email']);
        return true;
    }

    /** Define la contraseña de acceso del cliente y le habilita el ingreso con email + contraseña. */
    public static function fijarPassword(int $clienteId, string $pass): string
    {
        $u = Db::one("SELECT id, email FROM usuarios WHERE rol='cliente' AND cliente_id=? AND activo=1", [$clienteId]);
        if (!$u) throw new RuntimeException('Primero cargale el email de acceso al cliente.');
        if (mb_strlen($pass) < 8) throw new RuntimeException('La contraseña tiene que tener al menos 8 caracteres.');
        Db::exec("UPDATE usuarios SET password_hash=?, metodo_ingreso='ambos' WHERE id=?", [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
        Db::log('acceso_password', $clienteId, true, 'Contraseña de acceso definida para ' . $u['email']);
        return $u['email'];
    }

    /** Contraseña fácil de dictar: palabras cortas y números, sin caracteres ambiguos. */
    public static function passwordAleatoria(): string
    {
        $c = 'bcdfghjkmnpqrstvwxz'; $v = 'aeiou'; $o = '';
        for ($b = 0; $b < 2; $b++) { for ($i = 0; $i < 2; $i++) $o .= $c[random_int(0, strlen($c) - 1)] . $v[random_int(0, 4)]; $o .= '-'; }
        return $o . random_int(1000, 9999);
    }

    /** Valida un token de link y devuelve el usuario, o null. Lo marca como usado. */
    public static function usarToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        $h = hash('sha256', $token);
        $row = Db::one('SELECT t.usuario_id, u.email FROM login_tokens t JOIN usuarios u ON u.id=t.usuario_id
                        WHERE t.token_hash=? AND t.usado IS NULL AND t.expira > NOW() AND u.activo=1', [$h]);
        if (!$row) return null;
        Db::exec('UPDATE login_tokens SET usado=NOW() WHERE token_hash=?', [$h]);
        return $row;
    }
}
