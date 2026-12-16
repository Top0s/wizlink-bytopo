<?php
// wizlink.bytopo.net · los avisos por correo cuando las corridas no llegan (Iván, 16-dic: A1, B1, C1, D1).
//   - Una tarea programada de Hostinger corre lib/tarea_avisos.php cada 15 minutos. Revisa con la misma regla del aviso
//     amarillo de «Corridas»: según el horario, ya pasó lo que dura una corrida y una hora más y no llegó.
//   - B1: un correo cuando falta la primera, un recordatorio cada 4 horas mientras no llegue ninguna, y uno cuando
//     vuelven a llegar.
//   - C1: un correo cuando la corrida más nueva trae a la corrida automática en pausa (una vez por corrida).
//   - Dos listas (Iván, 16-dic): las alertas serias (todo lo de arriba) van a «destinos»; el correo por cualquier corrida
//     que llega con algo en revisar va solo a «destinos_revisar». Una lista vacía no recibe nada.
//   - Un correo por cada corrida que llega detenida («Se detuvo»; Iván, 16-dic), una vez por corrida, con lo que pasó y
//     qué hacer en las palabras fijas de los casos conocidos (nunca el texto suelto de WizLink, que puede traer datos).
//   - Si un correo no sale (por ejemplo, la contraseña del buzón cambió), la revisión lo intenta otra vez como máximo
//     una vez por hora, para no insistir contra el servidor de correo.
//   - Sin enlaces (Iván, 16-dic: solo él entra al sitio): ningún correo nombra la dirección del sitio ni lleva botones. En
//     su lugar, cada correo lleva las corridas del día: hora del horario, cómo salió, y su hora de inicio y de fin.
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
/** Solo se avisa una corrida detenida o con algo en revisar si empezó hace menos de estas horas (Iván, 16-dic). */
const AVISO_NUEVAS_HORAS = 24;
/** …y si llegó al sitio hace menos de estas horas (después de un correo que no salió, se reintenta en 1 hora). */
const AVISO_LLEGADA_HORAS = 2;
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
    contexto_turnos(turnos_del_dia((int)strtotime('today', $ahora), $corridas, $ahora), $ahora);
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

    // Lo que llegó desde la revisión anterior (Iván, 16-dic: solo en el momento, nada del pasado): las corridas detenidas
    // (a las serias) y las que terminaron con algo en revisar (solo a su lista), una vez cada una.
    $hasta = (int)($estado['avisos_hasta'] ?? 0);
    foreach (nuevas_para_avisar($corridas, $hasta, $ahora) as $d) {
        if (($d['resultado'] ?? '') === 'detuvo') $correos[] = correo_detenida($d, $ahora);
        elseif (en_revisar($d) > 0) $correos[] = correo_revisar($d, $ahora);
    }
    $estado['avisos_hasta'] = $ahora;
    unset($estado['detenidas'], $estado['revisadas']);   // las listas de 2.3.0 ya no se usan

    $estado['falta'] = $falta;
    return ['correos' => $correos, 'estado' => $estado];
}

/**
 * De $lista (corridas, la más nueva primero), las que toca avisar en esta revisión, de la más vieja a la más nueva. Iván,
 * 16-dic: solo lo que se detecta en el momento, nunca del pasado. Por eso solo cuenta una corrida que **llegó al sitio**
 * ('recibida') después de la revisión anterior ($hasta), y además hace menos de AVISO_LLEGADA_HORAS, y que empezó hace
 * menos de AVISO_NUEVAS_HORAS (un respaldo viejo que WizLink vuelve a mandar no avisa). La primera revisión ($hasta 0)
 * no avisa nada. Antes (2.3.0) se recordaban las ya avisadas en una lista con tope de 50, y las más viejas se olvidaban y
 * volvían a salir como nuevas.
 */
