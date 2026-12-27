<?php
/** WooCommerce > FEL Guatemala: conexión y ajustes. */

defined('ABSPATH') || exit;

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
                    Felcore_Conexion::actualizar();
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
        wp_safe_redirect(self::url());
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

    private static function campo($id, $etiqueta, $tipo = 'text', $extra = '')
    {
        printf(
            '<tr><th scope="row"><label for="felcore_%1$s">%2$s</label></th><td><input type="%3$s" id="felcore_%1$s" name="%1$s" class="regular-text" required %4$s></td></tr>',
            esc_attr($id),
            esc_html($etiqueta),
            esc_attr($tipo),
            $extra // Atributos fijos definidos en este archivo.
        );
    }

    private static function aceptacion($id)
    {
        printf(
            '<p><label for="%1$s"><input type="checkbox" id="%1$s" name="acepta" value="1" required> %2$s</label></p>',
            esc_attr($id),
            esc_html__('Acepto enviar a FELCORE los datos de mis facturas y compradores para certificarlas ante la SAT.', 'felcore-fel')
        );
    }

    private static function sin_conexion()
    {
        echo '<h2>' . esc_html__('Conectar con mi cuenta de FELCORE', 'felcore-fel') . '</h2>';
        self::abrir('entrar');
        echo '<table class="form-table" role="presentation">';
        self::campo('correo', __('Correo', 'felcore-fel'), 'email', 'autocomplete="username"');
        self::campo('contrasena', __('Contraseña', 'felcore-fel'), 'password', 'autocomplete="current-password"');
        echo '</table>';
        self::aceptacion('felcore_acepta_cuenta');
        submit_button(__('Continuar', 'felcore-fel'));
        echo '</form><hr><h2>' . esc_html__('Conectar con un token de API o de pruebas', 'felcore-fel') . '</h2>';
        self::abrir('token');
        echo '<table class="form-table" role="presentation">';
        self::campo('token', __('Token', 'felcore-fel'), 'password', 'autocomplete="off"');
        self::campo('nit', __('NIT del emisor', 'felcore-fel'));
        echo '</table><p><label for="felcore_sandbox"><input type="checkbox" id="felcore_sandbox" name="sandbox" value="1"> ' . esc_html__('Es un token de pruebas: las facturas son simuladas y no llegan a la SAT.', 'felcore-fel') . '</label></p>';
        self::aceptacion('felcore_acepta_token');
        submit_button(__('Conectar', 'felcore-fel'), 'secondary');
        echo '</form>';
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
        if ('cuenta' === $d['tipo']) {
            self::abrir('actualizar');
            submit_button(__('Actualizar plan y establecimientos', 'felcore-fel'), 'secondary', 'submit', false);
            echo '</form>';
        }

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
            esc_html__('Mostrar en el checkout el nombre registrado en la SAT', 'felcore-fel'),
            esc_html__('Ayuda al comprador a confirmar su NIT. Cada consulta usa una solicitud de su plan; el mismo número no se consulta de nuevo en 24 horas.', 'felcore-fel')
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
