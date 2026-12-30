# Changelog

Toutes les évolutions notables du projet sont consignées ici.
Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le
projet utilise un versionnement sémantique.

## [0.9.28] — 2026-12-29

### Ajouté

- Restauration de base en mode miroir, sélectionné par défaut : toutes les
  vues puis toutes les tables de la base cible sont supprimées avant la
  restauration, y compris celles absentes de l'archive. Le mode
  `overwrite` conserve les tables absentes de l'archive. Le mode est refusé
  sur une archive ou une source incomplète.
- Confirmation explicite `confirm_database_mirror` pour le mode miroir
  (`DATABASE_MIRROR_CONFIRMATION_REQUIRED` sinon) et option
  `scope.database.sources[].mode` (`mirror` par défaut, `overwrite`).
- Tâche « Vidage — <source> » dans la progression, découpée en étapes
  reprenables et affichant le nombre de tables et vues supprimées.
- Interface de restauration : sélecteur de mode par base et case de
  confirmation du vidage. CLI : `restore:db --mode=mirror|overwrite`
  (`mirror` par défaut).
- Interface des sauvegardes : liste des phases d'une tâche (statut et
  progression propre à chaque phase), sur le modèle des tâches de restauration.
  Le champ `phases` est calculé à la lecture et joint aux réponses API.

### Corrigé

- Envoi S3 : le SDK AWS n'explore plus les fichiers de configuration partagés
  (`~/.aws/config`, `~/.aws/credentials`) lorsque les identifiants du disque
  sont fournis explicitement. Les alertes d'accès non autorisé des hébergements
  mutualisés ne sont plus déclenchées.
- Une étape de sauvegarde reprise affichait « Préparation » (préflight) pendant
  la collecte ou la vérification, et journalisait un nouveau préflight à chaque
  étape. La phase sauvegardée est désormais conservée au redémarrage.

## [0.9.27] — 2026-12-29

### Ajouté

- `ZipAesReader` et `ZipAesCrypto` : lecture autonome des enveloppes ZIP AES-256
  (WinZip AES, AE-2) avec OpenSSL et PHP. La vérification, l'inspection et la
  restauration des sauvegardes chiffrées ne dépendent plus du support AES de
  `libzip` ; `ZipArchive` reste utilisé pour le ZIP interne non chiffré.
- Le manifeste du ZIP interne est lu par accès aléatoire (répertoire central,
  entrée `manifest.json`) sans déchiffrer toute l'enveloppe. `restore.inspect`
  et `restore.start` ne déchiffrent donc plus le fichier complet.
- Phase `decrypt` dans les sessions de restauration : le ZIP interne est
  déchiffré par morceaux, entre les appels `restore.step`, avec reprise,
  vérification HMAC/CRC et progression visible. Elle utilise le budget
  `restore.step_seconds`.
- Une tâche « Déchiffrement de l'archive » est ajoutée à la progression des
  archives chiffrées (octets déchiffrés / taille, pourcentage global).

### Corrigé

- Restauration des grosses archives chiffrées : le déchiffrement n'est plus
  une opération monolithique sans progression. Il est découpé et repris après
  interruption ; la vérification ne déchiffre plus toute l'archive.
- L'extraction vérifie le HMAC et le CRC de l'enveloppe avant d'utiliser le
  ZIP interne. Une altération du chiffré est refusée.
- Les sessions de restauration créées avant cette évolution restent lisibles
  et reprenables ; la tâche de déchiffrement est ajoutée à leur progression.

### Modifié

- `ArchivePackage::available()` ne dépend plus de `ZipArchive::EM_AES_256` :
  il vérifie `ZipArchive`, zlib et OpenSSL AES-256.
- Interface de restauration : phase « Déchiffrement » affichée, barre animée
  pendant les phases actives et détail en octets pour le déchiffrement.
- Documentation de l'architecture, de la sécurité, des sauvegardes et de la
  restauration mise à jour.

## [0.9.26] — 2026-12-29

### Corrigé

- Sauvegardes volumineuses : la finalisation n'est plus exécutée d'un seul
  bloc. La vérification stricte, la préparation du manifeste, le chiffrement
  AES-256, le calcul du SHA-256, la publication et l'envoi S3 sont des
  phases distinctes, bornées par l'échéance et par `bytes_per_step`, avec
  heartbeat et progression. Un hébergement qui coupe les requêtes à 60 s ne
  tue plus le worker au milieu de `ZipArchive::close()`.
- Le chiffrement de l'enveloppe ZIP AES-256 est désormais écrit en flux par
  `ZipAesWriter`, une seule entrée et un seul PBKDF2 pour toute l'archive.
  L'état (offset, CRC, HMAC) est conservé entre deux étapes : une reprise ne
  recommence pas depuis le début. Le format produit reste un ZIP AES standard
  lisible par 7-Zip, WinZip et libzip.
- L'annulation demandée pendant la finalisation, le chiffrement ou l'envoi
  S3 est prise en compte ; l'upload multipart en cours est abandonné.
- La vérification stricte utilise le curseur persistant du parcours et une
  recherche par entrée (`locateName`) sans reconstruire toute la liste des
  noms en mémoire à chaque étape.
- Un échec d'envoi S3 obligatoire expose désormais son message dans la tâche.
  L'archive locale reste valide et une relance reprend l'upload sans refaire
  la sauvegarde.

### Modifié

