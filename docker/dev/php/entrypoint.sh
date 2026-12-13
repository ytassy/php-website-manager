#!/bin/sh
set -eu

# Apache démarre en root pour ouvrir le port 80, puis ses processus de requête
# utilisent l'UID/GID de l'hôte afin que les fichiers créés restent accessibles.
if [ -n "${DEV_UID:-}" ] && [ -n "${DEV_GID:-}" ]; then
    if ! getent group "${DEV_GID}" >/dev/null 2>&1; then
        groupadd -g "${DEV_GID}" wmdev
    fi
    if ! getent passwd "${DEV_UID}" >/dev/null 2>&1; then
        useradd -u "${DEV_UID}" -g "${DEV_GID}" -M -s /bin/sh wmdev
    fi
    export APACHE_RUN_USER="$(getent passwd "${DEV_UID}" | cut -d: -f1)"
    export APACHE_RUN_GROUP="$(getent group "${DEV_GID}" | cut -d: -f1)"
fi

if [ "${1:-}" = "apache2-foreground" ]; then
    exec apache2-foreground
fi

if [ -n "${DEV_UID:-}" ] && [ "$(id -u)" = "0" ]; then
    exec runuser -u "${APACHE_RUN_USER}" -- "$@"
fi

exec "$@"
