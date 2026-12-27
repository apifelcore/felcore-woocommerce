<?php
/** Envío de la factura en PDF por correo. Se activa y se redacta en WooCommerce > Ajustes > Correos electrónicos. */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.

class Felcore_Correo
{
    const ACCION = 'felcore_enviar_factura';

    public static function iniciar()
    {
        add_filter('woocommerce_email_classes', function ($correos) {
            require_once __DIR__ . '/correo-factura.php';
            $correos['Felcore_Correo_Factura'] = new Felcore_Correo_Factura();
            return $correos;
        });
        add_action('felcore_correo', array(__CLASS__, 'automatico'));
        add_filter('woocommerce_order_actions', function ($acciones, $pedido = null) {
            if ($pedido instanceof WC_Order && $pedido->get_billing_email() && Felcore_Documentos::vigente($pedido->get_id())) {
                $acciones[Felcore_Correo::ACCION] = __('Enviar la factura FEL al comprador', 'felcore-fel');
            }
            return $acciones;
        }, 10, 2);
        add_filter('woocommerce_email_attachments', array(__CLASS__, 'adjuntar'), 10, 3);
        add_action('woocommerce_order_action_' . self::ACCION, function ($pedido) {
            $d = Felcore_Documentos::vigente($pedido->get_id());
            if ($d) {
                Felcore_Correo::enviar($d, $pedido);
            }
        });
    }

    /** Aparte de la emisión: un correo lento o con error no debe retrasarla. */
    public static function encolar($id)
    {
        as_enqueue_async_action('felcore_correo', array((int) $id), 'felcore', true);
    }

    public static function automatico($id)
    {
        $d = Felcore_Documentos::uno($id);
        $pedido = $d ? wc_get_order($d->pedido_id) : null;
        // Se comprueba antes de generar el PDF: con la conexión por cuenta, el XML gasta una solicitud.
        if ($pedido && $pedido->get_billing_email() && self::correo()->is_enabled() && Felcore_Documentos::tomar_correo($id)) {
            self::enviar($d, $pedido);
        }
    }

    private static function correo()
    {
        return WC()->mailer()->get_emails()['Felcore_Correo_Factura'];
    }

    /** «Enviar los detalles del pedido al cliente» lleva también la factura vigente. */
    public static function adjuntar($adjuntos, $correo, $pedido)
    {
        $d = 'customer_invoice' === $correo && $pedido instanceof WC_Order ? Felcore_Documentos::vigente($pedido->get_id()) : null;
        if (!$d) {
            return $adjuntos;
        }
        try {
            $archivo = self::archivo($d);
        } catch (\Throwable $e) {
            wc_get_logger()->error($e->getMessage(), array('source' => 'felcore-fel'));
            $pedido->add_order_note(__('No se pudo adjuntar la factura FEL a los detalles del pedido.', 'felcore-fel'));
            return $adjuntos;
        }
        add_action('shutdown', function () use ($archivo) {
            wp_delete_file($archivo);
        });
        return array_merge(array_filter((array) $adjuntos), array($archivo));
    }

    /** Guarda el PDF en un archivo temporal; quien lo pide debe borrarlo. */
    private static function archivo($d)
    {
        require_once __DIR__ . '/impresion.php';
        $pdf = Felcore_Impresion::pdf($d, 'carta');
        $archivo = get_temp_dir() . sanitize_file_name('factura-' . $d->serie . '-' . $d->numero . '-' . wp_generate_password(8, false)) . '.pdf';
        if (false === file_put_contents($archivo, $pdf)) {
            throw new Felcore_Error(__('No se pudo guardar el PDF temporal.', 'felcore-fel'));
        }
        return $archivo;
    }

    public static function enviar($d, $pedido)
    {
        $archivo = '';
        try {
            $archivo = self::archivo($d);
            if (!self::correo()->trigger($pedido, $d, $archivo)) {
                throw new Felcore_Error(__('El sitio no pudo enviar el correo.', 'felcore-fel'));
            }
            Felcore_Documentos::anotar_correo($d->id, true);
            /* translators: %s: correo del comprador */
            $pedido->add_order_note(sprintf(__('Factura FEL enviada a %s.', 'felcore-fel'), $pedido->get_billing_email()));
        } catch (\Throwable $e) {
            if (!$e instanceof Felcore_Error) {
                wc_get_logger()->error($e->getMessage(), array('source' => 'felcore-fel'));
            }
            // Un reenvío que falla no borra que ya se había enviado.
            if (!$d->correo_enviado) {
                Felcore_Documentos::anotar_correo($d->id, false);
            }
            /* translators: %s: motivo */
            $pedido->add_order_note(sprintf(__('No se pudo enviar la factura FEL por correo. %s Puede enviarla desde las acciones del pedido.', 'felcore-fel'), $e instanceof Felcore_Error ? $e->getMessage() : ''));
        } finally {
            if ($archivo) {
                wp_delete_file($archivo);
            }
        }
    }
}
