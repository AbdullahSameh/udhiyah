#!/bin/sh
set -e

# Cached settings would hide the other database role of the migrations.
if [ "${SKIP_OPTIMIZE:-}" != "1" ]; then
    php artisan optimize >&2
fi

exec "$@"
