<?php
/** NIT o CUI del comprador en el checkout de bloques y en el clásico. Ambos lo guardan en el mismo dato del pedido. */

defined('ABSPATH') || exit;

class Felcore_Comprador
{
    const CAMPO = 'felcore-fel/nit';

    const CAMPO_EXTRANJERO = 'felcore-fel/id-extranjero';

    /** Dato de la sesión de compra: números que este comprador ya consultó. */
    const CONSULTADOS = 'felcore_consultados';

    /** Consultas de nombre desde el checkout: cada una gasta una solicitud del plan y cualquiera puede hacerlas. */
    const LIMITES = array('minuto' => array(30, MINUTE_IN_SECONDS), 'dia' => array(300, DAY_IN_SECONDS), 'visitante' => array(20, 10 * MINUTE_IN_SECONDS));

    public static function iniciar()
    {
        if (!Felcore_Conexion::lista() || 'GTQ' !== get_woocommerce_currency()) {
            return;
        }
        woocommerce_register_additional_checkout_field(array(
            'id' => self::CAMPO,
            'label' => __('NIT o CUI para la factura', 'felcore-fel'),
            'optionalLabel' => __('NIT o CUI (vacío = consumidor final)', 'felcore-fel'),
            'location' => 'contact',
            'type' => 'text',
            'required' => false,
            'attributes' => array('maxLength' => 20),
            'sanitize_callback' => array(__CLASS__, 'limpiar'),
            'validate_callback' => function ($valor) {
                $error = Felcore_Comprador::revisar($valor);
                return $error ? new WP_Error('felcore_nit', $error) : null;
            },
        ));
        $exportacion = Felcore_Conexion::exportacion_activa();
        if ($exportacion) {
            woocommerce_register_additional_checkout_field(array(
                'id' => self::CAMPO_EXTRANJERO,
                'label' => __('Pasaporte o ID extranjero (envíos fuera de Guatemala)', 'felcore-fel'),
                'optionalLabel' => __('Pasaporte o ID extranjero (envíos fuera de Guatemala)', 'felcore-fel'),
                'location' => 'contact',
                'type' => 'text',
                'required' => false,
                'attributes' => array('maxLength' => 18),
                'sanitize_callback' => array(__CLASS__, 'limpiar_extranjero'),
                'validate_callback' => function ($valor) {
                    $error = Felcore_Comprador::revisar_extranjero($valor);
                    return $error ? new WP_Error('felcore_id_extranjero', $error) : null;
                },
            ));
        }
        add_action('woocommerce_set_additional_field_value', function ($campo, $valor, $grupo, $objeto) {
            $datos = array(Felcore_Comprador::CAMPO => Felcore_Pedido::NIT, Felcore_Comprador::CAMPO_EXTRANJERO => Felcore_Pedido::EXTRANJERO);
            if (isset($datos[$campo]) && $objeto instanceof WC_Order) {
                $objeto->update_meta_data($datos[$campo], $valor);
            }
        }, 10, 4);
        add_action('woocommerce_store_api_checkout_update_order_from_request', function ($pedido) {
            $error = Felcore_Comprador::revisar_total($pedido->get_meta(Felcore_Pedido::NIT), $pedido->get_total(), Felcore_Pedido::exporta($pedido) ? $pedido->get_meta(Felcore_Pedido::EXTRANJERO) : null);
            if ($error) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('felcore_nit', esc_html($error), 400);
            }
            Felcore_Comprador::marcar($pedido);
        });