- Envoi S3 : au-dessus de `multipart_threshold` (64 Mio par défaut), l'upload
  multipart est géré par la tâche, partie par partie, avec reprise après
  interruption et progression visible dans la barre. Les parties font environ
  16 Mio ; une étape traite au plus 128 Mio.
- Les checksums automatiques du SDK AWS sont limités à `when_required` :
  certains endpoints S3 compatibles refusent le CRC32 que le SDK ajoute à
  `UploadPart` quand l'upload multipart n'a pas déclaré d'algorithme.
  L'intégrité est couverte par la taille, les métadonnées et le SHA-256 du
  sidecar.
- Interface des sauvegardes : les phases « Vérification stricte »,
  « Préparation de l'archive », « Chiffrement », « Calcul de l'empreinte »,
  « Publication » et « Envoi S3 » sont affichées avec leur progression.

## [0.9.25] — 2026-12-29

### Modifié

- Refactoring du moteur de restauration : `RestoreService` devient un
  orchestrateur et délègue la vérification d'archive, les cibles, la portée,
  les fichiers, la base de données, la progression et la persistance des
  sessions à des classes dédiées (`RestoreArchive`, `RestoreTargets`,
  `RestoreScope`, `RestoreFiles`, `RestoreDatabase`, `RestoreProgress`,
  `RestoreSessionStore`). L'API et le format des sessions restent compatibles.
- Restauration de fichiers : le mode **miroir** devient le mode par défaut
  dans l'interface et l'API ; il est placé en premier et l'interface rappelle
  que les fichiers absents de l'archive sont supprimés car ils peuvent
  constituer des points d'entrée pour des failles de sécurité.
- Restauration : une deuxième session active sur une même cible est refusée
  (`Une restauration est déjà en cours sur l’une des cibles sélectionnées.`),
  conformément à la documentation. Les restaurations vers des cibles
  distinctes restent autorisées.

### Corrigé

- `restore.require_safety_backup=false` est désormais réellement pris en
  compte : la sauvegarde de sécurité n'est plus exigée pour ce groupe.
- La liste des sessions ignore à nouveau les sessions JSON lisibles mais
  malformées, comme le faisait le code avant le découpage interne.

## [0.9.24] — 2026-12-29

### Modifié

- Groupes de sauvegarde : un groupe peut déclarer plusieurs sources `dir` et
  plusieurs sources `database`. La restauration permet de choisir chaque
  source ; deux dossiers cibles ne peuvent pas se recouvrir et deux sources
  `database` ne peuvent pas viser la même base.
- Restauration : la barre de progression est désormais la moyenne de tâches
  égales, une par source sélectionnée (dossiers puis bases). Une tâche base
  suit les lignes restaurées, puis les objets SQL dans une étape bornée ; la
  préparation, les tables et les objets sont visibles comme sous-étapes.
- La syntaxe `restore.start` accepte `scope.files.sources` et
  `scope.database.sources` en listes ; l'ancienne forme `source_id` reste
  acceptée pour compatibilité.

## [0.9.23] — 2026-12-29

### Ajouté

- `security.worker_tokens` : champ facultatif `actions` (`run`, `pending`,
  `*` ou combinaison) pour limiter un jeton worker à la reprise des tâches en
  attente sans lui permettre de lancer une sauvegarde. Un jeton sans ce champ
  conserve le comportement historique.

## [0.9.22] — 2026-12-28

### Ajouté

- API de téléchargement des sauvegardes locales (`public/backups.php`), en
  lecture seule, protégée par des jetons dédiés avec portée par groupe.
- Client PHP autonome `tools/download_backups/` (PHP 8.3+) : liste,
  téléchargement des archives et de leurs métadonnées, vérification de
  l’intégrité, rétention locale par groupe avec âge minimum de conservation et
  notifications de fin de synchronisation (Telegram, Discord, Slack).
- Tableau de bord : rubrique « Installation » documentant l’API de
  téléchargement des sauvegardes et le client PHP, avec un lien vers les
  scripts dans le dépôt GitHub.
- README : galerie de captures d’écran WebP des principales pages de
  l’interface.
- Script `npm run screenshots` pour régénérer les captures du README
  (Playwright, connexion 2FA automatique, conversion WebP).

### Modifié

- Environnement Docker de développement : ports hôtes décalés à partir de
  9000 (application `9000`, Vite `9001`, Mailpit `9002`, SMTP `9003`,
  MariaDB `9004`, LocalStack S3 `9005`).

### Corrigé

- Mise à jour de `nesbot/carbon` (3.15.2 → 3.17.0) et `symfony/translation`
  (7.4.26 → 7.4.27) pour corriger deux avis de sécurité Composer.
- Mise à jour de `egulias/email-validator` (4.0.5 → 4.0.7) pour corriger
  deux avis de sécurité Composer.
- Client de récupération : suppression au démarrage des fichiers `.part`
  laissés par une exécution interrompue.

## [0.9.21] — 2026-12-23

### Modifié

- `backups.single_step` passe à `false` par défaut dans la configuration
  d'exemple, le générateur de config dev et les tests. Le mode par étapes est
  donc le mode par défaut ; `single_step=true` reste disponible pour
  construire toute l'archive dans une seule requête.

## [0.9.20] — 2026-12-23

### Corrigé

- Valeur par défaut de `backups.single_step` remise à `true` dans
  `Configuration.sample.php` (elle était restée à `false`, ce qui faisait
  échouer les tests de sauvegarde en CLI et contredisait la documentation).

## [0.9.19] — 2026-12-23

### Ajouté

