# 14 — Suivi du chantier

Ce document suit l'avancement réel du projet. Il est mis à jour à la fin de
chaque lot, avec les écarts constatés par rapport à la conception.

## 1. État courant

| Élément | Valeur |
| --- | --- |
| Phase | Développement |
| Version | 0.1.0 |
| Lots terminés | 0 (conception), 1 (socle, authentification, coquille UI) |
| Lot en cours | Aucun ; prochaine étape : lot 2 |
| Prochain jalon | Lot 2 — explorateur de fichiers en lecture |
| Date de mise à jour | 2026-12-13 |

## 2. Avancement par lot

| Lot | Statut | Notes |
| --- | --- | --- |
| 0 — Conception | Terminé | Documentation complète, décisions proposées, questions listées. |
| 1 — Socle, auth, UI | Terminé | Socle PHP, config `base_path`, Docker, sessions, CSRF, 2FA, Vue, comptes, tests. |
| 2 — Explorateur lecture | À faire | Prochain lot ; réutilise la coquille et l’API. |
| 3 — Opérations fichiers | À faire | Dépend du lot 2. |
| 4 — Éditeur et ZIP | À faire | Dépend du lot 3. |
| 5 — Moteur sauvegarde | À faire | Décisions principales tranchées ; dépend du lot 4. |
| 6 — S3 et notifications | À faire | Dépend du lot 5. |
| 7 — Sources distantes | À faire | Reste Q14, Q15. |
| 8 — Restauration | À faire | Reste Q7, Q8. |
| 9 — Durcissement et release | À faire | Dépend de tous les lots. |

Statuts : `À faire`, `En cours`, `Terminé`, `Reporté`, `Abandonné`.

## 3. Décisions validées

| Date | Décision | Référence |
| --- | --- | --- |
| 2026-12-13 | MIT, projet public, documentation sans note personnelle. | Cadrage initial |
| 2026-12-13 | PHP sans framework, Composer, Vue/Pinia/Router. | ADR-001, ADR-004 |
| 2026-12-13 | Aucune base applicative ; état en fichiers. | ADR-002 |
| 2026-12-13 | Archives ZIP chiffrées AES-256, une clé par groupe, registre en configuration. | ADR-007 |
| 2026-12-13 | Deux formats de base : JSONL et SQL. | ADR-006 |
| 2026-12-13 | Restauration progressive pilotée par l'UI. | ADR-009 |
| 2026-12-13 | Pas de partage, pas d'ouverture navigateur, pas de recherche. | ADR-017 |
| 2026-12-13 | PHP 8.3/8.4, MariaDB uniquement. | Q1, Q2 |
| 2026-12-13 | Sauvegarde URL/CLI directe, sans horaire ni cron obligatoire. | ADR-008 |
| 2026-12-13 | Restauration fichiers + base, en JSONL. | Q6, Q35 |
| 2026-12-13 | Comptes dans `users.json`, gérés par l'UI. | Q10 |
| 2026-12-13 | Search Console exportée en fichiers. | Q13 |
| 2026-12-13 | Code des échantillons réutilisable sous MIT. | Q25 |
| 2026-12-13 | Releases CI avec vendor et assets. | Q27 |
| 2026-12-13 | Une clé d'archive par groupe. | Q17 |
| 2026-12-13 | Sous-dossier `/manager` supporté par `app.base_path`. | Q4 |
| 2026-12-13 | Ports Docker de l’exemple : 8088, 3000, 8025, 1025, 3307. | Cadrage Docker |
| 2026-12-13 | Sessions fichiers, CSRF, Argon2id et 2FA e-mail. | ADR-002, ADR-004 |

Les autres ADR sont au statut « proposé » jusqu'à validation explicite.

## 4. Points bloquants

