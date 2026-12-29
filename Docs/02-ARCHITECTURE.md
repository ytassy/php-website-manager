# 02 — Architecture

## 1. Vue d'ensemble

```mermaid
flowchart LR
    Browser[Navigateur<br/>Vue 3 / Pinia / Router] -->|HTML + assets| Public[public/index.php]
    Browser -->|JSON + CSRF| API[public/api.php]
    Browser -->|polling tâches| API
    Public --> App[app/]
    API --> App
    App --> Config[config/Configuration.php<br/>config/users.json]
    App --> Var[var/ : sessions, jobs, restaurations,<br/>archives, logs, miroirs, verrous]
    App --> FS[Racines éditables]
    App --> DB[(Bases MariaDB cibles)]
    App --> IMAP[(Serveurs IMAP)]
    App --> Google[Drive / Search Console]
    App --> S3[S3 compatible]
    App --> Mail[SMTP / e-mail]
    External[URL jeton / CLI /<br/>lien d'exécution] --> Runner[public/runjobs.php]
    Runner --> App
    API -.->|déclenchement interne| Runner
```

Quatre points d'entrée publics, un seul dossier exposé (`public/`).

| Fichier | Rôle | Accès |
| --- | --- | --- |
| `public/index.php` | Coquille HTML de l'application Vue, injection du bootstrap. | Navigateur authentifié ou page de connexion. |
| `public/api.php` | API JSON : session, fichiers, sauvegardes, restaurations, réglages. | Session + CSRF, même origine. |
| `public/runjobs.php` | Exécuteur des tâches de sauvegarde et de transfert. | CLI local, URL à jeton, appel interne. |
| `public/telegram.php` | Webhook Telegram (validation par numéro, appairage). | Secret `X-Telegram-Bot-Api-Secret-Token` dérivé de `app_key`. |

Le code, la configuration, `vendor/` et `var/` sont **hors** de la racine web.
L'utilisateur pointe le DocumentRoot de l'hébergement sur `public/`.

## 2. Arborescence proposée

```text
php-website-manager/
├── app/                         Code PHP applicatif (namespace WebsiteManager\)
│   ├── Auth/                    Comptes, sessions, 2FA, limitation de débit
│   │   └── Telegram/            Bot, challenges, webhook, appairage
│   ├── Backup/                  Moteur de sauvegarde
│   │   ├── Archive/             Écriture/lecture ZIP, chiffrement, manifeste
│   │   ├── Database/            Dumper JSONL, export SQL, restauration
│   │   ├── Files/               Collecte de dossiers
│   │   ├── Imap/                Miroir IMAP incrémental
│   │   ├── Google/              Drive et Search Console
│   │   ├── S3/                  Dépôt compatible S3
│   │   ├── Notifications/       Telegram, Discord, Slack
│   │   └── Job/                 Tâches, verrous, progression, runner
│   ├── FileManager/             Chemins, listage, opérations, favoris, éditeur
│   ├── Http/                    Requête/réponse, routeur, CSRF, erreurs
│   ├── Config/                  DTO de configuration et validation
│   └── Support/                 Log, audit, atomicité, dates, tailles
├── bin/                         Outils CLI de maintenance
├── config/
│   ├── Configuration.sample.php Exemple commenté versionné
│   ├── Configuration.php        Configuration réelle, ignorée par Git, 0600
│   ├── users.json               Comptes, 0600, hors dépôt
│   └── credentials/             Clés Google, 0600, hors dépôt
├── public/                      SEUL dossier exposé
│   ├── index.php
│   ├── api.php
│   ├── runjobs.php
│   ├── .htaccess
│   ├── robots.txt
│   ├── favicon-16.png
│   ├── favicon-32.png
│   ├── apple-touch-icon.png
│   ├── icon-192.png
│   ├── icon-512.png
│   ├── icon-maskable-512.png
│   ├── site.webmanifest
│   ├── brand/                   Logo et icônes (générés)
│   └── assets/                  Build Vite versionné dans les releases
├── resources/
│   ├── frontend/                Sources Vue, Vite, SCSS
│   ├── templates/               Coquille HTML, pages d'erreur
│   └── mail/                    Modèles d'e-mails (2FA)
├── tests/
├── docker/dev/
├── Docs/
├── var/                         État privé, ignoré par Git, 0700
│   ├── backups/                 Archives locales + fichiers .meta.json
│   ├── sessions/                Sessions PHP
│   ├── mfa/                     Challenges Telegram et codes d'appairage
│   ├── jobs/                    Tâches et journaux
│   ├── restores/                Sessions de restauration
│   ├── mirrors/                 Miroirs IMAP et Drive
│   ├── logs/                    Application, audit, tâches
│   ├── locks/                   Verrous globaux et par ressource
│   ├── cache/                   Capacités, résultats de tests
│   └── tmp/                     Fichiers temporaires privés
├── vendor/                      Composer, hors dépôt si release
├── composer.json
├── composer.lock
├── LICENSE
└── README.md
```

