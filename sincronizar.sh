#!/usr/bin/env bash
# Copia el plugin a la tienda local. Un enlace no sirve: PHP solo puede leer dentro de la carpeta del sitio.
set -euo pipefail
destino=${WORDPRESS:-/var/www/wordpress}/wp-content/plugins/felcore-fel
[ -L "$destino" ] && rm "$destino"
rsync -r --delete "$(dirname "$0")/src/felcore-fel/" "$destino/"
