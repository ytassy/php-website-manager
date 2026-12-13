# 14 — Suivi du chantier

Ce document suit l'avancement réel du projet. Il est mis à jour à la fin de
chaque lot, avec les écarts constatés par rapport à la conception.

## 1. État courant

| Élément | Valeur |
| --- | --- |
| Phase | Conception |
| Version | 0.1 (conception) |
| Lots terminés | 0 (conception) |
| Lot en cours | Aucun ; validation des questions ouvertes |
| Prochain jalon | Lot 1 — socle, authentification, coquille UI |
| Date de mise à jour | 2026-12-13 |

## 2. Avancement par lot

| Lot | Statut | Notes |
| --- | --- | --- |
| 0 — Conception | Terminé | Documentation complète, décisions proposées, questions listées. |
| 1 — Socle, auth, UI | À faire | Décisions principales tranchées ; reste Q4, Q12, Q33. |
| 2 — Explorateur lecture | À faire | Dépend du lot 1. |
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
| 2026-12-13 | Sauvegarde par URL, CLI et interface ; exécution directe, sans horaire ni cron obligatoire. | ADR-008 |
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

Les autres ADR sont au statut « proposé » jusqu'à validation explicite.

## 4. Points bloquants

| Réf. | Sujet | Impact | Statut |
| --- | --- | --- | --- |
| Q1 | PHP et extensions | Choix de versions, chiffrement. | Tranché (PHP 8.3/8.4) |
| Q2 | MariaDB uniquement | Adaptateur base. | Tranché |
| Q3 | URL/CLI, lien d'exécution | Exécution des tâches. | Tranché |
| Q6 | Périmètre restauration | Lots 8. | Tranché (fichiers + base) |
| Q7 | Cible DB de restauration | Sécurité et UX. | En attente |
| Q10 | Gestion des comptes | Stockage et UI. | Tranché (users.json + UI) |
| Q13 | GSC fichier/base | Format de sortie. | Tranché (fichiers) |
| Q25 | Titularité du code | Réutilisation ou réimplémentation. | Tranché (réutilisation MIT) |
| Q35 | JSONL ou SQL pour l'UI | Algorithme de restauration. | Tranché (JSONL) |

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

## 6. Prochaines actions

1. Trancher les questions restantes qui concernent le lot 1 (Q4, Q12, Q33).
2. Mettre à jour les ADR concernées.
3. Initialiser le socle du lot 1 : Composer, arborescence, Docker, bootstrap,
   configuration, sessions.
4. Mettre en place la CI minimale (lint, tests unitaires, build front).
5. Ouvrir le lot 1 avec ses critères d'acceptation.

## 7. Règles de suivi

- Un lot n'est `Terminé` que lorsque ses critères d'acceptation et la
  Definition of Done sont satisfaits.
- Un écart de conception est documenté avant d'être intégré, pas après.
- Une dette technique est listée avec son impact et son lot de résolution.
- Aucun secret, identifiant réel ou donnée personnelle dans ce suivi.
- Ce document ne remplace pas les issues/PR du dépôt ; il en donne la vision
  synthétique.
