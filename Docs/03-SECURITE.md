# 03 — Sécurité

## 1. Position du problème

L'application donne, à distance, un accès en écriture à des fichiers de sites et
à des bases de données. Une compromission ne se limite donc pas à l'application :
elle peut modifier un site, lire une base, exfiltrer des archives ou utiliser
les identifiants S3/IMAP/Google stockés. La sécurité est un critère
d'acceptation, pas une couche ajoutée après coup.

Le modèle suppose :

- un hébergement mutualisé ou un VPS, avec HTTPS et Apache ;
- un attaquant réseau non authentifié ;
- un attaquant disposant d'un compte valide mais malveillant (il est alors
  administrateur, par conception) ;
- des archives et des fichiers potentiellement piégés (path traversal, ZIP
  bomb, liens symboliques) ;
- des secrets stockés dans des fichiers hors racine web ;
- aucune base de données pour stocker sessions, tentatives ou état.

## 2. Objectifs de sécurité

| Objectif | Mesure principale |
| --- | --- |
| Empêcher l'accès non authentifié | Sessions serveur, mots de passe Argon2id, 2FA e-mail ou Telegram optionnelle, limitation de débit. |
| Protéger les actions | CSRF sur toute mutation, vérification d'origine, SameSite, en-têtes CSP. |
| Confiner les fichiers | Racines explicites, résolution canonique, refus des liens symboliques et des traversées. |
| Protéger les secrets | Configuration `0600` hors docroot, jamais renvoyée par l'API, jamais journalisée. |
| Protéger les archives | Enveloppe ZIP AES-256 globale (une seule entrée), clé hors archive, vérification d'intégrité avant restauration. |
| Limiter les abus | Verrous, quotas, taille maximale, rate limiting, jetons à portée limitée. |
| Tracer | Audit JSONL, journaux de tâche, identifiants de requête, sans contenu sensible. |

## 3. Authentification

### 3.1 Comptes

- Comptes déclarés dans `config/users.json` (fichier `0600`, hors dépôt).
  `Configuration.php` désigne ce fichier et ne contient pas les mots de passe.
- Chaque compte : `id` (slug stable), `email`, `display_name`, `password_hash`,
  `two_factor` (bool), `active` (bool), `auth_version` (entier), dates de
  création/mise à jour.
- Tous les comptes actifs sont administrateurs. Il n'existe ni rôle, ni
  permission par dossier/base, ni partage.
- Le nombre de comptes est volontairement limité par la configuration
  (`security.max_users`, défaut 20) pour éviter un fichier ingérable.
- Un compte ne peut être supprimé s'il est le dernier compte actif ; il peut
  être désactivé.

### 3.2 Mots de passe

- Hachage `PASSWORD_ARGON2ID` avec paramètres explicites (mémoire 64 MiB,
  itérations 3, parallélisme 1 au minimum), rehachage automatique au login si
  les paramètres changent.
- Longueur minimale 12 caractères, maximale 1024 octets ; refus des mots de
  passe égaux au nom d'utilisateur ou à l'e-mail, et d'une petite liste de mots
  de passe notoires embarquée.
- Aucun mot de passe n'est journalisé, renvoyé par l'API ou stocké en clair.
- Changement de mot de passe : mot de passe actuel exigé, `auth_version`
  incrémenté, toutes les autres sessions du compte invalidées.
- Création/réinitialisation : CLI `bin/wm user:create|user:password`, ou
  interface d'administration pour les autres comptes. La réinitialisation
  génère un mot de passe temporaire à changer au premier login.
- Pas de « mot de passe oublié » par e-mail en v1, sauf décision ultérieure :
  la procédure de récupération passe par le CLI ou le fichier de comptes.

### 3.3 Connexion

1. `POST auth.login` avec identifiant et mot de passe.
2. Limitation de débit par IP **et** par identifiant (fenêtre glissante,
   fichiers verrouillés) : 5 échecs / 15 min par défaut, puis délai progressif.
3. Recherche du compte ; en cas d'inconnu, vérification contre un hachage
   factice pour égaliser le temps de réponse.
4. Mot de passe valide + compte actif :
   - si 2FA désactivée : régénération de l'identifiant de session, marquage
     authentifié, rotation du jeton CSRF ;
   - si 2FA activée : session « en attente de 2FA » uniquement, aucun accès aux
     API métier, code envoyé selon la méthode du compte (e-mail ou Telegram).
