# Préparer et déployer un paquet

## Option 1 — release GitHub

Le workflow [`.github/workflows/release.yml`](.github/workflows/release.yml) se
déclenche **uniquement sur un tag `v*`**. Le workflow CI reste sur `main` et les
pull requests ; une branche `release/...` peut servir de staging, mais elle ne
publie rien automatiquement.

Le workflow de release vérifie que le tag correspond à
`app/Support/Version.php`, exécute les tests, PHPStan et l’audit Composer, puis
construit l’archive.

```bash
version="$(php -r 'require "app/Support/Version.php"; echo WebsiteManager\Support\Version::CURRENT;')"
git add .
git commit -m "Release ${version}"
git tag -a "v${version}" -m "PHP Website Manager ${version}"
git push origin main
git push origin "v${version}"
```

Avant le tag, mettre à jour `app/Support/Version.php` et `version.json` avec
la même version ; le tag doit correspondre. Le workflow de release refuse un
écart.

Le workflow produit :

```text
build/php-website-manager-<version>.zip
build/php-website-manager-<version>.zip.sha256
```

Le ZIP contient `vendor/`, `public/assets/` et les fichiers publics : **ni
Composer ni Node ne sont nécessaires sur le serveur**.

## Option 2 — paquet local

Prérequis de build : PHP 8.3+, Composer, Node 22+, `npm`, `rsync`, `zip`.

```bash
cd php-website-manager
bash scripts/build-release.sh
```

Le script :

1. installe les dépendances PHP de production (`--no-dev`) ;
2. construit les assets Vite ;
3. copie `app/`, `bin/`, `public/`, `tools/`, `vendor/`, la configuration
   d’exemple et les documents publics ;
4. crée `build/php-website-manager-<version>.zip` et son SHA-256.

> Le build local remplace le `vendor/` de développement par le vendor de
> production. Pour retravailler ensuite : `composer install`.

Vérifier l’archive :

```bash
version="$(php -r 'require "app/Support/Version.php"; echo WebsiteManager\Support\Version::CURRENT;')"
sha256sum -c "build/php-website-manager-${version}.zip.sha256"
unzip -l "build/php-website-manager-${version}.zip" | head
```

## Déploiement sur le serveur

1. Déposer et décompresser l’archive **hors de la racine web** :

```bash
mkdir -p /home/compte/manager
unzip php-website-manager-<version>.zip -d /home/compte/
```

2. Créer la configuration :

```bash
cd /home/compte/php-website-manager
cp config/Configuration.sample.php config/Configuration.php
# Si chmod est disponible :
chmod 700 config var
chmod 600 config/Configuration.php
# Sinon : panneau d’hébergement ou FTP, valeur la plus stricte possible.
```

Renseigner au minimum :

- `app.url`, `app.base_path`, `app.timezone` ;
- `security.app_key`, `security.https=true`, `security.trusted_hosts` ;
- `security.users_file` hors `public/` ;
- `mail` pour la 2FA e-mail et, si souhaité,
  `security.two_factor.telegram` pour la 2FA Telegram (bot dédié) ;
- `file_manager.roots` ;
- `backups.encryption.keys`, `backups.integrity_key`, groupes/sources ;
- `archive_dir` (absolu, inscriptible, hors `public/`).

3. Apache : le DocumentRoot doit pointer sur `public/` uniquement.

Sous-dossier :

```apache
Alias /manager-7f3c /home/compte/php-website-manager/public
<Directory /home/compte/php-website-manager/public>
    AllowOverride All
    Require all granted
</Directory>
```

Puis `app.base_path` vaut `/manager-7f3c`.

### Mutualisé sans Alias : repli par rewrite

`Alias` et `<Directory>` exigent un accès vhost. Sinon :

1. Déployer l’application dans `www/manager-xxxxxx/` (le dossier qui contient
   `app/`, `config/`, `public/`, `var/`, `vendor/`).
2. Copier [`.htaccess.sample.txt`](.htaccess.sample.txt) en `.htaccess` dans
   ce dossier, pas dans `public/`.
3. Mettre `app.base_path = '/manager-xxxxxx'` dans `config/Configuration.php`.
4. Ouvrir `https://exemple.fr/manager-xxxxxx/`.

Le `.htaccess` sert `public/` en interne et refuse les dossiers privés ainsi
que `/manager-xxxxxx/public/` en 404. Les fichiers privés restent sous la racine
web : si l’hébergeur ignore `.htaccess`, ils redeviennent accessibles. Si
possible, préférer une racine web sur `public/` ou un symlink.

Vérifier : `/manager-xxxxxx/` s’ouvre, `/manager-xxxxxx/config/Configuration.php` et
`/manager-xxxxxx/public/` répondent 404.

4. Vérifier :

```bash
php bin/wm config:check
```

