# 04 — Configuration

## 1. Principes

- Une seule configuration applicative : `config/Configuration.php`.
- Aucune base de données pour la configuration, les comptes ou l'état.
- Le fichier est **hors du dossier public** et en `0600`.
- Le fichier réel n'est pas versionné ; seul `Configuration.sample.php` l'est.
- Toute valeur est validée au démarrage. Une configuration invalide empêche
  l'application de démarrer et produit un message générique + une entrée de
  journal détaillée.
- Aucun secret n'est renvoyé par l'API, affiché dans l'interface ou écrit dans
  un journal.
- Les comptes sont séparés : `config/users.json`, géré par l'application, pour
  ne jamais réécrire un fichier de configuration commenté.

## 2. Fichiers

| Fichier | Versionné | Permissions | Rôle |
| --- | --- | --- | --- |
| `config/Configuration.sample.php` | Oui | `0644` | Exemple commenté, placeholders uniquement. |
| `config/Configuration.php` | Non | `0600` | Configuration réelle. |
| `config/users.json` | Non | `0600` | Comptes et hachages de mots de passe. |
| `config/users.sample.json` | Oui | `0644` | Exemple de fichier de comptes, sans secret réel. |
| `config/credentials/*.json` | Non | `0600` | Clés de service Google, jetons OAuth. |
| `config/credentials/*.php` | Non | `0600` | Variante PHP d'un jeton OAuth si nécessaire. |
| `var/` | Non | `0700` | État d'exécution. |

`.gitignore` doit contenir au minimum :

```gitignore
/config/Configuration.php
/config/users.json
/config/credentials/*
!/config/credentials/.gitkeep
/var/
/vendor/
/node_modules/
/public/assets/
```

## 3. Structure de `Configuration.php`

Le fichier retourne un tableau PHP. Il ne définit pas de classe : la
configuration est une donnée, validée par `WebsiteManager\Config\Configuration`.
Cette forme évite d'exécuter du code applicatif dans le fichier de
configuration et facilite la génération en développement.

```php
<?php

declare(strict_types=1);

return [
    'schema' => 1,
    'app' => [ /* ... */ ],
    'security' => [ /* ... */ ],
    'mail' => [ /* ... */ ],
    'file_manager' => [ /* ... */ ],
    'backups' => [ /* ... */ ],
    's3' => [ /* ... */ ],
    'notifications' => [ /* ... */ ],
];
```

### 3.1 `app`

| Clé | Type | Défaut | Description |
| --- | --- | --- | --- |
| `name` | string | `PHP Website Manager` | Nom affiché. |
| `url` | string | — | URL de base HTTPS, sans slash final. Sert au déclenchement interne et aux liens des e-mails. |
| `base_path` | string | `''` | Sous-dossier d'installation (`/manager`), vide pour la racine. Utilisé par le routeur, l'API, les cookies et les assets. |
| `timezone` | string | `Europe/Paris` | Fuseau d'affichage et de nommage des archives. |
| `dev` | bool | `false` | Mode développement. Jamais déduit automatiquement. |
| `data_dir` | string | `dirname(__DIR__) . '/var'` | État privé. |
| `archive_dir` | string | `data_dir . '/backups'` | Archives locales. Chemin absolu, inscriptible, hors `public/`. Un montage externe est accepté (publication par copie + renommage si nécessaire). |
| `log_level` | enum | `error` | `debug`, `info`, `warning`, `error`. |
| `request_id_header` | string | `X-Request-Id` | En-tête de corrélation. |
| `max_request_bytes` | int | `1048576` | Corps JSON maximal. |

### 3.2 `security`

| Clé | Type | Défaut | Description |
| --- | --- | --- | --- |
| `https` | bool | `true` | Exige HTTPS et ajoute HSTS. |
| `trusted_hosts` | list<string> | `[]` | Hôtes acceptés ; vide = hôte de la requête. |
| `trusted_proxies` | list<string> | `[]` | CIDR des proxies pour `X-Forwarded-*`. |
| `session.name` | string | `wm_session` | Nom du cookie (préfixe `__Host-` si HTTPS). |
| `session.idle_minutes` | int | `120` | Inactivité maximale. |
| `session.absolute_hours` | int | `12` | Durée absolue. |
| `login.max_attempts` | int | `5` | Échecs avant blocage temporaire. |
| `login.window_minutes` | int | `15` | Fenêtre de comptage. |
| `two_factor.code_ttl_minutes` | int | `10` | Validité du code ou de la demande Telegram. |
| `two_factor.max_attempts` | int | `5` | Essais avant invalidation. |
| `two_factor.resend_seconds` | int | `60` | Délai de renvoi. |
| `two_factor.telegram.enabled` | bool | `false` | Active la méthode Telegram. |
| `two_factor.telegram.bot_token` | string | `""` | Jeton du bot BotFather (secret, jamais affiché). |
| `two_factor.telegram.bot_username` | string | `""` | Nom public du bot, sans `@` (facultatif). |
| `two_factor.telegram.delivery` | enum | `auto` | `auto`, `webhook` ou `polling`. |
| `two_factor.telegram.timeout` | int | `5` | Délai HTTP vers l'API Telegram (1 à 30 s). |
| `two_factor.telegram.link_ttl_minutes` | int | `10` | Validité du code d'appairage du chat. |
| `users_file` | string | `__DIR__ . '/users.json'` | Fichier des comptes. |
| `max_users` | int | `20` | Nombre maximal de comptes. |
| `worker_tokens` | list | `[]` | Jetons d'exécution URL, hachés, à portée par groupe et par action. |
| `backup_download_tokens` | list | `[]` | Jetons en lecture seule de l'API de téléchargement des sauvegardes, hachés et à portée. |

