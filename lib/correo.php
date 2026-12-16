<?php
// wizlink.bytopo.net · el envío de los avisos por correo (Iván, 16-dic: A1).
//   - Sale de un buzón de bytopo.net en Hostinger, por SMTP con TLS (smtp.hostinger.com, puerto 465). No usa ningún
//     servicio externo ni pagado: es el correo que ya viene con el hosting.
//   - El buzón, su contraseña y las direcciones que reciben los avisos se escriben en la página «Avisos» y se guardan
//     en wizlink-private/estado/correo.json (solo para este usuario del servidor). La contraseña nunca se muestra,
//     nunca va a la bitácora y nunca está en GitHub.
//   - El servidor SMTP se puede cambiar en wizlink-private/config.php ('smtp_servidor', 'smtp_puerto'); 'smtp_ca' es solo
//     para la copia de prueba (el certificado inventado del servidor SMTP de prueba). Siempre con TLS y el certificado
//     revisado: nunca sin cifrar.
//   - Los correos no llevan datos de clientes (solo horas, tipos de corrida y los textos fijos de WizLink) ni enlaces:
//     solo Iván entra al sitio (16-dic).

declare(strict_types=1);

require_once __DIR__ . '/base.php';

const MAXIMO_DESTINOS = 5;

function archivo_correo(): string
{
    return carpeta('estado') . '/correo.json';
}

/**
 * Lo guardado: ['buzon' => '', 'clave' => '', 'destinos' => [], 'destinos_revisar' => []]. Dos listas (Iván, 16-dic):
 * 'destinos' recibe las alertas serias (no llegó, se detuvo, en pausa) y 'destinos_revisar', cualquier corrida con algo
 * en revisar.
 */
function config_correo(): array
{
    $c = leer_json(archivo_correo()) ?? [];
    return [
        'buzon' => is_string($c['buzon'] ?? null) ? $c['buzon'] : '',
        'clave' => is_string($c['clave'] ?? null) ? $c['clave'] : '',
        'destinos' => array_values(array_filter(is_array($c['destinos'] ?? null) ? $c['destinos'] : [], 'correo_valido')),
        'destinos_revisar' => array_values(array_filter(is_array($c['destinos_revisar'] ?? null) ? $c['destinos_revisar'] : [], 'correo_valido')),
    ];
}

function guardar_config_correo(array $c): void
{
    escribir_json(archivo_correo(), ['buzon' => $c['buzon'], 'clave' => $c['clave'], 'destinos' => array_values($c['destinos']),
        'destinos_revisar' => array_values($c['destinos_revisar'] ?? [])]);
}