5. Créer le compte initial. Le CLI génère `config/users.json` s’il est absent,
   applique les permissions `0600` et calcule le hash Argon2id. Sans accès
   console (mutualisé), créez-le manuellement et envoyez-le par FTP : voir
   [`INSTALL.md`](INSTALL.md#comptes-et-configusersjson). Ne jamais versionner
   ce fichier ni le placer dans `public/` :

```bash
php bin/wm user:create --id=admin --email=admin@example.fr --name=Admin --two-factor
php bin/wm user:password --id=admin
```

Pour une création manuelle à partir de `config/users.sample.json`, voir
[`INSTALL.md`](INSTALL.md#comptes-et-configusersjson).

6. Ouvrir l’URL en HTTPS, activer la 2FA, protéger les points d’entrée
   (`index.php`, `api.php`, si possible `runjobs.php`) et mettre en place le
   cron éventuel. Les sauvegardes tentent un processus CLI, puis un loopback
   signé ; à défaut, l’interface affiche un lien d’exécution et relance les
   tâches `pending`. La construction est découpée par étapes bornées.

### 2FA Telegram

Avec une URL publique HTTPS, enregistrer le webhook après avoir configuré
`security.two_factor.telegram` :

```bash
php bin/wm telegram:webhook --set
php bin/wm telegram:webhook --info
```

L’URL est `app.url + app.base_path + /telegram.php`. Le secret est dérivé de
`security.app_key` : changer `app_key` impose de réenregistrer le webhook. Si
HTTP Basic protège `index.php`/`api.php`, exclure `telegram.php` de cette
protection, sinon Telegram reçoit `401`. Sans URL publique, laisser
`delivery` à `auto` ou `polling` : Telegram est interrogé pendant la
connexion, sans flux entrant.

## Mise à jour intégrée

La mise à jour se prépare depuis le tableau de bord (carte « Mise à jour ») :

1. vérifier la version disponible ;
2. cliquer « Préparer la mise à jour » ;
3. ouvrir le lien `public/updater_<id>/` ;
4. comparer le SHA-256 attendu avec la page GitHub ;
5. contrôler la liste des suppressions, puis cliquer « Appliquer » ;
6. revenir au tableau de bord et supprimer le dossier temporaire.

Prérequis :

- PHP peut écrire dans la racine, `app/`, `bin/`, `config/`, `public/`,
  `resources/`, `updater/` et `var/` ;
- extensions `zip` et `curl` disponibles ;
- accès HTTPS sortant vers `raw.githubusercontent.com`, `api.github.com`,
  `github.com` et les hôtes de téléchargement GitHub ;
- `updates.enabled=true` et `updates.repository` corrects ;
- pas de checkout git (`.git`) à la racine.

Protection : HTTP Basic/IP est recommandé. Le bloc `FilesMatch` de
`public/.htaccess` couvre `public/updater_<id>/index.php` ; un exemple
`DirectoryMatch` est fourni en commentaire. L’URL aléatoire seule n’est pas
une authentification.

Pendant les étapes 3 à 5, l’application répond 503 (`var/maintenance`). Ne
fermez pas la page : en cas d’interruption, rechargez-la pour reprendre à
l’étape courante. En cas d’échec, les anciens dossiers `.old-<horodatage>`
sont conservés pour une restauration manuelle. Le détail du parcours et des
suppressions est dans [`Docs/16-MISES-A-JOUR.md`](Docs/16-MISES-A-JOUR.md).

### Première mise à jour depuis 0.9.6

La version 0.9.6 ne contient pas `updater/` : la première mise à jour vers
0.9.7 se fait manuellement (archive ou FTP). Cette version embarque ensuite
l’utilitaire pour les suivantes.

### Repli manuel (FTP ou archive)

Si l’utilitaire ne peut pas écrire ou si l’instance est bloquée :

1. faire une sauvegarde et vérifier son archive ;
2. décompresser la release hors de la racine web ;
3. conserver `config/Configuration.php`, `config/users.json`,
   `config/credentials/`, tout `var/`, ainsi que `public/.htaccess`,
   `public/.htpasswd` et `public/.user.ini` ;
4. remplacer `app/`, `bin/`, `Docs/`, `resources/`, `vendor/`, `updater/` et
   `public/` sans écraser les fichiers de configuration ni les fichiers
   ajoutés à la main dans `public/` ;
5. copier les fichiers racine (`README.md`, `CHANGELOG.md`, `composer.json`,
   `composer.lock`, `version.json`, etc.) ;
6. exécuter `php bin/wm config:check` ;
7. tester une connexion et une sauvegarde avant de supprimer l’ancienne
   version ;
8. supprimer `var/maintenance` et le dossier `public/updater_*/` éventuel.

### Retour arrière

- Avant la clôture, les dossiers renommés `.old-<horodatage>` peuvent être
  remis en place par FTP.
- Après la clôture, restaurer la sauvegarde ou l’ancienne archive ; `config/`
  et `var/` n’ont pas été remplacés.
- Si l’application répond 503 après une réparation, supprimer
  `var/maintenance`.

Les migrations de schéma de configuration sont documentées dans
[`CHANGELOG.md`](CHANGELOG.md). L’application n’utilise pas de base de données
applicative.
