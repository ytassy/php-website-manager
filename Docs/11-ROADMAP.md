# 11 — Feuille de route par lots

## 1. Principe

Le projet est construit par lots fonctionnels, chacun livrable, testé et
documenté. Un lot ne commence que lorsque les décisions bloquantes qui le
concernent sont tranchées (voir
[`13-QUESTIONS-OUVERTES.md`](13-QUESTIONS-OUVERTES.md)).

Chaque lot suit la **Definition of Done** commune :

- code PHP conforme PSR-12, `strict_types`, PHPStan sans erreur ;
- tests unitaires et d'intégration du lot verts ;
- interface en français, états de chargement/erreur/vide ;
- aucune régression de sécurité (checklist du lot) ;
- documentation de conception mise à jour ;
- entrée dans `CHANGELOG.md` ;
- fonctionnement vérifié dans Docker ;
- aucune donnée personnelle ni secret dans le dépôt.

## 2. Vue synthétique

| Lot | Thème | Dépend de | Résultat visible |
| --- | --- | --- | --- |
| 0 | Conception | — | Dossier `Docs/` complet, décisions cadrées. |
| 1 | Socle, comptes, sessions, UI | 0 | Connexion, 2FA, coquille applicative, Docker. |
| 2 | Explorateur en lecture | 1 | Arborescence, listes, téléchargement, aperçu. |
| 3 | Opérations fichiers | 2 | CRUD, DnD, upload, permissions, favoris. |
| 4 | Éditeur et archives | 3 | Modale multi-onglets, ZIP/dézip. |
| 5 | Moteur de sauvegarde | 4 | Archives fichiers + base, CLI/URL, UI. |
| 6 | S3 et notifications | 5 | Upload vérifié, rétention, alertes. |
| 7 | Sources distantes | 5 | IMAP, Drive, Search Console. |
| 8 | Restauration | 5, 6 | Base progressive, fichiers, S3, assistant. |
| 9 | Durcissement et release | tous | v1.0.0 publiable. |

## 3. Lot 0 — Conception

**Objectif** : cadrer le périmètre, l'architecture, la sécurité, les formats et
les décisions.

**Livrables**

- `Docs/` complet et cohérent.
- Questions ouvertes listées avec recommandations.
- ADR initiales.
- Inventaire des dépendances et licences.
- Arborescence cible et conventions.

**Critères d'acceptation**

- [ ] Le périmètre et les non-objectifs sont explicites.
- [ ] Les flux de sauvegarde et de restauration sont décrits de bout en bout.
- [ ] Les formats d'archive, JSONL et SQL sont spécifiés.
- [ ] La sécurité des chemins, des sessions et des archives est traitée.
- [ ] La feuille de route est découpée en lots testables.
- [ ] Aucune décision majeure n'est laissée implicite.

## 4. Lot 1 — Socle, authentification, coquille UI

**Statut** : livré le 2026-12-13 (tests unitaires, HTTP et navigateur).

**Objectif** : disposer d'une application démarrable, sûre, avec comptes,
sessions, 2FA et interface de base.

**Livrables**

- Autoload Composer, `Context`, configuration DTO, validation.
- `public/index.php`, `api.php`, `runjobs.php` (squelette worker).
- Sessions privées, cookies, CSRF, en-têtes de sécurité, limitation de débit.
- Comptes `config/users.json`, CLI `user:create`, `user:password`,
  `config:check`.
- Connexion, 2FA e-mail (Symfony Mailer), déconnexion, changement de mot de
  passe, activation/désactivation 2FA.
- Coquille Vue (Router, Pinia, AppShell, système de modales, toasts).
- Docker dev : web, MariaDB, Mailpit, Node/Vite, scripts.
- Tests : auth, 2FA (Mailpit), CSRF, headers, permissions de fichiers.

**Critères d'acceptation**

- [ ] Un compte créé en CLI se connecte.
- [ ] La 2FA envoie un code, l'accepte une fois, refuse l'expiration et la
  rejouabilité.
