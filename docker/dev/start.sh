#!/usr/bin/env bash
set -euo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
source ./identity.sh
umask 077

command -v docker >/dev/null || { echo "Docker est requis." >&2; exit 1; }
docker compose version >/dev/null

if [[ ! -f .env ]]; then
    cp .env.example .env
    chmod 600 .env
fi

set -a
source .env
set +a

for name in DB_PASSWORD DB_ROOT_PASSWORD WM_DEV_APP_KEY WM_DEV_ADMIN_PASSWORD WM_DEV_URL_TOKEN WM_DEV_BACKUP_KEY WM_DEV_BACKUP_INTEGRITY; do
    if ! grep -q "^${name}=." .env; then
        secret="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
        if grep -q "^${name}=" .env; then
            sed -i "s/^${name}=$/${name}=${secret}/" .env
        else
            printf '%s=%s\n' "${name}" "${secret}" >> .env
        fi
    fi
done
if ! grep -q '^S3_BUCKET=.' .env; then echo 'S3_BUCKET=wm-backups' >> .env; fi
if ! grep -q '^S3_PORT=.' .env; then echo 'S3_PORT=4566' >> .env; fi
if ! grep -q '^WM_DEV_DISABLE_PROC_OPEN=' .env; then echo 'WM_DEV_DISABLE_PROC_OPEN=0' >> .env; fi
chmod 600 .env

set -a
source .env
set +a

for directory in containers_datas containers_datas/node_modules containers_datas/npm containers_datas/composer ../../var ../../config; do
    mkdir -p "${directory}"
done

chmod 700 ../../config ../../config/credentials 2>/dev/null || true

if [[ ! -f ../../config/Configuration.php ]]; then
    cat > ../../config/Configuration.php <<PHP
<?php

declare(strict_types=1);

return [
    'schema' => 1,
    'app' => [
        'name' => 'PHP Website Manager',
        'url' => 'http://localhost:${HTTP_PORT:-9000}',
        'base_path' => '/manager',
        'timezone' => 'Europe/Paris',
        'dev' => true,
        'data_dir' => dirname(__DIR__) . '/var',
        'archive_dir' => dirname(__DIR__) . '/var/backups',
        'log_level' => 'debug',
        'dev_vite_origin' => 'http://localhost:${VITE_PORT:-9001}',
    ],
    'updates' => [
        'enabled' => false,
        'repository' => 'https://github.com/ytassy/php-website-manager',
        'check_ttl_minutes' => 360,
    ],
    'security' => [
        'app_key' => '${WM_DEV_APP_KEY}',
        'https' => false,
        'trusted_hosts' => ['localhost', '127.0.0.1'],
        'session' => ['name' => 'wm_session', 'idle_minutes' => 120, 'absolute_hours' => 12],
        'login' => ['max_attempts' => 5, 'window_minutes' => 15],
        'two_factor' => [
            'code_ttl_minutes' => 10,
            'max_attempts' => 5,
            'resend_seconds' => 60,
            'telegram' => [
                'enabled' => false,
                'bot_token' => '',
                'bot_username' => '',
                'delivery' => 'auto',
                'timeout' => 5,
                'link_ttl_minutes' => 10,
            ],
        ],
        'users_file' => dirname(__DIR__) . '/config/users.json',
        'max_users' => 20,
        'worker_tokens' => [],
        'backup_download_tokens' => [],
    ],
    'mail' => [
        'transport' => 'smtp',
        'smtp' => [
            'host' => 'mailpit',
            'port' => 1025,
            'encryption' => 'none',
            'username' => '',
            'password' => '',
            'timeout' => 10,
        ],
        'from' => ['address' => 'no-reply@example.test', 'name' => 'PHP Website Manager'],
    ],
    'file_manager' => [
        'roots' => [
            [
                'id' => 'site-demo',
                'label' => 'Site de démonstration',
                'path' => '/srv/site-demo',
                'read_only' => false,
            ],
        ],
        'excluded_names' => ['.git', '.svn', '.hg', 'node_modules'],
        'list_page_size' => 1000,
        'max_preview_bytes' => 1048576,
        'max_edit_bytes' => 2097152,
    ],
    'backups' => [
        'encryption' => [
            'enabled' => true,
            'keys' => [
                'demo-2026' => ['password' => '${WM_DEV_BACKUP_KEY}', 'created_at' => '2026-12-13'],
            ],
        ],
        'integrity_key' => '${WM_DEV_BACKUP_INTEGRITY}',
        'retention' => ['local_days' => 31],
        'single_step' => false,
        'verification' => [
            'strict' => true,
            'recent_files' => 'ignore',
            'on_missing' => 'fail',
        ],
        'tmp_min_free_bytes' => 0,
        'definer_policy' => 'strip',
        'groups' => [
            'site-demo' => [
                'label' => 'Site de démonstration',
                'enabled' => true,
                'encryption_key' => 'demo-2026',
                'sources' => [
                    [
                        'type' => 'dir',
                        'id' => 'fichiers',
                        'label' => 'Fichiers du site',
                        'path' => '/srv/site-demo',
                        'archive_path' => 'files/site-demo',
                        'exclude' => ['.git/**', 'node_modules/**'],
                        'include' => [],
                        'max_file_bytes' => null,
                    ],
                    [
                        'type' => 'database',
                        'id' => 'base',
                        'label' => 'Base de démonstration',
                        'host' => 'mariadb',
                        'port' => 3306,
                        'database' => 'wm_dev',
                        'username' => 'wm_dev',
                        'password' => '${DB_PASSWORD}',
                        'archive_path' => 'db/demo',
                        'charset' => 'utf8mb4',
                        'allow_non_transactional' => false,
                        'include_tables' => null,
                        'exclude_tables' => [],
                    ],
                ],
                's3' => [
                    'enabled' => false,
                    'disk' => 'localstack',
                    'prefix' => 'site-demo/',
                    'required' => false,
                ],
                'notifications' => [
                    'telegram' => false,
                    'discord' => false,
                    'slack' => false,
                ],
            ],
        ],
    ],
    's3' => [
        'disks' => [
            'localstack' => [
                'endpoint' => 'http://localstack:4566',
                'region' => 'us-east-1',
                'bucket' => 'wm-backups',
                'base_prefix' => 'website-manager',
                'path_style' => true,
                'access_key' => '${S3_ACCESS_KEY}',
                'secret_key' => '${S3_SECRET_KEY}',
                'sse' => null,
                'timeout' => 30,
                'multipart_threshold' => 67108864,
            ],
        ],
    ],
    'notifications' => [
        'telegram' => ['enabled' => false, 'bot_token' => null, 'chat_id' => null, 'error_bot_token' => null, 'error_chat_id' => null, 'timeout' => 5],
        'discord' => ['enabled' => false, 'webhook_url' => null, 'error_webhook_url' => null, 'username' => 'PHP Website Manager', 'timeout' => 5],
        'slack' => ['enabled' => false, 'webhook_url' => null, 'error_webhook_url' => null, 'timeout' => 5],
    ],
];
PHP
    chmod 600 ../../config/Configuration.php
