<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * Envío de mails. Si hay una casilla SMTP configurada (cPanel › Cuentas de correo) se manda autenticado por SMTP,
 * que llega mucho mejor; si no, se usa mail() del hosting.
 * La contraseña de la casilla se guarda cifrada en "ajustes".
 */
final class Correo
{
    private const CLAVES = ['smtp_host', 'smtp_port', 'smtp_seguridad', 'smtp_usuario'];

    public static function config(): array
    {
        GoogleAuth::asegurarTablas();
        $c = [];
        foreach (Db::all("SELECT clave, valor, valor_cif IS NOT NULL AS tiene FROM ajustes WHERE clave IN ('smtp_host','smtp_port','smtp_seguridad','smtp_usuario','smtp_pass')") as $r) {
            $c[$r['clave']] = $r['clave'] === 'smtp_pass' ? (bool)$r['tiene'] : $r['valor'];
        }
        return ['host' => $c['smtp_host'] ?? '', 'port' => (int)($c['smtp_port'] ?? 465) ?: 465, 'seguridad' => $c['smtp_seguridad'] ?? 'ssl',
                'usuario' => $c['smtp_usuario'] ?? '', 'tiene_pass' => (bool)($c['smtp_pass'] ?? false)];
    }

    public static function usaSmtp(): bool
    {
        $c = self::config();
        return $c['host'] !== '' && $c['usuario'] !== '' && $c['tiene_pass'];
    }

