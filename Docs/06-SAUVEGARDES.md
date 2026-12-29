# 06 — Sauvegardes

## 1. Portée

Une sauvegarde produit **une archive ZIP par groupe**, contenant tout ou partie
des sources déclarées :

- dossiers de site ;
- bases MariaDB, avec **deux formats** : SQL classique et JSONL
  applicatif ;
- boîtes IMAP ;
- documents Google Drive ;
- données Google Search Console.

L'archive peut être chiffrée, conservée localement, envoyée sur S3 et notifiée
sur Telegram, Discord et/ou Slack.

Déclenchements supportés :

- interface web (tâche asynchrone) ;
- URL avec jeton (appel direct) ;
- CLI (cron externe facultatif ou intervention manuelle).

## 2. Vocabulaire opérationnel

| Terme | Sens |
| --- | --- |
| Groupe | Cible de sauvegarde (`site-principal`, `mails`, `docs`…). |
| Source | Élément d'un groupe (`dir`, `database`, `imap`, `google_drive`, `google_search_console`). |
| Tâche | Exécution d'une sauvegarde, identifiée par un UUID. |
| Exécuteur | `public/runjobs.php`. |
| Archive | ZIP final + `.meta.json`. |
| Instantané | Lecture cohérente des sources au moment de la collecte. |
| Sauvegarde partielle | Archive où une source n'a pas pu être lue complètement. |

## 3. Pipeline

```text
1. Création de la tâche (UI/CLI/URL)
2. Préflight : configuration, verrous, espace disque, capacités, connexions
3. Dossier temporaire privé
4. Analyse : comptage des fichiers et octets des sources `dir` (curseur
   reprenable), pour la progression et les totaux affichés
5. Collecte :
   a. dossiers → entrées ZIP
   b. base → JSONL canonique + export SQL
   c. IMAP → miroir incrémental → entrées ZIP
   d. Drive → miroir incrémental → entrées ZIP
   e. GSC → fichiers CSV/JSONL → entrées ZIP
6. Vérification stricte optionnelle des sources locales
7. Manifeste + fermeture ZIP
8. Contrôle rapide du manifeste et des entrées ZIP, puis chiffrement global
   éventuel (enveloppe ZIP AES-256) écrit en flux et par étapes reprenables
9. Calcul du SHA-256 par étapes, publication locale atomique + sidecar
10. Upload S3 multipart (optionnel), par étapes reprenables, + vérification
11. Rétention locale et S3
12. Notifications
13. Nettoyage temporaire, statut final et journal
```

### 3.1 Préflight

Avant toute écriture :

- configuration du groupe valide, sources non vides ;
- aucune autre sauvegarde du même groupe en cours (verrou) ;
- espace disque libre suffisant (`tmp_min_free_bytes`) ;
- dossier temporaire et dossier d'archives inscriptibles, permissions
  correctes ;
- capacité de chiffrement ZIP AES-256 testée si le chiffrement est activé ;
- accès en lecture aux dossiers sources ;
- connexion aux bases et vérification des privilèges ;
- connexions IMAP/Google/S3 si activées (un échec réseau peut être traité
  comme source partielle ou échec selon la configuration) ;
- clé d'archive courante présente et valide.

Le préflight échoue **avant** de produire une archive : aucune archive
incomplète n'est publiée silencieusement.

### 3.2 Instantané et cohérence

- Fichiers : les fichiers sont lus pendant la collecte ; un fichier modifié
  pendant sa lecture peut produire une version incohérente. Les fichiers
  critiques sont lus avec vérification de taille/date avant et après ; en cas
  de changement, une nouvelle tentative est faite, puis un avertissement.
- Base : transaction `REPEATABLE READ` avec
  `START TRANSACTION WITH CONSISTENT SNAPSHOT` pour les tables InnoDB.
  Voir §6.
- IMAP/Drive/GSC : miroirs incrémentaux ; la cohérence globale entre sources
  n'est pas garantie à la seconde, ce qui est acceptable pour une sauvegarde.

## 4. Tâches, verrous et progression

### 4.1 Fichiers d'état

```text
var/jobs/<uuid>.json          état de la tâche
var/jobs/logs/<uuid>.jsonl    journal lisible
var/locks/backup-global.lock  une sauvegarde à la fois (défaut)
var/locks/group-<id>.lock     une sauvegarde par groupe
```

État minimal :

```json
{
  "id": "uuid",
  "type": "backup",
  "group": "site-principal",
  "trigger": "ui",
  "status": "running",
  "phase": "database",
  "progress": {"percent": 42, "bytes_done": 123456, "items_done": 2, "items_total": 5},
  "created_at": "2026-12-13T10:00:00Z",
  "started_at": "2026-12-13T10:00:02Z",
  "finished_at": null,
  "heartbeat_at": "2026-12-13T10:01:12Z",
  "archive": null,
  "error": null,
  "token_hash": "…",
  "token_expires_at": "2026-12-13T10:15:00Z",
  "build": {
    "phase": "collect",
    "source_index": 1,
    "reports": [],
    "totals": {"files": 120, "bytes": 4096000},
    "current": {"type": "dir", "stats": {"warnings": []}}
  }
}
```

`build` n'est présent que pendant une construction découpée ; il est retiré
des réponses API et effacé après publication.

- Écriture atomique et verrouillée.
- Progression et heartbeat écrits au maximum toutes les 3 secondes pour éviter
  l'usure du disque.
- Une tâche `running` dont le heartbeat dépasse 5 minutes est marquée
  `interrupted` **si le verrou global est libre**. Un long export de base qui
  tient encore son verrou n'est donc pas interrompu à tort.
- La liste des tâches (`backups.jobs`) applique le même rafraîchissement que la
  lecture d'une tâche.
- Rétention : tâches et journaux purgés après `jobs_retention_days` (90 par
  défaut).

### 4.2 Statuts