Exemple de jeton :

```php
'worker_tokens' => [
    [
        'id' => 'url-2026-01',
        'hash' => 'sha256_hex_du_jeton', // hash('sha256', $jeton)
        'actions' => ['pending'],        // ['run'], ['pending'], ['*'] ou combinaison
        'groups' => ['*'],               // ou ['site-principal']
        'enabled' => true,
    ],
],
```

Le champ `actions` limite ce que le jeton peut déclencher par URL :

- `run` : créer et lancer une sauvegarde (`?group=…`, `?groups=…` ou tous les
  groupes) ;
- `pending` : reprendre les tâches en attente (`?pending=1`) ;
- `*`, ou champ absent : toutes les actions (comportement historique).

Un jeton destiné à un cron externe de reprise peut ainsi être limité à
`['pending']` : même avec `groups: ['*']`, il n'a aucun droit de lancer une
nouvelle sauvegarde. Une valeur mal formée ou vide refuse toutes les actions.

Le jeton en clair n'est jamais stocké dans la configuration ; il est généré
une fois, affiché à l'opérateur et conservé dans le gestionnaire de secrets
de l'appelant (cron externe, webhook ou script).

Génération d'un jeton et de son hash en une commande (double guillemets pour
rester compatible avec Windows, Linux et macOS ; le jeton est affiché sur la
première ligne, son hash sur la seconde) :

```bash
php -r "define('TOKEN', bin2hex(random_bytes(32))); echo TOKEN, PHP_EOL, hash('sha256', TOKEN), PHP_EOL;"
```

#### 3.2.1 Jetons de téléchargement des sauvegardes

`security.backup_download_tokens` protège `public/backups.php`. Chaque entrée
est stockée hachée (SHA-256), avec une portée de groupes et un état :

```php
'backup_download_tokens' => [
    [
        'id' => 'synology',
        'hash' => 'sha256_hex_du_jeton', // hash('sha256', $jeton)
        'groups' => ['*'],               // ou ['site-principal']
        'enabled' => true,
    ],
],
```

La liste vide désactive l'API (`404`). Le jeton en clair se conserve
uniquement dans la configuration du client
([`../tools/download_backups/README.md`](../tools/download_backups/README.md)).
Il est transmis par `Authorization: Bearer` ou `X-API-Token`, jamais dans
l'URL. La génération du jeton et de son hash utilise la même commande que
pour `worker_tokens`.

#### 3.2.2 Double authentification par Telegram

La méthode Telegram est optionnelle et se choisit par compte. Deux modes sont
disponibles :

1. **Code Telegram** : le code à 6 chiffres est envoyé dans la conversation
   du bot, comme le code e-mail.
2. **Validation par numéro** : l'écran de connexion affiche un nombre à deux
   chiffres ; le bot envoie cinq boutons numériques et l'utilisateur doit
   appuyer sur le bouton qui correspond au nombre affiché. Un bouton
   « Ce n'est pas moi » refuse explicitement la connexion. Une seule réponse
   est acceptée : un numéro erroné refuse la demande. La correspondance de
   numéro est préférée à un simple bouton « Approuver » : elle évite les
   validations réflexes et le harcèlement de notifications.

Configuration minimale :

```php
'security' => [
    'two_factor' => [
        // ...
        'telegram' => [
            'enabled' => true,
            'bot_token' => '123456789:AA…',
            'bot_username' => 'mon_bot_mfa',
            'delivery' => 'auto',
            'timeout' => 5,
            'link_ttl_minutes' => 10,
        ],
    ],
],
```

Créer un bot dédié avec @BotFather, puis vérifier la configuration :

```bash
php bin/wm config:check
php bin/wm user:list
```

Chaque utilisateur associe son chat depuis **Mon compte → Telegram** : un code
d'appairage à usage unique est généré, puis l'utilisateur ouvre le lien
`https://t.me/<bot>?start=<code>` et appuie sur **Démarrer**. Le chat est
enregistré automatiquement dans `config/users.json`. Le lien est lié à
`auth_version` et révoqué à chaque changement de mot de passe, de méthode,
d'activation de la 2FA ou de dissociation. Pour remplacer un chat déjà associé,
il faut d'abord le dissocier : aucun nouveau lien n'est délivré tant que
l'ancien chat est présent.

**Réception des boutons.** Avec `delivery = auto` (défaut), le webhook est
accepté s'il est enregistré ; sinon l'application interroge Telegram
(`getUpdates`) pendant que la page de connexion attend. `polling` force
l'interrogation, `webhook` la désactive. Pour un hébergement sans URL publique,
laisser `auto` ou `polling` : aucune URL entrante n'est nécessaire.

