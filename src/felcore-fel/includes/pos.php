<?php
/**
 * Punto de venta web. Cada venta es un pedido normal de WooCommerce, completado, con su factura.
 * El precio, las existencias y el límite de CF los decide el servidor; la pantalla solo los muestra.
 */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.

class Felcore_Pos
{
    const PAGINA = 'felcore-pos';

    const RUTA = 'felcore/v1';

    const ORIGEN = 'felcore-pos';

    const POR_PAGINA = 40;

    public static function iniciar()
    {
        add_action('admin_menu', function () {
            $gancho = add_submenu_page('woocommerce', __('Punto de venta', 'felcore-fel'), __('Punto de venta', 'felcore-fel'), 'edit_shop_orders', self::PAGINA, function () {
                echo '<div id="felcore-pos"></div>';
            }, 2);
            add_action('admin_enqueue_scripts', function ($actual) use ($gancho) {
                if ($actual === $gancho) {
                    self::cargar();
                }
            });
        }, 60);
        add_action('rest_api_init', array(__CLASS__, 'rutas'));
    }

    private static function cargar()
    {
        $archivo = dirname(__DIR__) . '/felcore-fel.php';
        wp_enqueue_style('felcore-pos', plugins_url('assets/pos.css', $archivo), array(), FELCORE_FEL_VERSION);
        wp_enqueue_script('felcore-pos', plugins_url('assets/pos.js', $archivo), array('wp-i18n'), FELCORE_FEL_VERSION, true);
        $categorias = get_terms(array('taxonomy' => 'product_cat', 'hide_empty' => true));
        wp_add_inline_script('felcore-pos', 'window.felcorePos = ' . wp_json_encode(array(
            'api' => rest_url(self::RUTA . '/pos/'),
            'nonce' => wp_create_nonce('wp_rest'),
            // Una caja abierta todo el día necesita renovar el nonce.
            'renovar' => admin_url('admin-ajax.php?action=rest-nonce'),
            'tienda' => html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8'),
            'salir' => admin_url(),
            'ajustes' => Felcore_Ajustes::url(),
            'activa' => (bool) Felcore_Conexion::lista(),
            'sandbox' => (bool) Felcore_Conexion::datos()['sandbox'],
            'moneda_ok' => 'GTQ' === get_woocommerce_currency(),
            'limite_cf' => Felcore_Api::LIMITE_CF,
            'categorias' => array_map(function ($c) {
                return array('id' => $c->term_id, 'nombre' => html_entity_decode($c->name, ENT_QUOTES, 'UTF-8'));
            }, is_array($categorias) ? $categorias : array()),
        ), JSON_HEX_TAG) . ';', 'before');
    }

    public static function rutas()
    {
        foreach (array(
            array('productos', 'GET', 'productos'),
            array('receptor', 'GET', 'receptor'),
            array('ventas', 'GET', 'ultimas'),
            array('ventas', 'POST', 'vender'),
            array('ventas/(?P<id>\d+)', 'GET', 'ver'),
            array('ventas/(?P<id>\d+)/facturar', 'POST', 'facturar'),
        ) as list($ruta, $metodo, $accion)) {
            register_rest_route(self::RUTA, '/pos/' . $ruta, array(
                'methods' => $metodo,
                'permission_callback' => function () {
                    return current_user_can('edit_shop_orders');
                },
                'callback' => function ($r) use ($accion) {
                    try {
                        return rest_ensure_response(self::$accion($r));
                    } catch (Felcore_Error $e) {
                        return new WP_Error('felcore_pos', $e->getMessage(), array('status' => $e->status >= 400 ? $e->status : 422));
                    }
                },
            ));
        }
    }

    private static function productos($r)
    {
        $buscar = sanitize_text_field((string) $r['buscar']);
        $pagina = max(1, (int) $r['pagina']);
        $filtro = array('status' => 'publish', 'type' => array('simple', 'variable'), 'limit' => self::POR_PAGINA, 'page' => $pagina, 'orderby' => 'title', 'order' => 'ASC', 'paginate' => true);
        if ('' !== $buscar) {
            // Busca en nombre y SKU, también de las variaciones; el código de barras se busca exacto.
            $ids = WC_Data_Store::load('product')->search_products($buscar, '', true, false, 200);
            $ids[] = wc_get_product_id_by_global_unique_id($buscar);
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if (!$ids) {
                return array('productos' => array(), 'hay_mas' => false);
            }
            $filtro['include'] = $ids;
            $filtro['type'][] = 'variation';
        }
        $categoria = (int) $r['categoria'] ? get_term((int) $r['categoria'], 'product_cat') : null;
        if ($categoria instanceof WP_Term && '' === $buscar) {
            $filtro['category'] = array($categoria->slug);
        }
        $resultado = wc_get_products($filtro);
        $lista = array();
        foreach ($resultado->products as $producto) {
            $vendibles = $producto->is_type('variable') ? array_filter(array_map('wc_get_product', $producto->get_children())) : array($producto);
            foreach ($vendibles as $p) {
                // Una variación con «cualquier color» exige elegir el atributo; sin precio no se puede vender.
                if ($p->is_purchasable() && 'publish' === $p->get_status() && !($p->is_type('variation') && in_array('', $p->get_variation_attributes(), true))) {
                    $lista[$p->get_id()] = self::producto($p);
                }
            }
        }
        return array('productos' => array_values($lista), 'hay_mas' => $pagina < $resultado->max_num_pages);
    }

