# 14 — Suivi du chantier

Ce document suit l'avancement réel du projet. Il est mis à jour à la fin de
chaque lot, avec les écarts constatés par rapport à la conception.

## 1. État courant

| Élément | Valeur |
| --- | --- |
| Phase | Développement |
| Version | Voir `app/Support/Version.php` |
| Lots terminés | 0 à 10 |
| Lot en cours | Aucun ; test réel de la mise à jour et validation charge/OVH |
| Prochain jalon | Release 1.0 après validation OVH et charge |
| Date de mise à jour | 2026-12-28 |

## 2. Avancement par lot

| Lot | Statut | Notes |
| --- | --- | --- |
| 0 — Conception | Terminé | Documentation complète, décisions proposées, questions listées. |
| 1 — Socle, auth, UI | Terminé | Socle PHP, config `base_path`, Docker, sessions, CSRF, 2FA, Vue, comptes, tests. |
| 2 — Explorateur lecture | Terminé | API fichiers, arborescence, liste, aperçu, téléchargement, fixture de démonstration. |
| 3 — Opérations fichiers | Terminé | Création, renommage, copie/coupe/collage, suppression, permissions, upload progressif, favoris, DnD. |
| 4 — Éditeur et ZIP | Terminé | Éditeur CodeMirror multi-onglets en fenêtre flottante, écriture atomique, ZIP/dézip sécurisés. |
| 5 — Moteur sauvegarde | Terminé | Groupes, sources fichiers/base, archive AES, manifeste, sidecar, tâches, URL/CLI, UI, rétention. |
| 6 — S3 et notifications | Terminé | Upload S3, sidecar, rétention, tests, canaux Telegram/Discord/Slack. |
| 7 — Sources distantes | Terminé | IMAP, Drive, Search Console, miroirs et UI des sources. |
| 8 — Restauration | Terminé (local) | Fichiers, base progressive avec budget de temps, sessions, UI/CLI, sécurité. S3 hors v1. |
| 9 — Durcissement et release | Terminé (code) | Journal/audit, docs publiques, CI, release ; validation OVH/charge restante. |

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
| 2026-12-13 | PHP 8.3 à 8.6, MariaDB uniquement. | Q1, Q2 |
| 2026-12-13 | Sauvegarde URL/CLI directe, sans horaire ni cron obligatoire. | ADR-008 |
| 2026-12-14 | Loopback signé, reprise des tâches `pending`, construction par étapes bornées. | ADR-008 |
| 2026-12-13 | Restauration fichiers + base, en JSONL. | Q6, Q35 |
| 2026-12-13 | Comptes dans `users.json`, gérés par l'UI. | Q10 |
| 2026-12-13 | Search Console exportée en fichiers. | Q13 |
| 2026-12-13 | Code des échantillons réutilisable sous MIT. | Q25 |
| 2026-12-13 | Releases CI avec vendor et assets. | Q27 |
| 2026-12-13 | Une clé d'archive par groupe. | Q17 |
| 2026-12-13 | Sous-dossier `/manager` supporté par `app.base_path`. | Q4 |
| 2026-12-13 | Ports Docker de l’exemple : 8088, 3000, 8025, 1025, 3307. | Cadrage Docker |
| 2026-12-28 | Ports Docker de développement décalés à partir de 9000 : application 9000, Vite 9001, Mailpit 9002, SMTP 9003, MariaDB 9004, LocalStack 9005. | Environnement local |
| 2026-12-28 | Téléchargement des sauvegardes locales par API lecture seule à jeton haché (portée groupes) et client PHP autonome avec rétention locale. | Sauvegardes |
| 2026-12-13 | Sessions fichiers, CSRF, Argon2id et 2FA e-mail. | ADR-002, ADR-004 |
| 2026-12-17 | 2FA Telegram par code ou validation de numéro, webhook facultatif et repli polling. | Q34 |
| 2026-12-17 | Challenges 2FA liés à `auth_version` et à la destination, liens d’appairage révoqués, app_key d’exemple refusée, worker de sauvegarde durci. | Audit sécurité |
| 2026-12-13 | Upload tous types, limites de l’hébergement uniquement, progression par fichier. | Q20 |
| 2026-12-13 | Suppression définitive avec confirmation, sans corbeille. | Q22 |
| 2026-12-13 | Presse-papiers interne copier/couper/coller. | Q3 lot 3 |
| 2026-12-13 | Fichiers cachés affichés par défaut ; 1 000 par page avec « Tout afficher ». | Q20 |
| 2026-12-13 | Éditeur CodeMirror en fenêtre flottante non bloquante, déplaçable et redimensionnable. | Q24 |

