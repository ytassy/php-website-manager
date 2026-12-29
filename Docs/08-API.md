# 08 — API

## 1. Principes

- Une API JSON principale : `public/api.php`.
- Un point d'entrée séparé, en lecture seule et à jeton, pour le
  téléchargement des sauvegardes : `public/backups.php` (voir §11).
- Même origine uniquement, aucune CORS.
- Session obligatoire pour tout ce qui n'est pas la page de connexion, sauf
  les points d'entrée à jeton (`runjobs.php`, `backups.php`).
- CSRF obligatoire pour toute mutation.
- Aucun secret renvoyé.
- Aucune action lente non bornée : les sauvegardes et les restaurations
  passent par des tâches ou des étapes.
- Réponses compactes et stables, adaptées à Vue.

## 2. URL et transport

```text
POST https://manager.example.fr/api.php
Content-Type: application/json
X-CSRF-Token: <jeton>
Cookie: wm_session=…
```

- Les mutations utilisent `POST` et un corps JSON.
- Les lectures utilisent `POST` (paramètres JSON) pour rester homogènes, sauf
  les téléchargements qui utilisent `GET`.
- Les uploads utilisent `POST multipart/form-data`.
- `GET /api.php?action=session` est autorisé pour rafraîchir le bootstrap.
- Aucun `PATCH`, `PUT` ou `DELETE` en v1 (simplicité de l'hébergement et des
  proxys).
- Les URLs ne contiennent jamais de secret, sauf le jeton du worker
  (`runjobs.php`), qui est un point d'entrée distinct. Le jeton de
  téléchargement des sauvegardes est transmis par en-tête, jamais en URL.

Paramètres spéciaux :

| Emplacement | Rôle |
| --- | --- |
| `X-CSRF-Token` | Jeton CSRF de session. |
| `X-Request-Id` | Fourni par le client (optionnel), renvoyé pour corrélation. |
| `Accept-Language` | Ignoré : l'interface est en français. |

## 3. Enveloppe

Succès :

```json
{
  "ok": true,
  "data": { },
  "request_id": "a1b2c3"
}
```

Erreur :

```json
{
  "ok": false,
  "error": {
    "code": "CONFLICT",
    "message": "Le fichier a été modifié entre-temps.",
    "details": { "current_hash": "…" }
  },
  "request_id": "a1b2c3"
}
```

Règles :

- `message` est en français, destiné à l'utilisateur, sans détail technique.
- `details` ne contient jamais de secret, de chemin absolu ni de contenu de
  fichier.
- Le détail technique est journalisé avec le `request_id`.
- HTTP status cohérent avec le code.

## 4. Codes HTTP et d'erreur

| HTTP | Code | Usage |
| --- | --- | --- |
| 200 | — | Succès. |
| 400 | `VALIDATION` | Paramètre manquant, type invalide, valeur hors limites. |
| 401 | `AUTH_REQUIRED` | Session absente ou expirée. |
| 401 | `AUTH_INVALID` | Identifiants invalides. |
| 403 | `CSRF_INVALID` | Jeton CSRF absent ou invalide. |
| 403 | `FORBIDDEN` | Action interdite (racine lecture seule, cible non autorisée). |
| 403 | `TWO_FACTOR_REQUIRED` | Session intermédiaire, 2FA non validée. |
| 403 | `PASSWORD_CHANGE_REQUIRED` | Mot de passe temporaire à changer avant toute autre action. |
| 404 | `NOT_FOUND` | Fichier, groupe, archive, tâche ou session introuvable. |
| 409 | `CONFLICT` | Conflit de nom, d'édition, de version. |
| 409 | `JOB_BUSY` | Tâche ou restauration déjà en cours. |
| 409 | `SAFETY_BACKUP_REQUIRED` | Sauvegarde de sécurité absente ou trop ancienne. |
| 413 | `TOO_LARGE` | Corps, fichier ou archive au-delà des limites. |
| 422 | `ARCHIVE_INVALID` | Archive corrompue, clé incorrecte, manifeste invalide. |
| 422 | `ARCHIVE_PARTIAL` | Archive incomplète, confirmation requise. |
| 429 | `RATE_LIMITED` | Trop de tentatives. |
| 500 | `INTERNAL` | Erreur interne. |
| 503 | `UNAVAILABLE` | Dépendance indisponible (base, S3, SMTP). |

