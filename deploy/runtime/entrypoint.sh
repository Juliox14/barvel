#!/bin/sh
set -eu

APP_ROOT=${APP_ROOT:-/var/www/html}
APP_ENV_FILE=${APP_ENV_FILE:-$APP_ROOT/.env}

if [ ! -s "$APP_ENV_FILE" ] || [ ! -r "$APP_ENV_FILE" ]; then
    printf '%s\n' "runtime environment file is missing, empty, or unreadable: $APP_ENV_FILE" >&2
    exit 78
fi

if [ "$#" -eq 0 ]; then
    printf '%s\n' 'unsupported runtime command: no command was supplied' >&2
    exit 64
fi

case "$1" in
    fpm|worker|scheduler)
        if [ "$#" -ne 1 ]; then
            printf '%s\n' "unsupported runtime command: $1 accepts no arguments" >&2
            exit 64
        fi
        ;;
    artisan)
        if [ "$#" -lt 2 ]; then
            printf '%s\n' 'unsupported runtime command: artisan requires a subcommand' >&2
            exit 64
        fi
        ;;
    *)
        printf '%s\n' "unsupported runtime command: $1" >&2
        exit 64
        ;;
esac

mkdir -p \
    "$APP_ROOT/storage/app/private" \
    "$APP_ROOT/storage/framework/cache/data" \
    "$APP_ROOT/storage/framework/sessions" \
    "$APP_ROOT/storage/framework/views" \
    "$APP_ROOT/storage/framework/testing" \
    "$APP_ROOT/storage/logs" \
    "$APP_ROOT/bootstrap/cache"

case "$1" in
    fpm)
        php artisan config:cache --no-ansi
        exec php-fpm -F
        ;;
    worker)
        php artisan config:cache --no-ansi
        exec php artisan queue:work --sleep=3 --tries=3 --timeout=60 --max-time=3600
        ;;
    scheduler)
        php artisan config:cache --no-ansi
        exec php artisan schedule:work
        ;;
    artisan)
        shift
        exec php artisan "$@"
        ;;
esac
