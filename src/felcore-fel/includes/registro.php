<?php
/** Registro de una cuenta de FELCORE desde el plugin: correo, código y datos del emisor. No guarda ninguna contraseña. */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.

class Felcore_Registro
{
    /** La SAT tarda de 1 a 2 minutos en asignar los permisos. */
    const ESPERA = 240;

    /** Avance del registro de este administrador: correo, verificacion, verificado, delegado_nit, nit, telefono, permisos, clave, desde. */
    public static function datos()
    {
        return get_transient(self::llave()) ?: array();
    }

    /** El alta se está haciendo ahora mismo, quizá en otra pestaña. */
    public static function en_curso()
    {
        return (self::datos()['desde'] ?? 0) > time() - self::ESPERA - 30;
    }

    public static function cancelar()
    {
        delete_transient(self::llave());
    }

    public static function pedir_codigo($correo)
    {
        $correo = sanitize_email($correo);
        if (!$correo) {
            throw new Felcore_Error(__('Escriba un correo válido.', 'felcore-fel'));
        }
        $r = Felcore_Api::llamar('POST', Felcore_Conexion::RUTA . '/registro/codigo', null, array('email' => $correo), array('espera' => 30));
        self::guardar(array('correo' => $correo, 'verificacion' => $r['data']['verificacion_id'], 'verificado' => false, 'clave' => wp_generate_uuid4()));
    }

    public static function verificar($codigo)
    {
        $d = self::exigir();
        $r = Felcore_Api::llamar('POST', Felcore_Conexion::RUTA . '/registro/verificar', null, array(
            'verificacion_id' => $d['verificacion'], 'codigo' => preg_replace('/\D/', '', $codigo),
        ), array('espera' => 30));
        self::guardar(array('verificado' => true, 'delegado_nit' => (string) ($r['data']['delegado_nit'] ?? '')) + $d);
    }

    /** $f: contrasena, nit, telefono, permisos (automatico o manual), password_fel, password_sat y codigo_2fa. */
    public static function completar($f)
    {
        $d = self::exigir();
        if (empty($d['verificado'])) {
            throw new Felcore_Error(__('Verifique primero su correo.', 'felcore-fel'));
        }
        if (self::en_curso()) {
            throw new Felcore_Error(__('El registro está en proceso. Espere un momento y recargue la página.', 'felcore-fel'));
        }
        $nit = Felcore_Api::normalizar($f['nit']);
        if ('CF' === $nit || !Felcore_Api::numero_valido($nit) || 13 === strlen($nit)) {
            throw new Felcore_Error(__('El NIT del emisor no es válido.', 'felcore-fel'));
        }
        $datos = array(
            'verificacion_id' => $d['verificacion'], 'email' => $d['correo'], 'password_cuenta' => $f['contrasena'],
            'nit' => $nit, 'telefono' => preg_replace('/\D/', '', $f['telefono']), 'password_fel' => $f['password_fel'],
            'permisos' => 'manual' === $f['permisos'] ? 'manual' : 'automatico',
        );
        if ('automatico' === $datos['permisos']) {
            $datos += array('password_sat' => $f['password_sat']) + array_filter(array('codigo_2fa' => preg_replace('/\D/', '', $f['codigo_2fa'])));
        }
        // Lo que no es secreto se conserva para no escribirlo otra vez si algo falla.
        $d = array('nit' => $nit, 'telefono' => $datos['telefono'], 'permisos' => $datos['permisos']) + $d;
        self::guardar(array('desde' => time()) + $d);
        // Si el servidor corta la espera del navegador, el registro sigue y al recargar se ve el resultado.
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(self::ESPERA + 60);
        }
        try {
            Felcore_Api::llamar('POST', Felcore_Conexion::RUTA . '/registro', null, $datos, array('espera' => self::ESPERA, 'clave' => $d['clave']));
        } catch (Felcore_Error $e) {
            // Un resultado incierto se reanuda con la misma clave; un rechazo definitivo necesita otra.
            $sigue = $e->incierto || !$e->enviado || 429 === $e->status || 'operation_pending' === $e->codigo;
            self::guardar(array('desde' => 0, 'clave' => $sigue ? $d['clave'] : wp_generate_uuid4()) + $d);
            if ($e->incierto) {
                throw new Felcore_Error(__('La SAT aún no confirma el registro. Espere unos minutos y vuelva a enviar el formulario con los mismos datos.', 'felcore-fel'), $e->status, true);
            }
            throw $e;
        }
        self::cancelar();
        try {
            Felcore_Conexion::entrar($d['correo'], $f['contrasena']);
            $clientes = Felcore_Conexion::cuenta()['clientes'];
            if (1 === count($clientes)) {
                Felcore_Conexion::elegir($clientes[0]['id']);
            }
        } catch (Felcore_Error $e) {
            throw new Felcore_Error(__('Su cuenta ya está creada, pero no se pudo conectar la tienda. Inicie sesión con su correo y contraseña.', 'felcore-fel'), $e->status, false, 'cuenta_creada');
        }
    }

    /** Datos del registro empezado, o error si ya venció. */
    public static function exigir()
    {
        $d = self::datos();
        if (!$d) {
            throw new Felcore_Error(__('El registro venció. Empiece de nuevo con su correo.', 'felcore-fel'));
        }
        return $d;
    }

    private static function guardar($d)
    {
        set_transient(self::llave(), $d, DAY_IN_SECONDS);
    }

    private static function llave()
    {
        return 'felcore_registro_' . get_current_user_id();
    }
}
