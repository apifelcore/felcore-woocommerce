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

function dte($tipo = 'FACT', $lineas = 2)
{
    $items = '';
    for ($i = 1; $i <= $lineas; $i++) {
        $items .= '<dte:Item BienOServicio="B" NumeroLinea="' . $i . '"><dte:Cantidad>2.00</dte:Cantidad><dte:Descripcion>Camisa de algodón talla M &amp; cuello redondo ' . $i . '</dte:Descripcion><dte:Total>1250.5</dte:Total></dte:Item>';
    }
    $nota = 'NCRE' === $tipo ? '<dte:Complementos><dte:Complemento><cno:ReferenciasNota xmlns:cno="http://www.sat.gob.gt/face2/ComplementoReferenciaNota/0.1.0" NumeroAutorizacionDocumentoOrigen="AAAAAAAA-BBBB-4CCC-8DDD-EEEEEEEEEEEE"/></dte:Complemento></dte:Complementos>' : '';
    return '<?xml version="1.0" encoding="UTF-8"?><dte:GTDocumento xmlns:dte="http://www.sat.gob.gt/dte/fel/0.2.0" Version="0.1"><dte:SAT ClaseDocumento="dte"><dte:DTE ID="DatosCertificados"><dte:DatosEmision ID="DatosEmision"><dte:DatosGenerales CodigoMoneda="GTQ" FechaHoraEmision="2026-12-26T10:15:00-06:00" Tipo="' . $tipo . '"/><dte:Emisor CodigoEstablecimiento="1" NITEmisor="16693949" NombreComercial="Tienda Ñandú" NombreEmisor="COMERCIAL DE PRUEBA, SOCIEDAD ANÓNIMA"><dte:DireccionEmisor><dte:Direccion>6a. avenida 1-20 zona 1, Guatemala</dte:Direccion></dte:DireccionEmisor></dte:Emisor><dte:Receptor IDReceptor="16693949" NombreReceptor="PÉREZ LÓPEZ, ANA"/><dte:Frases><dte:Frase CodigoEscenario="1" TipoFrase="1"/></dte:Frases><dte:Items>' . $items . '</dte:Items><dte:Totales><dte:TotalImpuestos><dte:TotalImpuesto NombreCorto="IVA" TotalMontoImpuesto="267.96"/></dte:TotalImpuestos><dte:GranTotal>2501</dte:GranTotal></dte:Totales>' . $nota . '</dte:DatosEmision><dte:Certificacion><dte:NITCertificador>16693949</dte:NITCertificador><dte:NombreCertificador>Superintendencia de Administracion Tributaria</dte:NombreCertificador><dte:NumeroAutorizacion Numero="123456789" Serie="AAAAAAAA">AAAAAAAA-BBBB-4CCC-8DDD-EEEEEEEEEEEE</dte:NumeroAutorizacion><dte:FechaHoraCertificacion>2026-12-26T10:15:02-06:00</dte:FechaHoraCertificacion></dte:Certificacion></dte:DTE></dte:SAT></dte:GTDocumento>';
}

function envejecer($p, $minutos)
{
    global $wpdb;
    $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}felcore_documentos SET estado_desde = %s WHERE pedido_id = %d", gmdate('Y-m-d H:i:s', time() - $minutos * 60), $p->get_id()));
}

global $wpdb, $enviadas;
Felcore_Documentos::instalar();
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
foreach (array(true, false) as $marcada) {
    responder(200, array('success' => true, 'data' => array('nombre' => 'X')) + ($marcada ? array() : array('sandbox' => true)));
    comprobar('rechaza un token ' . ($marcada ? 'real marcado como de pruebas' : 'de pruebas sin marcar'), '' !== error_de(function () use ($marcada) { Felcore_Conexion::usar_token('T', '16693949', $marcada); }) && !get_option('felcore_conexion'));
}
responder(200, array('success' => true, 'sandbox' => true, 'data' => array('nombre' => 'CF')));
responder(200, array('success' => true, 'data' => array('establecimientos' => array(array('numero' => 1, 'nombre' => 'Central', 'direccion' => 'Ciudad')))));
Felcore_Conexion::usar_token('PRUEBA', '16693949', true);
comprobar('guarda los nombres de los establecimientos', array(1 => 'Central') === Felcore_Conexion::datos()['establecimientos']);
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
$wpdb->query("DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = 'felcore_procesar'");
Felcore_Documentos::revisar();
comprobar('y no gasta más consultas por su cuenta', !as_has_scheduled_action('felcore_procesar', array((int) ultimo($t)->id)));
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

echo "Reembolsos\n";
delete_option('felcore_conexion');
update_option('felcore_ajustes', $ajustes);
$cuenta = function ($disponibles = 60) {
    return array('success' => true, 'data' => array('cliente' => array('id' => 7, 'nombre' => 'Emisor', 'nit' => '16693949'), 'establecimientos' => array(array('numero' => 1, 'name' => 'Central')), 'plan' => array('nombre' => 'MINI', 'solicitudes_disponibles' => $disponibles)));
};
responder(200, array('success' => true, 'data' => array('access_token' => 'CUENTA')));
responder(200, array('success' => true, 'data' => array('clientes' => array(array('id' => 7, 'nombre' => 'Emisor', 'nit' => '16693949')), 'total' => 1)));
Felcore_Conexion::entrar('a@example.com', 'secreta');
responder(201, array('success' => true, 'data' => array('access_token' => 'TIENDA')));
responder(204, '');
responder(200, $cuenta());
Felcore_Conexion::elegir(7);

function certificado($tipo = 'FACT')
{
    $r = emitido(strtoupper(wp_generate_uuid4()));
    $r['data']['documento']['tipo_dte'] = $tipo;
    $r['data']['documento']['fecha_emision'] = '2026-12-26T10:00:00.000Z';
    return $r;
}

function facturado($lineas, $nit = '16693949', $tipo = 'FACT', $extra = null)
{
    $p = pedido($lineas, $nit, $extra);
    Felcore_Documentos::emitir($p);
    responder(201, certificado($tipo));
    Felcore_Documentos::procesar(ultimo($p)->id);
    $p->set_status('processing');
    $p->save();
    return wc_get_order($p->get_id());
}

function reembolsar($p, $monto, $cantidad = null, $motivo = '')
{
    $lineas = array();
    if (null !== $cantidad) {
        $lineas[current($p->get_items())->get_id()] = array('qty' => $cantidad, 'refund_total' => $monto);
    }
    $r = wc_create_refund(array('order_id' => $p->get_id(), 'amount' => $monto, 'line_items' => $lineas, 'reason' => $motivo));
    if (is_wp_error($r)) {
        throw new RuntimeException($r->get_error_message());
    }
    return $r;
}

function cuadrar($p)
{
    Felcore_Cuadre::automatico($p->get_id());
    return ultimo($p);
}

function confirmar($p, $respuesta)
{
    responder(200, $respuesta);
    Felcore_Documentos::procesar(ultimo_en_curso($p)->id);
}

function ultimo_en_curso($p)
{
    foreach (Felcore_Documentos::del_pedido($p->get_id()) as $d) {
        if (in_array($d->estado, Felcore_Documentos::EN_CURSO, true)) {
            return $d;
        }
    }
    throw new RuntimeException('Sin documento en curso');
}

