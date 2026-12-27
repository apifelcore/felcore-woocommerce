<?php
/** Panel «Factura FEL» en la edición del pedido (HPOS y clásico). Usa el formulario del propio pedido. */

defined('ABSPATH') || exit;

class Felcore_Panel
{
    public static function iniciar()
    {
        add_action('add_meta_boxes', function () {
            add_meta_box('felcore_fel', __('Factura FEL', 'felcore-fel'), array(__CLASS__, 'mostrar'), wc_get_page_screen_id('shop-order'), 'side', 'high');
        });
        // Después de que WooCommerce guarda el pedido (prioridad 40).
        add_action('woocommerce_process_shop_order_meta', array(__CLASS__, 'guardar'), 60);
        add_action('admin_post_felcore_pdf', array(__CLASS__, 'pdf'));
    }

    public static function mostrar($objeto)
    {
        $pedido = $objeto instanceof WC_Order ? $objeto : wc_get_order($objeto->ID);
        if (!$pedido) {
            return;
        }
        $documentos = Felcore_Documentos::del_pedido($pedido->get_id());
        $estados = Felcore_Documentos::estados();
        foreach ($documentos as $d) {
            echo '<p><strong>' . esc_html($estados[$d->estado] ?? $d->estado) . '</strong>' . ($d->sandbox ? ' (' . esc_html__('prueba', 'felcore-fel') . ')' : '') . '<br>';
            if ($d->autorizacion) {
                /* translators: 1: serie, 2: número */
                echo esc_html(sprintf(__('Serie %1$s, número %2$s', 'felcore-fel'), $d->serie, $d->numero)) . '<br>';
                echo '<span style="word-break:break-all">' . esc_html($d->autorizacion) . '</span><br>';
                echo esc_html(trim($d->receptor . ' ' . $d->nombre_receptor)) . '<br>';
                printf(
                    '<a href="%s">%s</a>',
                    esc_url(wp_nonce_url(admin_url('admin-post.php?action=felcore_pdf&documento=' . (int) $d->id), 'felcore_pdf_' . (int) $d->id)),
                    esc_html__('Descargar PDF', 'felcore-fel')
                );
            }
            if ($d->error) {
                echo '<br>' . esc_html($d->error);
            }
            echo '</p>';
        }

        wp_nonce_field('felcore_panel', 'felcore_nonce', false);
        $estado = $documentos ? $documentos[0]->estado : '';
        $acciones = array();
        if (in_array($estado, array('', 'failed', 'annulled'), true)) {
            $acciones['emitir'] = __('Emitir factura', 'felcore-fel');
            printf(
                '<p><label for="felcore_nit">%s</label><input type="text" id="felcore_nit" name="felcore_nit" class="widefat" maxlength="20" value="%s" placeholder="CF"></p>',
                esc_html__('NIT o CUI', 'felcore-fel'),
                esc_attr($pedido->get_meta(Felcore_Pedido::NIT))
            );
        } elseif ('issued' === $estado) {
            $acciones['anular'] = __('Anular factura en la SAT', 'felcore-fel');
            printf(
                '<p><label for="felcore_motivo">%s</label><input type="text" id="felcore_motivo" name="felcore_motivo" class="widefat" maxlength="255"></p>',
                esc_html__('Motivo de la anulación', 'felcore-fel')
            );
        } elseif (in_array($estado, array('uncertain', 'annulling'), true)) {
            $acciones['verificar'] = __('Verificar ahora', 'felcore-fel');
        }
        foreach ($acciones as $accion => $texto) {
            printf(
                '<p><button type="submit" class="button" name="felcore_accion" value="%s" %s>%s</button></p>',
                esc_attr($accion),
                'anular' === $accion ? 'onclick="return confirm(' . esc_attr(wp_json_encode(__('La anulación en la SAT no se puede deshacer. ¿Continuar?', 'felcore-fel'))) . ')"' : '',
                esc_html($texto)
            );
        }
        if (!Felcore_Conexion::lista()) {
            printf('<p><a href="%s">%s</a></p>', esc_url(Felcore_Ajustes::url()), esc_html__('Active la facturación FEL', 'felcore-fel'));
        }
    }

    public static function guardar($pedido_id)
    {
        if (!isset($_POST['felcore_nonce']) || !wp_verify_nonce(sanitize_key($_POST['felcore_nonce']), 'felcore_panel')) {
            return;
        }
        $pedido = wc_get_order($pedido_id);
        if (!$pedido || !current_user_can('edit_shop_orders')) {
            return;
        }
        if (isset($_POST['felcore_nit'])) {
            $nit = Felcore_Comprador::limpiar(wp_unslash($_POST['felcore_nit']));
            if ($nit !== (string) $pedido->get_meta(Felcore_Pedido::NIT)) {
                $pedido->update_meta_data(Felcore_Pedido::NIT, $nit);
                $pedido->save();
            }
        }
        $accion = isset($_POST['felcore_accion']) ? sanitize_key($_POST['felcore_accion']) : '';
        $documentos = Felcore_Documentos::del_pedido($pedido_id);
        try {
            if ('emitir' === $accion) {
                Felcore_Documentos::emitir($pedido);
                $d = Felcore_Documentos::del_pedido($pedido_id)[0];
                if ('failed' === $d->estado) {
                    Felcore_Ajustes::avisar($d->error);
                }
            } elseif ('anular' === $accion && $documentos) {
                Felcore_Documentos::anular((int) $documentos[0]->id, isset($_POST['felcore_motivo']) ? sanitize_text_field(wp_unslash($_POST['felcore_motivo'])) : '');
            } elseif ('verificar' === $accion && $documentos) {
                Felcore_Documentos::encolar((int) $documentos[0]->id);
            }
        } catch (Felcore_Error $e) {
            Felcore_Ajustes::avisar($e->getMessage());
        }
    }

    public static function pdf()
    {
        $id = isset($_GET['documento']) ? (int) $_GET['documento'] : 0;
        check_admin_referer('felcore_pdf_' . $id);
        if (!current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('No tiene permiso para ver esta factura.', 'felcore-fel'), 403);
        }
        try {
            $d = Felcore_Documentos::uno($id);
            if (!$d) {
                throw new Felcore_Error(__('Documento no encontrado.', 'felcore-fel'));
            }
            $pdf = Felcore_Documentos::pdf($d);
        } catch (Felcore_Error $e) {
            wp_die(esc_html($e->getMessage()), '', array('back_link' => true));
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($d->autorizacion) . '.pdf"');
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput -- contenido binario del PDF.
        exit;
    }
}
