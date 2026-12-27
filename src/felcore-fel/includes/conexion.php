<?php
/** Conexión de la tienda con FELCORE. El token se guarda cifrado y nunca llega al navegador. */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.

class Felcore_Conexion
{
    const OPCION = 'felcore_conexion';

    const RUTA = '/v2/woocommerce';

    public static function datos()
    {
        return wp_parse_args(get_option(self::OPCION, array()), array(
            'tipo' => '', 'token' => '', 'sandbox' => false, 'nit' => '', 'emisor' => '', 'sitio' => '',
            'establecimientos' => array(), 'plan' => '', 'disponibles' => null, 'url_planes' => '',
        ));
    }

    public static function ajustes()
    {
        return wp_parse_args(get_option('felcore_ajustes', array()), array(
            'activa' => false, 'momento' => 'pago', 'establecimiento' => 1, 'nombre' => false,
            'exportacion' => array('activa' => false, 'lugar' => '', 'incoterm' => 'DAP', 'nombre' => '', 'codigo' => ''),
        ));
    }

    /** FELCORE solo admite el complemento de exportación con la conexión por token. */
    public static function exportacion_activa()
    {
        $e = self::ajustes()['exportacion'];
        return $e['activa'] && $e['lugar'] && 'token' === self::datos()['tipo'];
    }

    /** Una copia de la tienda en otro dominio (pruebas, migración) no debe emitir facturas reales. */
    public static function es_copia()
    {
        $d = self::datos();
        return $d['tipo'] && $d['sitio'] !== self::sitio();
    }

    public static function lista()
    {
        $d = self::datos();
        return $d['tipo'] && self::ajustes()['activa'] && !self::es_copia();
    }

    public static function instancia()
    {
        $uuid = get_option('felcore_instancia');
        if (!$uuid) {
            $uuid = wp_generate_uuid4();
            update_option('felcore_instancia', $uuid, false);
        }
        return $uuid;
    }

    public static function llamar($metodo, $ruta, $datos = null, $opciones = array())
    {
        $d = self::datos();
        $token = self::descifrar($d['token']);
        if (!$token) {
            // Si cambian las claves de wp-config.php, el token guardado ya no se puede leer.
            throw new Felcore_Error($d['tipo'] ? __('Cambiaron las claves de seguridad de WordPress. Desconecte la tienda y vuelva a conectarla con FELCORE.', 'felcore-fel') : __('Conecte la tienda con FELCORE.', 'felcore-fel'), 401, false, null, false);
        }
        if (self::es_copia()) {
            throw new Felcore_Error(__('La tienda cambió de dominio. Vuelva a conectarla con FELCORE.', 'felcore-fel'), 401, false, null, false);
        }
        return Felcore_Api::llamar($metodo, $ruta, $token, $datos, $opciones);
    }

    /** Inicia sesión y deja la cuenta lista para elegir emisor. La contraseña no se guarda. */
    public static function entrar($correo, $contrasena)
    {
        $sesion = Felcore_Api::llamar('POST', self::RUTA . '/login', null, array(
            'email' => $correo, 'password' => $contrasena, 'instance_uuid' => self::instancia(),
        ), array('espera' => 30));
        $token = $sesion['data']['access_token'];
        $clientes = array();
        $pagina = 1;
        do {
            $r = Felcore_Api::llamar('GET', self::RUTA . '/clientes?per_page=100&page=' . $pagina++, $token, null, array('espera' => 30));
            $clientes = array_merge($clientes, $r['data']['clientes']);
        } while ($r['data']['clientes'] && count($clientes) < $r['data']['total']);
        if (!$clientes) {
            self::cerrar_cuenta($token);
            throw new Felcore_Error(__('Su cuenta de FELCORE no tiene emisores registrados.', 'felcore-fel'));
        }
        set_transient(self::sesion(), array('token' => self::cifrar($token), 'clientes' => $clientes), 10 * MINUTE_IN_SECONDS);
    }

