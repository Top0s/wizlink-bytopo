<?php
// wizlink.bytopo.net · «Avisos»: a quién le llegan los correos cuando las corridas no llegan, y el buzón que los manda
// (Iván, 16-dic: D1). La revisión la hace la tarea programada (lib/tarea_avisos.php, cada 15 minutos); esta página
// solo guarda lo que se escribe, manda el correo de prueba y muestra los últimos correos.
// La contraseña del buzón se guarda en lo privado (wizlink-private/estado/correo.json) y nunca se vuelve a mostrar.

declare(strict_types=1);

require_once __DIR__ . '/lib/sesion.php';
require_once __DIR__ . '/lib/avisos.php';
require_once __DIR__ . '/lib/vista.php';

exigir_sesion();

$error = '';
$hecho = '';
$c = config_correo();
/** Las dos listas (Iván, 16-dic): las alertas serias y, aparte, cualquier corrida con algo en revisar. */
const LISTAS_AVISOS = ['serias' => ['destinos', 'Alertas serias'], 'revisar' => ['destinos_revisar', 'Cualquier revisar']];
$escrito = ['serias' => '', 'revisar' => ''];   // lo que se escribió en «Agregar» si no se pudo agregar
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $que = (string)($_POST['que'] ?? '');
    $lista = (string)($_POST['lista'] ?? '');
    $correo = trim(mb_substr((string)($_POST['correo'] ?? ''), 0, 300));
    if (!peticion_valida($_POST['ficha'] ?? null)) {
        $error = 'La página venció. Vuelva a intentarlo.';
    } elseif (($que === 'agregar' || $que === 'quitar') && !isset(LISTAS_AVISOS[$lista])) {
        $error = 'No se reconoce la lista.';
    } elseif ($que === 'agregar') {
        [$campo, $nombre] = LISTAS_AVISOS[$lista];
        $minus = array_map('strtolower', $c[$campo]);
        if ($correo === '') {
            $error = $nombre . ': escriba la dirección que quiere agregar.';
        } elseif (!correo_valido($correo)) {
            $error = $nombre . ': esta dirección no es válida: ' . $correo;
            $escrito[$lista] = $correo;
        } elseif (in_array(strtolower($correo), $minus, true)) {
            $error = $nombre . ': esa dirección ya está en la lista.';
        } elseif (count($c[$campo]) >= MAXIMO_DESTINOS) {
            $error = $nombre . ': la lista ya tiene ' . MAXIMO_DESTINOS . ' direcciones, el máximo. Quite una antes de agregar otra.';
        } else {
            $c[$campo][] = $correo;
            guardar_config_correo($c);
            registrar('avisos: dirección agregada a ' . $lista . ' (' . count($c[$campo]) . ')');
            $hecho = $nombre . ': dirección agregada. Use «Enviar prueba» para confirmar que le llega.';
        }
    } elseif ($que === 'quitar') {
        [$campo, $nombre] = LISTAS_AVISOS[$lista];
        $antes = count($c[$campo]);
        $c[$campo] = array_values(array_filter($c[$campo], fn($d) => strcasecmp($d, $correo) !== 0));
        if (count($c[$campo]) === $antes) {
            $error = $nombre . ': esa dirección ya no estaba en la lista.';
        } else {
            guardar_config_correo($c);
            registrar('avisos: dirección quitada de ' . $lista . ' (' . count($c[$campo]) . ')');
            $hecho = $nombre . ': dirección quitada' . (count($c[$campo]) === 0 ? '. Esta lista ya no recibe nada.' : '.');
        }
    } elseif ($que === 'buzon') {
        $buzon = trim((string)($_POST['buzon'] ?? ''));
        $clave = (string)($_POST['clave'] ?? '');
        if (!correo_valido($buzon)) {
            $error = 'El buzón no es una dirección de correo válida.';
        } elseif ($clave === '' && ($c['clave'] === '' || strcasecmp($buzon, $c['buzon']) !== 0)) {
            $error = 'Escriba la contraseña del buzón.';
        } elseif (strlen($clave) > 200 || preg_match('/[\r\n]/', $clave)) {
            $error = 'La contraseña no es válida.';
        } else {
            $c['buzon'] = $buzon;
            if ($clave !== '') $c['clave'] = $clave;
            guardar_config_correo($c);
            registrar('avisos: buzón guardado' . ($clave !== '' ? ' con su contraseña' : ''));
            $hecho = 'Buzón guardado. Use «Enviar prueba» junto a una dirección para confirmar que funciona.';
        }
    } elseif ($que === 'prueba') {
        try {
            $e = enviar_prueba(time(), null, $correo);
        } catch (Throwable $t) {
            $e = 'El sitio está ocupado. Vuelva a intentarlo en un momento.';
        }
        if ($e === '') $hecho = 'Correo de prueba enviado a ' . $correo . '. Revise esa bandeja de entrada (y la de correo no deseado).';
        else $error = 'El correo de prueba a ' . $correo . ' no salió. ' . $e;
    }
}
$estado = estado_avisos();
$ahora = time();

