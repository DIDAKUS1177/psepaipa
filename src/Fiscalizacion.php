<?php
/**
 * Documentos del proceso de fiscalización (Gestión Predial) de los predios de
 * quien entró: determinación (factura y su publicación) y mandamiento de pago
 * (y su certificado de publicación).
 *
 * Gestión Predial trabaja sobre la MISMA base de predial: aquí solo se LEE
 * predios_pagos (estado_moroso y las fechas de cada etapa) con las mismas
 * reglas de sus consultas públicas (business/documentoPublico.php). Los PDF
 * viven en ese sitio: se abren con su propio enlace firmado
 * (business/class.enlacePublico.php), que se pide en el momento de abrir
 * porque vence. Nada de esto se copia ni se modifica allá.
 *
 * Se prende con 'gestion_predial' en la configuración; sin ella no hay menú
 * ni páginas (hoy solo Paipa tiene Gestión Predial).
 */

declare(strict_types=1);

final class Fiscalizacion
{
    const POR_PAGINA = 50;

    /** Publicada: con fecha de publicación y de constancia, y sin auto de archivo (6). */
    const DETERMINACION = 'pp.estado_moroso >= 1 AND pp.estado_moroso <> 6
                AND pp.fecha_asignacion_publicacion_moroso IS NOT NULL AND pp.fecha_asignacion_constancia_moroso IS NOT NULL';
    /** Mandamiento generado: etapa 5 con su fecha. */
    const MANDAMIENTO = 'pp.estado_moroso = 5 AND pp.fecha_asignacion_mandamiento_moroso IS NOT NULL';

    /** Letra de cada documento en Gestión Predial => [condición, nombre]. */
    const DOCUMENTOS = [
        'f' => [self::DETERMINACION, 'la factura'],
        'p' => [self::DETERMINACION, 'la publicación'],
        'm' => [self::MANDAMIENTO, 'el mandamiento de pago'],
        'c' => [self::MANDAMIENTO, 'el certificado de publicación'],
    ];

