<?php
/** Correo «Factura FEL» de WooCommerce. Va aparte porque WC_Email solo existe cuando WooCommerce prepara sus correos. */

defined('ABSPATH') || exit;

class Felcore_Correo_Factura extends WC_Email
{
    private $documento;

    private $archivo = '';

    public function __construct()
    {
        $this->id = 'felcore_factura';
        $this->customer_email = true;
        $this->title = __('Factura FEL', 'felcore-fel');
        $this->description = __('Se envía al comprador cuando la SAT certifica la factura, con el PDF adjunto. Si conectó la tienda con su cuenta de FELCORE, obtener el documento usa una solicitud del plan.', 'felcore-fel');
        $this->placeholders = array('{order_number}' => '', '{order_date}' => '');
        parent::__construct();
    }

    public function get_default_subject()
    {
        return __('Su factura del pedido {order_number} en {site_title}', 'felcore-fel');
    }

    public function get_default_heading()
    {
        return __('Su factura electrónica', 'felcore-fel');
    }

    public function get_default_additional_content()
    {
        return __('¡Gracias por su compra!', 'felcore-fel');
    }

    public function trigger($pedido, $documento, $archivo)
    {
        $this->setup_locale();
        $this->object = $pedido;
        $this->documento = $documento;
        $this->archivo = $archivo;
        $this->recipient = $pedido->get_billing_email();
        $this->placeholders['{order_number}'] = $pedido->get_order_number();
        $this->placeholders['{order_date}'] = wc_format_datetime($pedido->get_date_created());
        $asunto = ($documento->sandbox ? '[' . __('Prueba', 'felcore-fel') . '] ' : '') . $this->get_subject();
        $enviado = $this->send($this->get_recipient(), $asunto, $this->get_content(), $this->get_headers(), $this->get_attachments());
        $this->restore_locale();
        $this->documento = null;
        $this->archivo = '';
        return $enviado;
    }

    public function get_attachments()
    {
        return array_merge(parent::get_attachments(), array_filter(array($this->archivo)));
    }

    /** Saludo y datos de la factura. La vista previa de WooCommerce no tiene documento. */
    private function datos()
    {
        $d = $this->documento;
        return array(
            /* translators: 1: nombre del comprador, 2: número de pedido */
            'texto' => sprintf(__('Hola %1$s, adjuntamos en PDF la factura electrónica (FEL) de su pedido %2$s.', 'felcore-fel'), $this->object ? $this->object->get_billing_first_name() : '', $this->object ? $this->object->get_order_number() : ''),
            'filas' => array(
                __('Serie y número', 'felcore-fel') => $d ? $d->serie . '-' . $d->numero : 'A-1',
                __('Autorización', 'felcore-fel') => $d ? $d->autorizacion : '00000000-0000-0000-0000-000000000000',
                __('Identificación del receptor', 'felcore-fel') => $d ? $d->receptor : 'CF',
                __('Total', 'felcore-fel') => 'Q' . number_format($d ? $d->total / 100 : 100, 2),
            ),
        );
    }

    public function get_content_html()
    {
        $datos = $this->datos();
        ob_start();
        do_action('woocommerce_email_header', $this->get_heading(), $this);
        echo '<p>' . esc_html($datos['texto']) . '</p><table class="td" cellspacing="0" cellpadding="6" border="1" width="100%">';
        foreach ($datos['filas'] as $etiqueta => $valor) {
            printf('<tr><th class="td" scope="row" style="text-align:left">%s</th><td class="td" style="text-align:left;word-break:break-all">%s</td></tr>', esc_html($etiqueta), esc_html($valor));
        }
        echo '</table>';
        if ($this->get_additional_content()) {
            echo '<div style="margin-top:16px">' . wp_kses_post(wpautop(wptexturize($this->get_additional_content()))) . '</div>';
        }
        do_action('woocommerce_email_footer', $this);
        return ob_get_clean();
    }

    public function get_content_plain()
    {
        $datos = $this->datos();
        $texto = $this->get_heading() . "\n\n" . $datos['texto'] . "\n\n";
        foreach ($datos['filas'] as $etiqueta => $valor) {
            $texto .= $etiqueta . ': ' . $valor . "\n";
        }
        return $texto . "\n" . wp_strip_all_tags($this->get_additional_content());
    }
}