    public static function elegir($cliente)
    {
        $cuenta = self::cuenta();
        $token = $cuenta ? self::descifrar($cuenta['token']) : '';
        if (!$token) {
            throw new Felcore_Error(__('La sesión venció. Inicie sesión de nuevo.', 'felcore-fel'));
        }
        $r = Felcore_Api::llamar('POST', self::RUTA . '/conexiones', $token, array(
            'company_id' => get_current_blog_id(), 'cliente_id' => (int) $cliente,
        ), array('espera' => 30));
        self::guardar(array('tipo' => 'cuenta', 'token' => self::cifrar($r['data']['access_token']), 'sitio' => self::sitio()));
        self::olvidar_cuenta();
        self::actualizar();
    }

    /** Token de API o del sandbox. Una consulta de nombre confirma el token y el NIT sin emitir nada. */
    public static function usar_token($token, $nit, $sandbox)
    {
        $token = trim($token);
        $nit = Felcore_Api::normalizar($nit);
        if (!$token || 'CF' === $nit) {
            throw new Felcore_Error(__('Ingrese el token y el NIT del emisor.', 'felcore-fel'));
        }
        $r = Felcore_Api::llamar('POST', '/fel/nombre-receptor', $token, array(
            'nit' => $nit, 'nit_receptor' => $sandbox ? 'CF' : $nit,
        ), array('espera' => 60));
        // El modo de prueba lo decide el token: FELCORE marca toda respuesta simulada.
        if ((true === ($r['sandbox'] ?? null)) !== (bool) $sandbox) {
            throw new Felcore_Error($sandbox
                ? __('Este token emite facturas reales en la SAT. Desmarque la opción de token de pruebas.', 'felcore-fel')
                : __('Es un token de pruebas: las facturas son simuladas. Marque la opción de token de pruebas.', 'felcore-fel'));
        }
        self::guardar(array(
            'tipo' => 'token', 'token' => self::cifrar($token), 'sandbox' => (bool) $sandbox,
            'nit' => $nit, 'emisor' => get_bloginfo('name'), 'sitio' => self::sitio(),
        ));
        try {
            self::actualizar_establecimientos();
        } catch (Felcore_Error $e) {
            // La conexión ya es válida: sin la lista, el número se escribe a mano.
            return;
        }
    }

    /** Con la conexión por token solo se conocen los establecimientos, no el plan. */
    public static function actualizar_establecimientos()
    {
        $d = self::datos();
        $r = self::llamar('POST', '/fel/establecimientos', array('nit' => $d['nit']), array('espera' => 30));
        $establecimientos = array_column($r['data']['establecimientos'] ?? array(), 'nombre', 'numero');
        self::guardar(array_merge($d, array('establecimientos' => $establecimientos)));
        self::ajustar_establecimiento($establecimientos);
    }

    public static function actualizar()
    {
        $d = self::datos();
        if ('cuenta' !== $d['tipo']) {
            return;
        }
        $c = self::llamar('GET', self::RUTA . '/cuenta', null, array('espera' => 30))['data'];
        $establecimientos = array();
        foreach ($c['establecimientos'] ?? array() as $e) {
            $establecimientos[(int) $e['numero']] = (string) ($e['name'] ?? '');
        }
        self::guardar(array_merge($d, array(
            'nit' => Felcore_Api::normalizar($c['cliente']['nit']),
            'emisor' => $c['cliente']['nombre'],
            'establecimientos' => $establecimientos,
            'plan' => $c['plan']['nombre'] ?? '',
            'disponibles' => $c['plan']['solicitudes_disponibles'] ?? 0,
            'url_planes' => $c['url_planes'] ?? '',
        )));
        self::ajustar_establecimiento($establecimientos);
    }

    /** Si el establecimiento elegido ya no existe, usa el primero. */
    private static function ajustar_establecimiento($establecimientos)
    {
        $ajustes = self::ajustes();
        if ($establecimientos && !isset($establecimientos[$ajustes['establecimiento']])) {
            $ajustes['establecimiento'] = key($establecimientos);
            update_option('felcore_ajustes', $ajustes);
        }
    }

