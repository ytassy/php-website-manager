# 10 — Développement Docker et publication

## 1. Objectifs

- Un environnement reproductible, sans installation locale de PHP, Composer,
  Node ou MariaDB.
- Les mêmes versions majeures que la production cible.
- Des données de démonstration isolées : site, base, boîte mail de test, S3
  local.
- Aucune configuration de production ni secret réel dans le dépôt.
- Des scripts simples : `start`, `stop`, `php`, `npm`, `test`.
- Un build de production reproductible, publié sans Node sur l'hébergement.

## 2. Services

| Service | Image / construction | Port local | Rôle |
| --- | --- | --- | --- |
| `web` | `php:8.4-apache` + extensions | `9000` | Apache/PHP, API, worker ; application servie sous `/manager/`. |
| `mariadb` | `mariadb:11.4` | `9004` (localhost) | Base de démonstration et base cible. |
| `mailpit` | `axllent/mailpit` | `9002` (UI), `9003` (SMTP) | Capture des e-mails 2FA. |
| `composer` | `composer:2` | — | `composer install` (profil `tools`). |
| `node` | `node:24-bookworm-slim` | — | `npm ci`, build, icônes (profil `tools`). |
| `vite` | même image Node | `9001` | HMR (profil `dev`). |

LocalStack (S3) est disponible via le profil `s3` et publié sur `9005` ; cet
environnement ne fournit pas de serveur IMAP de test.

La configuration exacte (noms, ports, volumes, healthchecks, UID/GID) est
écrite dans `docker/dev/compose.yaml`.

## 3. Volumes et identité

- Le code est monté depuis l'hôte dans `/workspace`.
- Les dépendances Composer et Node sont conservées dans
  `docker/dev/containers_datas/` pour éviter les mélanges avec l'hôte
  (binaires Linux, cache npm).
- `var/` et `config/` générés sont montés en écriture.
- Les processus PHP, Composer et Node utilisent l'UID/GID de l'utilisateur
  hôte (`start.sh` et `identity.sh`), afin que les fichiers créés restent
  accessibles depuis l'hôte.
- Apache démarre en root pour ouvrir le port 80 puis réduit les privilèges des
  processus de requête.

## 4. Scripts

```text
docker/dev/
├── compose.yaml
├── .env.example
├── identity.sh        exporte DEV_UID / DEV_GID
├── start.sh           .env, config, build, démarrage, attente de santé
├── stop.sh            arrêt sans suppression des données
├── php.sh             exécute PHP/Composer avec le bon utilisateur
├── npm.sh             exécute npm dans le conteneur Node
├── test.sh            suites et contrôles
├── README.md          mode d'emploi
├── php/
│   ├── Dockerfile
│   ├── apache.conf
│   ├── php.ini
│   └── entrypoint.sh
├── mariadb/
│   └── 001-demo.sql
└── containers_datas/  ignoré par Git
```

Commandes :

```bash
./docker/dev/start.sh
./docker/dev/stop.sh
./docker/dev/php.sh --version
./docker/dev/php.sh public/runjobs.php --list
./docker/dev/npm.sh run build
./docker/dev/test.sh
```

## 5. `.env` et secrets de développement

`start.sh` crée `.env` au premier lancement avec des secrets aléatoires :

```dotenv
DOCKER_HOST_IP=127.0.0.1
HTTP_PORT=9000
DB_PORT=9004
DB_NAME=wm_dev
DB_USER=wm_dev
DB_PASSWORD=…
DB_ROOT_PASSWORD=…
SMTP_PORT=9003
MAILPIT_PORT=9002
VITE_PORT=9001
WM_DEV_APP_KEY=…
WM_DEV_ADMIN_PASSWORD=…
WM_DEV_URL_TOKEN=…
```

- `.env` en `0600`, ignoré par Git.
- Les secrets ne sont jamais réutilisés en production.
- `start.sh` refuse une identité root sans variables explicites.
- `config/Configuration.php` est généré pour le développement avec les valeurs
  des conteneurs, uniquement s'il est absent (ce n'est pas une copie du sample
  de production). Il reste ignoré par Git.