- Contrôle rapide systématique de fin de sauvegarde : relecture du
  répertoire central du ZIP et comparaison au manifeste (nombre de fichiers
  et octets par source, totaux, doublons, entrées hors source).
- Vérification stricte optionnelle (`backups.verification.strict`, activée
  par défaut) : relecture des sources locales à la fin pour détecter un
  fichier absent de l'archive. Politiques configurables `recent_files`
  (`ignore` / `require`) et `on_missing` (`fail` / `warn`).
- Phase d'analyse réintroduite avant la collecte pour connaître les volumes
  et alimenter une barre de progression précise par source, y compris
  pendant une collecte en un seul appel (heartbeat avec progression vivante).
- Progression de la source base de données par table (export en cours,
  tables terminées / total), sans attendre la fin complète du dump.

### Modifié

- Refactoring de la construction d'archive : parcours des dossiers extrait
  dans `BackupDirectoryWalker`, contrôles extraits dans
  `BackupArchiveVerifier`, accès de configuration factorisés.

## [0.9.18] — 2026-12-23

### Ajouté

- Environnement de développement : réglage `WM_DEV_DISABLE_PROC_OPEN` pour
  désactiver `proc_open` dans le conteneur web et simuler un hébergement
  mutualisé. Script `docker/dev/proc-open.sh on|off|status` pour basculer
  l'état.
- Apache dev écoute aussi sur `localhost:8088` dans le conteneur : l'URL
  publique reste joignable par le loopback interne, comme en production.
- Test HTTP de sauvegarde (`tests/Http/backup.php`) et script
  `docker/dev/test-proc-open.sh` exécutant les scénarios avec et sans
  `proc_open`, en mode `single_step=true` et `false`.

## [0.9.17] — 2026-12-23

### Ajouté

- Rétention configurable de l’historique des tâches de sauvegarde
  (`backups.job_retention`) : suppression automatique des tâches terminées par
  âge (`days`, 7 jours par défaut) et par nombre (`max_jobs`, 200 par défaut),
  plafond de journal par tâche (`max_log_bytes`, 1 Mio par défaut), purge des
  journaux, marqueurs et dossiers temporaires orphelins, et bouton « Purger »
  dans l’historique (action API `backups.jobs.purge`). Les tâches `pending` et
  `running` sont conservées.

### Modifié

- Sauvegardes beaucoup plus rapides : parcours des sources par curseur
  persistant (plus de re-parcours complet ni de `locateName()` par fichier à
  chaque étape), suppression de la phase d’analyse, `lstat()` unique par
  entrée.
- Chiffrement global : le ZIP est construit sans chiffrement puis enveloppé
  dans un ZIP AES-256 à une seule entrée (`archive.zip`), une seule dérivation
  de clé par sauvegarde, toujours lisible avec 7-Zip. La restauration
  déchiffre l’enveloppe une fois par session. Les archives v1 (chiffrement
  par entrée) ne sont plus prises en charge.
- Nouveau réglage `backups.single_step` (activé par défaut) : construction
  complète dans la requête, sans découpage. `single_step=false` conserve le
  mode par étapes. Les plafonds de `step_seconds`, `files_per_step` et
  `bytes_per_step` sont relevés pour respecter les valeurs configurées.
  Valeurs par défaut portées à 50 s, 20 000 fichiers et 1 Gio.
- Corrigé : `single_step=false` est désormais respecté aussi lorsque la tâche
  est exécutée par un processus CLI (par exemple quand `proc_open` est
  disponible) : chaque invocation ne fait qu'une étape bornée puis déclenche
  la suivante.
- Suivi des tâches allégé : plus de `fsync` à chaque heartbeat, heartbeat
  toutes les 5 s, état de reprise sans listes de noms, avertissements
  plafonnés, lecture de la fin du journal.
- Suppression du réglage inutilisé `backups.max_concurrent_jobs`.

## [0.9.16] — 2026-12-22

### Corrigé

- Sauvegarde « Partiel » sans explication visible : les avertissements d’une
  source incomplète (notamment un export de base interrompu, `complete=false`)
  sont désormais remontés dans les avertissements de la tâche et affichés
  dans l’interface, au lieu de rester uniquement dans le manifeste de
  l’archive.

## [0.9.15] — 2026-12-22

### Documentation

- Dashboard, rubrique « URL CRON des sauvegardes » : ajout d’un encart
  « Hébergement mutualisé » expliquant la construction par étapes, la reprise
  automatique par loopback et le conseil d’un cron `&pending=1` toutes les
  5 à 15 minutes, sans appeler `groups=…` trop souvent.

## [0.9.14] — 2026-12-22

### Ajouté

- Annulation des tâches de sauvegarde : bouton « Annuler » dans l’historique
  (tâches `pending` ou `running`) et action API `backups.cancel`. Une tâche en
  attente passe immédiatement à `cancelled` (temporaire supprimé) ; une tâche
  en cours reçoit un marqueur coopératif vérifié à chaque progression et
  heartbeat, puis s’arrête proprement et supprime son temporaire.

### Corrigé

- `runjobs.php` avec plusieurs groupes (`&groups=a,b`) : chaque groupe est
  désormais mis en file puis exécuté l’un après l’autre. Auparavant, le
  déclenchement en boucle renvoyait `JOB_BUSY` après le premier groupe et
  abandonnait les suivants. À la fin d’une tâche, la tâche en attente suivante
  est lancée automatiquement.

## [0.9.13] — 2026-12-22

### Corrigé

