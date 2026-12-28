# Télécharger les sauvegardes locales

Client PHP autonome pour copier les archives locales de PHP Website Manager
vers un NAS ou une autre machine. Il utilise l'API lecture seule
`backups.php`.

PHP 8.3+ est requis, ainsi que l'extension `curl`.

## Fichiers

| Fichier | Rôle |
| --- | --- |
| `get.php` | Point d'entrée : liste, télécharge et applique la rétention locale. |
| `lib.php` | Chargement de la configuration et fonctions communes. |
| `lib_api.php` | Appels HTTP à l'API de téléchargement. |
| `lib_store.php` | Vérifications locales et suppression roulante. |
| `lib_notify.php` | Notifications Telegram, Discord et Slack. |
| `conf.example.php` | Modèle de configuration à copier vers `conf.php`. |

## Côté serveur

1. Générer un jeton et son hash SHA-256 :

```bash
php -r "define('TOKEN', bin2hex(random_bytes(32))); echo TOKEN, PHP_EOL, hash('sha256', TOKEN), PHP_EOL;"
```

2. Ajouter le hash dans `config/Configuration.php` :

```php
'security' => [
    // …
    'backup_download_tokens' => [
        [
            'id' => 'synology',
            'hash' => '<hash SHA-256 affiché sur la seconde ligne>',
            'groups' => ['*'], // ou ['site-principal']
            'enabled' => true,
        ],
    ],
],
```

3. Conserver le jeton en clair (première ligne) pour `conf.php`.

La liste `backup_download_tokens` vide désactive l'API (`404`). Le jeton est
accepté dans `Authorization: Bearer <jeton>` ou dans `X-API-Token: <jeton>`.
Il n'est jamais accepté dans l'URL.

## Côté client

```bash
cp conf.example.php conf.php
chmod 600 conf.php
```

Renseigner `base_url` (avec le sous-dossier de l'application s'il existe) et
`token`, puis :

```bash
php get.php --dry-run              # affiche ce qui serait fait
php get.php                        # synchronise archives et métadonnées
php get.php --keep=30 --min-age-days=7
php get.php --config=/chemin/conf.php
```

Le script télécharge les archives ZIP et leurs fichiers `.meta.json` et
vérifie leur intégrité.

Les fichiers temporaires `.part` laissés par une exécution interrompue sont
supprimés au démarrage de la synchronisation suivante (hors `--dry-run`).
Seuls les fichiers de travail du script sont concernés.

## Suppression roulante

La suppression est **locale uniquement** ; elle ne supprime jamais rien sur le
serveur.

- `keep` (ou `--keep=N`) : conserve les N archives les plus récentes par
  groupe. `0` désactive toute suppression.
- `min_age_days` (ou `--min-age-days=J`) : aucune archive de moins de J jours
  n'est supprimée, même au-delà de `keep`. Valeur par défaut : 7 jours.

Une archive sortie de la rétention locale n'est pas retéléchargée, même si
elle est encore proposée par le serveur.

Seules les archives reconnues comme sauvegardes de l'application et munies d'un
fichier `.meta.json` valide sont considérées ; les fichiers inconnus sont
laissés en place. Les archives et leurs fichiers `.meta.json` sont supprimés
ensemble. Si un téléchargement échoue durant la synchronisation, la suppression
roulante est ignorée pour ce passage.

## Cron

Exemple de tâche Synology Task Scheduler ou cron :

```bash
/usr/local/bin/php /volume1/docker/php-website-manager/tools/download_backups/get.php \
  --keep=30 --min-age-days=7
```

Le code de sortie vaut `0` en cas de succès et `1` en cas d'erreur. Le jeton
n'est jamais affiché dans les journaux.

## Notifications

Le client peut signaler la fin de chaque synchronisation sur Telegram, Discord
et Slack : une confirmation si tout s'est bien passé, une alerte en cas
d'échec. Le bloc `notifications` de `conf.example.php` est prêt à remplir :

- Telegram : `enabled`, `bot_token`, `chat_id`, puis éventuellement
  `error_bot_token` et `error_chat_id` pour les échecs ;
- Discord : `enabled`, `webhook_url`, éventuellement `error_webhook_url` et
  `username` ;
- Slack : `enabled`, `webhook_url`, éventuellement `error_webhook_url`.

Un canal n'est envoyé que s'il est activé et complet. Les notifications ne
sont pas envoyées en mode `--dry-run`. Un échec d'envoi est signalé en erreur
mais n'annule pas la synchronisation.

Lors d'une mise à jour intégrée de l'application, les scripts du dossier sont
mis à jour mais `conf.php` et le dossier `backups/` sont conservés.

## HTTP Basic

Si le dossier public est protégé par HTTP Basic, renseigner `basic_auth` dans
`conf.php` (`'utilisateur:mot_de_passe'`). Le client envoie alors Basic dans
`Authorization` et le jeton dans `X-API-Token`.
