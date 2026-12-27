<?php
/** Pruebas de integración sobre un WordPress real; FELCORE se simula con pre_http_request. Las corre ./probar.sh */

$GLOBALS['fallos'] = 0;
$GLOBALS['cola'] = array();
$GLOBALS['enviadas'] = array();

function comprobar($nombre, $ok)
{
    echo ($ok ? '  ok  ' : 'FALLA ') . $nombre . "\n";
    $GLOBALS['fallos'] += $ok ? 0 : 1;
}

function responder($status, $cuerpo)
{
    $GLOBALS['cola'][] = is_wp_error($cuerpo) ? $cuerpo : array('response' => array('code' => $status, 'message' => ''), 'headers' => array(), 'cookies' => array(), 'body' => is_string($cuerpo) ? $cuerpo : wp_json_encode($cuerpo));
}

add_filter('pre_http_request', function ($previo, $args, $url) {
    if (0 !== strpos($url, FELCORE_FEL_URL)) {
        return new WP_Error('http_request_not_executed', 'Sin red en pruebas');
    }
    $GLOBALS['enviadas'][] = array('url' => substr($url, strlen(FELCORE_FEL_URL)), 'metodo' => $args['method'], 'clave' => $args['headers']['Idempotency-Key'] ?? '', 'auth' => $args['headers']['Authorization'] ?? '', 'datos' => json_decode($args['body'] ?? '', true));
    if (!$GLOBALS['cola']) {
        throw new RuntimeException('Llamada inesperada: ' . $url);
    }
    return array_shift($GLOBALS['cola']);
}, 1, 3);

function pedido($lineas, $nit = '', $extra = null)
{
    $p = wc_create_order();
    foreach ($lineas as $l) {
        list($nombre, $cantidad, $subtotal, $total) = $l;
        $i = new WC_Order_Item_Product();
        $i->set_props(array('name' => $nombre, 'quantity' => $cantidad, 'subtotal' => $subtotal, 'total' => $total));
        $p->add_item($i);
    }
    if ($extra) {
        $extra($p);
    }
    $p->update_meta_data('_felcore_nit', $nit);
    $p->set_payment_method('bacs');
    $p->calculate_totals(false);
    $p->save();
    return $p;
}

function error_de($f)
{
    try {
        $f();
    } catch (Felcore_Error $e) {
        return $e->getMessage();
    }
    return '';
}

function ultimo($p)
{
    $d = Felcore_Documentos::del_pedido($p->get_id());
    return $d ? $d[0] : null;
}

function emitido($uuid = 'AAAAAAAA-BBBB-4CCC-8DDD-EEEEEEEEEEEE')
{
    return array('success' => true, 'data' => array('estado' => 'succeeded', 'documento' => array('numero_autorizacion' => $uuid, 'serie' => 'A', 'numero' => '1', 'tipo_dte' => 'FACT')));
}

function envejecer($p, $minutos)
{
    global $wpdb;
    $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}felcore_documentos SET estado_desde = %s WHERE pedido_id = %d", gmdate('Y-m-d H:i:s', time() - $minutos * 60), $p->get_id()));
}

global $wpdb, $enviadas;
$wpdb->query("TRUNCATE {$wpdb->prefix}felcore_documentos");
update_option('woocommerce_currency', 'GTQ');
delete_option('felcore_conexion');
$ajustes = array('activa' => true, 'momento' => 'pago', 'establecimiento' => 1);
update_option('felcore_ajustes', $ajustes);

echo "NIT\n";
comprobar('dígito verificador', Felcore_Api::numero_valido('16693949') && !Felcore_Api::numero_valido('16693948') && Felcore_Api::numero_valido('1234567890123'));
comprobar('normaliza guiones y C/F', '16693949' === Felcore_Api::normalizar(' 1669394-9') && 'CF' === Felcore_Api::normalizar('c/f'));
comprobar('CF por Q2,499.99 sí; por Q2,500.00 no', array('nit_receptor' => 'CF') === Felcore_Api::receptor('', 249999) && error_de(function () { Felcore_Api::receptor('CF', 250000); }));

