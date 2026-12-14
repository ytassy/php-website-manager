# Préparer et déployer un paquet

## Option 1 — release GitHub

Le workflow [`.github/workflows/release.yml`](.github/workflows/release.yml) se
déclenche sur un tag `v*`.

```bash
git add .
git commit -m "Release 0.9.1"
git tag -a v0.9.1 -m "PHP Website Manager 0.9.1"
git push origin main
git push origin v0.9.1
```

Le workflow produit :

```text
build/php-website-manager-0.9.1.zip
build/php-website-manager-0.9.1.zip.sha256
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
sha256sum -c build/php-website-manager-0.9.1.zip.sha256
unzip -l build/php-website-manager-0.9.1.zip | head
```

## Déploiement sur le serveur

1. Déposer et décompresser l’archive **hors de la racine web** :

```bash
mkdir -p /home/compte/manager
unzip php-website-manager-0.9.1.zip -d /home/compte/
```

2. Créer la configuration :

```bash
cd /home/compte/php-website-manager
cp config/Configuration.sample.php config/Configuration.php
chmod 700 config var
chmod 600 config/Configuration.php
chmod 600 config/Configuration.php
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

5. Créer le compte initial (le CLI génère `config/users.json` et son hash) :

```bash
php bin/wm user:create --id=admin --email=admin@example.fr --name=Admin --two-factor
php bin/wm user:password --id=admin
```

6. Ouvrir l’URL en HTTPS, activer la 2FA, protéger les points d’entrée
   (`index.php`, `api.php`, si possible `runjobs.php`) et mettre en place le
   cron éventuel.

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
