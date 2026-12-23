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

config="../../config/Configuration.php"
backup="$(mktemp)"
cp "$config" "$backup"
original_proc_open="${WM_DEV_DISABLE_PROC_OPEN:-0}"

cleanup() {
    cp "$backup" "$config"
    rm -f "$backup"
    if [[ "$original_proc_open" == "1" ]]; then
        ./proc-open.sh off >/dev/null 2>&1 || true
    else
        ./proc-open.sh on >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT

set_single_step() {
    local value="$1"
    if ! grep -qE "'single_step' => (true|false)" "$config"; then
        echo "single_step absent de config/Configuration.php." >&2
        exit 1
    fi
    sed -i -E "s/'single_step' => (true|false)/'single_step' => ${value}/" "$config"
}

run_scenario() {
    local label="$1" proc_open="$2" single_step="$3" expect_steps="$4"
    echo "== ${label} =="
    set_single_step "$single_step"
    ./proc-open.sh "$proc_open" >/dev/null
    docker compose exec -T --user "${DEV_UID}:${DEV_GID}" \
        -e WM_DEV_ADMIN_PASSWORD="${WM_DEV_ADMIN_PASSWORD}" \
        -e WM_MAILPIT_URL="http://mailpit:8025" \
        -e WM_BACKUP_URL="http://localhost:8088/manager" \
        -e WM_BACKUP_EXPECT_STEPS="${expect_steps}" \
        web php tests/Http/backup.php
}

run_scenario "proc_open actif + single_step=true" on true 0
run_scenario "proc_open actif + single_step=false" on false 1
run_scenario "proc_open désactivé + single_step=true" off true 0
run_scenario "proc_open désactivé + single_step=false" off false 1

echo "Tous les scénarios de sauvegarde sont OK."
