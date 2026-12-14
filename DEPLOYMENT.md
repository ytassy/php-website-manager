# Préparer et déployer un paquet

## Option 1 — release GitHub

Le workflow [`.github/workflows/release.yml`](.github/workflows/release.yml) se
déclenche **uniquement sur un tag `v*`**. Le workflow CI reste sur `main` et les
pull requests ; une branche `release/...` peut servir de staging, mais elle ne
publie rien automatiquement.

Le workflow de release vérifie que le tag correspond à
`app/Support/Version.php`, exécute les tests, PHPStan et l’audit Composer, puis
construit l’archive.

```bash
git add .
git commit -m "Release 0.9.6"
git tag -a v0.9.6 -m "PHP Website Manager 0.9.6"
git push origin main
git push origin v0.9.6
```

Le workflow produit :

```text
build/php-website-manager-0.9.6.zip
build/php-website-manager-0.9.6.zip.sha256
```

Le ZIP contient `vendor/`, `public/assets/` et les fichiers publics : **ni
Composer ni Node ne sont nécessaires sur le serveur**.

## Option 2 — paquet local

Prérequis de build : PHP 8.3+, Composer, Node 22+, `npm`, `rsync`, `zip`.

```bash
cd php-website-manager
bash scripts/build-release.sh
```

Le script :

1. installe les dépendances PHP de production (`--no-dev`) ;
2. construit les assets Vite ;
3. copie `app/`, `bin/`, `public/`, `vendor/`, la configuration d’exemple et les
   documents publics ;
4. crée `build/php-website-manager-<version>.zip` et son SHA-256.

> Le build local remplace le `vendor/` de développement par le vendor de
> production. Pour retravailler ensuite : `composer install`.

Vérifier l’archive :

```bash
sha256sum -c build/php-website-manager-0.9.6.zip.sha256
unzip -l build/php-website-manager-0.9.6.zip | head
```

## Déploiement sur le serveur

1. Déposer et décompresser l’archive **hors de la racine web** :

```bash
mkdir -p /home/compte/manager
unzip php-website-manager-0.9.6.zip -d /home/compte/
```

2. Créer la configuration :

```bash
cd /home/compte/php-website-manager
cp config/Configuration.sample.php config/Configuration.php
# Si chmod est disponible :
chmod 700 config var
chmod 600 config/Configuration.php
# Sinon : panneau d’hébergement ou FTP, valeur la plus stricte possible.
```

Renseigner au minimum :

- `app.url`, `app.base_path`, `app.timezone` ;
- `security.app_key`, `security.https=true`, `security.trusted_hosts` ;
- `security.users_file` hors `public/` ;
- `mail` pour la 2FA ;
- `file_manager.roots` ;
- `backups.encryption.keys`, `backups.integrity_key`, groupes/sources ;
- `archive_dir` (absolu, inscriptible, hors `public/`).

3. Apache : le DocumentRoot doit pointer sur `public/` uniquement.

Sous-dossier :

```apache
Alias /manager-7f3c /home/compte/php-website-manager/public
<Directory /home/compte/php-website-manager/public>
    AllowOverride All
    Require all granted
</Directory>
```

Puis `app.base_path` vaut `/manager-7f3c`.

4. Vérifier :

```bash
php bin/wm config:check
```

5. Créer le compte initial. Le CLI génère `config/users.json` s’il est absent,
   applique les permissions `0600` et calcule le hash Argon2id. Sans accès
   console (mutualisé), créez-le manuellement et envoyez-le par FTP : voir
   [`INSTALL.md`](INSTALL.md#comptes-et-configusersjson). Ne jamais versionner
   ce fichier ni le placer dans `public/` :

```bash
php bin/wm user:create --id=admin --email=admin@example.fr --name=Admin --two-factor
php bin/wm user:password --id=admin
```

Pour une création manuelle à partir de `config/users.sample.json`, voir
[`INSTALL.md`](INSTALL.md#comptes-et-configusersjson).

6. Ouvrir l’URL en HTTPS, activer la 2FA, protéger les points d’entrée
   (`index.php`, `api.php`, si possible `runjobs.php`) et mettre en place le
   cron éventuel. Les sauvegardes tentent un processus CLI, puis un loopback
   signé ; à défaut, l’interface affiche un lien d’exécution et relance les
   tâches `pending`. La construction est découpée par étapes bornées.

## Mise à jour de l’application via le gestionnaire

Si le dossier de l’application est masqué par une racine parente
(`allow_sensitive_roots=false`), basculez temporairement l’option à `true` par
FTP/panneau — `config/Configuration.php` est lui-même dans le dossier masqué.
Mettez à jour les fichiers, vérifiez avec `bin/wm config:check`, puis remettez
l’option à `false`. Faites une sauvegarde avant et testez une connexion après.

## Mise à jour

1. Faire une sauvegarde et vérifier son archive.
2. Remplacer le code **sans écraser** `config/` ni `var/`.
3. Conserver `config/Configuration.php`, `config/users.json` et
   `config/credentials/`.
4. `php bin/wm config:check`.
5. Tester une connexion et une sauvegarde avant de supprimer l’ancienne
   version.

Les migrations de schéma de configuration sont documentées dans
[`CHANGELOG.md`](CHANGELOG.md). L’application n’utilise pas de base de données
applicative.
