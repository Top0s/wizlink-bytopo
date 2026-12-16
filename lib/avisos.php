<?php
// wizlink.bytopo.net · los avisos por correo cuando las corridas no llegan (Iván, 16-dic: A1, B1, C1, D1).
//   - Una tarea programada de Hostinger corre lib/tarea_avisos.php cada 15 minutos. Revisa con la misma regla del aviso
//     amarillo de «Corridas»: según el horario, ya pasó lo que dura una corrida y una hora más y no llegó.
//   - B1: un correo cuando falta la primera, un recordatorio cada 4 horas mientras no llegue ninguna, y uno cuando
//     vuelven a llegar.
//   - C1: un correo cuando la corrida más nueva trae a la corrida automática en pausa (una vez por corrida).
//   - Si un correo no sale (por ejemplo, la contraseña del buzón cambió), la revisión lo intenta otra vez como máximo
//     una vez por hora, para no insistir contra el servidor de correo.
//   - Lo que se mandó y cómo salió queda en wizlink-private/estado/avisos.json (los últimos 30) y en la bitácora.
//   - Solo lee las corridas guardadas: no cambia nada ni le avisa nada a WizLink.

declare(strict_types=1);

require_once __DIR__ . '/base.php';
require_once __DIR__ . '/almacen.php';
require_once __DIR__ . '/horario.php';
require_once __DIR__ . '/correo.php';

const AVISO_RECORDATORIO_HORAS = 4;
const AVISO_REINTENTO_MINUTOS = 60;
const AVISO_HISTORIAL = 30;
/** Si la última revisión es más vieja que esto, la tarea programada no está corriendo. */
const AVISO_REVISION_VIEJA_MINUTOS = 40;

function archivo_avisos(): string
{
    return carpeta('estado') . '/avisos.json';
}

function estado_avisos(): array
{
    return leer_json(archivo_avisos()) ?? [];
}

// ------------------------------------------------------------------ qué toca avisar (sin enviar nada)

/** Las horas del horario entre $desde (sin incluirla) y $hasta (sin incluirla), hasta 8 días atrás: [['ts', 'tipo'], ...]. */
function turnos_entre(int $desde, int $hasta): array
{
    $l = [];
    $inicio = max($desde, $hasta - 8 * 86400);
    for ($dia = (int)strtotime('today', $inicio); $dia <= $hasta; $dia = (int)strtotime('tomorrow', $dia)) {
        foreach (horario_del_dia(date('j', $dia) === '1') as [$h, $m, $tipo]) {
            $ts = (int)strtotime(sprintf('%s %02d:%02d', date('Y-m-d', $dia), $h, $m));
            if ($ts > $desde && $ts < $hasta) $l[] = ['ts' => $ts, 'tipo' => $tipo];
        }
    }
    return $l;
}

/** Las horas del horario que ya debieron llegar a $ahora y que empezaron después de $desde (la última que llegó). */
function turnos_que_faltan(int $desde, int $ahora): array
{
    return array_values(array_filter(turnos_entre($desde, $ahora),
        fn($t) => $t['ts'] + (TIPOS_CORRIDA[$t['tipo']]['minutos'] + 60) * 60 <= $ahora));
}

/**
 * Lo que toca hacer en esta revisión, sin enviar nada. $corridas: las de listar_corridas() (la más nueva primero).
 * Devuelve ['correos' => [['clase', 'asunto', 'texto', 'html'], ...], 'estado' => el estado nuevo si todos salen].
 * Los datos de cada correo se arman aquí; enviarlos y guardar el estado es de ejecutar_revision().
 */