Les autres ADR sont au statut « proposé » jusqu'à validation explicite.

## 4. Points bloquants

| Réf. | Sujet | Impact | Statut |
| --- | --- | --- | --- |
| Q1 | PHP et extensions | Choix de versions, chiffrement. | Tranché (PHP 8.3 à 8.6) |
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
- Connexion, 2FA e-mail ou Telegram (code ou validation par numéro),
  déconnexion, mot de passe, profil, activation 2FA.
- CSRF, cookies, en-têtes de sécurité, limitation de débit, audit.
- Coquille Vue/Pinia/Router, modales, toasts, pages Connexion, 2FA, Accueil,
  Compte, Utilisateurs, 404.
- Identité visuelle : logo, icône, favicons et palette.
- Docker : PHP 8.4/Apache, MariaDB 11.4, Mailpit, Vite, scripts.
- CI GitHub Actions (PHP 8.3 à 8.6, build front).
- Tests : 41 tests unitaires / 124 assertions, test HTTP de fumée, parcours Playwright (connexion, fichiers, opérations, éditeur, ZIP, sauvegardes, services, restauration, journal). Aller-retour fichiers/base, sauvegarde de sécurité et collages avec conflits testés.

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

## 7. Lot 2 livré

- Configuration de racines `file_manager.roots`, validation stricte, chemins
  canoniques et refus des liens symboliques/traversées.
- API `files.roots`, `files.tree`, `files.list`, `files.read` et
  `files.download`.
- Explorateur Vue : arborescence paresseuse, grille/liste, fil d’Ariane,
  fichiers cachés, tri, pagination, aperçu texte/image et téléchargement.
- Fixture `docker/dev/fixtures/site` pour les essais locaux.
- Tests de sécurité de chemins et parcours navigateur (aperçu, cachés,
  téléchargement), sans erreur console.
- Footer relié au dépôt GitHub ; surfaces de formulaire et tableaux blancs.

## 8. Lot 3 livré

- Sélection façon explorateur Windows : clic simple = sélection, double-clic =
  ouverture ; Ctrl/Cmd et Shift pour la sélection multiple ; sélection
  rectangulaire par clic-glissé sur le fond.
- Barre de sélection permanente, hauteur fixe, sans décalage du contenu.
- Création de fichiers/dossiers, renommage, copie/coupe/collage, déplacement,
  suppression définitive avec confirmation, permissions (chmod).
- Upload de tous types, sans limite applicative, avec modale de file d’attente
  et progression par fichier ; dépôt de fichiers et de dossiers.
- Glisser-déposer interne (fichiers vers dossier, arborescence, fil d’Ariane),
  avec blocage total si la cible est un dossier sélectionné ou son contenu.
- Favoris personnels pour fichiers et dossiers.
- Fichiers cachés affichés par défaut ; grille compacte ; navigateur de
  fichiers pleine largeur et pleine hauteur avec défilement interne.
- Tests E2E : sélection, double-clic, création, renommage, chmod, upload,
  copie/collage, favori et suppression.

## 9. Lot 4 livré

- Éditeur CodeMirror multi-onglets dans une **fenêtre flottante non
  bloquante**, déplaçable, redimensionnable, agrandissable et fermable ;
  double-clic d’un fichier texte = éditeur, binaire/image = aperçu.
- Ouverture depuis l’aperçu ou depuis une sélection multiple ; sauvegarde
  atomique avec `base_hash`, détection de conflit, fins de ligne LF/CRLF,
  langage détecté, recherche et retour à la ligne.
