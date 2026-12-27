<?php
/** WooCommerce > Facturas FEL. */

defined('ABSPATH') || exit;

class Felcore_Facturas
{
    const PAGINA = 'felcore-facturas';

    public static function iniciar()
    {
        add_action('admin_menu', function () {
            $titulo = __('Facturas FEL', 'felcore-fel');
            add_submenu_page('woocommerce', $titulo, $titulo, 'edit_shop_orders', self::PAGINA, array(__CLASS__, 'pagina'));
        }, 59);
        add_action('admin_post_felcore_csv', array(__CLASS__, 'csv'));
        add_action('admin_post_felcore_anular', array(__CLASS__, 'anular'));
    }

    private static function filtros()
    {
        $mes = sanitize_text_field(wp_unslash($_GET['mes'] ?? ''));
        $estado = sanitize_text_field(wp_unslash($_GET['estado'] ?? ''));
        $tipo = sanitize_text_field(wp_unslash($_GET['tipo'] ?? ''));
        return array(
            'mes' => ('todos' === $mes || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $mes)) ? $mes : Felcore_Reportes::mes_actual(),
            'estado' => isset(Felcore_Documentos::estados()[$estado]) ? $estado : '',
            'tipo' => isset(Felcore_Documentos::tipos()[$tipo]) ? $tipo : '',
            'buscar' => sanitize_text_field(wp_unslash($_GET['s'] ?? '')),
        );
    }

    public static function csv()
    {
        if (!current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('No tiene permiso para descargar las facturas.', 'felcore-fel'), 403);
        }
        check_admin_referer('felcore_csv');
        $f = self::filtros();
        Felcore_Panel::entregar(Felcore_Reportes::csv($f), 'facturas-' . $f['mes'] . '.csv', 'text/csv; charset=utf-8');
    }

    /** Anula el documento de un pedido eliminado o en la papelera, que ya no se puede abrir. */
    public static function anular()
    {
        $id = isset($_GET['documento']) ? (int) $_GET['documento'] : 0;
        check_admin_referer('felcore_anular_' . $id);
        if (!current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('No tiene permiso para anular esta factura.', 'felcore-fel'), 403);
        }
        try {
            $d = Felcore_Documentos::uno($id);
            if (!$d || !self::anulable($d, wc_get_order($d->pedido_id))) {
                throw new Felcore_Error(__('Anule este documento desde su pedido.', 'felcore-fel'));
            }
            /* translators: %s: número de pedido */
            Felcore_Documentos::anular($id, sprintf(__('Pedido %s eliminado', 'felcore-fel'), $d->pedido_id));
            Felcore_Ajustes::avisar(__('Se enviará la anulación a la SAT. El resultado aparecerá en esta lista en unos minutos.', 'felcore-fel'), 'info');
        } catch (Felcore_Error $e) {
            Felcore_Ajustes::avisar($e->getMessage());
        }
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=' . self::PAGINA));
        exit;
    }

    public static function anulable($d, $pedido)
    {
        return 'issued' === $d->estado && (!$pedido || $pedido->has_status('trash')) && Felcore_Conexion::lista()
            && (bool) $d->sandbox === (bool) Felcore_Conexion::datos()['sandbox'];
    }

    public static function pagina()
    {
        $f = self::filtros();
        $parametros = array('mes' => $f['mes'], 'estado' => $f['estado'], 'tipo' => $f['tipo'], 's' => $f['buscar']);
        $csv = add_query_arg(array(
            'action' => 'felcore_csv', '_wpnonce' => wp_create_nonce('felcore_csv'),
        ) + array_map('rawurlencode', $parametros), admin_url('admin-post.php'));
        printf(
            '<div class="wrap"><h1 class="wp-heading-inline">%s</h1> <a class="page-title-action" href="%s">%s</a><hr class="wp-header-end">',
            esc_html__('Facturas FEL', 'felcore-fel'),
            esc_url($csv),
            esc_html__('Descargar CSV', 'felcore-fel')
        );
        if ('todos' !== $f['mes']) {
            self::resumen($f['mes']);
        }

        $meses = array_unique(array_merge(array(Felcore_Reportes::mes_actual()), Felcore_Reportes::meses()));
        if ('todos' !== $f['mes'] && !in_array($f['mes'], $meses, true)) {
            $meses[] = $f['mes'];
        }
        $etiquetas = array('mes' => __('Mes', 'felcore-fel'), 'estado' => __('Estado', 'felcore-fel'), 'tipo' => __('Tipo de documento', 'felcore-fel'));
        $opciones = array(
            'mes' => array('todos' => __('Todos los meses', 'felcore-fel')) + array_combine($meses, $meses),
            'estado' => array('' => __('Todos los estados', 'felcore-fel')) + Felcore_Documentos::estados(),
            'tipo' => array('' => __('Todos los tipos', 'felcore-fel')) + Felcore_Documentos::tipos(),
        );
        printf('<form method="get"><input type="hidden" name="page" value="%s"><p>', esc_attr(self::PAGINA));
        foreach ($opciones as $campo => $valores) {
            printf('<select name="%s" aria-label="%s">', esc_attr($campo), esc_attr($etiquetas[$campo]));
            foreach ($valores as $valor => $nombre) {
                printf('<option value="%s" %s>%s</option>', esc_attr($valor), selected($f[$campo], $valor, false), esc_html($nombre));
            }
            echo '</select> ';
        }
        printf(
            '<input type="search" name="s" class="regular-text" aria-label="%1$s" placeholder="%1$s" value="%2$s"> ',
            esc_attr__('Pedido, NIT, nombre, serie o autorización', 'felcore-fel'),
            esc_attr($f['buscar'])
        );
        submit_button(__('Filtrar', 'felcore-fel'), 'secondary', '', false);
        echo '</p></form>';

        require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
        $tabla = new class extends WP_List_Table {
            private $pedidos = array();

            public function get_columns()
            {
                return array(
                    'pedido' => esc_html__('Pedido', 'felcore-fel'),
                    'fecha' => esc_html__('Fecha', 'felcore-fel'),
                    'documento' => esc_html__('Documento', 'felcore-fel'),
                    'receptor' => esc_html__('Receptor', 'felcore-fel'),
                    'total' => esc_html__('Total', 'felcore-fel'),
                    'estado' => esc_html__('Estado', 'felcore-fel'),
                    'correo' => esc_html__('Correo', 'felcore-fel'),
                    'pdf' => esc_html__('Archivos', 'felcore-fel'),
                );
            }

            public function preparar($f)
            {
                $limite = 20;
                $this->_column_headers = array($this->get_columns(), array(), array(), 'pedido');
                $this->set_pagination_args(array('total_items' => Felcore_Reportes::contar($f), 'per_page' => $limite));
                $this->items = Felcore_Reportes::lista($f, $limite, ($this->get_pagenum() - 1) * $limite);
                $ids = array_unique(wp_list_pluck($this->items, 'pedido_id'));
                if ($ids) {
                    foreach (wc_get_orders(array('include' => $ids, 'post__in' => $ids, 'limit' => count($ids))) as $pedido) {
                        $this->pedidos[$pedido->get_id()] = $pedido;
                    }
                }
            }

            public function no_items()
            {
                echo esc_html__('No hay documentos FEL que coincidan con los filtros elegidos.', 'felcore-fel');
            }

            protected function column_default($d, $columna)
            {
                switch ($columna) {
                    case 'fecha':
                        return esc_html(Felcore_Reportes::fecha($d->creado));
                    case 'pedido':
                        $pedido = $this->pedidos[$d->pedido_id] ?? null;
                        return $pedido
                            ? sprintf('<a href="%s">#%s</a>', esc_url($pedido->get_edit_order_url()), esc_html($pedido->get_order_number()))
                            : '#' . (int) $d->pedido_id;
                    case 'documento':
                        return esc_html(Felcore_Documentos::nombre($d))
                            . ($d->serie || $d->numero ? '<br>' . esc_html(trim($d->serie . '-' . $d->numero, '-')) : '')
                            . ($d->sandbox ? '<br><strong>' . esc_html__('Prueba', 'felcore-fel') . '</strong>' : '');
                    case 'receptor':
                        return ($d->nombre_receptor ? esc_html($d->nombre_receptor) . '<br>' : '') . esc_html($d->receptor);
                    case 'total':
                        return ('NCRE' === $d->tipo ? '-Q' : 'Q') . esc_html(number_format($d->total / 100, 2));
                    case 'estado':
                        return esc_html(Felcore_Documentos::estados()[$d->estado] ?? $d->estado)
                            . ($d->error ? '<br>' . esc_html($d->error) : '')
                            // La lista de pedidos no incluye los de la papelera.
                            . (Felcore_Facturas::anulable($d, $this->pedidos[$d->pedido_id] ?? null) ? sprintf(
                                '<br><a href="%s" onclick="return confirm(%s)">%s</a>',
                                esc_url(wp_nonce_url(admin_url('admin-post.php?action=felcore_anular&documento=' . (int) $d->id), 'felcore_anular_' . (int) $d->id)),
                                esc_attr(wp_json_encode(__('La anulación en la SAT no se puede deshacer. ¿Continuar?', 'felcore-fel'))),
                                esc_html__('Anular en la SAT', 'felcore-fel')
                            ) : '');
                    case 'correo':
                        return $d->correo_enviado ? esc_html__('Enviado', 'felcore-fel') . '<br>' . esc_html(Felcore_Reportes::fecha($d->correo_enviado)) : '—';
                    case 'pdf':
                        if (!$d->autorizacion) {
                            return '—';
                        }
                        return sprintf(
                            '<a href="%s" target="_blank" rel="noopener">%s</a><br><a href="%s" target="_blank" rel="noopener">%s</a><br><a href="%s">%s</a>',
                            esc_url(Felcore_Panel::url_pdf((int) $d->id, 'ticket')),
                            esc_html__('Ticket 80 mm', 'felcore-fel'),
                            esc_url(Felcore_Panel::url_pdf((int) $d->id, 'carta')),
                            esc_html__('Carta', 'felcore-fel'),
                            esc_url(Felcore_Panel::url_pdf((int) $d->id, 'xml')),
                            esc_html__('XML', 'felcore-fel')
                        );
                }
            }
        };
        $tabla->preparar($f);
        // Al filtrar se vuelve a la primera página. Al escribir un número de página se conservan los filtros.
        printf('<form method="get"><input type="hidden" name="page" value="%s">', esc_attr(self::PAGINA));
        foreach ($parametros as $campo => $valor) {
            printf('<input type="hidden" name="%s" value="%s">', esc_attr($campo), esc_attr($valor));
        }
        $tabla->display();
        echo '</form></div>';
    }

    private static function resumen($mes)
    {
        $r = Felcore_Reportes::resumen($mes);
        $titulo = Felcore_Conexion::datos()['sandbox'] ? __('Resumen de facturas de prueba', 'felcore-fel') : __('Resumen', 'felcore-fel');
        printf('<h2>%s · %s</h2>', esc_html($titulo), esc_html($mes));
        printf(
            '<p><strong>%s</strong> Q%s (%d) · <strong>%s</strong> Q%s (%d) · <strong>%s</strong> Q%s</p>',
            esc_html__('Facturado', 'felcore-fel'),
            esc_html(number_format($r['facturado'] / 100, 2)),
            (int) $r['facturas'],
            esc_html__('Notas de crédito', 'felcore-fel'),
            esc_html(number_format($r['acreditado'] / 100, 2)),
            (int) $r['notas'],
            esc_html__('Neto', 'felcore-fel'),
            esc_html(number_format($r['neto'] / 100, 2))
        );
        printf(
            '<p><strong>%s</strong> %d · <strong>%s</strong> %d · <strong>%s</strong> %d</p>',
            esc_html__('Anuladas', 'felcore-fel'),
            (int) $r['anuladas'],
            esc_html__('Pendientes', 'felcore-fel'),
            (int) $r['pendientes'],
            esc_html__('Con error', 'felcore-fel'),
            (int) $r['errores']
        );
    }
}
