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
- Laisser `file_manager.allow_sensitive_roots=false`. Une racine parente est
  acceptée, mais le dossier du projet est masqué et inaccessible. L’activer
  révèle le projet et permet d’éditer son code et ses secrets.
- Activer HTTPS, les en-têtes de sécurité et les cookies sécurisés.
- Protéger l’installation par un sous-dossier non devinable et, si possible,
  HTTP Basic/IP sur `index.php` et `api.php`, et si possible `runjobs.php`.
- Les clés d’archive, `backups.integrity_key`, les identifiants S3, les
  webhooks et les credentials Google sont des secrets de `Configuration.php`.
- Ne jamais versionner `config/Configuration.php`, `config/users.json`,
  `config/credentials/*`, `docker/dev/.env`, `var/`.

## Contrôles intégrés

- Sessions fichiers, CSRF, Argon2id, 2FA e-mail, limitation de tentatives.
- Contrôle des chemins, refus des liens symboliques et traversées.
- ZIP AES-256, sidecar HMAC, vérification SHA-256.
- Sauvegarde de sécurité obligatoire avant restauration destructive.
- Journal d’audit et journaux applicatifs sans secrets.
- `composer audit` et `npm audit --omit=dev` en CI.

## Paquet et déploiement

La procédure de build et de mise à jour est décrite dans
[`DEPLOYMENT.md`](DEPLOYMENT.md). Un paquet de release ne contient ni
`config/Configuration.php`, ni `config/users.json`, ni `var/`, ni secrets.

## Limites connues

- Pas de restauration depuis S3 en v1.
- Pas de restauration IMAP/Drive/GSC.
- Les sources distantes nécessitent des credentials réels pour être validées.
- Pas de corbeille : la suppression de fichiers est définitive.