5. Toute réponse reste générique (« Identifiants invalides »), sans indiquer
   si le compte existe.

### 3.4 Double authentification par code

- Code généré par `random_int(0, 999999)`, affiché avec six chiffres.
- Stocké **haché** (`password_hash` ou HMAC du code avec un secret serveur)
  dans la session, avec : date d'émission, expiration 10 minutes, nombre de
  tentatives (5 maximum), identifiant du compte en attente.
- Un code est à usage unique : effacé après succès, échec définitif ou
  expiration.
- Renvoi possible après 60 secondes, au maximum 3 fois ; chaque renvoi
  invalide le précédent.
- L'adresse e-mail est celle du compte ; aucun paramètre de requête ne peut la
  choisir.
- Si l'envoi échoue, la connexion échoue avec un message générique ; le détail
  est dans le journal serveur. La 2FA ne peut être activée que si le transport
  e-mail est configuré et testé.
- L'e-mail ne contient ni mot de passe, ni jeton de session, ni information
  sur les autres comptes. Il indique l'adresse IP et l'heure de la tentative.
- Si l'utilisateur n'a plus accès à sa boîte, un administrateur peut désactiver
  la 2FA depuis l'interface ou le CLI, après réauthentification.

### 3.4.1 Double authentification par Telegram

- Méthode optionnelle, choisie par utilisateur. Le bot est dédié et son jeton
  reste dans `config/Configuration.php` (jamais renvoyé par l'API ni journalisé).
- **Code Telegram** : même modèle que l'e-mail (6 chiffres, HMAC, expiration,
  5 essais, 3 renvois, usage unique).
- **Validation par numéro** : l'écran de connexion affiche un nombre à deux
  chiffres ; le bot envoie cinq boutons numériques dont un seul correspond.
  Le nombre correct n'est jamais écrit dans le message Telegram, sinon la
  vérification serait contournable sans regarder le navigateur. Un bouton
  « Ce n'est pas moi » refuse la connexion. Une seule réponse est acceptée :
  un numéro erroné refuse immédiatement la demande. Ce mode est préféré à un
  bouton « Approuver » pour limiter le MFA fatigue et les validations réflexes.
- Le challenge est lié au hachage de la session, au compte, à `auth_version` et
  au chat Telegram associé. Un changement de mot de passe, de méthode,
  d'adresse e-mail ou de chat invalide la demande en attente, y compris pour
  les méthodes par code. Un bouton pressé depuis un autre chat est ignoré et
  audité.
- La validation ne termine jamais la connexion depuis le webhook : le webhook
  met seulement le challenge à `approved`. La session intermédiaire doit
  ensuite relever l'état via `auth.status`, vérifier le propriétaire et
  consommer le challenge pour ouvrir la session. Un challenge ne sert qu'une
  fois.
- Le code d'appairage est à usage unique, expire après 10 minutes, exige le
  mot de passe courant et est lié à `auth_version`. Il est révoqué à chaque
  changement de mot de passe, de méthode, d'activation de la 2FA ou de
  dissociation. Un nouveau lien ne peut être généré que si aucun chat n'est
  déjà associé : il faut d'abord dissocier explicitement le chat existant.
  L'association finale est atomique sous le verrou du compte : la version est
  revérifiée et un chat déjà présent n'est jamais remplacé.
  L'association d'un chat ne révoque pas la session en cours (elle a lieu hors
  navigateur) ; changer de méthode ou activer/désactiver la 2FA incrémente
  `auth_version` et révoque les autres sessions.
- En mode `auto`, le webhook est prioritaire quand il est enregistré ; sinon
  l'application interroge `getUpdates` à la fréquence de la page de connexion
  (au plus une fois par seconde). Le webhook est protégé par
  `X-Telegram-Bot-Api-Secret-Token`, dérivé de `security.app_key`, et comparé
  avec `hash_equals`. Une URL HTTPS publique est obligatoire pour le webhook.
- Si Telegram est désactivé ou si le chat a été dissocié, la connexion retombe
  sur un code e-mail et l'événement `auth.2fa / fallback` est audité, afin
  d'éviter un verrouillage définitif du compte.
- L'administration peut désactiver la 2FA d'un compte depuis l'interface ou le
  CLI (`bin/wm user:2fa --disable`), ce qui suffit à récupérer l'accès.

### 3.5 Sessions