- Suppression de tous les appels `curl_close()` (déprécié depuis PHP 8.5, sans
  effet depuis PHP 8.0). Sur PHP 8.5, l’avertissement émis par
  `BackupRunner::launchLoopback()` polluait la réponse JSON de `runjobs.php`.
  Les handles cURL sont libérés automatiquement.

## [0.9.12] — 2026-12-22

### Corrigé

- Cache navigateur après mise à jour : les URL des feuilles de style et du
  bundle JS référencées par la coquille HTML portent désormais un paramètre
  `?v=<version>` (`assetUrl()` du manifeste Vite), si bien que le navigateur
  recharge ces fichiers après chaque mise à jour de version.

### Documentation

- `config/Configuration.sample.php` : `security.worker_tokens` est désormais
  documenté (commande de génération jeton + hash, champs `id`, `hash`,
  `groups`, `enabled`, URLs `runjobs.php`, portée des groupes et HTTP Basic).
- Dashboard, rubrique « URL CRON des sauvegardes » : même documentation
  (exemple `worker_tokens` et description des champs) directement dans
  l’interface ; l’exemple de portée restreinte utilise `&group=<id>`.

## [0.9.11] — 2026-12-22

### Modifié

- Tableau de bord : l’encart « Recommandations de sécurité » devient une carte
  « Installation » aux accents neutres (fin du bandeau orange), organisée en
  rubriques repliables ouvertes au clic.
- Tableau de bord : nouvelle rubrique « URL CRON des sauvegardes » expliquant
  la déclaration d’un jeton `security.worker_tokens` et les URLs du worker
  (`runjobs.php?token=…`, `&groups=…`, `&pending=1`), avec les commandes
  `php -r` à double guillemets (compatibles Windows) pour générer un jeton
  et son hash SHA-256 en une seule commande.

## [0.9.10] — 2026-12-17

### Corrigé

- Analyse statique (PHPStan niveau 6) : `array_values()` inutiles retirés dans
  l’analyse des sources, type itérable du paramètre `$dbSource` de
  `restoreTable()` documenté et `is_array()` redondant retiré. Aucun changement
  de comportement.

## [0.9.9] — 2026-12-17

### Corrigé

- Association Telegram : la boîte « En attente de l’association… » ne se fermait
  jamais après l’appairage. La réponse de `account.telegram.link.status` était
  réduite au bloc `mfa` avant le test de `linked` ; le chat était bien associé
  mais l’écran restait bloqué et le polling toutes les 2 s continuait.
- Association Telegram : si le code d’appairage expire sans confirmation, le
  polling s’arrête et un message invite à relancer la procédure.
- Sauvegardes → Services → Stockage S3 : la liste ouverte par « Archives »
  s’affichait à côté des boutons (`grid-column` sans effet sur un parent flex).
  Elle passe sous la ligne du disque, sur toute la largeur, avec une hauteur
  maximale et un défilement vertical.
- Sauvegardes : deux sources d’un même groupe pouvaient partager un
  `archive_path`, ou l’un préfixer l’autre ; les entrées ZIP en collision
  étaient alors ignorées silencieusement. La configuration est désormais
  refusée (égalité ou préfixe au sens des segments) avant toute collecte.
- Sauvegardes : au rechargement de la page, la tâche active (ou la plus récente)
  est reprise avec son journal et son suivi automatique toutes les 2 s. Une
  tâche `pending` lancée en mode manuel est désormais suivie elle aussi.
- Restauration : régression apparue avec la construction par étapes (0.9.6). Le
  rapport d’une source base ne contenait plus ni `type`, ni `id`, ni `label`
  dans `manifest.json`, contrairement au format documenté. La source n’était
  donc pas détectée (« Aucune source base dans cette archive ») et la
  restauration de base était impossible. Les nouvelles archives sont conformes ;
  celles créées en 0.9.6 – 0.9.9 avec une source base doivent être recréées (les
  archives 0.9.5 et antérieures sont déjà conformes).

### Modifié

- Découpage des sauvegardes web : `step_seconds` passe de 8 à 20 s et
  `files_per_step` de 200 à 3000 par défaut, soit nettement moins d’appels
  HTTP pour une même archive.
- Progression des sauvegardes : une phase d’analyse compte les fichiers et
  octets des sources `dir` avant la collecte ; la barre devient proportionnelle
  et l’interface affiche les compteurs « fichiers » et « volume » ainsi que des
  libellés de phase en français.
- Sauvegardes : un groupe est limité à une source de fichiers (`dir`) et une
  source de base (`database`) ; la configuration est refusée au-delà. La
  restauration reste donc mono-dossier et mono-base, sans sélection multiple.
- Restauration de fichiers : la cible n’est plus une racine de l’explorateur de
  fichiers mais le dossier `dir` effectivement sauvegardé, retrouvé par `id`
  dans la configuration du groupe. Le manifeste porte désormais le chemin
  absolu `path` ; `restore.start` refuse la restauration si la source n’est
  plus configurée ou si le chemin sauvegardé diffère du chemin configuré, exige
  `confirm_target` pour `overwrite` et `mirror`, et refuse une cible qui
  contient l’application ou ses données. Aucune compatibilité n’est prévue avec
  les archives sans `path`.
- Mon compte : les actions Telegram rappellent explicitement que le mot de passe
  actuel est obligatoire (encart, info-bulle et lien de focus vers le champ).
- La liste des archives S3 est focusable au clavier (`role="region"`,
  `tabindex="0"`), et les longues clés ne provoquent plus de défilement
  horizontal.