    private static function producto($p)
    {
        $imagen = $p->get_image_id() ? wp_get_attachment_image_url($p->get_image_id(), 'woocommerce_thumbnail') : '';
        return array(
            'id' => $p->get_id(),
            'nombre' => html_entity_decode(wp_strip_all_tags($p->get_name()), ENT_QUOTES, 'UTF-8'),
            'sku' => (string) $p->get_sku(),
            'codigo' => (string) $p->get_global_unique_id(),
            'precio' => Felcore_Pedido::centavos(wc_get_price_including_tax($p)),
            'imagen' => $imagen ?: '',
            'existencias' => $p->managing_stock() && !$p->backorders_allowed() ? (int) $p->get_stock_quantity() : null,
            'agotado' => !$p->is_in_stock(),
        );
    }

    private static function receptor($r)
    {
        $nit = Felcore_Comprador::limpiar($r['nit']);
        self::exigir('' === $nit ? __('Escriba un NIT o CUI.', 'felcore-fel') : Felcore_Comprador::revisar($nit));
        return array('nit' => $nit, 'nombre' => Felcore_Conexion::nombre($nit));
    }

    private static function exigir($error, $status = 422)
    {
        if ($error) {
            throw new Felcore_Error($error, $status);
        }
    }

    private static function vender($r)
    {
        global $wpdb;
        $venta = strtolower((string) $r['venta']);
        self::exigir(wp_is_uuid($venta, 4) ? '' : __('Venta no válida.', 'felcore-fel'));
        self::exigir('GTQ' === get_woocommerce_currency() ? '' : __('La moneda de la tienda debe ser el quetzal (GTQ).', 'felcore-fel'));
        // Un doble clic o un reintento por mala conexión no debe crear dos ventas.
        // WooCommerce recorta la clave del pedido a 22 caracteres.
        $clave = 'pos_' . substr(hash('sha256', $venta), 0, 18);
        // Un solo candado por tienda: dos cajas tampoco deben vender la misma última unidad.
        $candado = md5($wpdb->prefix . 'felcore_pos');
        self::exigir('1' === $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 15)', $candado)) ? '' : __('La venta se está guardando. Intente de nuevo.', 'felcore-fel'), 503);
        try {
            $id = wc_get_order_id_by_order_key($clave);
            return self::venta($id ? wc_get_order($id) : self::crear($r, $clave));
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $candado));
        }
    }

    private static function crear($r, $clave)
    {
        $pagos = array('efectivo' => __('Efectivo', 'felcore-fel'), 'tarjeta' => __('Tarjeta', 'felcore-fel'), 'transferencia' => __('Transferencia', 'felcore-fel'));
        $pago = (string) $r['pago'];
        self::exigir(isset($pagos[$pago]) ? '' : __('Elija la forma de pago.', 'felcore-fel'));
        $nit = Felcore_Comprador::limpiar($r['nit']);
        self::exigir(Felcore_Comprador::revisar($nit));

        $cantidades = array();
        foreach (is_array($r['lineas']) ? $r['lineas'] : array() as $linea) {
            $id = (int) ($linea['id'] ?? 0);
            $cantidad = (int) ($linea['cantidad'] ?? 0);
            self::exigir($id && $cantidad > 0 ? '' : __('Hay un producto con una cantidad no válida.', 'felcore-fel'));
            $cantidades[$id] = ($cantidades[$id] ?? 0) + $cantidad;
        }
        self::exigir($cantidades ? '' : __('Agregue al menos un producto.', 'felcore-fel'));
        $lineas = array();
        foreach ($cantidades as $id => $cantidad) {
            $p = wc_get_product($id);
            self::exigir($p && $p->is_purchasable() && 'publish' === $p->get_status() && $p->is_type(array('simple', 'variation')) ? '' : __('Un producto ya no está a la venta. Recargue la página.', 'felcore-fel'), 409);
            /* translators: %s: nombre del producto */
            self::exigir($p->is_in_stock() && $p->has_enough_stock($cantidad) ? '' : sprintf(__('No hay existencias suficientes de "%s".', 'felcore-fel'), $p->get_name()), 409);
            $lineas[] = array($p, $cantidad);
        }

        $pedido = wc_create_order(array('status' => 'pending', 'created_via' => self::ORIGEN));
        if (is_wp_error($pedido)) {
            throw new Felcore_Error($pedido->get_error_message(), 500);
        }
        try {
            foreach ($lineas as $linea) {
                $pedido->add_product($linea[0], $linea[1]);
            }
            // La venta ocurre en la tienda: los impuestos son los de su dirección.
            $base = wc_get_base_location();
            $pedido->set_billing_country($base['country']);
            $pedido->set_billing_state($base['state']);
            $pedido->set_billing_city(WC()->countries->get_base_city());
            $pedido->set_billing_postcode(WC()->countries->get_base_postcode());
            $pedido->set_billing_first_name($nit ? Felcore_Conexion::nombre_guardado($nit) : __('Consumidor final', 'felcore-fel'));
            $pedido->update_meta_data(Felcore_Pedido::NIT, $nit);
            $pedido->set_payment_method('felcore_' . $pago);
            $pedido->set_payment_method_title($pagos[$pago]);
            $pedido->calculate_totals();
            $total = Felcore_Pedido::centavos($pedido->get_total());
            // El cajero cobra lo que vio en pantalla; se tolera el redondeo de impuestos por línea.
            self::exigir(abs($total - (int) $r['total']) <= count($lineas) ? '' : __('Un precio cambió. Recargue los productos y revise el total antes de cobrar.', 'felcore-fel'), 409);
            self::exigir(Felcore_Conexion::lista() ? Felcore_Comprador::revisar_total($nit, $pedido->get_total()) : '');
        } catch (\Throwable $e) {
            $pedido->delete(true);
            throw $e;
        }
        // Sin el correo de «pedido nuevo» por cada venta de mostrador.
        add_filter('woocommerce_email_enabled_new_order', '__return_false');
        // La clave se guarda junto con el estado: encontrarla significa que la venta está completa.
        $pedido->set_order_key($clave);
        $pedido->set_status('completed', __('Venta en el punto de venta.', 'felcore-fel'));
        $pedido->save();
        self::encolar_factura($pedido);
        return $pedido;
    }

    /** En el POS siempre se factura, sin importar cuándo emiten los pedidos de la tienda en línea. */
    private static function encolar_factura($pedido)
    {
        $d = Felcore_Documentos::factura($pedido->get_id());
        if (!Felcore_Conexion::lista() || ($d && 'failed' !== $d->estado)) {
            return;
        }
        try {
            Felcore_Documentos::emitir($pedido);
        } catch (Felcore_Error $e) {
            // Otro proceso la registró primero.
            unset($e);
        }
    }

    private static function facturar($r)
    {
        $pedido = self::pedido($r['id']);
        self::exigir(Felcore_Conexion::lista() ? '' : __('La facturación FEL no está activa.', 'felcore-fel'));
        self::encolar_factura($pedido);
        $d = Felcore_Documentos::factura($pedido->get_id());
        // Sin esperar a la cola: el comprador está enfrente. Si esta solicitud se corta, la cola continúa.
        if ($d && in_array($d->estado, array('pending', 'uncertain'), true)) {
            Felcore_Documentos::procesar($d->id);
        }
        return self::venta($pedido);
    }

    private static function ver($r)
    {
        return self::venta(self::pedido($r['id']));
    }

    private static function ultimas()
    {
        return array('ventas' => array_map(array(__CLASS__, 'venta'), wc_get_orders(array('created_via' => self::ORIGEN, 'status' => array('completed', 'refunded', 'cancelled'), 'limit' => 10, 'orderby' => 'id', 'order' => 'DESC', 'type' => 'shop_order'))));
    }

    private static function pedido($id)
    {
        $pedido = wc_get_order((int) $id);
        self::exigir($pedido instanceof WC_Order && self::ORIGEN === $pedido->get_created_via() ? '' : __('Venta no encontrada.', 'felcore-fel'), 404);
        return $pedido;
    }

    private static function venta($pedido)
    {
        $d = Felcore_Documentos::factura($pedido->get_id());
        return array(
            'id' => $pedido->get_id(),
            'numero' => $pedido->get_order_number(),
            'total' => Felcore_Pedido::centavos($pedido->get_total()),
            'fecha' => $pedido->get_date_created()->date_i18n('d/m/Y H:i'),
            'pago' => $pedido->get_payment_method_title(),
            'url' => $pedido->get_edit_order_url(),
            'factura' => $d ? array(
                'estado' => $d->estado,
                'estado_texto' => Felcore_Documentos::estados()[$d->estado] ?? $d->estado,
                'error' => $d->error,
                'serie' => $d->serie,
                'numero' => $d->numero,
                'autorizacion' => $d->autorizacion,
                'receptor' => $d->receptor,
                'nombre' => $d->nombre_receptor,
                'ticket' => $d->autorizacion ? Felcore_Panel::url_pdf((int) $d->id, 'ticket') : '',
                'carta' => $d->autorizacion ? Felcore_Panel::url_pdf((int) $d->id, 'carta') : '',
            ) : null,
        );
    }
}
