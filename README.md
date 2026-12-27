# FELCORE FEL Guatemala para WooCommerce

Plugin gratuito que emite la factura electrónica FEL de la SAT de Guatemala por cada pedido de WooCommerce, mediante [FELCORE](https://apifelcore.com).

> **En desarrollo.** Todavía no hay una versión para usar en producción.

## Qué hace

- Emite la factura al pagarse, crearse o completarse el pedido, o manualmente.
- Pide el NIT o CUI en el checkout de bloques y en el clásico, y lo exige desde Q2,500.00.
- Muestra en el pedido el estado de la factura, con descarga del PDF y anulación.
- Si la SAT no responde a tiempo, comprueba si la factura existe antes de enviarla otra vez.
- Modo de prueba con facturas simuladas.

Requiere WordPress 6.6, WooCommerce 9.0 y PHP 7.4 o posteriores. El plugin es gratuito; para emitir se necesita una cuenta y un plan de FELCORE.

## Desarrollo

- `src/felcore-fel/`: el plugin.
- `./probar.sh`: pruebas en un WordPress temporal, con MariaDB en Docker. No llama a FELCORE. Usa `WORDPRESS` (carpeta de una instalación con WooCommerce) y `WP_CLI`. `./probar.sh limpiar` lo borra.
- `./sincronizar.sh`: copia el plugin a la instalación indicada en `WORDPRESS`.

## Pendiente

- Envío del PDF por correo, lista de facturas y descarga en «Mi cuenta».
- Nombre registrado en la SAT al escribir el NIT.
- Reembolsos, cambios y cancelaciones.
- Factura cambiaria, exportación y reportes.

## Licencia

GPL-2.0 o posterior.
