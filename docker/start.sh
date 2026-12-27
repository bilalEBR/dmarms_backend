#!/usr/bin/env bash
set -e

mkdir -p \
  /app/storage/app/public \
  /app/storage/framework/cache \
  /app/storage/framework/sessions \
  /app/storage/framework/views \
  /app/storage/logs \
  /app/bootstrap/cache

if [ "${SERVICE_ROLE:-api}" = "reverb" ]; then
  php artisan config:cache
  exec php artisan reverb:start --host=0.0.0.0 --port="${PORT:-8080}"
fi

php artisan storage:link --force || true

ATTEMPTS=0
until php artisan migrate --force; do
  ATTEMPTS=$((ATTEMPTS + 1))
  if [ "$ATTEMPTS" -ge 5 ]; then
    echo "Database migration failed after $ATTEMPTS attempts."
    exit 1
  fi
  echo "Database not ready yet, retrying in 3s ($ATTEMPTS/5)..."
  sleep 3
done

if [ "${RUN_SEEDERS:-false}" = "true" ]; then
  php artisan db:seed --force
fi

php artisan config:cache
php artisan route:cache
php artisan view:cache

export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}"
exec php artisan serve --host=0.0.0.0 --port="${PORT:-8080}"

