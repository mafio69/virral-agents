#!/usr/bin/env bash
# Development only: restores admin@mafio.pl with the starter password (see docs/DEV-ADMIN.md).
# Runs inside the app container, so it uses the same APP_ENV and keys as the running application.
set -euo pipefail

cd "$(dirname "$0")/.."

if [[ "${APP_ENV:-dev}" == prod ]]; then
    printf '%s\n' 'prod operacja nie dozwolona' >&2
    exit 1
fi

env_args=()
if [[ -n "${DEV_ADMIN_PASSWORD:-}" ]]; then
    env_args=(-e DEV_ADMIN_PASSWORD)
fi

# Rootless Docker maps container UID 0 to the host user (UID 1000); on rootful Docker use 1000.
default_app_id=1000
security_options="$(docker info --format '{{.SecurityOptions}}' 2>/dev/null || true)"
if [[ "$security_options" == *rootless* ]]; then
    default_app_id=0
fi
export APP_UID="${APP_UID:-$default_app_id}"
export APP_GID="${APP_GID:-$default_app_id}"

exec docker compose -f docker-compose.yml exec -T -u "${APP_UID}:${APP_GID}" "${env_args[@]}" app php bin/restore-dev-user.php
