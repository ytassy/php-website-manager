# Comptes utilisateurs

Le fichier réel est `config/users.json` (permissions `0600`, jamais versionné).
Pour créer le premier compte, la méthode recommandée est le CLI :

```bash
php bin/wm user:create --id=admin --email=admin@example.fr --name=Admin --two-factor
php bin/wm user:password --id=admin
```

`config/users.sample.json` montre la structure complète d’un compte. Le hash
qu’il contient est celui d’un mot de passe aléatoire non communiqué : il sert
uniquement d’exemple de format. Si vous copiez ce fichier, réinitialisez le mot
de passe avec `php bin/wm user:password --id=admin`.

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
