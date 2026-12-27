<?php
/** Panel «Factura FEL» en la edición del pedido (HPOS y clásico). Usa el formulario del propio pedido. */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.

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
        add_filter('woocommerce_order_actions', array(__CLASS__, 'acciones'), 10, 2);
        // Los dos primeros cubren HPOS; los otros, los pedidos guardados como entradas.
        foreach (array('woocommerce_before_trash_order', 'woocommerce_before_delete_order', 'wp_trash_post', 'before_delete_post') as $gancho) {
            add_action($gancho, array(__CLASS__, 'avisar_vigente'));
        }
    }

    /** Emitir y anular desde el menú «Acciones del pedido». Las ejecuta guardar(), después de leer el NIT del panel. */
    public static function acciones($acciones, $pedido = null)
    {
        if (!$pedido instanceof WC_Order || !Felcore_Conexion::lista()) {
            return $acciones;
        }
        $factura = Felcore_Documentos::factura($pedido->get_id());
        if (!$factura || in_array($factura->estado, array('failed', 'annulled'), true)) {
            $acciones['felcore_emitir'] = __('Emitir la factura FEL', 'felcore-fel');
        } elseif ('issued' === $factura->estado && (bool) $factura->sandbox === (bool) Felcore_Conexion::datos()['sandbox']) {
            $acciones['felcore_anular'] = __('Anular la factura FEL en la SAT', 'felcore-fel');
        }
        return $acciones;
    }

    /** Borrar un pedido no anula nada: la papelera se puede deshacer y la anulación no. */
    public static function avisar_vigente($pedido_id)
    {
        static $pedidos = array();
        if (!get_current_user_id()) {
            return;
        }
        foreach (Felcore_Documentos::del_pedido((int) $pedido_id) as $d) {
            if (!$d->sandbox && ('issued' === $d->estado || in_array($d->estado, Felcore_Documentos::EN_CURSO, true))) {
                $pedidos[(int) $pedido_id] = '#' . (int) $pedido_id;
                /* translators: %s: números de pedido */
                Felcore_Ajustes::avisar(sprintf(__('Eliminar un pedido no anula su factura: sigue vigente en la SAT (%s). Puede anularla en WooCommerce > Facturas FEL.', 'felcore-fel'), implode(', ', $pedidos)), 'warning');
                return;
            }
        }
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

            $tipo = Felcore_Documentos::nombre($d);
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
                    ' · <a href="%s" target="_blank" rel="noopener">%s</a> · <a href="%s" target="_blank" rel="noopener">%s</a> · <a href="%s">%s</a>',
                    esc_url(Felcore_Panel::url_pdf((int) $d->id, 'ticket')),
                    esc_html__('Ticket 80 mm', 'felcore-fel'),
                    esc_url(Felcore_Panel::url_pdf((int) $d->id, 'carta')),
                    esc_html__('Carta', 'felcore-fel'),
                    esc_url(Felcore_Panel::url_pdf((int) $d->id, 'xml')),
                    esc_html__('XML', 'felcore-fel')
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
            if (!$factura && $pedido->get_meta(Felcore_Pedido::SIN_FEL)) {
                echo '<p><strong>' . esc_html__('Sin FEL', 'felcore-fel') . '</strong><br>' . esc_html__('El comprador no consultó su NIT. Si solicita la factura, revise el NIT y emítala aquí.', 'felcore-fel') . '</p>';
            }
            self::campos($pedido);
        } elseif (!$en_curso && 'issued' === $factura->estado) {
            $pendiente = Felcore_Cuadre::pendiente($pedido);
            if ('' !== $pendiente) {
                self::campos($pedido);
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
        wp_print_inline_script_tag('document.querySelector("select[name=wc_order_action]")?.form.addEventListener("submit", evento => {'
            . 'if (evento.target.elements.wc_order_action.value === "felcore_anular" && !confirm(' . wp_json_encode(__('La anulación en la SAT no se puede deshacer. ¿Continuar?', 'felcore-fel')) . ')) { evento.preventDefault(); }'
            . '});');
        if (!Felcore_Conexion::lista()) {
            printf('<p><a href="%s">%s</a></p>', esc_url(Felcore_Ajustes::url()), esc_html__('Active la facturación FEL', 'felcore-fel'));
        }
    }

    private static function campos($pedido)
    {
        ?>
        <p>
            <label for="felcore_nit"><?php echo esc_html__('NIT o CUI', 'felcore-fel'); ?></label>
            <span style="display:flex;gap:6px">
                <input type="text" id="felcore_nit" name="felcore_nit" class="widefat" style="min-width:0" maxlength="20"
                    value="<?php echo esc_attr($pedido->get_meta(Felcore_Pedido::NIT)); ?>" placeholder="CF">
                <button type="button" class="button" id="felcore_consultar" disabled
                    data-url="<?php echo esc_url(rest_url('felcore/v1/pos/receptor')); ?>"
                    data-nonce="<?php echo esc_attr(wp_create_nonce('wp_rest')); ?>"
                    data-consultando="<?php echo esc_attr__('Consultando…', 'felcore-fel'); ?>"
                    data-error="<?php echo esc_attr__('No se recibió una respuesta válida del servidor.', 'felcore-fel'); ?>"
                ><?php echo esc_html__('Consultar', 'felcore-fel'); ?></button>
            </span>
            <span id="felcore_nombre_sat" role="status" style="display:block;overflow-wrap:anywhere"></span>
        </p>
        <?php
        if (Felcore_Pedido::exporta($pedido)) {
            printf(
                '<p><label for="felcore_extranjero">%s</label><input type="text" id="felcore_extranjero" name="felcore_extranjero" class="widefat" maxlength="18" value="%s" aria-describedby="felcore_ayuda_extranjero"></p><p class="description" id="felcore_ayuda_extranjero">%s</p>',
                esc_html__('Pasaporte o ID extranjero', 'felcore-fel'),
                esc_attr($pedido->get_meta(Felcore_Pedido::EXTRANJERO)),
                esc_html__('Pedido de exportación: déjelo vacío para CF. Con NIT o CUI se factura como venta local.', 'felcore-fel')
            );
        }

        $credito = $pedido->get_meta(Felcore_Pedido::CREDITO);
        $hoy = new DateTimeImmutable('today', new DateTimeZone('America/Guatemala'));
        printf(
            '<p><label for="felcore_credito"><input type="checkbox" id="felcore_credito" name="felcore_credito" value="1" aria-controls="felcore_condiciones" %s> %s</label></p>',
            checked(!empty($credito), true, false),
            esc_html__('Venta al crédito (factura cambiaria)', 'felcore-fel')
        );
        echo '<div id="felcore_condiciones">';
        printf(
            '<p><label for="felcore_pagos">%s</label><input type="number" id="felcore_pagos" name="felcore_pagos" class="widefat" min="1" max="12" value="%d"></p>',
            esc_html__('Número de pagos', 'felcore-fel'),
            (int) ($credito['pagos'] ?? 1)
        );
        printf(
            '<p><label for="felcore_abono">%s</label><input type="number" id="felcore_abono" name="felcore_abono" class="widefat" min="0" step="0.01" value="%s"></p>',
            esc_html__('Pago inicial (Q)', 'felcore-fel'),
            esc_attr(number_format(($credito['abono'] ?? 0) / 100, 2, '.', ''))
        );
        printf(
            '<p><label for="felcore_vence">%s</label><input type="date" id="felcore_vence" name="felcore_vence" class="widefat" min="%s" value="%s"></p>',
            esc_html__('Vence', 'felcore-fel'),
            esc_attr($hoy->modify('+1 day')->format('Y-m-d')),
            esc_attr($credito['vence'] ?? $hoy->modify('+30 days')->format('Y-m-d'))
        );
        echo '</div>';
        // En solo lectura los campos se envían sin validar, incluso si la fecha ya pasó.
        wp_print_inline_script_tag(<<<'JS'
(function () {
    const credito = document.getElementById('felcore_credito');
    const condiciones = document.getElementById('felcore_condiciones');
    function mostrar() {
        condiciones.hidden = !credito.checked;
        condiciones.querySelectorAll('input').forEach(campo => campo.readOnly = !credito.checked);
    }
    credito.addEventListener('change', mostrar);
    mostrar();

    const campo = document.getElementById('felcore_nit');
    const boton = document.getElementById('felcore_consultar');
    const aviso = document.getElementById('felcore_nombre_sat');
    const nombres = new Map();
    let pendiente = '';

    function identificacion() {
        const valor = campo.value.toUpperCase().replace(/[\s-]/g, '');
        return valor === 'CF' || valor === 'C/F' ? '' : valor;
    }

    function actualizar() {
        const nit = identificacion();
        boton.disabled = !nit || !!pendiente;
        aviso.textContent = nit && nit === pendiente ? boton.dataset.consultando : nombres.get(nit) || '';
    }

    campo.addEventListener('input', actualizar);
    actualizar();
    boton.addEventListener('click', async () => {
        const nit = identificacion();
        if (!nit || pendiente || nombres.has(nit)) {
            return;
        }
        pendiente = nit;
        actualizar();
        let error = boton.dataset.error;
        try {
            const url = new URL(boton.dataset.url);
            url.searchParams.set('nit', nit);
            const respuesta = await fetch(url, { headers: { 'X-WP-Nonce': boton.dataset.nonce } });
            const datos = await respuesta.json();
            if (respuesta.ok && datos.nombre) {
                nombres.set(nit, datos.nombre);
            } else {
                error = datos.message || error;
            }
        } catch (e) {
            // Sin respuesta válida, se muestra el mensaje general.
        }
        pendiente = '';
        actualizar();
        if (identificacion() === nit && !nombres.has(nit)) {
            aviso.textContent = error;
        }
    });
})();
JS
        );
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
        $accion = isset($_POST['felcore_accion']) ? sanitize_key($_POST['felcore_accion']) : '';
        try {
            self::guardar_datos($pedido);
        } catch (Felcore_Error $e) {
            Felcore_Ajustes::avisar($e->getMessage());
            return;
        }
        // El documento sobre el que se pulsó el botón: el pedido puede tener factura y notas de crédito.
        $d = isset($_POST['felcore_documento']) ? Felcore_Documentos::uno((int) $_POST['felcore_documento']) : null;
        $d = $d && (int) $d->pedido_id === (int) $pedido_id ? $d : null;
        $motivo = isset($_POST['felcore_motivo']) ? sanitize_text_field(wp_unslash($_POST['felcore_motivo'])) : '';
        $menu = isset($_POST['wc_order_action']) ? sanitize_key($_POST['wc_order_action']) : '';
        if ('' === $accion && 'felcore_emitir' === $menu) {
            $accion = 'emitir';
        } elseif ('' === $accion && 'felcore_anular' === $menu) {
            $accion = 'anular';
            $d = Felcore_Documentos::vigente($pedido_id);
            /* translators: %s: número de pedido */
            $motivo = $motivo ?: sprintf(__('Anulación del pedido %s', 'felcore-fel'), $pedido->get_order_number());
        }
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
                Felcore_Documentos::anular((int) $d->id, $motivo);
            } elseif ('verificar' === $accion && $d) {
                Felcore_Documentos::encolar((int) $d->id);
                Felcore_Ajustes::avisar(__('Se consultará a la SAT. El resultado puede tardar hasta 15 minutos en aparecer aquí.', 'felcore-fel'), 'info');
            }
        } catch (Felcore_Error $e) {
            Felcore_Ajustes::avisar($e->getMessage());
        }
    }

    /** Datos del comprador y del crédito. Solo se cambian los campos que el panel mostró. */
    private static function guardar_datos($pedido)
    {
        $texto = function ($campo) {
            return isset($_POST[$campo]) ? sanitize_text_field(wp_unslash($_POST[$campo])) : '';
        };
        if (isset($_POST['felcore_nit'])) {
            $pedido->update_meta_data(Felcore_Pedido::NIT, Felcore_Comprador::limpiar($texto('felcore_nit')));
        }
        if (isset($_POST['felcore_extranjero'])) {
            $error = Felcore_Comprador::revisar_extranjero($texto('felcore_extranjero'));
            if ($error) {
                throw new Felcore_Error($error);
            }
            $pedido->update_meta_data(Felcore_Pedido::EXTRANJERO, Felcore_Comprador::limpiar_extranjero($texto('felcore_extranjero')));
        }
        if (isset($_POST['felcore_vence'])) {
            if ('' !== $texto('felcore_credito')) {
                $pedido->update_meta_data(Felcore_Pedido::CREDITO, array(
                    'pagos' => (int) $texto('felcore_pagos'),
                    'abono' => Felcore_Pedido::centavos($texto('felcore_abono')),
                    'vence' => $texto('felcore_vence'),
                ));
            } else {
                $pedido->delete_meta_data(Felcore_Pedido::CREDITO);
            }
        }
        $pedido->save();
    }

    /** $formato: ticket (80 mm), carta, xml (certificado) o vacío para el PDF de la SAT. */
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
            if ('xml' === $formato) {
                self::entregar(Felcore_Documentos::xml($d), $d->autorizacion . '.xml', 'application/xml');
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
        self::entregar($pdf, $d->autorizacion . ($propio ? '-' . $formato : '') . '.pdf', 'application/pdf', $propio);
    }

    /** Envía un archivo al navegador y termina. */
    public static function entregar($contenido, $nombre, $tipo, $en_linea = false)
    {
        nocache_headers();
        header('Content-Type: ' . $tipo);
        header('Content-Disposition: ' . ($en_linea ? 'inline' : 'attachment') . '; filename="' . sanitize_file_name($nombre) . '"');
        echo $contenido; // phpcs:ignore WordPress.Security.EscapeOutput -- contenido de un archivo, no HTML.
        exit;
    }
}
