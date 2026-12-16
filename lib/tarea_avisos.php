<?php
// wizlink.bytopo.net · la tarea programada de los avisos por correo (Iván, 16-dic). La corre Hostinger cada 15 minutos
// (hPanel › Avanzado › Cron Jobs; los pasos, en README.md). Solo desde la línea de comandos: lib/ no se sirve por
// internet (.htaccess), y aunque se llegara aquí desde una página, no hace nada.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/avisos.php';

try {
    $e = ejecutar_revision(time());
    $n = 0;
    foreach ($e['historial'] ?? [] as $h) if ((int)$h['cuando'] === (int)$e['revision']) $n++;
    echo gmdate('Y-m-d\TH:i:s\Z') . ' avisos: revisión hecha' . ($n > 0 ? ', ' . $n . ' correo(s)' : '')
        . (($e['falta_config'] ?? '') !== '' ? ' · ' . $e['falta_config'] : '') . "\n";
} catch (Throwable $ex) {
    registrar('avisos: la revisión falló: ' . $ex->getMessage());
    fwrite(STDERR, gmdate('Y-m-d\TH:i:s\Z') . " avisos: la revisión falló\n");
    exit(1);
}
