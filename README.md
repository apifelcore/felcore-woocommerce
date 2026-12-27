# FELCORE FEL Guatemala para WooCommerce

Plugin gratuito que emite la factura electrónica FEL de la SAT de Guatemala por cada pedido de WooCommerce, mediante [FELCORE](https://apifelcore.com).

> Todavía no está publicado en WordPress.org.

## Qué hace

- Crea la cuenta de FELCORE desde WordPress, con plan gratuito, o conecta una que ya exista.
- Emite la factura al pagarse, crearse o completarse el pedido, o manualmente.
- Pide el NIT o CUI en el checkout de bloques y en el clásico, y lo exige desde Q2,500.00.
- Muestra en el pedido el estado de la factura, con descarga del PDF y anulación.
- Mantiene la factura igual que el pedido: nota de crédito por reembolso parcial y anulación al cancelar, marcar como fallido o reembolsar todo. Si se factura al crear el pedido, marcarlo como fallido no la anula: el pago puede reintentarse. Eliminar el pedido no la anula: lo avisa y se anula desde Facturas FEL. Con CF o pequeño contribuyente, que no admiten nota de crédito, anula y emite por lo que queda.
- Si la SAT no responde a tiempo, comprueba si la factura existe antes de enviarla otra vez.
- Punto de venta web (WooCommerce > Punto de venta): productos de la tienda, lector de código de barras, NIT con nombre, efectivo con vuelto y factura al momento.
- Imprime cada factura o nota de crédito en ticket de 80 mm y en carta.
- Envía la factura en PDF al comprador (WooCommerce > Ajustes > Correos electrónicos) y permite descargarla en «Mi cuenta».
- Consulta el nombre registrado en la SAT de un NIT o CUI con el botón «Consultar», en el pedido, el punto de venta y, si se activa, el checkout. Nunca consulta sin pulsarlo. Si el comprador escribe un NIT en el checkout y no lo consulta, el pedido queda sin FEL y el comercio puede emitirla desde el pedido.
- Descarga del XML certificado desde el pedido, la lista de facturas y «Mi cuenta».
- Si cambian los productos de un pedido ya facturado, lo avisa y, al confirmarlo, anula y emite otra factura con el pedido actual.
- Factura cambiaria para ventas al crédito, desde el pedido, con condiciones, calendario de pagos y espacio para firmas en la impresión.
- Factura de exportación para envíos fuera de Guatemala (solo con conexión por token).
- WooCommerce > Facturas FEL: lista con filtros, resumen del mes y descarga en CSV.
- Modo de prueba con facturas simuladas.

Requiere WordPress 6.6, WooCommerce 9.1 y PHP 7.4 o posteriores. El plugin es gratuito; para emitir se necesita una cuenta y un plan de FELCORE.

## Desarrollo

- `src/felcore-fel/`: el plugin.
- `./probar.sh`: pruebas en un WordPress temporal, con MariaDB en Docker. No llama a FELCORE. Usa `WORDPRESS` (carpeta de una instalación con WooCommerce) y `WP_CLI`. `./probar.sh limpiar` lo borra.
- `./empaquetar.sh`: crea `dist/felcore-fel.zip` para WordPress.org.
- `.wordpress-org/`: icono, banner y capturas de la ficha; no van en el zip.
- `./sincronizar.sh`: copia el plugin a la instalación indicada en `WORDPRESS`.

## Pendiente

- Factura de exportación con la conexión por cuenta de FELCORE.
- Aceptación electrónica de la factura cambiaria.

## Licencia

Incluye [FPDF](http://www.fpdf.org/) y [QR Code Generator](https://github.com/kazuhikoarase/qrcode-generator) (MIT), en `src/felcore-fel/lib/`.

GPL-2.0 o posterior.
