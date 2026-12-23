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

# Simule un hébergement mutualisé qui interdit proc_open.
if [ "${WM_DEV_DISABLE_PROC_OPEN:-0}" = "1" ]; then
    printf 'disable_functions=proc_open\n' > /usr/local/etc/php/conf.d/zz-dev-disable-proc-open.ini
else
    rm -f /usr/local/etc/php/conf.d/zz-dev-disable-proc-open.ini
fi

if [ "${1:-}" = "apache2-foreground" ]; then
    exec apache2-foreground
fi

if [ -n "${DEV_UID:-}" ] && [ "$(id -u)" = "0" ]; then
    exec runuser -u "${APACHE_RUN_USER}" -- "$@"
fi

exec "$@"