## 3. Couches et responsabilités

| Couche | Responsabilité | Ne fait pas |
| --- | --- | --- |
| Points d'entrée | Démarrer, router, terminer la réponse, appliquer les en-têtes. | Métier, accès direct au système de fichiers. |
| `Http` | Requête validée, réponse JSON, erreurs normalisées, CSRF, origine. | Connaissance des écrans Vue. |
| Services (`Auth`, `FileManager`, `Backup`) | Cas d'usage, contrôles, orchestration. | Formatage HTML. |
| Domaine (`Support`, `Config`, modèles) | Chemins, archives, base, comptes, validation. | Sessions HTTP. |
| Infrastructure | PDO, IMAP, Google, S3, SMTP, système de fichiers. | Décisions de sécurité. |

Pas de conteneur d'injection : un `Context` explicite, construit au démarrage,
expose la configuration validée, le logger, l'audit et les fabriques de
services. Les points d'entrée instancient uniquement ce dont ils ont besoin.

## 4. Flux d'une requête UI

1. Apache sert `public/index.php` (ou `api.php`).
2. `index.php` :
   - vérifie la configuration, charge l'autoload ;
   - démarre la session privée et applique les en-têtes de sécurité ;
   - injecte `window.__WM_BOOT__` : version, utilisateur connecté éventuel,
     jeton CSRF, timezone, capacités (chiffrement ZIP, taille max d'upload),
     URL de base, drapeau DEV ;
   - ne renvoie aucune donnée métier sensible dans le HTML.
3. Vue démarre, restaure la route, charge l'état via l'API.
4. Chaque action POST envoie `X-CSRF-Token`. Le serveur vérifie session, CSRF,
   origine et rôles (tous administrateurs en v1).
5. Les erreurs sont renvoyées en JSON normalisé ; l'interface les affiche via
   la modale globale.

En développement, `index.php` charge les modules depuis le serveur Vite ; en
production, il lit le manifeste Vite et sert les fichiers compilés de
`public/assets/`.

## 5. Flux d'une sauvegarde

```mermaid
sequenceDiagram
    participant UI
    participant API
    participant Jobs as var/jobs
    participant Runner as runjobs.php
    participant Eng as Moteur
    participant S3
    participant Notif as Notifications

    UI->>API: backups.start(group)
    API->>Jobs: créer tâche
    API->>Runner: déclenchement (CLI, loopback signé, sinon lien d'exécution)
    API-->>UI: id de tâche
    Runner->>Jobs: verrou + passage en running
    Runner->>Eng: exécuter une étape bornée
    Eng->>Eng: sources → archive ZIP chiffrée (reprise possible)
    Eng->>Jobs: état de construction (phase, sources, totaux)
    Eng->>S3: upload + vérification
    Eng->>Notif: résumé
    Eng->>Jobs: statut final + journal
    UI->>API: backups.job(id) toutes les 2 s
    API-->>UI: progression
```

Le déclenchement par l'interface ne bloque jamais la requête HTTP. La boucle
locale est bornée à 1 s et le worker continue grâce à `ignore_user_abort(true)`.
Si aucun déclencheur immédiat n'est disponible (fonctions désactivées, pas de
loopback, pool FPM saturé), l'interface fournit un lien signé valable 15 minutes
que l'administrateur peut ouvrir ; aucun cron n'est requis. Une construction
longue est découpée en étapes : le ZIP est refermé, l'état est persisté dans la
tâche, et l'étape suivante reprend au dernier point de contrôle.