abrir_pagina('Avisos', true, 'avisos');
echo '<h1>Avisos por correo</h1>
<p class="ayuda">El sitio revisa cada 15 minutos. Hay dos listas: una para las alertas serias y otra, aparte, para cualquier corrida que llega con algo en revisar. Cada dirección tiene su botón para enviarle una prueba.</p>';
if ($error !== '') echo aviso('error', '<p>' . h($error) . '</p>');
if ($hecho !== '') echo aviso('exito', '<p>' . h($hecho) . '</p>');

// ---------------------------------------------------------------- cómo está
$revision = (int)($estado['revision'] ?? 0);
$falta = falta_para_enviar($c);
$ultimoEnviado = null;
foreach ($estado['historial'] ?? [] as $x) if (($x['error'] ?? '') === '' && ($x['clase'] ?? '') !== 'prueba') { $ultimoEnviado = (int)$x['cuando']; break; }
if ($falta !== '') {
    echo aviso('atencion', '<p><strong>Los avisos todavía no salen.</strong> ' . h($falta) . '</p>');
} elseif ($revision === 0) {
    echo aviso('atencion', '<p><strong>La revisión automática todavía no ha corrido.</strong> Falta crear la tarea programada en hPanel › Avanzado › Cron Jobs (cada 15 minutos).</p>');
} elseif ($ahora - $revision > AVISO_REVISION_VIEJA_MINUTOS * 60) {
    echo aviso('error', '<p><strong>La revisión automática se detuvo.</strong> La última fue ' . h(cuando_corto($revision, $ahora)) . ' Revise la tarea programada en hPanel › Avanzado › Cron Jobs.</p>');
} elseif ((int)($estado['ultimo_fallo'] ?? 0) > 0) {
    echo aviso('error', '<p><strong>El último aviso no salió.</strong> Se vuelve a intentar cada hora. Revise el buzón y su contraseña, y use «Enviar prueba» junto a una dirección.</p>');
} else {
    echo aviso('exito', '<p><strong>Todo en orden.</strong> La última revisión fue ' . h(cuando_corto($revision, $ahora))
        . ($ultimoEnviado !== null ? '. El último aviso salió ' . h(cuando_corto($ultimoEnviado, $ahora)) : '') . '</p>');   // termina en «m.»
}

