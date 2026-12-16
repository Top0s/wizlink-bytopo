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
$textoDestinos = implode("\n", $c['destinos']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $que = (string)($_POST['que'] ?? '');
    if (!peticion_valida($_POST['ficha'] ?? null)) {
        $error = 'La página venció. Vuelva a intentarlo.';
    } elseif ($que === 'destinos') {
        $textoDestinos = mb_substr((string)($_POST['destinos'] ?? ''), 0, 2000);
        [$l, $error] = leer_destinos($textoDestinos);
        if ($error === '') {
            $c['destinos'] = $l;
            guardar_config_correo($c);
            $textoDestinos = implode("\n", $l);
            registrar('avisos: direcciones guardadas (' . count($l) . ')');
            $hecho = count($l) === 0 ? 'Direcciones borradas: no se mandarán avisos.' : 'Direcciones guardadas.';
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
            $hecho = 'Buzón guardado. Use «Enviar correo de prueba» para confirmar que funciona.';
        }
    } elseif ($que === 'prueba') {
        // Lo que está escrito en la lista se guarda antes de probar, para no probar con otras direcciones
        $textoDestinos = mb_substr((string)($_POST['destinos'] ?? $textoDestinos), 0, 2000);
        [$l, $e] = leer_destinos($textoDestinos);
        if ($e === '' && $l !== $c['destinos']) { $c['destinos'] = $l; guardar_config_correo($c); registrar('avisos: direcciones guardadas (' . count($l) . ')'); }
        if ($e !== '') {
            $error = $e;
        } else try {
            $e = enviar_prueba(time());
        } catch (Throwable $t) {
            $e = 'El sitio está ocupado. Vuelva a intentarlo en un momento.';
        }
        if ($error !== '') {
            // ya dice el motivo
        } elseif ($e === '') $hecho = 'Correo de prueba enviado a ' . (count($c['destinos']) === 1 ? '1 dirección' : count($c['destinos']) . ' direcciones') . '. Revise la bandeja de entrada (y la de correo no deseado).';
        else $error = 'El correo de prueba no salió. ' . $e;
    }
}
$estado = estado_avisos();
$ahora = time();

abrir_pagina('Avisos', true, 'avisos');
echo '<h1>Avisos por correo</h1>
<p class="ayuda">El sitio revisa cada 15 minutos. Manda un correo cuando una corrida del horario no llega (pasó lo que dura y una hora más) o cuando WizLink reporta la corrida automática en pausa; un recordatorio cada ' . AVISO_RECORDATORIO_HORAS . ' horas mientras no llegue ninguna, y otro cuando las corridas vuelven a llegar.</p>';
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
    echo aviso('error', '<p><strong>El último aviso no salió.</strong> Se vuelve a intentar cada hora. Revise el buzón y su contraseña, y use «Enviar correo de prueba».</p>');
} else {
    echo aviso('exito', '<p><strong>Todo en orden.</strong> La última revisión fue ' . h(cuando_corto($revision, $ahora))
        . ($ultimoEnviado !== null ? '. El último aviso salió ' . h(cuando_corto($ultimoEnviado, $ahora)) : '') . '</p>');   // termina en «m.»
}

// ---------------------------------------------------------------- quién recibe
$ficha = h(ficha());
echo '<h2>Quién recibe los avisos</h2>
<form method="post" class="formulario formulario-ancho">
  <input type="hidden" name="ficha" value="' . $ficha . '">
  <label for="destinos">Direcciones de correo, una por línea (hasta ' . MAXIMO_DESTINOS . ')</label>
  <textarea id="destinos" name="destinos" rows="4" spellcheck="false" autocomplete="off">' . h($textoDestinos) . '</textarea>
  <div class="botones">
    <button type="submit" class="boton" name="que" value="destinos">Guardar</button>
    <button type="submit" class="boton boton-secundario" name="que" value="prueba" formnovalidate>Enviar correo de prueba</button>
  </div>
</form>';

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