function nuevas_para_avisar(array $lista, int $hasta, int $ahora): array
{
    if ($hasta <= 0) return [];
    $desde = max($hasta, $ahora - AVISO_LLEGADA_HORAS * 3600);
    $nuevas = [];
    foreach (array_reverse($lista) as $d) {
        $llego = (int)($d['recibida'] ?? 0);
        if ($llego <= $desde || $llego > $ahora) continue;
        if (momento_de((string)$d['clave']) < $ahora - AVISO_NUEVAS_HORAS * 3600) continue;
        $nuevas[] = $d;
    }
    return $nuevas;
}

// ------------------------------------------------------------------ el contenido de cada correo

/** «Operativa de hoy, 12:00 a. m.» */
function turno_texto(array $t, int $ahora): string
{
    return NOMBRES_TIPO[$t['tipo']] . ' de ' . cuando_corto($t['ts'], $ahora);
}

/** Para el asunto: «de las 10:15 a. m.» si es de hoy; si no, con su día: «de ayer, 10:15 a. m.», «del 10 dic 2026, 10:15 a. m.». */
function cuando_asunto(int $ts, int $ahora): string
{
    if (date('Y-m-d', $ts) === date('Y-m-d', $ahora)) return 'de las ' . hora($ts);
    $c = cuando_corto($ts, $ahora);
    return str_starts_with($c, 'ayer') ? 'de ' . $c : 'del ' . $c;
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
        $asunto = 'WizLink: no llegó la corrida ' . NOMBRES_TIPO[$t['tipo']] . ' ' . cuando_asunto($t['ts'], $ahora);
        $titulo = 'No llegó la corrida ' . turno_texto($t, $ahora);
    } else {
        $asunto = 'WizLink: no llegaron ' . $n . ' corridas (desde ' . cuando_corto($desde, $ahora) . ')';
        $titulo = 'No llegaron ' . $n . ' corridas';
    }
    $lista = implode(', ', array_map(fn($t) => turno_texto($t, $ahora), array_slice($faltan, -6)));
    $parrafo = $n <= 1 && !$recordatorio
        ? 'Según el horario, ya debió llegar al respaldo (empezó, pasó lo que suele durar y una hora más) y no llegó.'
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

function correo_detenida(array $d, int $ahora): array
{
    $momento = momento_de((string)$d['clave']);
    // Lo que pasó, solo con los casos conocidos (sus textos son fijos); uno desconocido no se copia: se manda a mirar el sitio
    $caso = null;
    foreach (casos_explicados($d) as $e) if ($e['grave'] && $e['id'] !== 'otro') { $caso = $e; break; }
    $datos = [['Corrida', cuando_corto($momento, $ahora) . ' · ' . NOMBRES_TIPO[tipo_de($d)]]];
    $dur = segundos_de($d);
    if ($dur >= 0) $datos[] = ['Se detuvo después de', duracion_texto($dur)];
    if ($caso !== null) {
        $datos[] = ['Qué pasó', $caso['titulo'] . '. ' . $caso['que']];
        $datos[] = ['Qué hacer', $caso['hacer']];
    } else {
        $datos[] = ['Qué pasó', 'El motivo quedó en el diagnóstico de la corrida.'];
    }
    return armar_correo('detenida', 'WizLink: se detuvo la corrida ' . NOMBRES_TIPO[tipo_de($d)] . ' ' . cuando_asunto($momento, $ahora), 'error',
        'Se detuvo la corrida ' . NOMBRES_TIPO[tipo_de($d)] . ' de ' . cuando_corto($momento, $ahora),
        'La corrida llegó al respaldo, pero no terminó: WizLink la detuvo sin teclear nada más en Wizard. Lo que alcanzó a leer quedó en el respaldo de la corrida.',
        $datos, [], '');
}

