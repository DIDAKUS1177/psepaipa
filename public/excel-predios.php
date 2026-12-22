<?php
/**
 * Excel de "Mis predios" (ver src/ExcelPredios.php). Dos usos, los dos por POST:
 *   accion=calcular   JSON; calcula una tanda de valores y dice cuántos van
 *   accion=descargar  el archivo .xlsx con lo calculado (y lo que alcance)
 */

declare(strict_types=1);
require __DIR__ . '/../src/arranque.php';

$u = exigirSesion();
if (!ExcelPredios::activo() || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirigir('inicio.php');
}
$calcular = ($_POST['accion'] ?? '') === 'calcular';

function terminar(bool $json, string $mensaje, int $codigo = 200): void
{
    if ($json) {
        http_response_code($codigo);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'mensaje' => $mensaje], JSON_UNESCAPED_UNICODE);
        exit;
    }
    aviso($mensaje, 'error');
    redirigir('inicio.php');
}

if (!csrfValido($_POST['csrf'] ?? null)) {
    terminar($calcular, 'La página venció. Recárgala e intenta de nuevo.', 403);
}
$doc = Cuentas::normalizarDocumento((string) $u['documento']);
$nuevo = $calcular && ($_POST['nuevo'] ?? '') === '1';
$empieza = $nuevo || !isset($_SESSION['excel_valores']);
$valores = $empieza ? [] : (array) $_SESSION['excel_valores'];
// Cuenta una vez por descarga: al empezar a calcular, o al descargar sin haber calculado (sin JavaScript).
if ($empieza && !Limites::reservar('excel_' . $doc, 20, 3600)) {
    terminar($calcular, 'Ya descargaste el archivo varias veces en la última hora. Intenta más tarde.', 429);
}
$candado = Limites::tomar('excel_' . $doc);
if ($candado === null) {
    terminar($calcular, 'Ya hay una descarga en curso. Espera a que termine.', 409);
}

try {
    // El cálculo tarda: se suelta la sesión para que las otras pestañas de la persona no esperen.
    session_write_close();
    set_time_limit(90);
    $predios = ExcelPredios::elegidos(Predios::delDocumento($doc), (string) ($_POST['ids'] ?? ''));
    $ids = ExcelPredios::porCalcular($predios);
    $valores = ExcelPredios::calcular($ids, $valores, $calcular ? 6 : 18);
    $hechos = count(array_intersect_key(array_flip($ids), $valores));
    $bytes = $calcular ? '' : ExcelPredios::archivo($predios, $valores, mb_convert_case(mb_strtolower($u['nombres'] . ' ' . $u['apellidos']), MB_CASE_TITLE), $doc);
} catch (Throwable $t) {
    error_log('[psepaipa] excel de predios: ' . $t->getMessage());
    @session_start();
    Limites::soltar($candado);
    terminar($calcular, 'No pudimos preparar el archivo. Intenta de nuevo en unos minutos.', 500);
}
session_start();
if ($calcular) {
    $_SESSION['excel_valores'] = $valores;
} else {
    unset($_SESSION['excel_valores']);
}
session_write_close();
Limites::soltar($candado);

if ($calcular) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'hechos' => $hechos, 'total' => count($ids)]);
    exit;
}
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="Predios_' . preg_replace('/[^A-Za-z0-9]+/', '_', (string) config('municipio.ciudad', '')) . '_' . hoy() . '.xlsx"');
header('Content-Length: ' . strlen($bytes));
header('X-Content-Type-Options: nosniff');
echo $bytes;
