<?php
/**
 * Cuántos documentos publicados de Gestión Predial tienen su archivo en el
 * servidor, por vigencia. Solo lee y solo imprime cantidades (sin
 * referencias, facturas ni documentos de nadie).
 *
 *   php herramientas/contar-documentos.php [f|p|m|c ...]
 */

declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/arranque.php';
set_time_limit(0);

if (!Fiscalizacion::activo()) {
    echo 'Gestión Predial apagado en este municipio' . PHP_EOL;
    exit(1);
}
$letras = array_values(array_intersect(array_slice($argv ?? [], 1), array_keys(Fiscalizacion::DOCUMENTOS))) ?: array_keys(Fiscalizacion::DOCUMENTOS);
foreach ($letras as $letra) {
    [$condicion] = Fiscalizacion::DOCUMENTOS[$letra];
    $filas = Db::filas('SELECT pp.ultimo_anio AS anio, pp.factura_pago AS factura, p.codigo_predio, pro.identificacion
                          FROM predios_pagos pp JOIN predios p ON p.id = pp.id_predio AND p.estado = 1 ' . Fiscalizacion::PRINCIPAL . " WHERE $condicion");
    $hay = 0;
    $porAnio = [];
    foreach ($filas as $f) {
        $existe = Fiscalizacion::existe($f, $letra);
        if ($existe === null) {
            echo 'No se ve la carpeta de Gestión Predial' . PHP_EOL;
            exit(1);
        }
        $anio = (int) $f['anio'];
        $porAnio[$anio] = $porAnio[$anio] ?? [0, 0];
        $porAnio[$anio][$existe ? 0 : 1]++;
        $hay += $existe ? 1 : 0;
    }
    ksort($porAnio);
    echo $letra . ': ' . $hay . ' de ' . count($filas) . ' | sin archivo ' . implode(' ', array_map(
        fn($a, $n): string => $a . ':' . $n[1] . '/' . ($n[0] + $n[1]), array_keys($porAnio), $porAnio)) . PHP_EOL;
}
