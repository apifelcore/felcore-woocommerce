<?php
/** Consultas de la lista de facturas, el resumen del mes y el CSV. Los meses van en hora de Guatemala. */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabla propia: su nombre es el prefijo más una constante y los valores pasan por prepare().

class Felcore_Reportes
{
    /** Guatemala es UTC-6 todo el año. */
    const DESFASE = 6 * HOUR_IN_SECONDS;

    /** Filtros: mes (AAAA-MM), estado, tipo y buscar. Los que no son válidos se ignoran. */
    private static function condiciones($f)
    {
        global $wpdb;
        $donde = array('1 = 1');
        $rango = self::rango($f['mes'] ?? '');
        if ($rango) {
            $donde[] = $wpdb->prepare('creado >= %s AND creado < %s', $rango[0], $rango[1]);
        }
        if (isset(Felcore_Documentos::estados()[$f['estado'] ?? ''])) {
            $donde[] = $wpdb->prepare('estado = %s', $f['estado']);
        }
        if (isset(Felcore_Documentos::tipos()[$f['tipo'] ?? ''])) {
            $donde[] = $wpdb->prepare('tipo = %s', $f['tipo']);
        }
        $buscar = trim((string) ($f['buscar'] ?? ''));
        if ('' !== $buscar) {
            $como = '%' . $wpdb->esc_like($buscar) . '%';
            $donde[] = $wpdb->prepare('(pedido_id = %d OR receptor LIKE %s OR nombre_receptor LIKE %s OR autorizacion LIKE %s OR serie LIKE %s OR numero LIKE %s)', preg_match('/^#?(\d+)$/D', $buscar, $p) ? (int) $p[1] : 0, $como, $como, $como, $como, $como);
        }
        return implode(' AND ', $donde);
    }

    /** Inicio y fin del mes en UTC, o null. */
    private static function rango($mes)
    {
        if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/D', (string) $mes, $p)) {
            return null;
        }
        return array(
            gmdate('Y-m-d H:i:s', gmmktime(0, 0, 0, (int) $p[2], 1, (int) $p[1]) + self::DESFASE),
            gmdate('Y-m-d H:i:s', gmmktime(0, 0, 0, (int) $p[2] + 1, 1, (int) $p[1]) + self::DESFASE),
        );
    }

    /** Fecha guardada en UTC como hora de Guatemala. */
    public static function fecha($utc, $formato = 'd/m/Y H:i')
    {
        return gmdate($formato, strtotime($utc . ' UTC') - self::DESFASE);
    }

    public static function mes_actual()
    {
        return gmdate('Y-m', time() - self::DESFASE);
    }

    /** Meses con documentos, el más reciente primero. */
    public static function meses()
    {
        global $wpdb;
        return $wpdb->get_col("SELECT DISTINCT DATE_FORMAT(creado - INTERVAL 6 HOUR, '%Y-%m') AS mes FROM " . Felcore_Documentos::tabla() . ' ORDER BY mes DESC');
    }

    public static function contar($f)
    {
        global $wpdb;
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Felcore_Documentos::tabla() . ' WHERE ' . self::condiciones($f));
    }

    /** Sin el XML, que pesa y aquí no se usa. */
    public static function lista($f, $limite, $desde = 0)
    {
        global $wpdb;
        return $wpdb->get_results('SELECT id, pedido_id, seq, tipo, tipo_dte, estado, receptor, nombre_receptor, total, cuerpo, sandbox, autorizacion, serie, numero, fecha_emision, error, correo_enviado, creado FROM '
            . Felcore_Documentos::tabla() . ' WHERE ' . self::condiciones($f) . $wpdb->prepare(' ORDER BY id DESC LIMIT %d OFFSET %d', $limite, $desde));
    }

    /**
     * Totales del mes en centavos. Solo suman los documentos vigentes; las notas de crédito restan.
     * Las facturas de prueba no se mezclan con las reales.
     */
    public static function resumen($mes)
    {
        global $wpdb;
        $r = array('facturas' => 0, 'facturado' => 0, 'notas' => 0, 'acreditado' => 0, 'neto' => 0, 'anuladas' => 0, 'pendientes' => 0, 'errores' => 0);
        $filas = $wpdb->get_results($wpdb->prepare(
            "SELECT tipo = 'NCRE' AS nota, estado, COUNT(*) AS n, SUM(total) AS total FROM " . Felcore_Documentos::tabla() . ' WHERE ' . self::condiciones(array('mes' => $mes)) . ' AND sandbox = %d GROUP BY nota, estado',
            (int) Felcore_Conexion::datos()['sandbox']
        ));
        foreach ($filas as $fila) {
            if (in_array($fila->estado, array('issued', 'annulling'), true)) {
                $r[$fila->nota ? 'notas' : 'facturas'] += (int) $fila->n;
                $r[$fila->nota ? 'acreditado' : 'facturado'] += (int) $fila->total;
            }
            if ('annulled' === $fila->estado) {
                $r['anuladas'] += (int) $fila->n;
            } elseif ('failed' === $fila->estado) {
                $r['errores'] += (int) $fila->n;
            } elseif ('issued' !== $fila->estado) {
                $r['pendientes'] += (int) $fila->n;
            }
        }
        $r['neto'] = $r['facturado'] - $r['acreditado'];
        return $r;
    }

    public static function csv($f)
    {
        $celda = function ($valor) {
            $valor = (string) $valor;
            // Un texto que empieza así se ejecutaría como fórmula al abrirlo en Excel. Los montos negativos sí son números.
            if (preg_match('/^[=+\-@\t\r]/', $valor) && !is_numeric($valor)) {
                $valor = "'" . $valor;
            }
            return '"' . str_replace('"', '""', $valor) . '"';
        };
        $estados = Felcore_Documentos::estados();
        $filas = array(array('Pedido', 'Tipo', 'Fecha', 'Estado', 'NIT receptor', 'Nombre receptor', 'Total GTQ', 'Serie', 'Número', 'Autorización', 'Establecimiento', 'Prueba', 'Correo enviado'));
        $desde = 0;
        do {
            $documentos = self::lista($f, 500, $desde);
            $desde += 500;
            foreach ($documentos as $d) {
                $filas[] = array(
                    $d->pedido_id, $d->tipo_dte ?: $d->tipo, self::fecha($d->creado, 'Y-m-d H:i'), $estados[$d->estado] ?? $d->estado,
                    $d->receptor, $d->nombre_receptor, number_format(('NCRE' === $d->tipo ? -1 : 1) * $d->total / 100, 2, '.', ''),
                    $d->serie, $d->numero, $d->autorizacion, json_decode($d->cuerpo, true)['establecimiento'] ?? '', $d->sandbox ? 'sí' : '', $d->correo_enviado ? 'sí' : '',
                );
            }
        } while (500 === count($documentos));
        // BOM: sin él Excel no lee las tildes.
        return "\xEF\xBB\xBF" . implode("\r\n", array_map(function ($fila) use ($celda) {
            return implode(',', array_map($celda, $fila));
        }, $filas));
    }
}
