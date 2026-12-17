# Contribuer

## Développement

```bash
./docker/dev/start.sh
```

- Application : <http://localhost:8088/manager/>
- Vite : <http://localhost:3000>
- Mailpit : <http://localhost:8025>
- MariaDB : `127.0.0.1:3307`

Les secrets de développement sont générés dans `docker/dev/.env` (ignoré).

## Vérifications avant PR

`app.dev=true` affiche les warnings PHP dans le navigateur ; ne jamais
l’activer en production. PHPUnit échoue sur les dépréciations.

```bash
composer check                 # PHPUnit + PHPStan
npm run build                  # assets Vite
composer audit
npm audit --omit=dev
php bin/wm config:check
```

## Style

- PHP 8.3 à 8.6, `declare(strict_types=1)`, PSR-4 `WebsiteManager\`.
- Pas de framework PHP ; les dépendances sont ciblées.
- Interface en français, libellés sans jargon interne (« lot »).
- Aucun secret, identifiant réel ou chemin personnel dans le code, les tests,
  les exemples ou les captures.
- Les opérations de fichiers doivent rester confinées aux racines configurées et
  ne jamais suivre un lien symbolique.

## Tests

- Tests unitaires : `vendor/bin/phpunit`.
- Analyse statique : `vendor/bin/phpstan analyse`.
- Tests navigateur locaux dans `.e2e` (non versionnés).
