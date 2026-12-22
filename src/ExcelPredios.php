<?php
/**
 * "Descargar en Excel" de Mis predios: referencia, matrícula, dirección, lo que
 * debe y el valor de hoy de cada predio.
 *
 * El valor sale del cálculo oficial, predio por predio (cerca de medio segundo
 * cada uno), y no se guarda. Para que una empresa con muchos predios no choque
 * con el tiempo máximo del servidor, la página lo pide por tandas
 * (excel-predios.php, accion=calcular) y al final descarga el archivo; lo ya
 * calculado se lleva en la sesión y se borra al descargar.
 *
 * Se prende con 'excel_predios' en la configuración.
 */

declare(strict_types=1);

final class ExcelPredios
{
    /** Predios que se calculan como mucho por descarga; los demás dicen "Consultar en el portal". */
    const MAXIMO = 300;

    public static function activo(): bool
    {
        return (bool) config('excel_predios.activo', false);
    }

    /** ¿Lleva la columna con el valor de hoy? */
    public static function conValor(): bool
    {
        return (bool) config('excel_predios.valor', true);
    }

    /** De los predios de la persona, los pedidos ("12,45,..."; vacío = todos). Uno ajeno no entra. */
    public static function elegidos(array $mios, string $ids): array
    {
        $pedidos = array_flip(array_filter(array_map('intval', explode(',', $ids))));
        return $pedidos ? array_values(array_filter($mios, fn($p) => isset($pedidos[(int) $p['id']]))) : $mios;
    }

    /**
     * Ids que hay que calcular, hasta MAXIMO: los que deben y los que todavía no pagan el
     * año en curso (en enero nadie "debe" hasta que alguien consulta el predio).
     */
    public static function porCalcular(array $predios): array
    {
        return self::conValor() ? array_slice(self::sinConfirmar($predios), 0, self::MAXIMO) : [];
    }

    private static function sinConfirmar(array $predios): array
    {
        $anio = (int) date('Y');
        $ids = [];
        foreach ($predios as $p) {
            if ((int) $p['vigencias_debe'] > 0 || (int) $p['ultimo_anio_pago'] < $anio) {
                $ids[] = (int) $p['id'];
            }
        }
        return $ids;
    }