function estados($p)
{
    return implode(' ', array_map(function ($d) { return $d->tipo . ':' . $d->estado; }, array_reverse(Felcore_Documentos::del_pedido($p->get_id()))));
}

$anulado = array('success' => true, 'data' => array('estado' => 'succeeded'));
$suma_items = function ($items) {
    return round(array_sum(array_map(function ($i) { return $i['cantidad'] * $i['precio'] - ($i['descuento'] ?? 0); }, $items)), 2);
};

$n = facturado(array(array('Camisa', 3, 300, 270), array('Gorra', 1, 50, 50)));
$factura = ultimo($n);
$r1 = reembolsar($n, 90, 1, 'Talla');
comprobar('un reembolso programa el cuadre', as_has_scheduled_action('felcore_cuadrar', array($n->get_id())));
$nota = cuadrar($n);
$c = json_decode($nota->cuerpo, true);
comprobar('NIT: nota de crédito ligada a la factura', 'NCRE' === $nota->tipo && 'pending' === $nota->estado && 9000 === (int) $nota->total && $factura->autorizacion === $c['referencia']['numero_autorizacion'] && '2026-12-26' === $c['referencia']['fecha_emision'] && '16693949' === $c['nit_receptor']);
comprobar('la nota detalla lo devuelto', array(array('cantidad' => 1, 'descripcion' => 'Camisa', 'precio' => 90, 'tipo' => 'B')) == $c['items'] && false !== strpos($c['referencia']['motivo_ajuste'], 'Talla'));
cuadrar($n);
comprobar('repetir el evento no duplica la nota', 'FACT:issued NCRE:pending' === estados($n));
confirmar($n, certificado('NCRE'));
comprobar('la nota se envía como NCRE con su propio número', 'NCRE' === end($enviadas)['datos']['tipo_dte'] && 'pedido:' . $n->get_id() . ':1' === end($enviadas)['datos']['external_id'] && 'FACT:issued NCRE:issued' === estados($n));
cuadrar($n);
comprobar('con la nota emitida queda cuadrado', 'FACT:issued NCRE:issued' === estados($n) && '' === Felcore_Cuadre::pendiente(wc_get_order($n->get_id())));
comprobar('no anula la factura con una nota vigente', (bool) error_de(function () use ($factura) { Felcore_Documentos::anular($factura->id, 'x'); }));

reembolsar(wc_get_order($n->get_id()), 10);
$nota = cuadrar($n);
$c = json_decode($nota->cuerpo, true);
comprobar('reembolso solo con monto: una línea por el monto', 1 === count($c['items']) && 10.0 === (float) $c['items'][0]['precio']);
confirmar($n, array('success' => true, 'data' => array('estado' => 'failed'), 'error' => array('message' => 'Rechazada')));
cuadrar($n);
comprobar('una nota rechazada no se repite sola', 'FACT:issued NCRE:issued NCRE:failed' === estados($n) && Felcore_Cuadre::pendiente(wc_get_order($n->get_id())));
$clave = ultimo($n)->clave;
Felcore_Cuadre::ejecutar($n->get_id(), true);
comprobar('a mano se reintenta en el mismo documento con otra clave', 'FACT:issued NCRE:issued NCRE:pending' === estados($n) && $clave !== ultimo($n)->clave);
confirmar($n, certificado('NCRE'));

wc_get_order($n->get_id())->update_status('cancelled');
$secuencia = array();
for ($i = 0; $i < 3; $i++) {
    cuadrar($n);
    $secuencia[] = ultimo_en_curso($n)->tipo;
    confirmar($n, $anulado);
}
cuadrar($n);
comprobar('cancelar anula las notas y después la factura', array('NCRE', 'NCRE', 'FACT') === $secuencia && 'FACT:annulled NCRE:annulled NCRE:annulled' === estados($n));

$n = facturado(array(array('Camisa', 1, 100, 100)));
Felcore_Documentos::anular(ultimo($n)->id, 'x', 'emitir');
responder(422, array('success' => false, 'data' => array('estado' => 'failed'), 'error' => array('code' => 'annulment_rejected', 'message' => 'SAT rechazó la anulación.')));
Felcore_Documentos::procesar(ultimo($n)->id);
comprobar('anulación rechazada: sigue emitida y no se repite', 'FACT:issued' === estados($n));
Felcore_Documentos::anular(ultimo($n)->id, 'x', 'emitir');
confirmar($n, $anulado);
$wpdb->query("UPDATE {$wpdb->prefix}felcore_documentos SET sandbox = 1 WHERE pedido_id = " . $n->get_id());
cuadrar($n);
comprobar('una factura de prueba no se reemite con la conexión real', 'FACT:annulled' === estados($n));

$n = facturado(array(array('Camisa', 2, 200, 200)));
$r = reembolsar($n, 100, 1);
cuadrar($n);
confirmar($n, certificado('NCRE'));
wc_get_order($r->get_id())->delete(true);
do_action('woocommerce_refund_deleted', $r->get_id(), $n->get_id());
wp_cache_flush();
cuadrar($n);
confirmar($n, $anulado);
cuadrar($n);
comprobar('eliminar el reembolso anula solo su nota', 'FACT:issued NCRE:annulled' === estados($n));

$n = facturado(array(array('Camisa', 1, 100, 100)));
reembolsar($n, 100, 1);
cuadrar($n);
comprobar('reembolso total anula, sin nota', 'FACT:annulling' === estados($n));
confirmar($n, $anulado);
cuadrar($n);
comprobar('y no vuelve a facturar', 'FACT:annulled' === estados($n));

foreach (array(array('', 'FACT', 'CF'), array('16693949', 'FPEQ', 'pequeño contribuyente')) as $caso) {
    $n = facturado(array(array('Camisa', 3, 300, 270), array('Gorra', 1, 50, 50)), $caso[0], $caso[1]);
    reembolsar($n, 90, 1);
    responder(200, $cuenta());
    cuadrar($n);
    $antes = estados($n);
    confirmar($n, $anulado);
    cuadrar($n);
    $c = json_decode(ultimo($n)->cuerpo, true);
    comprobar($caso[2] . ': anula y emite por lo que queda', 'FACT:annulling' === $antes && 'FACT:annulled FACT:pending' === estados($n) && 23000 === (int) ultimo($n)->total && 230.0 === $suma_items($c['items']) && 2 === $c['items'][0]['cantidad'] && 20.0 === (float) $c['items'][0]['descuento']);
    confirmar($n, certificado($caso[1]));
    cuadrar($n);
    comprobar($caso[2] . ': queda cuadrado', 'FACT:annulled FACT:issued' === estados($n));
}

$n = facturado(array(array('Camisa', 3, 100, 100), array('Gorra', 1, 33.33, 33.33)), '');
reembolsar($n, 10.01);
responder(200, $cuenta(1));
cuadrar($n);
comprobar('sin saldo para anular y emitir no toca la factura', 'FACT:issued' === estados($n));
responder(200, $cuenta());
cuadrar($n);
confirmar($n, $anulado);
$wpdb->query("DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = 'felcore_cuadrar'");
Felcore_Documentos::revisar();
comprobar('la revisión periódica retoma la emisión pendiente', as_has_scheduled_action('felcore_cuadrar', array($n->get_id())));
cuadrar($n);
$c = json_decode(ultimo($n)->cuerpo, true);
comprobar('un monto sin detalle se reparte como descuento exacto', 123.32 === $suma_items($c['items']) && 12332 === (int) ultimo($n)->total);
wc_get_order($n->get_id())->update_status('cancelled');
$antes = count($enviadas);
cuadrar($n);
comprobar('cancelar antes de emitir descarta la factura en cola', 'FACT:annulled FACT:failed' === estados($n) && $antes === count($enviadas));