| Statut | Sens |
| --- | --- |
| `pending` | Créée, pas encore prise par un exécuteur, ou en pause entre deux étapes de construction. |
| `running` | En cours. |
| `succeeded` | Archive produite et vérifiée ; S3 et notifications traités ou explicitement ignorés. |
| `partial` | Archive produite mais une source est incomplète ; restaurations automatiques limitées. |
| `failed` | Aucune archive valide publiée, ou échec bloquant. |
| `interrupted` | Exécution interrompue ; peut être relancée. |
| `cancelled` | Annulation demandée avant la publication. |

Une archive n'est publiée qu'après vérification. En cas d'échec, le
temporaire est supprimé ; aucune archive à moitié écrite n'apparaît dans la
liste.

### 4.3 Déclenchement depuis l'interface

1. `backups.start` crée la tâche et écrit son état.
2. Le serveur tente de déclencher l'exécuteur, dans cet ordre :
   - processus CLI détaché (`proc_open` disponible) → `dispatch = cli` ;
   - requête loopback interne vers `runjobs.php`, avec une URL signée HMAC
     limitée à cette tâche et valable 15 minutes → `dispatch = loopback` ;
   - échec des deux : l'interface fournit un **lien d'exécution** signé
     (`/runjobs.php?job=<uuid>&exp=<ts>&sig=<hmac>`), que l'administrateur
     peut ouvrir dans un onglet → `dispatch = manual`.
3. L'interface affiche « En cours » dès que le worker répond. Si la tâche reste
   `pending`, elle affiche le lien d'exécution et la commande CLI équivalente.
4. L'interface interroge `backups.job` toutes les 2 secondes et affiche la
   progression et les dernières lignes du journal.

La boucle locale est bornée (1 s) : un hébergement dont le pool PHP-FPM est
saturé ne bloque pas la requête de l'utilisateur. Le lien signé est le filet de
sécurité des hébergements qui interdisent `proc_open` et les requêtes loopback,
sans dépendre d'un cron. Il est régénéré à chaque lecture d'une tâche
`pending`, `interrupted` ou `failed` : l'interface peut donc proposer
« Relancer » même après un rechargement de page.

### 4.4 Exécution directe par URL et CLI

L'appel URL et l'appel CLI exécutent la sauvegarde **immédiatement**, sans
attente ni horaire configuré dans l'application :

- URL : `GET|POST /runjobs.php?token=<jeton worker>`
  - sans paramètre de groupe : exécute tous les groupes activés ;
  - `&group=<id>` : exécute ce groupe ;
  - `&groups=<id1>,<id2>` : exécute la sélection (les groupes inconnus ou
    désactivés sont refusés ou ignorés selon la politique documentée) ;
  - `&pending=1` : traite les tâches en attente (`pending`) ; avec un jeton
    limité à un groupe, ajouter `&group=<id>` pour restreindre la reprise ;
  - les jetons worker peuvent être limités par action (`actions`) : un jeton
    `['pending']` ne peut que reprendre des tâches, jamais en lancer ; voir
    [`04-CONFIGURATION.md`](04-CONFIGURATION.md) ;
  - `&job=<uuid>&exp=<ts>&sig=<hmac>` : exécute une tâche créée par l'UI avec
    une URL signée ; le jeton de tâche historique reste accepté.
- CLI :
  - `php public/runjobs.php` : tous les groupes activés ;
  - `--group=<id>` ou `--groups=<id1>,<id2>` : sélection ;
  - `--pending` : traite les tâches en attente (facultatif, pour un cron) ;
    ajouter `--group=<id>` pour restreindre la reprise à un groupe ;
  - `--job=<uuid>` : une tâche précise ;
  - `--list`, `--status=<uuid>`.
- Une exécution directe prend le verrou global et les verrous de groupe. Si une
  sauvegarde est déjà en cours, la seconde échoue avec un message clair
  (`JOB_BUSY`, HTTP 409) plutôt que de s'empiler silencieusement.
- URL avec plusieurs groupes (`&groups=a,b` ou tous les groupes activés) :
  chaque groupe est mis en file (`pending`) puis déclenché. Une seule
  sauvegarde s'exécute à la fois ; la suivante est lancée automatiquement à la
  fin de la précédente. La réponse est `{"ok":true,"jobs":[…]}` avec le
  premier déclenché et les autres en attente, sans `JOB_BUSY`.
- Un appel URL peut rendre la main après une étape si la construction est
  longue : la tâche renvoyée est alors `pending`. La suite part par loopback,
  ou au prochain `&pending=1`/`--pending`.
- Le worker ferme la session, désactive le buffer, applique
  `ignore_user_abort(true)` et `set_time_limit(0)` si possible.
- Une seule sauvegarde à la fois (verrou global).

### 4.4.1 Annulation

Une tâche `pending`, `running` ou `interrupted` peut être annulée depuis
l'historique du tableau de bord (bouton « Annuler », action API
`backups.cancel`) :

- tâche `pending` ou `interrupted` : passe immédiatement à `cancelled`, son
  dossier temporaire est supprimé et la tâche en attente suivante est lancée ;
- tâche `running` : un marqueur `var/jobs/<id>.json.cancel` est déposé ; le
  worker le vérifie à chaque progression et à chaque heartbeat, s'arrête,
  supprime le temporaire et passe lui-même la tâche à `cancelled`.

Une tâche annulée n'envoie pas de notification et n'est pas relançable.

### 4.5 Construction découpée et reprise

Par défaut (`single_step=false`), la construction est découpée en **étapes
bornées**. Chaque requête HTTP ou invocation CLI n'effectue qu'une étape : le worker
s'arrête avant `max_execution_time` (marge de 20 s), referme le ZIP et
enregistre son état dans la tâche. Il reste `pending` entre deux étapes, puis
l'étape suivante est relancée par loopback, CLI, cron ou lien signé.
Avec `single_step=true`, toute l'archive locale est construite dans la requête
en cours (ou le processus CLI), sans rendre la main entre les étapes : c'est
le mode le plus rapide mais il ne convient pas aux hébergements qui coupent
les requêtes longues. L'envoi S3 éventuel reste découpé en étapes bornées.
La phase d'analyse précède la collecte dans tous les modes.

