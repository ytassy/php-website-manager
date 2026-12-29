# 07 — Restauration

## 1. Objectifs

- Restaurer **une base de données** et/ou **des fichiers** depuis une archive
  produite par l'application.
- Éviter les timeouts HTTP en découpant le travail en étapes bornées.
- Rendre une restauration interrompue reprenable, sans dupliquer de lignes ni
  laisser un état silencieusement faux.
- Ne stocker côté serveur qu'un **petit état de progression** : pas de copie de
  l'archive, pas de file de requêtes SQL, pas de gros JSON.
- Exiger une sauvegarde de sécurité avant toute action destructive.
- Tracer et auditer chaque étape.

### 1.1 Organisation du code

- `RestoreService` : façade et orchestration des phases (`start`, `step`,
  `cancel`, `list`, `get`).
- `RestoreArchive` : vérification, inspection et ouverture des archives ZIP.
- `RestoreTargets` : résolution des cibles configurées et garde-fous de
  chemins.
- `RestoreScope` : normalisation et validation de la portée demandée.
- `RestoreFiles` : restauration progressive des dossiers, miroir et droits.
- `RestoreDatabase` : préparation, tables, lignes et objets SQL.
- `RestoreProgress` : construction des tâches et pourcentage global.
- `RestoreSessionStore` : persistance JSON, chemins de verrou et dossiers de
  travail.

## 2. Périmètre

### 2.1 Choix du format pour la restauration pilotée

Le JSONL est le format de restauration de l'interface : il est conçu pour être
lu enregistrement par enregistrement, avec un index et un comptage de lignes
qui rendent la reprise fiable. L'export SQL reste présent dans l'archive pour
les outils externes (client MariaDB, phpMyAdmin) et pour une intervention
manuelle.

Découper un export SQL générique en instructions serait possible, mais moins
sûr : il faut analyser les `DELIMITER`, les chaînes, les commentaires et les
procédures, et la reprise après une instruction interrompue est plus difficile
à rendre idempotente. La restauration intégrée n'utilise donc pas le SQL
comme source de rejeu. La question est ouverte pour confirmer ce choix.


| Source | Restauration v1 | Remarque |
| --- | --- | --- |
| Base de données | Oui, progressive | JSONL ; SQL pour usage externe. |
| Fichiers de site | Oui, progressive | Écrasement ou dossier alternatif. |
| IMAP | Non | Extraction/téléchargement des `.eml` seulement. |
| Google Drive | Non | Extraction/téléchargement des exports seulement. |
| Google Search Console | Non | Export analytique. |
| Archive entière | Téléchargement / extraction contrôlée | Pas de « tout restaurer » en un clic. |

## 3. Sécurité et conditions préalables

### 3.1 Cible

- La cible est toujours une base ou une racine **déclarée dans la
  configuration**. Aucun hôte, identifiant ou chemin absolu ne vient de la
  requête.
- Le nom de la base de l'archive doit correspondre à la base cible. Un
  remappage n'est possible que si `restore.allow_database_rename=true` et après
  confirmation explicite ; les routines et vues peuvent contenir des
  références au nom d'origine.
- L'archive doit être une archive du groupe déclaré, avec un `group.id`
  correspondant.

### 3.2 Sauvegarde de sécurité

Avant toute phase destructive :

- si `restore.require_safety_backup=true` (défaut), une archive réussie du
  groupe datant de moins de 24 heures doit exister ; avec `false`, cette
  exigence est désactivée ;
- sinon, l'API renvoie `SAFETY_BACKUP_REQUIRED` avec l'action de créer une
  sauvegarde ;
- l'interface propose « Sauvegarder maintenant », suit la tâche, puis relance
  la restauration ;
- aucune restauration destructive ne démarre sans cette archive.

La sauvegarde de sécurité n'est pas supprimée par la rétention pendant qu'une
session de restauration active la référence.

### 3.3 Vérification de l'archive

Avant d'écrire :