$n = pedido(array(array('Camisa', 2, 200, 200)), '16693949');
Felcore_Documentos::emitir($n);
reembolsar($n, 100, 1);
cuadrar($n);
$antes = estados($n);
confirmar($n, certificado());
cuadrar($n);
comprobar('reembolso mientras se emite: espera y después hace la nota', 'FACT:pending' === $antes && 'FACT:issued NCRE:pending' === estados($n));
$wpdb->query("UPDATE {$wpdb->prefix}felcore_documentos SET estado = 'annulled' WHERE tipo = 'FACT' AND pedido_id = " . $n->get_id());
$antes = count($enviadas);
Felcore_Documentos::procesar(ultimo($n)->id);
comprobar('no envía una nota de una factura anulada', 'failed' === ultimo($n)->estado && $antes === count($enviadas));

echo "Estados y acciones del pedido\n";
Felcore_Panel::iniciar(); // Solo se carga en el administrador.
foreach (array('refunded', 'failed') as $estado) {
    $n = facturado(array(array('Camisa', 1, 100, 100)));
    wc_get_order($n->get_id())->update_status($estado);
    $programado = as_has_scheduled_action('felcore_cuadrar', array($n->get_id()));
    cuadrar($n);
    confirmar($n, $anulado);
    comprobar("$estado anula la factura", $programado && 'FACT:annulled' === estados($n));
}
update_option('felcore_ajustes', array('momento' => 'crear') + $ajustes);
$n = facturado(array(array('Camisa', 1, 100, 100)));
wc_get_order($n->get_id())->update_status('failed');
cuadrar($n);
comprobar('al facturar al crear, un pago fallido no anula', 'FACT:issued' === estados($n));
update_option('felcore_ajustes', $ajustes);
wp_set_current_user(1);
$n = pedido(array(array('Camisa', 1, 100, 100)));
$menu = array_keys(apply_filters('woocommerce_order_actions', array(), $n));
$_POST = array('felcore_nonce' => wp_create_nonce('felcore_panel'), 'wc_order_action' => 'felcore_emitir', 'felcore_nit' => '16693949');
Felcore_Panel::guardar($n->get_id());
comprobar('el menú emite con el NIT del panel', array('felcore_emitir') === $menu && 'FACT:pending' === estados($n) && '16693949' === ultimo($n)->receptor);
confirmar($n, certificado());
$menu = apply_filters('woocommerce_order_actions', array(), $n);
$_POST = array('felcore_nonce' => wp_create_nonce('felcore_panel'), 'wc_order_action' => 'felcore_anular', 'felcore_motivo' => '');
Felcore_Panel::guardar($n->get_id());
comprobar('el menú anula con un motivo', isset($menu['felcore_anular']) && !isset($menu['felcore_emitir']) && 'FACT:annulling' === estados($n) && '' !== ultimo($n)->motivo_anulacion);
confirmar($n, $anulado);
$_POST = array();
$n = facturado(array(array('Camisa', 1, 100, 100)));
$abierto = Felcore_Facturas::anulable(ultimo($n), wc_get_order($n->get_id()));
delete_transient('felcore_aviso_1');
wc_get_order($n->get_id())->delete(false);
$aviso = get_transient('felcore_aviso_1');
comprobar('la papelera avisa y no anula', !$abierto && false !== strpos($aviso[1] ?? '', '#' . $n->get_id()) && 'FACT:issued' === estados($n) && Felcore_Facturas::anulable(ultimo($n), wc_get_order($n->get_id())));
delete_transient('felcore_aviso_1');
wc_get_order($n->get_id())->delete(true);
comprobar('eliminar avisa y la factura aún se puede anular', !wc_get_order($n->get_id()) && get_transient('felcore_aviso_1') && Felcore_Facturas::anulable(ultimo($n), false));
Felcore_Documentos::anular(ultimo($n)->id, 'Pedido eliminado');
confirmar($n, $anulado);
comprobar('se anula sin el pedido', 'FACT:annulled' === estados($n));
delete_transient('felcore_aviso_1');
wp_set_current_user(0);

update_option('felcore_ajustes', array('momento' => 'manual') + $ajustes);
$n = facturado(array(array('Camisa', 2, 200, 200)));
reembolsar($n, 100, 1);
comprobar('emisión manual: no cuadra sola, lo muestra', !as_has_scheduled_action('felcore_cuadrar', array($n->get_id())) && '' !== Felcore_Cuadre::pendiente(wc_get_order($n->get_id())));
wp_set_current_user(1);
ob_start();
Felcore_Panel::mostrar(wc_get_order($n->get_id()));
$html = ob_get_clean();
comprobar('el panel ofrece actualizar y anular', false !== strpos($html, 'value="cuadrar"') && false !== strpos($html, 'value="anular"') && false !== strpos($html, 'name="felcore_documento" value="' . ultimo($n)->id . '"'));
$_POST = array('felcore_nonce' => wp_create_nonce('felcore_panel'), 'felcore_accion' => 'cuadrar');
Felcore_Panel::guardar($n->get_id());
comprobar('el botón crea la nota', 'FACT:issued NCRE:pending' === estados($n));
$ajeno = Felcore_Documentos::factura($p->get_id());
$_POST = array('felcore_nonce' => wp_create_nonce('felcore_panel'), 'felcore_accion' => 'anular', 'felcore_motivo' => 'x', 'felcore_documento' => $ajeno->id);
$antes = $ajeno->estado;
Felcore_Panel::guardar($n->get_id());
comprobar('no anula documentos de otro pedido', $antes === Felcore_Documentos::uno($ajeno->id)->estado);
$_POST = array();
confirmar($n, certificado('NCRE'));
update_option('felcore_ajustes', $ajustes);