| Réf. | Sujet | Impact | Statut |
| --- | --- | --- | --- |
| Q1 | PHP et extensions | Choix de versions, chiffrement. | Tranché (PHP 8.3/8.4) |
| Q2 | MariaDB uniquement | Adaptateur base. | Tranché |
| Q3 | URL/CLI, lien d'exécution | Exécution des tâches. | Tranché |
| Q6 | Périmètre restauration | Lots 8. | Tranché (fichiers + base) |
| Q7 | Cible DB de restauration | Sécurité et UX. | En attente |
| Q8 | Mode de restauration des fichiers | Écrasement ou dossier alternatif. | En attente |
| Q10 | Gestion des comptes | Stockage et UI. | Tranché (users.json + UI) |
| Q13 | GSC fichier/base | Format de sortie. | Tranché (fichiers) |
| Q25 | Titularité du code | Réutilisation ou réimplémentation. | Tranché (réutilisation MIT) |
| Q35 | JSONL ou SQL pour l'UI | Algorithme de restauration. | Tranché (JSONL) |
| Q4 | Apache et sous-dossier | Routage et assets. | Tranché (base_path) |

Tant qu'un point est en attente, la recommandation de
[`13-QUESTIONS-OUVERTES.md`](13-QUESTIONS-OUVERTES.md) sert d'hypothèse de
travail et est signalée dans les commits/PR du lot.

## 5. Écarts et adaptations

| Date | Écart | Raison | Conséquence |
| --- | --- | --- | --- |
| 2026-12-13 | Index de restauration ajouté au format JSONL. | Éviter de parcourir tout le JSONL à chaque étape. | Petit fichier dérivé, vérifié par SHA-256. |
| 2026-12-13 | Sidecar HMAC. | Détecter une substitution malveillante, pas seulement une corruption. | Clé `backups.integrity_key` à protéger. |
| 2026-12-13 | Ressources graphiques reçues et spécifiées. | Logo, icône applicative et favicon fournis dans `Docs/ressources/`. | `Docs/15-BRANDISATION.md` ; licence des assets à trancher (Q36). |
| 2026-12-13 | Tables de travail pour la restauration. | Reprise sans doublon et sans rejeu complet. | Espace disque temporaire doublé par table. |

## 6. Lot 1 livré

- Composer, autoload PSR-4, configuration typée et validée, `app.base_path`.
- Fichiers d’état privés : sessions, logs, audit, limites de débit.
- Comptes `config/users.json`, CLI `bin/wm`, gestion UI des comptes.
- Connexion, 2FA e-mail, déconnexion, mot de passe, profil, activation 2FA.
- CSRF, cookies, en-têtes de sécurité, limitation de débit, audit.
- Coquille Vue/Pinia/Router, modales, toasts, pages Connexion, 2FA, Accueil,
  Compte, Utilisateurs, 404.
- Identité visuelle : logo, icône, favicons et palette.
- Docker : PHP 8.4/Apache, MariaDB 11.4, Mailpit, Vite, scripts.
- CI GitHub Actions (PHP 8.3/8.4, build front).
- Tests : 19 tests unitaires, test HTTP de fumée, parcours Playwright.

Commandes vérifiées :

```bash
./docker/dev/start.sh
./docker/dev/test.sh
./docker/dev/php.sh bin/wm config:check
./docker/dev/php.sh bin/wm user:list
```

Vérifié dans Docker : `http://localhost:8088/manager/`, Vite `:3000`,
Mailpit `:8025`, MariaDB `:3307`. Parcours navigateur Playwright : connexion,
2FA, tableau de bord, compte et gestion des utilisateurs, sans erreur console.

Points à surveiller pour le lot 2 : listage paginé, résolution de chemins,
arborescence paresseuse, téléchargements et CSP sur les aperçus.

## 7. Prochaines actions

1. Démarrer le lot 2 : explorateur en lecture seule.
2. Trancher Q12 (SMTP/mail) et Q33 (proxy) avant la mise en production.
3. Conserver Q7, Q8, Q14, Q15, Q36 pour les lots concernés.
4. Ajouter les tests d’intégration Docker à la CI si les services externes
   deviennent nécessaires.

## 8. Règles de suivi

- Un lot n'est `Terminé` que lorsque ses critères d'acceptation et la
  Definition of Done sont satisfaits.
- Un écart de conception est documenté avant d'être intégré, pas après.
- Une dette technique est listée avec son impact et son lot de résolution.
- Aucun secret, identifiant réel ou donnée personnelle dans ce suivi.
- Ce document ne remplace pas les issues/PR du dépôt ; il en donne la vision
  synthétique.
