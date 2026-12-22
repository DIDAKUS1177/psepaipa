<?php
/**
 * Abre un documento de Gestión Predial (?i=periodo&t=f|p|m|c): comprueba que
 * el predio sea de quien entró y que esté publicado, y lleva a su enlace
 * firmado. Al abrirlo, su mensaje del buzón queda leído.
 */

declare(strict_types=1);
require __DIR__ . '/../src/arranque.php';

$u = exigirSesion();
if (!Fiscalizacion::activo()) {
    redirigir('inicio.php');
}
$id = (int) ($_GET['i'] ?? 0);
$letra = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';

function sinDocumento(string $mensaje): void
{
    Vista::abrir('Documento no disponible', ['titulo' => 'Impuesto Predial Unificado', 'volver' => null]);
    ?>
    <div class="contenedor pagina">
        <div class="vacio">
            <?= Vista::icono('alerta') ?>
            <h3>No se pudo abrir el documento</h3>
            <p><?= e($mensaje) ?></p>
            <p><button type="button" class="boton boton-primario" data-cerrar-pestana>Cerrar esta pestaña</button></p>
        </div>
    </div>
    <?php
    Vista::cerrar();
    exit;
}

$enlace = null;
try {
    $periodo = Fiscalizacion::periodo($id, $letra, (string) $u['documento']);
    if ($periodo !== null && Fiscalizacion::existe($periodo, $letra) !== false) {
        $enlace = Fiscalizacion::enlace($id, $letra);
    }
} catch (Throwable $t) {
    error_log('[psepaipa] documento ' . $id . $letra . ': ' . $t->getMessage());
    sinDocumento('No pudimos abrirlo en este momento. Intenta de nuevo en unos minutos.');
}
if ($periodo === null) {
    sinDocumento('Este documento no está publicado o el predio no está a tu nombre.');
}
if ($enlace === null) {
    sinDocumento('La Alcaldía todavía no ha cargado ' . Fiscalizacion::DOCUMENTOS[$letra][1] . ' de la vigencia ' . (int) $periodo['anio'] . '. Si lo necesitas, comunícate con la Dirección de Impuestos.');
}
if (Buzon::activo()) {
    try {
        Buzon::marcarLeidos((string) $u['documento'], $id, in_array($letra, ['m', 'c'], true) ? 'M' : 'D');
    } catch (Throwable $t) {
        error_log('[psepaipa] buzón, marcar leído: ' . $t->getMessage());
    }
}
header('Referrer-Policy: no-referrer');
header('Location: ' . $enlace, true, 302);
