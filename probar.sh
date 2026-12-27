#!/usr/bin/env bash
# Pruebas: ./probar.sh | ./probar.sh limpiar
# Instala WordPress y WooCommerce en una carpeta temporal con una base MariaDB en memoria. No llama a FELCORE.
# WORDPRESS: instalación de la que se copian los archivos. WP_CLI: ruta de wp-cli.
set -euo pipefail
cd "$(dirname "$0")"
sitio=${SITIO:-${TMPDIR:-/tmp}/felcore-woocommerce-pruebas}; db=felcore-woocommerce-pruebas
if [ "${1:-}" = limpiar ]; then
    docker rm -f "$db" >/dev/null 2>&1 || true
    [ -f "$sitio/.felcore-pruebas" ] && rm -rf "$sitio"
    exit
fi
wp() { php -d error_reporting=8191 -d display_errors=stderr "${WP_CLI:-$(command -v wp)}" --path="$sitio" "$@"; }
if ! docker inspect "$db" >/dev/null 2>&1; then
    docker run -d --name "$db" --tmpfs /var/lib/mysql -p 127.0.0.1:33099:3306 -e MARIADB_ROOT_PASSWORD=pruebas -e MARIADB_DATABASE=pruebas mariadb:11.4 >/dev/null
fi
for _ in $(seq 60); do docker exec "$db" mariadb -h127.0.0.1 -uroot -ppruebas -e 'select 1' >/dev/null 2>&1 && break; sleep 0.5; done
if [ ! -f "$sitio/.felcore-pruebas" ]; then
    mkdir -p "$sitio"
    cp -r "${WORDPRESS:-/var/www/wordpress}/." "$sitio/"
    rm -f "$sitio/wp-config.php" "$sitio/wp-content/plugins/felcore-fel"
    touch "$sitio/.felcore-pruebas"
    ln -s "$PWD/src/felcore-fel" "$sitio/wp-content/plugins/felcore-fel"
    wp config create --dbname=pruebas --dbuser=root --dbpass=pruebas --dbhost=127.0.0.1:33099 --quiet
fi
if ! wp core is-installed 2>/dev/null; then
    wp core install --url=https://pruebas.example.com --title=Pruebas --admin_user=admin --admin_password=pruebas --admin_email=admin@example.com --skip-email --quiet
    wp plugin activate woocommerce felcore-fel --quiet
fi
wp eval-file tests/prueba.php
