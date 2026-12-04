#!/bin/sh
set -eu

if [ "${SKIP_SETUP:-0}" != "1" ]; then
    mkdir -p /run/jwt

    if [ ! -s /run/jwt/private.pem ] || [ ! -s /run/jwt/public.pem ]; then
        php bin/console lexik:jwt:generate-keypair --skip-if-exists
    fi

    echo ">> waiting for the database..."
    tries=0
    until php bin/console dbal:run-sql -q "SELECT 1" >/dev/null 2>&1; do
        tries=$((tries + 1))
        if [ "$tries" -ge 60 ]; then
            echo "Database unavailable after 60 seconds." >&2
            php bin/console dbal:run-sql "SELECT 1"
            exit 1
        fi
        sleep 1
    done

    php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

    tries=0
    until php bin/console messenger:setup-transports --no-interaction >/dev/null 2>&1; do
        tries=$((tries + 1))
        if [ "$tries" -ge 60 ]; then
            echo "RabbitMQ unavailable after 60 seconds." >&2
            php bin/console messenger:setup-transports --no-interaction
            exit 1
        fi
        sleep 1
    done
    php bin/console messenger:setup-transports --no-interaction
fi

exec "$@"
