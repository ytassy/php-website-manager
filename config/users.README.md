# Comptes utilisateurs

Le fichier réel est `config/users.json` (permissions `0600`, jamais versionné,
jamais dans `public/`).
Avec accès console, la méthode recommandée est le CLI :

```bash
php bin/wm user:create --id=admin --email=admin@example.fr --name=Admin --two-factor
php bin/wm user:password --id=admin
```

Sans accès console (mutualisé), créez `config/users.json` manuellement sur
votre poste, générez le hash avec PHP local, puis envoyez le fichier par FTP.
Appliquez `0600` si `chmod` est disponible ; sinon utilisez le panneau ou le FTP
avec la valeur la plus stricte possible. Le fichier doit rester hors de
`public/`. Voir `INSTALL.md`, section « Comptes et config/users.json ».

`config/users.sample.json` montre la structure complète d’un compte. Le hash
qu’il contient est celui d’un mot de passe aléatoire non communiqué : il sert
uniquement d’exemple de format. Si vous copiez ce fichier, réinitialisez le mot
de passe avec `php bin/wm user:password --id=admin`.

Structure d’un compte dans le tableau `users` :

```json
{
    "id": "admin",
    "email": "admin@example.fr",
    "display_name": "Administrateur",
    "password_hash": "<hash Argon2id généré>",
    "two_factor": true,
    "mfa_method": "email",
    "telegram_chat_id": null,
    "telegram_username": null,
    "telegram_linked_at": null,
    "active": true,
    "must_change_password": false,
    "auth_version": 1,
    "created_at": "2026-12-14T00:00:00+00:00",
    "updated_at": "2026-12-14T00:00:00+00:00"
}
```

Le fichier complet doit contenir `{"schema": 1, "users": [ ... ]}`.

- `mfa_method` : `email` (défaut), `telegram_code` ou `telegram_number`.
  Absent, il vaut `email` ; les anciens fichiers restent donc valides.
- `telegram_chat_id` : identifiant du chat privé associé au compte, rempli
  automatiquement par le bot lors de l’appairage. Obligatoire pour les deux
  méthodes Telegram.
- `telegram_username` / `telegram_linked_at` : informations d’affichage et
  date d’association. Modifiables par le CLI :

```bash
php bin/wm user:2fa --id=admin --enable --method=telegram_number --chat-id=123456789
php bin/wm user:2fa --id=admin --disable
php bin/wm user:2fa --id=admin --unlink-telegram
```

La méthode Telegram n’est proposée que si `security.two_factor.telegram` est
activé et configuré. Voir `Docs/04-CONFIGURATION.md`.


## Générer un hash Argon2id manuellement

Pour comprendre le format ou générer un hash sans passer par le CLI :

```bash
php -r "echo password_hash(rtrim(fgets(STDIN)), PASSWORD_ARGON2ID), PHP_EOL;"
```

Saisir le mot de passe puis Entrée. Cette syntaxe à guillemets doubles
fonctionne sous `cmd.exe`, PowerShell et Bash. Le hash affiché peut être placé
dans `password_hash` ; la méthode recommandée reste `bin/wm user:create` ou
`bin/wm user:password`, qui vérifient la politique et les permissions.

Ne déployez jamais un `users.json` de démonstration tel quel.
