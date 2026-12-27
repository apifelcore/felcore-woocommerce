<?php
/** WooCommerce > FEL Guatemala: conexión y ajustes. */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.

class Felcore_Ajustes
{
    const PAGINA = 'felcore-fel';

    public static function iniciar()
    {
        add_action('admin_menu', function () {
            add_submenu_page('woocommerce', 'FEL Guatemala', 'FEL Guatemala', 'manage_woocommerce', self::PAGINA, array(__CLASS__, 'pagina'));
        }, 60);
        add_action('admin_post_felcore_ajustes', array(__CLASS__, 'recibir'));
        add_action('admin_notices', array(__CLASS__, 'avisos'));
        add_action('admin_init', function () {
            wp_add_privacy_policy_content('FELCORE FEL Guatemala', '<p>' . esc_html__('Para emitir la factura electrónica (FEL) que exige la SAT de Guatemala, enviamos a FELCORE SOLUTIONS su NIT, CUI o pasaporte, su nombre y dirección, y el detalle de su compra.', 'felcore-fel') . ' <a href="https://apifelcore.com/privacidad">' . esc_html__('Política de privacidad de FELCORE', 'felcore-fel') . '</a></p>');
        });
    }

    public static function url()
    {
        return admin_url('admin.php?page=' . self::PAGINA);
    }

    public static function avisar($mensaje, $tipo = 'error')
    {
        set_transient('felcore_aviso_' . get_current_user_id(), array($tipo, $mensaje), MINUTE_IN_SECONDS);
    }