1. Le `.meta.json` existe, est cohérent, et son HMAC (si présent) est valide.
2. La taille et le SHA-256 de l'archive correspondent.
3. L'enveloppe AES est vérifiée avec la clé `key_id` ; le manifeste du ZIP
   interne est lu par accès aléatoire, sans déchiffrer toute l'archive.
4. Le manifeste est valide (`wm-backup`, version supportée, groupe).
5. Les entrées de base et de fichiers sont listées et cohérentes.
6. Le JSONL et son index de restauration sont extraits et vérifiés
   (SHA-256, format, en-tête, fin de fichier).
7. Le compte cible possède les privilèges nécessaires.

Tout échec arrête la restauration avant la première écriture.

Pour une archive chiffrée, le déchiffrement complet du ZIP interne n'est pas
fait pendant la vérification : il constitue la phase `decrypt` de la session,
découpée en appels `restore.step` bornés et visible dans la progression.

### 3.4 Archive partielle

- Une archive `complete=false` ne peut pas être restaurée automatiquement.
- L'interface affiche les sources/objets manquants et exige une confirmation
  supplémentaire.
- La restauration d'une archive partielle est réservée à un administrateur
  averti ; elle ne doit jamais être présentée comme un retour à l'état complet.

## 4. Session de restauration

### 4.1 Principe

Une session est un fichier JSON privé, petit, qui référence l'archive et note
l'avancement. Il ne contient **aucune ligne de données**, aucun SQL complet,
aucun secret.

```json
{
  "schema": 1,
  "id": "uuid",
  "user_id": "admin",
  "created_at": "2026-12-13T10:00:00Z",
  "updated_at": "2026-12-13T10:05:00Z",
  "expires_at": "2026-12-14T10:00:00Z",
  "group": "site-principal",
  "archive": {
    "id": "site-principal_2026-12-13__03-00-00.zip",
    "source": "local",
    "sha256": "…",
    "key_id": "site-principal-2026",
    "manifest": "…"
  },
  "scope": {
    "database": {"sources": [{"source_id": "base"}]},
    "files": {"sources": [{"source_id": "fichiers", "mode": "overwrite"}]}
  },
  "tasks": [
    {"id": "files:fichiers", "kind": "files", "source_id": "fichiers", "label": "Fichiers", "status": "done", "progress": 1},
    {"id": "database-cleanup:base", "kind": "database-cleanup", "source_id": "base", "label": "Vidage — Base", "status": "done", "progress": 1},
    {"id": "database:base", "kind": "database", "source_id": "base", "label": "Base", "status": "running", "progress": 0.14, "detail": "Table users"}
  ],
  "target": {"database": "site_principal", "root": "site-principal"},
  "phase": "data",
  "progress": {
    "tables_done": 12,
    "tables_total": 42,
    "rows_done": 34567,
    "rows_total": 123456,
    "files_done": 0,
    "files_total": 1234,
    "tasks_total": 2,
    "tasks_done": 1,
    "percent": 57,
    "current": "users"
  },
  "tables": {
    "users": {"state": "copying", "rows_done": 120, "rows_total": 5000, "staging": "wm_ab12cd34_users"},
    "pages": {"state": "done", "rows_done": 1000, "rows_total": 1000}
  },
  "objects": {"constraints_done": 0, "objects_done": 0},
  "error": null
}
```

- `progress.percent` est la moyenne des tâches : une tâche par source
  sélectionnée (dossiers puis bases), de poids égal. Une base restaurée en
  mode miroir ajoute une tâche `Vidage — <source>` avant sa tâche de
  restauration ; elle avance au rythme des tables et vues supprimées. Avec un
  dossier et une base, la phase fichiers occupe donc 0–50 % et la base
  50–100 %. Pour une archive chiffrée, une tâche `decrypt` est ajoutée en
  tête : avec un dossier et une base, le déchiffrement occupe 0–33 %, les
  fichiers 33–67 % et la base 67–100 %.
- La tâche `decrypt` suit les octets déchiffrés (`offset / size`), affiche par
  exemple « 72,0 Mo / 200,0 Mo » et s'arrête entre deux appels selon
  `restore.step_seconds`. La session passe par `phase=decrypt` avant `files`
  ou `database` ; une session d'une archive non chiffrée n'a pas cette tâche.