        add_filter('woocommerce_checkout_fields', function ($campos) use ($exportacion) {
            if ($exportacion) {
                $campos['billing']['billing_id_extranjero'] = array(
                    'type' => 'text', 'label' => __('Pasaporte o ID extranjero (envíos fuera de Guatemala)', 'felcore-fel'),
                    'required' => false, 'class' => array('form-row-wide'), 'priority' => 26, 'maxlength' => 18,
                );
            }
            $campos['billing']['billing_nit'] = array(
                'type' => 'text', 'label' => __('NIT o CUI para la factura', 'felcore-fel'),
                'placeholder' => __('Vacío = consumidor final (CF)', 'felcore-fel'),
                'required' => false, 'class' => array('form-row-wide'), 'priority' => 25, 'maxlength' => 20,
            );
            return $campos;
        });
        add_action('woocommerce_after_checkout_validation', function ($datos, $errores) {
            $nit = $datos['billing_nit'] ?? '';
            $id = $datos['billing_id_extranjero'] ?? '';
            // El clásico deja vacío el país de envío cuando es el mismo de facturación.
            $pais = strtoupper((string) (($datos['shipping_country'] ?? '') ?: ($datos['billing_country'] ?? '')));
            $exporta = Felcore_Conexion::exportacion_activa() && !in_array($pais, array('', 'GT'), true);
            $error = Felcore_Comprador::revisar($nit) ?: (Felcore_Comprador::revisar_extranjero($id)
                ?: Felcore_Comprador::revisar_total($nit, WC()->cart->get_total('edit'), $exporta ? $id : null));
            if ($error) {
                $errores->add('billing_nit_validation', $error, array('id' => 'billing_nit'));
            }
        }, 10, 2);
        add_action('woocommerce_checkout_create_order', function ($pedido, $datos) {
            $pedido->update_meta_data(Felcore_Pedido::NIT, Felcore_Comprador::limpiar($datos['billing_nit'] ?? ''));
            Felcore_Comprador::marcar($pedido);
            if (!empty($datos['billing_id_extranjero'])) {
                $pedido->update_meta_data(Felcore_Pedido::EXTRANJERO, Felcore_Comprador::limpiar_extranjero($datos['billing_id_extranjero']));
            }
        }, 10, 2);