    public static function avisos()
    {
        if (!current_user_can('edit_shop_orders')) {
            return;
        }
        $aviso = get_transient('felcore_aviso_' . get_current_user_id());
        if ($aviso) {
            delete_transient('felcore_aviso_' . get_current_user_id());
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($aviso[0]), esc_html($aviso[1]));
        }
        if (Felcore_Conexion::es_copia()) {
            printf('<div class="notice notice-warning"><p>%s</p></div>', esc_html__('FEL Guatemala está en pausa: la tienda cambió de dominio. Si esta es la tienda definitiva, desconéctela y vuelva a conectarla.', 'felcore-fel'));
        }
    }

    public static function recibir()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('No tiene permiso para cambiar estos ajustes.', 'felcore-fel'), 403);
        }
        check_admin_referer('felcore_ajustes');
        $texto = function ($campo) {
            return isset($_POST[$campo]) ? sanitize_text_field(wp_unslash($_POST[$campo])) : '';
        };
        try {
            switch ($texto('operacion')) {
                case 'entrar':
                    self::exigir_aceptacion();
                    // La contraseña se envía tal cual: sanearla podría alterarla.
                    Felcore_Conexion::entrar($texto('correo'), isset($_POST['contrasena']) ? (string) wp_unslash($_POST['contrasena']) : '');
                    break;
                case 'codigo':
                    self::exigir_aceptacion();
                    Felcore_Registro::pedir_codigo($texto('correo'));
                    self::avisar(__('Le enviamos un código de 6 dígitos a su correo.', 'felcore-fel'), 'success');
                    break;
                case 'reenviar':
                    Felcore_Registro::pedir_codigo(Felcore_Registro::exigir()['correo']);
                    self::avisar(__('Le enviamos otro código a su correo.', 'felcore-fel'), 'success');
                    break;
                case 'verificar':
                    Felcore_Registro::verificar($texto('codigo'));
                    break;
                case 'registrar':
                    // Las contraseñas se envían tal cual: sanearlas podría alterarlas.
                    $secreto = function ($campo) {
                        return isset($_POST[$campo]) ? (string) wp_unslash($_POST[$campo]) : '';
                    };
                    if ($secreto('contrasena') !== $secreto('contrasena2')) {
                        throw new Felcore_Error(__('Las contraseñas no coinciden.', 'felcore-fel'));
                    }
                    Felcore_Registro::completar(array(
                        'contrasena' => $secreto('contrasena'), 'nit' => $texto('nit'), 'telefono' => $texto('telefono'), 'permisos' => $texto('permisos'),
                        'password_fel' => $secreto('password_fel'), 'password_sat' => $secreto('password_sat'), 'codigo_2fa' => $texto('codigo_2fa'),
                    ));
                    self::avisar(__('Cuenta creada y tienda conectada con el plan FREE. Revise los ajustes y active la facturación.', 'felcore-fel'), 'success');
                    break;
                case 'cancelar_registro':
                    Felcore_Registro::cancelar();
                    break;
                case 'elegir':
                    Felcore_Conexion::elegir($texto('cliente'));
                    self::avisar(__('Tienda conectada. Revise los ajustes y active la facturación.', 'felcore-fel'), 'success');
                    break;
                case 'cancelar':
                    Felcore_Conexion::olvidar_cuenta();
                    break;
                case 'token':
                    self::exigir_aceptacion();
                    Felcore_Conexion::usar_token($texto('token'), $texto('nit'), '' !== $texto('sandbox'));
                    self::avisar(__('Tienda conectada. Revise los ajustes y active la facturación.', 'felcore-fel'), 'success');
                    break;
                case 'actualizar':
                    if ('token' === Felcore_Conexion::datos()['tipo']) {
                        Felcore_Conexion::actualizar_establecimientos();
                    } else {
                        Felcore_Conexion::actualizar();
                    }
                    break;
                case 'desconectar':
                    Felcore_Conexion::desconectar();
                    self::avisar(__('Tienda desconectada.', 'felcore-fel'), 'success');
                    break;
                case 'guardar':
                    $momento = $texto('momento');
                    $exportacion = Felcore_Conexion::ajustes()['exportacion'];
                    // Con la conexión por cuenta esos campos no se muestran: se conserva lo guardado.
                    if (isset($_POST['exportacion_lugar'])) {
                        $exportacion = array(
                            'activa' => '' !== $texto('exportacion_activa'),
                            'lugar' => mb_substr($texto('exportacion_lugar'), 0, 150),
                            'incoterm' => in_array($texto('exportacion_incoterm'), Felcore_Pedido::INCOTERMS, true) ? $texto('exportacion_incoterm') : 'DAP',
                            'nombre' => mb_substr($texto('exportacion_nombre'), 0, 70),
                            'codigo' => mb_substr($texto('exportacion_codigo'), 0, 17),
                        );
                        if ($exportacion['activa'] && '' === $exportacion['lugar']) {
                            throw new Felcore_Error(__('Escriba el lugar de expedición para activar la factura de exportación.', 'felcore-fel'));
                        }
                    }
                    update_option('felcore_ajustes', array(
                        'activa' => '' !== $texto('activa'),
                        'momento' => in_array($momento, array('crear', 'pago', 'completar', 'manual'), true) ? $momento : 'pago',
                        'establecimiento' => max(1, (int) $texto('establecimiento')),
                        'nombre' => '' !== $texto('nombre'),
                        'exportacion' => $exportacion,
                    ));
                    self::avisar(__('Ajustes guardados.', 'felcore-fel'), 'success');
                    break;
            }
        } catch (Felcore_Error $e) {
            self::avisar($e->getMessage());
        }
        $modo = isset($e) && 'cuenta_creada' === $e->codigo ? 'cuenta' : $texto('modo');
        // Tras un error se vuelve a la misma pestaña.
        wp_safe_redirect(in_array($modo, array('registro', 'cuenta', 'token'), true) ? add_query_arg('modo', $modo, self::url()) : self::url());
        exit;
    }

    private static function exigir_aceptacion()
    {
        if (empty($_POST['acepta'])) {
            throw new Felcore_Error(__('Acepte el envío de datos a FELCORE para continuar.', 'felcore-fel'));
        }
    }

    public static function pagina()
    {
        $d = Felcore_Conexion::datos();
        $cuenta = Felcore_Conexion::cuenta();
        echo '<div class="wrap"><h1>FEL Guatemala</h1>';
        if ($d['tipo']) {
            self::conectada($d);
        } elseif ($cuenta) {
            self::emisores($cuenta['clientes']);
        } else {
            self::sin_conexion();
        }
        echo '</div>';
    }

    private static function abrir($operacion)
    {
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="felcore_ajustes"><input type="hidden" name="operacion" value="%s">', esc_url(admin_url('admin-post.php')), esc_attr($operacion));
        wp_nonce_field('felcore_ajustes');
    }

    private static function abrir_modo($operacion, $modo = 'registro')
    {
        // Puede haber varios formularios en el mismo paso. Evite repetir el id de wp_nonce_field().
        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));
        echo '<input type="hidden" name="action" value="felcore_ajustes">';
        printf('<input type="hidden" name="operacion" value="%s">', esc_attr($operacion));
        printf('<input type="hidden" name="modo" value="%s">', esc_attr($modo));
        printf('<input type="hidden" name="_wpnonce" value="%s">', esc_attr(wp_create_nonce('felcore_ajustes')));
        wp_referer_field();
    }

    private static function campo($id, $etiqueta, $tipo = 'text', $atributos = array(), $ayuda = '', $obligatorio = true)
    {
        printf(
            '<tr><th scope="row"><label for="felcore_%1$s">%2$s</label></th><td><input type="%3$s" id="felcore_%1$s" name="%1$s" class="regular-text"%4$s',
            esc_attr($id),
            esc_html($etiqueta),
            esc_attr($tipo),
            $obligatorio ? ' required' : ''
        );
        if ($ayuda) {
            $atributos['aria-describedby'] = 'felcore_ayuda_' . $id;
        }
        foreach ($atributos as $nombre => $valor) {
            printf(' %s="%s"', esc_attr($nombre), esc_attr($valor));
        }
        echo '>';
        if ($ayuda) {
            printf('<p class="description" id="felcore_ayuda_%s">%s</p>', esc_attr($id), esc_html($ayuda));
        }
        echo '</td></tr>';
    }

    private static function aceptacion($id)
    {
        printf(
            '<p><label for="%1$s"><input type="checkbox" id="%1$s" name="acepta" value="1" required> %2$s</label> <a href="%3$s" target="_blank" rel="noopener">%4$s</a> · <a href="%5$s" target="_blank" rel="noopener">%6$s</a></p>',
            esc_attr($id),
            esc_html__('Acepto enviar a FELCORE los datos de mis facturas y compradores para certificarlas ante la SAT.', 'felcore-fel'),
            esc_url('https://apifelcore.com/terminos'),
            esc_html__('Términos y condiciones', 'felcore-fel'),
            esc_url('https://apifelcore.com/privacidad'),
            esc_html__('Política de privacidad', 'felcore-fel')
        );
    }

    private static function sin_conexion()
    {
        $modos = array(
            'registro' => __('Crear cuenta', 'felcore-fel'),
            'cuenta' => __('Ya tengo cuenta', 'felcore-fel'),
            'token' => __('Token de API o pruebas', 'felcore-fel'),
        );
        $modo = isset($_GET['modo']) ? sanitize_key(wp_unslash($_GET['modo'])) : '';
        if (!isset($modos[$modo])) {
            $modo = 'registro';
        }
        echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__('Conexión con FELCORE', 'felcore-fel') . '">';
        foreach ($modos as $valor => $nombre) {
            printf(
                '<a href="%s" class="nav-tab%s"%s>%s</a>',
                esc_url(add_query_arg('modo', $valor, self::url())),
                $modo === $valor ? ' nav-tab-active' : '',
                $modo === $valor ? ' aria-current="page"' : '',
                esc_html($nombre)
            );
        }
        echo '</nav>';

        if ('registro' === $modo) {
            self::registro();
            return;
        }
        if ('cuenta' === $modo) {
            echo '<h2>' . esc_html__('Conectar con mi cuenta de FELCORE', 'felcore-fel') . '</h2>';
            self::abrir_modo('entrar', $modo);
            echo '<table class="form-table" role="presentation">';
            self::campo('correo', __('Correo', 'felcore-fel'), 'email', array('autocomplete' => 'username'));
            self::campo('contrasena', __('Contraseña', 'felcore-fel'), 'password', array('autocomplete' => 'current-password'));
            echo '</table>';
            self::aceptacion('felcore_acepta_cuenta');
            submit_button(__('Continuar', 'felcore-fel'));
            echo '</form>';
            return;
        }
        echo '<h2>' . esc_html__('Conectar con un token de API o de pruebas', 'felcore-fel') . '</h2>';
        self::abrir_modo('token', $modo);
        echo '<table class="form-table" role="presentation">';
        self::campo('token', __('Token', 'felcore-fel'), 'password', array('autocomplete' => 'off'));
        self::campo('nit', __('NIT del emisor', 'felcore-fel'));
        echo '</table><p><label for="felcore_sandbox"><input type="checkbox" id="felcore_sandbox" name="sandbox" value="1"> ' . esc_html__('Es un token de pruebas: las facturas son simuladas y no llegan a la SAT.', 'felcore-fel') . '</label></p>';
        self::aceptacion('felcore_acepta_token');
        submit_button(__('Conectar', 'felcore-fel'), 'secondary');
        echo '</form>';
    }

    private static function registro()
    {
        $d = Felcore_Registro::datos();
        if (!$d) {
            echo '<p>' . esc_html__('Cree su cuenta de FELCORE sin salir de WordPress. Incluye un plan gratuito para empezar.', 'felcore-fel') . '</p>';
            self::abrir_modo('codigo');
            echo '<table class="form-table" role="presentation">';
            self::campo('correo', __('Correo', 'felcore-fel'), 'email', array('autocomplete' => 'email'));
            echo '</table>';
            self::aceptacion('felcore_acepta_registro');
            submit_button(__('Enviar código', 'felcore-fel'));
            echo '</form>';
            return;
        }
        if (Felcore_Registro::en_curso()) {
            echo '<div class="notice notice-info inline"><p>' . esc_html__('Estamos registrando su cuenta en la SAT. Puede tardar hasta 2 minutos.', 'felcore-fel') . ' ';
            printf('<a href="%s">%s</a></p></div>', esc_url(add_query_arg('modo', 'registro', self::url())), esc_html__('Actualizar', 'felcore-fel'));
            wp_print_inline_script_tag('setTimeout(function () { location.reload(); }, 10000);');
            return;
        }
        if (empty($d['verificado'])) {
            echo '<h2>' . esc_html__('Paso 2 de 3', 'felcore-fel') . '</h2>';
            self::abrir_modo('verificar');
            echo '<table class="form-table" role="presentation" style="overflow-wrap:anywhere">';
            self::campo('codigo', __('Código de verificación', 'felcore-fel'), 'text', array(
                'inputmode' => 'numeric', 'autocomplete' => 'one-time-code', 'maxlength' => 6, 'pattern' => '[0-9]{6}',
            ), sprintf(
                /* translators: %s: correo del comerciante. */
                __('Escriba el código de 6 dígitos que enviamos a %s.', 'felcore-fel'), $d['correo']
            ));
            echo '</table>';
            submit_button(__('Verificar', 'felcore-fel'));
            echo '</form>';
            self::abrir_modo('reenviar');
            submit_button(__('Enviar otro código', 'felcore-fel'), 'secondary', 'felcore_reenviar');
            echo '</form>';
        } else {
            self::datos_registro($d);
        }
        self::abrir_modo('cancelar_registro');
        submit_button(__('Usar otro correo', 'felcore-fel'), 'secondary', 'felcore_cancelar_registro');
        echo '</form>';
    }

    private static function datos_registro($d)
    {
        echo '<h2>' . esc_html__('Paso 3 de 3', 'felcore-fel') . '</h2>';
        self::abrir_modo('registrar');
        echo '<h3>' . esc_html__('Su cuenta', 'felcore-fel') . '</h3><table class="form-table" role="presentation">';
        printf('<tr><th scope="row">%s</th><td style="overflow-wrap:anywhere">%s</td></tr>', esc_html__('Correo', 'felcore-fel'), esc_html($d['correo']));
        $clave = array('autocomplete' => 'new-password', 'minlength' => 10, 'maxlength' => 72);
        self::campo('contrasena', __('Contraseña de FELCORE', 'felcore-fel'), 'password', $clave, __('Mínimo 10 caracteres, con letras y números. No use su contraseña de la SAT.', 'felcore-fel'));
        self::campo('contrasena2', __('Repita la contraseña', 'felcore-fel'), 'password', $clave);
        echo '</table><h3>' . esc_html__('Datos del emisor', 'felcore-fel') . '</h3><table class="form-table" role="presentation">';
        self::campo('nit', __('NIT del emisor', 'felcore-fel'), 'text', array('value' => $d['nit'] ?? ''));
        self::campo('telefono', __('Teléfono', 'felcore-fel'), 'tel', array(
            'value' => $d['telefono'] ?? '', 'inputmode' => 'numeric', 'maxlength' => 8, 'pattern' => '[0-9]{8}',
        ), __('Escriba los 8 dígitos sin espacios.', 'felcore-fel'));
        self::campo('password_fel', __('Contraseña de firma FEL', 'felcore-fel'), 'password', array('autocomplete' => 'off'));
        echo '</table>';
        self::permisos_sat($d);
        submit_button(__('Crear cuenta y conectar', 'felcore-fel'), 'primary', 'felcore_registrar');
        echo '<p role="status" id="felcore_estado"><span hidden>' . esc_html__('Registrando en la SAT. Puede tardar hasta 2 minutos; no cierre esta página.', 'felcore-fel') . '</span></p></form>';
        wp_print_inline_script_tag(<<<'JS'
(function () {
    const boton = document.getElementById('felcore_registrar');
    const automatico = document.getElementById('felcore_automatico');
    const instrucciones = document.getElementById('felcore_instrucciones');
    const video = instrucciones.querySelector('video');
    function mostrar() {
        const campos = document.getElementById('felcore_acceso_sat');
        campos.hidden = campos.disabled = !automatico.checked;
        boton.form.elements.password_sat.required = automatico.checked;
        instrucciones.hidden = automatico.checked;
        if (automatico.checked && !video.paused) {
            video.pause();
        }
    }
    boton.form.elements.permisos.forEach(radio => radio.addEventListener('change', mostrar));
    mostrar();
    boton.form.addEventListener('submit', function () {
        setTimeout(function () {
            boton.disabled = true;
            document.querySelector('#felcore_estado span').hidden = false;
        }, 0);
    });
})();
JS
        );
    }

    private static function permisos_sat($d)
    {
        $manual = 'manual' === ($d['permisos'] ?? '');
        echo '<h3 id="felcore_permisos">' . esc_html__('Permisos en la SAT', 'felcore-fel') . '</h3><fieldset aria-labelledby="felcore_permisos">';
        printf(
            '<p><label for="felcore_automatico"><input type="radio" name="permisos" id="felcore_automatico" value="automatico" aria-controls="felcore_acceso_sat" aria-describedby="felcore_ayuda_sat" %s> %s</label></p>',
            checked(!$manual, true, false), esc_html__('Automático', 'felcore-fel')
        );
        printf(
            '<p><label for="felcore_manual"><input type="radio" name="permisos" id="felcore_manual" value="manual" aria-controls="felcore_instrucciones" %s> %s</label></p></fieldset>',
            checked($manual, true, false), esc_html__('Manual', 'felcore-fel')
        );
        echo '<fieldset id="felcore_acceso_sat"' . ($manual ? ' hidden disabled' : '') . '>';
        echo '<p id="felcore_ayuda_sat">' . esc_html__('FELCORE entra una vez a Agencia Virtual, asigna los permisos OPERADOR-FEL y CONSULTA-FEL a FELCORE SOLUTIONS y los acepta. La contraseña y el código no se guardan.', 'felcore-fel') . '</p>';
        echo '<table class="form-table" role="presentation">';
        self::campo('password_sat', __('Contraseña de Agencia Virtual SAT', 'felcore-fel'), 'password', array('autocomplete' => 'off'), '', !$manual);
        self::campo('codigo_2fa', __('Código de doble factor (2FA) (opcional)', 'felcore-fel'), 'text', array(
            'inputmode' => 'numeric', 'autocomplete' => 'one-time-code',
        ), __('Solo si su cuenta de la SAT lo usa. Escríbalo justo antes de enviar.', 'felcore-fel'), false);
        echo '</table></fieldset>';
        echo '<div id="felcore_instrucciones"' . ($manual ? '' : ' hidden') . '><ol>';
        echo '<li>' . esc_html__('Entre a Agencia Virtual y vaya a Permisos delegados > Asignar permisos.', 'felcore-fel') . '</li>';
        echo '<li>';
        if (!empty($d['delegado_nit'])) {
            /* translators: %s: NIT de FELCORE SOLUTIONS. */
            printf(esc_html__('Busque a FELCORE SOLUTIONS por su NIT %s y asígnele OPERADOR-FEL y CONSULTA-FEL.', 'felcore-fel'), esc_html($d['delegado_nit']));
        } else {
            printf(
                /* translators: %s: enlace al sitio de soporte. */
                esc_html__('Solicite el NIT de FELCORE SOLUTIONS a soporte en %s. Busque a FELCORE SOLUTIONS por ese NIT y asígnele OPERADOR-FEL y CONSULTA-FEL.', 'felcore-fel'),
                '<a href="' . esc_url('https://apifelcore.com') . '" target="_blank" rel="noopener">apifelcore.com</a>'
            );
        }
        echo '</li><li>' . esc_html__('Indique la vigencia desde hoy hasta dentro de 20 años y guarde los permisos.', 'felcore-fel') . '</li></ol>';
        $video = 'https://apifelcore.com/videos/tutoriales/delegar-permisos-felcore-1080p.mp4';
        echo '<h4 id="felcore_titulo_video_sat">' . esc_html__('Cómo delegar permisos a FELCORE SOLUTIONS en SAT', 'felcore-fel') . '</h4>';
        echo '<video controls playsinline preload="none" aria-labelledby="felcore_titulo_video_sat" style="width:100%;max-width:640px;aspect-ratio:16/9" src="' . esc_url($video) . '"></video>';
        printf('<p><a href="%s" target="_blank" rel="noopener">%s</a></p></div>', esc_url($video), esc_html__('Abrir el video en otra pestaña', 'felcore-fel'));
    }

    private static function emisores($clientes)
    {
        echo '<h2>' . esc_html__('Elija el emisor de las facturas', 'felcore-fel') . '</h2>';
        self::abrir('elegir');
        echo '<p><label for="felcore_cliente">' . esc_html__('Emisor', 'felcore-fel') . '</label> <select id="felcore_cliente" name="cliente">';
        foreach ($clientes as $c) {
            printf('<option value="%d">%s (%s)</option>', (int) $c['id'], esc_html($c['nombre']), esc_html($c['nit']));
        }
        echo '</select></p>';
        submit_button(__('Conectar tienda', 'felcore-fel'));
        echo '</form>';
        self::abrir('cancelar');
        submit_button(__('Usar otra cuenta', 'felcore-fel'), 'secondary');
        echo '</form>';
    }

    private static function conectada($d)
    {
        $a = Felcore_Conexion::ajustes();
        if ($d['sandbox']) {
            echo '<div class="notice notice-info inline"><p>' . esc_html__('Modo de prueba: las facturas son simuladas y no llegan a la SAT.', 'felcore-fel') . '</p></div>';
        }
        echo '<h2>' . esc_html__('Conexión', 'felcore-fel') . '</h2><table class="form-table" role="presentation">';
        printf('<tr><th scope="row">%s</th><td>%s (%s)</td></tr>', esc_html__('Emisor', 'felcore-fel'), esc_html($d['emisor']), esc_html($d['nit']));
        if ('cuenta' === $d['tipo']) {
            printf('<tr><th scope="row">%s</th><td>%s', esc_html__('Plan', 'felcore-fel'), esc_html($d['plan'] ?: __('Sin plan activo', 'felcore-fel')));
            /* translators: %s: cantidad de solicitudes */
            echo '<br>' . esc_html(sprintf(__('%s solicitudes disponibles', 'felcore-fel'), number_format_i18n((int) $d['disponibles'])));
            if ($d['url_planes']) {
                printf('<br><a href="%s" target="_blank" rel="noopener">%s</a>', esc_url($d['url_planes']), esc_html__('Cambiar de plan', 'felcore-fel'));
            }
            echo '</td></tr>';
        }
        echo '</table>';
        self::abrir('actualizar');
        submit_button('cuenta' === $d['tipo'] ? __('Actualizar plan y establecimientos', 'felcore-fel') : __('Actualizar establecimientos', 'felcore-fel'), 'secondary', 'submit', false);
        echo '</form>';

        echo '<h2>' . esc_html__('Facturación', 'felcore-fel') . '</h2>';
        if ('GTQ' !== get_woocommerce_currency()) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('La moneda de la tienda no es el quetzal (GTQ). Solo se facturan pedidos en quetzales.', 'felcore-fel') . '</p></div>';
        }
        self::abrir('guardar');
        printf(
            '<table class="form-table" role="presentation"><tr><th scope="row">%s</th><td><label for="felcore_activa"><input type="checkbox" id="felcore_activa" name="activa" value="1" %s> %s</label></td></tr>',
            esc_html__('Estado', 'felcore-fel'),
            checked($a['activa'], true, false),
            esc_html__('Facturación FEL activa', 'felcore-fel')
        );
        echo '<tr><th scope="row"><label for="felcore_momento">' . esc_html__('Emitir la factura', 'felcore-fel') . '</label></th><td><select id="felcore_momento" name="momento">';
        foreach (array(
            'pago' => __('Cuando se paga el pedido', 'felcore-fel'),
            'crear' => __('Cuando se crea el pedido', 'felcore-fel'),
            'completar' => __('Cuando se completa el pedido', 'felcore-fel'),
            'manual' => __('Solo manualmente', 'felcore-fel'),
        ) as $valor => $nombre) {
            printf('<option value="%s" %s>%s</option>', esc_attr($valor), selected($a['momento'], $valor, false), esc_html($nombre));
        }
        echo '</select><p class="description">' . esc_html__('Contra entrega se considera pagado al completar el pedido.', 'felcore-fel') . '</p></td></tr>';
        echo '<tr><th scope="row"><label for="felcore_establecimiento">' . esc_html__('Establecimiento', 'felcore-fel') . '</label></th><td>';
        if ($d['establecimientos']) {
            echo '<select id="felcore_establecimiento" name="establecimiento">';
            foreach ($d['establecimientos'] as $numero => $nombre) {
                printf('<option value="%d" %s>%s</option>', (int) $numero, selected((int) $a['establecimiento'], (int) $numero, false), esc_html($numero . ' - ' . $nombre));
            }
            echo '</select>';
        } else {
            printf('<input type="number" min="1" id="felcore_establecimiento" name="establecimiento" class="small-text" value="%d">', (int) $a['establecimiento']);
        }
        printf(
            '</td></tr><tr><th scope="row">%s</th><td><label for="felcore_nombre"><input type="checkbox" id="felcore_nombre" name="nombre" value="1" %s> %s</label><p class="description">%s</p></td></tr></table>',
            esc_html__('NIT del comprador', 'felcore-fel'),
            checked($a['nombre'], true, false),
            esc_html__('Permitir consultar en el checkout el nombre registrado en la SAT', 'felcore-fel'),
            esc_html__('Agrega el botón «Consultar» para que el comprador confirme su NIT. Si escribe un NIT y no lo consulta, el pedido queda sin FEL y usted puede emitirla desde el pedido. Cada consulta usa una solicitud de su plan; el mismo número no se consulta de nuevo en 24 horas.', 'felcore-fel')
        );

        echo '<h2>' . esc_html__('Factura de exportación', 'felcore-fel') . '</h2>';
        if ('token' === $d['tipo']) {
            $e = $a['exportacion'];
            printf(
                '<table class="form-table" role="presentation"><tr><th scope="row">%s</th><td><label for="felcore_exportacion_activa"><input type="checkbox" id="felcore_exportacion_activa" name="exportacion_activa" value="1" %s> %s</label><p class="description">%s</p></td></tr>',
                esc_html__('Estado', 'felcore-fel'),
                checked($e['activa'], true, false),
                esc_html__('Emitir factura de exportación en los pedidos que se envían fuera de Guatemala', 'felcore-fel'),
                esc_html__('Se usa con consumidor final o pasaporte. Si el comprador proporciona NIT o CUI, se emite una factura local.', 'felcore-fel')
            );
            printf(
                '<tr><th scope="row"><label for="felcore_exportacion_lugar">%s</label></th><td><input type="text" id="felcore_exportacion_lugar" name="exportacion_lugar" class="regular-text" maxlength="150" value="%s"></td></tr>',
                esc_html__('Lugar de expedición', 'felcore-fel'),
                esc_attr($e['lugar'])
            );
            echo '<tr><th scope="row"><label for="felcore_exportacion_incoterm">' . esc_html__('Incoterm', 'felcore-fel') . '</label></th><td><select id="felcore_exportacion_incoterm" name="exportacion_incoterm">';
            foreach (Felcore_Pedido::INCOTERMS as $incoterm) {
                printf('<option value="%s" %s>%s</option>', esc_attr($incoterm), selected($e['incoterm'], $incoterm, false), esc_html($incoterm));
            }
            echo '</select></td></tr>';
            printf(
                '<tr><th scope="row"><label for="felcore_exportacion_nombre">%s</label></th><td><input type="text" id="felcore_exportacion_nombre" name="exportacion_nombre" class="regular-text" maxlength="70" value="%s"></td></tr>',
                esc_html__('Nombre del exportador (opcional)', 'felcore-fel'),
                esc_attr($e['nombre'])
            );
            printf(
                '<tr><th scope="row"><label for="felcore_exportacion_codigo">%s</label></th><td><input type="text" id="felcore_exportacion_codigo" name="exportacion_codigo" maxlength="17" value="%s"></td></tr></table>',
                esc_html__('Código de exportador (opcional)', 'felcore-fel'),
                esc_attr($e['codigo'])
            );
        } else {
            echo '<p>' . esc_html__('Por ahora la factura de exportación solo está disponible al conectar la tienda con un token de API.', 'felcore-fel') . '</p>';
        }
        submit_button();
        echo '</form><hr>';
        self::abrir('desconectar');
        submit_button(__('Desconectar', 'felcore-fel'), 'delete', 'submit', false);
        echo '</form>';
    }
}