echo "Reembolsos por token\n";
delete_option('felcore_conexion');
responder(200, array('success' => true, 'sandbox' => true, 'data' => array('nombre' => 'CF')));
responder(200, array('success' => true, 'data' => array('establecimientos' => array(array('numero' => 1, 'nombre' => 'Central', 'direccion' => 'Ciudad')))));
Felcore_Conexion::usar_token('PRUEBA', '16693949', true);
$leer = new ReflectionMethod('Felcore_Documentos', 'texto_xml');
$leer->setAccessible(true);
comprobar('lee el XML como texto, base64 o lista JSON', array(dte(), dte(), dte(), '') === array_map(function ($v) use ($leer) { return $leer->invoke(null, $v); }, array(dte(), base64_encode(dte()), wp_json_encode(array(base64_encode(dte()))), 'no-es-xml')));
foreach (array('FACT' => 'NCRE:pending', 'FPEQ' => 'FACT:annulling') as $tipo => $esperado) {
    $n = pedido(array(array('Camisa', 2, 200, 200)), '16693949');
    Felcore_Documentos::emitir($n);
    responder(200, array('success' => true, 'data' => array('numero_autorizacion' => wp_generate_uuid4(), 'serie' => 'B', 'numero' => '2', 'fecha_emision' => '05-set-2026 10:00:00')));
    Felcore_Documentos::procesar(ultimo($n)->id);
    reembolsar($n, 100, 1);
    responder(200, array('success' => true, 'data' => array('xml' => wp_json_encode(array(base64_encode(dte($tipo)))))));
    cuadrar($n);
    comprobar($tipo . ' certificado decide nota o nueva factura', false !== strpos(estados($n), $esperado));
    if ('FACT' === $tipo) {
        comprobar('entiende la fecha de la SAT', '2026-09-05' === json_decode(ultimo($n)->cuerpo, true)['referencia']['fecha_emision']);
        confirmar($n, array('success' => true, 'data' => array('numero_autorizacion' => wp_generate_uuid4(), 'serie' => 'C', 'numero' => '3')));
        comprobar('usa la ruta de notas de crédito', '/fel/emitir-nota-credito' === end($enviadas)['url'] && 'issued' === ultimo($n)->estado);
    }
}

echo "Punto de venta\n";
delete_transient('felcore_nombre_16693949');
wp_set_current_user(1);
delete_option('felcore_conexion');
update_option('felcore_ajustes', array('momento' => 'manual') + $ajustes);
responder(200, array('success' => true, 'sandbox' => true, 'data' => array('nombre' => 'CF')));
responder(200, array('success' => true, 'data' => array('establecimientos' => array(array('numero' => 1, 'nombre' => 'Central', 'direccion' => 'Ciudad')))));
Felcore_Conexion::usar_token('PRUEBA', '16693949', true);
$pos = function ($metodo, $ruta, $datos = array()) {
    $r = new WP_REST_Request($metodo, '/felcore/v1/pos/' . $ruta);
    foreach ($datos as $k => $v) {
        $r->set_param($k, $v);
    }
    $r = rest_do_request($r);
    return array($r->get_status(), $r->get_data());
};
foreach (wc_get_products(array('limit' => -1, 'return' => 'ids', 'type' => array('simple', 'variable'))) as $id) {
    wp_delete_post($id, true);
}
$taza = new WC_Product_Simple();
$taza->set_props(array('name' => 'Taza & plato', 'sku' => 'TZ-1', 'regular_price' => '45.50', 'status' => 'publish', 'manage_stock' => true, 'stock_quantity' => 5, 'global_unique_id' => '7401234567890'));
$taza->save();
$atributo = new WC_Product_Attribute();
$atributo->set_name('Talla');
$atributo->set_options(array('S', 'M'));
$atributo->set_variation(true);
$playera = new WC_Product_Variable();
$playera->set_props(array('name' => 'Playera', 'status' => 'publish', 'attributes' => array($atributo)));
$playera->save();
foreach (array('S' => '100', 'M' => '110', '' => '90') as $talla => $precio) {
    $variacion = new WC_Product_Variation();
    $variacion->set_props(array('parent_id' => $playera->get_id(), 'regular_price' => $precio, 'status' => 'publish', 'attributes' => array('talla' => $talla)));
    $variacion->save();
}
WC_Product_Variable::sync($playera->get_id());
$nombres = function ($r) { return array_column($r[1]['productos'], 'nombre'); };
comprobar('lista productos y cada variación completa', array('Playera - S', 'Playera - M', 'Taza & plato') === $nombres($pos('GET', 'productos')));
comprobar('busca por nombre, SKU y código de barras', array('Taza & plato') === $nombres($pos('GET', 'productos', array('buscar' => 'tz-1'))) && array('Taza & plato') === $nombres($pos('GET', 'productos', array('buscar' => '7401234567890'))) && 2 === count($nombres($pos('GET', 'productos', array('buscar' => 'playera')))) && array() === $nombres($pos('GET', 'productos', array('buscar' => 'zzzz'))));
$p1 = $pos('GET', 'productos', array('buscar' => 'taza'))[1]['productos'][0];
comprobar('precio en centavos y existencias', 4550 === $p1['precio'] && 5 === $p1['existencias']);
responder(200, array('success' => true, 'data' => array('nombre' => 'PÉREZ LÓPEZ, ANA')));
$pos('GET', 'receptor', array('nit' => '1669394-9'));
$r = $pos('GET', 'receptor', array('nit' => '16693949'));
comprobar('el nombre del NIT se consulta una vez', 200 === $r[0] && 'PÉREZ LÓPEZ, ANA' === $r[1]['nombre']);
comprobar('un NIT mal escrito no gasta consulta', 422 === $pos('GET', 'receptor', array('nit' => '16693948'))[0]);

$venta = array('venta' => wp_generate_uuid4(), 'lineas' => array(array('id' => $taza->get_id(), 'cantidad' => 2)), 'nit' => '1669394-9', 'pago' => 'efectivo', 'total' => 9100);
$pedidos = function () { return count(wc_get_orders(array('limit' => -1, 'return' => 'ids', 'status' => 'any', 'type' => 'shop_order'))); };
$antes = $pedidos();
comprobar('rechaza un total distinto al real', 409 === $pos('POST', 'ventas', array('total' => 8000) + $venta)[0]);
comprobar('rechaza más unidades que las existencias', 409 === $pos('POST', 'ventas', array('lineas' => array(array('id' => $taza->get_id(), 'cantidad' => 6)), 'total' => 27300) + $venta)[0]);
comprobar('rechaza cantidades y pagos no válidos', 422 === $pos('POST', 'ventas', array('lineas' => array(array('id' => $taza->get_id(), 'cantidad' => -1))) + $venta)[0] && 422 === $pos('POST', 'ventas', array('pago' => 'x') + $venta)[0]);
$cara = new WC_Product_Simple();
$cara->set_props(array('name' => 'Mesa', 'regular_price' => '2500', 'status' => 'publish'));
$cara->save();
comprobar('CF desde Q2,500 se rechaza', 422 === $pos('POST', 'ventas', array('lineas' => array(array('id' => $cara->get_id(), 'cantidad' => 1)), 'nit' => '', 'total' => 250000) + $venta)[0]);
comprobar('una venta rechazada no deja pedidos ni descuenta existencias', $antes === $pedidos() && 5 === wc_get_product($taza->get_id())->get_stock_quantity());