## 6. Flux d'une restauration

1. L'UI inspecte l'archive (locale ou S3) : manifeste, sources, taille,
   chiffrement, nombre de tables, période GSC.
2. Elle vérifie qu'une sauvegarde de sécurité récente existe pour le groupe.
3. Elle crée une **session de restauration** : petit fichier JSON privé
   contenant la cible, la portée, la phase et les compteurs.
4. Elle appelle `restore.step` en boucle. Chaque appel exécute un travail borné
   (une table, un lot de lignes, un lot de fichiers) sous verrou, met à jour le
   curseur, puis rend la main.
5. La restauration peut être reprise après fermeture du navigateur ou
   interruption réseau, tant que la session existe. Elle peut être annulée ; la
   base reste alors partiellement restaurée et la sauvegarde de sécurité sert
   de retour arrière.

Le détail de l'algorithme est dans [`07-RESTAURATION.md`](07-RESTAURATION.md).

## 7. État applicatif sans base de données

| État | Emplacement | Format | Durée de vie |
| --- | --- | --- | --- |
| Configuration | `config/Configuration.php` | Tableau PHP | Permanente |
| Comptes | `config/users.json` | JSON | Permanente |
| Sessions PHP | `var/sessions/` | Fichiers PHP | Timeout configuré |
| Tâches | `var/jobs/<uuid>.json` | JSON | 90 jours (configurable) |
| Journaux de tâche | `var/jobs/logs/<uuid>.jsonl` | JSONL | 90 jours |
| Sessions de restauration | `var/restores/<id>.json` | JSON | 24 h / jusqu'à abandon |
| Audits | `var/logs/audit-AAAA-MM-JJ.jsonl` | JSONL | 180 jours |
| Favoris | `var/users/<id>/favorites.json` | JSON | Permanente |
| Miroirs IMAP/Drive | `var/mirrors/` | Fichiers + index | Permanente |
| Archives | `var/backups/` | ZIP + `.meta.json` | Rétention configurée |
| Verrous | `var/locks/` | Fichiers vides | Pendant l'opération |

Toutes les écritures d'état suivent les mêmes règles :

- répertoire privé `0700`, fichiers `0600` ;
- écriture dans un fichier temporaire du même système de fichiers, `fsync`
  lorsque disponible, puis `rename()` atomique ;
- verrou `flock` pour les mises à jour concurrentes ;
- relecture et validation avant usage ;
- refus des liens symboliques sur les chemins d'état ;
- taille maximale bornée pour tout JSON lu.

## 8. Configuration et contextes

```text
Configuration.sample.php
        │ copie + secrets
        ▼
Configuration.php ── validation ──► Configuration (DTO immuable)
        │
        ├── users.json ──► AccountRepository
        ├── credentials/ ─► Google/IMAP/S3
        └── var/ ─────────► Jobs, sessions, archives
```

La configuration est validée au démarrage : types, chemins, identifiants,
unicité, permissions, présence des secrets requis. Une erreur de configuration
affiche une page générique et écrit le détail dans le journal serveur ; elle ne
révèle jamais de secret à l'écran.

Le mode développement est un drapeau explicite de configuration
(`app.dev`). Il n'est jamais déduit de l'adresse IP ni du nom d'hôte.

## 9. Front-end

| Choix | Détail |
| --- | --- |
| Vue 3 | Composition API et options API simples selon les composants ; pas de SSR. |
| Pinia | Stores `auth`, `ui`, `files`, `backups`, `restore`, `settings`. |
| Vue Router | Historique HTML5, routes lisibles, repli PHP vers `index.php`. |
| Vite | Build avec manifeste ; HMR en développement uniquement. |
| Bootstrap 5 | CSS uniquement ; composants interactifs maison pour maîtriser l'accessibilité et la CSP. |
| CodeMirror 6 | Éditeur multi-onglets dans une modale plein écran. |
| Axios | Client HTTP unique, intercepteurs CSRF, erreurs, timeout. |
| Bootstrap Icons | Icônes MIT, servies localement. |