## 5. Authentification et session

### 5.1 Bootstrap

`index.php` injecte :

```html
<script id="wm-bootstrap" type="application/json">{…}</script>
```

```json
{
  "version": "1.0.0",
  "app": {"name": "PHP Website Manager", "url": "https://…"},
  "user": {"id": "admin", "display_name": "Admin", "two_factor": true},
  "csrf": "…",
  "authenticated": true,
  "capabilities": {
    "zip_aes": true,
    "max_upload_bytes": 104857600,
    "max_edit_bytes": 2097152,
    "dev": false
  },
  "security": {"idle_minutes": 120, "absolute_hours": 12},
  "timezone": "Europe/Paris"
}
```

Aucune donnée métier sensible, aucun secret.

### 5.2 `session.get`

`GET /api.php?action=session` ou `POST` avec `action=session` :

```json
{
  "authenticated": true,
  "user": {"id": "admin", "display_name": "Admin"},
  "csrf": "…",
  "two_factor_required": false
}
```

Utilisé après une reprise de session ou pour vérifier l'expiration.

### 5.3 `auth.login`

```json
{"action": "auth.login", "username": "admin", "password": "…", "csrf": "…"}
```

- Succès sans 2FA : `{"authenticated": true, "user": …, "csrf": "…"}`.
- Succès avec 2FA : `{"two_factor_required": true, "method": "email|telegram_code|telegram_number", "hint": "…", "expires_in": 600}`.
  - `telegram_number` ajoute `number` (le nombre à comparer) et
    `challenge: {id, expires_in}`. Le nombre n'est pas envoyé dans Telegram.
- Échec : `AUTH_INVALID` générique. Aucun compteur exposé.
- `csrf` peut être fourni dans le corps pour le bootstrap initial, en plus de
  l'en-tête.

### 5.4 `auth.verify`

```json
{"action": "auth.verify", "code": "123456"}
```

- Vérifie le code de la session intermédiaire pour les méthodes `email` et
  `telegram_code`.
- Succès : session authentifiée, nouveau CSRF, utilisateur.
- Échec : `AUTH_INVALID`, tentative comptée ; au-delà de 5, session
  intermédiaire invalidée. Une méthode `telegram_number` refuse `auth.verify`.
- Le challenge est invalidé si `auth_version` ou la destination (e-mail/chat)
  a changé depuis la vérification du mot de passe.
- Le code n'est jamais renvoyé ni journalisé.

### 5.5 `auth.status`

```json
{"action": "auth.status"}
```

Relève l'état de la vérification en cours. Action publique, CSRF exigé, liée à
la session intermédiaire.

- En attente : `{"two_factor_required": true, "method": …, "hint": …, "number": "42", "expires_in": 540}`.
- Validée (Telegram) : session authentifiée, nouveau CSRF, `authenticated: true`.
- Refusée : `{"two_factor_required": false, "refused": true, "message": "…"}`.
- Expirée : `{"two_factor_required": false, "expired": true, "message": "…"}`.
- En mode `telegram_number`, cet appel déclenche aussi la relève des mises à
  jour Telegram si aucun webhook n'est enregistré.
- Si le compte a été révoqué (`auth_version`) ou si la destination a changé,
  la réponse passe à `expired: true` et le challenge est supprimé.

### 5.6 `auth.resend`

Renvoie le code ou une nouvelle demande Telegram si le délai est respecté.
Réponse : `{"method": …, "number": "42", "retry_after": 60, …}`.
`number` n'est présent que pour `telegram_number`.

### 5.7 `auth.logout`

Détruit la session, expire le cookie, répond `ok`. Toujours idempotent.

### 5.8 `account.*`

