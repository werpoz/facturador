#!/bin/sh
set -e

if [ -z "$APP_KEY" ]; then
    echo "APP_KEY is empty. Set it in the environment file (see docs/DEPLOY.md)." >&2
    exit 1
fi

# Caches depend on the runtime environment, so they are built here and not in the image
php artisan optimize

exec "$@"