- `config/users.json` est créé par `bin/wm user:create` au premier démarrage ;
  le mot de passe du compte `admin` est affiché par `start.sh` et conservé dans
  `docker/dev/.env`.

## 6. Images et extensions PHP

Extensions nécessaires :

- `pdo`, `pdo_mysql` ;
- `zip` (avec support AES-256 de `libzip`) ;
- `openssl`, `mbstring`, `json`, `curl`, `fileinfo`, `session`, `filter` ;
- `intl` (dates et formats) ;
- `iconv` ;
- `dom`, `xml`, `xmlwriter` pour Google/IMAP si nécessaire ;
- `sodium` non requis.

Le `Dockerfile` :

- part de `php:8.4-apache` ;
- installe les paquets `libzip-dev`, `libicu-dev`, `libonig-dev`,
  `libcurl4-openssl-dev`, `libxml2-dev`, `unzip`, `git` ;
- active `rewrite`, `headers` ;
- copie Composer ;
- copie `apache.conf` avec `DocumentRoot /workspace/public` et
  `AllowOverride All` ;
- désactive `display_errors` en production simulée, l'active en dev via
  `configuration.dev` ;
- définit `upload_max_filesize=100M`, `post_max_size=110M`,
  `memory_limit=256M`, `max_execution_time=0` pour le worker (à vérifier
  selon Apache/FPM).

Un healthcheck vérifie que `api.php?action=session` répond (même 401) et que
la base est joignable.

## 7. Vite

### 7.1 Développement

- `vite` sert les sources sur `http://localhost:9001`.
- `index.php` détecte `app.dev=true` et charge :
  - `/@vite/client` ;
  - `/src/main.js`.
- La CSP de développement autorise `http://localhost:9001` et
  `ws://localhost:9001` uniquement en dev.
- Vite autorise l'origine `http://localhost:9000` (CORS) et le HMR.
- Les appels API restent sur `http://localhost:9000` (même origine pour la
  page PHP), ou passent par un proxy Vite si l'on choisit de servir la page
  via Vite. La première solution est retenue : PHP sert la coquille, Vite sert
  les modules.
- Les variables d'environnement Vite ne contiennent aucun secret.

### 7.2 Production

- `npm ci && npm run build` produit `public/assets/` avec un manifeste Vite ;
  le build génère aussi les favicons et icônes à partir de `Docs/ressources/`
  (script `scripts/build-icons.mjs`, `sharp`).
- `index.php` lit le manifeste et injecte les bons fichiers (JS, CSS) avec des
  attributs d'intégrité si disponibles.
- Aucun script inline hors nonce.
- Les assets sont inclus dans la release ; le serveur n'exécute pas Node.

### 7.3 Build ponctuel

```bash
./docker/dev/npm.sh ci
./docker/dev/npm.sh run build
```

Le script refuse un build pendant que Vite tourne, pour éviter de corrompre
les dépendances partagées. Les sources de marque restent dans
`Docs/ressources/` ; les fichiers publics générés ne sont pas versionnés.

## 8. Données de démonstration

### 8.1 Site

La base MariaDB de développement contient `wm_dev.demo_notes` (créée par
`docker/dev/mariadb/001-demo.sql`) pour la source `database` du groupe de
démonstration.

`docker/dev/fixtures/site/` contient un petit site de démonstration
(`index.php`, `contact.php`, CSS, JS, SVG, `.htaccess`, dossier `uploads/`) qui
permet de tester l'explorateur, les aperçus, les chemins, les fichiers cachés et
les futures opérations d'écriture.

Dans le conteneur `web`, ce dossier est monté sur `/srv/site-demo`, en dehors de
`/workspace` : le gestionnaire de fichiers refuse par défaut toute racine
située dans le projet. `/srv/site-demo` est donc le chemin déclaré pour la
racine `site-demo` et pour la source `dir` du groupe de sauvegarde
`site-demo`. Le montage reste en lecture-écriture : les modifications faites
depuis l'interface sont visibles dans `docker/dev/fixtures/site/`.

### 8.2 Base

`mariadb/001-demo.sql` crée une base `wm_demo` avec la table InnoDB
`demo_users`, et la base `wm_dev` avec la table `demo_notes` utilisée par la
source de sauvegarde de démonstration.