- Le parcours des fichiers utilise un curseur persistant : une étape reprend
  exactement là où la précédente s'est arrêtée, sans relire les fichiers déjà
  archivés (coût linéaire). Les entrées déjà présentes dans le ZIP après un
  arrêt brutal sont retrouvées via un index construit une fois par étape.
- La barre de progression suit l'analyse (0–10 %), la collecte (10–80 %,
  proportionnelle aux octets ou fichiers de la source en cours), puis les
  sous-phases de finalisation : vérification stricte (80–81 %), préparation
  de l'archive (82 %), chiffrement (82–88 %), calcul de l'empreinte (88–89 %),
  publication (90 %), envoi S3 (90–99 %) et fin (100 %). Un heartbeat met à
  jour la progression pendant la collecte, le chiffrement, le hachage et
  l'upload, même en mode `single_step`. Pour une source `database`, la
  collecte avance par table terminée (`tables_done / tables_total`).
- Chaque tâche exposée par l'API comporte un tableau `phases` calculé à la
  lecture : une entrée par phase applicable (`id`, `label`, `status`,
  `progress` local entre 0 et 1). Les phases sans objet (chiffrement
  désactivé, S3 non configuré) sont omises. L'interface des sauvegardes
  l'affiche comme la liste des tâches de la restauration.
- Un groupe peut contenir plusieurs sources `dir` et plusieurs sources
  `database`. Les cibles de restauration doivent rester distinctes : deux
  dossiers ne peuvent pas se recouvrir, et deux bases ne peuvent pas viser la
  même base (`host`, `port`, `database`).
- Les `archive_path` des sources d'un groupe sont validés avant la collecte :
  deux sources ne peuvent pas partager le même chemin, ni l'une préfixer
  l'autre (`files` / `files/site`), sinon des entrées ZIP seraient ignorées
  silencieusement.
- `files_per_step` (20 000) et `bytes_per_step` (1 Gio) bornent aussi l'étape,
  même quand `max_execution_time` est absent ou désactivé.
- `backups.jobs` et `backups.job` relancent automatiquement les tâches
  `pending` (au plus deux toutes les 30 s) quand l'administrateur ouvre la page
  Sauvegardes. Un cron peut faire la même chose avec `--pending` ou `&pending=1`.
- Une tâche `running` sans verrou ni heartbeat depuis 5 minutes passe
  `interrupted`. Le verrou global est testé avant de la déclarer interrompue :
  un long export de base en cours n'est pas tué par erreur.
- `interrupted` et `failed` exposent un lien « Relancer ». `failed` repart de
  zéro (temporaire supprimé) ; `interrupted` reprend l'archive au dernier point
  de contrôle valide.

### 4.6 Pas de planificateur interne

L'application ne configure **aucune heure d'exécution**. Le déclenchement
périodique, s'il existe, appartient à l'hébergement ou à un service externe :

```cron
# Facultatif : sauvegarde de tous les groupes
0 3 * * * /usr/bin/php /home/compte/manager/public/runjobs.php

# Facultatif : un groupe précis
0 4 * * * /usr/bin/php /home/compte/manager/public/runjobs.php --group=site-principal

# Facultatif : reprendre les tâches laissées en attente
*/30 * * * * /usr/bin/php /home/compte/manager/public/runjobs.php --pending
```

```text
# Variante URL, appelée par un cron externe ou un webhook
https://manager.example.fr/runjobs.php?token=<jeton>&groups=site-principal,site-secondaire
https://manager.example.fr/runjobs.php?token=<jeton>&pending=1
```

Les crons des hébergements mutualisés sont souvent imprécis ou limités : la
conception ne repose donc pas sur eux. L'URL, le CLI et le lien d'exécution de
l'interface couvrent le lancement manuel et l'intégration externe.

Le jeton worker est stocké haché dans la configuration, avec une portée limitée.
Le lien signé ne peut exécuter qu'une tâche et expire en 15 minutes. Voir
[`03-SECURITE.md`](03-SECURITE.md), §9.

## 5. Archive

### 5.1 Nom et emplacement

```text
<group>_<AAAA-MM-JJ>__<HH-MM-SS>.zip
<group>_<AAAA-MM-JJ>__<HH-MM-SS>.zip.meta.json
```

Exemple : `site-principal_2026-12-13__03-00-00.zip`.

- Date dans le fuseau configuré (`Europe/Paris` par défaut).
- `group` : identifiant `[a-z0-9][a-z0-9_-]{0,39}` (tirets bas autorisés).
- Emplacement : `backups.archive_dir` / `var/backups`.
- Aucun écrasement : le verrou de groupe et la seconde d'horodatage suffisent ;
  en cas de collision, un suffixe aléatoire de 4 caractères est ajouté.
- La rétention ne supprime que les fichiers dont le nom correspond exactement
  au motif du projet.

### 5.2 Contenu

```text
manifest.json
files/<source-id>/...
db/<source-id>/info.json
db/<source-id>/database.jsonl
db/<source-id>/database.sql
db/<source-id>/restore-index.json
mail/<source-id>/<dossier>/<message>.eml
mail/<source-id>/index.json
drive/<source-id>/...
drive/<source-id>/index.json
gsc/<source-id>/<période>/keywords.csv
gsc/<source-id>/<période>/keywords.jsonl
```

- Les chemins d'archive sont déclarés par source (`archive_path`) et validés :
  relatif, sans `..`, sans caractère de contrôle.
- Les noms de fichiers d'origine sont conservés autant que possible, encodés
  en UTF-8, séparateur `/`.
- Les dossiers vides sont conservés.
- Les liens symboliques, sockets, périphériques et FIFO sont ignorés et
  signalés dans le manifeste.
- Les fichiers illisibles sont ignorés avec avertissement ; si une source
  entière est illisible, la tâche est `partial` ou `failed` selon la gravité.

### 5.3 Manifeste