function correo_revisar(array $d, int $ahora): array
{
    $momento = momento_de((string)$d['clave']);
    $n = en_revisar($d);
    $datos = [['Corrida', corrida_texto($d, $ahora)]];
    // Solo los títulos fijos de los casos conocidos y los códigos de sucursal; uno desconocido no copia el texto de WizLink
    $casos = casos_explicados($d);
    $lineas = [];
    $desconocidos = 0;
    foreach ($casos as $e) {
        if ($e['id'] === 'otro') { $desconocidos += $e['veces']; continue; }
        $donde = donde_texto($e);
        $lineas[] = $e['titulo'] . ($donde !== '' ? ' (' . $donde . ')' : '') . ($e['veces'] > 1 ? ' · ' . $e['veces'] . ' veces' : '');
    }
    if ($desconocidos > 0) $lineas[] = ($desconocidos === 1 ? 'Un caso' : $desconocidos . ' casos') . ' que el sitio todavía no conoce';
    if (count($lineas) === 0) $lineas[] = 'El detalle quedó en el diagnóstico de la corrida';
    foreach (array_slice($lineas, 0, 6) as $i => $l) $datos[] = [$i === 0 ? 'Qué quedó en revisar' : ' ', $l];
    if (count($lineas) > 6) $datos[] = [' ', 'y ' . (count($lineas) - 6) . ' más, en el diagnóstico de la corrida'];
    foreach ($casos as $e) if ($e['id'] !== 'otro') { $datos[] = ['Qué hacer', $e['hacer']]; break; }
    $tipo = NOMBRES_TIPO[tipo_de($d)];
    $c = armar_correo('revisar', 'WizLink: ' . ($n === 1 ? '1 en revisar' : $n . ' en revisar') . ' en la corrida ' . $tipo . ' ' . cuando_asunto($momento, $ahora), 'atencion',
        'La corrida ' . $tipo . ' de ' . cuando_corto($momento, $ahora) . ' terminó con ' . ($n === 1 ? '1 consulta' : $n . ' consultas') . ' en revisar',
        'Lo demás llegó a Unify. Lo que quedó en revisar no se descartó: queda en el respaldo de la corrida, con su explicación.', $datos, [], '');
    $c['lista'] = 'revisar';
    return $c;
}

function correo_prueba(int $ahora): array
{
    return armar_correo('prueba', 'WizLink: correo de prueba', 'info', 'Correo de prueba',
        'Este correo confirma que los avisos de WizLink llegan a esta dirección. No hace falta hacer nada.',
        [['Enviado', cuando_corto($ahora, $ahora)]], [], '');
}

/** Las corridas del día que lleva cada correo: la guarda la revisión antes de armar los correos. [filas, ahora] o []. */
function contexto_turnos(?array $filas = null, ?int $ahora = null): array
{
    static $c = [];
    if ($filas !== null) $c = ['filas' => $filas, 'ahora' => (int)$ahora];
    return $c;
}

/** Colores de cada estado de un turno en el correo: [texto, fondo]. Siempre con su símbolo y su palabra. */
const COLORES_TURNO_CORREO = [
    'ok' => ['#176B45', '#E8F5EE'], 'rev' => ['#6B4A00', '#FFF4D6'], 'det' => ['#A61F2E', '#FDECEE'], 'sin' => ['#344256', '#EEF1F5'],
    'falta' => ['#A61F2E', '#FDECEE'], 'curso' => ['#0B3F80', '#EAF4FC'], 'pend' => ['#4A5869', '#EEF1F5'],
];

/** El estilo de letra de cada celda: Outlook de escritorio no lo hereda del cuerpo. */
const LETRA_CORREO = "font-family:'Segoe UI',Arial,Helvetica,sans-serif;";

/**
 * Las corridas del día (Iván, 16-dic): cada hora del horario con su tipo, cómo salió y su hora de inicio y de fin (el fin
 * es el inicio más lo que duró, a la hora de Nicaragua). Símbolo y palabra, nunca solo el color. Devuelve [texto, html].
 */
