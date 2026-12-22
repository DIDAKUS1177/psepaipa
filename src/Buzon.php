<?php
/**
 * Buzón del ciudadano: un mensaje por cada determinación y cada mandamiento
 * de pago publicados en Gestión Predial sobre sus predios (el mandamiento,
 * cuando ya tiene su certificado de publicación).
 *
 * Los mensajes NO se copian: salen en vivo de predios_pagos (Fiscalizacion).
 * Aparecen en cuanto la Alcaldía publica, y si devuelve el predio de etapa
 * dejan de verse. La tabla propia, pse_buzon, solo guarda por persona qué ya
 * leyó y qué ya se le avisó por correo (herramientas/instalar-buzon.php).
 *
 * Solo cuenta lo publicado desde 'buzon.desde': sin esa fecha no hay buzón, y
 * así al prenderlo nadie recibe avisos de miles de documentos de años pasados.
 *
 * Una publicación se reconoce por periodo + tipo + día: si la Alcaldía
 * devuelve el predio y lo publica otro día, es un mensaje nuevo.
 */

declare(strict_types=1);

final class Buzon
{
    const POR_PAGINA = 50;
    /** Veces que se intenta un correo cuando falla el servidor (uno por hora) antes de dejarlo. */
    const INTENTOS = 100;
    /** Minutos sin intentar nada después de una falla del servidor de correo. */
    const PAUSA = 60;

    /** AAAA-MM-DD desde el que cuentan las publicaciones, o '' si no está configurado. */
    public static function desde(): string
    {
        $d = (string) config('buzon.desde', '');
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $d : '';
    }

    public static function activo(): bool
    {
        return Fiscalizacion::activo() && self::desde() !== '';
    }

    public static function instalado(): bool
    {
        return Db::valor("SELECT OBJECT_ID('pse_buzon', 'U')") !== null;
    }

    /**
     * Publicaciones desde la fecha, como tabla. $donde agrega condición sobre pp; va dos veces, con sus parámetros.
     * $soloM va solo en los mandamientos: los que ya tienen certificado (sin él salen todos los generados).
     */
    private static function publicaciones(string $donde = '', string $soloM = ''): string
    {
        $una = fn(string $tipo, string $fecha, string $cond): string =>
            "SELECT pp.id, pp.id_predio, pp.ultimo_anio AS anio, pp.factura_pago AS factura, '$tipo' AS tipo, CONVERT(varchar(10), $fecha, 23) AS publicado
               FROM predios_pagos pp WHERE $cond AND $fecha >= ? $donde";
        return '(' . $una('D', 'pp.fecha_asignacion_constancia_moroso', Fiscalizacion::DETERMINACION)
            . ' UNION ALL ' . $una('M', 'pp.fecha_asignacion_mandamiento_moroso', Fiscalizacion::MANDAMIENTO) . $soloM . ')';
    }

