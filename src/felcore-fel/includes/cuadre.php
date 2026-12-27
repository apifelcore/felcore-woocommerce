<?php
/**
 * Mantiene lo facturado igual que el pedido después de emitir:
 * - Cancelado, fallido o reembolsado por completo: anula las notas de crédito y después la factura.
 * - Reembolso parcial con NIT o CUI: nota de crédito ligada a la factura.
 * - Reembolso parcial con CF, de un pequeño contribuyente o de una exportación, que no admiten nota de crédito: anula y emite por lo que queda.
 * - Productos agregados, quitados o cambiados: solo cuando lo pide una persona, anula y emite con el pedido actual.
 * Da un paso a la vez; al terminar cada documento se vuelve a revisar el pedido.
 */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.

class Felcore_Cuadre
{
    public static function iniciar()
    {
        add_action('woocommerce_order_refunded', array(__CLASS__, 'programar'));
        add_action('woocommerce_refund_deleted', function ($reembolso_id, $pedido_id) {
            Felcore_Cuadre::programar($pedido_id);
        }, 10, 2);
        foreach (array('cancelled', 'refunded', 'failed') as $estado) {
            add_action('woocommerce_order_status_' . $estado, array(__CLASS__, 'programar'), 20);
        }
        add_action('felcore_cuadrar', array(__CLASS__, 'automatico'));
    }

    /** Con emisión manual no se anula ni se emite nada solo: el panel del pedido muestra lo pendiente. */
    public static function programar($pedido_id)
    {
        if ('manual' !== Felcore_Conexion::ajustes()['momento'] && Felcore_Documentos::del_pedido($pedido_id)) {
            self::encolar($pedido_id);
        }
    }

    /** Sin exigir unicidad: un reembolso que llega durante un cuadre necesita el suyo. Repetirlo no duplica nada. */
    public static function encolar($pedido_id)
    {
        as_enqueue_async_action('felcore_cuadrar', array((int) $pedido_id), 'felcore');
    }

    public static function automatico($pedido_id)
    {
        try {
            self::ejecutar($pedido_id);
        } catch (Felcore_Error $e) {
            /* translators: %s: motivo */
            wc_get_order($pedido_id)->add_order_note(sprintf(__('FEL: la factura no coincide con el pedido. %s', 'felcore-fel'), $e->getMessage()));
        }
    }

    /** $manual: lo pidió una persona, así que también repite las notas de crédito rechazadas o anuladas. */
    public static function ejecutar($pedido_id, $manual = false)
    {
        $pedido = wc_get_order($pedido_id);
        if (!$pedido || !Felcore_Conexion::lista()) {
            return;
        }
        $reembolsos = Felcore_Pedido::reembolsos($pedido);
        $cerrado = self::cerrado($pedido, $reembolsos);
        foreach (Felcore_Documentos::del_pedido($pedido_id) as $d) {
            if ((bool) $d->sandbox !== (bool) Felcore_Conexion::datos()['sandbox']) {
                continue;
            }
            if ($cerrado && 'pending' === $d->estado) {
                Felcore_Documentos::descartar($d);
            } elseif ('annulled' === $d->estado && $d->tras_anular) {
                // Si ya hay una factura más reciente, otro proceso hizo este paso.
                if ('emitir' === $d->tras_anular && !$cerrado && Felcore_Documentos::factura($pedido_id)->id === $d->id) {
                    try {
                        Felcore_Documentos::emitir($pedido);
                    } catch (Felcore_Error $e) {
                        // Ya se emitió: otro proceso llegó primero.
                        unset($e);
                    }
                }
                // Lo pidió una persona: al anular la nota de crédito sigue con la factura.
                $manual = $manual || 'rehacer' === $d->tras_anular;
                // Después de emitir: si el proceso muere antes, la revisión periódica lo repite.
                Felcore_Documentos::continuado($d->id);
            }
        }

        $paso = self::paso($pedido, Felcore_Documentos::del_pedido($pedido_id), $reembolsos, $manual);
        if ($paso && 'nota' === $paso['accion'] && '' === $paso['documento']->tipo_dte) {
            // Por token la emisión no informa el tipo certificado, y FPEQ no admite nota de crédito.
            Felcore_Documentos::consultar_tipo($paso['documento']);
            $paso = self::paso($pedido, Felcore_Documentos::del_pedido($pedido_id), $reembolsos, $manual);
        }
        if (!$paso) {
            return;
        }
        if ('avisar' === $paso['accion']) {
            throw new Felcore_Error(__('Los productos cambiaron después de facturar. Cuando termine de editar el pedido, pulse «Actualizar la factura».', 'felcore-fel'));
        }
        if ('nota' === $paso['accion']) {
            Felcore_Documentos::nota_credito($pedido, $paso['documento'], $paso['reembolso']);
            return;
        }
        if ('emitir' === $paso['luego']) {
            // Los datos y el saldo se revisan antes de anular, para no dejar el pedido sin factura.
            Felcore_Pedido::cuerpo($pedido, $reembolsos);
            Felcore_Conexion::exigir_saldo(2);
        }
        Felcore_Documentos::anular($paso['documento']->id, $paso['motivo'], $paso['luego']);
    }