        if (!Felcore_Conexion::ajustes()['nombre']) {
            return;
        }
        add_action('rest_api_init', function () {
            register_rest_route('felcore/v1', '/checkout/nombre', array(
                'methods' => 'POST',
                'callback' => array('Felcore_Comprador', 'nombre'),
                // Lo usa el checkout, también sin iniciar sesión: lo protegen el carrito y los límites.
                'permission_callback' => '__return_true',
                'args' => array('nit' => array('type' => 'string', 'required' => true, 'maxLength' => 30)),
            ));
        });
        add_action('wp_enqueue_scripts', function () {
            if (is_checkout() && !is_order_received_page()) {
                wp_enqueue_script('felcore-checkout', plugins_url('assets/checkout.js', __DIR__), array(), FELCORE_FEL_VERSION, true);
                wp_add_inline_script('felcore-checkout', 'window.felcoreCheckout = ' . wp_json_encode(array(
                    'url' => rest_url('felcore/v1/checkout/nombre'),
                    // Con sesión iniciada, WordPress la descarta si falta este nonce.
                    'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
                    // Al recargar, los números ya consultados no deben mostrar el aviso de «sin FEL».
                    'consultados' => array_map(function ($nit) {
                        return array((string) $nit, Felcore_Conexion::nombre_guardado($nit));
                    }, array_values(WC()->session ? (array) WC()->session->get(self::CONSULTADOS, array()) : array())),
                    'consultar' => __('Consultar', 'felcore-fel'),
                    'error' => __('No se pudo consultar. Puede continuar con la compra.', 'felcore-fel'),
                    'reintentar' => __('No se pudo consultar. Intente de nuevo.', 'felcore-fel'),
                    'sin_consultar' => __('Pulse «Consultar» para confirmar su nombre. Si no lo hace, el pedido queda sin factura FEL y deberá solicitarla a la tienda.', 'felcore-fel'),
                    'consultando' => __('Consultando el nombre en la SAT…', 'felcore-fel'),
                )) . ';', 'before');
            }
        });
    }

    /** Nombre registrado en la SAT, para que el comprador confirme su NIT. Si la consulta falla, igual puede comprar. */
    public static function nombre($r)
    {
        $responder = function ($status, $datos) {
            $respuesta = new WP_REST_Response($datos, $status);
            $respuesta->header('Cache-Control', 'no-store');
            return $respuesta;
        };
        $nit = self::limpiar($r['nit']);
        $error = '' === $nit ? '' : self::revisar($nit);
        if ('' === $nit || $error) {
            return $responder(422, array('mensaje' => $error));
        }
        if (null === WC()->cart) {
            wc_load_cart();
        }
        if (WC()->cart->is_empty()) {
            return $responder(403, array('mensaje' => ''));
        }
        // Se anota antes de consultar: un fallo de FELCORE o de la SAT no debe dejar el pedido sin FEL.
        $consultados = array_diff((array) WC()->session->get(self::CONSULTADOS, array()), array($nit));
        WC()->session->set(self::CONSULTADOS, array_slice(array_merge($consultados, array($nit)), -20));
        if (!Felcore_Conexion::consultado($nit) && !self::permitir_consulta()) {
            return $responder(429, array('mensaje' => ''));
        }
        try {
            return $responder(200, array('nombre' => Felcore_Conexion::nombre($nit)));
        } catch (Felcore_Error $e) {
            // Los demás errores (saldo, conexión) son asunto del comercio, no del comprador.
            return $responder(404 === $e->status ? 404 : 503, array('mensaje' => 404 === $e->status ? $e->getMessage() : ''));
        }
    }

    // ponytail: contadores en transients, sin candado; dos consultas a la vez pueden pasar el límite por una.
    private static function permitir_consulta()
    {
        $claves = array();
        foreach (self::LIMITES as $nombre => $limite) {
            $de = 'visitante' === $nombre ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')) : '';
            $clave = 'felcore_limite_' . md5($nombre . $de . (int) floor(time() / $limite[1]));
            $usadas = (int) get_transient($clave);
            if ($usadas >= $limite[0]) {
                return false;
            }
            $claves[$clave] = array($usadas + 1, $limite[1]);
        }
        foreach ($claves as $clave => $valor) {
            set_transient($clave, $valor[0], $valor[1]);
        }
        return true;
    }

    public static function limpiar_extranjero($valor)
    {
        return strtoupper(preg_replace('/\s/', '', sanitize_text_field((string) $valor)));
    }

    public static function revisar_extranjero($valor)
    {
        $id = self::limpiar_extranjero($valor);
        return '' === $id || preg_match('/^[A-Z0-9-]{3,18}$/D', $id) ? '' : __('El pasaporte o ID extranjero solo admite letras, números y guiones (de 3 a 18).', 'felcore-fel');
    }

    public static function limpiar($valor)
    {
        $nit = Felcore_Api::normalizar(sanitize_text_field((string) $valor));
        return 'CF' === $nit ? '' : $nit;
    }

    public static function revisar($valor)
    {
        $nit = self::limpiar($valor);
        return '' === $nit || Felcore_Api::numero_valido($nit) ? '' : __('El NIT o CUI no es válido. Revíselo o déjelo vacío para facturar a consumidor final.', 'felcore-fel');
    }

    /** Con el botón «Consultar» activo, un pedido cuyo comprador no consultó su número queda sin FEL: lo emite el comercio. */
    public static function marcar($pedido)
    {
        $nit = self::limpiar($pedido->get_meta(Felcore_Pedido::NIT));
        if ('' !== $nit && Felcore_Conexion::ajustes()['nombre'] && !in_array($nit, (array) WC()->session->get(self::CONSULTADOS, array()), true)) {
            $pedido->update_meta_data(Felcore_Pedido::SIN_FEL, '1');
        } else {
            $pedido->delete_meta_data(Felcore_Pedido::SIN_FEL);
        }
    }

    /** $extranjero: ID escrito en un pedido de exportación; null si la venta es local. */
    public static function revisar_total($valor, $total, $extranjero = null)
    {
        if ('' !== self::limpiar($valor) || (string) $extranjero || Felcore_Pedido::centavos($total) < Felcore_Api::LIMITE_CF) {
            return '';
        }
        return null === $extranjero
            ? __('Desde Q2,500.00 la SAT exige el NIT o CUI del comprador. Ingréselo para continuar.', 'felcore-fel')
            : __('Desde Q2,500.00 la SAT exige identificar al comprador. Ingrese su pasaporte o ID extranjero, o su NIT.', 'felcore-fel');
    }
}
