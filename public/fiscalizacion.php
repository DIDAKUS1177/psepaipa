<?php
/**
 * Determinación (?ver=determinacion) y Mandamiento de pago (?ver=mandamiento):
 * los documentos publicados en Gestión Predial sobre los predios de quien entró.
 */

declare(strict_types=1);
require __DIR__ . '/../src/arranque.php';

$u = exigirSesion();
if (!Fiscalizacion::activo()) {
    redirigir('inicio.php');
}
$tipo = ($_GET['ver'] ?? '') === 'mandamiento' ? 'mandamiento' : 'determinacion';
$mandamiento = $tipo === 'mandamiento';
$vigencia = (int) ($_GET['vigencia'] ?? 0);
$buscar = mb_substr(trim((string) (is_string($_GET['q'] ?? null) ? $_GET['q'] : '')), 0, 60);
$pagina = max(1, (int) ($_GET['p'] ?? 1));
$error = null;
try {
    $r = Fiscalizacion::listar((string) $u['documento'], $tipo, $vigencia, $buscar, $pagina);
    if (!$r['filas'] && $r['total'] > 0) {
        $pagina = (int) ceil($r['total'] / Fiscalizacion::POR_PAGINA);
        $r = Fiscalizacion::listar((string) $u['documento'], $tipo, $vigencia, $buscar, $pagina);
    }
} catch (Throwable $t) {
    error_log('[psepaipa] ' . $tipo . ': ' . $t->getMessage());
    $r = ['filas' => [], 'total' => 0, 'vigencias' => []];
    $error = 'No pudimos cargar los documentos en este momento. Intenta de nuevo en unos minutos.';
}
$titulo = $mandamiento ? 'Mandamiento de pago' : 'Determinación';
$filtrado = $vigencia > 0 || $buscar !== '';

Vista::abrir($titulo, ['titulo' => $titulo, 'volver' => 'inicio.php', 'icono' => $mandamiento ? 'alerta' : 'documento'], '', $tipo);
?>
<div class="contenedor pagina">
    <section class="tarjeta">
        <div class="tarjeta-cabeza">
            <h2 class="tarjeta-titulo"><?= $mandamiento ? 'Mandamientos de pago de tus predios' : 'Determinaciones de tus predios' ?></h2>
            <?php if ($r['vigencias']): ?><span class="chip chip-info"><?= $r['total'] === 1 ? '1 documento' : number_format($r['total'], 0, ',', '.') . ' documentos' ?></span><?php endif; ?>
        </div>
        <?php if ($error): ?>
            <div class="aviso aviso-error" role="alert"><?= Vista::icono('alerta') ?><span><?= e($error) ?></span></div>
        <?php elseif (!$r['vigencias']): ?>
            <div class="vacio vacio-chico">
                <?= Vista::icono('chequeo') ?>
                <h3><?= $mandamiento ? 'No tienes mandamientos de pago' : 'No tienes determinaciones publicadas' ?></h3>
                <p>No hay documentos publicados de los predios registrados con el documento <?= e($u['documento']) ?>.</p>
            </div>
        <?php else: ?>
            <form method="get" action="fiscalizacion.php" class="filtro-documentos" role="search">
                <input type="hidden" name="ver" value="<?= e($tipo) ?>">
                <label class="campo-linea"><span>Vigencia</span>
                    <select name="vigencia">
                        <option value="0">Todas</option>
                        <?php foreach ($r['vigencias'] as $a => $n): ?>
                            <option value="<?= (int) $a ?>"<?= $a === $vigencia ? ' selected' : '' ?>><?= (int) $a ?> (<?= (int) $n ?>)</option>
                        <?php endforeach; ?>
                    </select></label>
                <label class="campo-linea campo-linea-ancho"><span>Predio o factura</span>
                    <input type="search" name="q" value="<?= e($buscar) ?>" maxlength="60" placeholder="Referencia, dirección o No. de factura" autocomplete="off"></label>
                <button class="boton boton-primario boton-chico" type="submit"><?= Vista::icono('buscar') ?>Buscar</button>
                <?php if ($filtrado): ?><a class="boton boton-contorno boton-chico" href="fiscalizacion.php?ver=<?= e($tipo) ?>">Quitar filtros</a><?php endif; ?>
            </form>
            <?php if (!$r['filas']): ?>
                <p class="filtro-vacio">Ningún documento coincide con la búsqueda.</p>
            <?php else: ?>
            <div class="tabla-caja">
                <table class="tabla tabla-responsiva tabla-documentos">
                    <thead><tr>
                        <th scope="col">Vigencia</th><th scope="col">Predio</th><th scope="col">No. factura</th>
                        <th scope="col"><?= $mandamiento ? 'Mandamiento de pago' : 'Factura' ?></th>
                        <th scope="col"><?= $mandamiento ? 'Certificado de publicación' : 'Publicación' ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($r['filas'] as $f):
                        $enlace = fn(string $t): string => 'documento.php?i=' . (int) $f['id'] . '&amp;t=' . $t; ?>
                        <tr>
                            <th scope="row" class="vigencia" data-label="Vigencia"><?= (int) $f['anio'] ?></th>
                            <td class="celda-predio" data-label="Predio"><span class="mono"><?= e($f['codigo_predio']) ?></span><small><?= e($f['direccion']) ?></small></td>
                            <td class="mono" data-label="No. factura"><?= e(trim((string) $f['factura']) ?: '—') ?></td>
                            <td data-label="<?= $mandamiento ? 'Mandamiento de pago' : 'Factura' ?>"><span class="doc-celda"><span><?= e(fechaCorta($f['fecha1'])) ?></span>
                                <a class="doc-enlace" href="<?= $enlace($mandamiento ? 'm' : 'f') ?>" target="_blank" rel="noopener"><?= Vista::icono('documento') ?><?= $mandamiento ? 'Descargar (Word)' : 'Ver factura' ?></a></span></td>
                            <td data-label="<?= $mandamiento ? 'Certificado de publicación' : 'Publicación' ?>"><span class="doc-celda">
                            <?php if ($mandamiento && Fiscalizacion::existe($f, 'c') === false): ?>
                                <span class="chip chip-gris">Pendiente</span>
                            <?php else: ?>
                                <?php if (!$mandamiento): ?><span><?= e(fechaCorta($f['fecha2'])) ?></span><?php endif; ?>
                                <a class="doc-enlace" href="<?= $enlace($mandamiento ? 'c' : 'p') ?>" target="_blank" rel="noopener"><?= Vista::icono('documento') ?><?= $mandamiento ? 'Ver certificado' : 'Ver publicación' ?></a>
                            <?php endif; ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php Vista::paginas($pagina, $r['total'], Fiscalizacion::POR_PAGINA, 'fiscalizacion.php?' . http_build_query(['ver' => $tipo] + ($vigencia ? ['vigencia' => $vigencia] : []) + ($buscar !== '' ? ['q' => $buscar] : []))); ?>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
<?php
Vista::cerrar();