/** Una dirección de correo bien escrita, sin saltos de línea ni nada que pueda colarse en los encabezados. */
function correo_valido($s): bool
{
    return is_string($s) && strlen($s) <= 254 && !preg_match('/[\r\n\s<>,;"]/', $s) && filter_var($s, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Las direcciones que se escribieron en la página, una por línea (también separadas por comas). Devuelve
 * [direcciones, error]: error es '' si todas sirven.
 */
function leer_destinos(string $texto): array
{
    $l = [];
    foreach (preg_split('/[\r\n,;]+/', $texto) ?: [] as $x) {
        $x = trim($x);
        if ($x === '') continue;
        if (!correo_valido($x)) return [[], 'Esta dirección no es válida: ' . mb_substr($x, 0, 80)];
        if (!in_array(strtolower($x), array_map('strtolower', $l), true)) $l[] = $x;
    }
    if (count($l) > MAXIMO_DESTINOS) return [[], 'Son más de ' . MAXIMO_DESTINOS . ' direcciones.'];
    return [$l, ''];
}

/** Todas las direcciones de las dos listas, sin repetir (para el correo de prueba). */
function todos_los_destinos(array $c): array
{
    $l = [];
    foreach (array_merge($c['destinos'], $c['destinos_revisar'] ?? []) as $d) if (!in_array(strtolower($d), array_map('strtolower', $l), true)) $l[] = $d;
    return $l;
}

/** Lo que falta para poder mandar: '' si está todo. */
function falta_para_enviar(array $c): string
{
    if ($c['buzon'] === '' || $c['clave'] === '') return 'Falta el buzón que envía o su contraseña.';
    if (count($c['destinos']) === 0 && count($c['destinos_revisar'] ?? []) === 0) return 'Falta al menos una dirección que reciba los avisos.';
    return '';
}

// ------------------------------------------------------------------ el mensaje

/** Un encabezado con acentos, como lo piden los correos (RFC 2047). */
function encabezado_utf8(string $s): string
{
    return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

/** El mensaje completo (encabezados y cuerpo, con texto y HTML), listo para el SMTP. */
function armar_mensaje(string $de, array $para, string $asunto, string $texto, string $html, int $ahora): string
{
    $frontera = 'wizlink-' . bin2hex(random_bytes(12));
    $dominio = substr(strrchr($de, '@') ?: '@bytopo.net', 1);
    $cab = [
        'Date: ' . date(DATE_RFC2822, $ahora),
        'From: ' . encabezado_utf8('WizLink Corridas') . ' <' . $de . '>',
        'To: ' . implode(', ', $para),
        'Subject: ' . encabezado_utf8($asunto),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $dominio . '>',
        'MIME-Version: 1.0',
        'Auto-Submitted: auto-generated',
        'X-Auto-Response-Suppress: All',
        'Content-Type: multipart/alternative; boundary="' . $frontera . '"',
    ];
    $parte = fn(string $tipo, string $cuerpo) => '--' . $frontera . "\r\n"
        . 'Content-Type: ' . $tipo . '; charset=UTF-8' . "\r\n" . 'Content-Transfer-Encoding: base64' . "\r\n\r\n"
        . rtrim(chunk_split(base64_encode($cuerpo), 76, "\r\n")) . "\r\n";
    return implode("\r\n", $cab) . "\r\n\r\n" . $parte('text/plain', $texto) . $parte('text/html', $html) . '--' . $frontera . "--\r\n";
}

// ------------------------------------------------------------------ el envío por SMTP

/**
 * Manda un mensaje por SMTP con TLS desde el buzón guardado. Devuelve '' si salió, o en palabras por qué no salió
 * (nunca con la contraseña). Un solo intento: si falla, la próxima revisión decide si vuelve a probar.
 * $cfg: 'smtp_servidor', 'smtp_puerto' y 'smtp_ca'; sin él, los de wizlink-private/config.php (o los de Hostinger).
 */
function enviar_smtp(array $c, string $asunto, string $texto, string $html, int $ahora, ?array $cfg = null): string
{
    $falta = falta_para_enviar($c);
    if ($falta !== '') return $falta;
    $cfg ??= config();   // en las pruebas sin servidor llega el servidor SMTP de prueba
    $servidor = (string)($cfg['smtp_servidor'] ?? 'smtp.hostinger.com');
    $puerto = (int)($cfg['smtp_puerto'] ?? 465);
    $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $servidor, 'SNI_enabled' => true];
    if (is_string($cfg['smtp_ca'] ?? null) && $cfg['smtp_ca'] !== '') $ssl['cafile'] = $cfg['smtp_ca'];
    $contexto = stream_context_create(['ssl' => $ssl]);
    $s = @stream_socket_client('ssl://' . $servidor . ':' . $puerto, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $contexto);
    if ($s === false) return 'No se pudo conectar con el servidor de correo (' . $servidor . ').';
    stream_set_timeout($s, 30);
    try {
        $leer = function () use ($s): array {
            $todo = '';
            while (($l = fgets($s, 1024)) !== false) {
                $todo .= $l;
                if (strlen($l) < 4 || $l[3] !== '-') break;
            }
            return [(int)substr($todo, 0, 3), trim($todo)];
        };
        $decir = function (string $linea, array $esperado, string $paso) use ($s, $leer): void {
            fwrite($s, $linea . "\r\n");
            [$cod] = $leer();
            if (!in_array($cod, $esperado, true)) throw new RuntimeException($paso . ' (código ' . $cod . ')');
        };
        [$cod] = $leer();
        if ($cod !== 220) throw new RuntimeException('El servidor de correo no respondió (código ' . $cod . ')');
        $decir('EHLO wizlink.bytopo.net', [250], 'El servidor de correo no aceptó el saludo');
        fwrite($s, "AUTH LOGIN\r\n");
        [$cod] = $leer();
        if ($cod !== 334) throw new RuntimeException('El servidor de correo no aceptó la entrada (código ' . $cod . ')');
        $decir(base64_encode($c['buzon']), [334], 'El servidor de correo no aceptó el buzón');
        fwrite($s, base64_encode($c['clave']) . "\r\n");
        [$cod] = $leer();
        if ($cod !== 235) throw new RuntimeException('El servidor de correo no aceptó el buzón o su contraseña (código ' . $cod . ')');
        $decir('MAIL FROM:<' . $c['buzon'] . '>', [250], 'El servidor de correo no aceptó el remitente');
        foreach ($c['destinos'] as $d) $decir('RCPT TO:<' . $d . '>', [250, 251], 'El servidor de correo no aceptó la dirección ' . $d);
        $decir('DATA', [354], 'El servidor de correo no aceptó el mensaje');
        $mensaje = armar_mensaje($c['buzon'], $c['destinos'], $asunto, $texto, $html, $ahora);
        // Una línea que empieza con un punto lleva otro punto delante (así lo pide SMTP)
        fwrite($s, preg_replace('/^\./m', '..', $mensaje) . ".\r\n");
        [$cod] = $leer();
        if ($cod !== 250) throw new RuntimeException('El servidor de correo no aceptó el mensaje (código ' . $cod . ')');
        @fwrite($s, "QUIT\r\n");
        return '';
    } catch (Throwable $e) {
        return $e instanceof RuntimeException ? $e->getMessage() . '.' : 'Falló el envío del correo.';
    } finally {
        @fclose($s);
    }
}
