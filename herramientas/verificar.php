<?php
/**
 * Verificación del despliegue, SOLO por línea de comandos (en Plesk: Tareas
 * programadas > Ejecutar un script PHP > "Ejecutar ahora"). No escribe nada:
 * el cálculo de prueba se hace dentro de una transacción que se deshace.
 * No imprime usuario ni clave de la base.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '1');
$_SERVER['REQUEST_METHOD'] = 'GET';

$ok = 0;
$n = 0;
function paso(string $texto, bool $bien, string $detalle = ''): void
{
    global $ok, $n;
    $n++;
    $ok += $bien ? 1 : 0;
    echo ($bien ? '[OK]    ' : '[FALLA] ') . $texto . ($detalle !== '' ? ' — ' . $detalle : '') . PHP_EOL;
}

try {
    require __DIR__ . '/../src/arranque.php';
} catch (Throwable $t) {
    paso('Arranque', false, $t->getMessage());
    exit(1);
}

// "verificar.php pago": solo el pago en línea, en pocas líneas (Plesk corta la
// salida larga y el ambiente de AvalPay quedaba fuera de lo visible).
if (($argv[1] ?? '') === 'pago') {
    paso('AvalPay configurado', AvalPay::configurado(), AvalPay::ambiente() . ' — credenciales: ' . AvalPay::fuente());
    if (AvalPay::configurado()) {
        // Pregunta a AvalPay por una sesión inexistente: no crea ni cobra nada.
        $falloAval = AvalPay::probarCredenciales();
        paso('AvalPay acepta el login y la llave', $falloAval === null, $falloAval ?? 'sí');
    }
    $prueba = (array) config('avalpay.usuarios_prueba', []);
    paso('Pago en línea', true, !config('avalpay.activo', false) ? 'APAGADO' : ($prueba ? 'solo ' . count($prueba) . ' usuario(s) de prueba' : 'activo para todos'));
    $firma = (string) config('paz_salvo.firma', '');
    $tipo = is_file($firma) ? (getimagesize($firma)['mime'] ?? '') : '';
    if (PazYSalvo::activo()) {
        paso('Firma del paz y salvo (JPEG)', $tipo === 'image/jpeg', $firma === '' ? 'sin configurar' : (is_file($firma) ? $tipo : 'no existe el archivo'));
    } else {
        paso('Paz y salvo', true, 'apagado en este municipio');
    }
    // 1cero1pay: lo que encontró (config o base del sistema viejo), sin usuario ni clave.
    $r101 = UnoCeroUno::resumen();
    paso('1cero1pay (Bancolombia)', true, (UnoCeroUno::configurado() ? 'listo' : 'incompleto') . (config('unocerouno.activo', false) ? ', activo' : ', APAGADO') . ' — '
        . implode(', ', array_map(fn($k, $v) => "$k: $v", array_keys($r101), $r101)));
    // Wompi: una línea, sin valores de llaves. Sin configurar no es una falla.
    if (!Wompi::previsto()) {
        paso('Wompi', true, 'sin configurar en este municipio');
    } else {
        $faltaWompi = Wompi::problema();
        $pruebaWompi = (array) config('wompi.usuarios_prueba', []);
        $ajenosWompi = (int) Db::valor('SELECT COUNT(*) FROM generacion_pagos WHERE proveedor = ? AND (Impuesto IS NULL OR Impuesto NOT LIKE ?)', [Wompi::proveedor(), 'Predial %']);
        // Con las llaves completas, busca una referencia inexistente: no crea ni cobra nada.
        $rechazoWompi = $faltaWompi === null ? Wompi::probarLlaves() : null;
        paso('Wompi', $faltaWompi === null && $rechazoWompi === null && $ajenosWompi === 0,
            ($faltaWompi === null ? 'configurado, ' . Wompi::ambiente() : 'INCOMPLETO: ' . $faltaWompi) . ' — llaves: ' . Wompi::fuente()
            . ' — ' . (!config('wompi.activo', false) ? 'APAGADO' : ($pruebaWompi ? 'solo ' . count($pruebaWompi) . ' usuario(s) de prueba'
                : (Wompi::esPruebas() ? 'nadie (llaves de pruebas sin usuarios de prueba)' : 'activo para todos')))
            . ($rechazoWompi !== null ? ' — la consulta a Wompi falló: ' . $rechazoWompi : '')
            . ($ajenosWompi > 0 ? ' — el proveedor ' . Wompi::proveedor() . ' de generacion_pagos ya tiene ' . $ajenosWompi . ' filas de otro sistema: cambie wompi.proveedor' : ''));
    }
    // Correo para "¿Olvidaste tu contraseña?" (sin mostrar claves).
    paso('Correo para recuperar la contraseña', Correo::disponible(), Correo::resumen());
    // Abre la conexión y se autentica SIN mandar nada: detecta un certificado que PHP no reconoce o una clave rechazada.
    $falloCorreo = Correo::disponible() ? Correo::probar() : 'sin configurar';
    paso('Correo: conexión y autenticación con el servidor', $falloCorreo === null, $falloCorreo ?? 'bien');
    exit($ok === $n ? 0 : 1);
}

// "verificar.php modulos": Excel, documentos de Gestión Predial y buzón. No escribe nada ni manda correos.
if (($argv[1] ?? '') === 'modulos') {
    paso('Excel de predios', true, ExcelPredios::activo() ? 'activo' . (ExcelPredios::conValor() ? ', con el valor de hoy' : ', sin valores') : 'apagado');
    if (!Fiscalizacion::activo()) {
        paso('Gestión Predial', true, 'apagado en este municipio');
        exit($ok === $n ? 0 : 1);
    }
    $falta = Fiscalizacion::problema();
    paso('Gestión Predial: enlaces firmados', $falta === null, $falta ?? 'bien');
    $columnas = (int) Db::valor("SELECT COUNT(*) FROM sys.columns WHERE object_id = OBJECT_ID('predios_pagos') AND name IN ('estado_moroso',
        'fecha_asignacion_publicacion_moroso', 'fecha_asignacion_constancia_moroso', 'fecha_asignacion_mandamiento_moroso')");
    paso('Gestión Predial: columnas de las etapas en predios_pagos', $columnas === 4, $columnas . ' de 4');
    if ($columnas === 4) {
        foreach (['Determinaciones' => ['f', Fiscalizacion::DETERMINACION], 'Mandamientos' => ['m', Fiscalizacion::MANDAMIENTO]] as $que => [$letra, $cond]) {
            $f = Db::fila('SELECT TOP 1 pp.id, pp.id_predio, pp.factura_pago AS factura, p.codigo_predio, pro.identificacion
                             FROM predios_pagos pp JOIN predios p ON p.id = pp.id_predio AND p.estado = 1 ' . Fiscalizacion::PRINCIPAL . " WHERE $cond ORDER BY pp.id DESC");
            $existe = $f ? Fiscalizacion::existe($f, $letra) : null;
            paso($que . ' en el sistema', true, number_format((int) Db::valor("SELECT COUNT(*) FROM predios_pagos pp WHERE $cond"), 0, ',', '.')
                . ($f ? '; archivo del más nuevo: ' . ($existe === null ? 'no se puede ver la carpeta' : ($existe ? 'está' : 'no está')) : ''));
            if ($f && $falta === null) {
                try {
                    paso($que . ': se firma el enlace', strpos(Fiscalizacion::enlace((int) $f['id'], $letra), '?t=') !== false);
                } catch (Throwable $t) {
                    paso($que . ': se firma el enlace', false, $t->getMessage());
                }
            }
        }
    }
    paso('Buzón', true, Buzon::activo() ? 'activo, publicaciones desde ' . Buzon::desde() : 'apagado o sin fecha de inicio');
    if (Buzon::activo()) {
        paso('Buzón: tabla pse_buzon', Buzon::instalado(), Buzon::instalado() ? 'está' : 'falta (instalar-buzon.php --aplicar)');
        $faltaCorreo = Buzon::prepararCorreo();
        paso('Buzón: cuenta de correo' . (config('buzon.correo_ica') ? ' (la de Industria y Comercio)' : ''), $faltaCorreo === null, $faltaCorreo ?? 'configurada');
        // Se conecta y se autentica SIN mandar nada.
        $falloCorreo = $faltaCorreo === null ? Correo::probar() : 'sin probar';
        paso('Buzón: conexión y autenticación con el servidor de correo', $falloCorreo === null, $falloCorreo ?? 'bien');
        paso('Buzón: correos', true, 'modo ' . Buzon::modoCorreo() . ', ' . Correo::resumen() . ', dirección ' . ((string) config('url_publica', '') ?: 'sin url_publica (no se envían)'));
        if (Buzon::instalado()) {
            $revisar = Buzon::porRevisar();
            paso('Buzón: avisos que no terminaron bien', true, $revisar ? http_build_query($revisar, '', ', ') : 'ninguno');
        }
    }
    echo PHP_EOL . "$ok de $n" . PHP_EOL;
    exit($ok === $n ? 0 : 1);
}

echo 'PHP ' . PHP_VERSION . PHP_EOL;
paso('Extensión pdo_sqlsrv', extension_loaded('pdo_sqlsrv'));
$fuente = config('db_appsettings') ? 'appsettings.json de la API anterior' : 'config.local.php';
if (config('db_appsettings')) {
    require_once __DIR__ . '/../src/ConexionNet.php';
    $leida = ConexionNet::leer((string) config('db_appsettings'), config('db_appsettings_nombre'));
    paso('Lee la conexión del appsettings.json', $leida !== null, ConexionNet::diagnostico((string) config('db_appsettings')));
}
paso('Conexión configurada (' . $fuente . ')', (string) config('db.base') !== '' && (string) config('db.usuario') !== '', 'base ' . config('db.base') . ' en ' . config('db.servidor'));

try {
    $version = (string) Db::valor('SELECT @@VERSION');
    paso('Conecta a SQL Server', $version !== '', strtok($version, "\n"));
    // Con un login en español, 'AAAA-MM-DD' en un datetime se lee día-mes: por
    // eso el portal manda siempre 'AAAA-MM-DDThh:mm:ss'.
    paso('Idioma del login de SQL Server', true, (string) Db::valor('SELECT @@LANGUAGE'));
} catch (Throwable $t) {
    paso('Conecta a SQL Server', false, $t->getMessage());
    echo PHP_EOL . "$ok de $n" . PHP_EOL;
    exit(1);
}

foreach (['predios', 'predios_pagos', 'propietarios', 'predios_propietarios', 'usuarios_pse', 'anios', 'parametros', 'pagos'] as $tabla) {
    try {
        paso("Tabla $tabla", true, number_format((int) Db::valor("SELECT COUNT(*) FROM $tabla"), 0, ',', '.') . ' filas');
    } catch (Throwable $t) {
        paso("Tabla $tabla", false, $t->getMessage());
    }
}
paso('Carpeta de límites de uso escribible (por este usuario)', Limites::escribible(), Limites::carpeta());
paso('Procedimiento SP_CALCULO_PREDIAL', (int) Db::valor("SELECT COUNT(*) FROM sys.procedures WHERE name = 'SP_CALCULO_PREDIAL'") === 1);
$alcaldia = (string) Db::valor("SELECT TOP 1 valor FROM parametros WHERE nombre = 'alcaldia'");
paso('Es la base del municipio configurado', stripos($alcaldia, (string) config('municipio.ciudad')) !== false, $alcaldia);
$ean = Factura::ean();
paso('EAN de recaudo (código de barras)', $ean !== null, $ean ?? 'sin EAN en parametros');
$anio = (int) date('Y');
paso("Año $anio abierto para facturar", Db::valor('SELECT COUNT(*) FROM anios WHERE anio = ?', [$anio]) > 0);
$usuario = (int) config('usuario_sistema', 1);
paso("usuarios.id $usuario existe (lo usa el cálculo)", (int) Db::valor('SELECT COUNT(*) FROM usuarios WHERE id = ?', [$usuario]) === 1);

$predio = Db::valor('SELECT TOP 1 p.id FROM predios p WHERE p.estado = 1 AND EXISTS (SELECT 1 FROM predios_pagos pp WHERE pp.id_predio = p.id AND ' . Predios::SE_DEBE . ') ORDER BY p.id DESC');
if ($predio !== null) {
    $antes = Db::valor('SELECT CHECKSUM_AGG(CHECKSUM(*)) FROM predios_pagos WHERE id_predio = ?', [(int) $predio]);
    $c = Predios::cotizar((int) $predio);
    $despues = Db::valor('SELECT CHECKSUM_AGG(CHECKSUM(*)) FROM predios_pagos WHERE id_predio = ?', [(int) $predio]);
    paso('Cotiza un predio con el cálculo oficial', $c['ok'] && $c['total'] > 0, 'total ' . pesos($c['total']) . ', ' . count($c['filas']) . ' vigencias');
    paso('La cotización no dejó cambios en la base', $antes === $despues);
} else {
    paso('Hay predios con deuda para probar el cálculo', false);
}

if (config('avalpay_ica')) {
    paso('Convenio AvalPay de ICA legible', AvalPay::configurado(), (string) config('avalpay_ica'));
}
paso('Paz y salvo: tabla de validación QR con sus columnas', (int) Db::valor("SELECT COUNT(*) FROM sys.columns WHERE object_id = OBJECT_ID('predios_validaciones_qr')
    AND name IN ('token','id_predio','certificado_numero','propietario_principal','fecha_expedicion','fecha_validez','is_validated','validated_at','validated_ip','validated_user_agent','estado','max_validations','validation_count')") === 13);
paso('Paz y salvo: columna anios.consecutivo_paz', (int) Db::valor("SELECT COUNT(*) FROM sys.columns WHERE object_id = OBJECT_ID('anios') AND name = 'consecutivo_paz'") === 1);
paso('Acuerdos de pago (predios_acuerdos_pago)', Db::valor("SELECT OBJECT_ID('predios_acuerdos_pago', 'U')") !== null,
    (int) Db::valor('SELECT COUNT(*) FROM predios_acuerdos_pago WHERE estado_acuerdo = 1') . ' activos');

// Factura (hoja de la Alcaldía): la tasa de mora que imprime y que la hoja se dibuja en ESTE servidor
// (con datos inventados: no toca la base ni gasta números de factura).
$tasaMora = Factura::tasaMoraAnual();
paso('Factura: tasa de mora del mes (tasas_interes)', $tasaMora !== null, $tasaMora !== null ? number_format($tasaMora, 2, ',', '.') . ' % E.A.' : 'sin dato: la hoja dirá "la tasa vigente"');
// Identidad del municipio: qué imágenes encontró (sin escudo los PDF salen sin él).
paso('Municipio', (string) config('municipio.ciudad', '') !== '', (string) config('municipio.ciudad', '') . ' — factura en formato ' . (string) config('factura.formato', 'paipa')
    . ', paz y salvo ' . (PazYSalvo::activo() ? 'activo' : 'apagado'));
paso('Escudo del municipio (pantalla y PDF)', imagenMunicipio('escudo') !== '' && imagenMunicipio('escudo_pdf') !== '', imagenMunicipio('escudo') ?: 'no se encontró');
paso('Dirección de la Alcaldía', true, ((string) config('municipio.direccion', '') ?: parametroPredial('direccion')) ?: 'sin dato: no se imprime');
if ((string) config('factura.formato', 'paipa') === 'general') {
    paso('Factura: cuentas para pagar en ventanilla (puntos_pago)', true, count((array) config('puntos_pago', [])) . ' cuentas' . (config('puntos_pago') ? '' : ': la factura sale sin ellas'));
} else
try {
    require_once RAIZ . '/src/PdfPredial.php';
    require_once RAIZ . '/src/FacturaPdf.php';
    $filaPrueba = ['ultimo_anio' => $anio, 'avaluo' => 1000000, 'tarifa' => 0.007, 'valor_concepto1' => 7000, 'valor_concepto2' => 0, 'valor_concepto3' => 1500,
        'valor_concepto4' => 0, 'valor_concepto13' => 0, 'valor_concepto15' => 0, 'valor_concepto18' => 0, 'total_calculo' => 8500];
    $hoja = FacturaPdf::dibujar([
        'numero' => $anio . '00000', 'emision' => date('Y-m-d H:i:s'),
        'predio' => ['codigo_predio' => '000000000000000000000000', 'direccion' => 'PRUEBA', 'zona' => 'Urbano', 'area_hectareas' => 0, 'area_metros' => 100,
                     'area_construida' => 0, 'ultimo_anio_pago' => $anio - 1, 'propietarios' => [['jerarquia' => '001', 'identificacion' => '1', 'nombre' => 'PRUEBA']]],
        'ultimo' => null, 'filas' => [$filaPrueba], 'desde' => $anio, 'hasta' => $anio, 'cupon' => ['valor' => 8500, 'hasta' => hoy()],
        'ean' => $ean, 'tasa' => $tasaMora, 'firma' => (string) config('paz_salvo.firma', ''),
        'firmante' => (string) config('factura.firmante', 'William Niño Echeverría'), 'cargo' => (string) config('factura.cargo', 'Secretario de Hacienda Municipal'),
    ]);
    $paginas = $hoja->getNumPages();
    $bytes = $hoja->Output('', 'S');
    paso('Factura: la hoja de la Alcaldía se dibuja en una página (A4)', strncmp($bytes, '%PDF', 4) === 0 && $paginas === 1, number_format(strlen($bytes), 0, ',', '.') . ' bytes');
} catch (Throwable $t) {
    paso('Factura: la hoja de la Alcaldía se dibuja', false, $t->getMessage());
}

// Pago en línea (AvalPay): solo si está configurado.
if (AvalPay::configurado()) {
    $prov = PagoLinea::proveedor();
    $ajenos = (int) Db::valor('SELECT COUNT(*) FROM generacion_pagos WHERE proveedor = ? AND (Impuesto IS NULL OR Impuesto NOT LIKE ?)', [$prov, 'Predial %']);
    paso("generacion_pagos: proveedor $prov solo lo usa este portal", $ajenos === 0, $ajenos . ' filas ajenas');
    paso('Banco PSE para registrar el pago', (int) config('avalpay.id_banco', 0) > 0 || Db::valor("SELECT COUNT(*) FROM bancos WHERE asobancaria = '999'") > 0);
    $usuarioPagos = (int) Db::valor("SELECT COUNT(*) FROM sys.columns WHERE object_id = OBJECT_ID('pagos') AND name = 'id_usuario'");
    paso('Tabla pagos con las columnas esperadas', (int) Db::valor("SELECT COUNT(*) FROM sys.columns WHERE object_id = OBJECT_ID('pagos') AND name IN ('numero_recibo','valor_facturado','origen','acuerdo')") === 4, $usuarioPagos ? 'con id_usuario' : 'sin id_usuario');
    paso('AvalPay: ambiente', true, AvalPay::ambiente() . (config('avalpay_ica') ? ' — credenciales del convenio de ICA' : ''));
    paso('AvalPay activo para', true, config('avalpay.activo', false) ? (config('avalpay.usuarios_prueba') ? 'solo usuarios de prueba' : 'todos') : 'nadie (activo = false)');
}

echo PHP_EOL . "$ok de $n" . PHP_EOL;
exit($ok === $n ? 0 : 1);