- Le manifeste nécessaire à `inspect` et `start` est lu directement dans le
  ZIP interne par `ZipAesReader`, sans déchiffrer l'enveloppe complète. Le
  déchiffrement complet, avec vérification HMAC et CRC, est ensuite fait par
  morceaux dans `var/restores/<uuid>/archive.zip`.
- Une tâche base progresse sur les lignes restaurées (`rows_done /
  rows_total`), avec repli sur les tables si aucun volume de lignes n'est
  disponible. La préparation (extraction et vérification du JSONL) et les
  objets SQL sont des sous-étapes visibles, pas des temps morts après une
  barre déjà pleine.
- Les tâches sont recalculées à chaque lecture de la session : une session
  créée avant leur introduction reste lisible et reprenable.
- Une source `dir` ou `database` sélectionnée deux fois est refusée.

- Taille cible : quelques kilo-octets pour quelques centaines de tables.
- Écriture atomique sous verrou.
- `expires_at` : 24 heures par défaut ; une session expirée est nettoyée.
- Une seule session active par groupe et par cible, quel que soit
  l'utilisateur, pour éviter deux restaurations concurrentes.
- L'interface peut fermer l'onglet : la session continue d'exister et peut être
  reprise depuis « Restaurations ».

### 4.2 Fichiers

```text
var/restores/<uuid>.json       état
var/restores/<uuid>.lock       verrou
var/restores/<uuid>/           fichiers extraits, index, temporaires
var/restores/<uuid>/archive.zip  ZIP interne déchiffré (archive chiffrée)
```

Le dossier de travail contient uniquement :

- `database.jsonl` extrait (éventuellement plusieurs sources) ;
- `restore-index.json` ;
- les éventuels fichiers extraits en mode « dossier alternatif » ;
- le journal de la session.

Il est supprimé à la fin, à l'annulation ou à l'expiration.

### 4.3 Index de restauration

Pour restaurer sans parcourir tout le JSONL à chaque étape, le dumper produit
`restore-index.json` :

```json
{
  "format": "wm-db-restore-index",
  "version": 1,
  "jsonl_sha256": "…",
  "database": "site_principal",
  "total_rows": 123456,
  "tables": [
    {
      "name": "users",
      "columns": ["id", "email"],
      "row_count": 5000,
      "header_offset": 1234,
      "rows_offset": 1567,
      "end_offset": 456789,
      "staging": null
    }
  ],
  "constraints": [{"offset": 456789}],
  "objects": [{"kind": "VIEW", "name": "…", "offset": 500000}]
}
```

- Les offsets sont des octets dans `database.jsonl`.
- L'index est vérifié (SHA-256) et cohérent avec le JSONL.
- Si l'index est absent (ancienne archive), une étape d'analyse balaie le JSONL
  pour le reconstruire ; l'interface l'indique.
- L'index est stocké dans l'archive, chiffré comme le reste.

## 5. Restauration d'une base — algorithme

### 5.1 Vue d'ensemble

```text
prepare → init → schema → data (table par table) → constraints → objects → finalize
```

Chaque phase est découpée en appels `restore.step` de durée bornée.

### 5.2 Préparation

- Vérifications du §3.
- Extraction du JSONL, de l'index et des définitions nécessaires dans
  `var/restores/<id>/`.
- Ouverture de la connexion cible ; vérification de `SELECT DATABASE()`,
  version, privilèges, `FOREIGN_KEY_CHECKS`.
- Création de la session en `phase=prepared`, puis `phase=decrypt` pour une
  archive chiffrée avant `files`/`database`.
- Rien n'est encore modifié dans la base.

### 5.3 Initialisation destructive et mode miroir

Chaque source de base est restaurée en mode `mirror` (défaut) ou `overwrite`.

