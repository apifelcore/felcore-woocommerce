<?php
/**
 * Documentos FEL y su cola. Reglas que evitan duplicados:
 * - Clave única por pedido + seq. Una factura nueva solo existe si la anterior quedó anulada, y hay una nota de crédito por reembolso.
 * - Cada cambio de estado es condicional: solo un proceso puede ganar.
 * - Un resultado incierto nunca se reenvía sin comprobar antes que la SAT no emitió.
 */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabla propia: su nombre es el prefijo más una constante y los valores pasan por prepare().

class Felcore_Documentos
{
    const MAX_INTENTOS = 3;

    const EN_CURSO = array('pending', 'processing', 'uncertain', 'annulling');

    public static function estados()
    {
        return array(
            'pending' => __('En cola', 'felcore-fel'),
            'processing' => __('En proceso', 'felcore-fel'),
            'issued' => __('Emitida', 'felcore-fel'),
            'failed' => __('Error', 'felcore-fel'),
            'uncertain' => __('Por verificar', 'felcore-fel'),
            'annulling' => __('Anulando', 'felcore-fel'),
            'annulled' => __('Anulada', 'felcore-fel'),
        );
    }

    public static function iniciar()
    {
        if (get_option('felcore_version') !== FELCORE_FEL_VERSION) {
            self::instalar();
        }
        add_action('felcore_procesar', array(__CLASS__, 'procesar'));
        add_action('felcore_revisar', array(__CLASS__, 'revisar'));
        add_action('admin_init', function () {
            if (!as_has_scheduled_action('felcore_revisar')) {
                as_schedule_recurring_action(time() + 60, 5 * MINUTE_IN_SECONDS, 'felcore_revisar', array(), 'felcore', true);
            }
        });
    }