### Documentation

- `config/Configuration.sample.php` : procédure de suppression du webhook
  Telegram (CLI et API Bot), exclusivité polling/webhook, flag local
  `webhook_active_at` et avertissement « un bot par environnement ».

## [0.9.8] — 2026-12-17

### Ajouté

- Double authentification Telegram, par compte, avec deux modes : code à
  6 chiffres dans Telegram et **validation par correspondance de numéro**
  (un numéro s’affiche sur l’écran de connexion, l’utilisateur appuie sur le
  même numéro dans Telegram ; le nombre correct n’est jamais écrit dans le
  message).
- Appairage du chat Telegram par code à usage unique (`/start <code>`) depuis
  « Mon compte », avec confirmation par le bot.
- Configuration `security.two_factor.telegram` (`enabled`, `bot_token`,
  `bot_username`, `delivery`, `timeout`, `link_ttl_minutes`).
- Webhook public `public/telegram.php`, protégé par un secret dérivé de
  `security.app_key`, et repli automatique sur `getUpdates` quand aucun webhook
  n’est enregistré.
- CLI : `telegram:webhook --set|--delete|--info`, `user:2fa --method=`,
  `--chat-id=`, `--unlink-telegram`.
- API : `auth.status`, `account.mfa`, `account.mfa.update`,
  `account.telegram.link.start|status|unlink|test`.
- Tests unitaires du challenge Telegram, du service (numéro, refus, appairage)
  et du modèle de comptes.

### Modifié

- `auth.login` et `auth.resend` renvoient la méthode de 2FA, l’indice de
  destination et, le cas échéant, le numéro à comparer.
- Les comptes existants sans `mfa_method` restent en 2FA e-mail.
- La page de vérification affiche un numéro à comparer pour la méthode
  Telegram, ou un code à 6 chiffres pour les autres méthodes.
- Le tableau des comptes indique la méthode de 2FA réellement utilisée.
- Dépendances Composer : `symfony/mailer` et `symfony/mime` 7.4.27,
  `guzzlehttp/guzzle` 8.8.1, `aws/aws-sdk-php` 3.415.1,
  `google/apiclient` 2.20.3, `phpunit/phpunit` 12.5.50.
- Front : `pinia` 4.1.1, `vue-router` 5.7.2, `vite` 8.4.4. `sass` reste en
  1.109.0 : Vite 8 déclare `sass ^1.70.0` en peer dependency.
- PHP 8.6 ajouté à la matrice CI et à la documentation.

### Sécurité

- Le numéro Telegram n’est jamais inclus dans le message envoyé par le bot ;
  seuls cinq boutons numériques et un bouton « Ce n’est pas moi » le sont.
- Un challenge n’est consommé qu’après validation de la session, du compte et
  du chat. Une seule réponse numérique est acceptée : un numéro erroné refuse
  la demande.
- Les challenges en attente sont liés à `auth_version` et à la destination du
  second facteur : un changement de mot de passe, de méthode, d’e-mail ou de
  chat les invalide (e-mail et Telegram).
- Un lien d’appairage est lié à `auth_version`, révoqué à chaque changement de
  mot de passe, de méthode, d’activation ou de dissociation. Un nouveau lien
  exige que le chat existant soit d’abord dissocié.
- L’association d’un chat ne révoque pas la session en cours ; changer de
  méthode ou activer/désactiver la 2FA incrémente `auth_version`.
- `security.app_key` refuse les valeurs d’exemple (secret de webhook prévisible).
- Une méthode Telegram ne peut plus être écrite sans chat, même 2FA désactivée ;
  les anciens enregistrements incohérents restent lisibles et réparables.
- Appairage Telegram atomique sous le verrou du compte : version
  d’authentification revérifiée et refus si un chat est déjà associé.
- Décision du numéro Telegram et enregistrement du statut sous le même verrou :
  une seule réponse peut clore le challenge.
- Worker de sauvegarde : l’autorisation est vérifiée avant de renvoyer une
  tâche terminée, `runPending()` respecte la portée de groupe du jeton, et la
  vérification d’un jeton ne modifie plus l’état de la tâche.
- Repli audité sur l’e-mail si Telegram est désactivé ou dissocié.

## [0.9.7] — 2026-12-15

### Ajouté

- Mises à jour intégrées : carte dans le tableau de bord, contrôle de la
  dernière release via `version.json` sur `raw.githubusercontent.com`
  (cache 6 h, hors quota de l’API), préparation d’un utilitaire autonome dans
  `public/updater_<16 hex>/`, affichage du SHA-256 attendu et calculé,
  procédure en cinq étapes, pause de contrôle après décompression et reprise
  après interruption.
- `updater/` : remplacement en bloc de `app`, `bin`, `Docs`, `resources`,
  `vendor`, `updater`, `public/assets` et `public/brand` ; préservation de
  `config/`, `var/`, `.htaccess`, `.htpasswd`, `.user.ini` et des fichiers
  ajoutés dans `public/` ; nouvelle version de `.htaccess` déposée dans
  `.htaccess.new` pour fusion manuelle.
- `version.json` publié à la racine du dépôt et dans les releases ; le
  workflow et `scripts/build-release.sh` vérifient sa cohérence avec
  `Version.php`.
- `updater/removals.json` : suppressions explicites sous `public/` et `var/`,
  avec validation des chemins et protections (`.htaccess`, `.htpasswd`,
  `.user.ini`, `public/updater_*`, `var/updates/`, `config/`).
