#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
source ./identity.sh
set -a
[[ -f .env ]] && source .env
set +a

docker compose run --rm --no-deps node npm "$@"