```json
{
  "format": "wm-backup",
  "format_version": 2,
  "app_version": "1.0.0",
  "archive_id": "uuid",
  "group": {"id": "site-principal", "label": "Site principal"},
  "created_at": "2026-12-13T02:00:00Z",
  "timezone": "Europe/Paris",
  "encryption": {"enabled": true, "cipher": "zip-aes-256", "key_id": "site-principal-2026"},
  "directory_modes": true,
  "sources": [
    {
      "type": "dir",
      "id": "fichiers",
      "label": "Fichiers du site",
      "archive_path": "files/site-principal",
      "path": "/home/compte/www/site-principal",
      "file_count": 1234,
      "total_bytes": 45678901,
      "skipped_symlinks": 2,
      "skipped_unreadable": 0,
      "warnings": []
    },
    {
      "type": "database",
      "id": "base",
      "label": "Base principale",
      "archive_path": "db/base",
      "server": "MariaDB 11.4",
      "database": "site_principal",
      "charset": "utf8mb4",
      "collation": "utf8mb4_unicode_ci",
      "tables": 42,
      "rows": 123456,
      "complete": true,
      "missing_privileges": [],
      "jsonl": {"path": "db/base/database.jsonl", "size": 12345678, "sha256": "…"},
      "index": {"path": "db/base/restore-index.json", "size": 4567, "sha256": "…"},
      "sql": {"path": "db/base/database.sql", "size": 23456789, "sha256": "…"}
    },
    {
      "type": "imap",
      "id": "boite",
      "label": "Boîte contact",
      "archive_path": "mail/boite",
      "account": "contact@example.fr",
      "messages": 789,
      "total_bytes": 34567890,
      "folders": ["INBOX", "Sent"],
      "complete": true
    },
    {
      "type": "google_drive",
      "id": "drive",
      "label": "Drive",
      "archive_path": "drive",
      "files": 56,
      "total_bytes": 12345678,
      "complete": true
    },
    {
      "type": "google_search_console",
      "id": "gsc",
      "label": "Search Console",
      "archive_path": "gsc/example.fr",
      "site": "sc-domain:example.fr",
      "period": {"start": "2026-11-25", "end": "2026-12-10"},
      "rows": 1234,
      "complete": true
    }
  ],
  "totals": {"files": 1234, "bytes": 98765432},
  "warnings": []
}
```

Le manifeste est ajouté en dernier, puis l'archive est fermée. Il ne contient
aucun secret (pas de mot de passe, pas de clé S3).

Le champ `path` d'une source `dir` est le chemin absolu effectivement sauvegardé.
Il est **obligatoire** pour la restauration : l'écran de restauration le compare
au chemin configuré du groupe et refuse toute différence. Une archive dont une
source `dir` n'a pas de `path` n'est pas restaurable (aucune compatibilité n'est
prévue) : il faut la recréer.

`directory_modes=true` indique que les modes Unix des dossiers sont enregistrés
dans les attributs externes ZIP. Les archives antérieures n'ont pas ce champ :
leur restauration laisse les dossiers en `0755` pour ne pas confondre la valeur
par défaut de `addEmptyDir()` avec un vrai mode `0777`.

### 5.4 Sidecar

```json
{
  "format": "wm-backup-meta",
  "format_version": 1,
  "archive": "site-principal_2026-12-13__02-00-00.zip",
  "sha256": "…",
  "size": 123456789,
  "key_id": "site-principal-2026",
  "encrypted": true,
  "created_at": "2026-12-13T02:00:00Z",
  "group": "site-principal",
  "hmac": "hmac-sha256-du-contenu-precedent-avec-une-cle-de-configuration"
}
```

- Écrit atomiquement après vérification de l'archive.
- Utilisé pour lister, vérifier et télécharger sans ouvrir l'archive.
- Il ne contient ni manifeste complet ni secret.
- Le `hmac` authentifie les métadonnées (sha256, taille, clé, groupe) avec la
  clé `backups.integrity_key` de la configuration. Il détecte une substitution malveillante du
  sidecar et de l'archive, pas seulement une corruption accidentelle. Il est
  vérifié avant toute restauration.

### 5.5 Chiffrement

- Le ZIP est d'abord construit sans chiffrement (déflate), puis **enveloppé**
  dans un second ZIP à **une seule entrée** (`archive.zip`, stockée sans
  double compression) chiffrée en AES-256. L'enveloppe est écrite par
  `ZipAesWriter` en flux (WinZip AES, AE-2) et non par un unique
  `ZipArchive::close()` : elle se poursuit entre deux étapes de la tâche,
  sans recommencer depuis le début après une interruption.
- Il n'y a donc qu'une dérivation de clé par sauvegarde, au lieu d'une par
  fichier : le coût redevient linéaire et négligeable, y compris pour des
  dizaines de milliers de fichiers.
- Le résultat est un ZIP AES standard : il se déchiffre avec 7-Zip (ou tout
  outil WinZip AES) en saisissant le mot de passe, puis en extrayant et
  ouvrant `archive.zip`. Les noms de fichiers internes ne sont pas visibles
  avant déchiffrement.
- Si OpenSSL AES-256-ECB, zlib ou `ZipArchive` est indisponible : échec
  explicite, aucune sauvegarde non chiffrée si `encryption.enabled=true`.
- La clé est celle du groupe : `backups.groups.<id>.encryption_key` pointe
  vers une entrée de `backups.encryption.keys`. Le `key_id` est inscrit dans
  le sidecar pour la restauration.
- La restauration déchiffre l'enveloppe par étapes dans le dossier de travail
  de la session, avec progression, puis utilise l'archive ZIP interne. Le
  lecteur (`ZipAesReader`) vérifie le HMAC et le CRC en fin d'extraction et ne
  dépend pas du support AES de `libzip`.
- Le chiffrement de l'enveloppe s'effectue par blocs bornés par
  `bytes_per_step` (défaut 1 Gio) et l'échéance de l'étape ; la progression
  affiche les octets chiffrés. Une reprise tronque le fichier au dernier
  offset validé puis continue.

### 5.6 Vérification

Avant fermeture, si `backups.verification.strict` est actif :