| Action | Paramètres | Effet |
| --- | --- | --- |
| `account.profile` | `display_name`, `email` | Met à jour le profil ; e-mail vérifié par format. |
| `account.password` | `current_password`, `new_password` | Vérifie l'ancien, hache, incrémente `auth_version`, déconnecte les autres sessions. |
| `account.two_factor` | `enabled`, `password` | Active/désactive la méthode courante ; exige le mot de passe actuel. |
| `account.mfa` | `{}` | Renvoie `{two_factor, method, methods[], telegram{configured,linked,username,link_hint,linked_at,bot_username}}`. |
| `account.mfa.update` | `enabled`, `method`, `password` | Enregistre la méthode (`email`, `telegram_code`, `telegram_number`) et l'activation ; exige le mot de passe. |
| `account.telegram.link.start` | `password` | Génère un code d'appairage : `{code,url,expires_at,expires_in}`. Refusé si un chat est déjà associé (dissociation préalable requise). |
| `account.telegram.link.status` | `{}` | Relève la mise à jour Telegram et renvoie `{linked, user, mfa}`. |
| `account.telegram.unlink` | `password` | Dissocie le chat ; une méthode Telegram repasse en `email`. |
| `account.telegram.test` | `password` | Envoie un message de test dans le chat associé. |

Exemple de réponse `account.mfa` :

```json
{
  "two_factor": true,
  "method": "telegram_number",
  "methods": [
    {"id": "email", "available": true},
    {"id": "telegram_code", "available": true},
    {"id": "telegram_number", "available": true}
  ],
  "telegram": {
    "configured": true,
    "linked": true,
    "username": "mon_compte",
    "link_hint": "••••6789",
    "linked_at": "2026-12-17T15:00:00+00:00",
    "bot_username": "mon_bot_mfa"
  }
}
```

## 6. Fichiers

Tous les paramètres `root` désignent un identifiant de racine configuré, jamais
un chemin. `path` est relatif à la racine, avec `/`.

### 6.1 Lecture

| Action | Corps | Réponse |
| --- | --- | --- |
| `files.roots` | `{}` | `roots: [{id,label,read_only}]` |
| `files.tree` | `{root,path,show_hidden}` | `{entries: [{name,path,has_children}]}` |
| `files.list` | `{root,path,page,size,sort,direction,show_hidden,all}` | `{entries, page, page_size, total, has_more, breadcrumbs}` |
| `files.read` | `{root,path,for_edit}` | `{content, hash, size, mtime, binary, extension, name, path, root, language, eol, editable, truncated}`. |
| `files.favorites` | `{}` | `{favorites: […]}` personnels. |

Entrée de listage :

```json
{
  "name": "index.php",
  "path": "public/index.php",
  "type": "file",
  "size": 1234,
  "mtime": "2026-12-13T10:00:00Z",
  "mode": 420,
  "mode_text": "rw-r--r--",
  "extension": "php",
  "editable": true,
  "symlink": false
}
```

`files.list` ne suit pas les liens ; les entrées symlink sont ignorées. `all=true`
renvoie tout le dossier ; sinon `size` vaut 1 000 par défaut.

### 6.2 Mutations

| Action | Corps | Notes |
| --- | --- | --- |
| `files.create` | `{root,path,name,type}` | `type`: `file` ou `dir` ; conflit `409`. |
| `files.write` | `{root,path,content,base_hash,eol}` | `409 CONFLICT` si hash différent ; écriture atomique, taille limitée par `max_edit_bytes`. |
| `files.rename` | `{root,path,new_name}` | Collision `409`. |
| `files.move` | `{root,paths,destination}` | Résultat par élément. |
| `files.copy` | `{root,paths,destination}` | Résultat par élément. |
| `files.delete` | `{root,paths}` | Résultat par élément. |
| `files.chmod` | `{root,path,mode,recursive}` | `mode` octal en chaîne. |
| `files.zip` | `{root,paths,name,destination,password}` | `password` optionnel → **ZIP AES-256** ; sinon ZIP deflate non chiffré. Limites 10 000 entrées / 2 Go. |
| `files.unzip` | `{root,path,destination,mode,password}` | `mode`: `subfolder` ou `here` ; `password` pour une archive AES. Protection zip-slip, refus des liens symboliques et des collisions. |
| `files.upload` | multipart | `root`, `path`, `overwrite`, `file` ; tous types, aucune limite applicative. Une requête par fichier pour la progression. |
| `files.favorite.add` | `{kind,root,path,label}` | `kind`: `dir` ou `file` (les favoris de racine sont prévus). |
| `files.favorite.remove` | `{root,path}` | Idempotent. |

