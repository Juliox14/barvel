#!/bin/sh
set -eu

cd "${APP_ROOT:-/var/www/html}"
exec php artisan migrate:status --no-ansi >/dev/null
