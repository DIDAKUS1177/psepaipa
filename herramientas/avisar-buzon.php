<?php
/**
 * Tarea programada (cada 15 minutos): avisa por correo a quien tiene documentos
 * nuevos en el buzón. Un correo por persona al día como mucho, con todo junto.
 * No manda nada si 'buzon.correo' no es 'prueba' o 'todos'. Solo por línea de
 * comandos.
 *
 *   php herramientas/avisar-buzon.php --simular   cuenta a quién le falta; no manda ni escribe
 *   php herramientas/avisar-buzon.php             manda
 */

declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/arranque.php';

$simular = in_array('--simular', $argv, true);
$falta = !Buzon::activo() ? 'el buzón está apagado o sin fecha de inicio'
    : (!Buzon::instalado() ? 'falta la tabla (instalar-buzon.php --aplicar)'
    : (!$simular && Buzon::modoCorreo() === 'no' ? 'los correos están apagados (buzon.correo)'
    : (!$simular && (string) config('url_publica', '') === '' ? "falta 'url_publica': el correo no sabría a dónde llevar"
    : (!$simular ? Buzon::prepararCorreo() : null))));
if ($falta !== null) {
    echo "Nada que enviar: $falta.\n";
    exit(0);
}
$r = Buzon::avisar($simular);
echo 'Correos: modo ' . Buzon::modoCorreo() . ', publicaciones desde ' . Buzon::desde() . ($simular ? ' (SIMULACIÓN)' : '') . "\n";
echo "Personas por avisar: {$r['pendientes']}. Enviados: {$r['enviados']}. Sin correo válido: {$r['sin_correo']}. Rechazados: {$r['rechazados']}. "
    . "Sin confirmar: {$r['inciertos']}. Fallidos: {$r['fallidos']}. Quedan para otra corrida: {$r['quedan']}.\n"
    . ($r['pausa'] ? 'El servidor de correo falló hace menos de ' . Buzon::PAUSA . " minutos: se espera antes de volver a intentar.\n" : '');
exit($r['fallidos'] > 0 ? 1 : 0);