Pour enregistrer le webhook (URL HTTPS publique obligatoire) :

```bash
php bin/wm telegram:webhook --set
php bin/wm telegram:webhook --info
php bin/wm telegram:webhook --delete
```

L'URL est `app.url + app.base_path + /telegram.php`. Le secret envoyé par
Telegram dans `X-Telegram-Bot-Api-Secret-Token` est dérivé de
`security.app_key` : ne pas changer `app_key` sans réenregistrer le webhook.
La valeur d'exemple de `security.app_key` est refusée par la validation :
générez une clé aléatoire avant d'activer le webhook.
Si l'application est protégée par HTTP Basic, exclure `telegram.php` de cette
protection, sinon Telegram reçoit `401` et les boutons ne fonctionnent pas.

Gestion par CLI :

```bash
php bin/wm user:2fa --id=admin --enable --method=telegram_number
php bin/wm user:2fa --id=admin --enable --method=telegram_code --chat-id=123456789
php bin/wm user:2fa --id=admin --unlink-telegram
```

Si Telegram est désactivé ou si le chat n'est plus associé, la connexion
retombe explicitement sur un code e-mail (événement `fallback` dans le journal
d'audit) pour ne pas verrouiller le compte.

### 3.3 `mail`

```php
'mail' => [
    'transport' => 'smtp', // smtp | mail
    'smtp' => [
        'host' => 'smtp.example.fr',
        'port' => 587,
        'encryption' => 'tls', // tls | ssl | none
        'username' => 'no-reply@example.fr',
        'password' => 'secret',
        'timeout' => 10,
    ],
    'from' => [
        'address' => 'no-reply@example.fr',
        'name' => 'PHP Website Manager',
    ],
],
```

Utilisé pour les codes 2FA et, si activé, les notifications par e-mail. Le
transport `mail()` est un repli pour les hébergements sans SMTP sortant ; il
est moins fiable et ne permet pas de vérifier la remise.

### 3.4 `file_manager`

```php
'file_manager' => [
    'roots' => [
        [
            'id' => 'site-principal',
            'label' => 'Site principal',
            'path' => '/home/compte/www/site-principal',
            'read_only' => false,
        ],
        [
            'id' => 'site-secondaire',
            'label' => 'Site secondaire',
            'path' => '/home/compte/www/site-secondaire',
            'read_only' => false,
        ],
    ],
    // false par défaut. true autorise une racine contenant le projet ou
    // pointant vers app/, config/, var/, public/, vendor/ ou resources/.
    'allow_sensitive_roots' => false,
    'excluded_names' => ['.git', '.svn', '.hg', 'node_modules'],
    'show_hidden_by_default' => true,
    'editable_extensions' => [
        'php', 'phtml', 'inc', 'css', 'scss', 'sass', 'less',
        'js', 'mjs', 'ts', 'json', 'html', 'htm', 'xml',
        'md', 'txt', 'yml', 'yaml', 'sql', 'htaccess', 'ini', 'conf', 'env',
    ],
    'editor_languages' => [
        'php' => 'php', 'phtml' => 'php', 'inc' => 'php',
        'css' => 'css', 'scss' => 'scss', 'sass' => 'sass', 'less' => 'css',
        'js' => 'javascript', 'mjs' => 'javascript', 'ts' => 'javascript',
        'json' => 'json', 'html' => 'html', 'htm' => 'html', 'xml' => 'xml',
        'md' => 'markdown', 'markdown' => 'markdown',
        'yml' => 'yaml', 'yaml' => 'yaml', 'sql' => 'sql',
        'htaccess' => 'apache', 'conf' => 'apache', 'ini' => 'ini', 'env' => 'ini',
    ],
    'max_edit_bytes' => 2097152,
    'max_preview_bytes' => 1048576,
    'max_upload_bytes' => 104857600,
    'max_upload_files' => 50,
    'allowed_upload_extensions' => null, // null = toutes
    'list_page_size' => 1000,
    'zip' => [
        'max_entries' => 10000,
        'max_uncompressed_bytes' => 10737418240,
        'max_compression_ratio' => 100,
    ],
    'thumbnails' => false,
    'allow_symlink_root' => false,
],
```

Règles de validation des racines :

- `id` unique, `[a-z0-9][a-z0-9_-]{0,39}` ;
- `label` non vide, 100 caractères maximum ;
- `path` absolu, existant, dossier, non lien symbolique (sauf option) ;
- par défaut, une racine **parente** du projet est acceptée, mais le
  sous-dossier du projet est masqué et inaccessible ;
- une racine qui est exactement le projet, ou qui se trouve dans `app/`,
  `config/`, `var/`, `public/`, `vendor/` ou `resources/`, reste refusée ;
- `allow_sensitive_roots=true` révèle le projet, lève cette protection et
  produit un avertissement dans `config:check` ;
- pas de chevauchement entre racines ;
- pas de racine contenant `config/`, `var/`, `vendor/` ou le projet ;
- permissions de lecture/écriture cohérentes avec `read_only` ;
- `editable_extensions` sans point initial, en minuscules.

`editor_languages` associe une extension à un mode CodeMirror. Une extension
absente est ouverte en texte brut. `.htaccess` et les fichiers sans extension
`htaccess` utilisent le mode Apache Conf.

### 3.5 `backups`

```php
'backups' => [
    'encryption' => [
        'enabled' => true,
        // Registre global des clés ; chaque groupe choisit la sienne.
        'keys' => [
            'site-principal-2026' => [
                'password' => 'mot-de-passe-de-32-caracteres-minimum',
                'created_at' => '2026-12-13',
            ],
            'site-secondaire-2026' => [
                'password' => 'autre-mot-de-passe-de-32-caracteres',
                'created_at' => '2026-12-13',
            ],
        ],
    ],
    'integrity_key' => 'secret-hmac-des-sidecars', // 32 octets aléatoires minimum
    'retention' => [
        'local_days' => 31,
        's3_days' => 90,
    ],
    'job_retention' => [
        'days' => 7,
        'max_jobs' => 200,
        'max_log_bytes' => 1048576,
    ],
    'single_step' => false,
    'tmp_min_free_bytes' => 1073741824,
    'definer_policy' => 'strip', // strip | preserve | current_user
    // Découpage de la construction en appels HTTP bornés (mutualisé).
    'step_seconds' => 50,
    'time_margin_seconds' => 20,
    'files_per_step' => 20000,
    'bytes_per_step' => 1073741824,
    'verification' => [
        'strict' => true,
        'recent_files' => 'ignore', // ignore | require
        'on_missing' => 'fail',     // fail | warn
    ],
    'groups' => [
        'site-principal' => [
            'label' => 'Site principal',
            'enabled' => true,
            'encryption_key' => 'site-principal-2026',
            'sources' => [ /* voir ci-dessous */ ],
            's3' => [
                'enabled' => true,
                'disk' => 'scaleway',
                'prefix' => 'site-principal/',
            ],
            'notifications' => [
                'telegram' => true,
                'discord' => false,
                'slack' => false,
            ],
            'restore' => [
                'enabled' => true,
                'require_safety_backup' => true,
                'allow_database_rename' => false,
            ],
        ],
    ],
],
```

Chaque groupe possède une clé de chiffrement distincte (`encryption_key`), qui
doit exister dans le registre `backups.encryption.keys`. Le registre conserve
aussi les anciennes clés, identifiées par le `key_id` inscrit dans le sidecar
de chaque archive. Une clé ne peut être supprimée que si aucune archive
existante ne l'utilise.

Les identifiants de groupes et de sources suivent la même règle que ceux des
racines : 1 à 40 caractères, minuscules, chiffres, `-` ou `_`, en commençant
par une lettre ou un chiffre. Un identifiant de source est unique dans son
groupe.

Un groupe peut déclarer **plusieurs sources `dir` et plusieurs sources
`database`**, comme pour IMAP, Drive et Search Console. La restauration permet
de choisir les sources à restaurer ; chaque dossier et chaque base cible est
retrouvé par l'identifiant de sa source.

Deux sources `dir` d'un même groupe ne peuvent pas cibler le même dossier ni
des dossiers qui se recouvrent (`/srv/site` et `/srv/site/uploads` sont
refusés) : une restauration ne doit pas écraser deux fois la même cible. De
même, deux sources `database` ne peuvent pas viser la même base
(`host`, `port` et `database` identiques).

Les `archive_path` d'un même groupe doivent être distincts et ne pas être
préfixes l'un de l'autre : `files/site` et `files/site/uploads` sont refusés,
car les deux sources écriraient des entrées ZIP en collision (le builder ignore
alors silencieusement l'entrée déjà présente). Le contrôle est fait au sens des
segments : `files` et `files2` restent autorisés.

`backups.job_retention` contrôle l'historique des tâches de sauvegarde
(`var/jobs/*.json` et leurs journaux `var/jobs/logs/*.jsonl`) :

- `days` : supprime toute tâche qui n'est ni `pending` ni `running` lorsque sa
  date de fin (ou, à défaut, son dernier heartbeat ou sa création) dépasse N
  jours ; `0` désactive ce critère ;
- `max_jobs` : ne conserve que les N tâches terminées les plus récentes ; `0`
  désactive ce critère ;
- `max_log_bytes` : plafonne chaque journal de tâche en conservant ses
  dernières lignes ; `0` désactive ce plafond.

Les tâches `pending` et `running` ne sont jamais supprimées automatiquement.
La purge est appliquée à la fin d'une tâche et lors du chargement de
l'historique ; supprimer une tâche retire aussi son journal, son marqueur
d'annulation et son dossier temporaire `var/tmp/backup-<id>`. Le bouton
**Purger** du panneau des sauvegardes et l'action API `backups.jobs.purge`
suppriment immédiatement toutes les tâches terminées (succès, échec,
annulation, interruption). Valeurs
absentes, `null`, invalides ou négatives : défauts 7 jours, 200 tâches et
1 Mio.

`single_step` (`false` par défaut) active la construction par étapes bornées
(une étape par requête HTTP ou par invocation CLI). Le mettre à `true`
construit toute l'archive locale dans la requête en cours, sans découpage :
c'est le mode le plus rapide, à réserver aux hébergements qui autorisent les
requêtes longues. L'envoi S3 éventuel reste découpé en étapes bornées même
dans ce mode.

Dans le mode étapes par défaut, `step_seconds`, `time_margin_seconds`,
`files_per_step` et `bytes_per_step` bornent chaque étape : le worker
s'arrête avant `max_execution_time` et déclenche l'étape suivante. La tâche
reste `pending` entre deux étapes et reprend au prochain appel (loopback,
CLI, cron ou lien d'exécution). Le découpage couvre non seulement la
collecte, mais aussi la vérification stricte, le chiffrement de l'enveloppe
AES-256, le calcul du SHA-256 et l'envoi S3 multipart. Le chiffrement et le
hachage avancent par blocs de `bytes_per_step` ; l'upload S3 traite au plus
128 Mio par étape. Valeurs par défaut : 50 s par étape, 20 s de marge sous
`max_execution_time`, 20 000 fichiers et 1 Gio. Valeurs acceptées :
`step_seconds` de 1 à 300, `files_per_step` de 10 à 200 000,
`bytes_per_step` de 1 Mio à 16 Gio.

#### Vérification de fin de sauvegarde

Avant toute publication, un **contrôle rapide** est toujours effectué : le
ZIP est relu et comparé au manifeste. Il vérifie le nombre de fichiers et les
octets décompressés de chaque source, les totaux généraux, les entrées en
doublon et les entrées qui ne dépendent d'aucune source déclarée. Une
incohérence fait échouer la sauvegarde : aucune archive n'est publiée.

Le réglage `backups.verification` contrôle la **vérification stricte**, qui
relit en plus les sources locales après la collecte :

- `strict` (booléen, `true` par défaut) : active la relecture des sources
  locales et compare chaque fichier présent sur le disque aux entrées du ZIP.
  `false` conserve uniquement le contrôle rapide.
- `recent_files` : traitement des fichiers modifiés ou créés après le début
  de la sauvegarde :
  - `ignore` (défaut) : ils ne sont pas exigés dans l'archive, pour éviter
    qu'un fichier créé pendant la sauvegarde (cache, upload) ne la fasse
    échouer ;
  - `require` : ils sont exigés comme les autres, ce qui garantit une
    photographie complète mais peut échouer sur un site actif.
- `on_missing` : comportement lorsqu'un fichier attendu est absent de
  l'archive :
  - `fail` (défaut) : la sauvegarde échoue, rien n'est publié ;
  - `warn` : l'archive est publiée avec le statut `partial`, un avertissement
    dans la tâche et dans le manifeste.

Les sources incomplètes (`complete=false`), optionnelles ou disparues du
disque au moment de la vérification ne sont pas contrôlées par la
vérification stricte : le contrôle rapide garantit déjà que ce qui est dans
l'archive correspond au manifeste. La vérification stricte ajoute un parcours
de métadonnées des sources (comme la phase d'analyse) ; elle peut être
désactivée si la vitesse prime sur cette garantie.

La construction comprend aussi une **phase d'analyse** préalable qui compte
les fichiers et octets des sources `dir` (curseur reprenable). Elle sert à
afficher une progression précise (analyse, collecte, finalisation) et des
totaux fichiers/octets ; le coût est un parcours de métadonnées `lstat`, sans
lecture des fichiers.

#### Source `dir`

```php
[
    'type' => 'dir',
    'id' => 'fichiers',
    'label' => 'Fichiers du site',
    'path' => '/home/compte/www/site-principal',
    'archive_path' => 'files/site-principal',
    'exclude' => ['cache/**', 'tmp/**', '*.log', '.git/**'],
    'include' => [],              // si non vide, seuls ces motifs sont inclus
    'max_file_bytes' => null,     // null = pas de limite individuelle
    'follow_symlinks' => false,   // toujours false en v1
],
```

#### Source `database`

```php
[
    'type' => 'database',
    'id' => 'base',
    'label' => 'Base principale',
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'site_principal',
    'username' => 'backup_user',
    'password' => 'secret',
    'archive_path' => 'db/base',
    'charset' => 'utf8mb4',
    'allow_non_transactional' => false,
    'definer_policy' => null, // hérite de backups.definer_policy
    'include_tables' => null, // null = toutes
    'exclude_tables' => [],
    'include_routines' => true,
    'include_events' => true,
    'include_triggers' => true,
],
```

#### Source `imap`

```php
[
    'type' => 'imap',
    'id' => 'boite-contact',
    'label' => 'Boîte contact',
    'host' => 'imap.example.fr',
    'port' => 993,
    'encryption' => 'ssl', // ssl | tls | none
    'username' => 'contact@example.fr',
    'password' => 'secret',
    'folders' => null,          // null = toutes les boîtes
    'exclude_folders' => ['Trash', 'Junk'],
    'archive_path' => 'mail/contact',
    'mirror_id' => 'contact',
    'keep_deleted' => true,
],
```

#### Source `google_drive`

```php
[
    'type' => 'google_drive',
    'id' => 'drive',
    'label' => 'Documents Drive',
    'auth' => [
        'type' => 'service_account',
        'file' => __DIR__ . '/credentials/drive-service-account.json',
    ],
    'types' => ['document', 'spreadsheet', 'presentation'],
    'folder_ids' => [],          // [] = tout le Drive accessible
    'archive_path' => 'drive',
    'mirror_id' => 'drive',
    'keep_deleted' => true,
],
```

Variante OAuth :

```php
'auth' => [
    'type' => 'oauth',
    'client_file' => __DIR__ . '/credentials/oauth-client.json',
    'token_file' => __DIR__ . '/credentials/oauth-token.json',
],
```

#### Source `google_search_console`

```php
[
    'type' => 'google_search_console',
    'id' => 'gsc',
    'label' => 'Search Console',
    'auth' => [
        'type' => 'oauth',
        'client_file' => __DIR__ . '/credentials/oauth-client.json',
        'token_file' => __DIR__ . '/credentials/oauth-token.json',
    ],
    'site' => 'sc-domain:example.fr',
    'search_types' => ['web'],
    'days_before' => 15,
    'data_lag_days' => 3,
    'dimensions' => ['date', 'query', 'page', 'country', 'device'],
    'archive_path' => 'gsc/example.fr',
    'format' => ['csv', 'jsonl'],
],
```

### 3.6 `s3`

```php
's3' => [
    'disks' => [
        'scaleway' => [
            'endpoint' => 'https://s3.fr-par.scw.cloud',
            'region' => 'fr-par',
            'bucket' => 'mon-bucket',
            'base_prefix' => 'website-manager',
            'path_style' => true,
            'access_key' => 'SCW...',
            'secret_key' => 'secret',
            'sse' => null,           // null | 'AES256' | 'aws:kms'
            'retention_days' => 90,
            'timeout' => 30,
            'multipart_threshold' => 67108864,
        ],
    ],
],
```

La rétention globale est surchargée par groupe via `backups.retention.s3_days`
si nécessaire. Le préfixe final est `<base_prefix>/<group-prefix>/<archive>`.

`multipart_threshold` (64 Mio par défaut) sépare l'envoi simple `PutObject`
de l'upload multipart. Au-dessus du seuil, les parties font environ 16 Mio
(la taille augmente automatiquement pour rester sous 10 000 parties) et
l'upload est reprenable après interruption, avec une progression visible
dans la tâche. `timeout` borne les requêtes HTTP du SDK.

### 3.7 `notifications`

```php
'notifications' => [
    'telegram' => [
        'enabled' => true,
        'bot_token' => '123456:secret',
        'chat_id' => '-1001234567890',
        'error_bot_token' => null, // null = bot_token
        'error_chat_id' => null, // null = chat_id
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
```

Les URL de webhook sont des secrets : elles ne sont jamais affichées en clair
après enregistrement. L'interface indique « configuré » et permet de tester.
Pour Telegram, `bot_token`/`chat_id` servent aux notifications de succès et
`error_bot_token`/`error_chat_id` aux échecs : un second bot peut ainsi être
dédié aux erreurs. Chaque valeur d'erreur est optionnelle et retombe sur la
valeur standard correspondante.

## 4. `config/users.json`

```json
{
  "schema": 1,
  "users": [
    {
      "id": "yann",
      "email": "yann@example.fr",
      "display_name": "Yann",
      "password_hash": "$argon2id$v=19$m=65536,t=3,p=1$...",
      "two_factor": true,
      "active": true,
      "auth_version": 1,
      "created_at": "2026-12-13T10:00:00Z",
      "updated_at": "2026-12-13T10:00:00Z"
    }
  ]
}
```

Règles :

- `id` : `[a-z0-9._-]{2,40}`, unique, non modifiable après création.
- `email` : valide, unique, normalisée en minuscules.
- `display_name` : 1 à 80 caractères.
- `password_hash` : Argon2id vérifié au chargement.
- `two_factor` : activable seulement si `mail` est configuré.
- `auth_version` : incrémenté à chaque changement de mot de passe, de 2FA ou
  de désactivation.
- Le fichier est écrit sous verrou, en `0600`, par fichier temporaire + rename.
  Une copie `users.json.bak` horodatée est conservée lors d'une modification.

Le bootstrap initial :

```bash
php bin/wm user:create --id=admin --email=admin@example.fr --name=Admin --two-factor
php bin/wm user:password --id=admin
php bin/wm config:check
```

## 5. Validation et diagnostic

`bin/wm config:check` vérifie :

- syntaxe PHP et schéma ;
- clés inconnues (erreur) et clés obsolètes (avertissement) ;
- chemins absolus, existence, permissions, chevauchement ;
- unicité des identifiants de racines, groupes, sources, clés et disques S3 ;
- accès en lecture aux sources, en écriture à `var/` et `archive_dir` ;
- capacité d'écriture ZIP chiffrée ;
- présence d'une clé `encryption_key` pour chaque groupe chiffré, avec une
  entrée correspondante dans `backups.encryption.keys` ;
- extensions PHP requises ;
- configuration e-mail si un compte a la 2FA ;
- cohérence des jetons (format du hash, portée vers des groupes existants) ;
- permissions `0600` des fichiers sensibles ;
- espace disque libre minimal.

La commande n'affiche jamais un secret : elle indique « défini », « absent » ou
« invalide ».

## 6. Rotation des secrets

| Secret | Procédure |
| --- | --- |
| Mot de passe utilisateur | Interface « Mon compte » ou CLI ; incrémente `auth_version`. |
| Clé d'archive d'un groupe | Ajouter une nouvelle entrée dans `encryption.keys`, changer `groups.<id>.encryption_key`, conserver l'ancienne entrée pour restaurer les archives existantes. |
| Clé HMAC des sidecars | La changer invalide la vérification des anciens sidecars. La conserver, ou régénérer les sidecars après avoir vérifié les archives concernées. |
| Jeton URL | Ajouter un nouveau jeton, mettre à jour l'appelant (cron externe, webhook, script), puis désactiver l'ancien. |
| Clés S3 | Créer une nouvelle paire, la tester, remplacer, révoquer l'ancienne. |
| IMAP | Mettre à jour le mot de passe, tester la connexion. |
| Google | Régénérer le jeton OAuth ou la clé de service, tester Drive/GSC. |
| SMTP | Mettre à jour, envoyer un e-mail de test. |

Les archives existantes ne sont pas rechiffrées automatiquement. La
restauration sélectionne la clé grâce au `key_id` du fichier `.meta.json`.

## 7. Mode développement

`docker/dev/start.sh` génère un `config/Configuration.php` de développement
si le fichier est absent (il ne copie pas le sample, qui contient des
placeholders de production). Il utilise :

- URL par `http://localhost:9000` et chemin `/manager` ;
- base par les identifiants du service MariaDB de développement ;
- chemins par ceux du conteneur ;
- secrets par des valeurs aléatoires conservées dans `docker/dev/.env` ;
- comptes de démonstration par `config/users.json` généré en mode dev ;
- `app.dev` à `true`.

Le fichier généré reste ignoré par Git. En production, il est écrit à la main
depuis l'exemple.

## 8. Exemple minimal complet

```php
<?php

declare(strict_types=1);

return [
    'schema' => 1,
    'app' => [
        'name' => 'PHP Website Manager',
        'url' => 'https://manager.example.fr',
        'timezone' => 'Europe/Paris',
        'dev' => false,
        'data_dir' => dirname(__DIR__) . '/var',
        'archive_dir' => dirname(__DIR__) . '/var/backups',
        'log_level' => 'error',
    ],
    'security' => [
        'https' => true,
        'trusted_hosts' => ['manager.example.fr'],
        'session' => ['name' => 'wm_session', 'idle_minutes' => 120, 'absolute_hours' => 12],
        'login' => ['max_attempts' => 5, 'window_minutes' => 15],
        'two_factor' => ['code_ttl_minutes' => 10, 'max_attempts' => 5, 'resend_seconds' => 60],
        'users_file' => __DIR__ . '/users.json',
        'max_users' => 20,
        'worker_tokens' => [
            ['id' => 'url', 'hash' => 'à-remplacer', 'groups' => ['*'], 'enabled' => true],
        ],
        'backup_download_tokens' => [],
    ],
    'mail' => [
        'transport' => 'smtp',
        'smtp' => [
            'host' => 'smtp.example.fr',
            'port' => 587,
            'encryption' => 'tls',
            'username' => 'no-reply@example.fr',
            'password' => 'à-remplacer',
            'timeout' => 10,
        ],
        'from' => ['address' => 'no-reply@example.fr', 'name' => 'PHP Website Manager'],
    ],
    'file_manager' => [
        'roots' => [
            ['id' => 'site', 'label' => 'Site', 'path' => '/home/compte/www/site', 'read_only' => false],
        ],
        'excluded_names' => ['.git', '.svn', 'node_modules'],
        'editable_extensions' => ['php', 'phtml', 'css', 'scss', 'js', 'json', 'html', 'md', 'txt', 'htaccess', 'conf'],
        'max_edit_bytes' => 2097152,
        'max_upload_bytes' => 104857600,
        'max_upload_files' => 50,
        'list_page_size' => 1000,
    ],
    'backups' => [
        'encryption' => [
            'enabled' => true,
            'keys' => [
                'site-2026' => ['password' => 'à-remplacer-32-caracteres-minimum', 'created_at' => '2026-12-13'],
            ],
        ],
        'integrity_key' => 'à-remplacer-32-caracteres-minimum',
        'retention' => ['local_days' => 31, 's3_days' => 90],
        'job_retention' => ['days' => 7, 'max_jobs' => 200, 'max_log_bytes' => 1048576],
        'single_step' => false,
        'step_seconds' => 50,
        'time_margin_seconds' => 20,
        'files_per_step' => 20000,
        'bytes_per_step' => 1073741824,
        'verification' => [
            'strict' => true,
            'recent_files' => 'ignore',
            'on_missing' => 'fail',
        ],
        'groups' => [
            'site' => [
                'label' => 'Site',
                'enabled' => true,
                'encryption_key' => 'site-2026',
                'sources' => [
                    [
                        'type' => 'dir',
                        'id' => 'fichiers',
                        'label' => 'Fichiers',
                        'path' => '/home/compte/www/site',
                        'archive_path' => 'files/site',
                        'exclude' => ['cache/**', '*.log'],
                    ],
                    [
                        'type' => 'database',
                        'id' => 'base',
                        'label' => 'Base',
                        'host' => '127.0.0.1',
                        'port' => 3306,
                        'database' => 'site',
                        'username' => 'backup_user',
                        'password' => 'à-remplacer',
                        'archive_path' => 'db/base',
                        'allow_non_transactional' => false,
                    ],
                ],
                's3' => ['enabled' => false, 'disk' => 'scaleway', 'prefix' => 'site/'],
                'notifications' => ['telegram' => false, 'discord' => false, 'slack' => false],
                'restore' => ['enabled' => true, 'require_safety_backup' => true, 'allow_database_rename' => false],
            ],
        ],
    ],
    's3' => ['disks' => []],
    'notifications' => [
        'telegram' => ['enabled' => false, 'bot_token' => null, 'chat_id' => null],
        'discord' => ['enabled' => false, 'webhook_url' => null, 'username' => 'PHP Website Manager'],
        'slack' => ['enabled' => false, 'webhook_url' => null],
    ],
];
```

## 9. Ce que la configuration ne doit pas contenir

- des chemins relatifs ou construits depuis une requête HTTP ;
- des secrets d'exemple réels ;
- des identifiants Google écrits en clair dans le fichier : préférer un
  fichier de credentials séparé ;
- des règles métier propres à un site (URL de réécriture, plugin, etc.) ;
- des commentaires personnels ou des notes de travail : le fichier réel reste
  privé, mais l'exemple public doit rester générique et professionnel.

## 10. Migration de configuration

Le champ `schema` permet des évolutions. Au démarrage :

- `schema` absent ou inférieur : message explicite invitant à consulter
  `UPGRADE.md` ; aucune migration automatique d'un fichier de secrets ;
- `schema` supérieur : refus ;
- les clés inconnues sont refusées pour éviter une faute de frappe silencieuse
  (une liste de clés obsolètes peut être tolérée avec avertissement).

Les migrations de configuration sont documentées dans `UPGRADE.md` et
n'écrivent jamais automatiquement dans le fichier de l'utilisateur.

### 3.8 `restore`

```php
'restore' => [
    // Budget doux par appel restore.step.
    'step_seconds' => 8,
    // Marge sous max_execution_time ; 30 s - 20 s = 10 s.
    'time_margin_seconds' => 20,
    'batch_rows' => 200,
    'files_per_step' => 100,
    // Applique aux dossiers restaurés le mode enregistré dans l'archive.
    'directory_modes' => true,
    'session_hours' => 24,
    'safety_backup_hours' => 24,
],
```

`directory_modes=false` laisse les dossiers restaurés en `0755` (ou dans leur
mode existant) ; les permissions des fichiers restent appliquées. Le réglage
n'a aucun effet sur les archives antérieures, qui ne contiennent pas de mode de
dossier.

Le budget ne repose pas sur `set_time_limit`. Si `max_execution_time` est
absent, vide, `false` ou `0` (cas fréquent en mutualisé), le worker utilise
`step_seconds`. Sinon il prend `min(step_seconds, max_execution_time -
time_margin_seconds)`, avec un plancher d'une seconde.

Ce même budget borne chaque étape de la phase `decrypt` d'une archive chiffrée :
le ZIP interne est déchiffré par morceaux et la progression indique les octets
traités.

## 11. Mises à jour intégrées

```php
'updates' => [
    // Désactiver en développement ou sur une instance non maintenue.
    'enabled' => true,
    // URL GitHub officielle ou fork : https://github.com/owner/repo.
    'repository' => 'https://github.com/ytassy/php-website-manager',
    // Cache du contrôle de version.json, en minutes (5 à 10080).
    'check_ttl_minutes' => 360,
],
```

Le contrôle périodique lit `version.json` sur
`raw.githubusercontent.com/<owner>/<repo>/HEAD/version.json`. `HEAD` suit la
branche par défaut, y compris pour un fork. Ce fichier ne consomme pas le
quota de 60 requêtes/heure de l’API ; le résultat est mis en cache. Il doit
rester synchronisé avec `app/Support/Version.php` :

```json
{
  "version": "0.9.7",
  "tag": "v0.9.7"
}
```

L’API GitHub n’est appelée qu’au moment de préparer une mise à jour, pour
obtenir l’URL de l’archive et son SHA-256. L’API non authentifiée est limitée
à 60 requêtes/heure par IP ; les réponses `304` ne sont exemptées qu’avec un
en-tête `Authorization`, d’où l’importance du cache. En cas de quota atteint,
l’utilitaire utilise l’URL déterministe de l’archive et de son fichier
`.sha256`.

La mise à jour intégrée nécessite que PHP puisse écrire dans la racine,
`app/`, `bin/`, `config/`, `public/`, `resources/`, `updater/` et `var/`, et
que les extensions `zip` et `curl` soient présentes. La préparation est
refusée depuis un checkout git (`.git` à la racine) et lorsque `enabled` vaut
`false`.

Le parcours, les cinq étapes, `updater/removals.json` et le nettoyage sont
décrits dans [`16-MISES-A-JOUR.md`](16-MISES-A-JOUR.md).