Réponse d'une opération multi-éléments :

```json
{
  "results": [
    {"path": "a.php", "ok": true},
    {"path": "b.php", "ok": false, "error": "Nom déjà utilisé"}
  ],
  "succeeded": 1,
  "failed": 1
}
```

Aucune opération n'est silencieusement partielle : les échecs sont listés.

### 6.3 Téléchargements

```text
GET /api.php?action=files.download&root=site&path=public/index.php
GET /api.php?action=files.download_zip&root=site&paths[]=a&paths[]=b
```

- Session obligatoire.
- `Content-Disposition: attachment`, nom assaini.
- `Cache-Control: no-store`.
- Les erreurs avant le début du flux renvoient du JSON ; après le début du
  flux, une page vide/erreur ne peut plus être signalée proprement (limite
  HTTP documentée).
- Un dossier est zippé dans `var/tmp`, puis supprimé après envoi.
- Taille et durée bornées ; message si dépassement.

### 6.4 Upload

```text
POST /api.php
Content-Type: multipart/form-data
X-CSRF-Token: …
fields: action=files.upload, root=site, path=public
files: fichiers[]
```

- Un fichier à la fois côté serveur ; la réponse liste les résultats.
- `413 TOO_LARGE` si un fichier dépasse la limite.
- Écriture temporaire + rename ; aucun fichier partiel.

## 7. Sauvegardes

| Action | Corps | Réponse |
| --- | --- | --- |
| `backups.groups` | `{}` | Groupes (id, label, sources résumées, s3, notifications, restore). |
| `backups.start` | `{group}` | Tâche, `dispatch` (`cli`, `loopback`, `manual`), `run_url`, `cli`. |
| `backups.jobs` | `{}` | Dernières tâches ; relance au passage les tâches `pending`. |
| `backups.job` | `{id}` | État complet et journal ; `run_url` si `pending`, `interrupted` ou `failed`. |
| `backups.jobs.purge` | `{}` | Purge toutes les tâches terminées (succès, échec, annulation, interruption) ; renvoie `{purged, logs, temps}`. Les tâches `pending` et `running` sont conservées. |