function revisar_avisos(array $corridas, array $estado, int $ahora): array
{
    $correos = [];
    $ultima = $corridas[0] ?? null;
    if ($ultima === null) return ['correos' => [], 'estado' => $estado];   // sin ninguna corrida, nada (como el aviso amarillo)
    $momento = momento_de((string)$ultima['clave']);

    // Volvieron a llegar: había un corte avisado y llegó alguna corrida que empezó después de la última de antes
    $falta = $estado['falta'] ?? null;
    if (is_array($falta) && $momento > (int)$falta['desde']) {
        $primera = $ultima;
        foreach ($corridas as $d) if (momento_de((string)$d['clave']) > (int)$falta['desde']) $primera = $d;
        $correos[] = correo_volvieron((int)$falta['desde'], $primera, $ahora);
        $falta = null;
    }

    // Faltan corridas (la misma regla del aviso amarillo de «Corridas»)
    $debio = ultima_que_debio_llegar($ahora);
    if ($debio !== null && $momento < $debio['ts']) {
        $faltan = turnos_que_faltan($momento, $ahora);
        if (!is_array($falta)) {
            $correos[] = correo_falta($ultima, $faltan, $ahora, false);
            $falta = ['desde' => $momento, 'aviso' => $ahora];
        } elseif ($ahora - (int)$falta['aviso'] >= AVISO_RECORDATORIO_HORAS * 3600) {
            $correos[] = correo_falta($ultima, $faltan, $ahora, true);
            $falta['aviso'] = $ahora;
        }
    }

    // La corrida automática en pausa, según la corrida más nueva (una vez por corrida)
    $pausa = (string)($ultima['pausa'] ?? '');
    $queHacer = (string)($ultima['que_hacer'] ?? '');
    if (!array_key_exists('pausa', $ultima) && function_exists('pausa_de_zip')) [$pausa, $queHacer] = pausa_de_zip(ruta_zip((string)$ultima['clave']));
    if ($pausa !== '' && ($estado['pausa'] ?? '') !== $ultima['clave']) {
        $correos[] = correo_pausa($ultima, $pausa, $queHacer, $ahora);
        $estado['pausa'] = (string)$ultima['clave'];
    }

    $estado['falta'] = $falta;
    return ['correos' => $correos, 'estado' => $estado];
}

// ------------------------------------------------------------------ el contenido de cada correo

/** «Operativa de hoy, 12:00 a. m.» */
function turno_texto(array $t, int $ahora): string
{
    return NOMBRES_TIPO[$t['tipo']] . ' de ' . cuando_corto($t['ts'], $ahora);
}

/** «ayer, 10:00 p. m. · Operativa · Terminó» */
function corrida_texto(array $d, int $ahora): string
{
    $r = (string)($d['resultado'] ?? '');
    $como = $r === 'detuvo' ? 'Se detuvo' : ($r === 'sin_resumen' ? 'Sin resumen' : (en_revisar($d) > 0 ? 'Terminó con algo para revisar' : 'Terminó'));
    return cuando_corto(momento_de((string)$d['clave']), $ahora) . ' · ' . NOMBRES_TIPO[tipo_de($d)] . ' · ' . $como;
}

/** Termina una frase con punto, salvo que ya termine en uno (las horas terminan en «a. m.» o «p. m.»). */
function con_punto(string $s): string
{
    return str_ends_with($s, '.') ? $s : $s . '.';
}

/** «2 días, 20 h 02 min», «10 h 45 min» o «35 min». */
function lapso_texto(int $s): string
{
    $s = max(0, $s);
    $d = intdiv($s, 86400);
    $h = intdiv($s % 86400, 3600);
    $m = intdiv($s % 3600, 60);
    $hm = $h > 0 || $d > 0 ? $h . ' h ' . sprintf('%02d', $m) . ' min' : $m . ' min';
    return $d > 0 ? $d . ($d === 1 ? ' día, ' : ' días, ') . $hm : $hm;
}