    /** Nombre registrado en la SAT. Cada consulta gasta una solicitud: se guarda un día. */
    public static function nombre($nit)
    {
        $nombre = self::nombre_guardado($nit);
        if (get_transient('felcore_sin_nombre_' . $nit)) {
            throw new Felcore_Error(__('La SAT no encontró este NIT o CUI. Revise el número.', 'felcore-fel'), 404);
        }
        if ('' === $nombre) {
            $d = self::datos();
            $receptor = Felcore_Api::identificacion($nit);
            $r = 'cuenta' === $d['tipo']
                ? self::llamar('POST', self::RUTA . '/receptores/nombre', $receptor, array('espera' => 30))
                : self::llamar('POST', '/fel/nombre-receptor', $receptor + array('nit' => $d['nit']), array('espera' => 30));
            $nombre = trim((string) ($r['data']['nombre'] ?? ''));
            if ('' === $nombre) {
                set_transient('felcore_sin_nombre_' . $nit, 1, 10 * MINUTE_IN_SECONDS);
                throw new Felcore_Error(__('La SAT no encontró este NIT o CUI. Revise el número.', 'felcore-fel'), 404);
            }
            set_transient('felcore_nombre_' . $nit, $nombre, DAY_IN_SECONDS);
        }
        return $nombre;
    }

    public static function nombre_guardado($nit)
    {
        return (string) get_transient('felcore_nombre_' . $nit);
    }

    /** Ya se sabe el nombre, o que no existe: preguntar de nuevo no gasta una solicitud. */
    public static function consultado($nit)
    {
        return '' !== self::nombre_guardado($nit) || get_transient('felcore_sin_nombre_' . $nit);
    }

    /** Por token FELCORE no informa el saldo; con cuenta se consulta sin gastar solicitudes. */
    public static function exigir_saldo($solicitudes)
    {
        self::actualizar();
        $d = self::datos();
        if ('cuenta' === $d['tipo'] && (int) $d['disponibles'] < $solicitudes) {
            /* translators: %d: cantidad de solicitudes */
            throw new Felcore_Error(sprintf(__('Su plan de FELCORE no tiene las %d solicitudes necesarias para anular y emitir de nuevo.', 'felcore-fel'), $solicitudes));
        }
    }

    public static function desconectar()
    {
        if (Felcore_Documentos::en_curso()) {
            throw new Felcore_Error(__('Hay facturas en cola, en proceso o por verificar. Espere a que terminen antes de desconectar.', 'felcore-fel'));
        }
        // La copia de una tienda no debe revocar el token de la original.
        if ('cuenta' === self::datos()['tipo'] && !self::es_copia()) {
            try {
                self::llamar('DELETE', self::RUTA . '/token', null, array('espera' => 30));
            } catch (Felcore_Error $e) {
                if (401 !== $e->status) {
                    throw $e;
                }
            }
        }
        if (self::es_copia()) {
            delete_option('felcore_instancia');
        }
        delete_option(self::OPCION);
        update_option('felcore_ajustes', array_merge(self::ajustes(), array('activa' => false)));
    }

    public static function olvidar_cuenta()
    {
        $cuenta = self::cuenta();
        if ($cuenta) {
            self::cerrar_cuenta(self::descifrar($cuenta['token']));
            delete_transient(self::sesion());
        }
    }

    /** El token de la cuenta solo sirve para conectar: se revoca. */
    private static function cerrar_cuenta($token)
    {
        try {
            Felcore_Api::llamar('DELETE', self::RUTA . '/token', $token, null, array('espera' => 15));
        } catch (Felcore_Error $e) {
            return;
        }
    }

    /** Cuenta de FELCORE abierta por este administrador mientras elige el emisor. */
    public static function cuenta()
    {
        return get_transient(self::sesion());
    }

    private static function sesion()
    {
        return 'felcore_cuenta_' . get_current_user_id();
    }

    private static function guardar($datos)
    {
        update_option(self::OPCION, $datos, false);
    }

    private static function sitio()
    {
        // Sin protocolo ni barra final: pasar de http a https no convierte la tienda en una copia.
        return untrailingslashit(preg_replace('#^https?://#i', '', strtolower(home_url())));
    }

    private static function llave()
    {
        return hash('sha256', 'felcore-fel' . wp_salt('auth'), true);
    }

    private static function cifrar($texto)
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($texto, $nonce, self::llave()));
    }

    private static function descifrar($texto)
    {
        $bruto = base64_decode((string) $texto, true);
        if (!$bruto || strlen($bruto) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $nonce = substr($bruto, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return (string) sodium_crypto_secretbox_open(substr($bruto, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::llave());
    }
}