| Paramètre | Valeur |
| --- | --- |
| Stockage | Fichiers PHP dans `var/sessions/`, `0600`, hors docroot. |
| Cookie | `__Host-wm_session` si HTTPS, sinon `wm_session` ; `HttpOnly`, `Secure` en HTTPS, `SameSite=Lax`, `Path=/`. |
| Strict mode | `session.use_strict_mode=1`, `use_only_cookies=1`. |
| Identifiant | Régénéré au login, à la fin de la 2FA et après changement de mot de passe. |
| Inactivité | 120 minutes par défaut (`security.session_idle_minutes`). |
| Durée absolue | 12 heures par défaut (`security.session_absolute_hours`). |
| Révocation | `auth_version` par compte ; changement de mot de passe, désactivation, changement de 2FA. |
| Nettoyage | Garbage collector PHP + purge applicative des sessions expirées. |

Le cookie de session n'est jamais utilisé pour stocker des données. Aucun
identifiant de session dans les URL.

## 4. CSRF, origine et en-têtes

- Jeton CSRF aléatoire de 32 octets, lié à la session, injecté dans le
  bootstrap et renvoyé dans `X-CSRF-Token` pour tout `POST`/`PUT`/`DELETE`.
- Comparaison `hash_equals`. Jeton renouvelé après login, 2FA, changement de
  privilège, et périodiquement (toutes les 2 heures).
- Vérification supplémentaire, lorsqu'ils sont présents, de `Origin` et
  `Sec-Fetch-Site` : une mutation doit venir de la même origine.
- Les requêtes `GET` ne modifient jamais d'état.
- Les téléchargements `GET` exigent la session ; ils ne sont pas protégés par
  CSRF (lecture seule), mais `Cache-Control: no-store` et
  `X-Content-Type-Options: nosniff` s'appliquent.
- Le worker `runjobs.php` et l'API de téléchargement `backups.php`
  n'utilisent pas la session : ils utilisent des jetons dédiés (voir §9).

En-têtes renvoyés par les points d'entrée :

```text
Content-Security-Policy:
  default-src 'none';
  script-src 'self' 'nonce-…';
  style-src 'self' 'unsafe-inline';
  img-src 'self' data: blob:;
  font-src 'self';
  connect-src 'self';
  manifest-src 'self';
  base-uri 'none';
  form-action 'self';
  frame-ancestors 'none';
  object-src 'none'
X-Content-Type-Options: nosniff
Referrer-Policy: no-referrer
Permissions-Policy: camera=(), microphone=(), geolocation=()
X-Frame-Options: DENY
Cache-Control: no-store, private
```

`Strict-Transport-Security` est ajouté uniquement lorsque HTTPS est confirmé.
Aucun `unsafe-eval` en production ; le build Vite ne doit pas en produire.
Les styles inline sont admis pour les attributs `style` de Vue ; les scripts
inline sont interdits sauf nonce du bootstrap.

## 5. Chemins et système de fichiers

C'est le point le plus critique du gestionnaire de fichiers.

### 5.1 Définition d'une racine

Une racine est un dossier déclaré dans la configuration :

```php
['id' => 'site-principal', 'path' => '/home/compte/www/site', 'read_only' => false]
```

Au démarrage :

- `realpath()` de la racine doit réussir, être un dossier, et ne pas être un
  lien symbolique (sauf option explicite `allow_symlink_root`) ;
- le chemin canonique est conservé, jamais le chemin fourni ;
- les racines ne doivent pas se chevaucher (sinon erreur de configuration) ;
- une racine ne peut pas contenir le projet lui-même, `config/`, `var/` ou
  `vendor/` ; cette restriction empêche de sauvegarder ou d'éditer les secrets
  par erreur ;
- les identifiants sont uniques et conformes à `[a-z0-9][a-z0-9_-]{0,39}`.

### 5.2 Résolution d'un chemin relatif

Pour chaque composant du chemin relatif :

1. refuser la chaîne vide (sauf racine), `.`, `..`, les octets nuls et les
   caractères de contrôle ;
2. refuser un composant qui est un lien symbolique (`lstat` + `is_link`) ;
3. construire le chemin, puis résoudre `realpath()` ;
4. vérifier que le résultat est strictement sous la racine canonique, avec un
   séparateur final, et non égal à la racine pour une opération qui exige un
   enfant ;
5. après ouverture, `fstat` et `lstat` doivent désigner le même inode et le
   même périphérique ; sinon refuser (protection contre une course
   substitution/remplacement).