- [ ] Un mot de passe erroné ne révèle pas l'existence du compte.
- [ ] Toute mutation sans CSRF est refusée.
- [ ] Les cookies et en-têtes sont conformes.
- [ ] `config:check` détecte les erreurs et permissions dangereuses.
- [ ] L'interface se charge en dev avec HMR et en build compilé.

**Risques**

- Support SMTP du mutualisé ; prévoir `mail()` en repli.
- Opcache/sessions sur certains hébergeurs ; documenter.

## 5. Lot 2 — Explorateur en lecture

**Statut** : livré le 2026-12-13 (lecture seule, aperçu, téléchargement).

**Objectif** : naviguer dans les racines en toute sécurité.

**Livrables**

- `PathResolver`, listage, arborescence paresseuse, fil d'Ariane.
- Grille/liste, tri, pagination, fichiers cachés.
- Téléchargement fichier, aperçu image, lecture texte.
- API `files.roots`, `files.tree`, `files.list`, `files.read`,
  `files.download`.
- Tests de traversée, lien symbolique, NUL, encodage, racine lecture seule.

**Critères d'acceptation**

- [ ] Aucune racine non configurée n'est accessible.
- [ ] Les chemins `../` et les liens sont refusés et audités.
- [ ] Un dossier de 5 000 entrées reste utilisable.
- [ ] L'arborescence ne charge que les nœuds dépliés.
- [ ] Le téléchargement ne fuit aucun chemin hors racine.

## 6. Lot 3 — Opérations fichiers

**Statut** : livré le 2026-12-13 (sélection, opérations, upload, favoris).

**Objectif** : rendre l'explorateur utilisable comme un gestionnaire de
fichiers.

**Livrables**

- Création fichier/dossier, renommage, copie/coupe/collage, déplacement,
  suppression, chmod.
- Upload simple/multiple, glisser-déposer, dossiers (selon navigateur).
- Menu contextuel, multi-sélection, raccourcis clavier.
- Favoris par utilisateur.
- Audit de toutes les mutations.
- Tests de conflit, collision, échec partiel, permissions, upload partiel.

**Critères d'acceptation**

- [ ] Toutes les opérations du tableau du document 05 fonctionnent.
- [ ] Une collision demande une décision, sans écrasement silencieux.
- [ ] Aucun fichier partiel après un échec.
- [ ] Un dossier non vide exige une confirmation renforcée.
- [ ] Les favoris survivent au redémarrage et sont propres à chaque compte.
- [ ] Les actions sont utilisables au clavier.

## 7. Lot 4 — Éditeur multi-onglets et archives

**Objectif** : éditer du code confortablement et manipuler des ZIP.

**Livrables**

- Modale plein écran, onglets multiples, CodeMirror 6, langages (dont Apache
  Conf), barre d'état, préférences.
- Ouverture depuis l'explorateur, `.htaccess`, fichiers sans extension.
- Détection binaire/UTF-8, taille maximale, fins de ligne.
- Enregistrement atomique, `base_hash`, conflit, fermeture protégée.
- Compresser en ZIP, extraire un ZIP, validation zip slip.
- Tests : conflit, dirty state, .htaccess, zip malveillant, fichier binaire.

**Critères d'acceptation**

- [ ] Plusieurs fichiers sont ouverts en onglets avec état modifié.
- [ ] `.htaccess` est coloré et enregistré correctement.
- [ ] Un conflit propose recharger/écraser/annuler.
- [ ] Fermer un onglet modifié demande confirmation.
- [ ] Un ZIP contenant `../` ou un lien est refusé.

## 8. Lot 5 — Moteur de sauvegarde

**Statut** : livré le 2026-12-13 (fichiers + MariaDB, archive AES, UI/CLI/URL).

**Objectif** : sauvegarder fichiers et bases, localement, avec archive
chiffrée et suivi.

**Livrables**

