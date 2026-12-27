<?php
/** Convierte un pedido de WooCommerce en el cuerpo de la factura y decide cuándo emitirla. */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.

class Felcore_Pedido
{
    const NIT = '_felcore_nit';

    /** Pasaporte u otro ID del comprador en una exportación. */
    const EXTRANJERO = '_felcore_id_extranjero';

    /** Venta al crédito: pagos, abono (centavos) y vence (AAAA-MM-DD). */
    const CREDITO = '_felcore_credito';

    /** El comprador no consultó su NIT: no se factura solo. */
    const SIN_FEL = '_felcore_sin_fel';

    const INCOTERMS = array('DAP', 'CFR', 'CIF', 'CIP', 'CPT', 'DAT', 'DDP', 'EXW', 'FAS', 'FCA', 'FOB', 'ZZZ');

    public static function iniciar()
    {
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'cambio_estado'), 20, 4);
        add_action('woocommerce_checkout_order_processed', array(__CLASS__, 'creado'), 20);
        add_action('woocommerce_store_api_checkout_order_processed', array(__CLASS__, 'creado'), 20);
    }

    public static function creado($pedido)
    {
        $pedido = wc_get_order($pedido);
        if ($pedido && $pedido->get_meta(self::SIN_FEL)) {
            $pedido->add_order_note(__('Sin FEL: el comprador no consultó su NIT. Si solicita la factura, emítala desde el panel «Factura FEL».', 'felcore-fel'));
        }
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
        if (!Felcore_Conexion::lista() || $pedido->get_meta(self::SIN_FEL) || Felcore_Documentos::del_pedido($pedido->get_id()) || self::centavos($pedido->get_total()) <= 0) {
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

    /** Reembolsos con monto, por id. */
    public static function reembolsos(WC_Order $pedido)
    {
        $lista = array();
        foreach ($pedido->get_refunds() as $r) {
            if (self::centavos($r->get_amount()) > 0) {
                $lista[$r->get_id()] = $r;
            }
        }
        ksort($lista);
        return $lista;
    }

    /** Total del pedido menos lo reembolsado, en centavos. */
    public static function restante(WC_Order $pedido, $reembolsos)
    {
        $total = self::centavos($pedido->get_total());
        foreach ($reembolsos as $r) {
            $total -= self::centavos($r->get_amount());
        }
        return $total;
    }

    /** Líneas de un reembolso en positivo. Vacío si solo tiene un monto o si el detalle no lo suma. */
    private static function lineas_reembolso($reembolso)
    {
        $lineas = array();
        $suma = 0;
        foreach ($reembolso->get_items(array('line_item', 'shipping', 'fee')) as $linea) {
            $monto = -self::centavos((float) $linea->get_total() + (float) $linea->get_total_tax());
            $suma += $monto;
            $lineas[] = array(
                'origen' => (int) $linea->get_meta('_refunded_item_id'),
                'linea' => $linea,
                'cantidad' => $linea instanceof WC_Order_Item_Product ? abs($linea->get_quantity()) : 0,
                'monto' => $monto,
            );
        }
        return abs($suma - self::centavos($reembolso->get_amount())) <= 1 ? $lineas : array();
    }

    private static function descripcion($texto)
    {
        return mb_substr(trim(html_entity_decode(wp_strip_all_tags($texto), ENT_QUOTES, 'UTF-8')) ?: 'Producto', 0, 255);
    }

    private static function tipo($linea)
    {
        if (!$linea instanceof WC_Order_Item_Product) {
            return 'S';
        }
        $producto = $linea->get_product();
        return $producto && $producto->is_virtual() ? 'S' : 'B';
    }

    /** Detalle de la nota de crédito de un reembolso. */
    public static function items_reembolso(WC_Order $pedido, $reembolso)
    {
        $items = array();
        foreach (self::lineas_reembolso($reembolso) as $l) {
            if ($l['monto'] <= 0) {
                continue;
            }
            $cantidad = $l['cantidad'] ?: 1;
            $items[] = array(
                'cantidad' => $cantidad,
                'descripcion' => self::descripcion($l['linea']->get_name() ?: __('Envío', 'felcore-fel')),
                'precio' => round($l['monto'] / 100 / $cantidad, 6),
                'tipo' => self::tipo($l['linea']),
            );
        }
        if (!$items) {
            $productos = $pedido->get_items();
            $items[] = array(
                'cantidad' => 1,
                /* translators: %s: número de pedido */
                'descripcion' => sprintf(__('Devolución parcial del pedido %s', 'felcore-fel'), $pedido->get_order_number()),
                'precio' => self::centavos($reembolso->get_amount()) / 100,
                'tipo' => in_array('B', array_map(array(__CLASS__, 'tipo'), $productos), true) ? 'B' : 'S',
            );
        }
        return $items;
    }

    /** Resume las líneas del pedido: si cambia después de facturar, la factura ya no lo refleja. Los reembolsos no cuentan. */
    public static function huella(WC_Order $pedido)
    {
        $lineas = array();
        foreach ($pedido->get_items(array('line_item', 'shipping', 'fee')) as $id => $linea) {
            $neto = self::centavos((float) $linea->get_total() + (float) $linea->get_total_tax());
            $bruto = $linea instanceof WC_Order_Item_Product ? self::centavos((float) $linea->get_subtotal() + (float) $linea->get_subtotal_tax()) : $neto;
            if ($bruto || $neto) {
                $lineas[$id] = array($linea->get_name(), (float) $linea->get_quantity(), $bruto, $neto);
            }
        }
        ksort($lineas);
        return md5(wp_json_encode(array_values($lineas)));
    }

    private static function pais(WC_Order $pedido)
    {
        return strtoupper((string) ($pedido->get_shipping_country() ?: $pedido->get_billing_country()));
    }

    /** Exportación: está activada, se envía fuera de Guatemala y no es una venta de mostrador. */
    public static function exporta(WC_Order $pedido)
    {
        $pais = self::pais($pedido);
        return Felcore_Conexion::exportacion_activa() && Felcore_Pos::ORIGEN !== $pedido->get_created_via()
            && 'GT' !== $pais && preg_match('/^[A-Z]{2}$/', $pais);
    }

    private static function exportacion(WC_Order $pedido, $hay_bienes)
    {
        $a = Felcore_Conexion::ajustes()['exportacion'];
        $envio = array_filter($pedido->get_address('shipping')) ? 'shipping' : 'billing';
        $d = $pedido->get_address($envio);
        $pais = self::pais($pedido);
        $direccion = implode(', ', array_filter(array($d['address_1'], $d['address_2'], $d['city'], $d['state'], $d['postcode'], html_entity_decode(WC()->countries->countries[$pais] ?? $pais, ENT_QUOTES, 'UTF-8'))));
        return array('pais' => $pais, 'exportacion' => array_filter(array(
            'lugar_expedicion' => mb_substr($a['lugar'], 0, 150),
            'nombre_consignatario' => mb_substr(trim($d['first_name'] . ' ' . $d['last_name']) ?: ($d['company'] ?: self::comprador($pedido)), 0, 70),
            'direccion_consignatario' => mb_substr($direccion, 0, 300),
            'pais_consignatario' => $pais,
            'incoterm' => $hay_bienes ? $a['incoterm'] : '',
            /* translators: %s: número de pedido */
            'otra_referencia' => sprintf(__('Pedido %s', 'felcore-fel'), $pedido->get_order_number()),
            'nombre_exportador' => mb_substr($a['nombre'], 0, 70),
            'codigo_exportador' => mb_substr($a['codigo'], 0, 17),
        )));
    }

    private static function comprador(WC_Order $pedido)
    {
        return trim($pedido->get_formatted_billing_full_name()) ?: ($pedido->get_billing_company() ?: __('Comprador', 'felcore-fel'));
    }

    /** Condiciones de la factura cambiaria; vacío si el pedido no es al crédito. */
    private static function credito(WC_Order $pedido, $total)
    {
        $c = $pedido->get_meta(self::CREDITO);
        if (!is_array($c) || !$c) {
            return array();
        }
        if ('' === Felcore_Comprador::limpiar($pedido->get_meta(self::NIT))) {
            throw new Felcore_Error(__('La factura cambiaria exige el NIT o CUI del comprador.', 'felcore-fel'));
        }
        $guatemala = new DateTimeZone('America/Guatemala');
        $vence = DateTime::createFromFormat('!Y-m-d', (string) $c['vence'], $guatemala);
        $dias = $vence && $vence->format('Y-m-d') === $c['vence'] ? (int) (new DateTime('today', $guatemala))->diff($vence)->format('%r%a') : 0;
        if ($dias < 1) {
            throw new Felcore_Error(__('El vencimiento de la factura cambiaria debe ser posterior a hoy.', 'felcore-fel'));
        }
        if ($c['pagos'] < 1 || $c['pagos'] > 12 || $c['pagos'] > $dias) {
            throw new Felcore_Error(__('La factura cambiaria admite de 1 a 12 pagos, con al menos un día entre ellos.', 'felcore-fel'));
        }
        if ($c['abono'] < 0 || $c['abono'] >= $total) {
            throw new Felcore_Error(__('El pago inicial de la factura cambiaria debe ser menor que el total.', 'felcore-fel'));
        }
        return array('periodos' => (int) $c['pagos'], 'abono' => $c['abono'] / 100, 'fecha_fin' => $c['vence']);
    }

    /** Receptor: el NIT o CUI manda; sin él, una exportación usa el ID extranjero o CF. */
    private static function receptor(WC_Order $pedido, $total, $exporta)
    {
        $id = $exporta ? (string) $pedido->get_meta(self::EXTRANJERO) : '';
        if ('' !== $id) {
            return array('id_extranjero_receptor' => $id, 'nombre_receptor' => mb_substr(self::comprador($pedido), 0, 255));
        }
        if ($exporta && $total >= Felcore_Api::LIMITE_CF) {
            throw new Felcore_Error(__('Desde Q2,500.00 la SAT exige identificar al comprador. Ingrese su pasaporte o ID extranjero, o su NIT.', 'felcore-fel'));
        }
        return Felcore_Api::receptor($pedido->get_meta(self::NIT), $total);
    }

    /** Factura por lo que queda del pedido después de los reembolsos indicados. */
    public static function cuerpo(WC_Order $pedido, $reembolsos = null)
    {
        $reembolsos = null === $reembolsos ? self::reembolsos($pedido) : $reembolsos;
        if ('GTQ' !== $pedido->get_currency()) {
            /* translators: %s: código de moneda */
            throw new Felcore_Error(sprintf(__('El pedido está en %s; FEL solo se emite en quetzales (GTQ).', 'felcore-fel'), $pedido->get_currency()));
        }
        if ($pedido->has_status(array('cancelled', 'refunded', 'failed', 'trash', 'checkout-draft'))) {
            throw new Felcore_Error(__('El pedido está cancelado, reembolsado o sin terminar.', 'felcore-fel'));
        }
        $total = self::restante($pedido, $reembolsos);
        if ($reembolsos && $total <= 0) {
            throw new Felcore_Error(__('El pedido está cancelado, reembolsado o sin terminar.', 'felcore-fel'));
        }
        $credito = self::credito($pedido, $total);
        // Con NIT o CUI la venta al exterior se factura como local: la SAT no los admite en una exportación.
        $exporta = !$credito && '' === Felcore_Comprador::limpiar($pedido->get_meta(self::NIT)) && self::exporta($pedido);
        $receptor = self::receptor($pedido, $total, $exporta);

        $devuelto = array();
        // Reembolsos sin detalle: se reparten como descuento entre las líneas.
        $suelto = 0;
        foreach ($reembolsos as $r) {
            $lineas = self::lineas_reembolso($r);
            $suelto += $lineas ? 0 : self::centavos($r->get_amount());
            foreach ($lineas as $l) {
                $previo = $devuelto[$l['origen']] ?? array(0, 0);
                $devuelto[$l['origen']] = array($previo[0] + $l['cantidad'], $previo[1] + $l['monto']);
            }
        }

        $items = array();
        $netos = array();
        $suma = 0;
        // Los montos de la línea se toman con impuestos: FEL usa precio con IVA incluido.
        $agregar = function ($linea, $descripcion, $cantidad, $bruto, $neto) use (&$items, &$netos, &$suma, $devuelto) {
            if ($neto < 0 || $cantidad <= 0) {
                /* translators: %s: nombre de la línea */
                throw new Felcore_Error(sprintf(__('La línea "%s" tiene un monto o una cantidad negativa. Aplique el descuento con un cupón.', 'felcore-fel'), $descripcion));
            }
            list($menos, $monto) = $devuelto[$linea->get_id()] ?? array(0, 0);
            if ($monto) {
                $neto -= $monto;
                if ($neto <= 0) {
                    $suma += $neto;
                    return;
                }
                // Si solo se devolvió dinero, la cantidad sigue igual y la diferencia es descuento.
                $quedan = $cantidad - $menos > 0 ? $cantidad - $menos : $cantidad;
                $bruto = (int) round($bruto * $quedan / $cantidad);
                $cantidad = $quedan;
            }
            $bruto = max($bruto, $neto);
            if (0 === $bruto) {
                return;
            }
            $suma += $neto;
            $netos[] = $neto;
            $items[] = array(
                'cantidad' => $cantidad,
                'descripcion' => self::descripcion($descripcion),
                'precio' => round($bruto / 100 / $cantidad, 6),
                'tipo' => self::tipo($linea),
                'descuento' => round(($bruto - $neto) / 100, 2),
            );
        };
        foreach ($pedido->get_items() as $linea) {
            $agregar(
                $linea,
                $linea->get_name(),
                $linea->get_quantity(),
                self::centavos((float) $linea->get_subtotal() + (float) $linea->get_subtotal_tax()),
                self::centavos((float) $linea->get_total() + (float) $linea->get_total_tax())
            );
        }
        foreach ($pedido->get_items(array('shipping', 'fee')) as $linea) {
            $neto = self::centavos((float) $linea->get_total() + (float) $linea->get_total_tax());
            $agregar($linea, $linea->get_name() ?: __('Envío', 'felcore-fel'), 1, $neto, $neto);
        }
        if (!$items) {
            throw new Felcore_Error(__('El pedido no tiene montos que facturar.', 'felcore-fel'));
        }
        if (abs($suma - $suelto - $total) > 1) {
            /* translators: 1: suma de las líneas, 2: total del pedido */
            throw new Felcore_Error(sprintf(__('El detalle suma Q%1$s y el pedido Q%2$s. No se emite hasta que cuadren.', 'felcore-fel'), number_format(($suma - $suelto) / 100, 2), number_format($total / 100, 2)));
        }
        $acumulado = 0;
        $repartido = 0;
        foreach ($suelto ? $netos : array() as $i => $neto) {
            $acumulado += $neto;
            $parte = (int) round($suelto * $acumulado / $suma) - $repartido;
            $repartido += $parte;
            $items[$i]['descuento'] = round($items[$i]['descuento'] + $parte / 100, 2);
        }

        $direccion = implode(', ', array_filter(array($pedido->get_billing_address_1(), $pedido->get_billing_address_2(), $pedido->get_billing_city())));
        return $receptor + array(
            'establecimiento' => (int) Felcore_Conexion::ajustes()['establecimiento'],
            'direccion_receptor' => mb_substr($direccion ?: 'Ciudad', 0, 255),
            'items' => $items,
        ) + $credito + ($exporta ? self::exportacion($pedido, in_array('B', array_column($items, 'tipo'), true)) : array());
    }
}
