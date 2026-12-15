# Documentation de conception — PHP Website Manager

Ce dossier rassemble la conception fonctionnelle et technique du projet
**PHP Website Manager** : gestionnaire de fichiers en ligne et gestionnaire de
sauvegardes pour sites web hébergés, sans framework PHP et sans base de données
applicative.

La documentation est rédigée en français, comme l'interface. Elle fait partie du
dépôt public (licence MIT) : elle ne doit contenir ni secret, ni information
personnelle, ni note de travail interne.

## État du document

| Élément | Valeur |
| --- | --- |
| Version | `app/Support/Version.php` |
| Statut | Voir la dernière release |
| Périmètre | Conception et développement par lots |
| Dernière mise à jour | 2026-12-15 |

Les décisions encore ouvertes sont regroupées dans
[`13-QUESTIONS-OUVERTES.md`](13-QUESTIONS-OUVERTES.md). Les décisions prises
sont consignées dans [`12-DECISIONS-ET-DEPENDANCES.md`](12-DECISIONS-ET-DEPENDANCES.md).

## Sommaire

| Document | Contenu |
| --- | --- |
| [`01-PROJET.md`](01-PROJET.md) | Objectifs, périmètre, non-objectifs, vocabulaire, principes. |
| [`02-ARCHITECTURE.md`](02-ARCHITECTURE.md) | Composants, arborescence, flux, état applicatif, conventions. |
| [`03-SECURITE.md`](03-SECURITE.md) | Modèle de menace, authentification, sessions, chemins, archives, API. |
| [`04-CONFIGURATION.md`](04-CONFIGURATION.md) | Fichier `Configuration.php`, comptes, groupes, exemple commenté. |
| [`05-GESTIONNAIRE-FICHIERS.md`](05-GESTIONNAIRE-FICHIERS.md) | Explorateur, opérations, éditeur multi-onglets, sécurité des chemins. |
| [`06-SAUVEGARDES.md`](06-SAUVEGARDES.md) | Moteur, format d'archive, SQL/JSONL, IMAP, Drive, GSC, S3, notifications, tâches. |
| [`07-RESTAURATION.md`](07-RESTAURATION.md) | Restauration progressive, sessions, sécurité, fichiers et base de données. |
| [`08-API.md`](08-API.md) | Contrats JSON, erreurs, CSRF, catalogue des actions, worker. |
| [`09-INTERFACE.md`](09-INTERFACE.md) | Écrans, navigation, éditeur, modales, états, accessibilité. |
| [`10-DEV-DOCKER.md`](10-DEV-DOCKER.md) | Environnement Docker, Vite, fixtures, tests, publication. |
| [`11-ROADMAP.md`](11-ROADMAP.md) | Lots de développement, critères d'acceptation, Definition of Done. |
| [`12-DECISIONS-ET-DEPENDANCES.md`](12-DECISIONS-ET-DEPENDANCES.md) | ADR et inventaire des dépendances/licences. |
| [`13-QUESTIONS-OUVERTES.md`](13-QUESTIONS-OUVERTES.md) | Points à trancher avant ou pendant les lots. |
| [`14-SUIVI.md`](14-SUIVI.md) | Avancement, décisions validées, blocages et prochaines actions. |
| [`15-BRANDISATION.md`](15-BRANDISATION.md) | Logo, icône, favicon, palette et règles d'usage. |
| [`16-MISES-A-JOUR.md`](16-MISES-A-JOUR.md) | Contrôle des releases, utilitaire autonome, SHA-256, suppressions et nettoyage. |

## Conventions

- **DOIT**, **NE DOIT PAS**, **DEVRAIT**, **PEUT** : niveaux d'exigence au sens
  de la RFC 2119.
- Les chemins sont relatifs à la racine du projet sauf mention contraire.
- Les exemples de configuration ne contiennent jamais de secret réel.
- Les identifiants techniques (actions API, clés de configuration, noms de
  fichiers) sont en anglais ; les libellés destinés à l'utilisateur sont en
  français.
- Les dates techniques sont en UTC (`ISO 8601`) ; l'affichage utilise le fuseau
  configuré, par défaut `Europe/Paris`.
- Un document de conception décrit une intention. Le code et les tests restent
  la référence d'exécution ; toute divergence doit être corrigée dans la
  documentation du lot concerné.

## Documents qui ne sont pas dans ce dossier

La documentation d'installation et d'utilisation destinée au public sera
publiée à la racine du dépôt (`README.md`, `INSTALL.md`, `SECURITY.md`,
`CONTRIBUTING.md`, `CHANGELOG.md`) au fil des lots. Ce dossier `Docs/` contient
la conception et le suivi du chantier.
