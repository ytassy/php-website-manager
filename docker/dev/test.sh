#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
source ./identity.sh
set -a
source .env
set +a

echo "== Tests unitaires =="
docker compose exec -T --user "${DEV_UID}:${DEV_GID}" web php vendor/bin/phpunit --testsuite unit

echo "== Test HTTP (smoke) =="
docker compose exec -T --user "${DEV_UID}:${DEV_GID}" \
    -e WM_DEV_ADMIN_PASSWORD="${WM_DEV_ADMIN_PASSWORD}" \
    -e WM_MAILPIT_URL="http://mailpit:8025" \
    web php tests/Http/smoke.php