echo "Conexión\n";
responder(200, array('success' => true, 'data' => array('access_token' => 'CUENTA')));
responder(200, array('success' => true, 'data' => array('clientes' => array(array('id' => 7, 'nombre' => 'Emisor', 'nit' => '16693949')), 'total' => 1)));
Felcore_Conexion::entrar('a@example.com', 'secreta');
comprobar('sesión temporal cifrada y sin contraseña', false === strpos(serialize(Felcore_Conexion::cuenta()), 'CUENTA') && false === strpos(serialize(Felcore_Conexion::cuenta()), 'secreta'));
responder(201, array('success' => true, 'data' => array('access_token' => 'TIENDA')));
responder(204, '');
responder(200, array('success' => true, 'data' => array('cliente' => array('id' => 7, 'nombre' => 'Emisor', 'nit' => '16693949'), 'establecimientos' => array(array('numero' => 3, 'name' => 'Central')), 'plan' => array('nombre' => 'MINI', 'solicitudes_disponibles' => 63), 'url_planes' => 'https://example.com')));
Felcore_Conexion::elegir(7);
comprobar('token de tienda cifrado', false === strpos(serialize(get_option('felcore_conexion')), 'TIENDA'));
comprobar('revoca el token de la cuenta', in_array(array('DELETE', 'Bearer CUENTA'), array_map(function ($e) { return array($e['metodo'], $e['auth']); }, $enviadas), true));
comprobar('usa un establecimiento existente', 3 === (int) Felcore_Conexion::ajustes()['establecimiento']);

echo "Detalle\n";
$p = pedido(array(array('Camisa &amp; más', 3, 100, 90)), '16693949', function ($p) {
    $e = new WC_Order_Item_Shipping();
    $e->set_props(array('method_title' => 'Envío', 'total' => 25));
    $p->add_item($e);
});
$c = Felcore_Pedido::cuerpo($p);
comprobar('descuento, envío como servicio y texto limpio', 10.0 === $c['items'][0]['descuento'] && 33.333333 === $c['items'][0]['precio'] && 'Camisa & más' === $c['items'][0]['descripcion'] && 'S' === $c['items'][1]['tipo']);
$suma = 0;
foreach ($c['items'] as $i) {
    $suma += $i['cantidad'] * $i['precio'] - $i['descuento'];
}
comprobar('el detalle suma el total', abs($suma - (float) $p->get_total()) < 0.005);
$p = pedido(array(array('Libro', 1, 100, 100)), '', function ($p) {
    foreach ($p->get_items() as $i) {
        $i->set_taxes(array('total' => array(1 => 12), 'subtotal' => array(1 => 12)));
    }
});
$p->set_cart_tax(12);
$p->set_total(112);
comprobar('suma el IVA no incluido', 112.0 === Felcore_Pedido::cuerpo($p)['items'][0]['precio']);
$p->set_total(120);
comprobar('no emite si no cuadra', (bool) error_de(function () use ($p) { Felcore_Pedido::cuerpo($p); }));
$p = pedido(array(array('Libro', 1, 100, 100)));
$p->set_currency('USD');
comprobar('no emite en otra moneda', false !== strpos(error_de(function () use ($p) { Felcore_Pedido::cuerpo($p); }), 'USD'));