function tabla_turnos_correo(): array
{
    $c = contexto_turnos();
    if (!isset($c['filas']) || count($c['filas']) === 0) return ['', ''];
    $ahora = $c['ahora'];
    $L = LETRA_CORREO;
    $texto = "\nCorridas de hoy (" . fecha_corta($ahora) . ", hora de Nicaragua):\n";
    $th = fn(string $t) => '<th align="left" style="' . $L . 'padding:8px 7px;font-size:11px;letter-spacing:.5px;text-transform:uppercase;color:#4A5869;font-weight:600">' . $t . '</th>';
    $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0 6px"><tr><td style="' . $L . 'font-size:16px;font-weight:700;color:#172338">Corridas de hoy '
        . '<span style="font-size:13px;font-weight:400;color:#4A5869">· ' . h(fecha_corta($ahora)) . ' · hora de Nicaragua</span></td></tr></table>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;font-size:13.5px">'
        . '<tr bgcolor="#F0F3F7" style="background:#F0F3F7">' . $th('Hora') . $th('Corrida') . $th('Resultado') . $th('Inicio · fin') . '</tr>';
    foreach ($c['filas'] as $k => $f) {
        [$simbolo, $palabra] = ESTADOS_TURNO[$f['estado']];
        $d = $f['corrida'];
        if ($f['estado'] === 'rev') $palabra = 'Terminó · ' . en_revisar($d) . ' en revisar';
        $inicio = $d !== null ? momento_de((string)$d['clave']) : 0;
        $seg = $d !== null ? segundos_de($d) : -1;
        $ini = $inicio > 0 ? hora($inicio) : '—';
        $fin = $inicio > 0 && $seg >= 0 ? hora($inicio + $seg) : '—';
        $tipo = NOMBRES_TIPO[$f['tipo']];
        [$ct, $cf] = COLORES_TURNO_CORREO[$f['estado']];
        $texto .= '- ' . hora($f['ts']) . ' · ' . $tipo . ' · ' . $simbolo . ' ' . $palabra . ' · inicio ' . $ini . ' · fin ' . $fin . "\n";
        $fondo = $k % 2 ? '#FAFBFD' : '#FFFFFF';
        $td = $L . 'padding:8px 7px;border-top:1px solid #E3E8EF;color:#172338;';
        $html .= '<tr bgcolor="' . $fondo . '" style="background:' . $fondo . '">'
            . '<td style="' . $td . 'font-weight:600">' . h(hora($f['ts'])) . '</td>'
            . '<td style="' . $td . '">' . h($tipo) . '</td>'
            . '<td style="' . $td . '"><span style="display:inline-block;padding:2px 9px;border-radius:999px;background:' . $cf . ';color:' . $ct . ';font-weight:600;font-size:12.5px">'
            . h($simbolo . ' ' . $palabra) . '</span></td>'
            // Inicio y fin en dos renglones: así la tabla cabe en un teléfono
            . '<td style="' . $td . 'color:#344256;white-space:nowrap">' . ($ini === '—' ? '—' : h($ini) . '<br>' . h($fin)) . '</td></tr>';
    }
    return [$texto, $html . '</table>'];
}

/**
 * Un correo con texto y HTML, con el diseño E1 (Iván, 16-dic): encabezado azul, una banda de color con la alerta, los datos
 * en una tabla, qué revisar, las corridas de hoy y un pie gris. Todo con tablas y estilos en línea, que es lo que respetan
 * Outlook de escritorio, Gmail y los teléfonos. $tono: 'atencion', 'error', 'exito' o 'info' (con su símbolo, nunca solo
 * el color). Sin enlaces. Todo lo que viene de afuera (el motivo de la pausa) se escapa.
 */