| `backups.archives` | `{}` | Archives locales (nom, taille, date, groupe, chiffrement). |
| `backups.services` | `{}` | Disques S3 et canaux de notification, sans secret. |
| `backups.s3.test` | `{disk}` | Test de connexion S3. |
| `backups.s3.archives` | `{disk,prefix}` | Liste des archives S3. |
| `backups.notifications.test` | `{channel,event?}` | Envoi d’un message de test (`success` ou `failure`). |
| `restore.inspect` | `{archive}` | Manifeste, sources et état de l’archive. |
| `restore.start` | `{group,archive,scope,allow_partial,confirm_target,confirm_mirror,confirm_database_mirror}` | Crée une session ; `CONFIRM_TARGET_REQUIRED`, `SAFETY_BACKUP_REQUIRED`, `MIRROR_CONFIRMATION_REQUIRED` ou `DATABASE_MIRROR_CONFIRMATION_REQUIRED` si nécessaire. `scope.files.sources` et `scope.database.sources` sont des listes (l'ancienne forme `source_id` reste acceptée). Chaque source base accepte `mode: "mirror"` (défaut : vidage de la cible avant restauration) ou `"overwrite"`. La cible est dérivée du dossier ou de la base source configurés, jamais du client. |
| `restore.step` | `{id}` | Exécute une étape et renvoie la session. |
| `restore.get` / `restore.list` | `{id}` / `{}` | État / sessions. |
| `restore.cancel` | `{id}` | Annule la session. |
| `system.logs` | `{type,limit}` | Journal `app` ou `audit`. |
| `system.logs.prune` | `{days}` | Purge les journaux anciens. |




Téléchargement d'archive :

```text
GET /api.php?action=backups.archive.download&archive=<nom>
```

- Streaming avec `Content-Length` lorsque possible.
- Vérification du nom/clé, pas de traversée.
- Aucune clé S3 exposée.

Lancement : la réponse ne bloque pas. `dispatch` indique si un exécuteur a été
sollicité (`cli`, `loopback`) ou si l'interface doit proposer le lien
d'exécution (`manual`, avec `run_url`/`worker_url`). Ce lien est signé HMAC,
valable 15 minutes et limité à la tâche ; il est régénéré à chaque lecture
d'une tâche `pending`, `interrupted` ou `failed`. Aucun cron n'est requis.

Construction : une sauvegarde peut être découpée en plusieurs étapes HTTP. La
tâche reste alors `pending` entre deux étapes, avec `phase=build` (ou
`finalize`) et `progress` ; le worker suivant reprend l'archive existante. Une
tâche `running` sans heartbeat ni verrou depuis 5 minutes devient
`interrupted`. `backups.jobs` et `backups.job` relancent automatiquement les
tâches `pending` (au plus deux toutes les 30 s).

## 8. Restauration

| Action | Corps | Réponse |
| --- | --- | --- |
| `restore.inspect` | `{source, archive}` | Résumé, sources, avertissements, sécurité, `can_start`. |
| `restore.start` | `{source, archive, group, scope, options, confirm}` | `{restore_id, phase}` ou `SAFETY_BACKUP_REQUIRED`. |
| `restore.step` | `{id}` | `{phase, progress, done, error}` |
| `restore.status` | `{id}` | État complet, journal récent. |
| `restore.resume` | `{id}` | Reprend après pause/erreur récupérable. |
| `restore.cancel` | `{id}` | Annule, nettoie, indique l'état. |
| `restore.sessions` | `{}` | Sessions actives de l'utilisateur. |
| `restore.safety_backup` | `{group}` | Crée une tâche de sauvegarde de sécurité. |

`confirm` contient le nom exact du groupe pour les actions destructives, et
les options :

```json
{
  "database": {"sources": [{"source_id": "base", "mode": "mirror"}]},
  "files": {"enabled": false, "mode": "overwrite", "root": "site"},
  "allow_partial": false,
  "confirm_mirror": false,
  "confirm_database_mirror": true
}
```

`restore.start` ne modifie rien : il valide et crée la session. La première
étape destructive est `restore.step` en phase `init`.

## 9. Réglages, système, audit

| Action | Corps | Réponse |
| --- | --- | --- |
| `settings.info` | `{}` | Version, PHP, extensions, espace disque, capacités (sans secret). |
| `settings.users` | `{}` | Liste des comptes (sans hash). |
| `settings.user.create` | `{id,email,display_name,two_factor}` | Mot de passe temporaire généré, affiché une fois. |
| `settings.user.update` | `{id,email,display_name,two_factor,active}` | Compte mis à jour. |
| `settings.user.reset` | `{id}` | Mot de passe temporaire affiché une fois. |

Les actions `settings.user.*` sont toutes administrateur ; elles sont
auditées. Un compte ne peut pas se désactiver lui-même s'il est le dernier
actif.

### 9.1 Mises à jour intégrées

| Action | Corps | Réponse |
| --- | --- | --- |
| `updates.check` | `{force?}` | État du contrôle : `current`, `latest`, `available`, `html_url`, `sha256`, `leftovers`, `can_prepare`, `blocked_reasons`, erreur éventuelle. |
| `updates.prepare` | `{force?}` | `{id, url, version, sha256, html_url, size}` ; copie `updater/` dans `public/updater_<id>/` et écrit `var/updates/<id>/state.json`. |
| `updates.cleanup` | `{id, force?}` | `{id, deleted}` ; supprime le dossier public et l'état privé. |

Les trois actions sont authentifiées ; `prepare` et `cleanup` sont auditées.
`updates.check` lit `version.json` sur `raw.githubusercontent.com` avec cache ;
l'API GitHub n'est appelée qu'à la préparation (ou en repli si `version.json`
est inaccessible). `updates.cleanup` refuse un état actif récent sans `force`.
L'URL retournée pointe explicitement sur
`public/updater_<id>/index.php` ; cet utilitaire est une page autonome, pas une
action de l'API. Voir [`16-MISES-A-JOUR.md`](16-MISES-A-JOUR.md).

