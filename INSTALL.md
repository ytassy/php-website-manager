# Installation — PHP Website Manager

## Prérequis

- PHP **8.3 ou supérieur** (testé jusqu’en 8.6).
- Apache avec `AllowOverride All` ou équivalent pour `public/.htaccess`.
- Extensions PHP : `json`, `mbstring`, `openssl`, `session`, `filter`,
  `curl`, `fileinfo`, `pdo`, `pdo_mysql`, `zip`.
- MariaDB uniquement si la source `database` est utilisée.
- Le dossier `vendor/` de la release contient les dépendances : **Composer et
  Node ne sont pas requis sur le serveur de production**.
- `public/assets/` est fourni dans la release.
- HTTPS obligatoire en production.

## Construire le paquet

Voir [`DEPLOYMENT.md`](DEPLOYMENT.md) pour le build local, le tag GitHub et
la mise à jour.

## Installation depuis une release

1. Décompresser la release hors de la racine web.
2. Faire pointer le VirtualHost vers le sous-dossier `public/` uniquement.
3. Créer `config/Configuration.php` à partir de
   `config/Configuration.sample.php`, puis renseigner les secrets. Le fichier
   `config/users.sample.json` montre un compte complet ; le mot de passe de
   l’exemple n’est pas communiqué. Utilisez plutôt `bin/wm user:create` (voir
   `config/users.README.md`).
4. Permissions, **si `chmod` est disponible** :

```bash
chmod 700 config var
chmod 600 config/Configuration.php
```

En mutualisé, `chmod` n’est pas toujours accessible ni effectif. Utilisez alors
le gestionnaire de fichiers ou les permissions du panneau d’hébergement, et
appliquez la valeur la plus stricte proposée. Ne jamais utiliser `0666` ou
`0777` pour `config/`, `config/users.json` ou `var/`.

5. Vérifier :

```bash
php bin/wm config:check
```

