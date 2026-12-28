# PHP Website Manager

<p align="center">
  <img src="Docs/ressources/icon_fond_blanc.webp" alt="PHP Website Manager" width="480">
</p>

Gestionnaire de fichiers en ligne et gestionnaire de sauvegardes pour sites web,
écrit en PHP sans framework, avec une interface Vue 3.

[![Dernière release](https://img.shields.io/github/v/release/ytassy/php-website-manager)](https://github.com/ytassy/php-website-manager/releases/latest)

Gestionnaire de fichiers, sauvegardes, sources distantes et restauration locale. La restauration depuis S3 est hors v1.

## Aperçu

<p align="center">
  <a href="Docs/images/dashboard1.webp" target="_blank" rel="noopener noreferrer">
    <img src="Docs/images/dashboard1.webp" alt="Tableau de bord" width="100%">
  </a>
  <br><strong>Tableau de bord</strong>
</p>

<p align="center">
  <a href="Docs/images/backups1.webp" target="_blank" rel="noopener noreferrer">
    <img src="Docs/images/backups1.webp" alt="Sauvegardes" width="100%">
  </a>
  <br><strong>Sauvegardes</strong>
</p>

| Gestionnaire de fichiers | Éditeur de fichiers |
| :---: | :---: |
| <img src="Docs/images/files1.webp" alt="Gestionnaire de fichiers" width="100%"> | <img src="Docs/images/files2.webp" alt="Éditeur de fichiers" width="100%"> |

| Restauration | Mon compte |
| :---: | :---: |
| <img src="Docs/images/restauration1.webp" alt="Restauration" width="100%"> | <img src="Docs/images/mon_compte1.webp" alt="Mon compte" width="100%"> |

## Fonctionnalités

- **Gestionnaire de fichiers** inspiré d'un explorateur de bureau :
  arborescence de racines configurables, favoris, grille/liste, sélection
  multiple, menu contextuel, glisser-déposer, upload, renommage, copie,
  déplacement, suppression, permissions, ZIP/dézip, téléchargement.
  Navigation, aperçu, téléchargement, création, renommage, copie/collage
  (ignorer ou écraser les conflits),
  suppression, permissions, upload progressif, glisser-déposer et favoris sont
  disponibles ; l’éditeur CodeMirror flottant et les archives ZIP sont
  également disponibles, y compris les archives ZIP AES-256 avec mot de passe.
- **Sauvegardes locales** : groupes de sources fichiers/MariaDB, archives ZIP
  AES-256 avec manifeste et sidecar, lancement UI/CLI/URL, historique et
  téléchargement, upload S3 et notifications Telegram/Discord/Slack ;
  sources IMAP, Google Drive et Search Console.
- **Restauration** : archives locales, fichiers (écrasement ou dossier
  alternatif), bases JSONL, sessions reprises et sauvegarde de sécurité.
- **Éditeur de code multi-onglets** dans une fenêtre flottante : PHP, CSS,
  SCSS, JavaScript, JSON, HTML, SQL, Markdown, `.htaccess` et Apache Conf, etc.
  (CodeMirror 6), avec barre d'état et protection des fichiers modifiés.
- **Sauvegardes** de dossiers de site, bases de données, boîtes IMAP, documents
  Google Drive et données Google Search Console.
- **Téléchargement des sauvegardes locales** vers un NAS ou une autre machine :
  API lecture seule à jeton dédié et client PHP autonome, avec rétention
  locale par groupe, âge minimum de conservation et notifications Telegram,
  Discord ou Slack.
- **Archives ZIP chiffrées** (AES-256), avec export SQL classique et format
  JSONL pour une restauration progressive.
- **Envoi S3** compatible Amazon, Scaleway, OVH, MinIO, etc.
- **Notifications** Telegram, Discord et Slack.
- **Restauration locale** de bases et de fichiers pilotée par l'interface, par
  étapes, avec sauvegarde de sécurité et reprise. S3 non pris en charge en v1.
- **Double authentification** optionnelle par utilisateur : code par e-mail,
  code par Telegram ou validation Telegram par correspondance de numéro
  (number matching), avec appairage du chat depuis « Mon compte ».
- **Déclenchement des sauvegardes** par interface, URL ou CLI, avec loopback
  signé, lien de repli et construction découpée pour les hébergements mutualisés.
- **Mises à jour intégrées** : contrôle de la dernière release GitHub via
  `version.json` (hors quota API), préparation d’un utilitaire autonome,
  affichage du SHA-256 attendu et calculé, remplacement du code en préservant
  `config/`, `var/`, `.htaccess` et `.htpasswd`, nettoyage depuis le tableau
  de bord.
- **Installation sur hébergement mutualisé** : Apache/PHP 8.3+, pas de Node ni
  de base de données applicative en production.

## Ce qui n'est pas prévu

- partage public de fichiers ;
- ouverture d'un fichier dans le navigateur ;
- gestion fine des droits (tous les comptes sont administrateurs) ;
- multilinguisme (interface en français) ;
- planificateur interne : un cron externe peut appeler l'URL ou le CLI ;
- restauration vers IMAP ou Google Drive.

## Installation

- [`INSTALL.md`](INSTALL.md) — installation production et mutualisé ; voir aussi `config/users.README.md` pour le format des comptes.
- [`DEPLOYMENT.md`](DEPLOYMENT.md) — paquet, release et mise à jour.
- [`SECURITY.md`](SECURITY.md) — sécurité et signalement.
- [`CONTRIBUTING.md`](CONTRIBUTING.md) — développement et tests.

## Démarrage rapide (développement)

L'environnement Docker publie ses ports à partir de 9000 et sert
l'application dans un sous-dossier `/manager` :

```bash
./docker/dev/start.sh
```

| Service | Adresse |
| --- | --- |
| Application | http://localhost:9000/manager/ |
| Vite (HMR) | http://localhost:9001 |
| Mailpit | http://localhost:9002 |
| MariaDB | 127.0.0.1:9004 |

Les ports hôtes sont configurables dans `docker/dev/.env`.

Le compte initial `admin` et son mot de passe sont créés au premier démarrage
et affichés par le script. Les codes 2FA e-mail arrivent dans Mailpit. La
2FA Telegram se configure via `security.two_factor.telegram` puis s'associe
depuis « Mon compte » ; sans URL publique, le mode `auto` interroge Telegram
pendant la connexion.

## Documentation de conception

La conception interne est dans [`Docs/`](Docs/README.md) :

- [`Docs/01-PROJET.md`](Docs/01-PROJET.md) — périmètre et vocabulaire ;
- [`Docs/02-ARCHITECTURE.md`](Docs/02-ARCHITECTURE.md) — architecture ;
- [`Docs/03-SECURITE.md`](Docs/03-SECURITE.md) — sécurité ;
- [`Docs/04-CONFIGURATION.md`](Docs/04-CONFIGURATION.md) — configuration ;
- [`Docs/05-GESTIONNAIRE-FICHIERS.md`](Docs/05-GESTIONNAIRE-FICHIERS.md) —
  explorateur et éditeur ;
- [`Docs/06-SAUVEGARDES.md`](Docs/06-SAUVEGARDES.md) — moteur de sauvegarde ;
- [`Docs/07-RESTAURATION.md`](Docs/07-RESTAURATION.md) — restauration ;
- [`Docs/08-API.md`](Docs/08-API.md) — API ;
- [`Docs/09-INTERFACE.md`](Docs/09-INTERFACE.md) — interface ;
- [`Docs/10-DEV-DOCKER.md`](Docs/10-DEV-DOCKER.md) — développement Docker ;
- [`Docs/11-ROADMAP.md`](Docs/11-ROADMAP.md) — lots de développement ;
- [`Docs/12-DECISIONS-ET-DEPENDANCES.md`](Docs/12-DECISIONS-ET-DEPENDANCES.md)
  — décisions et licences ;
- [`Docs/13-QUESTIONS-OUVERTES.md`](Docs/13-QUESTIONS-OUVERTES.md) — questions
  à trancher ;
- [`Docs/15-BRANDISATION.md`](Docs/15-BRANDISATION.md) — identité visuelle et
  ressources graphiques.
- [`Docs/16-MISES-A-JOUR.md`](Docs/16-MISES-A-JOUR.md) — mises à jour
  intégrées.

## Prérequis

- PHP **8.3 ou supérieur** (testé jusqu’en 8.6) ;
- extensions `pdo_mysql`, `zip` (avec AES-256), `openssl`, `mbstring`, `curl`,
  `json`, `fileinfo` ; `intl` recommandée ;
- Apache avec `mod_rewrite` (ou configuration équivalente) ;
- accès en écriture à `var/`, hors racine web ;
- HTTPS en production ;
- cron externe pour les sauvegardes planifiées (facultatif ; URL et CLI
  suffisent).

Aucune base de données n’est nécessaire pour l’application elle-même. Les bases
sauvegardées sont celles des sites.

## Installation rapide

La procédure complète est dans [`INSTALL.md`](INSTALL.md).

1. Extraire la release hors de la racine web.
2. Pointer le DocumentRoot sur `public/` — ou configurer un alias et
   `app.base_path` pour un sous-dossier.
3. Copier `config/Configuration.sample.php` vers `config/Configuration.php`
   et renseigner les secrets.
4. Appliquer les permissions :

```bash
chmod 700 config var
chmod 600 config/Configuration.php
```

En mutualisé, `chmod` peut être indisponible ou sans effet : utilisez le panneau
d’hébergement ou le FTP, avec la valeur la plus stricte possible.

5. Vérifier et créer le compte initial. Avec accès console, le CLI crée
   `config/users.json` en `0600`. Sans console (mutualisé), il peut être créé
   manuellement puis envoyé par FTP. Ce fichier ne doit jamais être versionné
   ni servi par le web :

```bash
php bin/wm config:check
php bin/wm user:create --id=admin --email=admin@example.fr --name=Admin --two-factor
php bin/wm user:password --id=admin
```

6. Ouvrir l’application en HTTPS.

> **Conseil de sécurité.** Installez l’application dans un sous-dossier non
> devinable du domaine plutôt qu’à la racine : les robots testent massivement
> la racine et les chemins connus. Complétez avec une protection HTTP Basic ou
> une liste d’IP sur `index.php` et `api.php`. Si le cron le permet, protégez
> aussi `runjobs.php`. Le détail des règles Apache est fourni en commentaire
> dans `public/.htaccess`. Un chemin discret ne remplace jamais
> l’authentification.

## Intégration continue et release

- **CI** : tests et build sur chaque pull request et sur `main`.
- **Release** : uniquement sur un tag `v*` ; aucune publication automatique
  depuis une branche.
- Une branche `release/...` peut servir de staging, mais la publication reste
  un tag immuable.
- Le workflow vérifie que le tag correspond à `app/Support/Version.php`, puis
  construit le ZIP et son SHA-256.

Voir [`DEPLOYMENT.md`](DEPLOYMENT.md) pour le détail.

## Développement

L'environnement Docker est décrit dans
[`docker/dev/README.md`](docker/dev/README.md) et
[`Docs/10-DEV-DOCKER.md`](Docs/10-DEV-DOCKER.md). Il fournit PHP/Apache,
MariaDB, Mailpit, Node/Vite et un compte administrateur de démonstration.

## Licence

[MIT](LICENSE). Les dépendances utilisées sont compatibles MIT/Apache-2.0/BSD ;
aucune dépendance GPL n'est incluse. Voir
[`Docs/12-DECISIONS-ET-DEPENDANCES.md`](Docs/12-DECISIONS-ET-DEPENDANCES.md).

## Sécurité

La politique de divulgation est dans [`SECURITY.md`](SECURITY.md). N’ouvrez pas
d’issue publique contenant un secret, une URL privée ou une donnée personnelle.
