<?php
/**
 * Buzón: un mensaje por cada determinación publicada y cada mandamiento de
 * pago de los predios de quien entró (ver src/Buzon.php).
 */

declare(strict_types=1);
require __DIR__ . '/../src/arranque.php';

$u = exigirSesion();
if (!Buzon::activo()) {
    redirigir('inicio.php');
}
$doc = (string) $u['documento'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (csrfValido($_POST['csrf'] ?? null)) {
        try {
            Buzon::marcarLeidos($doc);
        } catch (Throwable $t) {
            error_log('[psepaipa] buzón, marcar todos: ' . $t->getMessage());
            aviso('No pudimos marcar los mensajes. Intenta de nuevo en unos minutos.', 'error');
        }
    }
    redirigir('buzon.php');
}

$pagina = max(1, (int) ($_GET['p'] ?? 1));
$error = null;
try {
    $r = Buzon::listar($doc, $pagina);
    if (!$r['filas'] && $r['total'] > 0) {
        $pagina = (int) ceil($r['total'] / Buzon::POR_PAGINA);
        $r = Buzon::listar($doc, $pagina);
    }
    Buzon::sinLeer($doc, true); // el número del menú, igual al de esta página
} catch (Throwable $t) {
    error_log('[psepaipa] buzón: ' . $t->getMessage());
    $r = ['filas' => [], 'total' => 0, 'sinLeer' => 0];
    $error = 'No pudimos cargar tus mensajes en este momento. Intenta de nuevo en unos minutos.';
}

Vista::abrir('Buzón', ['titulo' => 'Buzón', 'volver' => 'inicio.php', 'icono' => 'correo'], '', 'buzon');
?>
<div class="contenedor pagina">
    <section class="tarjeta">
        <div class="tarjeta-cabeza">
            <h2 class="tarjeta-titulo">Tus mensajes <?php if ($r['sinLeer'] > 0): ?><span class="chip chip-pendiente"><?= $r['sinLeer'] === 1 ? '1 sin leer' : $r['sinLeer'] . ' sin leer' ?></span><?php endif; ?></h2>
            <?php if ($r['sinLeer'] > 0): ?>
            <form method="post" action="buzon.php" data-ocupado>
                <input type="hidden" name="csrf" value="<?= e(tokenCsrf()) ?>">
                <button type="submit" class="boton boton-contorno boton-chico"><?= Vista::icono('chequeo') ?>Marcar todo como leído</button>
            </form>
            <?php endif; ?>
        </div>
        <?php if ($error): ?>
            <div class="aviso aviso-error" role="alert"><?= Vista::icono('alerta') ?><span><?= e($error) ?></span></div>
        <?php elseif (!$r['filas']): ?>
            <div class="vacio vacio-chico">
                <?= Vista::icono('correo') ?>
                <h3>No tienes mensajes</h3>
                <p>Aquí verás las determinaciones y los mandamientos de pago que la Alcaldía publique de tus predios.</p>
            </div>
        <?php else: ?>
            <ul class="mensajes">
            <?php foreach ($r['filas'] as $m):
                $esMandamiento = $m['tipo'] === 'M';
                $nuevo = (int) $m['leido'] === 0;
                $enlace = fn(string $t): string => 'documento.php?i=' . (int) $m['id'] . '&amp;t=' . $t; ?>
                <li class="mensaje<?= $nuevo ? ' mensaje-nuevo' : '' ?>">
                    <span class="mensaje-icono"><?= Vista::icono($esMandamiento ? 'alerta' : 'documento') ?></span>
                    <div class="mensaje-texto">
                        <p class="mensaje-titulo"><?= $esMandamiento ? 'Mandamiento de pago' : 'Determinación del impuesto predial' ?>, vigencia <?= (int) $m['anio'] ?><?php if ($nuevo): ?> <span class="chip chip-pendiente">Nuevo</span><?php endif; ?></p>
                        <p class="mensaje-detalle">Predio <span class="mono"><?= e($m['codigo_predio']) ?></span><?= trim((string) $m['direccion']) !== '' ? ', ' . e($m['direccion']) : '' ?></p>
                        <p class="mensaje-detalle"><?= $esMandamiento ? 'Generado' : 'Publicado' ?> el <?= e(fechaCorta($m['publicado'])) ?></p>
                    </div>
                    <div class="mensaje-acciones">
                        <?php if ($esMandamiento): ?>
                            <a class="doc-enlace" href="<?= $enlace('m') ?>" target="_blank" rel="noopener"><?= Vista::icono('documento') ?>Descargar (Word)</a>
                        <?php else: ?>
                            <a class="doc-enlace" href="<?= $enlace('f') ?>" target="_blank" rel="noopener"><?= Vista::icono('documento') ?>Ver factura</a>
                            <a class="doc-enlace" href="<?= $enlace('p') ?>" target="_blank" rel="noopener"><?= Vista::icono('documento') ?>Ver publicación</a>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
            </ul>
            <?php Vista::paginas($pagina, $r['total'], Buzon::POR_PAGINA, 'buzon.php'); ?>
        <?php endif; ?>
    </section>
</div>
<?php
Vista::cerrar();
