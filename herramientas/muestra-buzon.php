<?php
/**
 * Correo de MUESTRA del buzón, para ver cómo llega el aviso sin esperar a que
 * la Alcaldía publique algo. Solo con 'buzon.correo' = 'prueba', solo a la
 * cuenta de un documento de 'buzon.correo_prueba' y solo si el correo que se
 * escribe es el de esa cuenta. No anota nada en pse_buzon. Sale igual al aviso
 * real, con una línea al final que dice que es una muestra: así se ve si el correo
 * de verdad llega a Recibidos o a Spam.
 *
 *   php herramientas/muestra-buzon.php <correo>            dice si coincide; no manda
 *   php herramientas/muestra-buzon.php <correo> --enviar   manda la muestra
 */

declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/arranque.php';

$correo = mb_strtolower(trim((string) ($argv[1] ?? '')));
$enviar = in_array('--enviar', $argv, true);
$falta = !Buzon::activo() || !Buzon::instalado() ? 'el buzón no está activo'
    : (Buzon::modoCorreo() !== 'prueba' ? "los correos no están en modo 'prueba' (están en '" . Buzon::modoCorreo() . "')"
    : (!filter_var($correo, FILTER_VALIDATE_EMAIL) ? 'escribe el correo de la cuenta'
    : ((string) config('url_publica', '') === '' ? "falta 'url_publica'" : Buzon::prepararCorreo())));
if ($falta !== null) {
    echo "No se manda: $falta.\n";
    exit(1);
}

$avisos = Buzon::porAvisar();
echo 'Avisos reales pendientes en modo prueba: ' . count($avisos) . "\n";
$enviados = 0;
foreach ((array) config('buzon.correo_prueba', []) as $documento) {
    $doc = Fiscalizacion::documentoValido((string) $documento);
    echo 'Publicaciones en su buzón desde ' . Buzon::desde() . ': ' . Buzon::listar($doc)['total'] . '; determinaciones: '
        . Fiscalizacion::listar($doc, 'determinacion')['total'] . '; mandamientos: ' . Fiscalizacion::listar($doc, 'mandamiento')['total'] . "\n";
    $cuentas = array_filter(
        Db::filas("SELECT documento, nombres, correo_electronico FROM usuarios_pse WHERE UPPER(LTRIM(RTRIM(estado))) = 'A' ORDER BY id"),
        fn($u) => Fiscalizacion::documentoValido((string) $u['documento']) === $doc
    );
    echo 'Cuentas activas con ese documento: ' . count($cuentas) . "\n";
    foreach ($cuentas as $u) {
        $suyo = mb_strtolower(trim((string) $u['correo_electronico']));
        $letras = levenshtein(substr($suyo, 0, 250), substr($correo, 0, 250));
        echo 'Correo de la cuenta: ' . Correo::enmascarar($suyo) . ($letras === 0 ? ', es el mismo que escribiste' : ", NO es el que escribiste ($letras letras de diferencia)") . "\n";
        if ($letras !== 0 || !$enviar || $enviados > 0) {
            continue;
        }
        [$asunto, $texto, $html] = Buzon::redactar((string) $u['nombres'], 1, 1);
        $aviso = 'Muestra del formato: los documentos mencionados son de ejemplo.';
        Correo::enviar($suyo, (string) $u['nombres'], $asunto, $texto . "\n$aviso\n", $html . "<p>$aviso</p>\n");
        $enviados++;
        echo "Muestra enviada.\n";
    }
}
exit($enviar && $enviados === 0 ? 1 : 0);
