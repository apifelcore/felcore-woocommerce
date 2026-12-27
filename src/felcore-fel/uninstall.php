<?php
/** Borra la conexión y los ajustes. La tabla de facturas emitidas se conserva: es información fiscal del comercio. */

defined('WP_UNINSTALL_PLUGIN') || exit;

foreach (array('felcore_conexion', 'felcore_ajustes', 'felcore_instancia', 'felcore_version') as $felcore_opcion) {
    delete_option($felcore_opcion);
}