- `mirror` : l'utilisateur a confirmé le nom du groupe, la cible et le vidage
  (`confirm_database_mirror=true`, sinon `DATABASE_MIRROR_CONFIRMATION_REQUIRED`).
  Toutes les vues puis toutes les tables de la base cible sont supprimées,
  y compris celles absentes de l'archive. Les tables de l'archive sont ensuite
  recréées normalement. Le vidage est découpé en étapes bornées et reste
  reprenable ; il n'utilise que `DROP ... IF EXISTS`.
  Le mode est refusé si l'archive ou la source base est incomplète.
- `overwrite` : seules les tables présentes dans l'archive sont supprimées et
  recréées ; les tables absentes de l'archive sont conservées.
- Les déclencheurs attachés aux tables supprimées disparaissent avec elles.
  Les routines et événements ne font pas partie du format JSONL actuel et ne
  sont donc pas supprimés par le mode miroir.
- Les contraintes de clé étrangère sont désactivées pendant toute la
  restauration (`FOREIGN_KEY_CHECKS=0`) puis réactivées à la fin.
- Une erreur ici laisse la base partiellement vidée : la sauvegarde de sécurité
  est le seul retour arrière. L'interface l'indique avant confirmation.

### 5.4 Création des tables

Pour chaque table sélectionnée :

1. Le SQL `CREATE TABLE` provient du JSONL, sans clés étrangères ni `CHECK`
   (elles seront réinjectées plus tard). Le nom de la table est validé
   (identifiant, pas de collision).
2. Création de la table **cible** vide, avec son nom définitif.
3. Création d'une table de **travail** (staging) avec la même définition, sous
   un nom court et unique :

   ```text
   wm_<8 hex>_<nom tronqué>   (≤ 64 caractères)
   ```

   La correspondance est stockée dans la session.
4. Les index, clés primaires et contraintes `UNIQUE` sont conservés sur la
   table de travail : les données sont validées au chargement.
5. Les déclencheurs ne sont pas créés à ce stade.

Une table par étape ; l'échec d'une table arrête la restauration.

### 5.5 Chargement des lignes

Pour chaque table, la table de travail est remplie par lots :

1. `COUNT(*)` sur la table de travail donne le nombre de lignes déjà chargées.
   C'est la source de vérité pour la reprise, plus fiable qu'un curseur écrit
   après coup.
2. Si `count == row_count` de l'index : la table est complète, passer à la
   finalisation.
3. Sinon, se placer à `rows_offset` dans le JSONL, ignorer `count` lignes, puis
   lire jusqu'à `batch_size` lignes.
4. Insérer ces lignes dans la table de travail, colonne par colonne, dans une
   transaction :

   ```sql
   START TRANSACTION;
   INSERT INTO wm_… (col1, col2, …) VALUES (?, ?, …), (?, ?, …), …;
   COMMIT;
   ```

5. Sur erreur : rollback, aucune ligne partielle pour InnoDB ; l'erreur est
   journalisée et la session passe en `failed` (ou reste `data` avec un
   message, selon la nature).
6. Mettre à jour les compteurs de session (facultatif) et rendre la main.

Pourquoi le comptage :

- si l'écriture du curseur échoue après un `COMMIT`, le nombre réel de lignes
  reste exact ;
- sur reprise, on ne réinsère pas les lignes déjà présentes ;
- sur MyISAM, une instruction interrompue peut laisser un préfixe de lignes :
  le comptage reflète ce préfixe et la reprise continue après lui ;
- aucune colonne technique n'est ajoutée au schéma de l'utilisateur.

Taille de lot adaptative : commencer à 200 lignes, viser une durée d'étape de
5 à 8 secondes, réduire en cas de lignes très larges, augmenter si le temps le
permet. La taille maximale de placeholders est bornée.

### 5.6 Finalisation d'une table

Lorsque `count == row_count` :

1. Vérifier que la table cible est vide (elle a été créée vide et n'a pas été
   touchée).
2. Copier en une instruction serveur, dans une transaction :

   ```sql
   START TRANSACTION;
   INSERT INTO `table` (`col1`, `col2`, …)
   SELECT `col1`, `col2`, … FROM `wm_…`;
   COMMIT;
   ```