1. parcours des sources locales (mêmes exclusions, limites et liens ignorés
   que la collecte) ;
2. chaque fichier présent sur le disque doit avoir une entrée dans le ZIP ;
3. selon `recent_files`, les fichiers modifiés après le démarrage sont
   tolérés (`ignore`) ou exigés (`require`) ;
4. selon `on_missing`, un fichier manquant bloque la publication (`fail`) ou
   produit une archive `partial` avec avertissement (`warn`).

Après fermeture :

1. **contrôle rapide systématique** : relecture du manifeste, comptage par
   source des fichiers et octets décompressés, contrôle des totaux, des
   doublons et des entrées hors source ;
2. SHA-256 du fichier final, calculé par étapes avec un contexte de hachage
   sérialisé dans la tâche, puis contrôle de la taille > 0 ;
3. test de lecture du début de l'enveloppe chiffrée si le chiffrement est
   actif ;
4. écriture du sidecar HMAC ;
5. renommage atomique.

Un échec à l'une de ces étapes empêche la publication et l'upload S3.

### 5.7 Téléchargement distant (NAS)

- Les archives locales publiées dans `archive_dir` peuvent être récupérées
  par un client distant via `public/backups.php`, sans session ni CSRF.
- Jeton dédié `security.backup_download_tokens` (hachage SHA-256, portée
  `groups`, `enabled`), transmis par `Authorization: Bearer` ou
  `X-API-Token`. Liste vide = API désactivée.
- Actions `action=list`, `action=download&archive=…` et
  `action=sidecar&archive=…` ; seules les archives de la portée du jeton sont
  visibles. Les archives sans sidecar de groupe connu sont réservées au
  jeton `*`.
- Le client autonome `tools/download_backups/` (PHP 8.3+)
  télécharge les ZIP et leurs sidecars, vérifie taille et SHA-256, écrit
  atomiquement et peut appliquer une rétention locale par groupe avec un âge
  minimum de conservation.
- Le client peut envoyer une notification de succès ou d’échec vers Telegram,
  Discord et Slack, avec des destinations d’erreur optionnelles.
- La rétention locale du client ne supprime jamais rien sur le serveur et ne
  retélécharge pas les archives sorties de sa rétention.

## 6. Base de données

### 6.1 Exigences et privilèges

Le compte de sauvegarde a besoin de :

- `SELECT` sur les tables ;
- `SHOW VIEW` pour les vues ;
- `TRIGGER`, `EVENT` pour les déclencheurs et événements ;
- `SHOW CREATE ROUTINE` (ou `SELECT` sur `mysql.proc`) pour les routines ;
- `LOCK TABLES` si des tables non transactionnelles sont incluses ;
- `CREATE`, `DROP`, `ALTER`, `INSERT`, `CREATE VIEW`, `CREATE ROUTINE`,
  `ALTER ROUTINE`, `REFERENCES` pour la restauration ;
- `SET USER` ou `SUPER` uniquement si la politique de `DEFINER` exige de
  conserver un definer différent.

Le préflight liste les privilèges manquants. Une sauvegarde partielle peut
être produite si l'utilisateur l'accepte explicitement ; elle est marquée
`complete=false` et ne peut pas être restaurée automatiquement sans
confirmation.

### 6.2 Cohérence

- Tables InnoDB : transaction `REPEATABLE READ`, `START TRANSACTION WITH
  CONSISTENT SNAPSHOT`, `SET NAMES utf8mb4`, `SET time_zone='+00:00'`,
  `sql_mode=''`.
- Tables non InnoDB (MyISAM, Aria, etc.) : par défaut (`allow_non_transactional=false`),
  la sauvegarde échoue avec la liste des tables concernées, car l'instantané
  ne serait pas cohérent. Si l'option est activée, la sauvegarde effectue une
  lecture par table avec verrou de lecture (`LOCK TABLES ... READ`) et signale
  la limite.
- Aucun DDL concurrent n'est autorisé pendant la transaction ; un
  `ALTER TABLE` peut faire échouer la lecture et produire une sauvegarde
  partielle.
- Les tables `SYSTEM VERSIONED` sont refusées : leur historique n'est pas
  couvert par un `SELECT` ordinaire.

### 6.3 Format JSONL (canonique)

Format ligne à ligne, une ligne JSON par enregistrement, encodage UTF-8.
Les octets binaires et les identifiants sont encodés en base64.

```jsonl
{"type":"header","format":"wm-db-backup","version":1,"database":"c2l0ZV9wcmluY2lwYWw=","server":"MariaDB","server_version":"11.4","charset":"utf8mb4","collation":"utf8mb4_unicode_ci","complete":true,"missing_privileges":[],"created_at":"2026-12-13T02:00:00Z"}
{"type":"table","name":"dXNlcnM=","columns":["aWQ=","ZW1haWw="],"sql":"Q1JFQVRFIFRBQkxF…","engine":"InnoDB"}
{"type":"row","values":["MQ==","dXNlckBleGFtcGxlLmZy"]}
{"type":"object","kind":"VIEW","name":"…","sql":"…","mode":"…","charset":"utf8mb4","collation":"utf8mb4_unicode_ci","time_zone":"+00:00","definer":"…","view_columns":[…]}
{"type":"constraint","sql":"…"}
{"type":"end"}
```

Règles :

- `header` en premier, `end` en dernier, une seule fois.
- Les tables et leurs lignes précèdent les objets et les contraintes.
- Les colonnes générées ne sont pas listées ; les colonnes invisibles le sont.
- `sql` de table exclut les clés étrangères et contraintes `CHECK`, réinjectées
  après les données.
- Les vues sont stockées avec leurs colonnes (`view_columns`) pour l'export SQL
  manuel.
- Les routines, déclencheurs et événements conservent le `sql_mode`, le jeu de
  caractères, la collation et le fuseau d'origine.
- Les identifiants SQL sont encodés en base64 ; les valeurs `NULL` sont
  `null`.
- La taille d'une ligne est bornée ; un enregistrement invalide fait échouer la
  sauvegarde.

### 6.4 Index de restauration

