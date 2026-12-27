<?php
/** Descarga de las facturas en «Mi cuenta» y en el detalle del pedido, solo para el dueño del pedido. */

defined('ABSPATH') || exit;

class Felcore_Cuenta
{
    public static function iniciar()
    {
        add_filter('woocommerce_my_account_my_orders_actions', function ($acciones, $pedido) {
            $d = Felcore_Documentos::vigente($pedido->get_id());
            if ($d) {
                $acciones['felcore_factura'] = array(
                    'url' => Felcore_Cuenta::url($d),
                    'name' => __('Factura', 'felcore-fel'),
                    /* translators: %s: número de pedido */
                    'aria-label' => sprintf(__('Descargar la factura del pedido %s', 'felcore-fel'), $pedido->get_order_number()),
                );
            }
            return $acciones;
        }, 10, 2);
        add_action('woocommerce_order_details_after_order_table', array(__CLASS__, 'mostrar'));
        add_action('admin_post_felcore_mi_factura', array(__CLASS__, 'descargar'));
        add_action('admin_post_nopriv_felcore_mi_factura', function () {
            wp_safe_redirect(wc_get_page_permalink('myaccount'));
            exit;
        });
    }

    /** $formato: xml, o vacío para el PDF. */
    public static function url($d, $formato = '')
    {
        return add_query_arg(array_filter(array('action' => 'felcore_mi_factura', 'documento' => (int) $d->id, 'formato' => $formato)), admin_url('admin-post.php'));
    }

    public static function mostrar($pedido)
    {
        if (!self::es_dueno($pedido)) {
            return;
        }
        $vigentes = array_filter(Felcore_Documentos::del_pedido($pedido->get_id()), function ($d) {
            return 'issued' === $d->estado;
        });
        if (!$vigentes) {
            return;
        }
        echo '<section class="felcore-facturas"><h2>' . esc_html__('Factura electrónica', 'felcore-fel') . '</h2><ul>';
        foreach (array_reverse($vigentes) as $d) {
            $tipo = Felcore_Documentos::nombre($d);
            printf('<li><a href="%s">%s</a>', esc_url(self::url($d)), esc_html(sprintf(
                /* translators: 1: tipo de documento, 2: serie, 3: número */
                __('%1$s %2$s-%3$s (PDF)', 'felcore-fel'),
                $tipo,
                $d->serie,
                $d->numero
            )));
            printf(
                ' · <a href="%s" aria-label="%s">%s</a></li>',
                esc_url(self::url($d, 'xml')),
                /* translators: 1: tipo de documento, 2: serie, 3: número */
                esc_attr(sprintf(__('Descargar XML de %1$s %2$s-%3$s', 'felcore-fel'), $tipo, $d->serie, $d->numero)),
                esc_html__('XML', 'felcore-fel')
            );
        }
        echo '</ul></section>';
    }

    public static function es_dueno($pedido)
    {
        return $pedido instanceof WC_Order && get_current_user_id() && (int) $pedido->get_customer_id() === get_current_user_id();
    }

    public static function descargar()
    {
        // Sin nonce: solo lee, y lo que protege la factura es que el pedido sea suyo.
        $d = Felcore_Documentos::uno(isset($_GET['documento']) ? (int) $_GET['documento'] : 0);
        if (!$d || 'issued' !== $d->estado || !self::es_dueno(wc_get_order($d->pedido_id))) {
            wp_die(esc_html__('Factura no encontrada.', 'felcore-fel'), '', array('response' => 404, 'back_link' => true));
        }
        $nombre = 'factura-' . $d->serie . '-' . $d->numero;
        try {
            if (isset($_GET['formato']) && 'xml' === $_GET['formato']) {
                Felcore_Panel::entregar(Felcore_Documentos::xml($d), $nombre . '.xml', 'application/xml');
            }
            require_once __DIR__ . '/impresion.php';
            $pdf = Felcore_Impresion::pdf($d, 'carta');
        } catch (Felcore_Error $e) {
            wp_die(esc_html__('La factura no está disponible en este momento. Intente más tarde.', 'felcore-fel'), '', array('response' => 503, 'back_link' => true));
        }
        Felcore_Panel::entregar($pdf, $nombre . '.pdf', 'application/pdf');
    }
}