- Mode maintenance `var/maintenance` : `index.php`, `api.php` et
  `runjobs.php` répondent 503 pendant les étapes destructives.
- Nettoyage des dossiers `public/updater_*` et `var/updates/*` depuis le
  tableau de bord, avec détection d’un état actif.
- Configuration `updates` : `enabled`, `repository`, `check_ttl_minutes`.
- Journal d’audit des préparations et nettoyages ; journal dédié de
  l’utilitaire dans `var/logs/updater-*.jsonl`.

### Sécurité

- SHA-256 vérifié avant décompression ; validation anti-zip-slip, refus des
  liens symboliques et des chemins absolus.
- L’utilitaire ne charge ni `vendor/autoload.php` ni les classes de `app/`.
- `public/.htaccess` documente la protection de
  `public/updater_<id>/index.php` par le bloc Basic existant, avec un exemple
  `DirectoryMatch` pour une protection dédiée.
- Aucun secret dans `public/updater_*` : l’état reste dans `var/`.

### Notes de migration

- La première mise à jour depuis 0.9.6 vers 0.9.7 est manuelle : 0.9.6 ne
  contient pas `updater/`. Les suivantes passent par l’interface.
- Le build de release inclut désormais `updater/` et `version.json` ; le
  dossier `updater/` de la racine est remplacé par la nouvelle version.
- La mise à jour intégrée nécessite que PHP puisse écrire dans le code de
  l’application ; sinon, conserver la procédure FTP documentée dans
  `DEPLOYMENT.md`.

## [0.9.6] — 2026-12-14

### Ajouté

- Notifications Telegram : bot et chat dédiés aux sauvegardes en échec via
  `notifications.telegram.error_bot_token` et `error_chat_id`. Les
  notifications de succès et partielles restent envoyées par le bot standard,
  les échecs par le bot d’erreur. Chaque valeur d’erreur est optionnelle et
  retombe sur la valeur standard correspondante.
- Interface des sauvegardes : bouton « Test échec » pour vérifier le canal
  d’erreur (Telegram, Discord, Slack) sans lancer de sauvegarde.
- Exécution des sauvegardes sur hébergement mutualisé : déclenchement par
  processus CLI, puis requête loopback signée HMAC (15 minutes, limitée à la
  tâche), sinon lien d’exécution manuel. Les tâches `pending` sont relancées à
  l’ouverture de la page Sauvegardes ou via `--pending`/`&pending=1`.
- Construction des archives découpée en étapes bornées (8 s, 200 fichiers,
  64 Mio) : le ZIP est refermé et l’état persisté entre deux appels. La reprise
  ignore les entrées déjà ajoutées et ne duplique rien.
- Bouton « Relancer » pour les tâches `interrupted` et `failed`.
- Restauration : les permissions Unix des dossiers sont enregistrées dans les
  nouvelles archives puis appliquées (masque `0777`, sans setuid/setgid/sticky).
  Désactivable avec `restore.directory_modes=false` ; sans effet sur les
  archives antérieures, qui n'embarquent pas ces modes.
- Restauration : mode `mirror`, qui rend la cible identique à l'archive en
  supprimant les fichiers et dossiers absents après l'écriture des entrées.
  Démarrage conditionné à `confirm_mirror=true` ; les liens symboliques de la
  cible ne sont jamais suivis.
- Configuration : les identifiants de groupes, sources, racines et comptes
  acceptent le tiret bas (`_`), y compris dans les noms d'archives.

### Corrigé

- Manifeste : `archive_path` des sources est de nouveau enregistré. Sans lui,
  la restauration de fichiers ne retrouvait aucun préfixe et terminait sans
  écrire les fichiers.
- Restauration : les archives non chiffrées s'ouvrent à nouveau (la clé n'est
  demandée que si l'archive est chiffrée).
- Restauration miroir : garde-fous ajoutés après un incident de production.
  Le mode est refusé si `archive_path` manque dans le manifeste, si la source
  ou l'archive est incomplète, si des fichiers/liens ont été ignorés, ou si la
  racine cible ne correspond pas exactement au chemin source configuré. La
  racine cible n'est plus présélectionnée et son chemin est affiché. Le dossier
  `app.archive_dir` (archives ZIP et sidecars) est en outre protégé : ni lui,
  ni son contenu, ni ses dossiers parents ne peuvent être supprimés par le
  mode miroir.
- Une tâche `running` n’est déclarée `interrupted` qu’après 5 minutes sans
  heartbeat **et** sans verrou global : un long export de base n’est plus
  interrompu à tort. L’état est aussi rafraîchi dans les listes de tâches.

## [0.9.5] — 2026-12-14

### Corrigé

- Éditeur de fichiers : le fond de sélection apparaît aussi pour une sélection
  tenant sur une seule ligne. Le fond opaque de la ligne active masquait la
  couche de sélection dessinée sous le contenu par CodeMirror ; il est désormais
  translucide (même rendu sur fond blanc) et la sélection a une couleur dédiée.
- Éditeur de fichiers : la position de défilement de chaque onglet est conservée
  lors d’un changement d’onglet, ainsi que lors du basculement du retour à la
  ligne.
- Développement : la racine `site-demo` n’est plus refusée par le gestionnaire de
  fichiers. Le site de démonstration est monté sur `/srv/site-demo` dans le
  conteneur web, hors du projet ; `docker/dev/start.sh` migre les configurations
  déjà générées.

## [0.9.4] — 2026-12-14

### Corrigé