    /** Qué hará el botón del panel; vacío si lo facturado coincide con el pedido. */
    public static function pendiente(WC_Order $pedido)
    {
        $paso = self::paso($pedido, Felcore_Documentos::del_pedido($pedido->get_id()), Felcore_Pedido::reembolsos($pedido), true);
        if (!$paso) {
            return '';
        }
        if ('nota' === $paso['accion']) {
            /* translators: %s: monto en quetzales */
            return sprintf(__('Hay un reembolso de Q%s sin nota de crédito.', 'felcore-fel'), number_format((float) $paso['reembolso']->get_amount(), 2))
                . ('' === $paso['documento']->tipo_dte ? ' ' . __('Si el emisor es pequeño contribuyente, se anulará la factura y se emitirá otra por lo que queda.', 'felcore-fel') : '');
        }
        if (in_array($paso['luego'], array('emitir', 'rehacer'), true) && self::cambio($pedido, Felcore_Documentos::factura($pedido->get_id()))) {
            return __('Los productos cambiaron después de facturar. Se anulará la factura y se emitirá otra con el pedido actual.', 'felcore-fel');
        }
        if ('emitir' === $paso['luego']) {
            return __('Hay un reembolso que la factura no refleja. Se anulará y se emitirá otra por lo que queda.', 'felcore-fel');
        }
        return 'NCRE' === $paso['documento']->tipo
            ? __('Hay una nota de crédito que ya no corresponde al pedido. Se anulará.', 'felcore-fel')
            : __('El pedido está cancelado, fallido o reembolsado por completo. Se anulará la factura.', 'felcore-fel');
    }

    /** Las facturas anteriores a la versión 0.4.0 no guardaron la huella: no se comparan. */
    private static function cambio(WC_Order $pedido, $factura)
    {
        return $factura->huella && Felcore_Pedido::huella($pedido) !== $factura->huella;
    }

    private static function cerrado(WC_Order $pedido, $reembolsos)
    {
        // Si se factura al crear el pedido, un pago fallido puede reintentarse: esa factura no se anula sola.
        $fallido = $pedido->has_status('failed') && 'crear' !== Felcore_Conexion::ajustes()['momento'];
        return $fallido || $pedido->has_status(array('cancelled', 'refunded')) || Felcore_Pedido::restante($pedido, $reembolsos) <= 0;
    }

    /** El siguiente paso, o null si no hay nada que hacer o hay un documento en curso. */
    private static function paso(WC_Order $pedido, $documentos, $reembolsos, $manual)
    {
        $factura = null;
        $notas = array();
        $intentados = array();
        foreach ($documentos as $d) {
            if (in_array($d->estado, Felcore_Documentos::EN_CURSO, true)) {
                return null;
            }
            // Una factura de prueba no se cuadra con la conexión real, ni al revés.
            if ((bool) $d->sandbox !== (bool) Felcore_Conexion::datos()['sandbox']) {
                continue;
            }
            if ('NCRE' === $d->tipo) {
                $intentados = array_merge($intentados, self::ids($d));
            }
            if ('issued' === $d->estado && 'NCRE' === $d->tipo) {
                $notas[] = $d;
            } elseif ('issued' === $d->estado) {
                $factura = $d;
            }
        }
        if (!$factura) {
            return null;
        }
        $anular = function ($motivo, $luego) use ($factura, $notas) {
            // La SAT no anula una factura con notas de crédito vigentes: primero las notas.
            return array('accion' => 'anular', 'documento' => $notas ? $notas[0] : $factura, 'motivo' => $motivo, 'luego' => $notas ? 'cuadrar' : $luego);
        };
        if (self::cerrado($pedido, $reembolsos)) {
            /* translators: %s: número de pedido */
            return $anular(sprintf(__('Pedido %s cancelado, fallido o reembolsado', 'felcore-fel'), $pedido->get_order_number()), '');
        }

        if (self::cambio($pedido, $factura)) {
            if (!$manual) {
                // Puede estar a media edición: no se anula nada sin que alguien lo confirme.
                return array('accion' => 'avisar');
            }
            /* translators: %s: número de pedido */
            $paso = $anular(sprintf(__('Cambio en los productos del pedido %s', 'felcore-fel'), $pedido->get_order_number()), 'emitir');
            return $notas ? array('luego' => 'rehacer') + $paso : $paso;
        }

        $actuales = array_keys($reembolsos);
        $con_nota = array();
        foreach ($notas as $nota) {
            if (array_diff(self::ids($nota), $actuales)) {
                /* translators: %s: número de pedido */
                return array('accion' => 'anular', 'documento' => $nota, 'motivo' => sprintf(__('Se eliminó el reembolso del pedido %s', 'felcore-fel'), $pedido->get_order_number()), 'luego' => 'cuadrar');
            }
            $con_nota = array_merge($con_nota, self::ids($nota));
        }
        $sobran = array_diff(self::ids($factura), $actuales);
        $faltan = array_values(array_diff($actuales, self::ids($factura), $con_nota));
        if (!$sobran && !$faltan) {
            return null;
        }
        if ($sobran || 'CF' === $factura->receptor || Felcore_Documentos::es_exportacion($factura) || in_array($factura->tipo_dte, array('FPEQ', 'FCAP'), true)) {
            /* translators: %s: número de pedido */
            return $anular(sprintf(__('Devolución o cambio en el pedido %s', 'felcore-fel'), $pedido->get_order_number()), 'emitir');
        }
        if (!$manual) {
            // Una nota rechazada, o que el comercio anuló, no se repite sola.
            $faltan = array_values(array_diff($faltan, $intentados));
        }
        return $faltan ? array('accion' => 'nota', 'documento' => $factura, 'reembolso' => $reembolsos[$faltan[0]]) : null;
    }

    private static function ids($d)
    {
        return array_map('intval', array_filter(explode(',', $d->reembolsos)));
    }
}
