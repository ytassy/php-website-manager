<?php

declare(strict_types=1);

/**
 * Exemple de configuration. Copier ce fichier vers Configuration.php,
 * puis remplacer tous les placeholders.
 *
 * Le fichier réel est privé : permissions 0600, hors du dossier public,
 * jamais versionné.
 */
return [
    'schema' => 1,

    'app' => [
        'name' => 'PHP Website Manager',
        'url' => 'https://manager.example.fr',
        // Sous-dossier d'installation : '' pour la racine, '/manager' sinon.
        'base_path' => '',
        'timezone' => 'Europe/Paris',
        'dev' => false,
        'data_dir' => dirname(__DIR__) . '/var',
        'archive_dir' => dirname(__DIR__) . '/var/backups',
        'log_level' => 'error',
        'dev_vite_origin' => 'http://localhost:3000',
    ],

    'security' => [
        // Générer avec : php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
        'app_key' => 'remplacer-par-une-cle-aleatoire-de-64-caracteres',
        'https' => true,
        'trusted_hosts' => ['manager.example.fr'],
        'session' => [
            'name' => 'wm_session',
            'idle_minutes' => 120,
            'absolute_hours' => 12,
        ],
        'login' => [
            'max_attempts' => 5,
            'window_minutes' => 15,
        ],
        'two_factor' => [
            'code_ttl_minutes' => 10,
            'max_attempts' => 5,
            'resend_seconds' => 60,
        ],
        'users_file' => __DIR__ . '/users.json',
        'max_users' => 20,
        'worker_tokens' => [],
    ],

    'mail' => [
        'transport' => 'smtp', // smtp | mail
        'smtp' => [
            'host' => 'smtp.example.fr',
            'port' => 587,
            'encryption' => 'tls', // ssl | tls | none
            'username' => 'no-reply@example.fr',
            'password' => 'remplacer',
            'timeout' => 10,
        ],
        'from' => [
            'address' => 'no-reply@example.fr',
            'name' => 'PHP Website Manager',
        ],
    ],

    // Sections des lots suivants. Elles sont conservées telles quelles.
    'file_manager' => [
        'roots' => [],
    ],
    'backups' => [
        'groups' => [],
    ],
    's3' => [
        'disks' => [],
    ],
    'notifications' => [],
];