Le dumper produit, à côté du JSONL, un petit `restore-index.json` :

```json
{
  "format": "wm-db-restore-index",
  "version": 1,
  "jsonl_sha256": "…",
  "total_rows": 123456,
  "tables": [
    {
      "name": "users",
      "columns": ["id", "email"],
      "row_count": 5000,
      "header_offset": 1234,
      "rows_offset": 1567,
      "end_offset": 456789
    }
  ],
  "constraints": [{"offset": 456789}],
  "objects": [{"kind": "VIEW", "name": "…", "offset": 500000}]
}
```

- Il permet à la restauration de trouver instantanément une table et son
  nombre de lignes, sans parcourir tout le JSONL à chaque étape.
- Il est dérivé du JSONL et vérifié par SHA-256 ; il n'est pas une seconde
  source de vérité.
- Il est chiffré dans l'archive et n'est jamais exposé hors d'une session de
  restauration autorisée.

### 6.5 Export SQL (dérivé)

Généré depuis le JSONL, jamais par une seconde lecture de la base : les deux
formats décrivent donc exactement le même instantané.

Caractéristiques :

- en-tête commenté : groupe, base, date, version, avertissements ;
- garde de sécurité : la base cible doit être vide (aucune table, routine ni
  événement) sauf procédure explicite de restauration partielle ;
- `SET NAMES utf8mb4`, `SET SESSION sql_mode=''`, `SET time_zone='+00:00'`;
- `ALTER DATABASE ... CHARACTER SET ... COLLATE ...` ;
- `FOREIGN_KEY_CHECKS=0` pendant l'import ;
- tables provisoires pour les vues dépendantes ;
- `DELIMITER` aléatoire et non présent dans le SQL pour routines et
  déclencheurs ;
- valeurs binaires en `X'…'`, valeurs texte échappées ;
- `DEFINER` selon la politique configurée (voir §6.7) ;
- `SET FOREIGN_KEY_CHECKS=1` et marqueur de fin.

Le SQL est destiné :

- au client `mariadb` ;
- à phpMyAdmin (si la taille le permet) ;
- aux outils de restauration externes.

La restauration intégrée utilise le JSONL, plus sûr et reprenable.
`database.sql` reste présent dans l'archive pour ne pas dépendre du format
applicatif.

### 6.6 Objets

| Objet | Pris en charge | Remarque |
| --- | --- | --- |
| Tables InnoDB | Oui | Instantané cohérent. |
| Tables MyISAM/Aria | Optionnel | Verrou de lecture, avertissement. |
| Vues | Oui | Colonnes mémorisées, dépendances résolues. |
| Procédures/fonctions | Oui | `sql_mode`, `DEFINER`. |
| Déclencheurs | Oui | Recréés après les données. |
| Événements | Oui | `event_scheduler` non modifié. |
| Tables partitionnées | Oui si `SHOW CREATE` standard | À tester dans la matrice. |
| Tables `SYSTEM VERSIONED` | Non | Refus explicite. |
| Séquences | Non | Signalées, non exportées en v1. |
| Vues avec `DEFINER` étranger | Selon politique | Voir §6.7. |

### 6.7 Politique `DEFINER`

| Valeur | Comportement |
| --- | --- |
| `strip` (défaut) | Retire la clause `DEFINER` ; le serveur applique le compte de restauration. |
| `current_user` | Force `DEFINER=CURRENT_USER` si supporté. |
| `preserve` | Conserve le definer d'origine ; échoue au préflight si l'utilisateur n'a pas `SET USER`/`SUPER` et que le definer diffère. |

Le choix est documenté dans le manifeste (`definer_policy`) et appliqué de
façon identique au SQL et à la restauration intégrée.

## 7. Dossiers de site

- Parcours récursif, sans suivre les liens.
- Exclusions par motifs (`fnmatch` sur chemin relatif), avec `**` pour
  récursif.
- Inclusions optionnelles (liste blanche).
- Taille de fichier maximale optionnelle ; un fichier trop gros est ignoré
  avec avertissement.
- Conservation des permissions (masque `0777`) des fichiers et des dossiers,
  de la date de modification des fichiers et des dossiers vides. Les modes de
  dossiers sont portés par les attributs externes ZIP (`directory_modes`).
- Fichiers déjà compressés (`.jpg`, `.png`, `.mp4`, `.zip`, `.gz`, `.webp`) :
  stockage sans recompression pour économiser le CPU ; le manifeste ne dépend
  pas du mode de compression ZIP.
- Les fichiers changeant pendant la lecture sont relus ou signalés.
- Les fichiers illisibles sont listés dans le manifeste (`skipped_unreadable`).
- Un fichier de plus de 4 Go reste possible via ZIP64, y compris dans
  l'enveloppe chiffrée produite par `ZipAesWriter` ; en cas de dépassement des
  limites de ZIP64, la source est `partial` ou `failed` selon la configuration.

## 8. Boîtes IMAP

### 8.1 Principe

Un **miroir local incrémental** est conservé dans
`var/mirrors/mail/<mirror_id>/`. Chaque exécution :

1. se connecte au serveur ;
2. liste les dossiers autorisés ;
3. récupère les nouveaux messages (UID supérieurs au dernier vu, ou
   resynchronisation si `UIDVALIDITY` change) ;
4. enregistre chaque message brut en `.eml` ;
5. met à jour un index JSON par dossier ;
6. ajoute le miroir à l'archive.

Le miroir est **append-only** par défaut : un message supprimé sur le serveur
reste présent dans le miroir, avec une date de suppression dans l'index. Une
sauvegarde doit conserver l'historique, pas refléter uniquement l'état courant.

### 8.2 Index

```json
{
  "schema": 1,
  "account": "contact@example.fr",
  "folders": {
    "INBOX": {
      "uidvalidity": 123456,
      "last_uid": 789,
      "messages": [
        {
          "uid": 788,
          "file": "INBOX/00000788-<sha256>.eml",
          "message_id": "<...>",
          "date": "2026-12-12T10:00:00Z",
          "flags": ["\\Seen"],
          "size": 12345,
          "sha256": "…",
          "deleted_on_server_at": null
        }
      ]
    }
  }
}
```