list($estado, $v) = $pos('POST', 'ventas', $venta);
$vendido = wc_get_order($v['id'] ?? 0);
comprobar('vende: pedido completado, pagado y con NIT', 200 === $estado && $vendido && $vendido->has_status('completed') && $vendido->get_date_paid() && 9100 === $v['total'] && '16693949' === $vendido->get_meta('_felcore_nit') && 'Efectivo' === $vendido->get_payment_method_title());
comprobar('descuenta existencias', 3 === wc_get_product($taza->get_id())->get_stock_quantity());
comprobar('encola la factura aunque la tienda emita a mano', 'pending' === $v['factura']['estado']);
comprobar('repetir la misma venta no la duplica', $v['id'] === $pos('POST', 'ventas', $venta)[1]['id'] && $antes + 1 === $pedidos() && 3 === wc_get_product($taza->get_id())->get_stock_quantity());
responder(200, array('success' => true, 'data' => array('numero_autorizacion' => 'AAAAAAAA-BBBB-4CCC-8DDD-EEEEEEEEEEEE', 'serie' => 'A', 'numero' => '9', 'xml' => dte())));
$f = $pos('POST', "ventas/{$v['id']}/facturar")[1]['factura'];
$antes = count($enviadas);
$pos('POST', "ventas/{$v['id']}/facturar");
comprobar('factura al momento y una sola vez', 'issued' === $f['estado'] && false !== strpos($f['ticket'], 'formato=ticket') && $antes === count($enviadas));
comprobar('últimas ventas para reimprimir', $v['id'] === $pos('GET', 'ventas')[1]['ventas'][0]['id']);
comprobar('no muestra pedidos que no son del punto de venta', 404 === $pos('GET', 'ventas/' . $p->get_id())[0]);
update_option('felcore_ajustes', array('activa' => false) + $ajustes);
$sin = $pos('POST', 'ventas', array('venta' => wp_generate_uuid4(), 'nit' => '') + $venta);
comprobar('sin facturación activa la venta se guarda sin factura', 200 === $sin[0] && null === $sin[1]['factura']);
update_option('felcore_ajustes', $ajustes);
wp_set_current_user(0);
comprobar('exige permiso', 401 === $pos('GET', 'productos')[0] && 401 === $pos('POST', 'ventas', $venta)[0]);
wp_set_current_user(1);

echo "Impresión\n";
require_once WP_PLUGIN_DIR . '/felcore-fel/includes/impresion.php';
$impreso = Felcore_Documentos::factura($v['id']);
$antes = count($enviadas);
$salida = getenv('PDF_SALIDA');
foreach (array('factura' => dte(), 'larga' => dte('FACT', 60), 'nota' => dte('NCRE', 1)) as $nombre => $xml) {
    $impreso->xml = $xml;
    foreach (array('ticket', 'carta') as $formato) {
        $pdf = Felcore_Impresion::pdf($impreso, $formato);
        $paginas = preg_match_all('#/Type /Page\b#', $pdf);
        comprobar("$formato de $nombre", 0 === strpos($pdf, '%PDF-') && ('carta' === $formato && 'larga' === $nombre ? $paginas > 1 : 1 === $paginas));
        if ($salida) {
            file_put_contents("$salida/$nombre-$formato.pdf", $pdf);
        }
    }
}
comprobar('imprimir no gasta solicitudes', $antes === count($enviadas));

echo "Correo y Mi cuenta\n";
$correos = array();
$bloqueo = null;
add_filter('pre_wp_mail', function ($previo, $a) use (&$correos, &$bloqueo) {
    foreach ((array) $a['attachments'] as $archivo) {
        $a['contenido'] = file_get_contents($archivo);
    }
    $correos[] = $a;
    return null === $bloqueo;
}, 10, 2);
$certificar = function ($p, $xml = null) {
    responder(200, array('success' => true, 'data' => array('numero_autorizacion' => wp_generate_uuid4(), 'serie' => 'A', 'numero' => '7', 'xml' => $xml ?: dte())));
    Felcore_Documentos::procesar(ultimo_en_curso($p)->id);
    return Felcore_Documentos::factura($p->get_id());
};
$con_correo = function ($p) {
    $p->set_billing_email('ana@example.com');
    $p->set_billing_first_name('Ana');
};
$dueno = username_exists('ana') ?: wp_insert_user(array('user_login' => 'ana', 'user_pass' => wp_generate_password(), 'user_email' => 'ana@example.com', 'role' => 'customer'));
$m = pedido(array(array('Libro', 1, 80, 80)), '16693949', $con_correo);
$m->set_customer_id($dueno);
$m->save();
Felcore_Documentos::emitir($m);
$d = $certificar($m);
comprobar('emitir programa el correo aparte', as_has_scheduled_action('felcore_correo', array((int) $d->id)));
Felcore_Correo::automatico($d->id);
Felcore_Correo::automatico($d->id);
comprobar('envía una sola vez, con el PDF adjunto', 1 === count($correos) && 'ana@example.com' === $correos[0]['to'] && 0 === strpos($correos[0]['contenido'], '%PDF-') && false !== strpos($correos[0]['message'], $d->autorizacion) && 0 === strpos($correos[0]['subject'], '[Prueba]'));
comprobar('no deja el PDF en el servidor', !file_exists(((array) $correos[0]['attachments'])[0]));
do_action('woocommerce_order_action_felcore_enviar_factura', wc_get_order($m->get_id()));
comprobar('el comercio puede reenviarla', 2 === count($correos) && isset(apply_filters('woocommerce_order_actions', array(), $m)['felcore_enviar_factura']));
$adjuntos = apply_filters('woocommerce_email_attachments', array(), 'customer_invoice', $m);
comprobar('los detalles del pedido llevan la factura', 1 === count($adjuntos) && 0 === strpos((string) file_get_contents($adjuntos[0]), '%PDF-') && array() === apply_filters('woocommerce_email_attachments', array(), 'new_order', $m));
$sin_correo = pedido(array(array('Libro', 1, 80, 80)));
Felcore_Documentos::emitir($sin_correo);
Felcore_Correo::automatico($certificar($sin_correo)->id);
comprobar('sin correo del comprador no envía', 2 === count($correos) && null === ultimo($sin_correo)->correo_enviado);
$falla = pedido(array(array('Libro', 1, 80, 80)), '', $con_correo);
Felcore_Documentos::emitir($falla);
$bloqueo = true;
Felcore_Correo::automatico($certificar($falla)->id);
$bloqueo = null;
comprobar('un correo que falla no queda como enviado', null === ultimo($falla)->correo_enviado);
WC()->mailer()->get_emails()['Felcore_Correo_Factura']->enabled = 'no';
$antes = count($correos);
Felcore_Correo::automatico(ultimo($falla)->id);
comprobar('se puede desactivar', $antes === count($correos) && null === ultimo($falla)->correo_enviado);
WC()->mailer()->get_emails()['Felcore_Correo_Factura']->enabled = 'yes';

$ver = function () use ($m) {
    ob_start();
    Felcore_Cuenta::mostrar(wc_get_order($m->get_id()));
    return ob_get_clean();
};
wp_set_current_user($dueno);
$propio = $ver();
$acciones = wc_get_account_orders_actions(wc_get_order($m->get_id()));
wp_set_current_user(0);
$anonimo = $ver();
$otro_cliente = username_exists('beto') ?: wp_insert_user(array('user_login' => 'beto', 'user_pass' => wp_generate_password(), 'user_email' => 'beto@example.com', 'role' => 'customer'));
wp_set_current_user($otro_cliente);
$ajeno = $ver();
$_GET = array('documento' => $d->id);
add_filter('wp_die_handler', $detener = function () { return function ($mensaje) { throw new RuntimeException('detenido: ' . $mensaje); }; });
try {
    Felcore_Cuenta::descargar();
    $descarga = 'entregada';
} catch (RuntimeException $e) {
    $descarga = $e->getMessage();
}
remove_filter('wp_die_handler', $detener);
$_GET = array();
comprobar('Mi cuenta: solo el dueño ve y descarga su factura', false !== strpos($propio, 'felcore_mi_factura') && isset($acciones['felcore_factura']) && '' === $anonimo . $ajeno && 0 === strpos($descarga, 'detenido'));
wp_set_current_user(1);