- Test `RootCollectionSensitiveTest` rendu indépendant des fichiers locaux :
  il utilise `README.md` au lieu de `config/Configuration.php`, absent du
  checkout CI car ignoré par Git.

## [0.9.3] — 2026-12-14

### Modifié

- Racine parente de l’application autorisée par défaut : le sous-dossier du
  projet est masqué et inaccessible. `allow_sensitive_roots=true` le révèle
  temporairement.
- Documentation de la mise à jour via le gestionnaire et des permissions sans
  `chmod` en mutualisé.
- Tests des racines parentes, du masquage et de l’opt-in.
- Actions GitHub compatibles Node 24.

## [0.9.2] — 2026-12-14

### Modifié

- README et INSTALL réorganisés : prérequis, installation rapide, création de
  `config/users.json` et politique CI/release.
- `config/users.sample.json` corrigé (`must_change_password`) et validé par un
  test de chargement.
- Procédure `users.json` sans console documentée ; permissions `chmod`
  présentées comme recommandées, avec alternatives panneau/FTP en mutualisé.
- Option `file_manager.allow_sensitive_roots` (false par défaut) : une racine
  parente est autorisée avec le sous-dossier du projet masqué ; l’option le
  révèle explicitement. Procédure de mise à jour temporaire documentée.
- CI sur `main` et pull requests ; publication **uniquement sur tag `v*`**.
- Actions GitHub mises à jour vers Node 24 (`checkout@v5`, `setup-node@v5`,
  `action-gh-release@v3`) pour supprimer les avertissements Node 20.
- Workflow de release : vérification du tag, tests, PHPStan, audits et build.
- Matrice CI étendue à PHP 8.5.

## [0.9.1] — 2026-12-14

### Corrigé

- Compatibilité PHP 8.5 : suppression des appels dépréciés à
  `session.sid_length` et `session.sid_bits_per_character` (conservation des
  réglages renforcés uniquement sur PHP < 8.4).
- `app.dev=true` affiche les warnings PHP au navigateur ; la production les
  masque toujours.
- Collage fractionné : « Coller en ignorant les conflits » et « Coller en
  écrasant ». L’écrasement fusionne les dossiers et ne supprime pas les
  fichiers non concernés.
- Ctrl+V reste en mode ignorer et affiche une alerte si des éléments sont
  ignorés.
- Tests automatisés des collages : fichiers, dossiers imbriqués, fusion,
  conflits de type, liens symboliques et absence de suppression.
- CI élargie à PHP 8.5 ; release uniquement sur tag `v*`, avec vérification de
  version et tests avant publication.
- PHPUnit échoue désormais sur toute dépréciation.
- Exemple complet `config/users.sample.json`, `config/users.README.md` et
  commande de génération de hash Argon2id compatible Windows.
- Packagedocs : INSTALL, DEPLOYMENT, SECURITY, CONTRIBUTING.

## [0.9.0] — 2026-12-13

### Ajouté

- Page Système : journal applicatif et audit, avec purge configurable.
- API `system.logs` et `system.logs.prune`, commande `logs:prune`.
- Documentation publique : INSTALL, SECURITY, CONTRIBUTING, README nettoyé.
- CI PHP 8.3/8.4 + frontend, audits Composer/npm.
- Workflow de release et script de construction vendor + assets + checksum.
- Audit des dépendances : aucune vulnérabilité signalée.

### Modifié

- Version 0.9.0 release candidate.
- Audit des actions de sauvegarde/restauration.

### Reste à valider

- Tests de charge réels et installation sur un hébergement mutualisé type OVH.
## [0.8.0] — 2026-12-13

### Ajouté

- Sessions de restauration JSON avec phases, verrous et reprise.
- Restauration des fichiers : écrasement atomique, dossier alternatif,
  protection zip-slip, permissions sans setuid et dates.
- Restauration de base progressive depuis le JSONL : table par table, lots de
  lignes, reprise après interruption et budget de temps adapté à
  `max_execution_time`.
- Sauvegarde de sécurité obligatoire avant toute action destructive.
- Assistant `/restore`, sessions récentes et annulation.
- CLI `restore:files`, `restore:db`, `restore:resume`, `restore:list`.
- Aller-retour fichiers + base vérifié.

### Note

- La restauration depuis S3 reste explicitement hors v1.

## [0.7.0] — 2026-12-13

### Ajouté

- Source IMAP incrémentale avec miroir `.eml`, index UIDVALIDITY/UID et
  conservation des messages supprimés.
- Source Google Drive : compte de service ou OAuth, exports Docs/Sheets/Slides,
  miroir incrémental.
- Source Google Search Console : fenêtre, dimensions, pagination, CSV/JSONL et
  résumé.
- Affichage des types de sources et des avertissements dans l’interface.

### Notes

- Les connecteurs distants nécessitent des credentials réels pour être testés
  en conditions de production.

## [0.6.0] — 2026-12-13

### Ajouté

- Disques S3 configurables et upload des archives/sidecars après publication
  locale, vérification HeadObject et rétention S3.
- Liste et test des connexions S3 depuis l’interface.
- Notifications Telegram, Discord et Slack, activables par groupe, avec test
  manuel, timeouts et troncature.
- Page Services sur le tableau de bord des sauvegardes.
- MinIO dans le profil Docker `s3`.
- Exemple de configuration détaillé pour sauvegardes, S3 et notifications.

### Modifié

- Les tâches enregistrent le résultat S3 et les notifications.
- Un échec S3 ou de notification ne publie jamais une fausse réussite.