- ZIP : compression deflate, **chiffrement AES-256 avec mot de passe**, extraction **ici** ou **dans un sous-dossier**,
  protection zip-slip, refus des liens symboliques, limites d’entrées et de
  taille.
- Correction : l’écriture d’un fichier ne modifie plus les permissions du
  dossier parent.
- Tests E2E : ouverture, édition, sauvegarde, déplacement/redimensionnement de
  la fenêtre, compression et extraction.

## 10. Lot 5 livré

- Configuration des groupes et sources `dir` et `database`, validation et
  limites.
- Tâches JSON, verrous globaux/par groupe, heartbeat, statuts et journaux.
- Archive ZIP AES-256 avec manifeste, sidecar HMAC, vérification SHA-256 et
  publication atomique.
- Source fichiers (exclusions, liens ignorés, dossiers vides) et source MariaDB
  (JSONL, SQL dérivé, index de restauration, informations).
- Rétention locale, exécution CLI, URL à jeton et lancement depuis l’UI.
- Page **Sauvegardes** : groupes, lancement, tâche en cours, historique,
  archives locales et téléchargement.
- Tests : base SQL importable, archive chiffrée, rejet d’un mauvais mot de
  passe, parcours UI, téléchargement.

## 11. Lot 6 livré

- Disques S3 configurables (endpoint, région, bucket, préfixe, path-style,
  SSE, identifiants).
- Upload de l’archive et du sidecar après publication locale, vérification
  HeadObject/taille/métadonnées, rétention S3.
- Liste des archives S3 et test de connexion.
- Notifications Telegram, Discord et Slack, activation par groupe, test
  manuel, timeouts, troncature, sans impact sur le statut de sauvegarde.
- Page Services : état S3, test de connexion, liste des archives S3, canaux
  de notification.
- LocalStack S3 disponible dans le profil Docker `s3` (MinIO n’est plus publié sur Docker Hub).
- Tests S3 avec serveur simulé ; notifications non configurées par défaut.

## 12. Lot 7 livré

- Source IMAP incrémentale : miroir `.eml`, index UIDVALIDITY/UID, conservation
  des messages supprimés.
- Source Google Drive : compte de service ou OAuth, exports Docs/Sheets/Slides,
  miroir incrémental, fichiers supprimés conservés.
- Source Search Console : fenêtre, dimensions, pagination, CSV/JSONL et résumé.
- UI : types de sources et avertissements dans les tâches.
- Les sources distantes indisponibles produisent une sauvegarde partielle.

## 13. Lot 8 livré

- Sessions de restauration JSON, phases, verrous et reprise.
- Restauration fichiers : écrasement atomique, dossier alternatif, contrôle
  zip-slip, permissions et dates.
- Restauration base progressive depuis le JSONL : reprise table par table,
  budget de temps (`max_execution_time` moins marge), comptage cible.
- Sauvegarde de sécurité obligatoire (archive du groupe de moins de 24 h).
- Assistant `/restore`, sessions actives et annulation.
- CLI `restore:files`, `restore:db`, `restore:resume`, `restore:list`.
- Aller-retour fichiers + base vérifié.

## 14. Lot 9 livré (code)

- Journal applicatif et audit consultables dans `/system`, purge CLI/UI.
- Documentation publique : INSTALL, SECURITY, CONTRIBUTING, README.
- CI PHP 8.3 à 8.6 + frontend, audits Composer/npm.
- Workflow de release et script de construction vendor + assets + checksum.
- Audit des dépendances : aucune vulnérabilité signalée.
- Validation restante : charge réelle et installation OVH/Apache propre.

## 15. Règles de suivi

- Un lot n'est `Terminé` que lorsque ses critères d'acceptation et la
  Definition of Done sont satisfaits.
- Un écart de conception est documenté avant d'être intégré, pas après.
- Une dette technique est listée avec son impact et son lot de résolution.
- Aucun secret, identifiant réel ou donnée personnelle dans ce suivi.
- Ce document ne remplace pas les issues/PR du dépôt ; il en donne la vision
  synthétique.