echo "Emisión\n";
$p = pedido(array(array('Libro', 1, 100, 100)), '16693949');
$p->update_status('processing');
comprobar('pagar encola la factura', 'pending' === ultimo($p)->estado && as_has_scheduled_action('felcore_procesar', array((int) ultimo($p)->id)));
$p->update_status('completed');
comprobar('el segundo evento no crea otra', 1 === count(Felcore_Documentos::del_pedido($p->get_id())));
responder(201, emitido());
$antes = count($enviadas);
Felcore_Documentos::procesar(ultimo($p)->id);
Felcore_Documentos::procesar(ultimo($p)->id);
comprobar('se emite una sola vez', 'issued' === ultimo($p)->estado && $antes + 1 === count($enviadas) && 'pedido:' . $p->get_id() . ':0' === end($enviadas)['datos']['external_id']);
comprobar('no se puede emitir otra vigente', (bool) error_de(function () use ($p) { Felcore_Documentos::emitir($p); }));

$cod = pedido(array(array('Libro', 1, 100, 100)));
$cod->set_payment_method('cod');
$cod->save();
$cod->update_status('processing');
$sin = ultimo($cod);
$cod->update_status('completed');
comprobar('contra entrega factura al completarse', null === $sin && ultimo($cod));

echo "Resultados dudosos\n";
$q = pedido(array(array('Libro', 1, 50, 50)));
Felcore_Documentos::emitir($q);
$clave = ultimo($q)->clave;
responder(0, new WP_Error('http_request_failed', 'cURL error 28: Operation timed out'));
Felcore_Documentos::procesar(ultimo($q)->id);
comprobar('tiempo agotado queda por verificar', 'uncertain' === ultimo($q)->estado);
responder(202, array('success' => true, 'data' => array('estado' => 'uncertain')));
Felcore_Documentos::procesar(ultimo($q)->id);
comprobar('verificar consulta, no emite', 'uncertain' === ultimo($q)->estado && 'GET' === end($enviadas)['metodo']);
responder(404, array('success' => false, 'error' => array('code' => 'not_found', 'message' => 'x')));
Felcore_Documentos::procesar(ultimo($q)->id);
comprobar('no recibida: reenvía con la misma clave', 'pending' === ultimo($q)->estado && $clave === ultimo($q)->clave);
responder(422, array('success' => false, 'error' => array('code' => 'fel_rejected', 'message' => 'NIT inválido')));
Felcore_Documentos::procesar(ultimo($q)->id);
comprobar('rechazo queda en error con el motivo', 'failed' === ultimo($q)->estado && false !== strpos(ultimo($q)->error, 'NIT inválido'));
Felcore_Documentos::emitir($q);
comprobar('corregir usa otra clave y el mismo documento', $clave !== ultimo($q)->clave && 1 === count(Felcore_Documentos::del_pedido($q->get_id())));
$wpdb->query("UPDATE {$wpdb->prefix}felcore_documentos SET estado = 'processing' WHERE pedido_id = " . $q->get_id());
envejecer($q, 11);
Felcore_Documentos::revisar();
comprobar('una emisión interrumpida pasa a verificación', 'uncertain' === ultimo($q)->estado);

echo "Anulación\n";
comprobar('exige motivo', (bool) error_de(function () use ($p) { Felcore_Documentos::anular(ultimo($p)->id, ' '); }));
Felcore_Documentos::anular(ultimo($p)->id, 'Error en datos');
responder(202, array('success' => true, 'data' => array('estado' => 'uncertain')));
Felcore_Documentos::procesar(ultimo($p)->id);
comprobar('sin confirmación sigue anulando', 'annulling' === ultimo($p)->estado);
responder(200, array('success' => true, 'data' => array('estado' => 'succeeded')));
Felcore_Documentos::procesar(ultimo($p)->id);
comprobar('confirmada queda anulada', 'annulled' === ultimo($p)->estado);
$p->update_status('processing');
comprobar('tras anular no refactura sola', 1 === count(Felcore_Documentos::del_pedido($p->get_id())));
Felcore_Documentos::emitir($p);
comprobar('la nueva factura usa el siguiente número', 2 === count(Felcore_Documentos::del_pedido($p->get_id())) && 1 === (int) ultimo($p)->seq);

