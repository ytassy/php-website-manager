# Changelog

Toutes les évolutions notables du projet sont consignées ici.
Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le
projet utilise un versionnement sémantique.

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
