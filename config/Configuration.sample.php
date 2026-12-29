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
        // Dossier des archives ZIP. Chemin absolu, inscriptible, hors public/.
        // Peut pointer vers un montage dédié (autre système de fichiers pris en charge).
        'archive_dir' => dirname(__DIR__) . '/var/backups',
        'log_level' => 'error',
        'dev_vite_origin' => 'http://localhost:9001',
    ],

    /*
     * Mises à jour intégrées.
     *
     * Le contrôle périodique lit version.json sur raw.githubusercontent.com
     * (branche par défaut, hors quota de l'API GitHub). L'API n'est appelée
     * qu'au moment où l'administrateur prépare une mise à jour, pour obtenir
     * l'URL de l'archive et son SHA-256.
     *
     * repository : URL du dépôt GitHub officiel. Changer cette valeur permet
     * de suivre un fork ; seules les URL https://github.com/owner/repo sont
     * acceptées.
     * check_ttl_minutes : durée du cache du contrôle (5 à 10080 minutes).
     *
     * L'outil de mise à jour s'exécute depuis public/updater_<aléatoire>/ et
     * nécessite que PHP puisse écrire dans app/, vendor/, public/, resources/,
     * bin/, updater/, config/ et var/. En développement, laisser enabled à
     * false : la mise à jour est refusée depuis un checkout git.
     */
    'updates' => [
        'enabled' => true,
        'repository' => 'https://github.com/ytassy/php-website-manager',
        'check_ttl_minutes' => 360,
    ],

    'security' => [
        // Générer avec : php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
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
            /*
             * Double authentification par Telegram (optionnelle, par compte).
             *
             * Créer un bot dédié avec @BotFather, puis renseigner son jeton et
             * son nom public (sans @). L'utilisateur associe ensuite son chat
             * depuis la page « Mon compte » grâce à un code d'appairage.
             *
             * Deux modes par compte : telegram_code (code à 6 chiffres dans
             * Telegram) et telegram_number (l'écran affiche un nombre, le bot
             * propose cinq boutons numériques ; le nombre correct n'est jamais
             * écrit dans le message, et une seule réponse est acceptée). Le
             * mode numéro est recommandé.
             *
             * delivery :
             *   auto    — webhook accepté et repli sur l'interrogation Telegram
             *             tant qu'aucun webhook n'est enregistré ;
             *   webhook — uniquement le webhook (URL publique HTTPS requise) ;
             *   polling — uniquement l'interrogation déclenchée par le navigateur.
             *
             * Enregistrer le webhook avec : php bin/wm telegram:webhook --set
             * (le secret est dérivé de security.app_key).
             *
             * GESTION DU WEBHOOK
             *
             *   php bin/wm telegram:webhook --set     enregistre l'URL
             *   php bin/wm telegram:webhook --info    URL, erreurs, updates
             *                                         en attente, dernier échec
             *   php bin/wm telegram:webhook --delete  supprime le webhook et
             *                                         remet le flag local à zéro
             *
             * Équivalent direct auprès de l'API Bot, depuis n'importe quelle
             * machine : le webhook appartient au bot, pas au serveur qui l'a
             * enregistré. Ne pas laisser le jeton dans l'historique du shell :
             *
             *   read -rs TOKEN && export TOKEN
             *   curl -sS "https://api.telegram.org/bot${TOKEN}/getWebhookInfo"
             *   curl -sS "https://api.telegram.org/bot${TOKEN}/deleteWebhook?drop_pending_updates=false"
             *
             * drop_pending_updates=true jette les pressions de boutons encore
             * en attente ; false les conserve pour la prochaine relève.
             *
             * @BotFather ne supprime pas le webhook : il ne gère que le bot
             * (nom, description, commandes, jeton, suppression du bot).
             * Révoquer le jeton ne supprime pas non plus le webhook ; après un
             * changement de security.app_key, refaire --set, sinon Telegram
             * présente l'ancien secret et l'application répond 403.
             *
             * POLLING ET WEBHOOK SONT EXCLUSIFS
             *
             * Telegram n'accepte qu'un webhook et qu'une lecture getUpdates par
             * bot. Tant qu'un webhook est enregistré, delivery=polling ne peut
             * rien recevoir : getUpdates répond 409. Supprimer le webhook avant
             * de forcer le polling.
             *
             * Le flag « webhook actif » (var/mfa/poll-state.json, clé
             * webhook_active_at) est local : en delivery=auto, il désactive le
             * repli polling pendant une heure après qu'un webhook a été vu.
             * --delete le remet à zéro ; une suppression faite par curl depuis
             * une autre machine ne le réveille pas immédiatement, forcer
             * delivery=polling en attendant.
             *
             * Deux environnements (dev et production) qui partagent le même
             * bot_token se volent leurs updates : l'offset de getUpdates est
             * global au bot, et un seul webhook peut exister. Prévoir un bot
             * distinct par environnement, ou désactiver Telegram en dev.
             */
            'telegram' => [
                'enabled' => false,
                'bot_token' => '',
                'bot_username' => '',
                'delivery' => 'auto',
                'timeout' => 5,
                'link_ttl_minutes' => 10,
            ],
        ],
        /*
         * Exemple de génération d'un hash Argon2id pour `config/users.json`.
         * La saisie se fait sur l'entrée standard, sans passer par l'historique
         * du shell. La méthode recommandée reste `php bin/wm user:create` ou
         * `php bin/wm user:password`, qui appliquent la politique de mot de
         * passe et écrivent `users.json` en 0600.
         *
         * php -r "echo 'Mot de passe: '; echo password_hash(rtrim(fgets(STDIN)), PASSWORD_ARGON2ID), PHP_EOL;"
         *
         * Coller ensuite le hash dans le champ `password_hash` du compte.
         * Voir `config/users.sample.json` et `config/users.README.md`.
         */
        'users_file' => __DIR__ . '/users.json',
        'max_users' => 20,
        /*
         * Jetons d'exécution URL des sauvegardes (facultatif : un cron externe
         * n'est pas nécessaire, une sauvegarde se lance aussi depuis l'interface).
         *
         * Chaque jeton est stocké HACHÉ (SHA-256) ; le jeton en clair ne figure
         * jamais dans ce fichier. Il sert uniquement dans l'URL appelée par le
         * cron externe ou un service de planification :
         *
         *   https://manager.example.fr/runjobs.php?token=<jeton en clair>
         *   https://manager.example.fr/runjobs.php?token=<jeton>&group=site-principal
         *   https://manager.example.fr/runjobs.php?token=<jeton>&pending=1
         *
         * (préfixer par app.base_path si l'application vit dans un sous-dossier :
         * https://manager.example.fr/manager-xxxxxx/runjobs.php?token=…)
         *
         * Générer un jeton et son hash avec une seule commande (double guillemets,
         * compatible Windows, Linux et macOS ; le jeton sort sur la 1re ligne,
         * son hash sur la 2e) :
         *
         *   php -r "define('TOKEN', bin2hex(random_bytes(32))); echo TOKEN, PHP_EOL, hash('sha256', TOKEN), PHP_EOL;"
         *
         * Champs de chaque entrée :
         *   id      : libellé libre pour s'y retrouver (ex. « cron-sauvegarde »).
         *   hash    : SHA-256 hexadécimal du jeton (2e ligne de la commande).
         *             Le jeton en clair n'est jamais enregistré ici.
         *   actions : actions autorisées : ['run'] pour lancer une sauvegarde,
         *             ['pending'] pour reprendre uniquement les tâches en
         *             attente, ['*'] (défaut, tout) ou une combinaison. Une
         *             entrée sans `actions` peut tout faire (compatibilité).
         *   groups  : groupes de sauvegarde autorisés, ex. ['site-principal'].
         *             Défaut ['*'] = tous les groupes activés. Avec une portée
         *             restreinte, utiliser le paramètre &group=<id> (le
         *             paramètre &groups=a,b n'est vérifié qu'avec ['*']).
         *   enabled : true par défaut ; false désactive le jeton sans le
         *             supprimer (utile pour une rotation).
         *
         * Sans paramètre de groupe, l'URL exécute tous les groupes activés ;
         * &group=<id> exécute un groupe précis ; &pending=1 reprend les tâches
         * restées en attente. Un appel renvoie du JSON. Si index.php/api.php
         * sont protégés par HTTP Basic, le cron doit envoyer l'en-tête
         * Authorization (ex. curl -u utilisateur:motdepasse).
         *
         * Exemple :
         *
         *   'worker_tokens' => [
         *       [
         *           'id' => 'cron-reprise',
         *           'hash' => 'hash-sha256-issu-de-la-commande',
         *           'actions' => ['pending'], // ne peut pas lancer de sauvegarde
         *           'groups' => ['*'],
         *           'enabled' => true,
         *       ],
         *   ],
         */
        'worker_tokens' => [],
        /*
         * Jetons de l'API de téléchargement des sauvegardes (lecture seule).
         *
         * Point d'entrée : backups.php (préfixé par app.base_path).
         *   GET /backups.php?action=list
         *   GET /backups.php?action=download&archive=<nom>.zip
         *   GET /backups.php?action=sidecar&archive=<nom>.zip
         *
         * Le jeton est transmis dans l'en-tête Authorization: Bearer <jeton>,
         * ou X-API-Token: <jeton> (utile derrière une authentification HTTP
         * Basic). Il n'est jamais accepté dans l'URL.
         *
         * Chaque entrée est stockée HACHÉE (SHA-256), comme worker_tokens :
         *   id      : libellé libre (ex. « synology »).
         *   hash    : hash('sha256', $jeton), jamais le jeton en clair.
         *   groups  : groupes autorisés ; ['*'] pour tous, sinon par exemple
         *             ['site-principal']. Les archives sans sidecar ou dont le
         *             groupe n'est pas autorisé sont invisibles.
         *   enabled : true par défaut ; false désactive l'entrée.
         *
         * Liste vide = API désactivée (réponse 404).
         *
         * Générer un jeton et son hash :
         *   php -r "define('TOKEN', bin2hex(random_bytes(32))); echo TOKEN, PHP_EOL, hash('sha256', TOKEN), PHP_EOL;"
         *
         * Un client PHP autonome d'exemple est fourni dans
         * tools/download_backups/ (voir README.md). Copier conf.example.php
         * vers conf.php, puis y placer le jeton en clair.
         */
        'backup_download_tokens' => [],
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

    'file_manager' => [
        // Une racine = un dossier accessible dans l'explorateur. Les racines
        // ne peuvent pas se chevaucher. Une racine parente de l'application
        // est autorisée, mais le sous-dossier du projet est alors masqué et
        // inaccessible. Une racine exactement dans le projet ou dans app/,
        // config/, var/, public/, vendor/ ou resources/ reste refusée.
        //
        // allow_sensitive_roots=true révèle le projet et lève cette protection :
        // le gestionnaire peut alors lire/modifier le code, les secrets et les
        // sauvegardes de l'application. À réserver à un besoin très précis.
        //
        // 'id' : 1 à 40 caractères, minuscules, chiffres, '-' ou '_' ;
        // doit commencer par une lettre ou un chiffre, et rester unique.
        'allow_sensitive_roots' => false,
        'roots' => [
            [
                'id' => 'site-principal',
                'label' => 'Site principal',
                'path' => '/home/compte/www/site-principal',
                'read_only' => false,
            ],
        ],
        'excluded_names' => ['.git', '.svn', '.hg', 'node_modules'],
        'list_page_size' => 1000,
        'max_preview_bytes' => 1048576,
        'max_edit_bytes' => 2097152,
    ],

    /*
     * Paramètres de la restauration locale. Ce budget est un garde-fou :
     * le code ne dépend pas de set_time_limit et retombe sur step_seconds
     * quand max_execution_time est absent, vide ou 0 (hébergement mutualisé).
     */
    'restore' => [
        // Durée de travail visée par appel restore.step.
        'step_seconds' => 8,
        // Marge conservée sous max_execution_time (ex. 30 s - 20 s = 10 s).
        'time_margin_seconds' => 20,
        // Lignes par transaction et fichiers par étape.
        'batch_rows' => 200,
        'files_per_step' => 100,
        // Applique aux dossiers restaurés le mode Unix enregistré dans
        // l'archive (masque 0777). false = dossiers laissés en 0755.
        // Sans effet sur les archives antérieures à directory_modes.
        'directory_modes' => true,
        // Durée de vie d'une session et fraîcheur de la sauvegarde de sécurité.
        'session_hours' => 24,
        'safety_backup_hours' => 24,
    ],

    /*
     * Sauvegardes locales.
     *
     * Un groupe produit une archive ZIP, chiffrée si encryption.enabled=true.
     * Chaque groupe choisit une clé dans encryption.keys. Les anciennes clés
     * doivent rester déclarées pour pouvoir lire/restaurer les anciennes
     * archives : ne supprimez jamais une clé encore utilisée.
     *
     * Déclenchement :
     *   php public/runjobs.php                 (tous les groupes activés)
     *   php public/runjobs.php --group=site-principal
     *   URL : public/runjobs.php?token=...&group=...
     *   UI : page Sauvegardes
     *
     * Aucun planificateur interne : le cron éventuel appartient à
     * l'hébergement ou à un service externe.
     */
    'backups' => [
        'encryption' => [
            // Si true, chaque entrée de l'archive est chiffrée AES-256.
            // ZipArchive/libzip doit supporter ZipArchive::EM_AES_256.
            'enabled' => true,
            'keys' => [
                'site-principal-2026' => [
                    // 32 caractères minimum ; jamais affiché dans l'UI ni les logs.
                    'password' => 'remplacer-par-un-mot-de-passe-de-32-caracteres-minimum',
                    'created_at' => '2026-12-13',
                ],
            ],
        ],

        // Clé HMAC qui authentifie les sidecars .meta.json.
        // Générer avec : php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
        'integrity_key' => 'remplacer-par-une-cle-hmac-de-64-caracteres',

        // Rétention globale des archives (pas de surcharge par groupe).
        // Pour chaque clé (local_days, s3_days) :
        //  - entier >= 0 : âge maximal en jours avant suppression ;
        //  - 0 : rétention désactivée pour cette cible (conservation illimitée) ;
        //  - clé absente ou null : valeur par défaut (31 local, 90 S3) ;
        //  - type invalide ("90", 90.0, true) ou valeur négative : ignoré
        //    silencieusement, retour à la valeur par défaut, sans erreur dans
        //    config:check.
        // Mettre null ne signifie donc PAS "pas de rétention" : c'est 0 qu'il
        // faut utiliser. La rétention S3 ne s'applique qu'aux groupes dont
        // s3.enabled vaut true.
        'retention' => [
            // Suppression locale après N jours.
            'local_days' => 31,
            // Suppression sur le stockage distant après N jours.
            's3_days' => 90,
        ],

        // Rétention de l'historique des tâches de sauvegarde.
        //  - days : supprime les tâches terminées (ni pending ni running)
        //    plus anciennes que N jours ; 0 désactive ce critère ;
        //  - max_jobs : conserve au plus N tâches terminées (les plus
        //    récentes) ; 0 désactive ce critère ;
        //  - max_log_bytes : taille maximale du journal d'une tâche ; au-delà,
        //    seules les dernières lignes sont conservées ; 0 désactive.
        // Les tâches pending et running ne sont jamais supprimées
        // automatiquement. Valeur absente, null, invalide ou négative :
        // défaut (7 jours, 200 tâches, 1 Mio).
        'job_retention' => [
            'days' => 7,
            'max_jobs' => 200,
            'max_log_bytes' => 1048576,
        ],

        // false (défaut) : construction par étapes bornées (une étape par
        // requête HTTP ou par invocation CLI), pour les hébergements qui
        // coupent les requêtes longues. Les trois réglages suivants ne
        // s'appliquent qu'à ce mode.
        // true : toute l'archive est construite dans la requête en cours (ou
        // le processus CLI), sans découpage.
        'single_step' => false,
        // Durée visée par étape HTTP (bornée aussi par
        // max_execution_time - time_margin_seconds si disponible).
        'step_seconds' => 50,
        // Marge conservée sous max_execution_time.
        'time_margin_seconds' => 20,
        // Limites d'une étape : fichiers et octets ajoutés avant de rendre la main.
        'files_per_step' => 20000,
        'bytes_per_step' => 1073741824,
        // Refuse de démarrer si l'espace libre sous data_dir est inférieur.
        'tmp_min_free_bytes' => 1073741824,
        // Politique des DEFINER SQL : strip | current_user | preserve.
        'definer_policy' => 'strip',

        // Vérification de fin de sauvegarde.
        // Le contrôle rapide (manifeste <-> entrées ZIP : nombre de fichiers,
        // octets, doublons, entrées orphelines) est toujours effectué.
        // La vérification stricte relit en plus les sources locales à la fin
        // et compare chaque fichier présent sur le disque au contenu du ZIP.
        'verification' => [
            // true = vérification stricte activée ; false = contrôle rapide seul.
            'strict' => true,
            // Fichiers modifiés/créés après le début de la sauvegarde :
            //  - ignore : ne pas exiger leur présence dans l'archive (défaut) ;
            //  - require : exiger leur présence, comme les autres fichiers.
            'recent_files' => 'ignore',
            // Fichier attendu absent de l'archive :
            //  - fail : la sauvegarde échoue, aucune archive n'est publiée (défaut) ;
            //  - warn : l'archive est publiée en statut « partiel » avec un
            //    avertissement visible dans la tâche et le manifeste.
            'on_missing' => 'fail',
        ],

        'groups' => [
            // Clé = identifiant du groupe : 1 à 40 caractères, minuscules,
            // chiffres, '-' ou '_' (ex. site_principal), en commençant par
            // une lettre ou un chiffre. Les 'id' des sources suivent la même
            // règle et doivent être uniques dans le groupe.
            'site-principal' => [
                'label' => 'Site principal',
                'enabled' => true,
                // Doit exister dans backups.encryption.keys.
                'encryption_key' => 'site-principal-2026',

                'sources' => [
                    [
                        'type' => 'dir',
                        'id' => 'fichiers',
                        'label' => 'Fichiers du site',
                        // Chemin absolu, lisible par le worker.
                        'path' => '/home/compte/www/site-principal',
                        // Préfixe dans l'archive ZIP, relatif, sans '..'.
                        'archive_path' => 'files/site-principal',
                        // Exclusions par motif (glob, ** = récursif).
                        'exclude' => ['cache/**', 'tmp/**', '*.log', '.git/**'],
                        // Si non vide : seuls ces motifs sont inclus.
                        'include' => [],
                        // null = pas de limite par fichier.
                        'max_file_bytes' => null,
                        // Les liens symboliques sont toujours ignorés en v1.
                        'follow_symlinks' => false,
                        // Une source optionnelle absente produit 'partial'.
                        'optional' => false,
                    ],
                    [
                        'type' => 'database',
                        'id' => 'base',
                        'label' => 'Base principale',
                        'host' => '127.0.0.1',
                        'port' => 3306,
                        'database' => 'site_principal',
                        'username' => 'backup_user',
                        'password' => 'remplacer',
                        'archive_path' => 'db/base',
                        'charset' => 'utf8mb4',
                        // Refuse les tables MyISAM/Aria si false.
                        'allow_non_transactional' => false,
                        // null = politique globale backups.definer_policy.
                        'definer_policy' => null,
                        // null = toutes les tables.
                        'include_tables' => null,
                        'exclude_tables' => [],
                        // Options pour les objets SQL : routines, événements, déclencheurs.
                        'include_routines' => true,
                        'include_events' => true,
                        'include_triggers' => true,
                    ],

                    /*
                     * Sources distantes (IMAP, Drive, Search Console).
                     *
                     * [
                     *     'type' => 'imap',
                     *     'id' => 'boite-contact',
                     *     'label' => 'Boîte contact',
                     *     'host' => 'imap.example.fr',
                     *     'port' => 993,
                     *     'encryption' => 'ssl',
                     *     'username' => 'contact@example.fr',
                     *     'password' => 'remplacer',
                     *     'folders' => null,
                     *     'exclude_folders' => ['Trash', 'Junk'],
                     *     'archive_path' => 'mail/contact',
                     *     'mirror_id' => 'contact',
                     *     'keep_deleted' => true,
                     * ],
                     * [
                     *     'type' => 'google_drive',
                     *     'id' => 'drive',
                     *     'label' => 'Documents Drive',
                     *     'auth' => [
                     *         'type' => 'service_account',
                     *         'file' => __DIR__ . '/credentials/drive-service-account.json',
                     *     ],
                     *     'types' => ['document', 'spreadsheet', 'presentation'],
                     *     'folder_ids' => [],
                     *     'archive_path' => 'drive',
                     *     'mirror_id' => 'drive',
                     *     'keep_deleted' => true,
                     * ],
                     * [
                     *     'type' => 'google_search_console',
                     *     'id' => 'gsc',
                     *     'label' => 'Search Console',
                     *     'auth' => [
                     *         'type' => 'oauth',
                     *         'client_file' => __DIR__ . '/credentials/oauth-client.json',
                     *         'token_file' => __DIR__ . '/credentials/oauth-token.json',
                     *     ],
                     *     'site' => 'sc-domain:example.fr',
                     *     'search_types' => ['web'],
                     *     'days_before' => 15,
                     *     'data_lag_days' => 3,
                     *     'dimensions' => ['date', 'query', 'page', 'country', 'device'],
                     *     'archive_path' => 'gsc/example.fr',
                     *     'format' => ['csv', 'jsonl'],
                     * ],
                     */
                ],

                // Upload S3 après publication locale.
                's3' => [
                    'enabled' => true,
                    // Nom d'un disque déclaré dans s3.disks.
                    'disk' => 'scaleway',
                    // Préfixe du groupe dans le bucket.
                    'prefix' => 'site-principal/',
                    // true : un échec S3 fait échouer la tâche (archive locale
                    // conservée) ; false : statut partiel.
                    'required' => false,
                ],

                // Canaux activés pour ce groupe.
                'notifications' => [
                    'telegram' => true,
                    'discord' => false,
                    'slack' => false,
                ],

                // Restauration locale de ce groupe.
                //
                // require_safety_backup : avant d'écraser des fichiers ou une
                // base, le moteur exige une archive récente (moins de 24 h)
                // du même groupe, différente de celle restaurée. Sinon l'API
                // répond SAFETY_BACKUP_REQUIRED et l'UI propose « Sauvegarder
                // maintenant ». Exception : restauration de fichiers vers un
                // dossier alternatif, qui n'écrase rien. La fraîcheur de 24 h
                // est actuellement codée en dur. true = comportement sûr
                // recommandé ; false n'est pas encore pris en compte par le
                // moteur (la sauvegarde de sécurité reste exigée).
                //
                // allow_database_rename : true autoriserait à restaurer une
                // base dont le nom diffère de la base cible déclarée dans
                // sources (remappage du nom). Aujourd'hui le moteur écrit
                // toujours dans la base de la source du groupe, sans
                // remappage : false comme true n'ont donc pas encore d'effet.
                // Garder false : un remappage naïf casserait les routines et
                // vues qui référencent le nom d'origine.
                //
                // Ces deux clés sont réservées : elles documentent l'intention
                // et pourront devenir actives dans une version ultérieure.
                'restore' => [
                    'enabled' => true,
                    'require_safety_backup' => true,
                    'allow_database_rename' => false,
                ],
            ],
        ],
    ],

    /*
     * Disques S3.
     *
     * Compatible AWS S3, Scaleway, OVH, Wasabi, MinIO…
     * Le préfixe final est : <base_prefix>/<groupe.prefix>/<archive>.
     * path_style=true est souvent nécessaire hors AWS (MinIO, certains OVH).
     * Les identifiants restent dans ce fichier privé (0600), jamais dans
     * l'interface ou les logs.
     */
    's3' => [
        'disks' => [
            'scaleway' => [
                'endpoint' => 'https://s3.fr-par.scw.cloud',
                'region' => 'fr-par',
                'bucket' => 'mon-bucket',
                'base_prefix' => 'website-manager',
                'path_style' => true,
                'access_key' => 'remplacer',
                'secret_key' => 'remplacer',
                // null | 'AES256' | 'aws:kms'
                'sse' => null,
                'timeout' => 30,
                'multipart_threshold' => 67108864,
            ],
            // Exemple MinIO local pour le développement :
            // 'minio' => [
            //     'endpoint' => 'http://minio:9000',
            //     'region' => 'us-east-1',
            //     'bucket' => 'wm-backups',
            //     'base_prefix' => 'website-manager',
            //     'path_style' => true,
            //     'access_key' => 'wm-minio',
            //     'secret_key' => 'remplacer',
            //     'sse' => null,
            //     'timeout' => 30,
            // ],
        ],
    ],

    /*
     * Notifications. Les canaux sont désactivés par défaut.
     * Les URL/tokens sont des secrets : ne les affichez jamais dans l'UI.
     * Les flags par groupe se trouvent dans backups.groups.<id>.notifications.
     */
    'notifications' => [
        'telegram' => [
            'enabled' => false,
            'bot_token' => null,
            'chat_id' => null,
            // Bot et chat dédiés aux notifications d'échec (null = bot/chat standard).
            'error_bot_token' => null,
            'error_chat_id' => null,
            'timeout' => 5,
        ],
        'discord' => [
            'enabled' => false,
            'webhook_url' => null,
            'error_webhook_url' => null,
            'username' => 'PHP Website Manager',
            'timeout' => 5,
        ],
        'slack' => [
            'enabled' => false,
            'webhook_url' => null,
            'error_webhook_url' => null,
            'timeout' => 5,
        ],
    ],
];
