#!/usr/bin/env bash
set -euo pipefail

# Identité utilisée par les conteneurs pour écrire dans les volumes de l'hôte.
if [[ -n "${SUDO_UID:-}" ]]; then
    export DEV_UID="${SUDO_UID}"
    export DEV_GID="${SUDO_GID}"
else
    export DEV_UID="$(id -u)"
    export DEV_GID="$(id -g)"
fi

if [[ "${DEV_UID}" == "0" ]]; then
    echo "Refus d'exécuter les conteneurs avec l'UID root. Utilisez votre compte." >&2
    exit 1
fi