function armar_correo(string $clase, string $asunto, string $tono, string $titulo, string $parrafo, array $datos, array $revisar, string $pie): array
{
    $simbolo = ['atencion' => '!', 'error' => '✕', 'exito' => '✓', 'info' => 'i'][$tono];
    $banda = ['atencion' => '#8A5A00', 'error' => '#A61F2E', 'exito' => '#176B45', 'info' => '#0B3F80'][$tono];
    $etiqueta = ['falta' => 'Alerta seria', 'detenida' => 'Alerta seria', 'pausa' => 'Alerta seria', 'volvieron' => 'Se recuperó',
        'revisar' => 'Para revisar', 'prueba' => 'Correo de prueba'][$clase] ?? 'Aviso';
    $ctx = contexto_turnos();
    $ahora = (int)($ctx['ahora'] ?? time());
    $lista = $clase === 'revisar' ? 'en la lista «Cualquier revisar»' : ($clase === 'prueba' ? 'en una de las listas de avisos' : 'en la lista de alertas serias');
    $pieFijo = 'Aviso automático de WizLink. Le llega porque su dirección está ' . $lista . '.' . ($pie !== '' ? ' ' . $pie : '');
    [$turnosTexto, $turnosHtml] = tabla_turnos_correo();

    $texto = $etiqueta . ': ' . $simbolo . ' ' . $titulo . "\n\n" . $parrafo . "\n\n";
    foreach ($datos as [$k, $v]) $texto .= (trim($k) === '' ? '- ' : $k . ': ') . $v . "\n";
    if ($revisar) {
        $texto .= "\nQué revisar en la máquina virtual:\n";
        foreach ($revisar as $i => $r) $texto .= ($i + 1) . '. ' . $r . "\n";
    }
    $texto .= $turnosTexto . "\n" . $pieFijo . "\n";

    $L = LETRA_CORREO;
    $filas = '';
    foreach ($datos as [$k, $v]) {
        $filas .= '<tr><td valign="top" width="38%" style="' . $L . 'padding:8px 12px 8px 0;border-bottom:1px solid #E3E8EF;color:#4A5869;font-size:13px">' . h(trim($k)) . '</td>'
            . '<td valign="top" style="' . $L . 'padding:8px 0;border-bottom:1px solid #E3E8EF;color:#172338;font-weight:600;font-size:14.5px">' . h($v) . '</td></tr>';
    }
    $ol = '';
    if ($revisar) {
        $items = '';
        foreach ($revisar as $i => $r) $items .= '<tr><td valign="top" width="22" style="' . $L . 'padding:3px 0;color:#003A7F;font-weight:700">' . ($i + 1) . '.</td><td style="' . $L . 'padding:3px 0;color:#172338;font-size:14.5px">' . h($r) . '</td></tr>';
        $ol = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:18px 0 0"><tr>'
            . '<td width="4" bgcolor="#003A7F" style="background:#003A7F;width:4px"></td>'
            . '<td bgcolor="#F5F7FA" style="background:#F5F7FA;padding:12px 16px">'
            . '<div style="' . $L . 'font-weight:700;color:#172338;margin-bottom:4px">Qué revisar en la máquina virtual</div>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0">' . $items . '</table></td></tr></table>';
    }
    $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark"><title>' . h($asunto) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#EEF1F5">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#EEF1F5" style="background:#EEF1F5"><tr><td align="center" style="padding:20px 6px">'
        . '<table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0" bgcolor="#FFFFFF" style="width:100%;max-width:640px;background:#FFFFFF;border:1px solid #D7DFE8;border-radius:12px;border-collapse:separate;overflow:hidden">'
        // El encabezado
        . '<tr><td bgcolor="#00214D" style="background:#00214D;padding:16px 24px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
        . '<td width="36" height="34" align="center" bgcolor="#F5B51B" style="' . $L . 'background:#F5B51B;color:#00214D;font-weight:800;font-size:17px;border-radius:8px;width:36px;height:34px">W</td>'
        . '<td style="' . $L . 'padding-left:10px;color:#FFFFFF;font-size:17px;font-weight:700">WizLink <span style="color:#F5B51B">Corridas</span></td>'
        . '<td align="right" style="' . $L . 'color:#C9D4E3;font-size:12.5px">Aviso automático · ' . h(fecha_corta($ahora)) . '</td>'
        . '</tr></table></td></tr>'
        // La banda de la alerta
        . '<tr><td bgcolor="' . $banda . '" style="background:' . $banda . ';padding:16px 24px">'
        . '<div style="' . $L . 'color:#FFFFFF;font-size:11.5px;letter-spacing:1px;text-transform:uppercase">' . h($etiqueta) . '</div>'
        . '<div style="' . $L . 'color:#FFFFFF;font-size:20px;font-weight:700;line-height:1.3">' . h($simbolo . ' ' . $titulo) . '</div></td></tr>'
        // El cuerpo
        . '<tr><td style="padding:20px 20px 24px">'
        . '<p style="' . $L . 'margin:0 0 14px;color:#172338;font-size:15px;line-height:1.5">' . h($parrafo) . '</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse">' . $filas . '</table>'
        . $ol . $turnosHtml
        . '</td></tr>'
        // El pie
        . '<tr><td bgcolor="#F5F7FA" style="' . $L . 'background:#F5F7FA;border-top:1px solid #E3E8EF;padding:14px 24px;color:#4A5869;font-size:12px;line-height:1.5">' . h($pieFijo) . '</td></tr>'
        . '</table></td></tr></table></body></html>';
    return ['clase' => $clase, 'lista' => 'serias', 'asunto' => $asunto, 'texto' => $texto, 'html' => $html];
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
                // Cada correo a su lista; si esa lista está vacía, no sale (y no se vuelve a intentar)
                $para = ($m['lista'] ?? 'serias') === 'revisar' ? $c['destinos_revisar'] : $c['destinos'];
                if (count($para) === 0) continue;
                $error = (string)$enviar(array_merge($c, ['destinos' => $para]), $m);
                anotar_envio($r['estado'], $m, $ahora, $error, count($para));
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

/**
 * El botón «Enviar prueba» de cada dirección (Iván, 16-dic): manda el correo de prueba solo a esa dirección, que tiene
 * que estar en una de las dos listas; como máximo uno por minuto a cada dirección. Sin $solo, a las dos listas.
 * Devuelve '' si salió, o por qué no.
 */
function enviar_prueba(int $ahora, ?callable $enviar = null, ?string $solo = null): string
{
    $enviar ??= fn(array $c, array $m) => enviar_smtp($c, $m['asunto'], $m['texto'], $m['html'], $ahora);
    return con_candado_archivo('avisos.candado', function () use ($ahora, $enviar, $solo) {
        $estado = estado_avisos();
        $c = config_correo();
        $falta = falta_para_enviar($c);
        if ($falta !== '') return $falta;
        $todos = todos_los_destinos($c);
        if ($solo !== null) {
            $i = array_search(strtolower($solo), array_map('strtolower', $todos), true);
            if ($i === false) return 'Esa dirección no está en ninguna lista.';
            $para = [$todos[$i]];
        } else {
            $para = $todos;
        }
        $llave = $solo !== null ? strtolower($para[0]) : '*';
        $pruebas = is_array($estado['pruebas'] ?? null) ? $estado['pruebas'] : [];
        foreach ($pruebas as $k => $v) if ($ahora - (int)$v >= 60) unset($pruebas[$k]);   // solo se guardan las del último minuto
        if (isset($pruebas[$llave]) || isset($pruebas['*'])) return 'Espere un minuto antes de enviar otra prueba a esa dirección.';
        contexto_turnos(turnos_del_dia((int)strtotime('today', $ahora), listar_corridas((int)strtotime('today', $ahora) - 600), $ahora), $ahora);
        $m = correo_prueba($ahora);
        $error = (string)$enviar(array_merge($c, ['destinos' => $para]), $m);
        $pruebas[$llave] = $ahora;
        $estado['pruebas'] = $pruebas;
        unset($estado['prueba']);
        anotar_envio($estado, $m, $ahora, $error, count($para));
        if ($error === '') $estado['ultimo_fallo'] = 0;   // si el buzón ya funciona, la revisión no espera la hora
        escribir_json(archivo_avisos(), $estado);
        return $error;
    });
}