fi

# Migration : le site de démonstration était déclaré dans le projet
# (/workspace/docker/dev/fixtures/site), désormais refusé par le gestionnaire
# de fichiers. Il est monté dans le conteneur web sur /srv/site-demo.
if grep -q '/workspace/docker/dev/fixtures/site' ../../config/Configuration.php; then
    sed -i 's#/workspace/docker/dev/fixtures/site#/srv/site-demo#g' ../../config/Configuration.php
    echo "Configuration migrée : racine site-demo → /srv/site-demo."
fi

# Dépendances PHP et front, puis assets.
docker compose run --rm --no-deps composer composer install --no-interaction --prefer-dist
docker compose run --rm --no-deps node npm ci --no-audit --no-fund
docker compose run --rm --no-deps node npm run icons
docker compose build web
docker compose --profile dev up -d --wait --wait-timeout 240

if [[ ! -f ../../config/users.json ]]; then
    printf '%s\n%s\n' "${WM_DEV_ADMIN_PASSWORD}" "${WM_DEV_ADMIN_PASSWORD}" | \
        docker compose run --rm --no-deps --entrypoint php --user "${DEV_UID}:${DEV_GID}" web \
        bin/wm user:create --id=admin --email=admin@example.test --name=Admin --two-factor --password-stdin
fi

HTTP_PORT_VALUE="$(grep '^HTTP_PORT=' .env | cut -d= -f2)"
printf '\nApplication : http://localhost:%s/manager/\n' "${HTTP_PORT_VALUE:-9000}"
printf 'Mailpit     : http://localhost:%s\n' "$(grep '^MAILPIT_PORT=' .env | cut -d= -f2)"
printf 'Vite        : http://localhost:%s\n' "$(grep '^VITE_PORT=' .env | cut -d= -f2)"
printf 'Compte      : admin / %s\n' "${WM_DEV_ADMIN_PASSWORD}"