echo "Productos cambiados después de facturar\n";
$agregar = function ($p, $nombre, $monto) {
    $p = wc_get_order($p->get_id());
    $i = new WC_Order_Item_Product();
    $i->set_props(array('name' => $nombre, 'quantity' => 1, 'subtotal' => $monto, 'total' => $monto));
    $p->add_item($i);
    $p->calculate_totals(false);
    $p->save();
    return wc_get_order($p->get_id());
};
$n = pedido(array(array('Camisa', 2, 200, 200)), '16693949');
Felcore_Documentos::emitir($n);
$certificar($n);
comprobar('sin cambios no hay nada pendiente', '' === Felcore_Cuadre::pendiente(wc_get_order($n->get_id())));
$n = $agregar($n, 'Gorra', 50);
$antes = count($enviadas);
cuadrar($n);
comprobar('agregar un producto se muestra y no anula solo', $antes === count($enviadas) && 'FACT:issued' === estados($n) && false !== strpos(Felcore_Cuadre::pendiente($n), 'productos cambiaron'));
Felcore_Cuadre::ejecutar($n->get_id(), true);
confirmar($n, array('success' => true));
cuadrar($n);
comprobar('a mano anula y emite por el pedido actual', 'FACT:annulled FACT:pending' === estados($n) && 25000 === (int) ultimo($n)->total && 2 === count(json_decode(ultimo($n)->cuerpo, true)['items']));
$certificar($n);
comprobar('y queda al día', '' === Felcore_Cuadre::pendiente(wc_get_order($n->get_id())));

$n = pedido(array(array('Camisa', 2, 200, 200)), '16693949');
Felcore_Documentos::emitir($n);
$certificar($n);
reembolsar($n, 100, 1);
cuadrar($n);
confirmar($n, array('success' => true, 'data' => array('numero_autorizacion' => wp_generate_uuid4(), 'serie' => 'C', 'numero' => '3', 'xml' => dte('NCRE'))));
$n = $agregar($n, 'Gorra', 50);
comprobar('con nota de crédito avisa que emitirá otra factura', false !== strpos(Felcore_Cuadre::pendiente($n), 'se emitirá otra'));
Felcore_Cuadre::ejecutar($n->get_id(), true);
confirmar($n, array('success' => true));
cuadrar($n);
confirmar($n, array('success' => true));
cuadrar($n);
comprobar('anula la nota, la factura y emite por lo que queda', 'FACT:annulled NCRE:annulled FACT:pending' === estados($n) && 15000 === (int) ultimo($n)->total);
$certificar($n);

echo "Factura cambiaria\n";
$credito = function ($c) { return function ($p) use ($c) { $p->update_meta_data('_felcore_credito', $c + array('pagos' => 3, 'abono' => 5000, 'vence' => gmdate('Y-m-d', time() + 60 * DAY_IN_SECONDS))); }; };
$rechaza = function ($c, $nit = '16693949') use ($credito) {
    $p = pedido(array(array('Camisa', 1, 200, 200)), $nit, $credito($c));
    return '' !== error_de(function () use ($p) { Felcore_Pedido::cuerpo($p); });
};
comprobar('exige NIT, vencimiento futuro, abono menor al total y pagos posibles', $rechaza(array(), '') && $rechaza(array('vence' => gmdate('Y-m-d', time() - DAY_IN_SECONDS))) && $rechaza(array('vence' => '2027-02-31')) && $rechaza(array('vence' => '')) && $rechaza(array('abono' => 20000)) && $rechaza(array('pagos' => 13)) && $rechaza(array('pagos' => 0)) && !$rechaza(array()));
$n = pedido(array(array('Camisa', 2, 200, 200)), '16693949', $credito(array()));
Felcore_Documentos::emitir($n);
$cambiaria = str_replace('</dte:Totales>', '</dte:Totales><dte:Complementos><dte:Complemento><cfc:AbonosFacturaCambiaria xmlns:cfc="http://www.sat.gob.gt/dte/fel/CompCambiaria/0.1.0"><cfc:Abono><cfc:NumeroAbono>1</cfc:NumeroAbono><cfc:FechaVencimiento>2027-01-15</cfc:FechaVencimiento><cfc:MontoAbono>1225.5</cfc:MontoAbono></cfc:Abono><cfc:Abono><cfc:NumeroAbono>2</cfc:NumeroAbono><cfc:FechaVencimiento>2027-02-15</cfc:FechaVencimiento><cfc:MontoAbono>1225.5</cfc:MontoAbono></cfc:Abono></cfc:AbonosFacturaCambiaria></dte:Complemento></dte:Complementos>', dte('FCAM'));
$d = $certificar($n, $cambiaria);
$enviado = end($enviadas);
comprobar('usa la ruta y las condiciones de la cambiaria', 'FCAM' === $d->tipo && 'FCAM' === $d->tipo_dte && '/fel/emitir-factura-cambiaria' === $enviado['url'] && 3 === $enviado['datos']['periodos'] && 50 == $enviado['datos']['abono']);
reembolsar($n, 100, 1);
$nota = cuadrar($n);
comprobar('su nota de crédito no lleva condiciones de crédito', 'NCRE' === $nota->tipo && !array_intersect_key(json_decode($nota->cuerpo, true), array('periodos' => 1, 'abono' => 1, 'fecha_fin' => 1)));
confirmar($n, array('success' => true, 'data' => array('numero_autorizacion' => wp_generate_uuid4(), 'serie' => 'C', 'numero' => '4')));
$d->xml = $cambiaria;
foreach (array('ticket', 'carta') as $formato) {
    $pdf = Felcore_Impresion::pdf($d, $formato);
    comprobar("$formato de cambiaria", ('carta' === $formato ? 2 : 1) === preg_match_all('#/Type /Page\b#', $pdf));
    if ($salida) {
        file_put_contents("$salida/cambiaria-$formato.pdf", $pdf);
    }
}