3. Si la table cible contient déjà `row_count` lignes : considérer la table
   comme déjà copiée (reprise après commit non enregistré) et continuer.
4. Si elle contient un nombre intermédiaire : arrêter et demander une reprise
   explicite de la table (suppression/recréation), plutôt que de deviner.
5. Supprimer la table de travail.
6. Marquer la table `done`.

La copie serveur est rapide et ne fait pas transiter les données par PHP. Pour
les tables MyISAM, l'opération n'est pas transactionnelle ; un échec impose de
recréer la table cible et de recharger depuis la table de travail, qui est
conservée jusqu'à la copie réussie.

### 5.7 Contraintes

- Après toutes les tables : réinjection des `ALTER TABLE … ADD CONSTRAINT`
  (clés étrangères, `CHECK`).
- `FOREIGN_KEY_CHECKS=0` pendant la création, puis `1` et vérification.
- Les contraintes sont appliquées une par une ou par petits lots.
- Une contrainte échoue si les données ne la respectent pas : la session passe
  en `failed`, les données restent en place, la sauvegarde de sécurité est
  disponible, et le message indique la contrainte et la table.
- Une restauration partielle (tables sélectionnées) ignore les contraintes qui
  référencent des tables non restaurées, avec avertissement.

### 5.8 Objets

- Vues : création après les tables ; les dépendances entre vues sont résolues
  par tentatives successives. Si un cycle ou une vue invalide persiste, échec
  explicite.
- Routines, déclencheurs et événements : création avec leur `sql_mode`, jeu de
  caractères, collation et fuseau d'origine.
- Politique `DEFINER` appliquée (strip / current_user / preserve).
- Les déclencheurs ne sont créés qu'après le chargement et les contraintes,
  pour ne pas interférer avec les insertions.

### 5.9 Finalisation

- Vérification facultative des comptes de lignes par table (index vs cible).
- `FOREIGN_KEY_CHECKS=1`.
- Nettoyage des tables de travail restantes (aucune en cas de succès).
- Session `done`, journal final, audit.
- L'interface affiche un résumé : tables, lignes, durée, avertissements, archive
  de sécurité.

### 5.10 Reprise et annulation

| Situation | Effet |
| --- | --- |
| Fermeture du navigateur | Session conservée ; reprise possible. |
| Timeout HTTP | La dernière étape non terminée est rejouée ; le comptage évite les doublons. |
| Crash du serveur | Session et tables de travail persistent ; reprise. |
| `restore.cancel` | Session annulée, tables de travail supprimées, base possiblement partielle. |
| Session expirée | Nettoyage des tables de travail ; la base peut être partielle. |
| Échec d'une contrainte | Session `failed` ; données chargées conservées pour diagnostic ; pas de reprise automatique. |

L'annulation n'essaie jamais de « défaire » une restauration partielle ; elle
le dit clairement et renvoie vers la sauvegarde de sécurité.

## 6. Restauration de fichiers

### 6.1 Modes

| Mode | Comportement | Sécurité |
| --- | --- | --- |
| `mirror` (défaut UI et API) | Rend la cible identique à l'archive : écrase, crée, puis supprime les entrées absentes. | Confirmations `confirm_target` et `confirm_mirror` + sauvegarde de sécurité si le groupe la requiert. |
| `overwrite` | Écrase les fichiers présents, crée les manquants, ne supprime rien d'autre. | Sauvegarde de sécurité + confirmation explicite (`confirm_target`). |
| `alternate` | Extrait dans un dossier de restauration hors du site, pour inspection. | Aucune écriture dans le site. |

Le mode miroir est privilégié par défaut : les fichiers laissés en place peuvent
devenir des points d'entrée pour des failles de sécurité selon l'application restaurée.

### 6.2 Correspondance des dossiers

- Un groupe peut contenir plusieurs sources `dir` et plusieurs sources
  `database`. Chaque source est sélectionnable indépendamment lors du
  lancement ; la cible reste toujours le chemin ou la base déclarés pour la
  source de même `id`. Deux sources d'un groupe ne peuvent pas cibler des
  dossiers qui se recouvrent ni la même base.