La vérification est refaite au moment de l'opération, pas seulement au moment
du listage. Les noms de fichiers sont traités comme des octets UTF-8 ; un nom
non UTF-8 est refusé ou affiché de façon sûre, jamais injecté dans du HTML.

### 5.3 Opérations

- Aucun `exec`, `shell_exec`, `system` ni commande `rm`, `mv`, `cp`, `zip`.
- Écriture atomique : fichier temporaire dans le **même dossier**, permissions
  `0600`, `fsync`, `rename`.
- Suppression : `unlink`/`rmdir` uniquement, jamais récursive par une commande ;
  vérification de chaque entrée. Un dossier non vide exige une confirmation
  explicite.
- Les racines et leurs ancêtres ne peuvent être renommés ou supprimés.
- `chmod` refuse les liens symboliques ; les bits `setuid`, `setgid` et
  `sticky` sont signalés. Les permissions proposées sont limitées à des
  valeurs usuelles, avec saisie octale libre mais avertissement.
- Les opérations multi-fichiers sont journalisées une par une ; un échec
  partiel est rapporté sans masquer les réussites.

### 5.4 Upload et téléchargement

- Upload multipart, taille maximale par fichier et par requête configurables,
  cohérentes avec `upload_max_filesize`/`post_max_size`.
- Nom de fichier : pas de séparateur, pas de `.`/`..`, pas de caractère de
  contrôle ; nom vide refusé ; nom Windows réservé refusé par prudence.
- Écriture dans un fichier temporaire du dossier cible, puis `rename` ; jamais
  d'écriture directe dans un fichier existant.
- Écrasement : confirmation, ou politique « renommer automatiquement ».
- Extensions autorisées configurables ; par défaut, tout est autorisé dans les
  racines éditables, car un gestionnaire de site doit pouvoir déposer un
  `.php`, un `.htaccess` ou une archive. Ce choix est documenté et compensé par
  l'authentification, les racines explicites et l'audit.
- Téléchargement d'un dossier : ZIP temporaire privé dans `var/tmp`, nom
  aléatoire, suppression après envoi ; taille maximale et délai contrôlés.
- `Content-Disposition: attachment` avec nom assaini ; `Content-Type:
  application/octet-stream` par défaut.

### 5.5 Liens symboliques

Le gestionnaire de fichiers ne suit pas les liens symboliques et ne les crée
pas. Les archives de sauvegarde les ignorent ou les signalent, mais ne les
suivent jamais. Un lien symbolique rencontré dans une archive restaurée est
refusé (pas de création de lien).

## 6. Archives ZIP

### 6.1 Création

- Le ZIP interne est construit avec `ZipArchive` (déflate). Si le chiffrement
  est activé, il est encapsulé dans un second ZIP à une seule entrée
  `archive.zip`, chiffrée en AES-256 au format WinZip AES (AE-2) par
  `ZipAesWriter` : une seule dérivation PBKDF2 pour toute l'archive. L'écriture
  se fait en flux, par étapes reprises, sans recommencer le chiffrement après
  une interruption. La lecture de l'enveloppe utilise `ZipAesReader`, également
  basé sur OpenSSL et indépendant du support AES de `libzip`. La capacité est
  testée au démarrage et mise en cache ; si elle est indisponible et que le
  chiffrement est exigé, la sauvegarde échoue avec un message explicite. Aucun
  repli vers ZipCrypto.
- Mot de passe d'au moins 16 caractères, stocké dans la configuration avec un
  `key_id`. Les anciennes clés restent déclarées pour la restauration.
- Les noms d'entrées sont normalisés (`/`), sans préfixe absolu, sans `..`,
  sans octet nul, sans caractère de contrôle.
- Limites : nombre d'entrées, taille décompressée totale, taille d'une entrée,
  ratio de compression. Refus au-delà.
- Le manifeste est ajouté en dernier ; il décrit les sources et les totaux.
- Un fichier `.meta.json` non chiffré accompagne l'archive : `key_id`,
  `sha256`, taille, version de format, date. Il ne contient aucun contenu
  sensible.
- L'enveloppe est finalisée par étapes, le SHA-256 est calculé par étapes, puis
  l'archive est renommée atomiquement dans `var/backups/`.

### 6.2 Lecture et extraction

