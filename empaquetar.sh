#!/usr/bin/env bash
# Crea dist/felcore-fel.zip con el plugin, listo para subirlo a WordPress.org.
set -euo pipefail
cd "$(dirname "$0")"
mkdir -p dist
rm -f dist/felcore-fel.zip
cd src
zip -qr -X ../dist/felcore-fel.zip felcore-fel -x '*/.*'
