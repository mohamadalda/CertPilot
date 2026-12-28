#!/bin/sh
set -e
[ "$RUN_MIGRATIONS" = 1 ] && php artisan migrate --force
php artisan view:cache >/dev/null
exec "$@"
