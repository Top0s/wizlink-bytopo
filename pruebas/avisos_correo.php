<?php
// Comprobaciones sin servidor de los avisos por correo (Iván, 16-dic: A1, B1, C1, D1): qué correo toca en cada momento,
// su contenido, las direcciones, el envío por SMTP (contra un servidor de prueba en 127.0.0.1 que no manda nada) y la
// revisión completa en una copia temporal de lo privado. Corre con pruebas/correr.sh; no toca nada guardado.
declare(strict_types=1);

$fallas = 0; $total = 0;
function ok_c(bool $c, string $d): void { global $fallas, $total; $total++; if (!$c) { $fallas++; echo "FALLA: $d\n"; } }

// ------------------------------------------------------------------ la revisión completa, en una copia temporal
// (lo privado del sitio está junto a su carpeta: se copia lib/ a una carpeta temporal para no tocar ninguno de verdad)
if (($argv[1] ?? '') === '--copia') {
    require $argv[2] . '/lib/avisos.php';
    $mandados = [];
    $falla = '';
    $enviar = function (array $c, array $m) use (&$mandados, &$falla) { $mandados[] = $m['clase']; return $falla; };
    $t = fn(string $s) => (int)strtotime($s);
    $guardar = function (string $corrida, array $extra = []) {
        $clave = str_replace(' ', '_', $corrida);
        escribir_json(ruta_datos($clave), array_merge(['resultado' => 'termino', 'tipo' => 'op', 'pausa' => '', 'que_hacer' => '', 'forma' => DATOS_FORMA], $extra));
    };
    $res = [];
    $e = ejecutar_revision($t('2026-12-16 01:20'), $enviar);
    $res[] = ($e['falta_config'] ?? '') !== '' && $mandados === [];                 // 0: sin buzón ni direcciones, no manda nada
    guardar_config_correo(['buzon' => 'avisos@ejemplo.com', 'clave' => 'x', 'destinos' => ['uno@ejemplo.com', 'dos@ejemplo.com']]);
    $guardar('2026-12-15 22.00');
    $e = ejecutar_revision($t('2026-12-16 01:20'), $enviar);
    $res[] = $mandados === ['falta'] && $e['historial'][0]['destinos'] === 2;        // 1: falta la de las 12:00
    ejecutar_revision($t('2026-12-16 01:35'), $enviar);
    $res[] = $mandados === ['falta'];                                                 // 2: 15 minutos después, nada
    $falla = 'El servidor de correo no aceptó el buzón o su contraseña (código 535).';
    $e = ejecutar_revision($t('2026-12-16 05:20'), $enviar);
    $res[] = $mandados === ['falta', 'falta'] && (int)$e['ultimo_fallo'] > 0 && $e['historial'][0]['error'] !== '';   // 3: el recordatorio no salió
    ejecutar_revision($t('2026-12-16 05:35'), $enviar);
    $res[] = count($mandados) === 2;                                                  // 4: no insiste antes de una hora
    $falla = '';
    ejecutar_revision($t('2026-12-16 06:25'), $enviar);
    $res[] = count($mandados) === 3;                                                  // 5: a la hora lo intenta otra vez y sale
    ejecutar_revision($t('2026-12-16 06:40'), $enviar);
    $res[] = count($mandados) === 3;                                                  // 6: salió: el próximo recordatorio, en 4 horas
    $guardar('2026-12-16 09.00');
    $e = ejecutar_revision($t('2026-12-16 09:20'), $enviar);
    $res[] = end($mandados) === 'volvieron' && ($e['falta'] ?? null) === null;      // 7: volvieron a llegar
    $guardar('2026-12-16 12.30', ['pausa' => 'Tres corridas seguidas no pudieron empezar.', 'que_hacer' => 'Presione «Reanudar».']);
    ejecutar_revision($t('2026-12-16 12:50'), $enviar);
    ejecutar_revision($t('2026-12-16 13:05'), $enviar);
    $res[] = array_count_values($mandados)['pausa'] === 1;                            // 8: la pausa, una sola vez por corrida
    $falla = 'no';
    $res[] = enviar_prueba($t('2026-12-16 13:10'), $enviar) === 'no';                 // 9: la prueba dice por qué no salió
    $res[] = enviar_prueba($t('2026-12-16 13:10'), $enviar) === 'Espere un minuto antes de enviar otra prueba.';   // 10: una por minuto
    $falla = '';
    $res[] = enviar_prueba($t('2026-12-16 13:12'), $enviar) === '' && (int)(estado_avisos()['ultimo_fallo'] ?? 0) === 0;   // 11
    $json = (string)file_get_contents(archivo_avisos());
    $res[] = !str_contains($json, '"clave"') && (fileperms(archivo_correo()) & 0077) === 0;   // 12: el estado no lleva la contraseña; correo.json solo para el dueño
    echo json_encode($res);
    exit;
}