function correo_falta(array $ultima, array $faltan, int $ahora, bool $recordatorio): array
{
    $desde = momento_de((string)$ultima['clave']);
    $n = count($faltan);
    $prox = proxima_corrida($ahora);
    if ($recordatorio) {
        $asunto = 'WizLink: siguen sin llegar corridas (desde ' . cuando_corto($desde, $ahora) . ')';
        $titulo = 'Siguen sin llegar corridas: ' . ($n === 1 ? 'falta 1' : 'faltan ' . $n);
    } elseif ($n <= 1) {
        $t = $faltan[0] ?? ['ts' => $desde, 'tipo' => 'op'];
        $asunto = 'WizLink: no llegó la corrida ' . NOMBRES_TIPO[$t['tipo']] . ' de las ' . hora($t['ts']);
        $titulo = 'No llegó la corrida ' . turno_texto($t, $ahora);
    } else {
        $asunto = 'WizLink: no llegaron ' . $n . ' corridas (desde ' . cuando_corto($desde, $ahora) . ')';
        $titulo = 'No llegaron ' . $n . ' corridas';
    }
    $lista = implode(', ', array_map(fn($t) => turno_texto($t, $ahora), array_slice($faltan, -6)));
    $parrafo = $n <= 1 && !$recordatorio
        ? 'Según el horario, ya debió llegar a wizlink.bytopo.net (empezó, pasó lo que suele durar y una hora más) y no llegó.'
        : 'Desde la de ' . cuando_corto($desde, $ahora) . ', no llegó ninguna. ' . con_punto(($n > 6 ? 'Las últimas que faltan: ' : 'Faltan: ') . $lista);
    $datos = [
        ['Última que llegó', corrida_texto($ultima, $ahora)],
        ['Próxima en el horario', cuando_corto($prox['ts'], $ahora) . ' · ' . NOMBRES_TIPO[$prox['tipo']]],
    ];
    $revisar = [
        'Que WizLink esté abierto y con la corrida automática encendida (no en pausa).',
        'Que BlueZone esté conectado a Wizard (Connect).',
        'Que la máquina virtual tenga internet.',
    ];
    return armar_correo('falta', $asunto, 'atencion', $titulo, $parrafo, $datos, $revisar,
        'Mientras no llegue ninguna, llega un recordatorio cada ' . AVISO_RECORDATORIO_HORAS . ' horas.');
}

function correo_volvieron(int $desde, array $primera, int $ahora): array
{
    $llego = momento_de((string)$primera['clave']);
    // Las horas que se perdieron: las del horario entre la última de antes y la que llegó (que cuenta desde 10 minutos antes de su hora)
    $perdidas = turnos_entre($desde, $llego - 600);
    $n = count($perdidas);
    $parrafo = 'Llegó la corrida ' . NOMBRES_TIPO[tipo_de($primera)] . ' de ' . cuando_corto($llego, $ahora) . ' '
        . ($n === 0 ? '' : con_punto('Durante el corte ' . ($n === 1 ? 'faltó 1: ' : 'faltaron ' . $n . ($n > 8 ? '; las últimas: ' : ': '))
            . implode(', ', array_map(fn($t) => turno_texto($t, $ahora), array_slice($perdidas, -8)))) . ' ')
        . 'WizLink no recupera las corridas perdidas.';
    $datos = [
        ['Llegó', corrida_texto($primera, $ahora)],
        ['Sin corridas', 'desde ' . cuando_corto($desde, $ahora) . ', durante ' . lapso_texto($llego - $desde)],
    ];
    return armar_correo('volvieron', 'WizLink: las corridas volvieron a llegar', 'exito', 'Las corridas volvieron a llegar', $parrafo, $datos, [], '');
}

function correo_pausa(array $ultima, string $pausa, string $queHacer, int $ahora): array
{
    $datos = [
        ['Corrida que lo reportó', corrida_texto($ultima, $ahora)],
        // Sin enlaces: el motivo llega con la llave de subida, y en un correo un enlace se vuelve clicable
        ['Motivo que reportó WizLink', preg_replace('~(https?://|www\.)\S+~i', '[enlace quitado]', $pausa)],
        // Solo uno de los textos que escribe WizLink; cualquier otro se cambia por una indicación fija (como en «Corridas»)
        ['Qué hacer en la máquina virtual', que_hacer_conocido($queHacer)],
    ];
    return armar_correo('pausa', 'WizLink: la corrida automática está en pausa', 'error', 'WizLink reportó la corrida automática en pausa',
        'Mientras siga en pausa, WizLink no corre ninguna corrida más.', $datos, [],
        'Mientras no lleguen corridas, llega un recordatorio cada ' . AVISO_RECORDATORIO_HORAS . ' horas.');
}