// ---------------------------------------------------------------- quién recibe
$ficha = h(ficha());
$ayudas = [
    'serias' => 'Cuando una corrida no llega (pasó lo que dura y una hora más), con un recordatorio cada ' . AVISO_RECORDATORIO_HORAS . ' horas y otro cuando vuelven a llegar; cuando una corrida se detiene; y cuando WizLink reporta la corrida automática en pausa.',
    'revisar' => 'Un correo por cada corrida que termina con algo en revisar, con qué quedó y dónde. Solo a esta lista.',
];
echo '<h2>Quién recibe los avisos</h2>';
foreach (LISTAS_AVISOS as $lista => [$campo, $nombre]) {
    $n = count($c[$campo]);
    echo '<section class="lista-avisos" aria-labelledby="titulo-' . $lista . '">
  <h3 id="titulo-' . $lista . '">' . h($nombre) . ' <span class="cuenta-lista">' . $n . ' de ' . MAXIMO_DESTINOS . '</span></h3>
  <p class="ayuda nota-lista">' . h($ayudas[$lista]) . '</p>';
    if ($n === 0) {
        echo '<p class="lista-vacia"><span class="simbolo" aria-hidden="true">i</span>Ninguna dirección: esta lista no recibe nada.</p>';
    } else {
        echo '<ul class="correos">';
        foreach ($c[$campo] as $d) {
            $dh = h($d);
            echo '<li><span class="correo-dir">' . $dh . '</span><span class="correo-botones">'
                . '<form method="post"><input type="hidden" name="ficha" value="' . $ficha . '"><input type="hidden" name="que" value="prueba"><input type="hidden" name="correo" value="' . $dh . '">'
                . '<button type="submit" class="boton boton-secundario boton-chico" aria-label="Enviar prueba a ' . $dh . '">Enviar prueba</button></form>'
                . '<form method="post"><input type="hidden" name="ficha" value="' . $ficha . '"><input type="hidden" name="que" value="quitar"><input type="hidden" name="lista" value="' . $lista . '"><input type="hidden" name="correo" value="' . $dh . '">'
                . '<button type="submit" class="boton boton-quitar boton-chico" aria-label="Quitar ' . $dh . ' de ' . h($nombre) . '"><span aria-hidden="true">✕ </span>Quitar</button></form>'
                . '</span></li>';
        }
        echo '</ul>';
    }
    if ($n < MAXIMO_DESTINOS) {
        echo '<form method="post" class="agregar-correo">
  <input type="hidden" name="ficha" value="' . $ficha . '">
  <input type="hidden" name="que" value="agregar">
  <input type="hidden" name="lista" value="' . $lista . '">
  <label for="agregar-' . $lista . '">Agregar una dirección a ' . h($nombre) . '</label>
  <span class="agregar-fila"><input id="agregar-' . $lista . '" name="correo" type="email" required spellcheck="false" autocomplete="off" placeholder="nombre@empresa.com" value="' . h($escrito[$lista]) . '">'
            . '<button type="submit" class="boton"><span aria-hidden="true">+ </span>Agregar</button></span>
</form>';
    } else {
        echo '<p class="ayuda">La lista tiene el máximo de ' . MAXIMO_DESTINOS . ' direcciones. Quite una para agregar otra.</p>';
    }
    echo '</section>';
}

// ---------------------------------------------------------------- el buzón
echo '<h2>Buzón que envía</h2>
<p class="ayuda">Un buzón de bytopo.net en Hostinger (hPanel › Correos). La contraseña se guarda en lo privado del sitio y no se vuelve a mostrar.</p>
<form method="post" class="formulario formulario-ancho" autocomplete="off">
  <input type="hidden" name="ficha" value="' . $ficha . '">
  <input type="hidden" name="que" value="buzon">
  <label for="buzon">Buzón</label>
  <input id="buzon" name="buzon" type="email" value="' . h($c['buzon']) . '" placeholder="avisos@bytopo.net" required spellcheck="false">
  <label for="clave">Contraseña del buzón</label>
  <input id="clave" name="clave" type="password" autocomplete="new-password" placeholder="' . ($c['clave'] !== '' ? 'Guardada · escriba solo para cambiarla' : '') . '"' . ($c['clave'] === '' ? ' required' : '') . '>
  <div class="botones"><button type="submit" class="boton">Guardar buzón</button></div>
</form>';

// ---------------------------------------------------------------- los últimos correos
echo '<h2>Últimos correos</h2>';
$historial = is_array($estado['historial'] ?? null) ? array_slice($estado['historial'], 0, 10) : [];
if (count($historial) === 0) {
    echo '<p>Todavía no ha salido ninguno.</p>';
} else {
    echo '<table class="tabla tabla-avisos"><thead><tr><th scope="col">Cuándo</th><th scope="col">Aviso</th><th scope="col">Resultado</th></tr></thead><tbody>';
    foreach ($historial as $x) {
        $asunto = preg_replace('/^WizLink: /', '', (string)($x['asunto'] ?? ''));
        $res = ($x['error'] ?? '') === ''
            ? '<span class="chip chip-exito"><span class="simbolo" aria-hidden="true">✓</span>Enviado a ' . (int)($x['destinos'] ?? 0) . '</span>'
            : '<span class="chip chip-error"><span class="simbolo" aria-hidden="true">!</span>No salió</span><br><span class="ayuda tabla-nota">' . h((string)$x['error']) . '</span>';
        echo '<tr><td>' . h(cuando_corto((int)$x['cuando'], $ahora)) . '</td><td>' . h(mb_strtoupper(mb_substr($asunto, 0, 1)) . mb_substr($asunto, 1)) . '</td><td>' . $res . '</td></tr>';
    }
    echo '</tbody></table>';
}
cerrar_pagina();
