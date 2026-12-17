#!/usr/bin/env bash
set -euo pipefail

APP_DIR="${APP_DIR:-$(pwd)}"

mkdir -p \
    "${APP_DIR}/storage/framework/cache" \
    "${APP_DIR}/storage/framework/sessions" \
    "${APP_DIR}/storage/framework/views" \
    "${APP_DIR}/storage/logs" \
    "${APP_DIR}/bootstrap/cache"

if [[ -z "${APP_KEY:-}" ]]; then
    if [[ "${APP_ENV:-local}" == "local" ]]; then
        echo "[entrypoint] WARNING: APP_KEY is empty; deriving deterministic local-dev key. Set APP_KEY in root .env." >&2
        APP_KEY="$(php -r 'echo "base64:".base64_encode(hash("sha256", (getenv("APP_NAME") ?: "incident-mcp").":".(getenv("DB_PASSWORD") ?: "local"), true));')"
        export APP_KEY
    else
        echo "[entrypoint] ERROR: APP_KEY must be set when APP_ENV=${APP_ENV}." >&2
        exit 1
    fi
fi

exec "$@"