- Le nom de fichier inclut l'UID et un hachage pour éviter les collisions après
  réinitialisation.
- Les dossiers dont le nom contient des caractères spéciaux sont encodés dans
  un nom de répertoire sûr et mappés dans l'index.
- `keep_deleted=false` permet de purger le miroir des messages supprimés ;
  valeur par défaut `true`.

### 8.3 Limites

- Un message énorme est conservé tel quel ; taille maximale configurable.
- Les pièces jointes ne sont pas extraites du `.eml`.
- Les drapeaux peuvent changer sans nouveau contenu : l'index est mis à jour
  sans réécrire le `.eml`.
- OAuth Gmail n'est pas pris en charge en v1 (mot de passe applicatif ou
  XOAUTH2 à prévoir en phase ultérieure).
- La restauration vers IMAP est hors périmètre v1 : l'archive permet
  l'extraction et le téléchargement des `.eml`.

## 9. Google Drive

### 9.1 Authentification

- Compte de service (recommandé pour un Drive partagé ou un dossier partagé) :
  fichier JSON dans `config/credentials/`.
- OAuth utilisateur : fichier client + jeton, rafraîchi automatiquement et
  réécrit atomiquement.
- Scope `drive.readonly` ; aucun scope d'écriture.

### 9.2 Contenu

- Export des documents Google natifs :
  - Docs → `.docx` ;
  - Sheets → `.xlsx` ;
  - Slides → `.pptx`.
- Miroir local incrémental dans `var/mirrors/drive/<mirror_id>/`.
- Un fichier est retéléchargé si `modifiedTime` a changé.
- Les fichiers supprimés du Drive restent dans le miroir (`keep_deleted=true`)
  avec une entrée de suppression dans l'index.
- Fichiers binaires (images, PDF, ZIP) : option `include_binary_files`
  (désactivée par défaut) ; sinon ils sont ignorés et listés.
- Dossiers Drive : option `preserve_structure` (phase 2) ; par défaut, nom
  plat `<fileId> - <date> - <nom>.<ext>` pour éviter les collisions et les
  chemins trop longs.

### 9.3 Limites

- Quotas API et erreurs 429 : retrait avec backoff, limite par exécution.
- Un Drive personnel d'un compte de service n'a pas de quota ; utiliser un
  dossier partagé.
- La restauration vers Drive est hors périmètre v1.

## 10. Google Search Console

### 10.1 Principe

Récupérer les données Search Analytics sur une fenêtre glissante :

- `dateStart = today - days_before` ;
- `dateEnd = today - data_lag_days` (3 jours par défaut) ;
- dimensions : `date`, `query`, `page`, `country`, `device` ;
- `search_types` : web, image, video, news ;
- pagination par 25 000 lignes ;
- `dataState=final`.

Les données sont écrites dans l'archive, pas dans la base du site :

```text
gsc/<source-id>/<dateStart>_<dateEnd>/<searchType>.csv
gsc/<source-id>/<dateStart>_<dateEnd>/<searchType>.jsonl
gsc/<source-id>/<dateStart>_<dateEnd>/summary.json
```

- CSV lisible dans un tableur ; JSONL pour un retraitement.
- `summary.json` : site, période, nombre de lignes, types, avertissements.
- Aucune insertion dans une table du site en v1 (voir question ouverte).
- L'authentification OAuth utilise un jeton hors docroot, rafraîchi et réécrit
  atomiquement.
- Le nom de la propriété (`sc-domain:…` ou URL) est vérifié via l'API avant
  l'appel.

### 10.2 Limites

- Les données Search Console ne sont pas « restaurables » : elles constituent
  un export analytique.
- Un site sans données sur la période produit des fichiers vides et un
  avertissement, pas un échec.
- Les quotas quotidiens de l'API peuvent tronquer une récupération ; la source
  est alors `partial` avec la période réellement obtenue.

## 11. S3

### 11.1 Configuration

- Disques nommés (`scaleway`, `ovh`, `aws`, `minio`…) avec endpoint, région,
  bucket, préfixe, style de chemin, identifiants, éventuel SSE.
- Compatible Amazon S3 et endpoints compatibles (Scaleway, OVH, MinIO,
  Wasabi…).
- `use_path_style_endpoint` configurable (souvent nécessaire hors AWS).
- SDK AWS v3, avec retries et timeouts.

### 11.2 Upload

1. L'archive locale est vérifiée.
2. Clé : `<base_prefix>/<group-prefix>/<nom-archive>`.
3. En dessous de `multipart_threshold` (64 Mio par défaut) : `PutObject` en
   une étape, avec métadonnées. Au-dessus : envoi **multipart** géré par la
   tâche, partie par partie, avec reprise après interruption. La taille des
   parties est d'environ 16 Mio (augmentée si nécessaire pour rester sous
   10 000 parties) ; une étape traite au plus 128 Mio, borné aussi par
   l'échéance de la tâche.
4. Métadonnées :
   - `sha256`, `format-version`, `key-id`, `group`, `created-at` ;
   - type de contenu `application/zip` ;
   - chiffrement côté serveur si configuré.
5. Vérification par `HeadObject` : taille, métadonnées.
6. Upload du sidecar `.meta.json`.
7. En cas d'échec : l'archive locale reste valide, la tâche est `partial` (ou
   `failed` si S3 est déclaré obligatoire), une notification d'erreur est
   envoyée. L'upload multipart en cours est abandonné. Une relance reprend
   l'archive locale déjà publiée sans refaire la sauvegarde.

La progression de l'upload (`envoi S3`) affiche les octets envoyés sur la
taille de l'archive. Après une interruption brutale, l'identifiant d'upload
et les parties déjà envoyées sont conservés dans la tâche : la reprise ne
renvoie que les parties restantes.

### 11.3 Liste et téléchargement

- `ListObjectsV2` paginé, filtré sur le préfixe du groupe, uniquement les
  `.zip`.