- La source `dir` de l'archive porte un `id`, un `archive_path` et le chemin
  absolu `path` du dossier effectivement sauvegardé.
- La cible de restauration est le `path` de la source `dir` qui porte le même
  `id` dans la configuration du groupe. Les racines de l'explorateur de
  fichiers ne sont plus utilisées.
- L'interface affiche ce dossier et exige une confirmation explicite
  (`confirm_target=true`) pour `overwrite` et `mirror`.
- Si la source n'existe plus dans la configuration, si son type a changé, ou si
  le `path` de l'archive diffère du chemin configuré, `restore.start` **refuse**
  la restauration : aucune écriture n'a lieu. Il faut réaligner la
  configuration, puis relancer.
- Une archive dont la source `dir` n'a pas de `path` (archive antérieure à ce
  mécanisme) est refusée : aucune compatibilité n'est prévue, il faut la
  recréer.
- Pour inspecter une archive sans toucher au site, utiliser `alternate`.
- Une cible qui contient l'application, ses données ou le dossier des archives
  est refusée.

### 6.3 Algorithme

1. `prepare` : vérifier l'archive, lister les entrées, calculer le total, créer
   la session, vérifier la sauvegarde de sécurité.
2. `init` : créer le dossier de travail, ouvrir le ZIP avec la clé.
3. `extract` : pour chaque entrée, dans l'ordre de l'index ZIP :
   - valider le nom (relatif, pas de `..`, pas de chemin absolu, pas de nom
     réservé) ;
   - refuser les liens symboliques et les types spéciaux ;
   - vérifier la taille décompressée et le ratio ;
   - créer les dossiers parents avec les permissions sûres ;
   - écrire dans un fichier temporaire du dossier cible, puis `rename` ;
   - appliquer les permissions (masque `0777`, sans setuid/setgid) et la date
     de modification ;
   - compter l'entrée comme faite.
4. `mirror` (uniquement dans ce mode) : après avoir écrit toutes les entrées,
   supprimer les fichiers et dossiers de la cible qui ne figurent pas dans
   l'archive. Le nombre d'éléments supprimés est reporté dans `removed`.
5. `finalize` : vérifier le nombre d'entrées, supprimer le temporaire, session
   `done`.

- Le curseur est l'index de l'entrée dans le ZIP. Les entrées déjà traitées
  sont ignorées en cas de reprise.
- Une étape traite au maximum N entrées / M octets / T secondes.
- Après la dernière entrée d'une source fichiers, les modes des dossiers de
  cette source sont appliqués du plus profond au plus haut, uniquement si le
  manifeste porte `directory_modes` et si `restore.directory_modes` n'est pas
  `false`. Un dossier déjà existant reçoit le mode archivé ; la racine cible
  n'est jamais modifiée.
- Une archive sans `directory_modes` (antérieure à ce mécanisme) laisse les
  dossiers en `0755`.
- Un dossier restauré en lecture seule (`0555`, `0500`) empêche la réécriture
  de son contenu lors d'une restauration ultérieure : rétablir temporairement
  le droit d'écriture du propriétaire.
- Un fichier existant est remplacé atomiquement ; un échec laisse l'ancien
  fichier intact.
- Les bits `setuid`, `setgid` et `sticky` de l'archive ne sont jamais
  restaurés, ni pour les fichiers ni pour les dossiers.
- Les propriétaires ne sont pas restaurés (pas de root) ; documenté.
- Les fichiers de l'archive dont la racine n'est pas mappée sont ignorés avec
  avertissement.

### 6.4 Mode `alternate`

- Extrait sous `var/restores/<id>/files/<source-id>/...`.
- Accessible depuis l'interface (liste, téléchargement), jamais servi
  directement par le serveur web.
- Permet de comparer avant de copier manuellement.
- Aucune sauvegarde de sécurité requise, car aucune racine n'est modifiée.

### 6.5 Mode `mirror`