echo "Copia de la tienda\n";
$otro = function () { return 'https://copia.example.com'; };
add_filter('home_url', $otro);
$antes = count($enviadas);
Felcore_Documentos::procesar(ultimo($p)->id);
comprobar('en otro dominio no emite', $antes === count($enviadas) && !Felcore_Conexion::lista());
remove_filter('home_url', $otro);

echo "Conexión por token\n";
delete_option('felcore_conexion');
responder(200, array('success' => true, 'data' => array('nombre' => 'CF')));
Felcore_Conexion::usar_token('PRUEBA', '16693949', true);
$t = pedido(array(array('Libro', 1, 75, 75)));
Felcore_Documentos::emitir($t);
responder(504, array('success' => false));
Felcore_Documentos::procesar(ultimo($t)->id);
$antes = count($enviadas);
Felcore_Documentos::procesar(ultimo($t)->id);
comprobar('espera 15 minutos antes de buscar', 'uncertain' === ultimo($t)->estado && $antes === count($enviadas));
envejecer($t, 16);
responder(200, array('success' => true, 'completo' => false, 'data' => array()));
Felcore_Documentos::procesar(ultimo($t)->id);
comprobar('lista incompleta: no reintenta', 'uncertain' === ultimo($t)->estado);
responder(200, array('success' => true, 'completo' => true, 'data' => array(array('numero_autorizacion' => 'X-1', 'monto' => 75))));
Felcore_Documentos::procesar(ultimo($t)->id);
comprobar('factura parecida: decide una persona', 'uncertain' === ultimo($t)->estado && false !== strpos(ultimo($t)->error, 'X-1'));
responder(200, array('success' => true, 'completo' => true, 'data' => array()));
Felcore_Documentos::procesar(ultimo($t)->id);
comprobar('lista completa sin coincidencias: reintenta', 'pending' === ultimo($t)->estado);
responder(200, array('success' => true, 'data' => array('numero_autorizacion' => 'bbb', 'serie' => 'B', 'numero_documento' => '2')));
Felcore_Documentos::procesar(ultimo($t)->id);
comprobar('emite en modo de prueba', 'issued' === ultimo($t)->estado && 1 === (int) ultimo($t)->sandbox);

foreach (array(array(522, array()), array(408, array()), array(200, '<html>proxy</html>')) as $caso) {
    $x = pedido(array(array('Libro', 1, 20, 20)));
    Felcore_Documentos::emitir($x);
    responder($caso[0], $caso[1]);
    Felcore_Documentos::procesar(ultimo($x)->id);
    comprobar('HTTP ' . $caso[0] . ' de un proxy queda por verificar', 'uncertain' === ultimo($x)->estado);
}
envejecer($x, 16);
responder(200, array('success' => true, 'completo' => true, 'data' => array(array('numero_autorizacion' => 'X-2', 'monto' => 20.01))));
Felcore_Documentos::procesar(ultimo($x)->id);
comprobar('un centavo de diferencia cuenta como parecida', 'uncertain' === ultimo($x)->estado);
comprobar('no se desconecta con facturas abiertas', (bool) error_de(function () { Felcore_Conexion::desconectar(); }));
Felcore_Documentos::anular(ultimo($t)->id, 'Prueba');
responder(200, '<html>proxy</html>');
Felcore_Documentos::procesar(ultimo($t)->id);
$antes = count($enviadas);
Felcore_Documentos::procesar(ultimo($t)->id);
comprobar('anulación por token: una respuesta ilegible no la confirma ni la repite', 'annulling' === ultimo($t)->estado && $antes === count($enviadas));
envejecer($t, 11);
Felcore_Documentos::procesar(ultimo($t)->id);
comprobar('sin respuesta en 10 minutos vuelve a emitida con aviso', 'issued' === ultimo($t)->estado && ultimo($t)->error);

