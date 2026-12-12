#!/bin/sh
set -e

# Cache Laravel config, routes, and views on container startup.
# This converts ~30 config files + route definitions into single cached PHP arrays.
# Saves ~50-100ms per request that would otherwise be spent parsing these files.
#
# In development with bind-mounts, skip caching so code changes are picked up immediately.
if [ "$APP_ENV" = "production" ] || [ "$APP_ENV" = "staging" ]; then
    echo "[entrypoint] Caching config, routes, views..."
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan event:cache
    echo "[entrypoint] Cache warm-up complete."
else
    # In dev: clear stale caches so bind-mounted code changes are always used.
    php artisan config:clear 2>/dev/null || true
    php artisan route:clear 2>/dev/null || true
    php artisan view:clear 2>/dev/null || true
    echo "[entrypoint] Dev mode — caches cleared."
fi

exec "$@"
