<?php
/**
 * Documentos FEL y su cola. Reglas que evitan duplicados:
 * - Clave única por pedido + seq; el siguiente seq solo existe si el anterior quedó anulado.
 * - Cada cambio de estado es condicional: solo un proceso puede ganar.
 * - Un resultado incierto nunca se reenvía sin comprobar antes que la SAT no emitió.
 */

defined('ABSPATH') || exit;

class Felcore_Documentos
{
    const MAX_INTENTOS = 3;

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
        global $wpdb;
        if (!Felcore_Conexion::lista()) {
            throw new Felcore_Error(__('La facturación FEL no está activa.', 'felcore-fel'));
        }
        $documentos = self::del_pedido($pedido->get_id());
        $ultimo = $documentos ? $documentos[0] : null;
        if ($ultimo && !in_array($ultimo->estado, array('failed', 'annulled'), true)) {
            throw new Felcore_Error(__('El pedido ya tiene una factura vigente o en proceso.', 'felcore-fel'));
        }

        $error = '';
        $cuerpo = array();
        try {
            $cuerpo = Felcore_Pedido::cuerpo($pedido);
        } catch (Felcore_Error $e) {
            $error = $e->getMessage();
        }
        $valores = array(
            'receptor' => (string) ($cuerpo['nit_receptor'] ?? $cuerpo['cui_receptor'] ?? ''),
            'total' => Felcore_Pedido::centavos($pedido->get_total()),
            'cuerpo' => (string) wp_json_encode($cuerpo),
            'error' => $error,
            'intentos' => 0,
            // Tras un rechazo definitivo FELCORE exige otra clave; un resultado incierto conserva la suya.
            'clave' => wp_generate_uuid4(),
            'sandbox' => (int) Felcore_Conexion::datos()['sandbox'],
        );
        $estado = $error ? 'failed' : 'pending';

        if ($ultimo && 'failed' === $ultimo->estado) {
            $id = (int) $ultimo->id;
            $gano = self::pasar($id, array('failed'), $estado, $valores);
        } else {
            $ahora = current_time('mysql', true);
            $columnas = array_merge($valores, array(
                'pedido_id' => $pedido->get_id(), 'seq' => $ultimo ? $ultimo->seq + 1 : 0,
                'estado' => $estado, 'estado_desde' => $ahora, 'creado' => $ahora,
            ));
            // INSERT IGNORE: si dos procesos llegan a la vez, la clave única deja pasar solo uno.
            $gano = 1 === $wpdb->query($wpdb->prepare(
                'INSERT IGNORE INTO ' . self::tabla() . ' (`' . implode('`,`', array_keys($columnas)) . '`) VALUES ('
                . implode(',', array_fill(0, count($columnas), '%s')) . ')',
                array_values($columnas)
            ));
            $id = (int) $wpdb->insert_id;
        }
        if (!$gano) {
            throw new Felcore_Error(__('El pedido ya tiene una factura vigente o en proceso.', 'felcore-fel'));
        }
        if ($error) {
            /* translators: %s: motivo */
            $pedido->add_order_note(sprintf(__('FEL: no se puede facturar. %s', 'felcore-fel'), $error));
            return;
        }
        self::encolar($id);
    }

    public static function anular($id, $motivo)
    {
        $motivo = trim((string) $motivo);
        if ('' === $motivo) {
            throw new Felcore_Error(__('Escriba el motivo de la anulación.', 'felcore-fel'));
        }
        $paso = self::pasar($id, array('issued'), 'annulling', array(
            'motivo_anulacion' => mb_substr($motivo, 0, 255), 'clave_anulacion' => wp_generate_uuid4(), 'anulacion_enviada' => 0, 'error' => '',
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
        // Por separado: las dudosas que esperan a una persona no deben frenar a las nuevas.
        foreach (array('pending', 'annulling', 'uncertain') as $estado) {
            foreach ($wpdb->get_col($wpdb->prepare('SELECT id FROM ' . self::tabla() . ' WHERE estado = %s ORDER BY estado_desde LIMIT 50', $estado)) as $id) {
                self::encolar($id);
            }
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

    private static function tabla()
    {
        global $wpdb;
        return $wpdb->prefix . 'felcore_documentos';
    }

    /** Cambio de estado condicional: devuelve true solo al proceso que lo logra. */
    private static function pasar($id, $desde, $hasta, $valores = array())
    {
        global $wpdb;
        $valores['estado'] = $hasta;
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
        try {
            if ('cuenta' === Felcore_Conexion::datos()['tipo']) {
                self::aplicar($d, Felcore_Conexion::llamar('POST', Felcore_Conexion::RUTA . '/documentos/emitir', array_merge($cuerpo, array(
                    'external_id' => 'pedido:' . $d->pedido_id . ':' . $d->seq, 'tipo_dte' => $d->tipo, 'moneda' => 'GTQ',
                )), array('clave' => $d->clave)));
                return;
            }
            $r = Felcore_Conexion::llamar('POST', '/fel/emitir-factura', array_merge($cuerpo, array('nit' => Felcore_Conexion::datos()['nit'])));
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
            /* translators: %s: motivo */
            self::nota($d, sprintf(__('FEL: la factura no se emitió. %s', 'felcore-fel'), $mensaje));
        }
    }

    private static function emitida($d, $datos)
    {
        $paso = self::pasar($d->id, array('processing', 'uncertain'), 'issued', array(
            'autorizacion' => strtoupper((string) $datos['numero_autorizacion']),
            'serie' => (string) ($datos['serie'] ?? ''),
            'numero' => (string) ($datos['numero'] ?? $datos['numero_documento'] ?? ''),
            'fecha_emision' => (string) ($datos['fecha_emision'] ?? ''),
            'nombre_receptor' => (string) ($datos['nombre_receptor'] ?? ''),
            'tipo_dte' => (string) ($datos['tipo_dte'] ?? $datos['tipo_documento'] ?? $d->tipo),
            'error' => '',
        ));
        if ($paso) {
            /* translators: %s: número de autorización */
            self::nota($d, sprintf(__('Factura FEL emitida. Autorización %s.', 'felcore-fel'), strtoupper((string) $datos['numero_autorizacion']))
                . ($d->sandbox ? ' ' . __('Es una prueba: no llegó a la SAT.', 'felcore-fel') : ''));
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
        $r = Felcore_Conexion::llamar('POST', '/fel/consultar-documentos', array(
            'nit' => Felcore_Conexion::datos()['nit'], 'nit_receptor' => $d->receptor, 'tipo_operacion' => 'EMITIDOS',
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
            self::anotar($d->id, array('error' => sprintf(__('Hay facturas parecidas en la SAT (%s). Revise cuál corresponde a este pedido.', 'felcore-fel'), implode(', ', array_slice($parecidas, 0, 5)))));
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
            /* translators: %s: número de autorización */
            self::nota($d, sprintf(__('Factura FEL %s anulada.', 'felcore-fel'), $d->autorizacion));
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