Aucun CDN, aucune police distante, aucun script inline en production (hors
bootstrap JSON non exécutable ou script à nonce).

## 10. Séparation développement / production

| Aspect | Développement Docker | Production mutualisée |
| --- | --- | --- |
| PHP | 8.4 Apache, extensions complètes | 8.3+ selon hébergeur |
| Base | MariaDB 11.4 + jeu de démonstration | Bases cibles déclarées |
| Front | Vite (HMR) sur port dédié | `public/assets/` compilé |
| Config | `config/Configuration.php` généré | Éditée manuellement, 0600 |
| Mail | Mailpit | SMTP ou `mail()` configuré |
| S3 | MinIO | Scaleway, OVH, AWS, etc. |
| Worker | CLI + URL | CLI ou URL (cron externe facultatif) |
| Débogage | Erreurs détaillées dans les logs | Erreurs génériques à l'écran |

La procédure complète est dans [`10-DEV-DOCKER.md`](10-DEV-DOCKER.md).

## 11. Conventions de code

- `declare(strict_types=1);` dans tous les fichiers PHP.
- PSR-4 `WebsiteManager\` → `app/` ; PSR-12 ; PHPStan niveau 6 minimum.
- Noms de classes en anglais ; libellés en français.
- Pas d'accès direct à `$_GET`, `$_POST`, `$_SERVER` dans les services : la
  couche HTTP normalise une `Request`.
- Aucune commande shell pour les opérations de fichiers ; uniquement les
  fonctions PHP et les bibliothèques.
- Les exceptions métier sont typées (`InvalidPath`, `ArchiveInvalid`,
  `ConfigurationInvalid`, `JobBusy`, `DatabasePrivilegeMissing`, etc.).
- Pas de `var_dump`, `print_r`, `die` dans le code livré.
- Les commentaires expliquent une décision de sécurité ou un comportement
  non évident, pas la mécanique évidente.

## 12. Découpage technique et dépendances entre modules

```text
Http ──► Auth ──► Config/Accounts
  │
  ├────► FileManager ──► Support/Paths, Var/Favorites
  ├────► Backup ───────► Archive, Database, Files, Imap, Google, S3, Notifications, Job
  ├────► Restore ──────► Backup/Archive, Backup/Database, Backup/Files, Job
  └────► Settings ─────► Config, SystemInfo, Tests de connexion
```

`Backup/Database` ne dépend pas de l'HTTP. `Restore` réutilise les lecteurs
d'archive et le moteur SQL. `FileManager` ne connaît ni les sauvegardes ni S3.
Cette séparation permet de tester le moteur en CLI sans navigateur.

## 13. Limites connues de la conception

- L'enveloppe ZIP AES-256 à une entrée masque le contenu et les noms des
  entrées internes ; seul `archive.zip` est visible. Une fois extrait, le ZIP
  interne n'est plus chiffré.
- L'écriture et la lecture de l'enveloppe AES-256 utilisent OpenSSL
  (`AES-256-CTR` et HMAC-SHA1 du format WinZip AES) via `ZipAesWriter` et
  `ZipAesReader`. Elles ne dépendent pas du support AES de `libzip` ; celui-ci
  reste utilisé pour le ZIP interne non chiffré et le gestionnaire de fichiers.
  L'application teste la capacité de l'enveloppe au démarrage et refuse une
  sauvegarde chiffrée si elle n'est pas disponible.
- Sans base applicative, les listes de tâches sont des fichiers : un très grand
  nombre de tâches ralentit le listage. La rétention et la purge sont
  configurables.
- La restauration d'une base n'est pas atomique au niveau de la base entière
  (le DDL MariaDB ne l'est pas). La sauvegarde de sécurité et la reprise par
  étapes sont la réponse à cette limite.
- Un hébergement qui interdit `proc_open` et les requêtes loopback impose
  l'ouverture manuelle du lien d'exécution ; l'application l'indique et
  `backups.jobs` relance les tâches `pending`.
- Le découpage réduit le risque de dépassement de `max_execution_time`, mais un
  export de base ou un fichier unique très volumineux reste traité d'un bloc.