## [0.5.0] — 2026-12-13

### Ajouté

- Moteur de sauvegarde local par groupes, sources `dir` et `database`.
- Tâches JSON, verrous, heartbeat, progression, statuts et journaux.
- Archives ZIP AES-256 avec manifeste, sidecar HMAC et vérification SHA-256.
- Export MariaDB JSONL + SQL dérivé + index de restauration.
- Déclenchement UI, CLI et URL à jeton ; rétention locale.
- Page Sauvegardes : groupes, lancement, tâche en cours, historique, archives
  et téléchargement.
- Démonstration MariaDB `demo_notes`.

### Corrigé

- Le worker utilise un chemin PHP valide depuis Apache.

## [0.4.0] — 2026-12-13

### Ajouté

- Éditeur CodeMirror multi-onglets dans une fenêtre flottante non bloquante,
  déplaçable, redimensionnable, agrandissable et fermable ; double-clic d’un
  fichier texte ouvre l’éditeur, un binaire/image ouvre l’aperçu ; les fichiers
  texte s’ajoutent en onglets sans fermer l’explorateur.
- Ouverture depuis l’aperçu ou une sélection multiple, sauvegarde atomique avec
  contrôle de conflit, LF/CRLF, langage, recherche et retour à la ligne.
- Création et extraction de ZIP avec deux choix (**ici** ou **dans un dossier du même nom**), protection zip-slip, refus des liens symboliques, limites de
  taille et de nombre d’entrées.
- API `files.write`, `files.zip`, `files.unzip` et lecture dédiée à l’édition.

### Corrigé

- L’écriture d’un fichier ne modifie plus les permissions du dossier parent.
- La confirmation de fermeture de l’éditeur passe au-dessus de la fenêtre.

## [0.3.0] — 2026-12-13

### Ajouté

- Sélection multiple façon explorateur Windows : clic simple, double-clic
  d’ouverture, Ctrl/Cmd et Shift, sélection rectangulaire au clic-glissé,
  barre de sélection permanente.
- Création, renommage, copie, coupe, collage, déplacement et suppression
  définitive avec confirmation.
- Permissions (chmod) avec presets et option récursive.
- Upload de tous types avec progression globale et par fichier, sélection
  multiple et dépôt de dossiers.
- Glisser-déposer interne et externe, favoris personnels ; blocage total
  d’un déplacement vers un dossier sélectionné ou son contenu.
- Indicateur visuel de cible pendant le survol (arborescence, dossiers,
  fil d’Ariane, zone centrale), masqué pour les dépôts sans effet.
- Arborescence redimensionnable par glisser, largeur mémorisée, accessible au
  clavier et réinitialisable par double-clic.
- Fichiers cachés affichés par défaut ; grille compacte ; navigateur plein
  largeur et pleine hauteur.
- API : opérations fichiers, upload multipart, favoris.

### Modifié

- Cartes, en-têtes et pieds de cartes sur fond blanc.
- Éditeur/aperçu plein écran, hors du conteneur `.app-main`.
- Page Fichiers en pleine largeur et hauteur de page avec défilement interne.
- Pagination par 1 000 fichiers avec option « Tout afficher ».
- CSP : `manifest-src` et suppression de `interest-cohort`.

## [0.2.0] — 2026-12-13

### Ajouté

- Explorateur de fichiers en lecture seule : racines configurables,
  arborescence paresseuse, grille/liste, fil d’Ariane, tri, pagination,
  fichiers cachés.
- API `files.roots`, `files.tree`, `files.list`, `files.read` et
  `files.download`.
- Aperçu des fichiers texte et des images, téléchargement sécurisé.
- Résolution confinée des chemins, refus des traversées et des liens
  symboliques.
- Site de démonstration `docker/dev/fixtures/site`.
- Tests de sécurité des chemins et parcours navigateur de l’explorateur.

### Modifié

- Footer relié au dépôt GitHub.
- Fonds des champs de formulaire et des tableaux en blanc.
- En-têtes CSP : `manifest-src` ajouté et directive `interest-cohort` retirée.
- Documentation de sécurité : installation dans un sous-dossier non devinable
  et exemples de protection Basic/IP dans `public/.htaccess`.

## [0.1.0] — 2026-12-13

### Ajouté

- Socle PHP 8.3+ sans framework, autoload Composer, configuration typée et
  validée.
- Support d'une installation dans un sous-dossier via `app.base_path`.
- Comptes utilisateurs dans `config/users.json`, création et diagnostic par
  `bin/wm`.
- Connexion, double authentification par e-mail, déconnexion, changement de
  mot de passe, profil et activation de la 2FA.
- Sessions en fichiers, CSRF, cookies `HttpOnly`/`SameSite`, en-têtes de
  sécurité, limitation de débit et journal d'audit.
- Interface Vue 3 / Pinia / Vue Router : coquille, modales, toasts, pages
  Connexion, 2FA, Accueil, Compte, Utilisateurs et 404.
- Identité visuelle : logo, icône applicative, favicons, manifeste PWA et
  palette de couleurs.
- Environnement Docker de développement : PHP 8.4/Apache, MariaDB 11.4,
  Mailpit, Vite, scripts `start`/`stop`/`php`/`npm`/`test`.
- Tests unitaires PHPUnit, analyse statique PHPStan niveau 6, test HTTP de
  fumée et parcours navigateur Playwright.
- CI GitHub Actions pour PHP 8.3/8.4 et le build frontend.
- Documentation de conception, de sécurité, de configuration et de suivi.