1. Vérifier le `.meta.json`, la taille et le sha256 avant toute opération.
2. Si l'archive est chiffrée, déchiffrer l'enveloppe AES par étapes, dans un
   ZIP temporaire privé du dossier de travail de la session, avec le mot de
   passe correspondant au `key_id` ; l'entrée `archive.zip` contient le ZIP
   interne. Le lecteur OpenSSL vérifie le HMAC et le CRC avant d'utiliser ce
   ZIP ; il ne dépend pas du support AES de `libzip`.
3. Ouvrir le ZIP interne et valider chaque entrée avant écriture :
   - chemin relatif, pas de `..`, pas de `/` initial, pas de lecteur Windows ;
   - pas de lien symbolique (bits de mode) ;
   - taille et nombre dans les limites ;
   - type attendu (fichier/dossier).
4. Extraire vers un dossier temporaire privé, puis déplacer vers la cible.
   Jamais d'extraction directement dans une racine sans contrôle.
5. Supprimer le temporaire en cas d'échec.

### 6.3 Limite connue

L'enveloppe chiffrée à une entrée masque le **contenu et les noms** des entrées
internes : seul le nom `archive.zip` est visible dans l'index du ZIP externe.
En revanche, le ZIP interne extrait n'est plus chiffré. Une copie déchiffrée
hors de l'application doit être protégée par l'utilisateur.

## 7. Bases de données

- Identifiants et hôtes viennent exclusivement de la configuration ; aucun
  paramètre de requête ne peut les modifier.
- Connexion PDO avec `utf8mb4`, exceptions activées, émulation désactivée.
- Le dumper vérifie les privilèges nécessaires et marque l'archive comme
  partielle si des objets sont inaccessibles. Une archive partielle ne peut pas
  être restaurée automatiquement sans confirmation explicite.
- Les identifiants SQL sont toujours échappés (backticks doublés, refus du
  caractère nul).
- Les valeurs binaires sont encodées ; aucune concaténation de valeur dans une
  requête.
- La restauration n'accepte que les bases déclarées ; le nom de base de
  l'archive doit correspondre à la cible, sauf option explicite de
  remappage.
- Les commandes `DROP`, `ALTER`, `RENAME` ne sont exécutées qu'après
  confirmation et sauvegarde de sécurité.
- Le mode base `mirror` (défaut) vide les tables et vues de la cible avant la
  restauration ; il exige `confirm_database_mirror` et ne s'applique qu'à la
  base déclarée pour la source. Les tables sont supprimées avec
  `DROP ... IF EXISTS`, après `FOREIGN_KEY_CHECKS=0`, dans une session bornée
  et reprenable.
- Les erreurs SQL ne sont jamais renvoyées telles quelles au navigateur :
  message générique + identifiant de requête ; détail dans le journal.

## 8. API

- Toutes les réponses `Content-Type: application/json; charset=utf-8`,
  `Cache-Control: no-store`.
- Authentification par session pour l'API générale ; aucune clé API globale.
  Le worker et le téléchargement des sauvegardes ont leurs points d'entrée et
  leurs jetons distincts, à portée limitée.
- `POST` uniquement pour les mutations ; `GET` pour les lectures et
  téléchargements.
- Corps JSON limité (1 Mo par défaut) ; uploads multipart séparés.
- Validation stricte : types, longueurs, valeurs énumérées, existence des
  ressources ; aucune utilisation de tableau non filtré.
- `Origin` vérifiée pour les mutations ; CORS désactivé (aucun
  `Access-Control-Allow-Origin`).
- Erreurs normalisées avec code stable, message français, `request_id`.
- Pas de contenu de fichier dans les messages d'erreur.
- Limitation de débit sur login, 2FA, upload, lancement de tâche.
- Les actions coûteuses (sauvegarde, restauration, ZIP de dossier) passent par
  des tâches ou des étapes bornées, jamais par une requête illimitée.

## 9. Worker et jetons d'exécution

### 9.1 Jetons

- Jeton global d'URL : 32 octets aléatoires, stocké **haché** (SHA-256) dans la
  configuration, avec une portée (`groups` ou `*`). Comparaison
  `hash_equals`, longueur et format vérifiés.
- Jeton de téléchargement des sauvegardes : 32 octets aléatoires, stocké
  **haché** (SHA-256) dans `security.backup_download_tokens`, avec un `id`,
  une portée `groups` et `enabled`. Liste vide = API désactivée. Il ne permet
  que de lister et télécharger les archives de sa portée.
