#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

if [ ! -f .env ]; then
    cp .env.example .env
fi

if [ -z "${APP_KEY:-}" ] && ! grep -q '^APP_KEY=base64:' .env; then
    php artisan key:generate --force
fi

if [ "${DB_CONNECTION:-mysql}" = "mysql" ]; then
    echo "Waiting for database at ${DB_HOST:-db}:${DB_PORT:-3306}..."
    for i in $(seq 1 40); do
        if mariadb-admin ping -h "${DB_HOST:-db}" -P "${DB_PORT:-3306}" -u "${DB_USERNAME:-acr_claw}" -p"${DB_PASSWORD:-}" --silent 2>/dev/null; then
            echo "Database is ready."
            break
        fi
        sleep 2
    done
fi

php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

chown -R www-data:www-data storage bootstrap/cache

exec "$@"
