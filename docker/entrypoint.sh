#!/bin/sh
set -eu

export APP_NAME="${APP_NAME:-نظام الخزنة}"
export APP_ENV="${APP_ENV:-production}"
export APP_DEBUG="${APP_DEBUG:-false}"
export APP_KEY="${APP_KEY:-${FALLBACK_APP_KEY:-}}"
export APP_URL="${APP_URL:-http://localhost:8080}"
export APP_LOCALE="${APP_LOCALE:-ar}"
export APP_FALLBACK_LOCALE="${APP_FALLBACK_LOCALE:-ar}"
export APP_FAKER_LOCALE="${APP_FAKER_LOCALE:-ar_EG}"

export DB_CONNECTION="${DB_CONNECTION:-pgsql}"
export DB_HOST="${DB_HOST:-postgres}"
export DB_PORT="${DB_PORT:-5432}"
export DB_DATABASE="${DB_DATABASE:-audit_system}"
export DB_USERNAME="${DB_USERNAME:-audit_user}"
export DB_PASSWORD="${DB_PASSWORD:-audit_secret_change_me}"

export REDIS_CLIENT="${REDIS_CLIENT:-phpredis}"
export REDIS_HOST="${REDIS_HOST:-redis}"
export REDIS_PORT="${REDIS_PORT:-6379}"
export REDIS_PASSWORD="${REDIS_PASSWORD:-audit_redis_secret_change_me}"

export CACHE_STORE="${CACHE_STORE:-redis}"
export SESSION_DRIVER="${SESSION_DRIVER:-redis}"
export SESSION_LIFETIME="${SESSION_LIFETIME:-120}"
export SESSION_ENCRYPT="${SESSION_ENCRYPT:-true}"
export SESSION_SECURE_COOKIE="${SESSION_SECURE_COOKIE:-false}"
export QUEUE_CONNECTION="${QUEUE_CONNECTION:-redis}"
export FILESYSTEM_DISK="${FILESYSTEM_DISK:-local}"

export LOG_CHANNEL="${LOG_CHANNEL:-stderr}"
export LOG_LEVEL="${LOG_LEVEL:-warning}"

ROLE="${CONTAINER_ROLE:-app}"

ensure_storage_dirs() {
    mkdir -p \
        /var/www/html/storage/app/private/backups \
        /var/www/html/storage/app/private/temp-backups \
        /var/www/html/storage/app/public \
        /var/www/html/storage/framework/cache/data \
        /var/www/html/storage/framework/sessions \
        /var/www/html/storage/framework/views \
        /var/www/html/storage/logs \
        /var/www/html/bootstrap/cache

    chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
    chmod -R ug+rwX /var/www/html/storage /var/www/html/bootstrap/cache
    chmod -R 770 /var/www/html/storage/app/private
    chmod -R a+rX /var/www/html/storage/app/public
}

wait_for_postgres() {
    if [ "$DB_CONNECTION" = "pgsql" ]; then
        echo "[entrypoint] Waiting for PostgreSQL at ${DB_HOST}:${DB_PORT}..."
        until PGPASSWORD="$DB_PASSWORD" pg_isready -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -d "$DB_DATABASE" >/dev/null 2>&1; do
            sleep 2
        done
        echo "[entrypoint] PostgreSQL is ready."
    fi
}

wait_for_redis() {
    if [ "$CACHE_STORE" = "redis" ] || [ "$SESSION_DRIVER" = "redis" ] || [ "$QUEUE_CONNECTION" = "redis" ]; then
        echo "[entrypoint] Waiting for Redis at ${REDIS_HOST}:${REDIS_PORT}..."
        until php -r '
            $r = new Redis();
            try {
                if (!$r->connect(getenv("REDIS_HOST") ?: "redis", (int)(getenv("REDIS_PORT") ?: 6379), 2.0)) exit(1);
                $pass = getenv("REDIS_PASSWORD");
                if ($pass !== false && $pass !== "" && $pass !== "null" && !$r->auth($pass)) exit(1);
                $r->ping();
                exit(0);
            } catch (Throwable $e) {
                exit(1);
            }
        '; do
            sleep 2
        done
        echo "[entrypoint] Redis is ready."
    fi
}

ensure_app_key() {
    if [ -z "${APP_KEY:-}" ]; then
        echo "[entrypoint] ERROR: APP_KEY is not set! Set APP_KEY in .env.docker or .env." >&2
        exit 1
    fi
}

optimize_laravel() {
    su-exec www-data php artisan config:cache
    su-exec www-data php artisan route:cache
    su-exec www-data php artisan view:cache
    su-exec www-data php artisan event:cache
    su-exec www-data php artisan filament:optimize || true
}

ensure_storage_dirs
ensure_app_key
wait_for_postgres
wait_for_redis

if [ "$#" -gt 0 ]; then
    exec "$@"
fi

case "$ROLE" in
    app)
        echo "[entrypoint] Initializing storage symlink, migrations, seeders, and caches..."
        if [ ! -L /var/www/html/public/storage ]; then
            su-exec www-data php artisan storage:link || true
        fi
        su-exec www-data php artisan migrate --force
        su-exec www-data php artisan db:seed --force
        optimize_laravel
        echo "[entrypoint] Starting PHP-FPM..."
        exec php-fpm -F
        ;;
    worker)
        optimize_laravel
        echo "[entrypoint] Starting Laravel Queue Worker..."
        exec su-exec www-data php artisan queue:work --sleep=3 --tries=3 --timeout=300 --max-time=3600
        ;;
    scheduler)
        optimize_laravel
        echo "[entrypoint] Starting Laravel Scheduler..."
        exec su-exec www-data php artisan schedule:work
        ;;
    *)
        echo "[entrypoint] Unknown CONTAINER_ROLE: $ROLE" >&2
        exit 1
        ;;
esac