function correo_prueba(int $ahora): array
{
    return armar_correo('prueba', 'WizLink: correo de prueba', 'info', 'Correo de prueba',
        'Este correo confirma que los avisos de WizLink llegan a esta dirección. No hace falta hacer nada.',
        [['Enviado', cuando_corto($ahora, $ahora)]], [], '');
}

/**
 * Un correo con texto y HTML. $tono: 'atencion', 'error', 'exito' o 'info' (con su símbolo, nunca solo el color).
 * Todo lo que viene de afuera (el motivo de la pausa) se escapa. Estilos en línea: los programas de correo quitan los demás.
 */
function armar_correo(string $clase, string $asunto, string $tono, string $titulo, string $parrafo, array $datos, array $revisar, string $pie): array
{
    $simbolo = ['atencion' => '!', 'error' => '!', 'exito' => '✓', 'info' => 'i'][$tono];
    $colores = [
        'atencion' => ['#FFF4D6', '#B98A1C', '#6B4A00'], 'error' => ['#FDECEE', '#D0606C', '#A61F2E'],
        'exito' => ['#E8F5EE', '#4E9C74', '#176B45'], 'info' => ['#EAF4FC', '#5C8FC9', '#0B3F80'],
    ][$tono];
    $pieFijo = 'Aviso automático de wizlink.bytopo.net. Le llega porque su dirección está en «Avisos».' . ($pie !== '' ? ' ' . $pie : '');

    $texto = $simbolo . ' ' . $titulo . "\n\n" . $parrafo . "\n\n";
    foreach ($datos as [$k, $v]) $texto .= $k . ': ' . $v . "\n";
    if ($revisar) {
        $texto .= "\nQué revisar en la máquina virtual:\n";
        foreach ($revisar as $i => $r) $texto .= ($i + 1) . '. ' . $r . "\n";
    }
    $texto .= "\nVer las corridas: " . SITIO_URL . "\n\n" . $pieFijo . "\n";

    $dl = '';
    foreach ($datos as [$k, $v]) {
        $dl .= '<p style="margin:0 0 10px"><span style="font-size:13px;color:#4A5869">' . h($k) . '</span><br><strong>' . h($v) . '</strong></p>';
    }
    $ol = '';
    if ($revisar) {
        $ol = '<p style="margin:14px 0 4px"><strong>Qué revisar en la máquina virtual</strong></p><ol style="margin:0 0 14px;padding-left:20px">';
        foreach ($revisar as $r) $ol .= '<li>' . h($r) . '</li>';
        $ol .= '</ol>';
    }
    $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="color-scheme" content="light dark"><title>' . h($asunto) . '</title></head>'
        . '<body style="margin:0;background:#F5F7FA;color:#172338;font:15px/1.5 \'Segoe UI\',Arial,sans-serif">'
        . '<div style="max-width:560px;margin:0 auto;padding:16px">'
        . '<div style="background:#FFFFFF;border:1px solid #D7DFE8;border-radius:10px;overflow:hidden">'
        . '<div style="background:#00214D;color:#FFFFFF;padding:12px 18px;font-weight:700">WizLink <span style="color:#F5B51B">Corridas</span></div>'
        . '<div style="padding:18px">'
        . '<p style="margin:0 0 14px;padding:10px 12px;border:1px solid ' . $colores[1] . ';border-left:5px solid ' . $colores[1] . ';border-radius:8px;background:' . $colores[0] . ';color:' . $colores[2] . ';font-weight:700">'
        . h($simbolo . ' ' . $titulo) . '</p>'
        . '<p style="margin:0 0 14px">' . h($parrafo) . '</p>' . $dl . $ol
        . '<p style="margin:16px 0 0"><a href="' . h(SITIO_URL) . '" style="display:inline-block;background:#003A7F;color:#FFFFFF;text-decoration:none;padding:10px 16px;border-radius:8px;font-weight:600">Ver las corridas</a></p>'
        . '<p style="margin:16px 0 0;font-size:12.5px;color:#4A5869">' . h($pieFijo) . '</p>'
        . '</div></div></div></body></html>';
    return ['clase' => $clase, 'asunto' => $asunto, 'texto' => $texto, 'html' => $html];
}

