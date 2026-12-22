<?php
/**
 * Envío de correo del portal (recuperar la contraseña, avisos del buzón). Cliente
 * SMTP mínimo: texto en UTF-8 y, si se pide, también en HTML, con STARTTLS (587) o
 * SSL directo (465) y AUTH LOGIN. Sin dependencias: no se trajo PHPMailer.
 *
 * De dónde salen los datos del servidor (en este orden):
 *   1. config.local.php, 'correo' => ['host','puerto','usuario','clave',
 *      'remitente','nombre','seguridad' ('tls' | 'ssl' | 'ninguna')].
 *   2. El appsettings.json de la API .NET anterior (FromEmail, FromPass, Host,
 *      Port), por la misma ruta de 'db_appsettings' (o 'correo_appsettings'):
 *      el correo de notificaciones que ya usaba el sistema viejo. La clave no
 *      se copia: se lee en el servidor cuando se necesita.
 */

declare(strict_types=1);

/** El servidor de correo no contestó: no se sabe si el mensaje llegó a salir. */
final class CorreoSinRespuesta extends RuntimeException
{
}

/** Se mandó el mensaje completo y no hubo respuesta: puede haberse entregado. */
final class CorreoIncierto extends RuntimeException
{
}

/** El servidor funciona, pero no acepta a ese destinatario: no vale la pena volver a intentarlo. */
final class CorreoRechazado extends RuntimeException
{
}

final class Correo
{
    /** Segundos que puede tardar todo el envío (conexión, cifrado, autenticación y mensaje). */
    const PLAZO = 40;

    /** @var float momento (microtime) en que se acaba el plazo del envío en curso */
    private static $vence = 0.0;

