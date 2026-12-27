<?php
/** NIT o CUI del comprador en el checkout de bloques y en el clásico. Ambos lo guardan en el mismo dato del pedido. */

defined('ABSPATH') || exit;

class Felcore_Comprador
{
    const CAMPO = 'felcore-fel/nit';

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
        add_action('woocommerce_set_additional_field_value', function ($campo, $valor, $grupo, $objeto) {
            if (Felcore_Comprador::CAMPO === $campo && $objeto instanceof WC_Order) {
                $objeto->update_meta_data(Felcore_Pedido::NIT, $valor);
            }
        }, 10, 4);
        add_action('woocommerce_store_api_checkout_update_order_from_request', function ($pedido) {
            $error = Felcore_Comprador::revisar_total($pedido->get_meta(Felcore_Pedido::NIT), $pedido->get_total());
            if ($error) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('felcore_nit', esc_html($error), 400);
            }
        });

        add_filter('woocommerce_checkout_fields', function ($campos) {
            $campos['billing']['billing_nit'] = array(
                'type' => 'text', 'label' => __('NIT o CUI para la factura', 'felcore-fel'),
                'placeholder' => __('Vacío = consumidor final (CF)', 'felcore-fel'),
                'required' => false, 'class' => array('form-row-wide'), 'priority' => 25, 'maxlength' => 20,
            );
            return $campos;
        });
        add_action('woocommerce_after_checkout_validation', function ($datos, $errores) {
            $nit = $datos['billing_nit'] ?? '';
            $error = Felcore_Comprador::revisar($nit) ?: Felcore_Comprador::revisar_total($nit, WC()->cart->get_total('edit'));
            if ($error) {
                $errores->add('billing_nit_validation', $error, array('id' => 'billing_nit'));
            }
        }, 10, 2);
        add_action('woocommerce_checkout_create_order', function ($pedido, $datos) {
            $pedido->update_meta_data(Felcore_Pedido::NIT, Felcore_Comprador::limpiar($datos['billing_nit'] ?? ''));
        }, 10, 2);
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

    public static function revisar_total($valor, $total)
    {
        return '' === self::limpiar($valor) && Felcore_Pedido::centavos($total) >= Felcore_Api::LIMITE_CF
            ? __('Desde Q2,500.00 la SAT exige el NIT o CUI del comprador. Ingréselo para continuar.', 'felcore-fel') : '';
    }
}
