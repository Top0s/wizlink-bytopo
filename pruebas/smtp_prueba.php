<?php
// Un servidor SMTP de prueba, con TLS y un certificado inventado, para pruebas/avisos_correo.php. Solo escucha en
// 127.0.0.1 y nunca manda nada: guarda lo que recibe en un archivo. Acepta solo el buzón «avisos@ejemplo.com» con la
// contraseña de prueba que se le pasa.
// Uso: php smtp_prueba.php <certificado.pem> <puerto> <archivo donde guarda> <contraseña de prueba>
declare(strict_types=1);

[, $cert, $puerto, $salida, $clave] = $argv;
$ctx = stream_context_create(['ssl' => ['local_cert' => $cert, 'verify_peer' => false]]);
$srv = stream_socket_server('ssl://127.0.0.1:' . $puerto, $no, $err, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if ($srv === false) { fwrite(STDERR, "no se pudo escuchar: $err\n"); exit(1); }
file_put_contents($salida, '');
while (true) {
    $c = @stream_socket_accept($srv, 60);
    if ($c === false) continue;
    $decir = fn(string $l) => fwrite($c, $l . "\r\n");
    $decir('220 smtp.prueba ESMTP');
    $paso = ''; $usuario = ''; $datos = false; $msg = ''; $rcpt = [];
    while (($l = fgets($c, 4096)) !== false) {
        if ($datos) {
            if ($l === ".\r\n") { $datos = false; file_put_contents($salida, "RCPT:" . implode(',', $rcpt) . "\n" . $msg . "\n=====FIN=====\n", FILE_APPEND); $decir('250 OK guardado'); continue; }
            $msg .= $l; continue;
        }
        $t = rtrim($l, "\r\n");
        if ($paso === 'usuario') { $usuario = base64_decode($t); $paso = 'clave'; $decir('334 UGFzc3dvcmQ6'); continue; }
        if ($paso === 'clave') { $paso = ''; if ($usuario === 'avisos@ejemplo.com' && base64_decode($t) === $clave) $decir('235 OK'); else $decir('535 credenciales'); continue; }
        if (str_starts_with($t, 'EHLO')) { fwrite($c, "250-smtp.prueba\r\n250 AUTH LOGIN\r\n"); continue; }
        if ($t === 'AUTH LOGIN') { $paso = 'usuario'; $decir('334 VXNlcm5hbWU6'); continue; }
        if (str_starts_with($t, 'MAIL FROM:')) { $decir('250 OK'); continue; }
        if (str_starts_with($t, 'RCPT TO:')) { $rcpt[] = substr($t, 8); $decir('250 OK'); continue; }
        if ($t === 'DATA') { $datos = true; $msg = ''; $decir('354 adelante'); continue; }
        if ($t === 'QUIT') { $decir('221 adios'); break; }
        $decir('500 no entiendo');
    }
    fclose($c);
}