    /** @return array{host:string,puerto:int,usuario:string,clave:string,remitente:string,nombre:string,seguridad:string}|null */
    public static function configuracion(): ?array
    {
        $c = (array) config('correo', []);
        if (empty($c['host'])) {
            $ruta = (string) (config('correo_appsettings') ?: config('db_appsettings'));
            $a = $ruta !== '' ? ConexionNet::correo($ruta) : null;
            if ($a === null) {
                return null;
            }
            $c = $a + $c;
        }
        $puerto = (int) ($c['puerto'] ?? 587);
        $c['seguridad'] = (string) ($c['seguridad'] ?? ($puerto === 465 ? 'ssl' : 'tls'));
        $remitente = trim((string) ($c['remitente'] ?? $c['usuario'] ?? ''));
        if (trim((string) $c['host']) === '' || !filter_var($remitente, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        return [
            'host'      => trim((string) $c['host']),
            'puerto'    => $puerto,
            'usuario'   => (string) ($c['usuario'] ?? ''),
            'clave'     => (string) ($c['clave'] ?? ''),
            'remitente' => $remitente,
            'nombre'    => (string) ($c['nombre'] ?? ('Alcaldía de ' . config('municipio.ciudad', ''))),
            'seguridad' => $c['seguridad'],
        ];
    }

    /**
     * La cuenta de correo de Industria y Comercio (microservicios/firmas/config.php, la de los códigos
     * de firma), leída SIN ejecutar ese archivo ni copiar la clave. null si no está o si algún dato no
     * es un texto fijo.
     */
    public static function deIca(string $ruta): ?array
    {
        $php = is_file($ruta) ? (string) @file_get_contents($ruta) : '';
        $v = [];
        $clave = null;
        $espera = false;
        // Por tokens: así un dato comentado no cuenta y las comillas escapadas se leen bien.
        foreach ($php === '' ? [] : token_get_all($php) as $t) {
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($espera) {
                $espera = false;
                if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER], true)) {
                    $v[$clave] = $t[0] === T_LNUMBER ? $t[1] : stripslashes(substr($t[1], 1, -1));
                }
                $clave = null;
            } elseif (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
                $clave = substr($t[1], 1, -1);
            } elseif (is_array($t) && $t[0] === T_DOUBLE_ARROW && $clave !== null) {
                $espera = true;
            } else {
                $clave = null;
            }
        }
        foreach (['smtp_host', 'smtp_user', 'smtp_password'] as $k) {
            if (trim($v[$k] ?? '') === '') {
                return null;
            }
        }
        return ['host' => trim($v['smtp_host']), 'puerto' => (int) ($v['smtp_port'] ?? 587) ?: 587,
                'usuario' => trim($v['smtp_user']), 'clave' => $v['smtp_password'], 'remitente' => trim($v['smtp_user'])];
    }

    public static function disponible(): bool
    {
        return self::configuracion() !== null;
    }

    /** Resumen sin claves, para herramientas/verificar.php. */
    public static function resumen(): string
    {
        $c = self::configuracion();
        if ($c === null) {
            return 'sin configurar';
        }
        return $c['host'] . ':' . $c['puerto'] . ' ' . $c['seguridad'] . ', remitente ' . self::enmascarar($c['remitente'])
            . ', ' . ($c['usuario'] !== '' && $c['clave'] !== '' ? 'con usuario y clave' : 'sin autenticación');
    }

    /** "contribuyente@dominio.com" → "co***@dominio.com" (con un local corto deja menos letras a la vista). */
    public static function enmascarar(string $correo): string
    {
        $i = strrpos($correo, '@');
        if ($i === false || $i < 1) {
            return '';
        }
        $local = substr($correo, 0, $i);
        return mb_substr($local, 0, min(2, max(1, mb_strlen($local) - 2))) . '***' . substr($correo, $i);
    }

    /**
     * Abre la conexión, la cifra y se autentica, sin mandar nada. Devuelve null
     * si todo está bien o por qué falla (sin claves). Para herramientas/verificar.php:
     * detecta el certificado que PHP no reconoce o una clave rechazada antes de
     * que lo descubra una persona.
     */
    public static function probar(): ?string
    {
        $c = self::configuracion();
        if ($c === null) {
            return 'sin configurar';
        }
        self::$vence = microtime(true) + self::PLAZO;
        try {
            $f = self::conectar($c);
            @fwrite($f, "QUIT\r\n");
            @fclose($f);
            return null;
        } catch (Throwable $t) {
            return $t->getMessage();
        }
    }

    /**
     * Envía un correo de texto; con $html va en las dos formas (multipart/alternative),
     * como los códigos de firma de ICA. Lanza RuntimeException si no se pudo entregar al
     * servidor, o CorreoIncierto si el mensaje completo salió y no hubo respuesta
     * (puede haberse entregado: quien llama no debe darlo por no enviado).
     */
    public static function enviar(string $para, string $nombre, string $asunto, string $texto, string $html = ''): void
    {
        $c = self::configuracion();
        if ($c === null) {
            throw new RuntimeException('correo sin configurar');
        }
        if (!filter_var($para, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $para . $nombre)) {
            throw new CorreoRechazado('destinatario no válido');
        }
        self::$vence = microtime(true) + self::PLAZO;
        $f = self::conectar($c);
        try {
            self::decir($f, 'MAIL FROM:<' . $c['remitente'] . '>', [250]);
            try {
                self::decir($f, 'RCPT TO:<' . $para . '>', [250, 251]);
            } catch (RuntimeException $e) {
                // 5.4.x y 5.7.x no son de la persona: tope diario de la cuenta o reglas del servidor.
                if ($e->getCode() >= 500 && !preg_match('/ 5\.[47]\./', $e->getMessage())) {
                    throw new CorreoRechazado($e->getMessage(), $e->getCode());
                }
                throw $e;
            }
            self::decir($f, 'DATA', [354]);
            $cabeceras = [
                'Date: ' . date('r'),
                'From: ' . self::cabecera($c['nombre']) . ' <' . $c['remitente'] . '>',
                'To: ' . self::cabecera($nombre) . ' <' . $para . '>',
                'Subject: ' . self::cabecera($asunto),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (self::dominio() ?: $c['host']) . '>',
                'MIME-Version: 1.0',
            ];
            if ($html === '') {
                $cabeceras[] = 'Content-Type: text/plain; charset=UTF-8';
                $cabeceras[] = 'Content-Transfer-Encoding: base64';
                $cuerpo = chunk_split(base64_encode($texto), 76, "\r\n");
            } else {
                $marca = 'b1_' . bin2hex(random_bytes(12));
                $cabeceras[] = 'Content-Type: multipart/alternative; boundary="' . $marca . '"';
                $cuerpo = '';
                foreach (['plain' => $texto, 'html' => $html] as $tipo => $parte) {
                    $parte = quoted_printable_encode(preg_replace('/\r\n|\r|\n/', "\r\n", $parte));
                    // En SMTP una línea que empieza con punto lleva otro delante.
                    $cuerpo .= "--$marca\r\nContent-Type: text/$tipo; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                        . preg_replace('/^\./m', '..', $parte) . "\r\n\r\n";
                }
                $cuerpo .= "--$marca--\r\n";
            }
            try {
                self::decir($f, implode("\r\n", $cabeceras) . "\r\n\r\n" . $cuerpo . "\r\n.", [250]);
            } catch (CorreoSinRespuesta $e) {
                throw new CorreoIncierto('el servidor de correo no confirmó el mensaje');
            }
            @fwrite($f, "QUIT\r\n");
        } finally {
            @fclose($f);
        }
    }

    /** Conexión lista para MAIL FROM: saludo, cifrado y autenticación hechos. @return resource */
    private static function conectar(array $c)
    {
        $destino = ($c['seguridad'] === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['puerto'];
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $c['host']];
        // En Windows PHP no siempre trae las autoridades de certificación: se toma
        // el archivo que ya usa curl (el de AvalPay) si el de openssl no está.
        $curl = (string) ini_get('curl.cainfo');
        if ((string) ini_get('openssl.cafile') === '' && $curl !== '' && is_file($curl)) {
            $ssl['cafile'] = $curl;
        }
        $f = @stream_socket_client($destino, $codigo, $mensaje, 15, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $ssl]));
        if ($f === false) {
            throw new RuntimeException("sin conexión con el servidor de correo ($mensaje)");
        }
        stream_set_timeout($f, 10);
        try {
            self::esperar($f, [220]);
            $yo = self::dominio() ?: 'predial';
            self::decir($f, "EHLO $yo", [250]);
            if ($c['seguridad'] === 'tls') {
                self::decir($f, 'STARTTLS', [220]);
                if (!@stream_socket_enable_crypto($f, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('no se pudo cifrar la conexión con el servidor de correo (certificado)');
                }
                self::decir($f, "EHLO $yo", [250]);
            }
            if ($c['usuario'] !== '' && $c['clave'] !== '') {
                self::decir($f, 'AUTH LOGIN', [334]);
                self::decir($f, base64_encode($c['usuario']), [334]);
                self::decir($f, base64_encode($c['clave']), [235]);
            }
        } catch (Throwable $t) {
            @fclose($f);
            throw $t;
        }
        return $f;
    }

    /** El dominio del portal ('url_publica'), para presentarse ante el servidor de correo; vacío si no está. */
    private static function dominio(): string
    {
        $d = (string) parse_url((string) config('url_publica', ''), PHP_URL_HOST);
        return preg_match('/^[a-z0-9.-]+$/i', $d) ? $d : '';
    }

    /** Texto de una cabecera con tildes: =?UTF-8?B?...?= (los saltos de línea que traiga se quitan). */
    private static function cabecera(string $t): string
    {
        $t = trim(preg_replace('/[\r\n]+/', ' ', $t) ?? '');
        // Cada trozo codificado admite 75 letras como mucho: los textos largos van en varios.
        $trozos = [];
        while ($t !== '') {
            $x = mb_strcut($t, 0, 45, 'UTF-8'); // no parte una letra con tilde
            if ($x === '') {
                break;
            }
            $trozos[] = '=?UTF-8?B?' . base64_encode($x) . '?=';
            $t = substr($t, strlen($x));
        }
        return implode("\r\n ", $trozos);
    }

    private static function decir($f, string $linea, array $esperados): void
    {
        fwrite($f, $linea . "\r\n");
        self::esperar($f, $esperados);
    }

    /** Lee la respuesta (puede venir en varias líneas "250-...") y comprueba su código. */
    private static function esperar($f, array $esperados): void
    {
        $ultima = '';
        while (($l = fgets($f, 1024)) !== false) {
            $ultima = $l;
            if (microtime(true) > self::$vence) {
                throw new CorreoSinRespuesta('se acabó el tiempo para hablar con el servidor de correo');
            }
            if (strlen($l) < 4 || $l[3] !== '-') {
                break;
            }
        }
        if ($ultima === '') {
            throw new CorreoSinRespuesta('el servidor de correo no contestó');
        }
        $codigo = (int) substr($ultima, 0, 3);
        if (!in_array($codigo, $esperados, true)) {
            $detalle = preg_match('/^\d{3} (\d\.\d+\.\d+)/', $ultima, $m) ? ' ' . $m[1] : '';
            throw new RuntimeException('el servidor de correo respondió ' . ($codigo ? $codigo . $detalle : 'algo inesperado'), $codigo);
        }
    }
}