- `restore.start` exige `confirm_mirror=true`, sinon renvoie
  `MIRROR_CONFIRMATION_REQUIRED` ; l'interface affiche un avertissement et
  demande une case de confirmation.
- Le mode est refusé si le manifeste n'a pas d'`archive_path`, si l'archive ou
  la source est incomplète, ou si la sauvegarde a ignoré des fichiers ou des
  liens (`skipped_unreadable`, `skipped_symlinks`).
- La cible est le chemin source `dir` configuré pour le groupe, comparé au
  chemin sauvegardé dans le manifeste ; tout écart est refusé.
- La cible est écrasée comme en mode `overwrite`, puis tout fichier ou dossier
  absent de l'archive est supprimé. Un conflit de type (fichier devenu dossier,
  ou l'inverse) est remplacé par la version de l'archive.
- Seul le **contenu** de la racine cible est concerné : la racine elle-même
  n'est jamais supprimée. Les chemins exclus de la sauvegarde (`exclude`,
  fichiers ignorés) ne sont donc **pas** présents dans l'archive et sont
  supprimés eux aussi.
- Les liens symboliques de la cible ne sont jamais suivis : un lien absent de
  l'archive est supprimé, pas traversé.
- Le dossier des archives ZIP (`app.archive_dir`) est protégé : il n'est jamais
  supprimé, ni son contenu, ni un de ses dossiers parents, même s'il se trouve
  sous la racine cible. Le mode miroir s'arrête à cette limite et laisse ce
  sous-arbre intact.
- Les suppressions ont lieu après l'écriture des entrées ; les permissions des
  dossiers sont appliquées ensuite (`restore.directory_modes`).
- La cible doit être inscriptible ; elle ne peut pas être un lien symbolique ni
  contenir l'application ou ses données.
- Le parcours de la cible n'est pas borné par `step_seconds` : une très grande
  arborescence peut dépasser le budget d'une requête HTTP.
- Une erreur pendant la suppression laisse la cible partiellement modifiée :
  relancer la restauration est possible, la sauvegarde de sécurité reste la
  référence.

## 7. Restauration depuis S3 — hors périmètre v1

La restauration depuis S3 n’est pas implémentée en v1. Les archives S3 restent
listables et téléchargeables via l’explorateur de sauvegardes ; la restauration
intégrée utilise uniquement les archives locales.


1. L'archive S3 est listée et sélectionnée.
2. La session passe en phase `download`.
3. `restore.step` télécharge par plages successives (par exemple 8 Mo) vers
   `var/restores/<id>/archive.zip`, avec vérification de taille et SHA-256 à la
   fin.
4. Un téléchargement interrompu reprend à l'octet suivant.
5. Le fichier local est ensuite traité comme une archive locale.
6. Le temporaire est supprimé à la fin de la session.

Aucune clé S3 n'est exposée au navigateur. Le téléchargement passe par
l'application.

## 8. Interface de restauration

Assistant en quatre étapes :

1. **Choisir l'archive** : onglets « Locales » / « S3 », recherche, date,
   taille, chiffrement, intégrité.
2. **Inspecter** : groupe, sources, base (tables/lignes), fichiers, période
   GSC, avertissements, archive partielle.
