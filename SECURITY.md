# Sécurité — PHP Website Manager

## Signaler une vulnérabilité

Utilisez de préférence **GitHub Security Advisories** du dépôt :
<https://github.com/ytassy/php-website-manager/security/advisories/new>.

Ne publiez pas de secret, de chemin serveur, de dump de base ou de fichier
client dans une issue publique.

## Versions prises en charge

La branche `main` et la dernière release sont maintenues.

## Modèle de déploiement

- L’application gère des fichiers et des bases de sites : **tous les comptes
  sont administrateurs**. Ne créez que des comptes de confiance.
- Le code PHP des sites sauvegardés n’est pas exécuté par l’application, mais
  les archives peuvent contenir des secrets de site.
- Placer `public/` comme seule racine web.
- Sur un mutualisé sans Alias, copier `.htaccess.sample.txt` en `.htaccess`
  dans `www/manager-xxxxxx/` et mettre `app.base_path = '/manager-xxxxxx'`. Le rewrite sert
  `public/` et bloque les dossiers privés ; il reste une barrière `.htaccess`
  (les fichiers sont sous la racine web). Préférer DocumentRoot/symlink.
- Laisser `file_manager.allow_sensitive_roots=false`. Une racine parente est
  acceptée, mais le dossier du projet est masqué et inaccessible. L’activer
  révèle le projet et permet d’éditer son code et ses secrets.
- Activer HTTPS, les en-têtes de sécurité et les cookies sécurisés.
- Protéger l’installation par un sous-dossier non devinable et, si possible,
  HTTP Basic/IP sur `index.php` et `api.php`, et si possible `runjobs.php`.
- Protéger aussi `public/updater_<id>/index.php` : l’URL aléatoire n’est pas
  un secret suffisant. Le bloc `FilesMatch` recommandé pour `index.php`
  couvre cet utilitaire.
- Les clés d’archive, `backups.integrity_key`, les identifiants S3, les
  webhooks, les credentials Google et le jeton du bot Telegram MFA sont des
  secrets de `Configuration.php`.
- Si HTTP Basic protège `index.php` et `api.php`, exclure `telegram.php` :
  Telegram doit pouvoir joindre le webhook. Le secret du webhook est dérivé de
  `security.app_key` et vérifié à chaque requête.
- Ne jamais versionner `config/Configuration.php`, `config/users.json`,
  `config/credentials/*`, `docker/dev/.env`, `var/`, `public/updater_*/`.

## Contrôles intégrés

- Sessions fichiers, CSRF, Argon2id, 2FA e-mail ou Telegram (validation par
  numéro), limitation de tentatives.
- Contrôle des chemins, refus des liens symboliques et traversées.
- ZIP AES-256, sidecar HMAC, vérification SHA-256.
- Sauvegarde de sécurité obligatoire avant restauration destructive.
- Journal d’audit et journaux applicatifs sans secrets.
- `composer audit` et `npm audit --omit=dev` en CI.

## Mises à jour intégrées

- La disponibilité est lue dans `version.json` sur
  `raw.githubusercontent.com` (hors quota de l’API REST), avec cache. L’API
  GitHub n’est appelée qu’à la préparation, avec repli sur l’URL déterministe
  de l’archive et son fichier `.sha256`.
- L’utilitaire `public/updater_<16 hex>/` ne possède pas de jeton dédié : il
  n’accepte aucun paramètre de version, d’URL ou de chemin. La cible est celle
  de l’état préparé par le tableau de bord authentifié. Il contrôle l’origine,
  pose un verrou d’exécution et ne charge ni `vendor/autoload.php` ni les
  classes de `app/`.
- HTTP Basic/IP est recommandé sur cet utilitaire. L’URL aléatoire (64 bits)
  n’est pas une authentification.
- L’archive est vérifiée par SHA-256 avant décompression ; les entrées sont
  validées contre les traversées et les liens symboliques.
- `.htaccess`, `.htpasswd` et `.user.ini` ne sont ni supprimés ni réécrits.
  Si `.htaccess` change, la nouvelle version est déposée dans
  `.htaccess.new` pour fusion manuelle.
- L’état de mise à jour et le SHA-256 attendu restent dans `var/`, jamais dans
  `public/`.
- En cas d’échec, les anciens dossiers `.old-<horodatage>` sont conservés pour
  une restauration manuelle. Le dossier temporaire est supprimé depuis le
  tableau de bord après la clôture.
- Les releases ne sont pas encore signées cryptographiquement : le SHA-256
  publié par GitHub protège contre un téléchargement altéré, pas contre une
  compromission du compte GitHub ou de la CI.

## Paquet et déploiement

La procédure de build et de mise à jour est décrite dans
[`DEPLOYMENT.md`](DEPLOYMENT.md). Un paquet de release ne contient ni
`config/Configuration.php`, ni `config/users.json`, ni `var/`, ni secrets.

## Limites connues

- Pas de restauration depuis S3 en v1.
- Pas de restauration IMAP/Drive/GSC.
- Les sources distantes nécessitent des credentials réels pour être validées.
- Pas de corbeille : la suppression de fichiers est définitive.