    /** Guarda la configuración; la contraseña sólo se reemplaza si viene una nueva. Con $host vacío se vuelve a mail(). */
    public static function guardar(string $host, int $port, string $seguridad, string $usuario, string $pass): void
    {
        GoogleAuth::asegurarTablas();
        $host = trim($host); $usuario = strtolower(trim($usuario));
        if ($host !== '' && !preg_match('/^[a-z0-9.-]+$/i', $host)) throw new RuntimeException('Servidor inválido.');
        if ($host !== '' && !filter_var($usuario, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('El usuario tiene que ser la dirección de la casilla (p. ej. reportes@tudominio).');
        $seguridad = in_array($seguridad, ['ssl', 'tls', 'ninguna'], true) ? $seguridad : 'ssl';
        foreach (['smtp_host' => $host, 'smtp_port' => (string)($port ?: 465), 'smtp_seguridad' => $seguridad, 'smtp_usuario' => $usuario] as $k => $v) {
            Db::exec('REPLACE INTO ajustes (clave, valor) VALUES (?, ?)', [$k, $v]);
        }
        if ($pass !== '') Db::exec('REPLACE INTO ajustes (clave, valor_cif) VALUES (?, ?)', ['smtp_pass', Crypto::encrypt($pass)]);
        if ($host === '') Db::exec("DELETE FROM ajustes WHERE clave='smtp_pass'");
    }

    /** Dirección remitente: la casilla SMTP o reportes@dominio. */
    public static function remitente(): string
    {
        $c = self::config();
        // Sin SMTP: reportes@ del dominio del estudio (clientes.tmestudio.com.ar → tmestudio.com.ar)
        return self::usaSmtp() ? $c['usuario'] : 'reportes@' . preg_replace(['/^(www|clientes)\./', '/:\d+$/'], '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    }

    public static function nombreRemitente(): string { return 'Tablado Marquez · Estudio Contable'; }

    /**
     * Copia oculta (CCO) de todos los mails que salen del portal, para ver cómo les llegan a los clientes.
     * No se aplica a los mails de acceso (invitaciones, links para ingresar): esos llevan datos de ingreso personales.
     */
    public static bool $sinCco = false;

    public static function cco(): array
    {
        $v = (string)(Db::one("SELECT valor FROM ajustes WHERE clave='mail_cco'")['valor'] ?? '');
        return array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', strtolower($v))), fn($x) => filter_var($x, FILTER_VALIDATE_EMAIL)));
    }

    public static function guardarCco(string $v): void
    {
        $lista = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', strtolower($v))), fn($x) => $x !== ''));
        foreach ($lista as $x) if (!filter_var($x, FILTER_VALIDATE_EMAIL)) throw new RuntimeException("«{$x}» no es un mail válido.");
        if (count($lista) > 3) throw new RuntimeException('Hasta 3 direcciones en copia oculta.');
        Db::exec("REPLACE INTO ajustes (clave, valor) VALUES ('mail_cco', ?)", [implode(', ', $lista)]);
    }

    /** Mail de texto. */
    public static function texto(string $para, string $asunto, string $texto): void
    {
        self::enviar($para, $asunto, $texto, ['Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit']);
    }

    /**
     * Envía un mail con el cuerpo ya armado. $headers: encabezados de contenido (Content-Type, etc.); From, To y Subject los pone esta clase.
     * $para puede tener varias direcciones separadas por coma.
     */
    public static function enviar(string $para, string $asunto, string $cuerpo, array $headers): void
    {
        $de = self::remitente();
        $subj = '=?UTF-8?B?' . base64_encode($asunto) . '?=';
        $from = '=?UTF-8?B?' . base64_encode(self::nombreRemitente()) . '?= <' . $de . '>';
        $dest = array_values(array_filter(array_map('trim', explode(',', $para)), fn($x) => filter_var($x, FILTER_VALIDATE_EMAIL)));
        if (!$dest) throw new RuntimeException('No hay una dirección de mail válida.');
        $cuerpo = preg_replace("/\r?\n/", "\r\n", $cuerpo);
        $cco = self::$sinCco ? [] : array_values(array_diff(self::cco(), array_map('strtolower', $dest)));
        if (!self::usaSmtp()) {
            $h = implode("\r\n", array_merge(["From: $from", "Reply-To: $de", 'MIME-Version: 1.0'], $cco ? ['Bcc: ' . implode(', ', $cco)] : [], $headers));
            if (!mail(implode(', ', $dest), $subj, $cuerpo, $h, '-f' . $de)) {
                throw new RuntimeException('El servidor no pudo enviar el mail. Configurá una casilla SMTP en Clientes y usuarios › Envío de mails.');
            }
            return;
        }
        $dom = substr(strrchr($de, '@'), 1);
        $msg = implode("\r\n", array_merge([
            'Date: ' . date('r'), "From: $from", 'To: ' . implode(', ', $dest), "Subject: $subj", "Reply-To: $de",
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $dom . '>', 'MIME-Version: 1.0',
        ], $headers)) . "\r\n\r\n" . $cuerpo;
        self::smtp($de, array_merge($dest, $cco), $msg);   // la CCO va solo en el sobre (RCPT TO), no en los encabezados
    }

    /**
     * Mail con diseño (HTML + versión de texto) y adjuntos opcionales.
     * $m: titulo, saludo, parrafos[], boton [texto, url], datos [rótulo => valor], extra_html / extra_texto (bloque propio), nota, pie
     * $adjuntos: [[nombre, mime, bytes], ...]
     */
    public static function html(string $para, string $asunto, array $m, array $adjuntos = []): void
    {
        [$texto, $html] = self::plantilla($m);
        $b = fn() => 'tm_' . bin2hex(random_bytes(10));
        $alt = $b(); $rel = $b();
        $logo = (string)@file_get_contents(__DIR__ . '/../assets/logo-reporte.jpg');
        // texto + (html con el logo embebido)
        $parteAlt = "--$alt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($texto))
            . "--$alt\r\nContent-Type: multipart/related; boundary=\"$rel\"\r\n\r\n"
            . "--$rel\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
            . ($logo !== '' ? "--$rel\r\nContent-Type: image/jpeg; name=\"logo.jpg\"\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <logo@tm>\r\nContent-Disposition: inline; filename=\"logo.jpg\"\r\n\r\n" . chunk_split(base64_encode($logo)) : '')
            . "--$rel--\r\n--$alt--\r\n";
        if (!$adjuntos) {
            self::enviar($para, $asunto, $parteAlt, ['Content-Type: multipart/alternative; boundary="' . $alt . '"']);
            return;
        }
        $mix = $b();
        $cuerpo = "--$mix\r\nContent-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n" . $parteAlt;
        foreach ($adjuntos as [$nombre, $mime, $bytes]) {
            $n = '=?UTF-8?B?' . base64_encode($nombre) . '?=';
            $cuerpo .= "--$mix\r\nContent-Type: $mime; name=\"$n\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$n\"\r\n\r\n" . chunk_split(base64_encode($bytes));
        }
        $cuerpo .= "--$mix--\r\n";
        self::enviar($para, $asunto, $cuerpo, ['Content-Type: multipart/mixed; boundary="' . $mix . '"']);
    }

    /** @return array{0:string,1:string} [texto, html] */
    public static function plantilla(array $m): array
    {
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $navy = '#13283f'; $azul = '#2a65a3'; $gris = '#5b6875'; $fondo = '#eef2f6';
        $font = "font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
        $saludo = $m['saludo'] ?? 'Hola,';
        $par = (array)($m['parrafos'] ?? []);
        // texto
        $t = $saludo . "\n\n" . implode("\n\n", $par);
        if (!empty($m['datos'])) { $t .= "\n\n"; foreach ($m['datos'] as $k => $v) $t .= "$k: $v\n"; }
        if (!empty($m['extra_texto'])) $t .= "\n\n" . $m['extra_texto'];
        if (!empty($m['boton'])) $t .= "\n\n{$m['boton'][0]}:\n{$m['boton'][1]}";
        if (!empty($m['nota'])) $t .= "\n\n" . $m['nota'];
        $t .= "\n\nTablado Marquez · Estudio Contable";
        // html (tablas e estilos en línea: es lo que respetan todos los clientes de correo)
        $h = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($m['titulo'] ?? '') . '</title><style>@media only screen and (max-width:480px){.tm-wrap{padding:8px 4px!important}.tm-pad{padding-left:14px!important;padding-right:14px!important}.tm-chica td{padding-left:5px!important;padding-right:5px!important}.tm-chica td div,.tm-chica td[align=right]{font-size:12.5px!important}}</style></head>'
           . '<body style="margin:0;padding:0;background:' . $fondo . ';' . $font . '">'
           . '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . $e($m['preencabezado'] ?? ($par[0] ?? '')) . '</div>'
           . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" class="tm-wrap" style="background:' . $fondo . ';padding:24px 12px"><tr><td align="center">'
           . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #dde4ec">'
           . '<tr><td class="tm-pad" style="padding:22px 28px 16px"><img src="cid:logo@tm" width="190" alt="Tablado Marquez · Estudio Contable" style="display:block;border:0;width:190px;height:auto"></td></tr>'
           . '<tr><td class="tm-pad" style="background:' . $navy . ';border-left:5px solid ' . $azul . ';padding:16px 28px;color:#ffffff;font-size:17px;font-weight:700;letter-spacing:.2px">' . $e($m['titulo'] ?? '') . '</td></tr>'
           . '<tr><td class="tm-pad" style="padding:24px 28px 8px;color:#1d2733;font-size:15px;line-height:1.55">'
           . '<p style="margin:0 0 14px">' . $e($saludo) . '</p>';
        foreach ($par as $p) $h .= '<p style="margin:0 0 14px">' . nl2br($e($p)) . '</p>';
        if (!empty($m['datos'])) {
            $h .= '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin:6px 0 18px;background:#f5f8fb;border:1px solid #e1e8ef;border-radius:8px">';
            $anchoK = (int)($m['datos_ancho'] ?? 84);
            foreach ($m['datos'] as $k => $v) $h .= '<tr><td style="padding:9px 6px 9px 14px;color:' . $gris . ';font-size:13px;width:' . $anchoK . 'px;vertical-align:top">' . $e($k) . '</td><td style="padding:9px 14px 9px 6px;font-size:15px;font-weight:600;color:' . $navy . ';overflow-wrap:anywhere;word-break:normal">' . $e($v) . '</td></tr>';
            $h .= '</table>';
        }
        // Bloque armado por quien llama (tablas, gráfico de barras en HTML): ya viene escapado
        if (!empty($m['extra_html'])) $h .= $m['extra_html'];
        if (!empty($m['boton'])) {
            $h .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:8px 0 18px"><tr><td style="background:' . $azul . ';border-radius:8px">'
                . '<a href="' . $e($m['boton'][1]) . '" style="display:inline-block;padding:13px 26px;color:#ffffff;font-size:15px;font-weight:700;text-decoration:none">' . $e($m['boton'][0]) . '</a></td></tr></table>'
                . '<p style="margin:0 0 14px;font-size:12px;color:' . $gris . '">Si el botón no funciona, copiá este link en el navegador:<br><a href="' . $e($m['boton'][1]) . '" style="color:' . $azul . ';word-break:break-all">' . $e($m['boton'][1]) . '</a></p>';
        }
        if (!empty($m['nota'])) $h .= '<p style="margin:0 0 14px;font-size:13px;color:' . $gris . '">' . nl2br($e($m['nota'])) . '</p>';
        $h .= '</td></tr>'
           . '<tr><td class="tm-pad" style="padding:16px 28px 22px;border-top:1px solid #e6ebf0;color:' . $gris . ';font-size:12px;line-height:1.5">'
           . '<b style="color:' . $navy . '">Tablado Marquez</b> · Estudio Contable<br>' . $e($m['pie'] ?? 'Ante cualquier duda, respondé este mail o escribinos.') . '</td></tr>'
           . '</table></td></tr></table></body></html>';
        return [$t, $h];
    }

    /** Diálogo SMTP mínimo: EHLO, STARTTLS (si corresponde), AUTH LOGIN, MAIL/RCPT/DATA. */
    private static function smtp(string $de, array $dest, string $msg): void
    {
        $c = self::config();
        $pass = Crypto::decrypt((string)(Db::one("SELECT valor_cif FROM ajustes WHERE clave='smtp_pass'")['valor_cif'] ?? ''));
        $ctx = stream_context_create(['ssl' => ['peer_name' => $c['host'], 'SNI_enabled' => true]]);
        $dir = ($c['seguridad'] === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['port'];
        $s = @stream_socket_client($dir, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) throw new RuntimeException("No se pudo conectar al servidor de correo {$c['host']}:{$c['port']} ($errstr).");
        stream_set_timeout($s, 30);
        $leer = function () use ($s): array {
            $txt = '';
            while (($l = fgets($s, 1024)) !== false) { $txt .= $l; if (strlen($l) < 4 || $l[3] !== '-') break; }
            return [(int)substr($txt, 0, 3), trim($txt)];
        };
        $cmd = function (?string $c, array $ok) use ($s, $leer): string {
            if ($c !== null) fwrite($s, $c . "\r\n");
            [$code, $txt] = $leer();
            if (!in_array($code, $ok, true)) throw new RuntimeException('El servidor de correo respondió: ' . ($txt !== '' ? $txt : 'sin respuesta'));
            return $txt;
        };
        try {
            $yo = preg_replace('/[^a-z0-9.-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
            $cmd(null, [220]);
            $cmd("EHLO $yo", [250]);
            if ($c['seguridad'] === 'tls') {
                $cmd('STARTTLS', [220]);
                if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('No se pudo iniciar TLS con el servidor de correo.');
                $cmd("EHLO $yo", [250]);
            }
            $cmd('AUTH LOGIN', [334]);
            $cmd(base64_encode($c['usuario']), [334]);
            try { $cmd(base64_encode($pass), [235]); }
            catch (RuntimeException) { throw new RuntimeException('Usuario o contraseña de la casilla de correo incorrectos.'); }
            $cmd("MAIL FROM:<$de>", [250]);
            foreach ($dest as $d) $cmd("RCPT TO:<$d>", [250, 251]);
            $cmd('DATA', [354]);
            // líneas que empiezan con punto se duplican (RFC 5321)
            fwrite($s, preg_replace('/^\./m', '..', $msg) . "\r\n.\r\n");
            $cmd(null, [250]);
            @fwrite($s, "QUIT\r\n");
        } finally {
            fclose($s);
        }
    }
}