- Jeton interne de tâche : 32 octets, généré à la création de la tâche,
  stocké haché dans le fichier de tâche, valable 15 minutes. Il ne permet que
  l'exécution de cette tâche et reste accepté pour compatibilité.
- Capacité de déclenchement signée : HMAC-SHA256 de `job|exp` avec
  `security.app_key`, sans secret stocké dans la tâche. Elle ne permet que
  l'exécution de cette tâche, expire en 15 minutes et est régénérée à chaque
  lecture d'une tâche `pending`, `interrupted` ou `failed`. Le loopback interne
  utilise la même capacité, ce qui évite de conserver un jeton en clair.
- Aucun jeton dans un journal, un message de notification ou une URL de
  navigation ordinaire. Deux exceptions contrôlées : le jeton global, visible
  dans l'URL d'exécution, et la capacité signée renvoyée dans
  `run_url`/`worker_url`. Le jeton de téléchargement n'est jamais accepté dans
  l'URL : il passe par `Authorization: Bearer` ou `X-API-Token`. HTTPS, la
  rotation de `app_key` et des jetons sont recommandés ; les liens ne doivent
  pas être partagés.

### 9.2 Accès web

- `runjobs.php` sans jeton valide répond `404` (pas `401`, pour ne pas révéler
  l'existence de l'exécuteur). L'autorisation est vérifiée avant de lire la
  tâche, y compris lorsqu'elle est déjà terminée.
- La portée du jeton worker couvre le groupe et l'action (`run` ou
  `pending`) : un jeton limité à `pending` ne peut pas lancer de sauvegarde.
- Méthode `GET` ou `POST` uniquement, avec `Cache-Control: no-store`.
- Limitation : une exécution par IP toutes les 10 secondes, une sauvegarde à
  la fois, verrou global.
- `ignore_user_abort(true)`, `set_time_limit(0)` si autorisé, session fermée,
  sortie minimale.
- Aucune erreur PHP affichée ; tout est journalisé.
- Un jeton global peut exécuter les groupes de sa portée ou les tâches en
  attente ; un jeton de tâche ne peut exécuter que sa tâche.

### 9.3 Téléchargement des sauvegardes

- `backups.php` est un point d'entrée en lecture seule, sans session ni CSRF.
- `GET` uniquement ; liste des archives (`action=list`), téléchargement
  (`action=download`) et sidecar (`action=sidecar`).
- La liste de jetons vide renvoie `404` (fonctionnalité désactivée). Sans
  jeton valide, réponse `401` ; les échecs sont limités par IP.
- Le jeton est comparé haché avec `hash_equals` ; les noms d'archives sont
  filtrés par le même motif strict que l'API et les liens symboliques sont
  refusés.
- La portée `groups` est vérifiée avant de lister une archive ou de la servir.
  Une archive sans sidecar de groupe connu n'est visible qu'avec le groupe `*`.
- Téléchargements audités (jeton, archive, taille, IP) ; aucun jeton ni
  chemin absolu dans les journaux.
