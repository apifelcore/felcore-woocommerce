<?php
/**
 * Plugin Name: FELCORE FEL Guatemala for WooCommerce
 * Plugin URI: https://apifelcore.com/plugin/woocommerce
 * Description: Emite la factura electrónica FEL de la SAT de Guatemala por cada pedido de WooCommerce.
 * Version: 0.4.0
 * Requires at least: 6.6
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 9.1
 * WC tested up to: 11.4
 * Author: FELCORE SOLUTIONS
 * Author URI: https://apifelcore.com
 * License: GPL-2.0-or-later
 * Text Domain: felcore-fel
 */

defined('ABSPATH') || exit;

define('FELCORE_FEL_VERSION', '0.4.0');
defined('FELCORE_FEL_URL') || define('FELCORE_FEL_URL', 'https://apifelcore.com/api');

foreach (array('api', 'conexion', 'registro', 'documentos', 'pedido', 'cuadre', 'comprador', 'correo', 'cuenta', 'reportes', 'facturas', 'ajustes', 'panel', 'pos') as $felcore_archivo) {
    require_once __DIR__ . '/includes/' . $felcore_archivo . '.php';
}
unset($felcore_archivo);

register_activation_hook(__FILE__, array('Felcore_Documentos', 'instalar'));
register_deactivation_hook(__FILE__, function () {
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('felcore_revisar');
    }
});

add_action('before_woocommerce_init', function () {
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__);
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__);
});

add_action('woocommerce_init', function () {
    Felcore_Documentos::iniciar();
    Felcore_Pedido::iniciar();
    Felcore_Cuadre::iniciar();
    Felcore_Comprador::iniciar();
    Felcore_Correo::iniciar();
    Felcore_Cuenta::iniciar();
    Felcore_Pos::iniciar();
    if (is_admin()) {
        Felcore_Facturas::iniciar();
        Felcore_Ajustes::iniciar();
        Felcore_Panel::iniciar();
    }
});
