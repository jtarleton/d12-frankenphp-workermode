#!/bin/bash
# Copies web/core and the harness from here to a throwaway container.
# Usage: push.sh CONTAINER
cd "$(dirname "$0")/../../.."
tar cf - --exclude node_modules web/core .ddev/frankenphp | docker exec -i "$1" tar xf - -C /var/www/html