## 10. Worker `runjobs.php`

Point d'entrée distinct, sans session ni CSRF.

```text
GET|POST /runjobs.php?token=<jeton>
GET|POST /runjobs.php?token=<jeton>&group=site-principal
GET|POST /runjobs.php?token=<jeton>&groups=site-a,site-b
GET|POST /runjobs.php?token=<jeton>&pending=1
GET|POST /runjobs.php?token=<jeton>&group=site-principal&pending=1
GET|POST /runjobs.php?job=<uuid>&exp=<ts>&sig=<hmac>
GET|POST /runjobs.php?token=<jeton>&job=<uuid>
```

- Jeton global :
  - sans paramètre de groupe : exécute **immédiatement tous les groupes
    activés** ;
  - `group` ou `groups` : exécute la sélection immédiatement ;
  - `pending=1` : traite les tâches en attente ; avec un jeton limité à un
    groupe, ajouter `group=<id>` pour restreindre la reprise à ce groupe.
  - Chaque jeton porte une portée par action : `run` pour lancer une
    sauvegarde, `pending` pour la reprise, `*` pour tout (défaut). Les actions
    non autorisées répondent `404`, comme un jeton invalide.
  - Aucune heure d'exécution n'est configurée : c'est l'appel qui déclenche.
- L'autorisation du jeton ou de la signature est vérifiée **avant** de lire la
  tâche : une tâche terminée ne renvoie pas ses métadonnées sans preuve. La
  vérification d'un jeton lit l'état sans le modifier (pas de passage
  automatique en `interrupted`).
- Capacité signée (`job`, `exp`, `sig`) : exécute uniquement cette tâche,
  expire en 15 minutes ; c'est le lien d'exécution proposé par l'interface. Le
  jeton de tâche historique reste accepté pour la même portée.
- Une exécution directe prend le verrou global ; si une sauvegarde est déjà en
  cours, réponse `409 JOB_BUSY`.
- Réponse texte ou JSON minimal :

```json
{"ok": true, "groups": ["site-principal"], "status": "succeeded"}
```

- `404` sans jeton valide ; `429` trop fréquent ; `409` verrou occupé.
- Aucune erreur détaillée, aucun log complet.
- CLI : sans argument, tous les groupes ; `--group`, `--groups`, `--pending`
  (avec `--group` pour restreindre la reprise), `--job`, `--list`, `--status`,
  `--verbose`.

## 11. Téléchargement des sauvegardes (`backups.php`)

Point d'entrée distinct, sans session ni CSRF, en lecture seule sur les
archives locales. Voir [`06-SAUVEGARDES.md`](06-SAUVEGARDES.md) §5.7.

```http
GET /backups.php?action=list
Authorization: Bearer <jeton>

GET /backups.php?action=download&archive=<nom>.zip
Authorization: Bearer <jeton>

GET /backups.php?action=sidecar&archive=<nom>.zip
Authorization: Bearer <jeton>
```

- Jeton dédié dans `security.backup_download_tokens` (haché SHA-256, portée
  `groups`, `enabled`). Liste vide = API désactivée (`404`). Jeton absent ou
  invalide = `401`. `X-API-Token` est accepté en plus de
  `Authorization: Bearer`, notamment derrière HTTP Basic.
- `action=list` renvoie :

```json
{
  "ok": true,
  "data": {
    "archives": [
      {
        "name": "site-principal_2026-12-28__02-00-00.zip",
        "size": 123456789,
        "mtime": "2026-12-28T02:01:00+00:00",
        "group": "site-principal",
        "sha256": "…",
        "encrypted": true,
        "has_sidecar": true
      }
    ]
  },
  "request_id": "a1b2c3"
}
```

- La liste et les téléchargements sont filtrés par la portée `groups` du
  jeton. Une archive sans sidecar de groupe connu n'est incluse que pour le
  groupe `*`.
- `action=download` renvoie le ZIP en flux (`Content-Length`,
  `Content-Disposition: attachment`) ; `action=sidecar` renvoie le
  `.meta.json`.