- Les sidecars permettent d'afficher la clé et l'intégrité sans ouvrir
  l'archive.
- Téléchargement vers `var/tmp`, avec vérification de taille et SHA-256.
- La restauration depuis S3 utilise un téléchargement par plages, inscrit dans
  la session (voir [`07-RESTAURATION.md`](07-RESTAURATION.md)).

### 11.4 Rétention

- Local : suppression des archives dont l'horodatage du nom est antérieur à
  `local_days`, uniquement dans `archive_dir` et selon le motif strict.
- S3 : suppression des objets du préfixe du groupe antérieurs à `s3_days`,
  avec leur sidecar.
- Jamais de suppression d'un objet non reconnu comme archive du projet.
- Les suppressions sont listées dans le journal et la notification.
- La rétention s'exécute après une sauvegarde réussie, pas après un échec.
- Elle ne supprime jamais une archive référencée par une session de
  restauration active ou par la sauvegarde de sécurité d'une restauration en
  cours.

## 12. Notifications

### 12.1 Canaux

- Telegram : bot token + chat id, message texte. Un bot token et un chat id
  distincts peuvent être dédiés aux notifications d'échec
  (`error_bot_token`, `error_chat_id`).
- Discord : webhook, embed simple.
- Slack : webhook, message texte.
- Les URL/tokens sont des secrets de configuration ; l'interface ne les
  réaffiche pas.
- Un canal peut être activé globalement et/ou par groupe. Les erreurs peuvent
  utiliser une destination distincte.
- Le bouton de test de l'interface permet de vérifier le canal standard et le
  canal d'erreur séparément.

### 12.2 Contenu

Succès :

```text
Sauvegarde terminée — Site principal
Archive : site-principal_2026-12-13__03-00-00.zip (1,2 Go)
Durée : 4 min 12 s
Base : 42 tables, 123 456 lignes
Fichiers : 1 234 fichiers
S3 : envoyé (scaleway)
Anciennes archives supprimées : 2
```

Échec :

```text
Sauvegarde en échec — Site principal
Tâche : 4f2c… (identifiant court)
Étape : base de données
Erreur : privilège SHOW VIEW manquant
Archive locale : non publiée
```

- Pas de mot de passe, jeton, DSN, chemin absolu ni contenu de fichier.
- Message tronqué selon la limite du canal (Telegram 4 096 caractères,
  Discord 2 000 caractères par champ, Slack 4 000).
- Échappement adapté au canal ; le plus sûr est d'envoyer du texte brut sans
  Markdown.
- Timeout court (5 s), TLS vérifié, aucune exception ne doit faire échouer la
  sauvegarde déjà publiée.
- Un échec de notification est journalisé et affiché dans la tâche, sans
  changer `succeeded` en `failed` ; il peut produire un statut
  `partial` si la configuration l'exige.
- Test depuis l'interface et le CLI, sans lancer de sauvegarde.

## 13. Sauvegardes partielles et erreurs

| Situation | Statut | Archive | Restauration |
| --- | --- | --- | --- |
| Toutes les sources OK | `succeeded` | Publiée | Oui. |
| Une source distante indisponible (Drive, IMAP) | `partial` | Publiée avec avertissement | Oui pour les sources complètes ; confirmation pour la source partielle. |
| Base incomplète (privilèges) | `partial` | Publiée, `complete=false` | Refusée en automatique sans confirmation. |
| Dossier source absent | `failed` ou `partial` selon `required` | Selon configuration | Non pour la source absente. |
| Disque plein | `failed` | Aucune | — |
| Chiffrement indisponible | `failed` | Aucune | — |
| Upload S3 échoue | `partial` ou `failed` | Locale publiée | Oui en local. |
| Notification échoue | `succeeded` + avertissement | Publiée | Oui. |

Chaque source peut être marquée `required: true` (défaut) ou `optional: true`.
Une source optionnelle absente produit `partial` sans invalider l'archive.

## 14. Sécurité du moteur

- Aucun chemin de source ne vient d'une requête : uniquement la configuration.
- Les archives sont créées hors racine web, dans `var/` en `0700`.
- Les fichiers temporaires sont en `0600`, supprimés en cas d'échec.
- Les noms d'entrées sont assainis ; aucun `..`, aucun chemin absolu.
- Les liens symboliques ne sont jamais suivis.
- Les secrets ne sont jamais inclus dans le manifeste, les métadonnées S3, les
  notifications ou les journaux.
- Les archives elles-mêmes peuvent contenir des secrets de site (`.env`,
  fichiers de configuration) : c'est le rôle d'une sauvegarde, mais la clé
  d'archive et l'accès S3 doivent être protégés en conséquence.
- Une racine de sauvegarde ne peut pas contenir le projet ni `config/`/`var/`.
- L'upload S3 utilise HTTPS et vérifie le certificat.
- Les webhooks sont traités comme des sorties réseau vers des hôtes configurés,
  jamais vers une URL fournie par l'utilisateur.
- Les tâches sont exécutées avec l'utilisateur de l'application, jamais root.

## 15. Critères d'acceptation

- [ ] Une archive contient le manifeste, les fichiers, le JSONL et le SQL.
- [ ] Le JSONL et le SQL décrivent le même instantané (même nombre de tables,
  lignes et hachages de table).
- [ ] L'archive est chiffrée AES-256, lisible avec la clé déclarée, refusée
  avec une mauvaise clé.
- [ ] Le sidecar vérifie l'intégrité et permet de lister l'archive.
- [ ] Une archive corrompue est refusée avant upload/restauration.
- [ ] Les exécutions CLI, URL et interface produisent le même résultat.
- [ ] Une tâche interrompue ne laisse pas d'archive partielle visible.
- [ ] Les notifications partent en succès et en échec, sans secret.
- [ ] L'upload S3 est vérifié par `HeadObject` ; la rétention ne supprime que
  les archives du projet.
- [ ] Les sources IMAP, Drive et GSC sont incrémentales et documentées.
- [ ] Les tests de chemin, de lien symbolique et de manifeste passent.