### 8.3 Mail

`mailpit` capture les e-mails du flux 2FA. Le miroir IMAP n'est pas testé par
cet environnement : il nécessite un serveur dédié ou des tests d'intégration.

### 8.4 S3

LocalStack S3 est disponible dans le profil Docker `s3` :

```bash
docker compose --profile s3 up -d localstack localstack-init
```

Le bucket `wm-backups` est créé automatiquement. Le disque `localstack` de
l’exemple pointe sur `http://localstack:4566` avec `path_style=true` et les
identifiants de test LocalStack (`test`/`test`). Il n’est pas activé par défaut
pour les groupes de sauvegarde.

MinIO n’est plus publié sur Docker Hub ; si vous préférez MinIO, utilisez
l’image officielle `quay.io/minio/minio` et `quay.io/minio/mc`.

### 8.5 Configuration

Le groupe de démonstration `site-demo` sauvegarde le site fixture et la base
`wm_dev` source `demo_notes`. Les sources distantes (IMAP, Drive, GSC) et S3
ne sont pas configurées dans l'exemple.

Les identifiants Google ne sont pas fournis. Les tests Google utiliseront un
client HTTP simulé ; l'intégration réelle se fera avec les credentials de
l'utilisateur, hors dépôt.

## 9. Tests

### 9.1 Unitaires

```bash
./docker/dev/php.sh vendor/bin/phpunit --testsuite unit
```

Pas de base ni de réseau. Couvrent chemins, configuration, archives, 2FA,
CSRF, format JSONL, index de restauration, rétention, notifications.

### 9.2 Intégration

```bash
./docker/dev/test.sh
```

Le script :

1. démarre les services nécessaires ;
2. prépare la base de test ;
3. crée un site temporaire ;
4. teste l'authentification (mot de passe + 2FA via l'API Mailpit) ;
5. teste les fichiers (CRUD, upload, ZIP, chemins) ;
6. lance une sauvegarde fichiers + base, vérifie l'archive et le chiffrement ;
7. (si activé) envoie sur S3/LocalStack, vérifie la rétention ;
8. restaure la base par étapes, avec une interruption simulée ;
9. vérifie l'absence de secret dans les logs ;
10. nettoie les données de test.

Les tests d'intégration n'utilisent jamais la configuration de production.

### 9.3 Front

- `npm run test` (Vitest) pour les stores et utilitaires.
- `npm run build` doit réussir sans avertissement bloquant.
- Tests end-to-end Playwright (optionnels en CI, obligatoires avant release) :
  connexion, navigation, édition, sauvegarde, restauration.

### 9.4 Sécurité

Tests dédiés :

- traversée `../`, chemin absolu, NUL, encodage ;
- lien symbolique dans une racine et dans un ZIP ;
- zip slip, zip bomb ;
- CSRF absent/invalide ;
- jeton worker absent/invalide/expiré ;
- accès non authentifié à chaque action ;
- archive avec mauvaise clé, SHA-256 invalide, manifeste invalide ;
- injection SQL via un nom de table ou une valeur ;
- upload d'un nom dangereux ;
- absence de secrets dans les réponses et logs ;
- vérification des en-têtes de sécurité.

## 10. CI

GitHub Actions :

- matrice PHP 8.3, 8.4, 8.5, 8.6 ;
- Composer install + `composer validate` + `composer audit` ;
- PHPStan niveau 6 ;
- PHPUnit unitaires ;
- services MariaDB 11.4 et Mailpit pour l'intégration ; LocalStack via le profil `s3` ;
- Node 22 : `npm ci`, tests, build ;
- lint / format ;
- vérification que le build ne contient aucun sourcemap avec secrets ;
- audit de licences ;
- artefact de release (zip) à partir d'un tag.

Aucun déploiement automatique en production n'est prévu.

## 11. Release et installation

### 11.1 Artefact

Un tag `v1.0.0` produit :