- Configuration des groupes et sources.
- Tâches, verrous, statuts, progression, journaux.
- Archive ZIP : manifeste, sidecar, chiffrement AES-256, vérification.
- Source `dir`, source `database` avec JSONL canonique, index de restauration
  et SQL dérivé.
- Rétention locale.
- URL/CLI en exécution directe (tous les groupes ou sélection), tâches UI,
  lien d'exécution à usage unique, bootstrap.
- UI : groupes, lancement, tâche en cours, historique, archives locales.
- Tests : tourniquet sauvegarde/lecture, chiffrement, JSONL/SQL, archive
  interrompue, traversée.

**Critères d'acceptation**

- [ ] Une sauvegarde fichiers + base produit une archive vérifiée.
- [ ] Le JSONL et le SQL décrivent le même instantané.
- [ ] L'archive est chiffrée, refusée avec une mauvaise clé.
- [ ] Une tâche interrompue ne laisse pas d'archive visible.
- [ ] Le CLI, l'URL et l'UI produisent le même résultat.
- [ ] Une URL sans groupe exécute tous les groupes ; `groups` exécute la
  sélection ; un groupe inconnu est refusé.
- [ ] Aucun secret dans les journaux.

## 9. Lot 6 — S3 et notifications

**Statut** : livré le 2026-12-13 (S3, sidecar, rétention, notifications).

**Objectif** : rendre les sauvegardes exploitables hors du serveur et
alertantes.

**Livrables**

- Abstraction S3 (disques, endpoint, path-style, SSE).
- Upload, vérification `HeadObject`, sidecar, rétention S3.
- MinIO dans Docker.
- Telegram, Discord, Slack, tests, messages succès/échec, échappement et
  troncature.
- UI : état S3, archives S3, test des connexions.
- Tests : upload, 403, coupure, rétention, notification.

**Critères d'acceptation**

- [ ] Une archive est déposée et vérifiée sur Scaleway/MinIO.
- [ ] La rétention ne supprime que les archives du projet.
- [ ] Une notification de succès et d'échec arrive, sans secret.
- [ ] Un échec de notification ne transforme pas une sauvegarde réussie en
  échec.
- [ ] Un échec S3 laisse l'archive locale utilisable.

## 10. Lot 7 — Sources distantes

**Statut** : livré le 2026-12-13 (IMAP, Drive, GSC, UI/avertissements).

**Objectif** : couvrir IMAP, Drive et Search Console.

**Livrables**

- Miroir IMAP incrémental (`.eml`, index, suppression serveur conservée).
- Drive : service account et OAuth, exports Docs/Sheets/Slides, miroir
  incrémental.
- Search Console : fenêtre, dimensions, pagination, CSV/JSONL.
- UI : état des sources, avertissements.
- Tests avec serveur IMAP de test, HTTP Google simulé, fixtures.

**Critères d'acceptation**

- [ ] Un nouveau message IMAP apparaît au prochain passage, sans retélécharger
  l'ancien.
- [ ] Un document Drive modifié est réexporté ; un document supprimé reste dans
  le miroir.
- [ ] GSC produit un CSV/JSONL cohérent sur la période.
- [ ] Les secrets Google restent hors docroot.
- [ ] Une source indisponible produit `partial`, pas une archive silencieusement
  incomplète.

## 11. Lot 8 — Restauration

**Statut** : livré le 2026-12-13 en mode local (base progressive, fichiers, sessions, UI/CLI) ; S3 hors v1.

**Objectif** : restaurer une base et des fichiers depuis l'UI, sans timeout.

**Livrables**

- Session de restauration minimale, phases, verrous, reprise.
- Restauration DB progressive : tables de travail, comptage, contraintes,
  objets, `DEFINER`.
- Sauvegarde de sécurité obligatoire.
- Restauration fichiers : overwrite, dossier alternatif, mapping des racines,
  validation zip.
