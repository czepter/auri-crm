#!/bin/sh
set -e

# Coolify only generates a SERVICE_* variable when it is the *whole* value of an
# environment entry (bootstrap/helpers/shared.php: `$value?->startsWith('$')`),
# so the Compose file cannot write `base64:${SERVICE_REALBASE64_APPKEY}` — that
# entry is skipped and APP_KEY arrives as the literal prefix. The generated
# value is the base64 of 32 random bytes, which is what the cipher wants; only
# the marker Laravel reads it by is missing, so it goes on here.
case "${APP_KEY:-}" in
    '' | base64:*) ;;
    *) APP_KEY="base64:${APP_KEY}"; export APP_KEY ;;
esac

if [ "${APP_ENV:-}" = "production" ] && [ -f artisan ]; then
    php artisan config:cache
    php artisan view:cache
fi

# The base image rewrote docker-php-entrypoint's `php` into `frankenphp run`, so
# this hands the server its flags unchanged and still execs `php artisan ...`
# verbatim for the worker, scheduler and migration containers.
exec docker-php-entrypoint "$@"