- `GET` uniquement. Codes : `400` action ou nom invalide, `401` jeton
  absent/invalide, `404` fonctionnalité désactivée, archive introuvable ou
  hors portée, `405` méthode, `429` trop de tentatives.
- Aucune CORS, aucun cookie, aucun secret dans l'URL. Les téléchargements
  sont audités avec l'identifiant du jeton.

Le client PHP autonome associé se trouve dans
[`../tools/download_backups/`](../tools/download_backups/README.md).

## 12. Limites et validation

| Élément | Limite par défaut |
| --- | --- |
| Corps JSON | 1 Mo |
| Nom de fichier | 255 octets |
| Chemin relatif | 4 096 octets |
| Contenu éditable | 2 Mo |
| Upload par fichier | 100 Mo |
| Upload par requête | 50 fichiers / 200 Mo |
| Lot de tâches | 1 tâche à la fois |
| Téléchargement ZIP de dossier | 1 Go / 10 000 entrées |
| Session de restauration | 24 h |
| Longueur de message d'erreur | 1 000 caractères |

Les limites sont validées côté serveur et affichées dans les capacités du
bootstrap. Les limites PHP réelles (`upload_max_filesize`, `post_max_size`,
`memory_limit`, `max_execution_time`) sont détectées et signalées si elles sont
inférieures.

## 13. Pagination

- Paramètres : `page` (1-index), `size` (max 500, défaut 200), `sort`,
  `direction`.
- Réponse : `total`, `page`, `size`, `has_more`.
- Un tri inconnu retombe sur `name` ; une direction inconnue sur `asc`.
- Les listes d'archives et de tâches sont paginées côté serveur.
- Les journaux utilisent un `offset` en octets ou un `cursor` opaque.

## 14. Idempotence et concurrence

- `auth.logout`, `files.favorite.remove`, `backups.archive.download` (lecture)
  sont idempotents.
- `files.write` est protégé par `base_hash`.
- `backups.start` crée une tâche même si une autre est en cours ; le worker la
  met en attente.
- `restore.start` refuse deux sessions actives sur la même cible
  (`JOB_BUSY`).
- `restore.step` est sérialisé par un verrou de session ; deux appels
  concurrents renvoient `JOB_BUSY` au second.
- Les opérations multi-fichiers ne sont pas transactionnelles au niveau du
  système de fichiers ; les résultats détaillés sont la référence.

## 15. Exemples

### Connexion avec 2FA

```bash
curl -s -c cookies.txt -b cookies.txt \
  -H 'Content-Type: application/json' \
  -H 'X-CSRF-Token: …' \
  -d '{"action":"auth.login","username":"admin","password":"…"}' \
  https://manager.example.fr/api.php
```

### Lancer une sauvegarde

```bash
curl -s -b cookies.txt \
  -H 'Content-Type: application/json' \
  -H 'X-CSRF-Token: …' \
  -d '{"action":"backups.start","group":"site-principal"}' \
  https://manager.example.fr/api.php
```

### Suivre une tâche

```bash
curl -s -b cookies.txt \
  -H 'Content-Type: application/json' \
  -H 'X-CSRF-Token: …' \
  -d '{"action":"backups.job","id":"<uuid>"}' \
  https://manager.example.fr/api.php
```

### Restauration par étapes

```bash
# 1. inspecter
curl … -d '{"action":"restore.inspect","source":"local","archive":"…zip"}'
# 2. démarrer
curl … -d '{"action":"restore.start", …}'
# 3. boucler jusqu'à done
curl … -d '{"action":"restore.step","id":"<restore_id>"}'
```

## 16. Compatibilité et évolution

- Le champ `schema` du bootstrap et le `format_version` des archives sont
  indépendants de la version de l'API.
- Ajouter une action ne casse pas les clients existants ; modifier une réponse
  existante exige une nouvelle version de champ.
- Les actions sont stables ; une action retirée reste documentée comme
  obsolète pendant au moins une version mineure.
- Aucun utilisateur ne dépend de l'API comme API publique : elle est interne à
  l'interface et aux scripts d'exploitation.