    /** FROM con los mensajes de una persona (m, p, b) y sus parámetros. */
    private static function deLaPersona(string $doc): array
    {
        $uno = [self::desde() . 'T00:00:00', $doc, $doc];
        $suyos = 'AND pp.id_predio IN (' . Predios::IDS_DEL_DOCUMENTO . ')';
        $conCertificado = Fiscalizacion::publicados('FROM predios_pagos pp JOIN predios p ON p.id = pp.id_predio AND p.estado = 1
             WHERE ' . Fiscalizacion::MANDAMIENTO . ' AND pp.fecha_asignacion_mandamiento_moroso >= ? ' . $suyos, $uno);
        return [
            'FROM ' . self::publicaciones($suyos, Fiscalizacion::enIds($conCertificado)) . ' m
               JOIN predios p ON p.id = m.id_predio AND p.estado = 1
               LEFT JOIN pse_buzon b ON b.documento = ? AND b.id_predio_pago = m.id AND b.tipo = m.tipo AND b.publicado = m.publicado',
            array_merge($uno, $uno, [$doc]),
        ];
    }

    /** Mensajes de la persona, los más nuevos primero. ['filas' => [...], 'total' => n, 'sinLeer' => n]. */
    public static function listar(string $documento, int $pagina = 1): array
    {
        $doc = Fiscalizacion::documentoValido($documento);
        if ($doc === '') {
            return ['filas' => [], 'total' => 0, 'sinLeer' => 0];
        }
        [$de, $params] = self::deLaPersona($doc);
        $n = Db::fila("SELECT COUNT(*) AS total, SUM(CASE WHEN b.leido_en IS NULL THEN 1 ELSE 0 END) AS sin_leer $de", $params);
        $desde = (max(1, $pagina) - 1) * self::POR_PAGINA;
        $filas = Db::filas(
            "SELECT m.id, m.anio, m.factura, m.tipo, m.publicado, p.codigo_predio, p.direccion, CASE WHEN b.leido_en IS NULL THEN 0 ELSE 1 END AS leido
             $de ORDER BY m.publicado DESC, m.anio DESC, p.codigo_predio, m.id, m.tipo OFFSET $desde ROWS FETCH NEXT " . self::POR_PAGINA . ' ROWS ONLY',
            $params
        );
        return ['filas' => $filas, 'total' => (int) $n['total'], 'sinLeer' => (int) $n['sin_leer']];
    }

    /**
     * Cuántos sin leer, para el menú (se cuenta cada dos minutos por sesión).
     * Si algo falla el menú sale sin número: nunca tumba la página.
     */
    public static function sinLeer(string $documento, bool $recontar = false): int
    {
        $g = $_SESSION['buzon_sin_leer'] ?? null;
        if (!$recontar && is_array($g) && time() - $g['en'] < 120) {
            return (int) $g['n'];
        }
        $n = 0;
        try {
            $doc = Fiscalizacion::documentoValido($documento);
            if ($doc !== '') {
                [$de, $params] = self::deLaPersona($doc);
                $n = (int) Db::valor("SELECT COUNT(*) $de WHERE b.leido_en IS NULL", $params);
            }
        } catch (Throwable $t) {
            error_log('[psepaipa] buzón, contar: ' . $t->getMessage());
        }
        $_SESSION['buzon_sin_leer'] = ['n' => $n, 'en' => time()];
        return $n;
    }

    /** Marca leídos los mensajes de la persona: el de un periodo y tipo ('D' o 'M'), o todos. */
    public static function marcarLeidos(string $documento, ?int $idPeriodo = null, ?string $tipo = null): void
    {
        $doc = Fiscalizacion::documentoValido($documento);
        if ($doc === '') {
            return;
        }
        [$de, $params] = self::deLaPersona($doc);
        $uno = '';
        if ($idPeriodo !== null) {
            $uno = ' AND m.id = ? AND m.tipo = ?';
            array_push($params, $idPeriodo, (string) $tipo);
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            // Una persona a la vez: dos pestañas abiertas no deben chocar con la clave única.
            Db::candado('pse_buzon_' . $doc);
            Db::ejecutar("INSERT INTO pse_buzon (documento, id_predio_pago, tipo, publicado, leido_en)
                          SELECT ?, m.id, m.tipo, m.publicado, GETDATE() $de WHERE b.id IS NULL $uno", array_merge([$doc], $params));
            Db::ejecutar("UPDATE b SET leido_en = GETDATE() $de WHERE b.leido_en IS NULL AND b.id IS NOT NULL $uno", $params);
            $pdo->commit();
        } catch (Throwable $t) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $t;
        }
        unset($_SESSION['buzon_sin_leer']);
    }

    /* ---------------------------------------------------------------- correo */

    /** 'no' (nadie), 'prueba' (solo buzon.correo_prueba) o 'todos'. Cualquier otra cosa es 'no'. */
    public static function modoCorreo(): string
    {
        $m = (string) config('buzon.correo', 'no');
        return in_array($m, ['prueba', 'todos'], true) ? $m : 'no';
    }

    /**
     * Deja puesta la cuenta con que salen los avisos: la de Industria y Comercio si está 'buzon.correo_ica'
     * (solo para este proceso: "Olvidé mi contraseña" sigue con la suya) o, sin ella, la del portal.
     * Devuelve qué falta, o null.
     */
    public static function prepararCorreo(): ?string
    {
        $ruta = (string) config('buzon.correo_ica', '');
        if ($ruta !== '') {
            $c = Correo::deIca($ruta);
            if ($c === null) {
                return 'no se pudo leer la cuenta de correo de Industria y Comercio';
            }
            $GLOBALS['CONFIG']['correo'] = $c;
        }
        return Correo::disponible() ? null : 'el correo del portal no está configurado';
    }

    /**
     * A quién le falta su aviso: [documento => ['usuario' => fila, 'mensajes' => [...]]].
     * Una persona recibe como mucho un correo al día, con todo lo nuevo junto.
     */
    public static function porAvisar(): array
    {
        $usuarios = [];
        foreach (Db::filas("SELECT id, documento, nombres, correo_electronico FROM usuarios_pse WHERE UPPER(LTRIM(RTRIM(estado))) = 'A' ORDER BY id") as $u) {
            $doc = Fiscalizacion::documentoValido((string) $u['documento']);
            // Con dos cuentas del mismo documento vale la primera de correo válido, igual que "Olvidé mi contraseña".
            if ($doc !== '' && (!isset($usuarios[$doc]) || (!self::correoValido($usuarios[$doc]) && self::correoValido($u)))) {
                $usuarios[$doc] = $u;
            }
        }
        if (self::modoCorreo() === 'prueba') {
            $prueba = array_map([Cuentas::class, 'normalizarDocumento'], array_map('strval', (array) config('buzon.correo_prueba', [])));
            $usuarios = array_filter($usuarios, fn($doc) => in_array((string) $doc, $prueba, true), ARRAY_FILTER_USE_KEY);
        }
        if (!$usuarios) {
            return [];
        }

        $hechos = [];
        $avisadosHoy = [];
        $falloEn = [];
        foreach (Db::filas('SELECT documento, id_predio_pago, tipo, publicado, leido_en, correo_estado, correo_intentos, correo_en,
                                   CASE WHEN CAST(correo_en AS date) = CAST(GETDATE() AS date) THEN 1 ELSE 0 END AS hoy
                              FROM pse_buzon WHERE publicado >= ? OR correo_en >= CAST(GETDATE() AS date)', [self::desde()]) as $f) {
            $doc = (string) $f['documento'];
            // Ya se le avisó, ya lo leyó en el portal, o el correo falló demasiadas veces.
            if ($f['leido_en'] !== null || ($f['correo_estado'] !== null && ($f['correo_estado'] !== 'fallo' || (int) $f['correo_intentos'] >= self::INTENTOS))) {
                $hechos[$doc . '|' . $f['id_predio_pago'] . $f['tipo'] . $f['publicado']] = true;
            }
            if ((int) $f['hoy'] === 1 && $f['correo_estado'] !== 'fallo') {
                $avisadosHoy[$doc] = true;
            }
            if ($f['correo_estado'] === 'fallo') {
                $falloEn[$doc] = max($falloEn[$doc] ?? '', (string) $f['correo_en']);
            }
        }

        $salida = [];
        $desde = self::desde() . 'T00:00:00';
        $st = Db::pdo()->prepare('SELECT m.id, m.tipo, m.publicado, pr.identificacion
               FROM ' . self::publicaciones() . ' m
               JOIN predios p ON p.id = m.id_predio AND p.estado = 1
               JOIN predios_propietarios prp ON prp.id_predio = m.id_predio
               JOIN propietarios pr ON pr.id = prp.id_propietario
              ORDER BY m.publicado, m.id');
        $st->execute([$desde, $desde]);
        $conCertificado = []; // se mira una vez por mandamiento, y solo los de quien tiene cuenta
        while (($f = $st->fetch()) !== false) {
            $identificacion = trim((string) $f['identificacion']);
            $posibles = [Fiscalizacion::documentoValido($identificacion)];
            if (strpos($identificacion, '-') > 0) {
                $posibles[] = Fiscalizacion::documentoValido(strstr($identificacion, '-', true));
            }
            foreach (array_unique($posibles) as $doc) {
                if ($doc === '' || !isset($usuarios[$doc]) || isset($avisadosHoy[$doc])) {
                    continue;
                }
                $clave = $f['id'] . $f['tipo'] . $f['publicado'];
                if (!isset($hechos[$doc . '|' . $clave])) {
                    if ($f['tipo'] === 'M') {
                        $conCertificado[$f['id']] ??= (bool) Fiscalizacion::publicados('FROM predios_pagos pp JOIN predios p ON p.id = pp.id_predio WHERE pp.id = ?', [(int) $f['id']]);
                        if (!$conCertificado[$f['id']]) {
                            continue;
                        }
                    }
                    $salida[$doc]['usuario'] = $usuarios[$doc];
                    $salida[$doc]['mensajes'][$clave] = ['id' => (int) $f['id'], 'tipo' => $f['tipo'], 'publicado' => $f['publicado']];
                }
            }
        }
        // Quien ya falló va al final, el más antiguo primero: así nadie detiene a los demás.
        uksort($salida, fn($a, $b) => ($falloEn[$a] ?? '') <=> ($falloEn[$b] ?? ''));
        return $salida;
    }

    private static function correoValido(array $usuario): bool
    {
        return (bool) filter_var(trim((string) $usuario['correo_electronico']), FILTER_VALIDATE_EMAIL);
    }

    /**
     * Asunto, texto y HTML del correo. Sin valores, direcciones ni referencias: el correo puede ser viejo o
     * de otra persona. Tampoco menciona la contraseña. (Las muestras del 2026-12-22 llegaron a Spam con y sin esa
     * línea: no era el texto.)
     */
    public static function redactar(string $nombre, int $determinaciones, int $mandamientos): array
    {
        $ciudad = (string) config('municipio.ciudad', '');
        $nombre = mb_convert_case(mb_strtolower(trim($nombre)), MB_CASE_TITLE);
        $lineas = [];
        if ($determinaciones > 0) {
            $lineas[] = $determinaciones === 1 ? '1 determinación del impuesto predial (factura)' : $determinaciones . ' determinaciones del impuesto predial (facturas)';
        }
        if ($mandamientos > 0) {
            $lineas[] = $mandamientos === 1 ? '1 mandamiento de pago' : $mandamientos . ' mandamientos de pago';
        }
        $contacto = (string) config('municipio.correo', '');
        $que = "La Alcaldía de $ciudad publicó documentos de predios que están a tu nombre:";
        $donde = 'Puedes consultarlos en la opción Buzón del portal del Impuesto Predial: ' . urlPublica();
        $nota = 'Este correo es solo un aviso y no reemplaza la notificación oficial.' . ($contacto !== '' ? " Si tienes dudas, escribe a $contacto." : '');
        $firma = "Alcaldía de $ciudad" . ((string) config('municipio.secretaria', '') !== '' ? ' · ' . config('municipio.secretaria') : '');
        $texto = "Impuesto Predial - Alcaldía de $ciudad\n\nHola $nombre,\n\n$que\n\n- " . implode("\n- ", $lineas) . "\n\n$donde\n\n$nota\n\n$firma\n";
        $html = '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;">' . "\n"
            . '<h3 style="color:#17756f;">Impuesto Predial - Alcaldía de ' . e($ciudad) . "</h3>\n"
            . '<p>Hola <strong>' . e($nombre) . "</strong>,</p>\n<p>" . e($que) . "</p>\n"
            . '<div style="padding:14px 18px;background:#f1f3f4;border-radius:8px;margin:20px 0;font-weight:bold;line-height:1.7;">'
            . implode('<br>', array_map('e', $lineas)) . "</div>\n"
            . '<p>' . e($donde) . "</p>\n"
            . '<p style="color:#666;font-size:13px;">' . e($nota) . "</p>\n<hr>\n"
            . '<p style="color:#666;font-size:12px;">' . e($firma) . "</p>\n</div>\n";
        return ["Documentos del Impuesto Predial - Alcaldía de $ciudad", $texto, $html];
    }

    /**
     * Manda los avisos pendientes. Antes de cada correo lo anota como "enviando":
     * si el proceso se corta, esa persona no lo recibe dos veces (queda para
     * revisar a mano). Si el servidor de correo falla, la corrida se detiene y se
     * espera una hora: así una caída no gasta los intentos de nadie ni insiste
     * contra la cuenta. Devuelve el resumen de la corrida.
     */
    public static function avisar(bool $simular = false): array
    {
        $r = ['pendientes' => 0, 'enviados' => 0, 'sin_correo' => 0, 'rechazados' => 0, 'inciertos' => 0, 'fallidos' => 0, 'quedan' => 0, 'pausa' => false];
        // Una corrida a la vez (la tarea puede encontrarse con la anterior). El candado va ANTES de leer
        // quién falta: con una lista vieja se repetirían los correos que la otra acaba de mandar.
        $turno = !$simular && Db::candadoSesion('pse_buzon_avisar');
        $pendientes = self::porAvisar();
        $r['pendientes'] = count($pendientes);
        if (!$turno) {
            $r['quedan'] = $r['pendientes'];
            return $r;
        }
        $r['pausa'] = (int) Db::valor("SELECT COUNT(*) FROM pse_buzon WHERE correo_estado = 'fallo' AND correo_en > DATEADD(minute, -" . self::PAUSA . ', GETDATE())') > 0;
        $hoy = (int) Db::valor("SELECT COUNT(DISTINCT documento) FROM pse_buzon WHERE correo_en >= CAST(GETDATE() AS date) AND correo_estado IN ('enviando', 'enviado', 'incierto')");
        $cupo = $r['pausa'] ? 0 : max(0, min((int) config('buzon.correos_por_corrida', 30), (int) config('buzon.correos_por_dia', 100) - $hoy));
        foreach ($pendientes as $doc => $x) {
            $doc = (string) $doc;
            if (!self::correoValido($x['usuario'])) {
                self::anotarCorreo($doc, $x['mensajes'], 'sin_correo');
                $r['sin_correo']++;
                continue;
            }
            if ($cupo <= 0) {
                $r['quedan']++;
                continue;
            }
            $tipos = array_count_values(array_column($x['mensajes'], 'tipo'));
            [$asunto, $texto, $html] = self::redactar((string) $x['usuario']['nombres'], $tipos['D'] ?? 0, $tipos['M'] ?? 0);
            if (!self::anotarCorreo($doc, $x['mensajes'], 'enviando')) {
                continue; // otro proceso ya lo tomó
            }
            $cupo--;
            try {
                Correo::enviar(trim((string) $x['usuario']['correo_electronico']), (string) $x['usuario']['nombres'], $asunto, $texto, $html);
                $estado = 'enviado';
                $r['enviados']++;
            } catch (CorreoRechazado $t) {
                $estado = 'rechazado';
                $r['rechazados']++;
            } catch (CorreoIncierto $t) {
                $estado = 'incierto';
                $r['inciertos']++;
                $cupo = 0;
            } catch (Throwable $t) {
                error_log('[psepaipa] buzón, correo: ' . $t->getMessage());
                $estado = 'fallo';
                $r['fallidos']++;
                $cupo = 0;
            }
            try {
                self::anotarCorreo($doc, $x['mensajes'], $estado);
            } catch (Throwable $t) {
                // Se queda en "enviando", que nunca se repite: mejor un aviso de menos que uno doble.
                error_log("[psepaipa] buzón: no se pudo anotar '$estado': " . $t->getMessage());
                $cupo = 0;
            }
        }
        return $r;
    }

    /** Avisos que no terminaron bien, por estado, para verificar.php: ['incierto' => personas, ...]. */
    public static function porRevisar(): array
    {
        return array_column(Db::filas("SELECT correo_estado, COUNT(DISTINCT documento) AS personas FROM pse_buzon
                                        WHERE correo_estado NOT IN ('enviado', 'enviando') OR (correo_estado = 'enviando' AND correo_en < DATEADD(hour, -1, GETDATE()))
                                        GROUP BY correo_estado"), 'personas', 'correo_estado');
    }

    /**
     * Anota cómo va el correo de esos mensajes. "enviando" es tomar el turno: solo si ninguno se
     * mandó ya; si no, no cambia nada y devuelve false.
     */
    private static function anotarCorreo(string $doc, array $mensajes, string $estado): bool
    {
        $tomar = $estado === 'enviando';
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            Db::candado('pse_buzon_' . $doc);
            foreach ($mensajes as $m) {
                $clave = [$doc, $m['id'], $m['tipo'], $m['publicado']];
                $donde = 'WHERE documento = ? AND id_predio_pago = ? AND tipo = ? AND publicado = ?';
                $n = Db::ejecutar('UPDATE pse_buzon SET correo_estado = ?, correo_en = GETDATE(), correo_intentos = correo_intentos + ? ' . $donde
                    . ($tomar ? " AND (correo_estado IS NULL OR correo_estado = 'fallo')" : ''), [$estado, $tomar ? 1 : 0, ...$clave]);
                if ($n === 0 && $tomar && (int) Db::valor('SELECT COUNT(*) FROM pse_buzon ' . $donde, $clave) > 0) {
                    $pdo->rollBack();
                    return false;
                }
                if ($n === 0) {
                    Db::ejecutar('INSERT INTO pse_buzon (documento, id_predio_pago, tipo, publicado, correo_estado, correo_en, correo_intentos)
                                  VALUES (?, ?, ?, ?, ?, GETDATE(), ?)', [...$clave, $estado, $tomar ? 1 : 0]);
                }
            }
            $pdo->commit();
            return true;
        } catch (Throwable $t) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $t;
        }
    }
}