require dirname(__DIR__) . '/lib/avisos.php';
function t(string $s): int { return (int)strtotime($s); }
$c = fn(string $corrida, array $extra = []) => array_merge(['clave' => str_replace(' ', '_', $corrida), 'resultado' => 'termino', 'tipo' => 'op', 'pausa' => '', 'que_hacer' => ''], $extra);

// ------------------------------------------------------------------ qué toca (B1)
$corridas = [$c('2026-12-15 22.00')];
$r = revisar_avisos($corridas, [], t('2026-12-16 01:10'));
ok_c($r['correos'] === [], 'falta: a la 1:10 todavía no (la de las 12:00 dura 15 min y una hora más)');
$r = revisar_avisos($corridas, [], t('2026-12-16 01:20'));
ok_c(count($r['correos']) === 1 && $r['correos'][0]['asunto'] === 'WizLink: no llegó la corrida Operativa de las 12:00 a. m.', 'falta: a la 1:20, «no llegó la corrida Operativa de las 12:00 a. m.»');
ok_c(str_contains($r['correos'][0]['texto'], 'Última que llegó: ayer, 10:00 p. m. · Operativa · Terminó') && str_contains($r['correos'][0]['texto'], 'Próxima en el horario: hoy, 3:00 a. m. · Operativa'), 'falta: la última que llegó y la próxima');
ok_c(str_contains($r['correos'][0]['texto'], 'Que BlueZone esté conectado') && str_contains($r['correos'][0]['texto'], 'https://wizlink.bytopo.net/'), 'falta: qué revisar y el enlace al sitio');
$e = $r['estado'];
ok_c(revisar_avisos($corridas, $e, t('2026-12-16 05:10'))['correos'] === [], 'recordatorio: antes de 4 horas, nada');
$r = revisar_avisos($corridas, $e, t('2026-12-16 05:20'));
ok_c(count($r['correos']) === 1 && str_contains($r['correos'][0]['texto'], 'Siguen sin llegar corridas: faltan 2') && str_contains($r['correos'][0]['texto'], 'Operativa de hoy, 3:00 a. m.')
     && $r['correos'][0]['asunto'] === 'WizLink: siguen sin llegar corridas (desde ayer, 10:00 p. m.)', 'recordatorio: a las 4 horas, con las 2 que faltan');
$e = $r['estado'];
$r = revisar_avisos(array_merge([$c('2026-12-16 09.00')], $corridas), $e, t('2026-12-16 09:20'));
$v = $r['correos'][0] ?? ['texto' => '', 'asunto' => ''];
ok_c(count($r['correos']) === 1 && $v['asunto'] === 'WizLink: las corridas volvieron a llegar' && array_key_exists('falta', $r['estado']) && $r['estado']['falta'] === null, 'volvieron: un correo y el corte se cierra');
ok_c(str_contains($v['texto'], 'faltaron 4: Operativa de hoy, 12:00 a. m., Operativa de hoy, 3:00 a. m., Extendida 120 de hoy, 4:00 a. m., Operativa de hoy, 7:30 a. m.')
     && str_contains($v['texto'], 'durante 11 h 00 min'), 'volvieron: las 4 que se perdieron y cuánto duró el corte');
$r = revisar_avisos(array_merge([$c('2026-12-16 07.31')], $corridas), $e, t('2026-12-16 07:50'));
ok_c(str_contains($r['correos'][0]['texto'] ?? '', 'faltaron 3') && !str_contains($r['correos'][0]['texto'] ?? '', '7:30'), 'volvieron: la que empezó a las 7:31 es la de las 7:30, no se perdió');
$r = revisar_avisos([$c('2026-11-30 22.00')], [], t('2026-12-01 05:30'));
ok_c(str_contains($r['correos'][0]['asunto'] ?? '', 'no llegaron 2 corridas') && str_contains($r['correos'][0]['texto'], 'Extendida 365 de hoy, 1:00 a. m.'), 'día 1: con varias que faltan de una vez, las nombra (Ext. 365 de la 1:00)');
ok_c(revisar_avisos([], [], t('2026-12-16 09:00'))['correos'] === [], 'sin ninguna corrida guardada, nada');
ok_c(revisar_avisos([$c('2026-12-16 07.30')], [], t('2026-12-16 08:30'))['correos'] === [], 'al día, nada');

