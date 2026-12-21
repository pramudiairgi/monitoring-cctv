#!/bin/sh
set -e

mkdir -p \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

# Named volumes are initialized from the image, but a volume created by Docker
# as root can still be owned by root. Fix ownership when running as root
# (production). In development the container runs as the host UID.
if [ "$(id -u)" = "0" ]; then
    chown -R www-data:www-data storage bootstrap/cache
fi

mkdir -p public
ln -sfn ../storage/app/public public/storage 2>/dev/null || true

exec "$@"