6. Créer le compte administrateur (détails dans
   [Comptes et `config/users.json`](#comptes-et-configusersjson)) :

```bash
php bin/wm user:create --id=admin --email=admin@example.fr --name=Admin --two-factor
php bin/wm user:password --id=admin
```

7. Ouvrir `https://votre-domaine/manager/` (ou la racine si `base_path` est
   vide).

## Comptes et `config/users.json`

Le fichier `config/users.json` contient les comptes administrateurs. Il est
**privé** : permissions `0600`, jamais versionné, jamais placé dans `public/`.
Son chemin est défini par `security.users_file` ; s’il est déplacé, il doit
rester hors de la racine web.

### Méthode recommandée avec accès CLI

Le CLI crée le fichier s’il n’existe pas et applique les permissions :

```bash
php bin/wm user:create --id=admin --email=admin@example.fr --name=Admin --two-factor
php bin/wm user:password --id=admin
```

`user:create` demande le mot de passe, applique la politique et écrit
`config/users.json`. `--two-factor` active la 2FA par e-mail ; elle peut aussi
être modifiée ensuite dans **Mon compte**. Pour la 2FA Telegram, configurez
d'abord un bot dédié (voir ci-dessous) :

```bash
php bin/wm user:2fa --id=admin --enable --method=telegram_number
php bin/wm user:2fa --id=admin --enable --method=telegram_code --chat-id=123456789
```

L'utilisateur peut ensuite associer son chat depuis **Mon compte → Telegram**
(code d'appairage à usage unique). Si l'URL publique HTTPS est disponible :

```bash
php bin/wm telegram:webhook --set
```

Sans webhook, laisser `delivery` à `auto` ou `polling` : l'application
interroge Telegram pendant la connexion, aucune URL entrante n'est requise.

### Création manuelle sans accès console

De nombreux hébergements mutualisés n’offrent ni SSH ni terminal PHP. La
création manuelle est prise en charge : préparez le fichier sur votre poste,
puis envoyez-le par FTP ou via le gestionnaire de fichiers de l’hébergeur.

1. Générez le hash Argon2id **sur votre poste local** avec PHP 8.3+ :

```bash
php -r "echo password_hash(rtrim(fgets(STDIN)), PASSWORD_ARGON2ID), PHP_EOL;"
```

2. Copiez `config/users.sample.json` vers `config/users.json` et remplacez le
   hash et les informations du compte. La structure complète est ci-dessous.
3. Envoyez `users.json` dans `config/` (hors `public/`), puis appliquez
   `0600` via les permissions FTP ou le panneau de l’hébergeur.
4. Si vous n’avez pas non plus accès à `bin/wm`, connectez-vous directement à
   l’application : le compte du fichier est utilisable si le hash est valide.
   En cas de refus, vérifiez les permissions et la validité du JSON.

La commande de génération fonctionne sous Windows (`cmd.exe`), PowerShell,
macOS et Linux. N’utilisez pas un générateur de hash en ligne pour un mot de
passe réel.

L’exemple contient un compte complet. Voici la structure attendue :

```json
{
    "schema": 1,
    "users": [
        {
            "id": "admin",
            "email": "admin@example.fr",
            "display_name": "Administrateur",
            "password_hash": "<hash Argon2id généré>",
            "two_factor": true,
            "mfa_method": "email",
            "telegram_chat_id": null,
            "telegram_username": null,
            "telegram_linked_at": null,
            "active": true,
            "must_change_password": false,
            "auth_version": 1,
            "created_at": "2026-12-14T00:00:00+00:00",
            "updated_at": "2026-12-14T00:00:00+00:00"
        }
    ]
}
```

Générer le hash sur l’entrée standard (compatible Windows, sans mot de passe
dans l’historique) :

```bash
php -r "echo password_hash(rtrim(fgets(STDIN)), PASSWORD_ARGON2ID), PHP_EOL;"
```

Remplacer `<hash Argon2id généré>` par la valeur affichée, puis :

```bash
chmod 600 config/users.json   # si disponible
php bin/wm user:list
```

Sans `chmod`, appliquez `0600` via le panneau ou le client FTP. Si votre
hébergeur ne propose que `0644`, gardez au minimum `config/` hors de `public/`
et vérifiez que le fichier n’est pas accessible par URL ; `config:check` le
signale comme avertissement.

`user:list` vérifie que le fichier est lisible et que les comptes sont valides.
Sans accès CLI, testez directement la connexion ; si elle échoue, contrôlez le
JSON, le hash et les permissions `0600`.
Ne jamais écrire de mot de passe en clair dans ce fichier. Les champs
obligatoires sont `id`, `email`, `display_name`, `password_hash`, `two_factor`,
`active`, `must_change_password`, `auth_version`, `created_at`, `updated_at`.
`mfa_method`, `telegram_chat_id`, `telegram_username` et `telegram_linked_at`
sont optionnels ; sans `mfa_method`, la méthode est `email`.
La génération d’un hash et le détail des champs sont aussi dans
[`config/users.README.md`](config/users.README.md).

Si vous partez de `config/users.sample.json`, son hash correspond à un mot de
passe aléatoire non communiqué : réinitialisez-le avec
`php bin/wm user:password --id=admin`.

### Vérification

```bash
ls -l config/users.json
# attendu : -rw------- ... config/users.json
```

Si `security.users_file` pointe ailleurs, appliquer les mêmes permissions au
fichier et à son dossier.

### Mise à jour intégrée

Depuis la version 0.9.7, le tableau de bord propose une carte « Mise à jour ».
La procédure complète, les permissions requises et le repli FTP sont dans
[`DEPLOYMENT.md`](DEPLOYMENT.md#mise-à-jour-intégrée) et
[`Docs/16-MISES-A-JOUR.md`](Docs/16-MISES-A-JOUR.md).

Points à retenir :

- PHP doit pouvoir écrire dans la racine, `app/`, `bin/`, `config/`,
  `public/`, `resources/`, `updater/` et `var/` ;
- accès HTTPS sortant vers `raw.githubusercontent.com`, `api.github.com` et
  `github.com` ;
- HTTP Basic/IP recommandé sur `public/updater_<id>/index.php` ;
- la première mise à jour depuis 0.9.6 est manuelle : cette version ne
  contient pas `updater/`.

### Mise à jour manuelle via le gestionnaire de fichiers

Si l’utilitaire ne peut pas écrire, l’ancienne procédure reste valable. Si
l’application est dans une racine parente et que
`allow_sensitive_roots=false`, son propre dossier est masqué. Pour le mettre à
jour depuis le gestionnaire :

1. faire une sauvegarde et vérifier l’archive ;
2. passer `file_manager.allow_sensitive_roots` à `true` dans
   `config/Configuration.php` — par FTP/panneau, puisque le fichier est dans le
   dossier masqué ;
3. recharger l’interface : le dossier de l’application devient visible ;
4. mettre à jour les fichiers ;
5. lancer `php bin/wm config:check` ;
6. remettre `allow_sensitive_roots` à `false` par FTP/panneau ;
7. vérifier la connexion et une sauvegarde.

Cette manipulation donne temporairement accès au code et aux secrets. Elle doit
rester courte, sur une instance sauvegardée, et ne jamais être laissée active.

### Permissions en mutualisé

- `chmod` peut être absent du shell, interdit par l’hébergeur ou sans effet sur
  le stockage.
- Utilisez le gestionnaire de fichiers, `SITE CHMOD` en FTP ou le panneau.
- Si `0600` est impossible, choisissez la valeur la plus restrictive possible.
- Le point non négociable reste : `config/` et `var/` **hors de `public/`**, et
  aucun `0777`.
- `php bin/wm config:check` signale les permissions trop larges comme
  avertissement, sans bloquer l’installation.

## Installation développement

Voir [`CONTRIBUTING.md`](CONTRIBUTING.md) et `docker/dev/start.sh`.

## Sous-dossier et discrétion

Il est recommandé d’installer l’application dans un sous-dossier non devinable,
par exemple `/manager-7f3c/`, et de le déclarer dans `app.base_path`. Le fichier
[`public/.htaccess`](public/.htaccess) contient des exemples commentés pour
protéger `index.php` et `api.php` par HTTP Basic et/ou restriction IP.

Sur un mutualisé sans Alias, copier
[`.htaccess.sample.txt`](.htaccess.sample.txt) en `.htaccess` dans le dossier
de l’application (`www/manager-xxxxxx/`), mettre `app.base_path = '/manager-xxxxxx'` et
ouvrir `https://exemple.fr/manager-xxxxxx/`. Voir
[`DEPLOYMENT.md`](DEPLOYMENT.md#déploiement-sur-le-serveur).

## Archives

`app.archive_dir` est configurable (chemin absolu, hors `public/`,
inscriptible). Un montage externe est accepté. Prévoir l’espace disque pour les
archives temporaires et finales.

## Téléchargement des sauvegardes

Un point d’entrée en lecture seule, `public/backups.php`, permet à un NAS ou
une autre machine de récupérer les archives locales et leurs métadonnées. Il est
désactivé par défaut ; activer un jeton dans
`security.backup_download_tokens` (hash SHA-256, portée par groupes,
`groups => ['*']` pour tout autoriser). Le jeton est transmis par
`Authorization: Bearer` ou `X-API-Token`, jamais dans l’URL.

Le client PHP autonome (PHP 8.3+) se trouve dans
[`tools/download_backups/`](tools/download_backups/README.md). Il télécharge
les archives et leurs métadonnées, vérifie leur intégrité et propose une
rétention locale par groupe (`keep`) avec un âge minimum de conservation
(`min_age_days`). Il peut aussi notifier la fin de la synchronisation sur
Telegram, Discord ou Slack.

Pour une commande ponctuelle ou un cron :

```bash
cp tools/download_backups/conf.example.php tools/download_backups/conf.php
chmod 600 tools/download_backups/conf.php
php tools/download_backups/get.php --dry-run
php tools/download_backups/get.php --keep=30 --min-age-days=7
```

## Tâches et cron

Aucun planificateur interne n’est fourni. Un cron externe peut appeler :

```bash
php public/runjobs.php --group=site-principal
# ou
curl "https://manager.example.fr/runjobs.php?token=...&groups=site-principal"

# Reprendre les tâches laissées en attente
php public/runjobs.php --pending
curl "https://manager.example.fr/runjobs.php?token=...&pending=1"
```

Pour le cron de reprise par URL, déclarez un jeton dédié dans
`security.worker_tokens` avec `'actions' => ['pending']` : il ne pourra que
reprendre les tâches, jamais déclencher une sauvegarde (voir
[`Docs/04-CONFIGURATION.md`](Docs/04-CONFIGURATION.md)).

Le serveur tente d’abord un processus CLI détaché, puis une requête loopback
signée. Sans `proc_open` ni loopback, l’interface affiche un lien d’exécution
signé (15 minutes, limité à la tâche) et relance les tâches `pending` à
l’ouverture de la page Sauvegardes.

## Hébergement mutualisé

- Les sauvegardes et les restaurations sont découpées en étapes bornées : le
  worker utilise `max_execution_time` avec une marge de 20 s et des étapes de
  8 s ; si la valeur est absente ou `0`, le budget court reste appliqué.
- Une étape de sauvegarde ajoute au plus 200 fichiers ou 64 Mio, referme le ZIP
  et enregistre l’état. L’étape suivante reprend sans dupliquer les entrées.
- Les timeouts PHP-FPM/proxy de l’hébergeur peuvent être plus bas : garder
  `backups.step_seconds` et `restore.step_seconds` prudents.
- Aucune restauration depuis S3 en v1.
- Les credentials S3/Google/IMAP restent hors de `public/`.
