#!/usr/bin/env bash
set -euo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
source ./identity.sh

if [[ ! -f .env ]]; then
    echo "Lancez d'abord ./docker/dev/start.sh." >&2
    exit 1
fi

set -a
source .env
set +a

action="${1:-status}"
case "$action" in
    on|off)
        value=0
        [[ "$action" == "off" ]] && value=1
        if grep -q '^WM_DEV_DISABLE_PROC_OPEN=' .env; then
            sed -i "s/^WM_DEV_DISABLE_PROC_OPEN=.*/WM_DEV_DISABLE_PROC_OPEN=${value}/" .env
        else
            printf 'WM_DEV_DISABLE_PROC_OPEN=%s\n' "${value}" >> .env
        fi
        chmod 600 .env
        set -a
        source .env
        set +a
        docker compose up -d --force-recreate --no-deps --wait --wait-timeout 120 web
        ;;
    status)
        ;;
    *)
        echo "Usage : $0 on|off|status" >&2
        exit 1
        ;;
esac

docker compose exec -T --user "${DEV_UID}:${DEV_GID}" web \
    php -r 'echo function_exists("proc_open") ? "proc_open : actif\n" : "proc_open : désactivé\n";'