    /** Identificación del propietario principal: con ella nombra los archivos Gestión Predial. */
    const PRINCIPAL = "OUTER APPLY (SELECT TOP 1 pr1.identificacion FROM predios_propietarios ppr1 JOIN propietarios pr1 ON pr1.id = ppr1.id_propietario
                             WHERE ppr1.id_predio = pp.id_predio AND ppr1.jerarquia = N'001' ORDER BY ppr1.id) pro";

    public static function activo(): bool
    {
        return (bool) config('gestion_predial.activo', false);
    }

    private static function carpeta(): string
    {
        return rtrim((string) config('gestion_predial.carpeta', ''), '/\\');
    }

    /** Documento normalizado que sirve para buscar ("0000" es "sin cédula" en la base: no es de nadie). */
    public static function documentoValido(string $documento): string
    {
        return Predios::documentoValido($documento);
    }

    /**
     * Una página de documentos. $tipo: 'determinacion' o 'mandamiento'.
     * Devuelve ['filas' => [...], 'total' => n, 'vigencias' => [año => cuántas]].
     */
    public static function listar(string $documento, string $tipo, int $vigencia = 0, string $buscar = '', int $pagina = 1): array
    {
        $doc = self::documentoValido($documento);
        if ($doc === '') {
            return ['filas' => [], 'total' => 0, 'vigencias' => []];
        }
        $mandamiento = $tipo === 'mandamiento';
        $de = 'FROM predios_pagos pp JOIN predios p ON p.id = pp.id_predio AND p.estado = 1
              WHERE pp.id_predio IN (' . Predios::IDS_DEL_DOCUMENTO . ') AND ' . ($mandamiento ? self::MANDAMIENTO : self::DETERMINACION);

        $vigencias = [];
        foreach (Db::filas("SELECT pp.ultimo_anio AS anio, COUNT(*) AS n $de GROUP BY pp.ultimo_anio ORDER BY pp.ultimo_anio DESC", [$doc, $doc]) as $v) {
            $vigencias[(int) $v['anio']] = (int) $v['n'];
        }

        $filtro = '';
        $params = [$doc, $doc];
        if ($vigencia > 0) {
            $filtro .= ' AND pp.ultimo_anio = ?';
            $params[] = $vigencia;
        }
        // Una referencia escrita con guiones, puntos o espacios se busca solo por sus números
        // (con 8 o más: "25-14" es parte de una dirección).
        $numeros = (string) preg_replace('/[\s.\-]/', '', $buscar);
        if (strlen($numeros) >= 8 && ctype_digit($numeros)) {
            $buscar = $numeros;
        }
        if ($buscar !== '') {
            $filtro .= " AND (p.codigo_predio LIKE ? ESCAPE '!' OR p.codigo_predio_anterior LIKE ? ESCAPE '!' OR p.direccion LIKE ? ESCAPE '!' OR pp.factura_pago LIKE ? ESCAPE '!')";
            $como = '%' . str_replace(['!', '%', '_', '['], ['!!', '!%', '!_', '!['], $buscar) . '%';
            array_push($params, $como, $como, $como, $como);
        }
        $total = $filtro === '' ? array_sum($vigencias) : (int) Db::valor("SELECT COUNT(*) $de $filtro", $params);

        $fecha1 = $mandamiento ? 'pp.fecha_asignacion_mandamiento_moroso' : 'pp.fecha_asignacion_publicacion_moroso';
        $fecha2 = $mandamiento ? 'pp.fecha_asignacion_mandamiento_moroso' : 'pp.fecha_asignacion_constancia_moroso';
        $desde = (max(1, $pagina) - 1) * self::POR_PAGINA;
        $filas = Db::filas(
            "SELECT x.*, pro.identificacion
               FROM (SELECT pp.id, pp.id_predio, pp.ultimo_anio AS anio, pp.factura_pago AS factura, p.codigo_predio, p.direccion,
                            CONVERT(varchar(10), $fecha1, 23) AS fecha1, CONVERT(varchar(10), $fecha2, 23) AS fecha2
                       $de $filtro
                      ORDER BY pp.ultimo_anio DESC, p.codigo_predio, pp.id OFFSET $desde ROWS FETCH NEXT " . self::POR_PAGINA . " ROWS ONLY) x
               " . str_replace('pp.id_predio', 'x.id_predio', self::PRINCIPAL) . '
              ORDER BY x.anio DESC, x.codigo_predio, x.id',
            $params
        );
        return ['filas' => $filas, 'total' => $total, 'vigencias' => $vigencias];
    }

    /**
     * El periodo, si su documento $letra (f, p, m, c) se puede abrir y el predio
     * es de esa persona; si no, null.
     */
    public static function periodo(int $id, string $letra, string $documento): ?array
    {
        $doc = self::documentoValido($documento);
        if ($doc === '' || !isset(self::DOCUMENTOS[$letra])) {
            return null;
        }
        return Db::fila(
            'SELECT pp.id, pp.id_predio, pp.ultimo_anio AS anio, pp.factura_pago AS factura, p.codigo_predio, pro.identificacion
               FROM predios_pagos pp JOIN predios p ON p.id = pp.id_predio AND p.estado = 1 ' . self::PRINCIPAL . '
              WHERE pp.id = ? AND pp.id_predio IN (' . Predios::IDS_DEL_DOCUMENTO . ') AND ' . self::DOCUMENTOS[$letra][0],
            [$id, $doc, $doc]
        );
    }

    /**
     * ¿Está el archivo? Las mismas rutas de business/documentoPublico.php.
     * null = no se puede saber (este proceso no ve la carpeta).
     */
    public static function existe(array $periodo, string $letra): ?bool
    {
        $raiz = self::carpeta() . '/PROCESO_FISCALIZACION';
        if (self::carpeta() === '' || !@is_dir($raiz)) {
            return null;
        }
        $limpio = fn($t): string => (string) preg_replace('/[^A-Za-z0-9_\-]/', '_', trim((string) $t));
        $ced = $limpio($periodo['identificacion'] ?? '');
        $fac = $limpio($periodo['factura'] ?? '');
        $cod = $limpio($periodo['codigo_predio'] ?? '');
        if ($ced === '' || $cod === '' || ($fac === '' && $letra !== 'm')) {
            return false;
        }
        $candidatos = [
            'f' => ["FACTURA/{$ced}_{$fac}.pdf"],
            'p' => ["PUBLICACION/{$ced}_{$fac}.pdf"],
            'm' => ["MANDAMIENTO_PAGO/MP_{$ced}_{$cod}_{$fac}.docx", "MANDAMIENTO_PAGO/MP_{$ced}_{$cod}.docx"],
            'c' => ["MANDAMIENTO_PAGO/CPM_{$ced}_{$fac}.pdf"],
        ][$letra] ?? [];
        foreach ($candidatos as $c) {
            if (@is_file("$raiz/$cod/$c")) {
                return true;
            }
        }
        return false;
    }

    /** Qué falta para poder abrir documentos, o null si todo está en su sitio. */
    public static function problema(): ?string
    {
        if (!self::activo()) {
            return 'apagado en este municipio';
        }
        if (!preg_match('#^https?://#', (string) config('gestion_predial.url', ''))) {
            return 'falta la dirección de documentoPublico.php';
        }
        if (!@is_file(self::carpeta() . '/business/class.enlacePublico.php')) {
            return 'no se ve class.enlacePublico.php en la carpeta de Gestión Predial';
        }
        // Sin poder LEER la clave no se pide el enlace: la clase de allá, si no la encuentra, crea otra.
        // Se abre de verdad (sin leerla): en Windows is_readable no siempre dice la verdad.
        $clave = @fopen(self::carpeta() . '/business/config/clave_enlaces.php', 'rb');
        if ($clave === false) {
            return 'este proceso no puede leer la clave de los enlaces de Gestión Predial';
        }
        fclose($clave);
        return null;
    }

    /** Dirección firmada del documento, hecha por la clase de Gestión Predial (vence en unas horas). */
    public static function enlace(int $idPeriodo, string $letra): string
    {
        $problema = self::problema();
        if ($problema !== null) {
            throw new RuntimeException('documentos de Gestión Predial: ' . $problema);
        }
        require_once self::carpeta() . '/business/class.enlacePublico.php';
        $token = explode('?t=', (string) \predial\EnlacePublico::url($idPeriodo, $letra), 2)[1] ?? '';
        if (!preg_match('/^[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+$/', $token)) {
            throw new RuntimeException('documentos de Gestión Predial: el enlace llegó en otro formato');
        }
        return config('gestion_predial.url') . '?t=' . $token;
    }
}