echo "Exportación\n";
$exportacion = array('activa' => true, 'lugar' => 'Guatemala', 'incoterm' => 'FOB', 'nombre' => '', 'codigo' => '');
update_option('felcore_ajustes', array('exportacion' => $exportacion) + $ajustes);
$afuera = function ($id = '') {
    return function ($p) use ($id) {
        $p->set_address(array('first_name' => 'John', 'last_name' => 'Doe', 'address_1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'postcode' => '33101', 'country' => 'US'), 'billing');
        $p->set_address(array('first_name' => 'John', 'last_name' => 'Doe', 'address_1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'postcode' => '33101', 'country' => 'US'), 'shipping');
        $p->update_meta_data('_felcore_id_extranjero', $id);
    };
};
$c = Felcore_Pedido::cuerpo(pedido(array(array('Café', 1, 3000, 3000)), '', $afuera('AB-123456')));
comprobar('con pasaporte: complemento y sin límite de CF', 'AB-123456' === $c['id_extranjero_receptor'] && 'John Doe' === $c['nombre_receptor'] && !isset($c['nit_receptor']) && 'US' === $c['pais'] && 'FOB' === $c['exportacion']['incoterm'] && 'John Doe' === $c['exportacion']['nombre_consignatario'] && false !== strpos($c['exportacion']['direccion_consignatario'], 'Miami'));
$c = Felcore_Pedido::cuerpo(pedido(array(array('Café', 1, 100, 100)), '', $afuera()));
comprobar('sin identificación: CF con complemento', 'CF' === $c['nit_receptor'] && isset($c['exportacion']));
comprobar('CF desde Q2,500 se rechaza también al exportar', '' !== error_de(function () use ($afuera) { Felcore_Pedido::cuerpo(pedido(array(array('Café', 1, 2500, 2500)), '', $afuera())); }));
$c = Felcore_Pedido::cuerpo(pedido(array(array('Café', 1, 100, 100)), '16693949', $afuera('AB-123456')));
comprobar('con NIT se factura como venta local', '16693949' === $c['nit_receptor'] && !isset($c['exportacion']) && !isset($c['id_extranjero_receptor']));
$c = Felcore_Pedido::cuerpo(pedido(array(array('Café', 1, 100, 100)), '', function ($p) use ($afuera) { $afuera()($p); $p->set_created_via('felcore-pos'); }));
comprobar('una venta de mostrador no es exportación', !isset($c['exportacion']));
$n = pedido(array(array('Café', 2, 200, 200)), '', $afuera('AB-123456'));
Felcore_Documentos::emitir($n);
$certificar($n);
reembolsar($n, 100, 1);
cuadrar($n);
comprobar('un reembolso parcial anula y emite de nuevo, sin nota', 'FACT:annulling' === estados($n));
confirmar($n, array('success' => true));
cuadrar($n);
$c = json_decode(ultimo($n)->cuerpo, true);
comprobar('la nueva conserva el complemento', 'AB-123456' === $c['id_extranjero_receptor'] && isset($c['exportacion']) && 10000 === (int) ultimo($n)->total);
responder(504, array('success' => false));
Felcore_Documentos::procesar(ultimo($n)->id);
envejecer($n, 16);
responder(200, array('success' => true, 'completo' => true, 'data' => array()));
Felcore_Documentos::procesar(ultimo($n)->id);
comprobar('verificar no envía el pasaporte, que la consulta no admite', !isset(end($enviadas)['datos']['nit_receptor']) && 'pending' === ultimo($n)->estado);
$certificar($n);
comprobar('checkout: el total exige identificarse', '' !== Felcore_Comprador::revisar_total('', 2500, '') && '' === Felcore_Comprador::revisar_total('', 2500, 'AB1') && '' !== Felcore_Comprador::revisar_extranjero('A/B'));
$conexion = get_option('felcore_conexion');
update_option('felcore_conexion', array('tipo' => 'cuenta') + $conexion);
comprobar('con la conexión por cuenta no se intenta', !Felcore_Conexion::exportacion_activa());
update_option('felcore_conexion', $conexion);
update_option('felcore_ajustes', $ajustes);

echo "Nombre en el checkout\n";
update_option('felcore_ajustes', array('nombre' => true) + $ajustes);
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%felcore\\_%'");
wp_cache_flush();
wp_set_current_user(0);
$consultar = function ($nit) {
    $r = new WP_REST_Request('POST', '/felcore/v1/checkout/nombre');
    $r['nit'] = $nit;
    $r = Felcore_Comprador::nombre($r);
    return array($r->get_status(), $r->get_data());
};
WC()->cart->empty_cart();
comprobar('sin carrito no consulta', 403 === $consultar('16693949')[0]);
WC()->cart->add_to_cart($taza->get_id());
comprobar('un NIT mal escrito no gasta consulta', 422 === $consultar('16693948')[0]);
responder(200, array('success' => true, 'data' => array('nombre' => 'PÉREZ LÓPEZ, ANA')));
$consultar('1669394-9');
comprobar('devuelve el nombre y lo guarda', 'PÉREZ LÓPEZ, ANA' === ($consultar('16693949')[1]['nombre'] ?? ''));
responder(200, array('success' => true, 'data' => array('nombre' => '')));
$antes = count($enviadas);
$consultar('1234567890123');
comprobar('un número que no existe se consulta una vez', 404 === $consultar('1234567890123')[0] && $antes + 1 === count($enviadas));
responder(402, array('success' => false, 'message' => 'Sin saldo'));
$r = $consultar('1234567890124');
comprobar('los errores del comercio no se muestran al comprador', 503 === $r[0] && '' === $r[1]['mensaje']);
// Se dispara el hook del checkout de bloques: la petición completa responde 409 aquí por el cambio de usuario.
$comprado = function ($nit) {
    $p = pedido(array(array('Taza', 1, 50, 50)), $nit);
    do_action('woocommerce_store_api_checkout_update_order_from_request', $p, new WP_REST_Request('POST', '/wc/store/v1/checkout'));
    $p->save();
    $p->update_status('processing');
    return wc_get_order($p->get_id());
};
comprobar('con NIT consultado se factura solo', (bool) ultimo($comprado('16693949')));
comprobar('una consulta fallida no deja el pedido sin FEL', (bool) ultimo($comprado('1234567890124')));
for ($i = 0; $i < 25; $i++) {
    if ($i < 17) {
        responder(200, array('success' => true, 'data' => array('nombre' => 'X')));
    }
    $r = $consultar((string) (1234567800000 + $i));
}
comprobar('limita las consultas por visitante', 429 === $r[0]);
WC()->session->set('felcore_consultados', null);
$sin_fel = $comprado('16693949');
comprobar('sin consultar el NIT el pedido queda sin FEL', $sin_fel->has_status('processing') && '1' === $sin_fel->get_meta('_felcore_sin_fel') && !ultimo($sin_fel));
Felcore_Documentos::emitir($sin_fel);
comprobar('el comercio puede emitirla después', 'pending' === ultimo($sin_fel)->estado);
$errores = new WP_Error();
do_action('woocommerce_after_checkout_validation', array('billing_nit' => '16693949'), $errores);
$clasico = new WC_Order();
do_action('woocommerce_checkout_create_order', $clasico, array('billing_nit' => '16693949'));
comprobar('clásico: sin consultar el NIT deja comprar sin FEL', !$errores->has_errors() && '1' === $clasico->get_meta('_felcore_sin_fel'));
comprobar('consumidor final se factura solo', (bool) ultimo($comprado('')));
WC()->cart->empty_cart();
wp_set_current_user(1);
update_option('felcore_ajustes', $ajustes);

echo "Reportes\n";
$wpdb->query("TRUNCATE {$wpdb->prefix}felcore_documentos");
$fila = function ($datos) use ($wpdb) {
    static $n = 0;
    $wpdb->insert($wpdb->prefix . 'felcore_documentos', $datos + array('pedido_id' => ++$n + 900000, 'estado' => 'issued', 'estado_desde' => '2026-12-01 00:00:00', 'cuerpo' => '{"establecimiento":1}', 'reembolsos' => '', 'xml' => '', 'error' => '', 'creado' => '2026-12-15 12:00:00', 'sandbox' => 1, 'total' => 10000));
};
$fila(array('creado' => '2026-12-01 05:59:59'));
$fila(array('creado' => '2026-12-01 06:00:00', 'nombre_receptor' => '=HYPERLINK("x")', 'receptor' => '16693949', 'numero' => '555'));
$fila(array('tipo' => 'NCRE', 'total' => 2500));
$fila(array('estado' => 'annulled'));
$fila(array('estado' => 'failed'));
$fila(array('estado' => 'uncertain'));
$fila(array('sandbox' => 0, 'total' => 99900));
$r = Felcore_Reportes::resumen('2026-12');
comprobar('mes en hora de Guatemala; notas restan; anuladas y reales no suman', array('facturas' => 1, 'facturado' => 10000, 'notas' => 1, 'acreditado' => 2500, 'neto' => 7500, 'anuladas' => 1, 'pendientes' => 1, 'errores' => 1) === $r);
comprobar('meses con documentos', array('2026-12', '2026-11') === Felcore_Reportes::meses());
comprobar('filtra por estado, tipo y texto', 1 === Felcore_Reportes::contar(array('mes' => '2026-12', 'estado' => 'failed')) && 1 === Felcore_Reportes::contar(array('tipo' => 'NCRE')) && 1 === Felcore_Reportes::contar(array('buscar' => '555')) && 1 === Felcore_Reportes::contar(array('buscar' => '#900003')) && 0 === Felcore_Reportes::contar(array('buscar' => "' OR 1=1 -- ")) && 0 === Felcore_Reportes::contar(array('buscar' => '%')));
$csv = Felcore_Reportes::csv(array('mes' => '2026-12'));
comprobar('CSV con tildes, notas en negativo y sin fórmulas', 0 === strpos($csv, "\xEF\xBB\xBF") && 7 === substr_count($csv, "\r\n") + 1 && false !== strpos($csv, '"-25.00"') && false !== strpos($csv, '"\'=HYPERLINK(""x"")"'));

echo "Registro\n";
$conexion = get_option('felcore_conexion');
delete_option('felcore_conexion');
$alta = array('contrasena' => 'mi-clave-2026', 'nit' => '1669394-9', 'telefono' => '5555-1234', 'permisos' => 'automatico', 'password_fel' => 'fel-secreta', 'password_sat' => 'sat-secreta', 'codigo_2fa' => '123 456');
$completar = function ($cambios = array()) use ($alta) { return error_de(function () use ($alta, $cambios) { Felcore_Registro::completar($cambios + $alta); }); };
comprobar('sin correo verificado no registra', '' !== $completar());
responder(201, array('success' => true, 'data' => array('verificacion_id' => 'v-1')));
Felcore_Registro::pedir_codigo('nueva@example.com');
comprobar('con el código pendiente tampoco', '' !== $completar());
responder(422, array('success' => false, 'error' => array('code' => 'otp_invalid', 'message' => 'El código no es correcto.')));
comprobar('un código equivocado no verifica', 'El código no es correcto.' === error_de(function () { Felcore_Registro::verificar('000000'); }) && !Felcore_Registro::datos()['verificado']);
responder(200, array('success' => true, 'data' => array('verificado' => true, 'delegado_nit' => '16693949')));
Felcore_Registro::verificar(' 123 456 ');
$antes = count($enviadas);
comprobar('un NIT mal escrito no llega a la SAT', '' !== $completar(array('nit' => '16693948')) && $antes === count($enviadas));
responder(504, array('success' => false));
$completar();
$clave = end($enviadas)['clave'];
$datos = end($enviadas)['datos'];
comprobar('envía los datos limpios', '16693949' === $datos['nit'] && '55551234' === $datos['telefono'] && '123456' === $datos['codigo_2fa'] && 'v-1' === $datos['verificacion_id']);
responder(422, array('success' => false, 'error' => array('code' => 'sat_credentials_invalid', 'message' => 'Contraseña incorrecta')));
$completar();
comprobar('un resultado incierto se reanuda con la misma clave', $clave && $clave === end($enviadas)['clave']);
$guardado = $wpdb->get_var("SELECT GROUP_CONCAT(option_value) FROM {$wpdb->options} WHERE option_name LIKE '%felcore%'");
comprobar('no guarda ninguna contraseña', false === strpos($guardado, 'secreta') && false === strpos($guardado, 'mi-clave'));
responder(201, array('success' => true, 'data' => array('cliente' => array('id' => 9), 'plan' => 'FREE')));
responder(200, array('success' => true, 'data' => array('access_token' => 'CUENTA')));
responder(200, array('success' => true, 'data' => array('clientes' => array(array('id' => 9, 'nombre' => 'Nueva', 'nit' => '16693949')), 'total' => 1)));
responder(201, array('success' => true, 'data' => array('access_token' => 'TIENDA')));
responder(204, '');
responder(200, $cuenta());
$desde = count($enviadas);
comprobar('registra y conecta la tienda', '' === $completar(array('permisos' => 'manual')) && 'cuenta' === Felcore_Conexion::datos()['tipo'] && !Felcore_Registro::datos());
comprobar('tras un rechazo usa otra clave; manual no envía la contraseña de la SAT', $clave !== $enviadas[$desde]['clave'] && !isset($enviadas[$desde]['datos']['password_sat']));
comprobar('reenviar un código vencido pide empezar de nuevo', false !== strpos(error_de(function () { Felcore_Registro::exigir(); }), 'venció'));
responder(201, array('success' => true, 'data' => array('verificacion_id' => 'v-2')));
Felcore_Registro::pedir_codigo('otra@example.com');
responder(200, array('success' => true, 'data' => array('verificado' => true)));
Felcore_Registro::verificar('123456');
responder(201, array('success' => true, 'data' => array('cliente' => array('id' => 9), 'plan' => 'FREE')));
responder(503, array('success' => false));
$codigo = null;
try {
    Felcore_Registro::completar(array('permisos' => 'manual') + $alta);
} catch (Felcore_Error $e) {
    $codigo = $e->codigo;
}
comprobar('si no logra conectar, avisa que la cuenta ya existe', 'cuenta_creada' === $codigo && !Felcore_Registro::datos());
$rota = array('token' => 'ilegible') + Felcore_Conexion::datos();
update_option('felcore_conexion', $rota);
comprobar('con otras claves de WordPress pide reconectar', false !== strpos(error_de(array('Felcore_Conexion', 'actualizar')), 'claves de seguridad'));
delete_option('felcore_conexion');
ob_start();
Felcore_Ajustes::pagina();
comprobar('la pantalla ofrece crear cuenta', false !== strpos(ob_get_clean(), 'value="codigo"'));
update_option('felcore_conexion', $conexion);

echo "Pantallas\n";
$fila(array('pedido_id' => $m->get_id(), 'autorizacion' => 'P-1', 'receptor' => 'CF'));
wp_set_current_user(1);
require_once ABSPATH . 'wp-admin/includes/admin.php';
ob_start();
Felcore_Ajustes::pagina();
Felcore_Panel::mostrar($m);
Felcore_Facturas::pagina();
$html = ob_get_clean();
comprobar('ajustes y panel sin exponer el token', false !== strpos($html, 'felcore_activa') && false !== strpos($html, 'Anular factura') && false === strpos($html, 'PRUEBA'));
comprobar('no quedaron respuestas sin usar', !$GLOBALS['cola']);
foreach ($GLOBALS['cola'] as $sobra) {
    echo $sobra['body'] . "\n";
}

echo $GLOBALS['fallos'] ? "\n{$GLOBALS['fallos']} fallas\n" : "\nTodo bien\n";
exit($GLOBALS['fallos'] ? 1 : 0);