- Téléchargement S3 par plages, reprise.
- Assistant UI, sessions actives, annulation.
- CLI `restore:db`, `restore:files`, `restore:resume`.
- Tests : round-trip, interruption entre lots, interruption de copie, mauvaise
  clé, archive partielle, traversée, reprise S3.

**Critères d'acceptation**

- [ ] Une base de démonstration revient à l'identique.
- [ ] Une interruption ne duplique aucune ligne.
- [ ] Aucune restauration sans sauvegarde de sécurité.
- [ ] Les fichiers restaurés respectent les permissions (sans setuid) et les
  dates.
- [ ] Un ZIP malveillant est refusé.
- [ ] L'annulation laisse un état explicite.

## 12. Lot 9 — Durcissement et publication

**Statut** : code livré le 2026-12-13 (journal, docs, CI, release) ; validation OVH/charge restante.

**Objectif** : rendre la v1 publiable et maintenable.

**Livrables**

- Audit de sécurité complet, checklist 03.
- Tests de charge sur listage, upload, sauvegarde, restauration.
- Journal/audit consultables, rétention.
- Documentation publique : `README`, `INSTALL`, `SECURITY`, `CONTRIBUTING`,
  `CHANGELOG`, captures d'écran.
- CI complète, PHPStan, audits de dépendances.
- Release GitHub avec vendor + assets, somme de contrôle.
- Installation testée sur un Apache/PHP 8.3 « propre » et sur un mutualisé
  type OVH.
- Revue des licences et des notices.

**Critères d'acceptation**

- [ ] Aucun test de sécurité en échec.
- [ ] Installation documentée reproductible.
- [ ] Aucun secret généré ou exemple réel dans le dépôt.
- [ ] La release s'installe sans Node ni Composer sur le serveur.
- [ ] Le CHANGELOG et la version sont cohérents.
- [ ] Le README public ne contient aucune note interne.

## 13. Ordre conseillé des prompts de développement

L'utilisateur pilote les lots. L'ordre conseillé est celui du tableau. Deux
lots peuvent être menés en parallèle s'ils ne partagent pas de fichiers :

- lot 2 et préparation du lot 5 (lecture de configuration / formats) ;
- lot 6 (S3/notifications) et lot 7 (sources) après le lot 5 ;
- lot 8 après stabilisation des formats d'archive.

Ne pas paralléliser l'éditeur (lot 4) et les opérations fichiers (lot 3) :
ils partagent le même modèle de sélection et de conflits.

## 14. Matrice de tests de release

| Scénario | Attendu |
| --- | --- |
| PHP 8.3 + MariaDB 10.6 | Fonctionnel. |
| PHP 8.4 + MariaDB 11.4 | Fonctionnel. |
| Chiffrement ZIP indisponible | Refus explicite, pas de repli non chiffré. |
| Sans `proc_open` | Lien d'exécution ou CLI ; pas de blocage silencieux. |
| Sans cron | URL, CLI et lien d'exécution fonctionnent seuls. |
| Base contenant MyISAM | Refus par défaut, option verrou. |
| Fichier de 3 Go | ZIP64 ou refus explicite. |
| 50 000 fichiers | Listage paginé, sauvegarde avec progression. |
| ZIP malveillant | Refus, audit. |
| Session expirée en pleine édition | Conflit/session, pas de perte silencieuse. |
| Coupure réseau pendant une restauration | Reprise sans doublon. |

## 15. Points de vigilance transverses

- **Toujours** tester les chemins avec des noms hostiles et des liens
  symboliques.
- **Toujours** vérifier une archive avant de l'utiliser.
- **Toujours** écrire les états de façon atomique.
- **Jamais** de secret dans une réponse, un log, une notification ou une URL
  (hors jeton d'exécution).
- **Jamais** d'action destructive sans sauvegarde de sécurité et confirmation.
- **Mesurer** la mémoire et la durée des sauvegardes avant d'ajouter des
  fonctionnalités.
- **Documenter** les limites de l'hébergement plutôt que de les masquer.