echo "Panel\n";
wp_set_current_user(1);
$v = pedido(array(array('Mesa', 1, 3000, 3000)));
$_POST = array('felcore_accion' => 'emitir', 'felcore_nit' => '');
Felcore_Panel::guardar($v->get_id());
$sin_nonce = ultimo($v);
$_POST['felcore_nonce'] = wp_create_nonce('felcore_panel');
Felcore_Panel::guardar($v->get_id());
comprobar('exige nonce y avisa por qué no se factura', null === $sin_nonce && 'failed' === ultimo($v)->estado && get_transient('felcore_aviso_1'));
$_POST['felcore_nit'] = '1669394-9';
Felcore_Panel::guardar($v->get_id());
comprobar('con NIT se corrige y se encola', 'pending' === ultimo($v)->estado && '16693949' === ultimo($v)->receptor);
$_POST = array();

echo "Checkout\n";
Felcore_Comprador::iniciar();
$tienda = new WC_Product_Simple();
$tienda->set_props(array('name' => 'Mesa', 'regular_price' => '2500', 'status' => 'publish', 'virtual' => true));
$tienda->save();
update_option('woocommerce_bacs_settings', array('enabled' => 'yes'));
WC()->payment_gateways()->init();
wc_load_cart();
add_filter('woocommerce_store_api_disable_nonce_check', '__return_true');
$comprar = function ($nit) use ($tienda) {
    WC()->cart->empty_cart();
    WC()->cart->add_to_cart($tienda->get_id());
    $r = new WP_REST_Request('POST', '/wc/store/v1/checkout');
    $r->set_header('Content-Type', 'application/json');
    $r->set_body(wp_json_encode(array('billing_address' => array('first_name' => 'Ana', 'last_name' => 'Paz', 'address_1' => 'Zona 1', 'city' => 'Guatemala', 'state' => 'GT-GU', 'postcode' => '01001', 'country' => 'GT', 'email' => 'ana@example.com', 'phone' => '55555555'), 'payment_method' => 'bacs', 'additional_fields' => array('felcore-fel/nit' => $nit))));
    return rest_do_request($r);
};
$r = $comprar('');
comprobar('bloques: CF desde Q2,500 se rechaza', 400 === $r->get_status() && 'felcore_nit' === ($r->get_data()['code'] ?? ''));
comprobar('bloques: NIT inválido se rechaza', 400 === $comprar('123')->get_status());
$r = $comprar('1669394-9');
$creado = wc_get_order($r->get_data()['order_id'] ?? 0);
comprobar('bloques: guarda el NIT en el pedido', 200 === $r->get_status() && $creado && '16693949' === $creado->get_meta('_felcore_nit'));
if (200 !== $r->get_status()) {
    echo wp_json_encode($r->get_data()) . "\n";
}
WC()->cart->empty_cart();
WC()->cart->add_to_cart($tienda->get_id());
WC()->cart->calculate_totals();
$errores = new WP_Error();
do_action('woocommerce_after_checkout_validation', array('billing_nit' => ''), $errores);
comprobar('clásico: CF desde Q2,500 se rechaza', $errores->has_errors());
$errores = new WP_Error();
do_action('woocommerce_after_checkout_validation', array('billing_nit' => '16693949'), $errores);
comprobar('clásico: acepta un NIT válido', !$errores->has_errors());

echo "Pantallas\n";
wp_set_current_user(1);
require_once ABSPATH . 'wp-admin/includes/admin.php';
ob_start();
Felcore_Ajustes::pagina();
Felcore_Panel::mostrar($t);
$html = ob_get_clean();
comprobar('ajustes y panel sin exponer el token', false !== strpos($html, 'felcore_activa') && false !== strpos($html, 'Anular factura') && false === strpos($html, 'PRUEBA'));
comprobar('no quedaron respuestas sin usar', !$GLOBALS['cola']);

echo $GLOBALS['fallos'] ? "\n{$GLOBALS['fallos']} fallas\n" : "\nTodo bien\n";
exit($GLOBALS['fallos'] ? 1 : 0);
