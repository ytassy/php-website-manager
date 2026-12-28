# Environnement Docker de développement

Cet environnement publie ses ports **à partir de 9000**, pour cohabiter avec
d'autres projets locaux :

| Service | Adresse |
| --- | --- |
| Application | http://localhost:9000/manager/ |
| Vite (HMR) | http://localhost:9001 |
| Mailpit (UI) | http://localhost:9002 |
| SMTP Mailpit | localhost:9003 |
| MariaDB | 127.0.0.1:9004 |
| LocalStack S3 (profil `s3`) | http://localhost:9005 |

Les ports hôtes sont configurables dans `docker/dev/.env`.

L'application est volontairement servie dans un **sous-dossier** `/manager`
pour valider `app.base_path` dès le lot 1.

## Démarrage

```bash
./docker/dev/start.sh
```

Le script :

1. génère `.env` et les secrets de développement ;
2. crée `config/Configuration.php` et `config/users.json` si nécessaire ;
3. installe Composer et les dépendances npm ;
4. génère les favicons depuis `Docs/ressources/` ;
5. construit l'image PHP/Apache et démarre MariaDB, Mailpit, Vite et Apache ;
6. crée le compte `admin` (mot de passe affiché à la fin).

Le premier démarrage peut prendre plusieurs minutes. Aucune installation
locale de PHP, Composer ou Node n'est nécessaire.

## Commandes

```bash
./docker/dev/stop.sh
./docker/dev/php.sh --version
./docker/dev/php.sh bin/wm user:list
./docker/dev/npm.sh run build
./docker/dev/test.sh
./docker/dev/proc-open.sh off      # désactive proc_open dans le conteneur web
./docker/dev/proc-open.sh on       # le réactive
./docker/dev/proc-open.sh status
./docker/dev/test-proc-open.sh     # sauvegardes testées avec et sans proc_open
```

`php.sh` et `npm.sh` transmettent leurs arguments et utilisent l'UID/GID de
l'hôte. `test.sh` exécute PHPUnit puis le test HTTP de fumée.
`test-proc-open.sh` teste les quatre combinaisons
`proc_open` actif/désactivé × `single_step` true/false, puis restaure la
configuration et l'état initial de `proc_open`.

## Comptes et mails

Le compte initial est `admin` avec la 2FA activée. Le mot de passe est dans
`docker/dev/.env` (`WM_DEV_ADMIN_PASSWORD`) et a été affiché au démarrage.
Les codes de vérification et les e-mails de test arrivent dans Mailpit :
http://localhost:9002.

## Identité et permissions

Apache démarre en root pour ouvrir le port 80, puis ses processus de requête
utilisent l'UID/GID de l'hôte. Les fichiers de `var/`, `config/users.json` et
`public/` restent accessibles depuis votre compte.

Les secrets de `.env` sont réservés au développement. Ne jamais les réutiliser
en production.

## Dépannage

| Symptôme | Action |
| --- | --- |
| Page blanche / 500 | `docker compose logs web`, `docker/dev/php.sh bin/wm config:check` |
| Vite indisponible | `docker compose --profile dev logs vite` |
| 2FA non reçue | Vérifier Mailpit et les logs web |
| Port occupé | Modifier les ports dans `docker/dev/.env` |
| Identité Docker | Lancer depuis `docker/dev` avec `source ./identity.sh` |