3. **Configurer** :
   - portée : base, fichiers, ou les deux ;
   - cible : groupe/base/racine ;
   - tables (toutes ou sélection) ;
   - mode base : miroir (par défaut, la base cible est vidée avant la
     restauration, avec confirmation explicite) ou écrasement (les tables
     absentes de l'archive sont conservées) ;
   - mode fichiers : miroir (par défaut, avec mention des fichiers résiduels
     comme points d'entrée pour des failles de sécurité), écrasement, dossier alternatif ;
   - confirmation du nom du groupe pour les actions destructives ;
   - état de la sauvegarde de sécurité, avec bouton pour la créer.
4. **Progresser** : barre globale divisée par le nombre de tâches (une par
   source), détail de chaque tâche (en attente, en cours, terminée), table ou
   fichier courant, lignes, phase, journal, boutons « Pause » (entre deux
   étapes), « Reprendre », « Annuler ».

Après la fin : résumé, liens vers le journal et l'audit, avertissements. En cas
d'échec : cause, état de la base, marche à suivre, accès à la sauvegarde de
sécurité.

Les restaurations actives sont listées sur `/restore` avec leur état, même
après rechargement de la page.

## 9. CLI

```bash
# Restauration complète d'une base, sans limite HTTP
php bin/wm restore:db --group=site-principal --source=base \
  --archive=site-principal_2026-12-13__03-00-00.zip --yes

# Restauration de fichiers
php bin/wm restore:files --group=site-principal --source=fichiers \
  --archive=… --mode=overwrite --yes

# Reprise d'une session
php bin/wm restore:resume --id=<uuid>
```

- Le CLI applique les mêmes contrôles, la même sauvegarde de sécurité et le
  même audit.
- Il affiche la progression, sans secret.
- Il refuse de s'exécuter si une session UI est active sur la même cible, sauf
  `--force` explicite et documenté.
- Aucune restauration par URL publique.

## 10. Performances et limites

| Paramètre | Défaut | Effet |
| --- | --- | --- |
| `restore.step_seconds` | 8 | Durée cible d'une étape HTTP. |
| `restore.batch_rows` | 200 | Lignes par transaction, adaptatif. |
| `restore.files_per_step` | 200 | Entrées ZIP par étape. |
| `restore.max_bytes_per_step` | 64 Mo | Limite de téléchargement/extraction. |
| `restore.session_hours` | 24 | Expiration. |
| `restore.safety_backup_hours` | 24 | Fraîcheur exigée. |

Contraintes :

- le DDL MariaDB n'est pas transactionnel : une restauration n'est jamais
  atomique au niveau de la base entière ;
- les tables très larges restent chargées par lots ; la table de travail double
  temporairement l'espace de cette table ;
- l'espace disque nécessaire est vérifié avant `init` ;
- une connexion coupée en cours de `INSERT` peut laisser un état partiel pour
  MyISAM ; le comptage et la reprise sont conçus pour ne pas dupliquer, pas
  pour annuler ;
- les vues/routines avec des dépendances exotiques peuvent échouer ; le
  message identifie l'objet.

## 11. Journalisation et audit

Chaque session produit :

- un journal `var/restores/<id>/journal.jsonl` : phase, table, lignes, durée,
  erreurs ;
- des lignes d'audit : début, changements de phase destructifs, fin, annulation,
  échec ;
- aucune valeur de données, aucun SQL complet, aucun secret.

## 12. Critères d'acceptation

- [ ] Une base de démonstration est sauvegardée puis restaurée à l'identique
  (tables, lignes, contraintes, vues, routines, déclencheurs, événements).
- [ ] Une restauration interrompue entre deux lots reprend sans doublon.
- [ ] Une restauration interrompue pendant la copie d'une table reprend
  correctement (comptage).
- [ ] Une archive avec une mauvaise clé ou un SHA-256 invalide est refusée avant
  toute écriture.
- [ ] Une archive partielle est refusée sans confirmation explicite.
- [ ] Une restauration sans sauvegarde de sécurité est refusée.
- [ ] Les fichiers et dossiers sont restaurés avec leurs permissions (masque
  `0777`) et les fichiers avec leur date, sans suivre ni créer de lien
  symbolique.
- [ ] Le mode `mirror` supprime uniquement les entrées absentes de l'archive,
  sans sortir de la racine cible ni suivre un lien, et refuse de démarrer sans
  `confirm_mirror`.
- [ ] Le mode base `mirror` (défaut) vide toutes les tables et vues de la cible
  avant de restaurer, affiche une tâche « Vidage » dans la progression, reste
  reprenable et refuse de démarrer sans `confirm_database_mirror`.
- [ ] Un chemin `../` dans un ZIP est refusé et audité.
- [ ] Le mode « dossier alternatif » n'écrit jamais dans une racine.
- [ ] La restauration S3 reprend après une coupure de téléchargement.
- [ ] L'annulation laisse un état explicite, jamais un faux « terminé ».
