<?php
/** Convierte un pedido de WooCommerce en el cuerpo de la factura y decide cuándo emitirla. */

defined('ABSPATH') || exit;

class Felcore_Pedido
{
    const NIT = '_felcore_nit';

    public static function iniciar()
    {
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'cambio_estado'), 20, 4);
        add_action('woocommerce_checkout_order_processed', array(__CLASS__, 'creado'), 20);
        add_action('woocommerce_store_api_checkout_order_processed', array(__CLASS__, 'creado'), 20);
    }

    public static function creado($pedido)
    {
        $pedido = wc_get_order($pedido);
        if ($pedido && 'crear' === Felcore_Conexion::ajustes()['momento']) {
            self::automatica($pedido);
        }
    }

    public static function cambio_estado($id, $antes, $ahora, $pedido)
    {
        $momento = Felcore_Conexion::ajustes()['momento'];
        // El pago contra entrega pasa a «Procesando» sin haberse pagado: se considera pagado al completarse.
        $pagado = 'completed' === $ahora || ('processing' === $ahora && 'cod' !== $pedido->get_payment_method());
        if (('pago' === $momento && $pagado) || ('completar' === $momento && 'completed' === $ahora)) {
            self::automatica($pedido);
        }
    }

    /** Solo la primera factura es automática: tras un error o una anulación decide el comercio. */
    private static function automatica(WC_Order $pedido)
    {
        if (!Felcore_Conexion::lista() || Felcore_Documentos::del_pedido($pedido->get_id()) || self::centavos($pedido->get_total()) <= 0) {
            return;
        }
        try {
            Felcore_Documentos::emitir($pedido);
        } catch (Felcore_Error $e) {
            // Otro proceso registró la factura primero.
            return;
        }
    }

    public static function centavos($monto)
    {
        return (int) round((float) $monto * 100);
    }

    public static function cuerpo(WC_Order $pedido)
    {
        if ('GTQ' !== $pedido->get_currency()) {
            /* translators: %s: código de moneda */
            throw new Felcore_Error(sprintf(__('El pedido está en %s; FEL solo se emite en quetzales (GTQ).', 'felcore-fel'), $pedido->get_currency()));
        }
        if ($pedido->has_status(array('cancelled', 'refunded', 'failed', 'trash', 'checkout-draft'))) {
            throw new Felcore_Error(__('El pedido está cancelado, reembolsado o sin terminar.', 'felcore-fel'));
        }
        if ((float) $pedido->get_total_refunded() > 0) {
            throw new Felcore_Error(__('El pedido tiene reembolsos. Aún no se pueden facturar pedidos con reembolso parcial.', 'felcore-fel'));
        }
        $total = self::centavos($pedido->get_total());
        $receptor = Felcore_Api::receptor($pedido->get_meta(self::NIT), $total);

        $items = array();
        $suma = 0;
        // Los montos de la línea se toman con impuestos: FEL usa precio con IVA incluido.
        $agregar = function ($descripcion, $cantidad, $bruto, $neto, $tipo) use (&$items, &$suma) {
            if ($neto < 0 || $cantidad <= 0) {
                /* translators: %s: nombre de la línea */
                throw new Felcore_Error(sprintf(__('La línea "%s" tiene un monto o una cantidad negativa. Aplique el descuento con un cupón.', 'felcore-fel'), $descripcion));
            }
            $bruto = max($bruto, $neto);
            if (0 === $bruto) {
                return;
            }
            $suma += $neto;
            $items[] = array(
                'cantidad' => $cantidad,
                'descripcion' => mb_substr(trim(html_entity_decode(wp_strip_all_tags($descripcion), ENT_QUOTES, 'UTF-8')) ?: 'Producto', 0, 255),
                'precio' => round($bruto / 100 / $cantidad, 6),
                'tipo' => $tipo,
                'descuento' => round(($bruto - $neto) / 100, 2),
            );
        };
        foreach ($pedido->get_items() as $linea) {
            $producto = $linea->get_product();
            $agregar(
                $linea->get_name(),
                $linea->get_quantity(),
                self::centavos((float) $linea->get_subtotal() + (float) $linea->get_subtotal_tax()),
                self::centavos((float) $linea->get_total() + (float) $linea->get_total_tax()),
                $producto && $producto->is_virtual() ? 'S' : 'B'
            );
        }
        foreach ($pedido->get_items(array('shipping', 'fee')) as $linea) {
            $neto = self::centavos((float) $linea->get_total() + (float) $linea->get_total_tax());
            $agregar($linea->get_name() ?: __('Envío', 'felcore-fel'), 1, $neto, $neto, 'S');
        }
        if (!$items) {
            throw new Felcore_Error(__('El pedido no tiene montos que facturar.', 'felcore-fel'));
        }
        if (abs($suma - $total) > 1) {
            /* translators: 1: suma de las líneas, 2: total del pedido */
            throw new Felcore_Error(sprintf(__('El detalle suma Q%1$s y el pedido Q%2$s. No se emite hasta que cuadren.', 'felcore-fel'), number_format($suma / 100, 2), number_format($total / 100, 2)));
        }

        $direccion = implode(', ', array_filter(array($pedido->get_billing_address_1(), $pedido->get_billing_address_2(), $pedido->get_billing_city())));
        return $receptor + array(
            'establecimiento' => (int) Felcore_Conexion::ajustes()['establecimiento'],
            'direccion_receptor' => mb_substr($direccion ?: 'Ciudad', 0, 255),
            'items' => $items,
        );
    }
}