    /**
     * Lo que vale hoy un predio: ['total', 'vigencias', 'desde', 'acuerdo' (cuántas están en acuerdo de
     * pago, que no van en el total), 'faltan' (años sin liquidar que tampoco van)], o null si no se pudo calcular.
     */
    public static function valorDeHoy(int $id): ?array
    {
        try {
            $v = ['total' => 0.0, 'vigencias' => 0, 'desde' => null, 'acuerdo' => 0, 'faltan' => []];
            $anios = Db::filas('SELECT pp.ultimo_anio, pp.pagado, CASE WHEN ' . Predios::SE_DEBE . ' AND ' . Predios::EN_ACUERDO . ' THEN 1 ELSE 0 END AS acuerdo
                                  FROM predios_pagos pp WHERE pp.id_predio = ?', [$id]);
            $ultimo = (int) Db::valor('SELECT ultimo_anio_pago FROM predios WHERE id = ?', [$id]);
            // Años no seguidos se pagan por separado: se suma cada grupo.
            foreach (Predios::bloques($id) as [$desde, $hasta]) {
                $c = Predios::cotizar($id, $desde, $hasta);
                if (!$c['ok']) {
                    return null;
                }
                $v['total'] += (float) $c['total'];
                $v['vigencias'] += count($c['rango']);
                if ($c['rango'] && $v['desde'] === null) {
                    $v['desde'] = (int) $c['rango'][0]['ultimo_anio'];
                }
                foreach ($c['rango'] as $f) {
                    $anios[] = ['ultimo_anio' => $f['ultimo_anio'], 'pagado' => 0, 'acuerdo' => 0];
                }
            }
            $hay = [];
            foreach ($anios as $f) {
                $hay[(int) $f['ultimo_anio']] = true;
                $v['acuerdo'] += (int) $f['acuerdo'];
                $ultimo = (int) $f['pagado'] !== 0 ? max($ultimo, (int) $f['ultimo_anio']) : $ultimo;
            }
            // Del último año pagado hasta hoy, los que nadie ha liquidado (sin último año, solo se mira el actual).
            $anio = (int) date('Y');
            for ($a = $ultimo > 1900 ? $ultimo + 1 : $anio; $a <= $anio; $a++) {
                if (!isset($hay[$a])) {
                    $v['faltan'][] = $a;
                }
            }
            return $v;
        } catch (Throwable $t) {
            error_log('[psepaipa] excel, predio ' . $id . ': ' . $t->getMessage());
            return null;
        }
    }

    /** Calcula los que falten de $ids durante unos segundos y devuelve todos los valores que hay. */
    public static function calcular(array $ids, array $valores, float $segundos): array
    {
        $fin = microtime(true) + $segundos;
        foreach ($ids as $id) {
            if (array_key_exists($id, $valores)) {
                continue;
            }
            if (microtime(true) >= $fin) {
                break;
            }
            $valores[$id] = self::valorDeHoy($id);
        }
        return $valores;
    }

    /** Años seguidos juntos: "2019, 2022 a 2026". */
    public static function listaAnios(array $anios): string
    {
        $tramos = [];
        foreach ($anios as $a) {
            $n = count($tramos) - 1;
            if ($n >= 0 && $tramos[$n][1] === $a - 1) {
                $tramos[$n][1] = $a;
            } else {
                $tramos[] = [$a, $a];
            }
        }
        return implode(', ', array_map(fn($t) => $t[0] === $t[1] ? (string) $t[0] : $t[0] . ($t[1] === $t[0] + 1 ? ' y ' : ' a ') . $t[1], $tramos));
    }

    /** El archivo .xlsx, como bytes. $valores: lo que devolvió calcular(). */
    public static function archivo(array $predios, array $valores, string $nombre, string $documento): string
    {
        require_once RAIZ . '/src/XlsxSimple.php';
        $conValor = self::conValor();
        // Todos, también los que pasan del tope: de esos no se puede decir que están al día.
        $sinConfirmar = array_flip(self::sinConfirmar($predios));
        $x = new XlsxSimple('Predios', (string) config('municipio.color', '#1fa49d'));
        $titulos = ['N.º', 'Referencia catastral', 'Matrícula inmobiliaria', 'Dirección', 'Zona', 'Último año pagado', 'Estado', 'Vigencias que debe', 'Debe desde'];
        $anchos = [6, 34, 20, 40, 12, 12, 13, 12, 11];
        if ($conValor) {
            array_push($titulos, 'Valor a pagar hoy', 'Observación');
            array_push($anchos, 18, 46);
        }
        $x->anchos($anchos);
        $x->texto(1, 1, 'Predios a nombre de ' . $nombre, XlsxSimple::TITULO);
        $x->texto(2, 1, 'Documento ' . $documento . ' · Impuesto Predial Unificado, Alcaldía de ' . config('municipio.ciudad') . ' · ' . date('d/m/Y h:i a'), XlsxSimple::SUBTITULO);
        $x->texto(3, 1, $conValor
            ? 'Valores calculados con la fecha de hoy: los intereses y descuentos cambian. Este archivo es informativo y no sirve para pagar.'
            : 'Este archivo es informativo y no sirve para pagar.', XlsxSimple::SUBTITULO);
        foreach ($titulos as $i => $t) {
            $x->texto(5, $i + 1, $t, XlsxSimple::ENCABEZADO);
        }
        $f = 5;
        $suma = 0.0;
        $sinValor = 0;
        foreach ($predios as $p) {
            $f++;
            $id = (int) $p['id'];
            $v = $valores[$id] ?? null;
            $enLista = (int) $p['vigencias_debe'];
            $debe = $v !== null ? $v['vigencias'] : $enLista;
            $acuerdo = $v !== null ? $v['acuerdo'] : 0;
            // Sin deuda anotada y sin poder calcularlo no se puede decir que está al día.
            $duda = $v === null && $enLista === 0 && isset($sinConfirmar[$id]);
            $desde = $v !== null ? $v['desde'] : ($enLista > 0 ? (int) $p['debe_desde'] : null);
            $x->numero($f, 1, $f - 5, XlsxSimple::CENTRADO);
            $x->texto($f, 2, trim((string) $p['codigo_predio']), XlsxSimple::TEXTO);
            $x->texto($f, 3, trim((string) $p['matricula']), XlsxSimple::TEXTO);
            $x->texto($f, 4, trim((string) $p['direccion']), XlsxSimple::TEXTO);
            $x->texto($f, 5, trim((string) $p['zona']), XlsxSimple::TEXTO);
            if ((int) $p['ultimo_anio_pago'] > 0) {
                $x->numero($f, 6, (int) $p['ultimo_anio_pago'], XlsxSimple::CENTRADO);
            } else {
                $x->texto($f, 6, '', XlsxSimple::CENTRADO);
            }
            $x->texto($f, 7, $duda ? 'Por consultar' : ($debe > 0 ? 'Por pagar' : ($acuerdo > 0 ? 'En acuerdo' : ($v !== null && $v['faltan'] ? 'Sin liquidar' : 'Al día'))), XlsxSimple::CENTRADO);
            if ($duda) {
                $x->texto($f, 8, '', XlsxSimple::CENTRADO);
            } else {
                $x->numero($f, 8, $debe, XlsxSimple::CENTRADO);
            }
            if ($desde) {
                $x->numero($f, 9, $desde, XlsxSimple::CENTRADO);
            } else {
                $x->texto($f, 9, '', XlsxSimple::CENTRADO);
            }
            if (!$conValor) {
                continue;
            }
            $notas = [];
            if ($acuerdo > 0) {
                $notas[] = $acuerdo === 1 ? '1 vigencia en acuerdo de pago' : $acuerdo . ' vigencias en acuerdo de pago';
            }
            if ($v !== null && $v['faltan']) {
                $notas[] = 'No incluye ' . self::listaAnios($v['faltan']) . ', sin liquidar';
            }
            if ($v !== null && $debe > 0 && round($v['total']) == 0) {
                $notas[] = 'Liquidada en $ 0';
            }
            if ($v !== null || ($enLista === 0 && !isset($sinConfirmar[$id]))) {
                $total = $v !== null ? round($v['total']) : 0;
                $suma += $total;
                $x->numero($f, 10, $total, XlsxSimple::PESOS);
            } else {
                $x->texto($f, 10, '', XlsxSimple::PESOS);
                $notas[] = 'Consultar el valor en el portal';
                $sinValor++;
            }
            $x->texto($f, 11, implode('. ', $notas), XlsxSimple::TEXTO);
        }
        if ($conValor && $f > 5) {
            for ($c = 1; $c <= 9; $c++) {
                $x->texto($f + 1, $c, $c === 1 ? 'Total' : '', XlsxSimple::TOTAL);
            }
            $x->formula($f + 1, 10, 'SUM(J6:J' . $f . ')', XlsxSimple::TOTAL_PESOS, $suma);
            $x->texto($f + 1, 11, $sinValor === 0 ? '' : ($sinValor === 1 ? 'Falta 1 predio por consultar' : "Faltan $sinValor predios por consultar"), XlsxSimple::TOTAL);
        }
        $x->congelarDebajoDe(5);
        $x->autofiltro('A5:' . XlsxSimple::columna(count($titulos)) . max(6, $f));
        return $x->contenido();
    }
}
