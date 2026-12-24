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
 * Se ven dentro de cada predio (predio.php) y en el buzón, no en el menú
 * (Secretaría de Hacienda, 2026-12-22). Se prende con 'gestion_predial' en la
 * configuración (hoy solo Paipa tiene Gestión Predial).
 */

declare(strict_types=1);

final class Fiscalizacion
{
    /** Publicada: con fecha de publicación y de constancia, y sin auto de archivo (6). */
    const DETERMINACION = 'pp.estado_moroso >= 1 AND pp.estado_moroso <> 6
                AND pp.fecha_asignacion_publicacion_moroso IS NOT NULL AND pp.fecha_asignacion_constancia_moroso IS NOT NULL';
    /**
     * Mandamiento generado: etapa 5 con su fecha. Que esté generado no basta: solo se muestra cuando ya tiene su
     * certificado de publicación (Secretaría de Hacienda, 2026-12-22); eso lo mira publicados().
     * Los de la vigencia 2025 no se muestran aunque tengan certificado: no han sido notificados y esos certificados se
     * cargaron por error (Secretaría, 2026-12-23). Cuando la Alcaldía confirme que ya los notificó, se quita el año de aquí.
     * Las determinaciones de 2025 sí se muestran: esas ya fueron notificadas.
     */
    const MANDAMIENTO = 'pp.estado_moroso = 5 AND pp.fecha_asignacion_mandamiento_moroso IS NOT NULL AND pp.ultimo_anio <> 2025';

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
     * De los periodos que salen de $de ("FROM predios_pagos pp JOIN predios p ... WHERE ..."), los ids que ya tienen
     * el certificado de publicación del mandamiento. Eso no está en la base: se sabe por el archivo.
     * Si no se ve la carpeta, ninguno: nunca se muestra uno sin poder comprobar que ya se publicó.
     */
    public static function publicados(string $de, array $params): array
    {
        $filas = Db::filas(
            "SELECT x.*, pro.identificacion FROM (SELECT pp.id, pp.id_predio, pp.factura_pago AS factura, p.codigo_predio $de) x "
            . str_replace('pp.id_predio', 'x.id_predio', self::PRINCIPAL),
            $params
        );
        if ($filas && !self::carpetaVisible()) {
            error_log('[psepaipa] no se ve la carpeta de Gestión Predial: no se muestran mandamientos');
        }
        return array_map('intval', array_column(array_filter($filas, fn($f) => self::existe($f, 'c') === true), 'id'));
    }

    /** Condición SQL "es uno de estos ids" (números nuestros, no texto de nadie). */
    public static function enIds(array $ids): string
    {
        return $ids ? ' AND pp.id IN (' . implode(',', array_map('intval', $ids)) . ')' : ' AND 1 = 0';
    }

    /** Los documentos de esa persona, del año más nuevo al más viejo. $tipo: 'determinacion' o 'mandamiento'. Con $idPredio, solo los de ese predio. */
    public static function listar(string $documento, string $tipo, int $idPredio = 0): array
    {
        $doc = self::documentoValido($documento);
        if ($doc === '') {
            return [];
        }
        $mandamiento = $tipo === 'mandamiento';
        $de = 'FROM predios_pagos pp JOIN predios p ON p.id = pp.id_predio AND p.estado = 1
              WHERE pp.id_predio IN (' . Predios::IDS_DEL_DOCUMENTO . ') AND ' . ($mandamiento ? self::MANDAMIENTO : self::DETERMINACION)
            . ($idPredio > 0 ? " AND pp.id_predio = $idPredio" : '');
        if ($mandamiento) {
            if (!self::carpetaVisible()) {
                throw new RuntimeException('no se ve la carpeta de Gestión Predial');
            }
            $de .= self::enIds(self::publicados($de, [$doc, $doc]));
        }
        $fecha = $mandamiento ? 'pp.fecha_asignacion_mandamiento_moroso' : 'pp.fecha_asignacion_constancia_moroso';
        return Db::filas(
            "SELECT pp.id, pp.ultimo_anio AS anio, pp.factura_pago AS factura, CONVERT(varchar(10), $fecha, 23) AS fecha
               $de ORDER BY pp.ultimo_anio DESC, pp.id",
            [$doc, $doc]
        );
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
        $periodo = Db::fila(
            'SELECT pp.id, pp.id_predio, pp.ultimo_anio AS anio, pp.factura_pago AS factura, p.codigo_predio, pro.identificacion
               FROM predios_pagos pp JOIN predios p ON p.id = pp.id_predio AND p.estado = 1 ' . self::PRINCIPAL . '
              WHERE pp.id = ? AND pp.id_predio IN (' . Predios::IDS_DEL_DOCUMENTO . ') AND ' . self::DOCUMENTOS[$letra][0],
            [$id, $doc, $doc]
        );
        // Un mandamiento sin publicar no se abre, ni se dice que existe, aunque alguien escriba la dirección.
        return $periodo !== null && in_array($letra, ['m', 'c'], true) && self::existe($periodo, 'c') !== true ? null : $periodo;
    }

    /** ¿Este proceso ve la carpeta con los documentos? (se mira una vez por página). */
    public static function carpetaVisible(): bool
    {
        static $vista = [];
        $carpeta = self::carpeta();
        return $vista[$carpeta] ??= $carpeta !== '' && @is_dir($carpeta . '/PROCESO_FISCALIZACION');
    }

    /**
     * ¿Está el archivo? Las mismas rutas de business/documentoPublico.php.
     * null = no se puede saber (este proceso no ve la carpeta).
     */
    public static function existe(array $periodo, string $letra): ?bool
    {
        $raiz = self::carpeta() . '/PROCESO_FISCALIZACION';
        if (!self::carpetaVisible()) {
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
        if (!self::carpetaVisible()) {
            return 'no se ve la carpeta PROCESO_FISCALIZACION de Gestión Predial';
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
