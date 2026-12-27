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
        $factura = null;
        $nota = null;
        $verificar = null;
        $en_curso = false;
        foreach ($documentos as $d) {
            $es_nota = 'NCRE' === $d->tipo;
            if (!$es_nota && !$factura) {
                $factura = $d;
            } elseif ($es_nota && !$nota && 'issued' === $d->estado) {
                $nota = $d;
            }
            if (!$verificar && in_array($d->estado, array('uncertain', 'annulling'), true)) {
                $verificar = $d;
            }
            if (in_array($d->estado, Felcore_Documentos::EN_CURSO, true)) {
                $en_curso = true;
            }

            $tipo = $es_nota ? __('Nota de crédito', 'felcore-fel') : __('Factura', 'felcore-fel');
            echo '<p><strong>' . esc_html($tipo . ' · ' . ($estados[$d->estado] ?? $d->estado)) . '</strong>' . ($d->sandbox ? ' (' . esc_html__('prueba', 'felcore-fel') . ')' : '') . '<br>';
            echo 'Q' . esc_html(number_format($d->total / 100, 2)) . '<br>';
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
                printf(
                    ' · <a href="%s" target="_blank" rel="noopener">%s</a> · <a href="%s" target="_blank" rel="noopener">%s</a>',
                    esc_url(Felcore_Panel::url_pdf((int) $d->id, 'ticket')),
                    esc_html__('Ticket 80 mm', 'felcore-fel'),
                    esc_url(Felcore_Panel::url_pdf((int) $d->id, 'carta')),
                    esc_html__('Carta', 'felcore-fel')
                );
            }
            if ($d->error) {
                echo '<br>' . esc_html($d->error);
            }
            echo '</p>';
        }

        wp_nonce_field('felcore_panel', 'felcore_nonce', false);
        $documento = null;
        if ($verificar) {
            $documento = $verificar;
            $accion = 'verificar';
            $texto = __('Verificar ahora', 'felcore-fel');
        } elseif (!$en_curso && (!$factura || in_array($factura->estado, array('failed', 'annulled'), true))) {
            $accion = 'emitir';
            $texto = __('Emitir factura', 'felcore-fel');
            printf(
                '<p><label for="felcore_nit">%s</label><input type="text" id="felcore_nit" name="felcore_nit" class="widefat" maxlength="20" value="%s" placeholder="CF"></p>',
                esc_html__('NIT o CUI', 'felcore-fel'),
                esc_attr($pedido->get_meta(Felcore_Pedido::NIT))
            );
        } elseif (!$en_curso && 'issued' === $factura->estado) {
            $pendiente = Felcore_Cuadre::pendiente($pedido);
            if ('' !== $pendiente) {
                printf(
                    '<p>%s</p><p><button type="submit" class="button" name="felcore_accion" value="cuadrar" onclick="return confirm(%s)">%s</button></p>',
                    esc_html($pendiente),
                    esc_attr(wp_json_encode(__('Se enviarán cambios a la SAT que no se pueden deshacer. ¿Continuar?', 'felcore-fel'))),
                    esc_html__('Actualizar la factura', 'felcore-fel')
                );
            }
            $documento = $nota ?: $factura;
            $accion = 'anular';
            $texto = $nota ? __('Anular nota de crédito en la SAT', 'felcore-fel') : __('Anular factura en la SAT', 'felcore-fel');
            printf(
                '<p><label for="felcore_motivo">%s</label><input type="text" id="felcore_motivo" name="felcore_motivo" class="widefat" maxlength="255"></p>',
                esc_html__('Motivo de la anulación', 'felcore-fel')
            );
        }
        if ($documento) {
            printf('<input type="hidden" name="felcore_documento" value="%d">', (int) $documento->id);
        }
        if (isset($accion)) {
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
        // El documento sobre el que se pulsó el botón: el pedido puede tener factura y notas de crédito.
        $d = isset($_POST['felcore_documento']) ? Felcore_Documentos::uno((int) $_POST['felcore_documento']) : null;
        $d = $d && (int) $d->pedido_id === (int) $pedido_id ? $d : null;
        try {
            if ('emitir' === $accion) {
                Felcore_Documentos::emitir($pedido);
                $factura = Felcore_Documentos::factura($pedido_id);
                if ('failed' === $factura->estado) {
                    Felcore_Ajustes::avisar($factura->error);
                }
            } elseif ('cuadrar' === $accion) {
                Felcore_Cuadre::ejecutar($pedido_id, true);
            } elseif ('anular' === $accion && $d) {
                Felcore_Documentos::anular((int) $d->id, isset($_POST['felcore_motivo']) ? sanitize_text_field(wp_unslash($_POST['felcore_motivo'])) : '');
            } elseif ('verificar' === $accion && $d) {
                Felcore_Documentos::encolar((int) $d->id);
                Felcore_Ajustes::avisar(__('Se consultará a la SAT. El resultado puede tardar hasta 15 minutos en aparecer aquí.', 'felcore-fel'), 'info');
            }
        } catch (Felcore_Error $e) {
            Felcore_Ajustes::avisar($e->getMessage());
        }
    }

    /** $formato: ticket (80 mm), carta o vacío para el PDF de la SAT. */
    public static function url_pdf($id, $formato = '')
    {
        return add_query_arg(array(
            'action' => 'felcore_pdf', 'documento' => $id, 'formato' => $formato, '_wpnonce' => wp_create_nonce('felcore_pdf_' . $id),
        ), admin_url('admin-post.php'));
    }

    public static function pdf()
    {
        $id = isset($_GET['documento']) ? (int) $_GET['documento'] : 0;
        $formato = isset($_GET['formato']) ? sanitize_key($_GET['formato']) : '';
        $propio = in_array($formato, array('ticket', 'carta'), true);
        check_admin_referer('felcore_pdf_' . $id);
        if (!current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('No tiene permiso para ver esta factura.', 'felcore-fel'), 403);
        }
        try {
            $d = Felcore_Documentos::uno($id);
            if (!$d) {
                throw new Felcore_Error(__('Documento no encontrado.', 'felcore-fel'));
            }
            if ($propio) {
                require_once __DIR__ . '/impresion.php';
                $pdf = Felcore_Impresion::pdf($d, $formato);
            } else {
                $pdf = Felcore_Documentos::pdf($d);
            }
        } catch (Felcore_Error $e) {
            wp_die(esc_html($e->getMessage()), '', array('back_link' => true));
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . ($propio ? 'inline' : 'attachment') . '; filename="' . sanitize_file_name($d->autorizacion . ($propio ? '-' . $formato : '')) . '.pdf"');
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput -- contenido binario del PDF.
        exit;
    }
}
