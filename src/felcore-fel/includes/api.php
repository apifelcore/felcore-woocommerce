<?php
/** Cliente HTTP de FELCORE y reglas fiscales que no dependen de WooCommerce. */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.

class Felcore_Error extends Exception
{
    public $status;

    /** No se sabe si la SAT emitió. */
    public $incierto;

    public $codigo;

    /** La solicitud pudo llegar a FELCORE. */
    public $enviado;

    public function __construct($mensaje, $status = 0, $incierto = false, $codigo = null, $enviado = true)
    {
        parent::__construct($mensaje);
        $this->status = $status;
        $this->incierto = $incierto;
        $this->codigo = $codigo;
        $this->enviado = $enviado;
    }
}

class Felcore_Api
{
    /** La SAT puede tardar; FELCORE corta antes con 504. */
    const ESPERA = 150;

    const LIMITE_CF = 250000;

    public static function llamar($metodo, $ruta, $token = null, $datos = null, $opciones = array())
    {
        $cabeceras = array('Accept' => 'application/json');
        if ($token) {
            $cabeceras['Authorization'] = 'Bearer ' . $token;
        }
        if (!empty($opciones['clave'])) {
            $cabeceras['Idempotency-Key'] = $opciones['clave'];
        }
        $args = array(
            'method' => $metodo,
            'headers' => $cabeceras,
            'timeout' => isset($opciones['espera']) ? $opciones['espera'] : self::ESPERA,
            'redirection' => 0,
        );
        if (null !== $datos) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($datos);
        }

        $respuesta = wp_remote_request(rtrim(FELCORE_FEL_URL, '/') . $ruta, $args);
        if (is_wp_error($respuesta)) {
            // Sin DNS, puerto cerrado o TLS inválido: no salió nada. Cualquier otro corte es dudoso.
            $enviado = 'http_request_not_executed' !== $respuesta->get_error_code()
                && !preg_match('/cURL error (5|6|7|35|51|58|60|77):/', $respuesta->get_error_message());
            throw new Felcore_Error(
                $enviado ? __('FELCORE no respondió a tiempo.', 'felcore-fel') : __('No se pudo conectar con FELCORE.', 'felcore-fel'),
                0,
                $enviado && 'POST' === $metodo,
                null,
                $enviado
            );
        }

        $status = (int) wp_remote_retrieve_response_code($respuesta);
        $contenido = wp_remote_retrieve_body($respuesta);
        $exito = $status >= 200 && $status < 300;
        if ($exito && !empty($opciones['binario'])) {
            return $contenido;
        }
        $cuerpo = json_decode($contenido, true);
        if ($exito && 204 !== $status && !is_array($cuerpo)) {
            // Un proxy pudo responder en lugar de FELCORE: no confirma nada.
            throw new Felcore_Error(__('FELCORE devolvió una respuesta que no se pudo leer.', 'felcore-fel'), $status, true);
        }
        $cuerpo = is_array($cuerpo) ? $cuerpo : array();
        if ($exito && false !== ($cuerpo['success'] ?? null) && false !== ($cuerpo['ok'] ?? null)) {
            return $cuerpo;
        }

        $error = is_array($cuerpo['error'] ?? null) ? $cuerpo['error'] : array();
        /* translators: %s: código de estado HTTP */
        $mensaje = $error['message'] ?? $cuerpo['message'] ?? sprintf(__('Error de FELCORE (%s).', 'felcore-fel'), $status);
        $detalle = $error['details'] ?? $cuerpo['errors'] ?? $error['errors'] ?? null;
        if (is_array($detalle) && $detalle) {
            $primero = reset($detalle);
            $mensaje .= ' ' . (is_array($primero) ? (string) reset($primero) : (string) $primero);
        }
        $codigo = $error['code'] ?? null;
        $incierto = 408 === $status || $status >= 500
            || true === ($error['resultado_indeterminado'] ?? null)
            || in_array($codigo, array('sat_result_uncertain', 'operation_in_progress'), true);
        throw new Felcore_Error(mb_substr((string) $mensaje, 0, 500), $status, $incierto, $codigo);
    }

    public static function normalizar($valor)
    {
        $v = preg_replace('/[\s-]/', '', strtoupper((string) $valor));
        return in_array($v, array('', 'CF', 'C/F'), true) ? 'CF' : $v;
    }

    /** nit_receptor o cui_receptor; null si no es NIT ni CUI. CF no identifica a nadie. */
    public static function identificacion($valor)
    {
        if (preg_match('/^\d{13}$/', $valor)) {
            return array('cui_receptor' => $valor);
        }
        if (preg_match('/^\d{1,12}K?$/', $valor)) {
            return array('nit_receptor' => $valor);
        }
        return null;
    }

    /** Dígito verificador del NIT (módulo 11); un CUI solo se revisa por longitud. */
    public static function numero_valido($valor)
    {
        if (preg_match('/^\d{13}$/', $valor)) {
            return true;
        }
        if (!preg_match('/^(\d{1,11})([\dK])$/', $valor, $partes)) {
            return false;
        }
        $suma = 0;
        $largo = strlen($partes[1]);
        for ($i = 0; $i < $largo; $i++) {
            $suma += (int) $partes[1][$i] * ($largo + 1 - $i);
        }
        $digito = (11 - $suma % 11) % 11;
        return $partes[2] === (10 === $digito ? 'K' : (string) $digito);
    }

    /** Receptor del documento. La SAT solo admite CF por menos de Q2,500.00. */
    public static function receptor($valor, $centavos)
    {
        $receptor = self::normalizar($valor);
        if ('CF' === $receptor) {
            if ($centavos >= self::LIMITE_CF) {
                throw new Felcore_Error(__('La SAT no permite consumidor final (CF) desde Q2,500.00. Ingrese el NIT o CUI del comprador.', 'felcore-fel'));
            }
            return array('nit_receptor' => 'CF');
        }
        $identificacion = self::identificacion($receptor);
        if (!$identificacion) {
            /* translators: %s: número escrito por el comprador */
            throw new Felcore_Error(sprintf(__('"%s" no es un NIT ni un CUI válido.', 'felcore-fel'), $receptor));
        }
        return $identificacion;
    }
}