// ------------------------------------------------------------------ la pausa (C1)
$p = [$c('2026-12-16 07.30', ['pausa' => 'Wizard no respondió <b>', 'que_hacer' => 'Borre la carpeta de WizLink.'])];
$r = revisar_avisos($p, [], t('2026-12-16 08:00'));
$m = $r['correos'][0] ?? ['texto' => '', 'html' => '', 'asunto' => ''];
ok_c(count($r['correos']) === 1 && $m['asunto'] === 'WizLink: la corrida automática está en pausa', 'pausa: un correo');
ok_c(str_contains($m['html'], 'Wizard no respondió &lt;b&gt;') && !str_contains($m['html'], '<b>'), 'pausa: el motivo que llega de WizLink va escapado');
ok_c(str_contains($m['texto'], 'Revise el estado de la corrida automática directamente en WizLink.') && !str_contains($m['texto'], 'Borre la carpeta'), 'pausa: un «qué hacer» que WizLink no escribe no se manda como instrucción');
ok_c(revisar_avisos($p, $r['estado'], t('2026-12-16 08:15'))['correos'] === [], 'pausa: una sola vez por corrida');
$r2 = revisar_avisos([$c('2026-12-16 07.30', ['pausa' => 'Entre a https://otro.sitio.invalid/x o www.otro.invalid'])], [], t('2026-12-16 08:00'));
ok_c(!str_contains($r2['correos'][0]['texto'] . $r2['correos'][0]['html'], 'otro.sitio.invalid') && !str_contains($r2['correos'][0]['texto'], 'www.otro') && str_contains($r2['correos'][0]['texto'], '[enlace quitado]'), 'pausa: el motivo va sin enlaces');

// ------------------------------------------------------------------ las direcciones (D1)
ok_c(leer_destinos("uno@ejemplo.com\r\n dos@ejemplo.com ,UNO@ejemplo.com\n\n") === [['uno@ejemplo.com', 'dos@ejemplo.com'], ''], 'direcciones: una por línea o con comas, sin repetir');
ok_c(leer_destinos('no-es-correo')[1] !== '' && leer_destinos("a@ejemplo.com\nBcc: b@ejemplo.com")[1] !== '', 'direcciones: lo que no es una dirección no se guarda');
ok_c(str_contains(leer_destinos(implode("\n", array_map(fn($i) => "p$i@ejemplo.com", range(1, 6))))[1], 'más de 5'), 'direcciones: hasta 5');
ok_c(!correo_valido("a@ejemplo.com\r\nBcc: x@ejemplo.com") && !correo_valido('a b@ejemplo.com'), 'direcciones: nada que se cuele en los encabezados');

// ------------------------------------------------------------------ el mensaje
$msg = armar_mensaje('avisos@ejemplo.com', ['uno@ejemplo.com'], 'WizLink: no llegó', 'texto', '<p>html</p>', t('2026-12-16 09:00'));
ok_c(str_contains($msg, 'Subject: =?UTF-8?B?' . base64_encode('WizLink: no llegó') . '?=') && str_contains($msg, 'Auto-Submitted: auto-generated')
     && str_contains($msg, "To: uno@ejemplo.com\r\n") && !preg_match("/(?<!\r)\n/", $msg), 'mensaje: asunto con acentos, aviso automático y renglones CRLF');
$todos = $r['correos'][0]['texto'] . implode('', array_map(fn($x) => $x['texto'] . $x['html'] . $x['asunto'], array_merge(
    revisar_avisos($corridas, [], t('2026-12-16 01:20'))['correos'], [correo_prueba(t('2026-12-16 09:00')), $m, $v])));
ok_c(!preg_match('/\b(vos|tú|tenés|podés|revisá|fijate|Listo)\b/u', $todos), 'textos: con «usted», sin «vos» ni «tú» ni frases casuales');
ok_c(!preg_match('/\d{6,}/', strip_tags($todos)), 'textos: sin números de contrato ni de reserva');
ok_c(!str_contains($todos, 'm..') && !str_contains($todos, '..'), 'textos: sin puntos dobles después de «a. m.»');

