#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
source ./identity.sh
set -a
[[ -f .env ]] && source .env
set +a

if docker compose ps --status running --services 2>/dev/null | grep -qx web; then
    docker compose exec -T --user "${DEV_UID}:${DEV_GID}" web php "$@"
else
    docker compose run --rm --no-deps --entrypoint php --user "${DEV_UID}:${DEV_GID}" web "$@"
fi