    public static function instalar()
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta('CREATE TABLE ' . self::tabla() . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            pedido_id bigint(20) unsigned NOT NULL,
            seq int(10) unsigned NOT NULL DEFAULT 0,
            tipo varchar(10) NOT NULL DEFAULT 'FACT',
            tipo_dte varchar(10) NOT NULL DEFAULT '',
            estado varchar(20) NOT NULL,
            estado_desde datetime NOT NULL,
            receptor varchar(20) NOT NULL DEFAULT '',
            nombre_receptor varchar(255) NOT NULL DEFAULT '',
            total bigint(20) NOT NULL DEFAULT 0,
            cuerpo longtext NOT NULL,
            reembolsos text NOT NULL,
            xml longtext NOT NULL,
            clave char(36) NOT NULL DEFAULT '',
            intentos int(10) unsigned NOT NULL DEFAULT 0,
            sandbox tinyint(1) NOT NULL DEFAULT 0,
            autorizacion varchar(100) NOT NULL DEFAULT '',
            serie varchar(100) NOT NULL DEFAULT '',
            numero varchar(100) NOT NULL DEFAULT '',
            fecha_emision varchar(40) NOT NULL DEFAULT '',
            error text NOT NULL,
            motivo_anulacion varchar(255) NOT NULL DEFAULT '',
            clave_anulacion char(36) NOT NULL DEFAULT '',
            anulacion_enviada tinyint(1) NOT NULL DEFAULT 0,
            tras_anular varchar(10) NOT NULL DEFAULT '',
            revision tinyint(1) NOT NULL DEFAULT 0,
            huella varchar(32) NOT NULL DEFAULT '',
            correo_enviado datetime DEFAULT NULL,
            creado datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY pedido_seq (pedido_id,seq),
            KEY estado (estado,estado_desde),
            KEY autorizacion (autorizacion)
        ) " . $wpdb->get_charset_collate() . ';');
        update_option('felcore_version', FELCORE_FEL_VERSION);
    }

    public static function uno($id)
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::tabla() . ' WHERE id = %d', $id));
    }

    /** Documentos del pedido, el más reciente primero. */
    public static function del_pedido($pedido_id)
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::tabla() . ' WHERE pedido_id = %d ORDER BY seq DESC', $pedido_id));
    }

    public static function en_curso()
    {
        global $wpdb;
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::tabla() . " WHERE estado IN ('pending','processing','uncertain','annulling')");
    }

    /**
     * Encola la factura del pedido. Reutiliza la que tuvo error; tras una anulación crea la siguiente.
     * Con datos que no se pueden facturar queda en error, con el motivo.
     */
    public static function emitir(WC_Order $pedido)
    {
        if (!Felcore_Conexion::lista()) {
            throw new Felcore_Error(__('La facturación FEL no está activa.', 'felcore-fel'));
        }
        $documentos = self::del_pedido($pedido->get_id());
        $ultimo = self::factura($pedido->get_id());
        if ($ultimo && !in_array($ultimo->estado, array('failed', 'annulled'), true)) {
            throw new Felcore_Error(__('El pedido ya tiene una factura vigente o en proceso.', 'felcore-fel'));
        }

        $error = '';
        $cuerpo = array();
        // La misma lista para el detalle y para el registro: un reembolso que llegue después tendrá su propio cuadre.
        $reembolsos = Felcore_Pedido::reembolsos($pedido);
        try {
            $cuerpo = Felcore_Pedido::cuerpo($pedido, $reembolsos);
        } catch (Felcore_Error $e) {
            $error = $e->getMessage();
        }
        $valores = array(
            'tipo' => isset($cuerpo['periodos']) ? 'FCAM' : 'FACT',
            'huella' => Felcore_Pedido::huella($pedido),
            'receptor' => (string) ($cuerpo['nit_receptor'] ?? $cuerpo['cui_receptor'] ?? $cuerpo['id_extranjero_receptor'] ?? ''),
            'total' => Felcore_Pedido::restante($pedido, $reembolsos),
            'cuerpo' => (string) wp_json_encode($cuerpo),
            'reembolsos' => implode(',', array_keys($reembolsos)),
            'error' => $error,
        );
        $id = self::registrar($pedido->get_id(), $valores, $error ? 'failed' : 'pending', $ultimo && 'failed' === $ultimo->estado ? $ultimo : null, $documentos);
        if (!$id) {
            throw new Felcore_Error(__('El pedido ya tiene una factura vigente o en proceso.', 'felcore-fel'));
        }
        if ($error) {
            /* translators: %s: motivo */
            $pedido->add_order_note(sprintf(__('FEL: no se puede facturar. %s', 'felcore-fel'), $error));
            return;
        }
        self::encolar($id);
    }

    /** Encola la nota de crédito de un reembolso. Reutiliza la que tuvo error. */
    public static function nota_credito(WC_Order $pedido, $factura, $reembolso)
    {
        $documentos = self::del_pedido($pedido->get_id());
        $fallida = null;
        foreach ($documentos as $d) {
            if ('NCRE' === $d->tipo && 'failed' === $d->estado && (string) $reembolso->get_id() === $d->reembolsos) {
                $fallida = $d;
            }
        }
        /* translators: %s: número de pedido */
        $motivo = sprintf(__('Devolución del pedido %s', 'felcore-fel'), $pedido->get_order_number());
        // Receptor, dirección y establecimiento iguales a los de la factura, aunque el pedido haya cambiado.
        $cuerpo = array_merge(array_diff_key(json_decode($factura->cuerpo, true), array('periodos' => 0, 'abono' => 0, 'fecha_fin' => 0)), array(
            'items' => Felcore_Pedido::items_reembolso($pedido, $reembolso),
            'referencia' => array(
                'numero_autorizacion' => $factura->autorizacion,
                'fecha_emision' => self::fecha($factura),
                'serie' => $factura->serie,
                'numero' => $factura->numero,
                'motivo_ajuste' => mb_substr($motivo . ($reembolso->get_reason() ? ': ' . $reembolso->get_reason() : ''), 0, 200),
            ),
        ));
        $id = self::registrar($pedido->get_id(), array(
            'tipo' => 'NCRE',
            'receptor' => $factura->receptor,
            'total' => Felcore_Pedido::centavos($reembolso->get_amount()),
            'cuerpo' => (string) wp_json_encode($cuerpo),
            'reembolsos' => (string) $reembolso->get_id(),
            'error' => '',
        ), 'pending', $fallida, $documentos);
        if ($id) {
            self::encolar($id);
        }
    }

    /** Guarda el documento por emitir y devuelve su id, o 0 si otro proceso registró uno primero. */
    private static function registrar($pedido_id, $valores, $estado, $fallido, $documentos)
    {
        global $wpdb;
        $valores += array(
            'intentos' => 0,
            'xml' => '',
            // Tras un rechazo definitivo FELCORE exige otra clave; un resultado incierto conserva la suya.
            'clave' => wp_generate_uuid4(),
            'sandbox' => (int) Felcore_Conexion::datos()['sandbox'],
        );
        if ($fallido) {
            return self::pasar($fallido->id, array('failed'), $estado, $valores) ? (int) $fallido->id : 0;
        }
        $ahora = current_time('mysql', true);
        $columnas = array_merge($valores, array(
            'pedido_id' => $pedido_id, 'seq' => $documentos ? $documentos[0]->seq + 1 : 0,
            'estado' => $estado, 'estado_desde' => $ahora, 'creado' => $ahora,
        ));
        // INSERT IGNORE: si dos procesos llegan a la vez, la clave única deja pasar solo uno.
        $gano = 1 === $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO ' . self::tabla() . ' (`' . implode('`,`', array_keys($columnas)) . '`) VALUES ('
            . implode(',', array_fill(0, count($columnas), '%s')) . ')',
            array_values($columnas)
        ));
        return $gano ? (int) $wpdb->insert_id : 0;
    }

    /** La factura más reciente del pedido, sin contar notas de crédito. */
    public static function factura($pedido_id)
    {
        foreach (self::del_pedido($pedido_id) as $d) {
            if ('NCRE' !== $d->tipo) {
                return $d;
            }
        }
        return null;
    }

    /** La factura emitida del pedido, o null. */
    public static function vigente($pedido_id)
    {
        $d = self::factura($pedido_id);
        return $d && 'issued' === $d->estado ? $d : null;
    }

    /** Fecha de emisión como AAAA-MM-DD. La SAT también la devuelve como «26-dic-2026». */
    private static function fecha($d)
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $d->fecha_emision, $iso)) {
            return $iso[0];
        }
        $meses = array('ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic');
        if (preg_match('/^(\d{1,2})-([a-z]{3})[a-z]*\.?-(\d{4})/i', $d->fecha_emision, $p)) {
            $mes = array_search(str_replace('set', 'sep', strtolower($p[2])), $meses, true);
            if (false !== $mes) {
                return sprintf('%s-%02d-%02d', $p[3], $mes + 1, $p[1]);
            }
        }
        return (new DateTime($d->creado, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Guatemala'))->format('Y-m-d');
    }

    public static function tipos()
    {
        return array(
            'FACT' => __('Factura', 'felcore-fel'),
            'FCAM' => __('Factura cambiaria', 'felcore-fel'),
            'NCRE' => __('Nota de crédito', 'felcore-fel'),
        );
    }

    public static function nombre($d)
    {
        return self::tipos()[$d->tipo] ?? $d->tipo;
    }

    public static function es_exportacion($d)
    {
        return isset(json_decode($d->cuerpo, true)['exportacion']);
    }

    /** Aparta el envío del correo: true solo para el primero, así no se manda dos veces. */
    public static function tomar_correo($id)
    {
        global $wpdb;
        return 1 === $wpdb->query($wpdb->prepare('UPDATE ' . self::tabla() . " SET correo_enviado = %s WHERE id = %d AND estado = 'issued' AND correo_enviado IS NULL", current_time('mysql', true), $id));
    }

    public static function anotar_correo($id, $enviado)
    {
        self::anotar($id, array('correo_enviado' => $enviado ? current_time('mysql', true) : null));
    }

    /** En cola y ya no hace falta: el pedido se canceló antes de emitir. */
    public static function descartar($d)
    {
        self::pasar($d->id, array('pending'), 'failed', array('error' => __('El pedido se canceló o se reembolsó antes de emitir.', 'felcore-fel')));
    }

    public static function continuado($id)
    {
        self::anotar($id, array('tras_anular' => ''));
    }

    /** XML certificado. No cambia: se guarda para no gastar otra solicitud. */
    public static function xml($d)
    {
        if ($d->xml) {
            return $d->xml;
        }
        if (!$d->autorizacion) {
            throw new Felcore_Error(__('El documento aún no está emitido.', 'felcore-fel'));
        }
        if ('cuenta' === Felcore_Conexion::datos()['tipo']) {
            $xml = Felcore_Conexion::llamar('GET', Felcore_Conexion::RUTA . '/documentos/' . $d->autorizacion . '/xml', null, array('binario' => true, 'espera' => 60));
        } else {
            $r = Felcore_Conexion::llamar('POST', '/fel/descargar-xml', array(
                'nit' => Felcore_Conexion::datos()['nit'], 'nit_receptor' => $d->receptor, 'numero_autorizacion' => $d->autorizacion,
            ), array('espera' => 60));
            $xml = self::texto_xml($r['data']['xml'] ?? '');
        }
        if (!self::tipo_xml($xml)) {
            throw new Felcore_Error(__('FELCORE no devolvió el documento certificado.', 'felcore-fel'));
        }
        self::anotar($d->id, array('xml' => $xml));
        return $xml;
    }

    /** La API entrega el XML como texto, en base64 o como una lista JSON con un elemento. */
    private static function texto_xml($valor)
    {
        $texto = trim((string) $valor);
        if (0 === strpos($texto, '[')) {
            $lista = json_decode($texto, true);
            $texto = trim((string) (is_array($lista) ? ($lista[0] ?? '') : ''));
        }
        return 0 === strpos($texto, '<') || 0 === strpos($texto, "\xEF\xBB\xBF") ? $texto : (string) base64_decode($texto, true);
    }

    private static function tipo_xml($xml)
    {
        return preg_match('/DatosGenerales\b[^>]*\bTipo="(\w+)"/', $xml, $p) ? $p[1] : '';
    }

    /** Tipo certificado (FACT, FPEQ, FCAM o FCAP), leído del XML. */
    public static function consultar_tipo($d)
    {
        self::anotar($d->id, array('tipo_dte' => self::tipo_xml(self::xml($d))));
    }

    /** $luego: qué sigue al confirmarse: «cuadrar» el pedido o «emitir» otra factura. */
    public static function anular($id, $motivo, $luego = '')
    {
        $d = self::uno($id);
        foreach ($d && 'NCRE' !== $d->tipo ? self::del_pedido($d->pedido_id) : array() as $otro) {
            if ('NCRE' === $otro->tipo && !in_array($otro->estado, array('failed', 'annulled'), true)) {
                throw new Felcore_Error(__('Anule primero la nota de crédito de esta factura.', 'felcore-fel'));
            }
        }
        $motivo = trim((string) $motivo);
        if ('' === $motivo) {
            throw new Felcore_Error(__('Escriba el motivo de la anulación.', 'felcore-fel'));
        }
        $paso = self::pasar($id, array('issued'), 'annulling', array(
            'motivo_anulacion' => mb_substr($motivo, 0, 255), 'clave_anulacion' => wp_generate_uuid4(), 'anulacion_enviada' => 0, 'error' => '', 'tras_anular' => $luego,
        ));
        if (!$paso) {
            throw new Felcore_Error(__('El documento no está emitido o ya se está anulando.', 'felcore-fel'));
        }
        self::encolar($id);
    }

    public static function encolar($id)
    {
        as_enqueue_async_action('felcore_procesar', array((int) $id), 'felcore', true);
    }

    public static function procesar($id)
    {
        $d = self::uno($id);
        if (!$d) {
            return;
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(Felcore_Api::ESPERA + 60);
        }
        if ('pending' === $d->estado) {
            self::enviar($d);
        } elseif ('uncertain' === $d->estado) {
            self::verificar($d);
        } elseif ('annulling' === $d->estado) {
            self::enviar_anulacion($d);
        }
    }

    /** Cada 5 minutos: retoma lo que quedó a medias por un reinicio o una espera agotada. */
    public static function revisar()
    {
        global $wpdb;
        $limite = gmdate('Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS);
        foreach ($wpdb->get_col($wpdb->prepare('SELECT id FROM ' . self::tabla() . " WHERE estado = 'processing' AND estado_desde < %s", $limite)) as $id) {
            self::pasar($id, array('processing'), 'uncertain', array('error' => __('La emisión se interrumpió. Se verificará con la SAT.', 'felcore-fel')));
        }
        // Las que esperan la decisión de una persona no se repiten solas: cada consulta gasta una solicitud.
        foreach (array('pending', 'annulling', 'uncertain') as $estado) {
            foreach ($wpdb->get_col($wpdb->prepare('SELECT id FROM ' . self::tabla() . ' WHERE estado = %s AND revision = 0 ORDER BY estado_desde LIMIT 50', $estado)) as $id) {
                self::encolar($id);
            }
        }
        // Anulaciones confirmadas cuyo siguiente paso no llegó a hacerse.
        foreach ($wpdb->get_col('SELECT DISTINCT pedido_id FROM ' . self::tabla() . " WHERE estado = 'annulled' AND tras_anular <> '' LIMIT 50") as $pedido_id) {
            Felcore_Cuadre::encolar($pedido_id);
        }
    }

    /** Contenido del PDF de un documento emitido. */
    public static function pdf($d)
    {
        if (!$d->autorizacion) {
            throw new Felcore_Error(__('El documento aún no está emitido.', 'felcore-fel'));
        }
        if ('cuenta' === Felcore_Conexion::datos()['tipo']) {
            $pdf = Felcore_Conexion::llamar('GET', Felcore_Conexion::RUTA . '/documentos/' . $d->autorizacion . '/pdf', null, array('binario' => true, 'espera' => 60));
        } else {
            $r = Felcore_Conexion::llamar('POST', '/fel/descargar-pdf', array(
                'nit' => Felcore_Conexion::datos()['nit'], 'nit_receptor' => $d->receptor, 'numero_autorizacion' => $d->autorizacion,
            ), array('espera' => 60));
            $pdf = base64_decode((string) ($r['data']['base64'] ?? ''), true);
        }
        if (!$pdf || 0 !== strpos($pdf, '%PDF-')) {
            throw new Felcore_Error(__('FELCORE no devolvió el PDF.', 'felcore-fel'));
        }
        return $pdf;
    }

    public static function tabla()
    {
        global $wpdb;
        return $wpdb->prefix . 'felcore_documentos';
    }

    /** Cambio de estado condicional: devuelve true solo al proceso que lo logra. */
    private static function pasar($id, $desde, $hasta, $valores = array())
    {
        global $wpdb;
        $valores['estado'] = $hasta;
        $valores['revision'] = 0;
        $valores['estado_desde'] = current_time('mysql', true);
        $asignar = implode(', ', array_map(function ($columna) {
            return "`$columna` = %s";
        }, array_keys($valores)));
        $marcas = implode(',', array_fill(0, count($desde), '%s'));
        return 1 === $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::tabla() . " SET $asignar WHERE id = %d AND estado IN ($marcas)",
            array_merge(array_values($valores), array($id), $desde)
        ));
    }

    private static function anotar($id, $valores)
    {
        global $wpdb;
        $wpdb->update(self::tabla(), $valores, array('id' => $id));
    }

    private static function nota($d, $texto)
    {
        $pedido = wc_get_order($d->pedido_id);
        if ($pedido) {
            $pedido->add_order_note($texto);
        }
    }

    private static function enviar($d)
    {
        if (!Felcore_Conexion::lista()) {
            self::pasar($d->id, array('pending'), 'failed', array('error' => __('La facturación FEL no está activa.', 'felcore-fel')));
            return;
        }
        $d->intentos++;
        if (!self::pasar($d->id, array('pending'), 'processing', array('intentos' => $d->intentos, 'error' => ''))) {
            return;
        }
        $cuerpo = json_decode($d->cuerpo, true);
        $nota = 'NCRE' === $d->tipo;
        $factura = $nota ? self::factura($d->pedido_id) : null;
        if ($nota && (!$factura || 'issued' !== $factura->estado || $factura->autorizacion !== $cuerpo['referencia']['numero_autorizacion'])) {
            self::fallida($d, __('La factura de esta nota de crédito ya no está vigente.', 'felcore-fel'));
            return;
        }
        try {
            if ('cuenta' === Felcore_Conexion::datos()['tipo']) {
                self::aplicar($d, Felcore_Conexion::llamar('POST', Felcore_Conexion::RUTA . '/documentos/emitir', array_merge($cuerpo, array(
                    'external_id' => 'pedido:' . $d->pedido_id . ':' . $d->seq, 'tipo_dte' => $d->tipo, 'moneda' => 'GTQ',
                )), array('clave' => $d->clave)));
                return;
            }
            $rutas = array('NCRE' => '/fel/emitir-nota-credito', 'FCAM' => '/fel/emitir-factura-cambiaria', 'FACT' => '/fel/emitir-factura');
            $r = Felcore_Conexion::llamar('POST', $rutas[$d->tipo], array_merge($cuerpo, array('nit' => Felcore_Conexion::datos()['nit'])));
            if (empty($r['data']['numero_autorizacion'])) {
                throw new Felcore_Error(__('FELCORE respondió sin número de autorización.', 'felcore-fel'), 502, true);
            }
            self::emitida($d, $r['data']);
        } catch (Felcore_Error $e) {
            // Límite de velocidad o sin conexión: la solicitud no se ejecutó y la revisión periódica la repite.
            if ((!$e->enviado || 429 === $e->status) && $d->intentos < self::MAX_INTENTOS) {
                self::pasar($d->id, array('processing'), 'pending', array('error' => $e->getMessage()));
            } elseif ($e->incierto || 'operation_pending' === $e->codigo) {
                self::dudosa($d);
            } else {
                self::fallida($d, $e->getMessage());
            }
        }
    }

    /** Respuesta de emitir y de operaciones: solo una autorización confirma la emisión. */
    private static function aplicar($d, $r)
    {
        $operacion = $r['data'] ?? array();
        $estado = $operacion['estado'] ?? '';
        if ('succeeded' === $estado && !empty($operacion['documento']['numero_autorizacion'])) {
            self::emitida($d, $operacion['documento']);
        } elseif ('failed' === $estado) {
            self::fallida($d, $r['error']['message'] ?? __('La SAT rechazó el documento.', 'felcore-fel'));
        } else {
            self::dudosa($d);
        }
    }

    private static function dudosa($d)
    {
        self::pasar($d->id, array('processing'), 'uncertain', array('error' => __('La SAT no respondió a tiempo. Se comprobará si la factura existe.', 'felcore-fel')));
    }

    private static function fallida($d, $mensaje)
    {
        if (self::pasar($d->id, array('processing', 'uncertain'), 'failed', array('error' => $mensaje))) {
            /* translators: 1: Factura o Nota de crédito, 2: motivo */
            self::nota($d, sprintf(__('FEL: %1$s no emitida. %2$s', 'felcore-fel'), self::nombre($d), $mensaje));
            Felcore_Cuadre::programar($d->pedido_id);
        }
    }

    private static function emitida($d, $datos)
    {
        $nota = 'NCRE' === $d->tipo;
        // Por token la emisión ya trae el XML; con cuenta se pide al imprimir.
        $xml = self::texto_xml($datos['xml'] ?? '');
        $tipo = self::tipo_xml($xml);
        $paso = self::pasar($d->id, array('processing', 'uncertain'), 'issued', array(
            'xml' => $tipo ? $xml : '',
            'autorizacion' => strtoupper((string) $datos['numero_autorizacion']),
            'serie' => (string) ($datos['serie'] ?? ''),
            'numero' => (string) ($datos['numero'] ?? $datos['numero_documento'] ?? ''),
            'fecha_emision' => (string) ($datos['fecha_emision'] ?? ''),
            'nombre_receptor' => (string) ($datos['nombre_receptor'] ?? ''),
            'tipo_dte' => (string) ($datos['tipo_dte'] ?? $datos['tipo_documento'] ?? ($tipo ?: ($nota ? 'NCRE' : ''))),
            'error' => '',
        ));
        if ($paso) {
            /* translators: 1: Factura o Nota de crédito, 2: número de autorización */
            self::nota($d, sprintf(__('%1$s FEL emitida. Autorización %2$s.', 'felcore-fel'), self::nombre($d), strtoupper((string) $datos['numero_autorizacion']))
                . ($d->sandbox ? ' ' . __('Es una prueba: no llegó a la SAT.', 'felcore-fel') : ''));
            // El pedido pudo cancelarse o reembolsarse mientras se emitía.
            Felcore_Cuadre::programar($d->pedido_id);
            if (!$nota) {
                Felcore_Correo::encolar($d->id);
            }
        }
    }

    private static function verificar($d)
    {
        try {
            if ('cuenta' === Felcore_Conexion::datos()['tipo']) {
                self::aplicar($d, Felcore_Conexion::llamar('GET', Felcore_Conexion::RUTA . '/operaciones/' . $d->clave));
            } else {
                self::verificar_sat($d);
            }
        } catch (Felcore_Error $e) {
            if ('cuenta' === Felcore_Conexion::datos()['tipo'] && 422 === $e->status) {
                self::fallida($d, $e->getMessage());
            } elseif ('cuenta' === Felcore_Conexion::datos()['tipo'] && 404 === $e->status && 'not_found' === $e->codigo) {
                // FELCORE nunca recibió la solicitud: se envía de nuevo con la misma clave.
                self::reenviar($d, __('FELCORE no recibió la solicitud.', 'felcore-fel'));
            } else {
                /* translators: %s: motivo */
                self::anotar($d->id, array('error' => sprintf(__('No se pudo verificar: %s', 'felcore-fel'), $e->getMessage())));
            }
        }
    }

    private static function reenviar($d, $mensaje)
    {
        if ($d->intentos >= self::MAX_INTENTOS) {
            self::fallida($d, $mensaje);
        } elseif (self::pasar($d->id, array('uncertain'), 'pending', array('error' => $mensaje))) {
            self::encolar($d->id);
        }
    }

    /** Conexión por token: FELCORE no guarda la operación, así que se busca el documento en la SAT. */
    private static function verificar_sat($d)
    {
        // La SAT puede tardar en mostrar un documento recién certificado.
        if (strtotime($d->estado_desde . ' UTC') > time() - 15 * MINUTE_IN_SECONDS) {
            return;
        }
        $guatemala = new DateTimeZone('America/Guatemala');
        // La consulta no admite un ID extranjero: se buscan todas las del periodo.
        $receptor = 'CF' === $d->receptor || Felcore_Api::identificacion($d->receptor) ? array('nit_receptor' => $d->receptor) : array();
        $r = Felcore_Conexion::llamar('POST', '/fel/consultar-documentos', $receptor + array(
            'nit' => Felcore_Conexion::datos()['nit'], 'tipo_operacion' => 'EMITIDOS',
            'fecha_inicio' => (new DateTime($d->creado, new DateTimeZone('UTC')))->setTimezone($guatemala)->format('d-m-Y'),
            'fecha_fin' => (new DateTime('now', $guatemala))->format('d-m-Y'),
            'estado_dte' => 'VIGENTE', 'exigir_completo' => true,
        ));
        if (true !== ($r['completo'] ?? null)) {
            self::anotar($d->id, array('error' => __('La SAT no confirmó la lista completa de facturas. Se consultará de nuevo.', 'felcore-fel')));
            return;
        }
        $parecidas = array();
        foreach ($r['data'] ?? array() as $x) {
            $autorizacion = strtoupper((string) ($x['numero_autorizacion'] ?? ''));
            if (abs(Felcore_Pedido::centavos($x['monto'] ?? 0) - (int) $d->total) <= 1 && !self::enlazada($autorizacion)) {
                $parecidas[] = $autorizacion;
            }
        }
        if ($parecidas) {
            // Mismo receptor y monto puede ser otra venta: lo decide una persona.
            /* translators: %s: números de autorización */
            self::anotar($d->id, array('revision' => 1, 'error' => sprintf(__('Hay facturas parecidas en la SAT (%s). Revise cuál corresponde a este pedido.', 'felcore-fel'), implode(', ', array_slice($parecidas, 0, 5)))));
            return;
        }
        self::reenviar($d, __('La factura no existe en la SAT.', 'felcore-fel'));
    }

    private static function enlazada($autorizacion)
    {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare('SELECT 1 FROM ' . self::tabla() . ' WHERE autorizacion = %s LIMIT 1', $autorizacion));
    }

    private static function enviar_anulacion($d)
    {
        $cuenta = 'cuenta' === Felcore_Conexion::datos()['tipo'];
        // Por token no hay clave idempotente: solo un proceso la envía, una vez.
        if (!$cuenta && !self::tomar_anulacion($d->id)) {
            if (strtotime($d->estado_desde . ' UTC') < time() - 10 * MINUTE_IN_SECONDS) {
                self::anulacion_fallida($d, __('La SAT no confirmó la anulación. Revise el documento en Agencia Virtual antes de intentar de nuevo.', 'felcore-fel'));
            }
            return;
        }
        try {
            if ($cuenta) {
                // Con la misma clave FELCORE no anula dos veces: solo consulta el resultado.
                $r = Felcore_Conexion::llamar('POST', Felcore_Conexion::RUTA . '/documentos/' . $d->autorizacion . '/anular', array(
                    'observacion' => $d->motivo_anulacion,
                ), array('clave' => $d->clave_anulacion));
                if ('succeeded' !== ($r['data']['estado'] ?? '')) {
                    self::anotar($d->id, array('error' => __('La SAT aún no confirma la anulación.', 'felcore-fel')));
                    return;
                }
            } else {
                Felcore_Conexion::llamar('POST', '/fel/anular-documento', array(
                    'nit' => Felcore_Conexion::datos()['nit'], 'nit_receptor' => $d->receptor,
                    'numero_autorizacion' => $d->autorizacion, 'observacion' => $d->motivo_anulacion,
                ));
            }
        } catch (Felcore_Error $e) {
            if (!$e->enviado || 429 === $e->status || 'operation_pending' === $e->codigo) {
                self::anotar($d->id, array('anulacion_enviada' => 0, 'error' => $e->getMessage()));
            } elseif ($e->incierto) {
                self::anotar($d->id, array('error' => __('La SAT aún no confirma la anulación.', 'felcore-fel')));
            } else {
                /* translators: %s: motivo */
                self::anulacion_fallida($d, sprintf(__('No se pudo anular: %s', 'felcore-fel'), $e->getMessage()));
            }
            return;
        }
        if (self::pasar($d->id, array('annulling'), 'annulled', array('error' => ''))) {
            /* translators: 1: Factura o Nota de crédito, 2: número de autorización */
            self::nota($d, sprintf(__('%1$s FEL %2$s anulada.', 'felcore-fel'), self::nombre($d), $d->autorizacion));
            if ($d->tras_anular) {
                Felcore_Cuadre::encolar($d->pedido_id);
            }
        }
    }

    private static function tomar_anulacion($id)
    {
        global $wpdb;
        return 1 === $wpdb->query($wpdb->prepare('UPDATE ' . self::tabla() . " SET anulacion_enviada = 1 WHERE id = %d AND estado = 'annulling' AND anulacion_enviada = 0", $id));
    }

    private static function anulacion_fallida($d, $mensaje)
    {
        if (self::pasar($d->id, array('annulling'), 'issued', array('error' => $mensaje))) {
            self::nota($d, 'FEL: ' . $mensaje);
        }
    }
}