// ------------------------------------------------------------------ el envío por SMTP, contra el servidor de prueba
$tmp = sys_get_temp_dir() . '/wizlink-smtp-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
$cert = $tmp . '/cert.pem';
// Con nombre alternativo «localhost», como piden los clientes TLS de hoy
$cnf = $tmp . '/openssl.cnf';
file_put_contents($cnf, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=DNS:localhost\nbasicConstraints=CA:TRUE\n");
$k = openssl_pkey_new(['private_key_bits' => 2048, 'config' => $cnf]);
$x = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $k, ['config' => $cnf]), null, $k, 1, ['config' => $cnf, 'x509_extensions' => 'ext']);
openssl_x509_export($x, $pemCert); openssl_pkey_export($k, $pemKey, null, ['config' => $cnf]);
file_put_contents($cert, $pemCert . $pemKey);
file_put_contents($tmp . '/ca.pem', $pemCert);
$puerto = 20000 + random_int(0, 9999);
$salida = $tmp . '/recibido.txt';
$claveSmtp = 'prueba-inventada-' . bin2hex(random_bytes(3));
$proc = proc_open([PHP_BINARY, __DIR__ . '/smtp_prueba.php', $cert, (string)$puerto, $salida, $claveSmtp], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(600000);
try {
    $cfg = ['smtp_servidor' => 'localhost', 'smtp_puerto' => $puerto, 'smtp_ca' => $tmp . '/ca.pem'];
    $cc = ['buzon' => 'avisos@ejemplo.com', 'clave' => 'equivocada', 'destinos' => ['uno@ejemplo.com', 'dos@ejemplo.com']];
    $mm = correo_falta($c('2026-12-15 22.00'), turnos_que_faltan(t('2026-12-15 22:00'), t('2026-12-16 01:20')), t('2026-12-16 01:20'), false);
    $err = enviar_smtp($cc, $mm['asunto'], $mm['texto'], $mm['html'], t('2026-12-16 01:20'), $cfg);
    ok_c(str_contains($err, 'contraseña') && !str_contains($err, 'equivocada'), 'smtp: una contraseña equivocada dice por qué, sin mostrarla');
    $cc['clave'] = $claveSmtp;
    $err = enviar_smtp($cc, $mm['asunto'], $mm['texto'], $mm['html'], t('2026-12-16 01:20'), $cfg);
    $rec = (string)file_get_contents($salida);
    ok_c($err === '' && str_contains($rec, 'RCPT:<uno@ejemplo.com>,<dos@ejemplo.com>'), 'smtp: sale a las dos direcciones (' . $err . ')');
    preg_match_all('/\r\n\r\n([A-Za-z0-9+\/=\r\n]+)\r\n--/', $rec, $partes);
    $cuerpo = implode('', array_map(fn($p) => base64_decode(str_replace("\r\n", '', $p)), $partes[1]));
    ok_c(str_contains($cuerpo, 'No llegó la corrida Operativa de hoy, 12:00 a. m.') && str_contains($cuerpo, '<a href="https://wizlink.bytopo.net/"'), 'smtp: llega el texto y el HTML');
    ok_c(!str_contains($rec, $claveSmtp), 'smtp: la contraseña no va dentro del mensaje');
    $err = enviar_smtp($cc, 'x', 'x', 'x', 0, ['smtp_servidor' => 'localhost', 'smtp_puerto' => $puerto]);
    ok_c(str_contains($err, 'No se pudo conectar'), 'smtp: un certificado que no se puede confirmar no se acepta (nunca sin revisar)');
    ok_c(enviar_smtp(['buzon' => '', 'clave' => '', 'destinos' => []], 'x', 'x', 'x', 0, $cfg) === 'Falta el buzón que envía o su contraseña.', 'smtp: sin buzón, lo dice');
} finally {
    proc_terminate($proc); proc_close($proc);
}

// ------------------------------------------------------------------ la revisión completa (en una copia temporal)
$copia = $tmp . '/public_html';
mkdir($copia . '/lib', 0700, true);
foreach (glob(dirname(__DIR__) . '/lib/*.php') as $f) copy($f, $copia . '/lib/' . basename($f));
$salidaCopia = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --copia ' . escapeshellarg($copia) . ' 2>&1');
$res = json_decode((string)$salidaCopia, true);
$nombres = ['sin buzón, nada', 'falta: manda', '15 min después, nada', 'recordatorio que no salió', 'no insiste antes de una hora', 'a la hora sale',
    'después, nada', 'volvieron', 'pausa una vez', 'la prueba dice por qué', 'una prueba por minuto', 'la prueba que sale limpia el fallo', 'sin contraseña en el estado; correo.json privado'];
if (!is_array($res) || count($res) !== count($nombres)) ok_c(false, 'revisión: la copia no respondió: ' . trim((string)$salidaCopia));
else foreach ($nombres as $i => $n) ok_c($res[$i] === true, 'revisión: ' . $n);
$tarea = shell_exec('cd /tmp && ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($copia . '/lib/tarea_avisos.php') . ' 2>&1');
ok_c(str_contains((string)$tarea, 'avisos: revisión hecha'), 'tarea: corre desde la línea de comandos');
exec('rm -rf ' . escapeshellarg($tmp));

echo $fallas === 0 ? "AVISOS POR CORREO PASA: $total comprobaciones.\n" : "AVISOS POR CORREO NO PASA: $fallas de $total.\n";
exit($fallas === 0 ? 0 : 1);
