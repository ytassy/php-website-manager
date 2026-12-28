<?php

declare(strict_types=1);

/**
 * Copier ce fichier vers conf.php, puis renseigner base_url et token.
 * conf.php contient un secret : permissions 0600 et ne jamais le versionner.
 */
return [
    // URL publique de l'application, sans slash final.
    // Inclure app.base_path si l'application vit dans un sous-dossier.
    'base_url' => 'https://manager.example.fr/manager',

    // Jeton en clair correspondant à security.backup_download_tokens.
    'token' => 'remplacer-par-le-jeton',

    // Dossier local de destination. Un chemin relatif part de ce dossier.
    'destination' => __DIR__ . '/backups',

    // Filtre local : ['*'] pour tout, ou par exemple ['site-principal'].
    'groups' => ['*'],

    // Suppression roulante : nombre d'archives les plus récentes conservées
    // par groupe. 0 = aucune suppression.
    'keep' => 0,

    // Ne jamais supprimer une archive de moins de N jours.
    'min_age_days' => 7,

    // Si le dossier est protégé par HTTP Basic sur l'hébergement :
    // 'basic_auth' => 'utilisateur:mot_de_passe', sinon null.
    // Le jeton est alors envoyé dans X-API-Token au lieu de Authorization.
    'basic_auth' => null,

    // Notifications de fin de synchronisation (facultatif).
    // Les canaux sont désactivés par défaut. Les champs error_* remplacent
    // la destination standard pour les échecs.
    'notifications' => [
        'telegram' => [
            'enabled' => false,
            'bot_token' => '',
            'chat_id' => '',
            'error_bot_token' => '',
            'error_chat_id' => '',
            'timeout' => 5,
        ],
        'discord' => [
            'enabled' => false,
            'webhook_url' => '',
            'error_webhook_url' => '',
            'username' => 'PHP Website Manager',
            'timeout' => 5,
        ],
        'slack' => [
            'enabled' => false,
            'webhook_url' => '',
            'error_webhook_url' => '',
            'timeout' => 5,
        ],
    ],
];