```text
php-website-manager-1.0.0.zip
├── app/
├── bin/
├── config/Configuration.sample.php
├── config/users.sample.json
├── Docs/ressources/    sources de marque (logo, favicon)
├── public/
├── resources/
├── vendor/            (Composer --no-dev, licences incluses)
├── LICENSE
├── README.md
├── INSTALL.md
├── SECURITY.md
└── CHANGELOG.md
```

- `config/Configuration.php`, `config/users.json`, `config/credentials/` et
  `var/` ne sont **pas** dans l'archive.
- `public/assets/` est compilé et inclus.
- Un fichier `RELEASE.json` contient version, date, SHA-256 des fichiers
  critiques.
- L'archive de release est signée ou son SHA-256 est publié.

### 11.2 Installation mutualisée

1. Téléverser et extraire l'archive **hors** de `public_html`, par exemple
   `/home/compte/php-website-manager`.
2. Faire pointer le DocumentRoot sur
   `/home/compte/php-website-manager/public`.
3. Copier `config/Configuration.sample.php` vers `config/Configuration.php`,
   permissions `0600`.
4. Renseigner URL, secrets, racines, groupes, S3, notifications.
5. Créer un compte :

   ```bash
   php bin/wm user:create --id=admin --email=... --name=... --two-factor
   php bin/wm user:password --id=admin
   php bin/wm config:check
   ```

6. S'assurer que `var/` est inscriptible par PHP, `0700`.
7. Configurer HTTPS. Un cron externe est facultatif : l'URL, le CLI ou le
   lien d'exécution suffisent.
8. Se connecter, tester les connexions et lancer une première sauvegarde.

Si l'hébergement n'offre pas de SSH, le mot de passe peut être généré hors
ligne :

```bash
php -r "echo password_hash('mot-de-passe', PASSWORD_ARGON2ID), PHP_EOL;"
```

et collé dans `config/users.json`, avec `auth_version=1` et les champs requis.
La procédure est documentée dans `INSTALL.md`.

## 12. Dépannage

| Symptôme | Cause probable | Action |
| --- | --- | --- |
| 500 au démarrage | Configuration invalide, permissions `var/`, autoload absent. | `php bin/wm config:check`, journaux Apache. |
| 404 sur toutes les pages sauf accueil | `mod_rewrite` ou `.htaccess` non pris en compte. | Vérifier `AllowOverride`, la règle de repli. |
| Sauvegarde bloquée en attente | `proc_open` et loopback indisponibles ou pool FPM saturé. | Ouvrir le lien d'exécution proposé (15 min) ; recharger la page relance les tâches `pending`. |
| Sauvegarde interrompue | Timeout PHP-FPM, heartbeat expiré, worker tué. | Cliquer « Relancer » (reprend le dernier point de contrôle) ou `runjobs.php --pending`. |
| Chiffrement indisponible | `libzip` sans crypto. | Installer une version compatible ou désactiver le chiffrement en connaissance de cause. |
| Upload échoue | Limites PHP inférieures à la configuration. | Ajuster `upload_max_filesize`, `post_max_size`. |
| 2FA non reçue | SMTP/Mailpit mal configuré. | Tester la connexion e-mail, consulter Mailpit. |
| S3 403 | Endpoint, région, style de chemin ou identifiants. | Tester la connexion, vérifier la politique du bucket. |
| Restauration lente | Table très large, lots trop petits. | Ajuster `batch_rows`, utiliser le CLI pour une grosse base. |
| Session perdue | Domaine/cookie, HTTPS, horloge. | Vérifier `trusted_hosts`, `SameSite`, l'heure serveur. |

## 13. Production et développement : ce qui diffère

- `app.dev=false`, erreurs masquées, CSP stricte, HSTS.
- Assets compilés, Vite absent.
- HTTP interdit.
- Comptes réels, 2FA si possible.
- Cron externe facultatif (non requis).
- Rétention et notifications activées.
- Sauvegardes de sécurité testées.
- Aucun identifiant de démonstration.


## CI et release

- `.github/workflows/ci.yml` : PHP 8.3 à 8.6, tests, PHPStan, audits, build front.
- `.github/workflows/release.yml` : release sur tag `v*`.
- `scripts/build-release.sh` : `composer install --no-dev`, assets Vite, vendor,
  archive ZIP et SHA-256.