- Streaming direct sans charger l'archive en mémoire, `Cache-Control:
  no-store`, `Content-Length` et en-têtes de téléchargement.
- Si HTTP Basic protège le dossier, le client envoie Basic dans
  `Authorization` et le jeton dans `X-API-Token`.

### 9.4 CLI

- Vérification `PHP_SAPI === 'cli'`.
- Exécution sous l'utilisateur de l'application, jamais root.
- Les commandes de maintenance qui modifient les comptes ou la configuration
  demandent une confirmation ou un argument explicite.

### 9.5 Utilitaire de mise à jour

- Page PHP autonome dans `public/updater_<16 hex>/` ; l’URL aléatoire réduit
  la découverte mais ne remplace pas HTTP Basic/IP.
- Pas de jeton dédié : la cible est fixée par l’état préparé par le tableau de
  bord authentifié ; aucune version, URL ou chemin n’est accepté en paramètre.
  HTTP Basic/IP est recommandé ; le bloc `FilesMatch` de `public/.htaccess`
  couvre `public/updater_<id>/index.php`.
- `POST` uniquement pour les étapes, contrôle de l’origine et de
  `Sec-Fetch-Site`, verrou `flock`, état dans `var/` (0600), aucun secret dans
  `public/`.
- L’utilitaire ne charge ni `vendor/autoload.php` ni les classes de `app/`.
- SHA-256 vérifié avant décompression ; chemins d’archive validés (pas de
  `..`, d’absolu, de backslash, de NUL ni de symlink).
- `.htaccess`, `.htpasswd` et `.user.ini` ne sont ni supprimés ni réécrits ;
  une nouvelle version de `.htaccess` est déposée dans `.htaccess.new`.
- En cas d’échec, les anciens dossiers `.old-<horodatage>` sont conservés ;
  `var/maintenance` maintient l’application en 503 pendant les étapes
  destructives.

## 10. Secrets

| Secret | Emplacement | Exposition |
| --- | --- | --- |
| Mot de passe des archives | `Configuration.php` (`backups.encryption.keys`) | Jamais API/UI/log. |
| Clé HMAC des sidecars | `Configuration.php` (`backups.integrity_key`) | Jamais API/UI/log ; authentifie l'intégrité des archives. |
| Clé applicative | `Configuration.php` (`security.app_key`) | HMAC des codes 2FA ; jamais API/UI/log. |
| Identifiants S3 | `Configuration.php` | Jamais API ; test de connexion sans affichage. |
| Identifiants base | `Configuration.php` | Jamais API. |
| Mot de passe IMAP | `Configuration.php` ou credentials | Jamais API. |
| Clés Google | `config/credentials/*.json` | Jamais API, jamais dans une archive. |
| SMTP | `Configuration.php` | Jamais API. |
| Jetons URL | Hash dans `Configuration.php` | Jamais API. |
| Jeton de téléchargement des sauvegardes | Hash SHA-256 dans `Configuration.php` (`security.backup_download_tokens`) | Jamais API/UI/log ; jeton en clair côté client. |
| Sessions | `var/sessions/` | Cookie uniquement. |
| Mots de passe utilisateurs | `config/users.json` (hachés) | Jamais API. |

- `Configuration.php`, `users.json` et `config/credentials/` sont en `0600`,
  ignorés par Git, hors docroot.
- Les journaux ne contiennent jamais une valeur de secret ; les messages
  d'erreur sont filtrés (pas de DSN, pas d'URL avec identifiants).
- La configuration d'exemple ne contient que des placeholders.
- Un contrôle `bin/wm config:check` vérifie les permissions des fichiers
  sensibles et refuse une configuration lisible par le groupe/le monde.

## 11. Journalisation et audit

### 11.1 Journal applicatif

- `var/logs/app-AAAA-MM-JJ.log`, texte ou JSON, rotation quotidienne.
- Niveau configurable (`error` par défaut en production, `debug` en dev).
- Champs : date, niveau, identifiant de requête, utilisateur, action, résultat,
  message nettoyé.
- Aucun mot de passe, jeton, contenu de fichier, valeur de base ou clé.

### 11.2 Audit

- `var/logs/audit-AAAA-MM-JJ.jsonl`, une ligne JSON par action sensible :
  connexion réussie/échouée, 2FA, changement de mot de passe, création/
  modification d'utilisateur, écriture/renommage/suppression/chmod/upload,
  téléchargement de fichier ou d'archive, création de ZIP, lancement de
  sauvegarde, restauration (chaque étape ou résumé), test de connexion,
  modification de configuration.
- Champs : date UTC, utilisateur, IP, user-agent tronqué, action, cible
  (racine + chemin relatif, identifiant de groupe, id de tâche), résultat,
  identifiant de requête. Les chemins absolus ne sont pas nécessaires et sont
  évités.
- Rétention 180 jours par défaut, purge quotidienne.
- L'audit n'est pas modifiable depuis l'interface ; consultation en lecture
  seule, avec filtre et pagination.

### 11.3 Journaux de tâche

- `var/jobs/logs/<uuid>.jsonl`, lisible par l'UI, supprimé avec la tâche à
  l'expiration.
- Progression et messages ; pas de secret, pas de contenu de fichier.

## 12. Dépendances et chaîne d'approvisionnement

- `composer.lock` et `package-lock.json` versionnés.
- Aucune dépendance GPL/AGPL. Auditer les licences à chaque mise à jour.
- `composer audit` et `npm audit` en CI ; mise à jour planifiée.
- Les paquets Composer sont installés avec `--no-dev` en production ; le
  dossier `vendor/` est inclus dans les releases, pas généré sur le serveur.
- Les assets front sont construits en CI et inclus dans la release ; pas de
  `npm` sur l'hébergement.
- Vérification des intégrités de release (sha256) dans la documentation.

## 13. Mesures spécifiques à l'hébergement mutualisé

- `.htaccess` :
  - `Options -Indexes` ;
  - refus des fichiers `.git`, `.env`, `.md`, `.json`, `.lock`, sauvegardes et
    temporaires ;
  - réécriture de tout ce qui n'est ni fichier existant ni `api.php`/
    `runjobs.php` vers `index.php` ;
  - en-têtes de sécurité si le module `headers` est disponible ;
  - transmission de `Authorization` si un jeton Bearer est utilisé.
- `public/` ne contient que les points d'entrée, les assets compilés et
  `robots.txt`. Aucun fichier de configuration, aucun `vendor/`.
- **Installation discrète** : déployer l'application dans un sous-dossier non
  devinable du domaine (`/gestion-<suffixe-aléatoire>`) plutôt qu'à la racine.
  Les robots et scanners testent massivement `/`, `/admin`, `/manager` et les
  chemins connus. Ce sous-dossier réduit l'exposition mais **ne remplace pas**
  l'authentification.
- **Mutualisé sans Alias** : copier `.htaccess.sample.txt` en `.htaccess`
  dans `www/manager-xxxxxx/` et mettre `app.base_path = '/manager-xxxxxx'`. Le rewrite sert
  `public/`, refuse les dossiers privés et `/manager-xxxxxx/public/` en 404, sans
  redirection externe. Limite : les fichiers restent sous la racine web ;
  préférer une racine web sur `public/` ou un symlink.
- **Protection des entrées** : ajouter, selon l'hébergement, une
  authentification HTTP Basic ou une liste d'IP sur `index.php` et `api.php`.
  Le navigateur demande alors Basic avant l'écran de connexion ; les clients
  API, scripts et crons doivent envoyer l'en-tête `Authorization`. Le worker
  `runjobs.php` conserve son jeton et peut aussi être restreint par IP.
  `backups.php` possède son propre jeton ; s'il est inclus dans une protection
  Basic, le client envoie aussi `X-API-Token` (voir
  [`../tools/download_backups/README.md`](../tools/download_backups/README.md)).
- Les exemples Apache prêts à adapter (Basic, IP, Alias, HTTPS) sont
  commentés dans `public/.htaccess`. Ne pas décommenter sans tester la
  connexion, l'API, la 2FA et le worker.
- Les journaux Apache du mutualisé peuvent contenir les URL : ne jamais mettre
  de secret dans une URL autre que le jeton worker ou la capacité signée
  d'exécution (15 minutes), et documenter leur rotation.
- Si l'hébergeur le permet, restreindre `api.php` et `index.php` par IP ou par
  authentification HTTP supplémentaire ; l'application ne dépend pas de cette
  protection et reste sûre sans elle.
- Désactiver l'affichage des erreurs PHP ; `display_errors=Off`,
  `log_errors=On`.

## 14. Réponse à incident

1. Révoquer les sessions : changer `auth_version` du compte ou supprimer
   `var/sessions/`.
2. Changer les mots de passe concernés et les clés d'archive/S3/IMAP/Google.
3. Désactiver la 2FA compromise ou réinitialiser le compte via CLI.
4. Consulter l'audit et les journaux de tâche.
5. Vérifier les fichiers modifiés depuis la dernière sauvegarde ; restaurer
   depuis une archive saine.
6. Si une archive a fuité : considérer son contenu comme compromis (la clé
   d'archive est dans la configuration), changer la clé et recréer les archives.
7. Mettre à jour l'application et les dépendances.

## 15. Checklist de sécurité par lot

Chaque lot de développement doit pouvoir répondre « oui » aux points qui le
concernent :

- [ ] Toute mutation exige une session valide et un jeton CSRF.
- [ ] Tout chemin utilisateur est résolu et confiné à une racine.
- [ ] Aucun lien symbolique n'est suivi, créé ou restauré.
- [ ] Aucun secret n'apparaît dans une réponse, un log ou une notification.
- [ ] Les erreurs affichées sont génériques et journalisées.
- [ ] Les tailles, nombres et durées sont bornés.
- [ ] Les opérations destructives sont confirmées et auditées.
- [ ] Les archives sont vérifiées avant usage.
- [ ] Les tests de sécurité du lot passent (traversée, CSRF, jeton, zip slip).
- [ ] Les dépendances ajoutées sont MIT/Apache-2.0/BSD et auditées.