// ------------------------------------------------------------------ revisar y enviar

/** Anota un correo en el historial (el más nuevo primero, los últimos 30) y en la bitácora. */
function anotar_envio(array &$estado, array $correo, int $ahora, string $error, int $destinos): void
{
    $h = is_array($estado['historial'] ?? null) ? $estado['historial'] : [];
    array_unshift($h, ['cuando' => $ahora, 'clase' => $correo['clase'], 'asunto' => $correo['asunto'], 'error' => $error, 'destinos' => $destinos]);
    $estado['historial'] = array_slice($h, 0, AVISO_HISTORIAL);
    registrar('avisos: ' . $correo['clase'] . ($error === '' ? ' enviado a ' . $destinos : ' no salió: ' . $error));
}

/**
 * La revisión de la tarea programada: mira las corridas, manda lo que toque y guarda el estado. $enviar: la función que
 * manda (en las pruebas, una inventada). Si un correo no sale, el estado no avanza para ese correo y se vuelve a probar
 * en la próxima revisión, pero no antes de una hora.
 */
function ejecutar_revision(int $ahora, ?callable $enviar = null): array
{
    $enviar ??= fn(array $c, array $m) => enviar_smtp($c, $m['asunto'], $m['texto'], $m['html'], $ahora);
    return con_candado_archivo('avisos.candado', function () use ($ahora, $enviar) {
        $estado = estado_avisos();
        $estado['revision'] = $ahora;
        $c = config_correo();
        $falta = falta_para_enviar($c);
        $ultimoFallo = (int)($estado['ultimo_fallo'] ?? 0);
        if ($falta === '' && $ahora - $ultimoFallo >= AVISO_REINTENTO_MINUTOS * 60) {
            $corridas = listar_corridas((int)strtotime('-8 days', $ahora));
            $r = revisar_avisos($corridas, $estado, $ahora);
            $fallo = '';
            foreach ($r['correos'] as $m) {
                $error = (string)$enviar($c, $m);
                anotar_envio($r['estado'], $m, $ahora, $error, count($c['destinos']));
                if ($error !== '') { $fallo = $error; break; }
            }
            if ($fallo === '') {
                $estado = $r['estado'];
                $estado['ultimo_fallo'] = 0;
            } else {
                // No avanza: el correo que no salió se vuelve a probar (con el historial y la revisión anotados)
                $estado['historial'] = $r['estado']['historial'];
                $estado['ultimo_fallo'] = $ahora;
            }
        }
        $estado['falta_config'] = $falta;
        escribir_json(archivo_avisos(), $estado);
        return $estado;
    });
}

/** El botón «Enviar correo de prueba»: como máximo uno por minuto. Devuelve '' si salió, o por qué no. */
function enviar_prueba(int $ahora, ?callable $enviar = null): string
{
    $enviar ??= fn(array $c, array $m) => enviar_smtp($c, $m['asunto'], $m['texto'], $m['html'], $ahora);
    return con_candado_archivo('avisos.candado', function () use ($ahora, $enviar) {
        $estado = estado_avisos();
        if ($ahora - (int)($estado['prueba'] ?? 0) < 60) return 'Espere un minuto antes de enviar otra prueba.';
        $c = config_correo();
        $falta = falta_para_enviar($c);
        if ($falta !== '') return $falta;
        $m = correo_prueba($ahora);
        $error = (string)$enviar($c, $m);
        $estado['prueba'] = $ahora;
        anotar_envio($estado, $m, $ahora, $error, count($c['destinos']));
        if ($error === '') $estado['ultimo_fallo'] = 0;   // si el buzón ya funciona, la revisión no espera la hora
        escribir_json(archivo_avisos(), $estado);
        return $error;
    });
}
