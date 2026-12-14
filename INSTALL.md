# Installation — PHP Website Manager

## Prérequis

- PHP **8.3 ou 8.4**.
- Apache avec `AllowOverride All` ou équivalent pour `public/.htaccess`.
- Extensions PHP : `json`, `mbstring`, `openssl`, `session`, `filter`,
  `curl`, `fileinfo`, `pdo`, `pdo_mysql`, `zip`.
- MariaDB uniquement si la source `database` est utilisée.
- Le dossier `vendor/` de la release contient les dépendances : **Composer et
  Node ne sont pas requis sur le serveur de production**.
- `public/assets/` est fourni dans la release.
- HTTPS obligatoire en production.

## Construire le paquet

Voir [`DEPLOYMENT.md`](DEPLOYMENT.md) pour le build local, le tag GitHub et
la mise à jour.

## Installation depuis une release

1. Décompresser la release hors de la racine web.
2. Faire pointer le VirtualHost vers le sous-dossier `public/` uniquement.
3. Créer `config/Configuration.php` à partir de
   `config/Configuration.sample.php`, puis renseigner les secrets. Le fichier
   `config/users.sample.json` montre un compte complet ; le mot de passe de
   l’exemple n’est pas communiqué. Utilisez plutôt `bin/wm user:create` (voir
   `config/users.README.md`).
4. Permissions :

```bash
chmod 700 config var
chmod 600 config/Configuration.php
chmod 700 var
```

5. Vérifier :

```bash
php bin/wm config:check
```

6. Créer le compte administrateur :

```bash
php bin/wm user:create --id=admin --email=admin@example.fr --name=Admin --two-factor
php bin/wm user:password --id=admin
```

7. Ouvrir `https://votre-domaine/manager/` (ou la racine si `base_path` est
   vide).

## Installation développement

Voir [`CONTRIBUTING.md`](CONTRIBUTING.md) et `docker/dev/start.sh`.

## Sous-dossier et discrétion

Il est recommandé d’installer l’application dans un sous-dossier non devinable,
par exemple `/manager-7f3c/`, et de le déclarer dans `app.base_path`. Le fichier
[`public/.htaccess`](public/.htaccess) contient des exemples commentés pour
protéger `index.php` et `api.php` par HTTP Basic et/ou restriction IP.

## Archives

`app.archive_dir` est configurable (chemin absolu, hors `public/`,
inscriptible). Un montage externe est accepté. Prévoir l’espace disque pour les
archives temporaires et finales.

## Tâches et cron

Aucun planificateur interne n’est fourni. Un cron externe peut appeler :

```bash
php public/runjobs.php --group=site-principal
# ou
curl "https://manager.example.fr/runjobs.php?token=...&groups=site-principal"
```

Sans `proc_open`, l’interface affiche un lien d’exécution à usage limité.

## Hébergement mutualisé

- Le worker utilise `max_execution_time` avec une marge de 20 s et des étapes de
  8 s ; si la valeur est absente ou `0`, le budget court reste appliqué.
- Les timeouts PHP-FPM/proxy de l’hébergeur peuvent être plus bas : garder
  `restore.step_seconds` prudent.
- Aucune restauration depuis S3 en v1.
- Les credentials S3/Google/IMAP restent hors de `public/`.
