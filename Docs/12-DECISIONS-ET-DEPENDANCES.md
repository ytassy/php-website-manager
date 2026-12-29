# 12 — Décisions et dépendances

## 1. Décisions d'architecture (ADR)

Chaque décision est numérotée, avec son contexte, sa décision, ses conséquences
et son statut. Une décision « Acceptée » peut être révisée par une nouvelle
ADR qui la remplace explicitement.

---

### ADR-001 — PHP sans framework, autoload Composer

**Statut** : proposé.

**Contexte** : le projet doit rester léger, lisible et installable sur un
hébergement mutualisé. Un framework complet ajoute une courbe
d'apprentissage, des dépendances et un cycle de vie propres.

**Décision** : PHP 8.3+ avec `declare(strict_types=1)`, PSR-4 `WebsiteManager\`
vers `app/`, PSR-12. Petites classes de domaine, `Context` explicite, pas de
conteneur d'injection. Composer uniquement pour les bibliothèques externes et
l'autoload.

**Conséquences** : code applicatif explicite ; plus de discipline sur les
frontières et les tests ; pas de génération de code ; pas de migrations.

---

### ADR-002 — Aucune base de données applicative

**Statut** : proposé.

**Contexte** : exigence explicite, et simplicité d'installation sur mutualisé.

**Décision** : configuration et comptes en fichiers, état d'exécution en
JSON/JSONL sous `var/`, sessions PHP en fichiers. Écritures atomiques,
verrous `flock`, validation stricte, permissions `0600`/`0700`.

**Conséquences** : pas de requêtes SQL pour l'état ; sauvegarde de l'état par
simple copie ; limites de concurrence et de volume à documenter ; pas de
transactions multi-fichiers.

---

### ADR-003 — Configuration en tableau PHP, comptes séparés

**Statut** : proposé.

**Contexte** : `Configuration.php` est demandé ; réécrire un fichier commenté
depuis l'UI est fragile.

**Décision** : `config/Configuration.php` retourne un tableau, hors docroot,
`0600`, non versionné. Les comptes sont dans `config/users.json`, gérés par
l'application et le CLI. Les credentials Google sont dans
`config/credentials/`.

**Conséquences** : configuration lisible et validable ; pas d'écriture de
masse dans le fichier principal ; deux sources de configuration à documenter.

---

### ADR-004 — UI Vue 3, Pinia, Router, Vite, Bootstrap 5

**Statut** : proposé.

**Contexte** : exigence UI ; l'échantillon RIA fournit une base éprouvée.

**Décision** : Vue 3, Pinia, Vue Router en history mode, Vite, Bootstrap 5
(CSS), Bootstrap Icons. Composants interactifs maison (modales, menus,
toasts). Build statique dans `public/assets`, manifeste Vite. Aucun CDN.

**Conséquences** : HMR en dev ; release sans Node ; CSP plus simple ; pas de
SSR ; attention à l'accessibilité des composants maison.

---

### ADR-005 — Dumper de base maison, sans dépendance GPL

**Statut** : proposé.

**Contexte** : `druidfi/mysqldump-php` est GPL-3.0, incompatible avec la
publication MIT souhaitée, et le format JSONL de l'échantillon n'existe pas
dans cette bibliothèque.

**Décision** : écrire un dumper PDO maison, inspiré des garanties de
l'échantillon (instantané cohérent, privilèges, objets, encodage), sans copier
de code GPL. Produire le JSONL canonique et l'export SQL dérivé.

**Conséquences** : maîtrise du format et de la restauration ; charge de test
plus élevée (MariaDB, objets, encodages) ; aucune contamination de
licence.

---

### ADR-006 — Deux formats de base dans l'archive

**Statut** : proposé.

**Contexte** : besoin d'un export SQL classique et d'une restauration
progressive.

**Décision** : chaque source `database` contient `database.jsonl` (canonique,
avec index de restauration) et `database.sql` (dérivé du même instantané).
L'application restaure le JSONL ; le SQL sert aux outils externes.

**Conséquences** : archive plus volumineuse (environ 2× les données) ;
cohérence garantie par une génération unique ; SQL non adapté à la reprise
intégrée.

---

### ADR-007 — Chiffrement ZIP AES-256, une clé par groupe

**Statut** : accepté.

**Contexte** : exigence d'archives chiffrées, clé en configuration, et choix
d'une isolation par groupe.

**Décision** : l'archive ZIP est construite sans chiffrement (déflate) puis
enveloppée dans un ZIP externe à une seule entrée (`archive.zip`) chiffrée en
`EM_AES_256` : une seule dérivation de clé par sauvegarde, coût linéaire et
compatible 7-Zip. Registre global des clés dans `backups.encryption.keys` ;
chaque groupe désigne sa clé courante via `encryption_key`. Le `key_id` est
inscrit dans le sidecar non chiffré de l'archive. Les anciennes clés restent
dans le registre pour la restauration. Si la capacité AES-256 manque : échec
de la sauvegarde, jamais de repli ZipCrypto.

**Conséquences** : compromission d'une clé limitée aux archives d'un groupe ;
rotation par groupe ; le registre doit être sauvegardé et protégé ; les noms
d'entrées ne sont plus visibles avant déchiffrement (l'enveloppe ne contient
qu'une entrée). Le téléchargement reste un ZIP à extraire puis ouvrir avec
7-Zip ou l'outil de restauration.

### ADR-008 — Exécution par URL/CLI et tâches UI sans planificateur

**Statut** : accepté.

**Contexte** : une sauvegarde peut dépasser les timeouts HTTP ; le cron des
hébergements mutualisés n'est pas fiable ; l'appel URL doit pouvoir lancer une
sauvegarde immédiatement, avec une option de groupe comme dans l'ancien projet.

**Décision** :

- `runjobs.php` exécute directement les groupes demandés (tous par défaut,
  `group`/`groups` pour une sélection) en URL ou en CLI ;
- aucun horaire n'est configuré dans l'application ; un cron externe est
  facultatif ;
- l'interface crée une tâche, tente un déclenchement CLI détaché puis loopback,
  et propose sinon un lien d'exécution signé (15 minutes) ;
- un seul worker à la fois par défaut.

**Conséquences** : l'URL et le CLI sont simples et immédiats ; l'UI reste
utilisable même sans cron ; un hébergement très restrictif peut exiger
l'ouverture manuelle du lien. Les tâches UI et les exécutions directes partagent
le même moteur et les mêmes verrous.

### ADR-009 — Restauration DB progressive avec tables de travail

**Statut** : proposé.

**Contexte** : éviter les timeouts et permettre une reprise sans doublon.

**Décision** : session JSON minimale ; restauration par phases ; une table de
travail par table cible ; comptage des lignes pour reprendre ; copie finale en
une instruction ; contraintes et objets différés.

**Conséquences** : espace disque temporaire doublé pour la table en cours ;
reprise robuste ; pas de restauration atomique globale (limite MariaDB).

---

### ADR-010 — Restauration de fichiers en place avec sauvegarde obligatoire

**Statut** : proposé.

**Contexte** : un gestionnaire de sauvegarde doit restaurer un site, pas
seulement extraire une archive.

**Décision** : mode `overwrite` par défaut, `alternate` pour inspection,
`mirror` en phase 2. Sauvegarde de sécurité obligatoire pour toute écriture
dans une racine. Permissions masquées, liens refusés.

**Conséquences** : action destructive encadrée ; pas de retour arrière
automatique fichier par fichier ; l'archive de sécurité est la référence.

---

### ADR-011 — S3 via AWS SDK, compatible endpoints

**Statut** : proposé.

**Contexte** : Scaleway, OVH, MinIO et AWS doivent fonctionner.

**Décision** : `aws/aws-sdk-php`, disques nommés, endpoint, région,
`path_style` configurable, métadonnées et sidecar, rétention ciblée.

**Conséquences** : dépendance Apache-2.0 ; configuration par disque ; tests
MinIO ; upload multipart géré par la tâche (parties reprises et progression
visible), au-dessus de `multipart_threshold`.

---

### ADR-012 — Search Console exportée dans l'archive, pas en base

**Statut** : proposé, à confirmer.

**Contexte** : l'ancien projet insérait les données GSC dans une table du site.
Le nouveau projet n'a pas de base applicative et ne doit pas modifier la base
d'un site par effet de bord.

**Décision** : écrire des CSV/JSONL dans l'archive, sans insertion en base.

**Conséquences** : données exploitables dans un tableur ou un pipeline ;
pas de table `gsc_keywords` automatique ; une option d'insertion en base
pourrait être ajoutée plus tard, désactivée par défaut.

---

### ADR-013 — Racines éditables explicites, aucun chemin absolu en API

**Statut** : accepté.

**Contexte** : un gestionnaire de fichiers est la surface la plus dangereuse.

**Décision** : identifiants de racines dans la configuration, chemins relatifs
en API, résolution canonique, refus des liens et des traversées, vérification
d'inode.

**Conséquences** : configuration obligatoire des racines ; pas d'accès
arbitraire au serveur ; erreurs explicites si une racine est mal configurée.

---

### ADR-014 — Routage history et coquille PHP

**Statut** : proposé.

**Contexte** : URLs lisibles et compatibilité Apache.

**Décision** : Vue Router en `history`, `.htaccess` de repli vers `index.php`,
routes PHP dédiées pour l'API et le worker. Documenter Nginx en alternative.

**Conséquences** : dépend de `mod_rewrite` ; un hébergement sans réécriture
nécessite la variante documentée (hash) ou une configuration serveur.

---

### ADR-015 — Releases avec vendor et assets compilés

**Statut** : proposé.

**Contexte** : un mutualisé n'a ni Node ni Composer.

**Décision** : le dépôt ne versionne ni `vendor/` ni `public/assets/` ; les
releases GitHub incluent les deux, construits en CI, avec licences et sommes de
contrôle.

**Conséquences** : installation simple ; reproductibilité par CI ; le
développement nécessite Docker/Composer/Node.

---

### ADR-016 — Journal d'audit et journaux de tâche JSONL

**Statut** : proposé.

**Contexte** : pas de base, besoin de traçabilité.

**Décision** : audit et journaux en JSONL append-only, rotation quotidienne,
rétention configurable, aucune donnée sensible.

**Conséquences** : consultation paginée ; pas de recherche plein texte
complexe ; purge à prévoir.

---

### ADR-017 — Pas de partage, pas d'ouverture navigateur, pas de recherche

**Statut** : accepté.

**Contexte** : choix explicite de périmètre.

**Décision** : ces fonctions ne sont pas développées ; l'interface ne les
affiche pas, même désactivées.

**Conséquences** : surface réduite ; les utilisateurs qui en ont besoin
utilisent un autre outil.

---

### ADR-018 — Mise à jour par utilitaire autonome

**Statut** : accepté.

**Contexte** : hébergement mutualisé sans Composer ni Node ; super
administrateurs ; pas de base applicative ; le code doit pouvoir être remplacé
sans perdre `config/`, `var/`, `.htaccess`, `.htpasswd` ni les fichiers ajoutés
dans `public/`.

**Décision** :

- contrôle de la version via `version.json` sur `raw.githubusercontent.com`
  (cache), l’API GitHub n’étant appelée qu’à la préparation, avec repli sur
  l’URL déterministe de l’archive et son `.sha256` ;
- pas de jeton dédié : URL `public/updater_<16 hex>/`, `POST` + contrôle
  d’origine + verrou, HTTP Basic recommandé ;
- SHA-256 attendu et calculé affichés avant application ; suppressions
  explicites dans `updater/removals.json` ;
- remplacement en bloc de `app/`, `bin/`, `Docs/`, `resources/`, `vendor/`,
  `updater/`, `public/assets/` et `public/brand/` ; préservation de
  `config/`, `var/`, `.htaccess`, `.htpasswd`, `.user.ini` et des fichiers
  ajoutés ; nouvelle version de `.htaccess` déposée dans `.htaccess.new` ;
- maintenance `var/maintenance`, dossiers `.old` de secours, reprise et
  nettoyage depuis le tableau de bord.

**Conséquences** : PHP doit pouvoir écrire dans le code de l’application ; la
première mise à jour depuis 0.9.6 est manuelle ; les releases ne sont pas
signées en v1 ; `.htaccess` personnalisé à fusionner manuellement après une
release qui le modifie.

---

## 2. Dépendances PHP

| Dépendance | Version | Licence | Usage | Remarque |
| --- | --- | --- | --- | --- |
| PHP | 8.3+ | PHP License | Runtime | Testé 8.3 à 8.6. |
| `ext-pdo`, `ext-pdo_mysql` | — | PHP License | Bases | Obligatoire. |
| `ext-zip` + libzip crypto | — | PHP License / libzip BSD | Archives AES | Capacité testée. |
| `ext-openssl` | — | PHP License | TLS, hachage | Obligatoire. |
| `ext-mbstring` | — | PHP License | Chaînes | Obligatoire. |
| `ext-curl` | — | PHP License | S3, notifications, Google | Obligatoire. |
| `ext-fileinfo` | — | PHP License | Types MIME | Recommandé. |
| `ext-intl` | — | PHP License | Dates, formats | Recommandé. |
| `ext-dom`, `ext-xml` | — | PHP License | Google/IMAP | Recommandé. |
| `aws/aws-sdk-php` | ^3 | Apache-2.0 | S3 | Compatible MIT. |
| `google/apiclient` | ^2 | Apache-2.0 | Drive, GSC | Nettoyage des services via script Composer. |
| `directorytree/imapengine` | ^1 | MIT | IMAP | Vérifié dans le lock de l'échantillon. |
| `symfony/mailer` | ^7 | MIT | SMTP, 2FA | Préféré à PHPMailer (LGPL). |
| `symfony/mime` | ^7 | MIT | Messages | Dépendance de Mailer. |
| `psr/log` | ^3 | MIT | Journalisation | Interfaces. |
| `phpunit/phpunit` | ^11 | BSD-3-Clause | Tests | Dev. |
| `phpstan/phpstan` | ^2 | MIT | Analyse statique | Dev. |

Aucune dépendance GPL/AGPL n'est acceptée. `druidfi/mysqldump-php` (GPL-3.0)
est explicitement écarté. PHPMailer (LGPL-2.1) est évité au profit de
`symfony/mailer` (MIT) pour rester simple sur le plan des licences.

## 3. Dépendances front-end

| Dépendance | Licence | Usage |
| --- | --- | --- |
| `vue` | MIT | Framework UI. |
| `pinia` | MIT | Stores. |
| `vue-router` | MIT | Routage. |
| `vite` | MIT | Build et dev server. |
| `@vitejs/plugin-vue` | MIT | Compilation SFC. |
| `sass` | MIT | SCSS. |
| `bootstrap` | MIT | CSS. |
| `bootstrap-icons` | MIT | Icônes. |
| `codemirror`, `@codemirror/lang-*` | MIT | Éditeur : PHP, HTML, XML, CSS, Sass, JS/TS, JSON, Markdown, YAML, SQL. |
| `@codemirror/legacy-modes` | MIT | Mode Apache Conf pour `.htaccess`. |
| `sharp` | Apache-2.0 | Génération des favicons, icônes PWA et captures d’écran (dev/CI). |
| `playwright-core` | Apache-2.0 | Automatisation des captures d’écran du README (dev). |

Pas de jQuery, pas de Font Awesome, pas de CDN, pas de Google Fonts.

## 4. Composants repris de l'échantillon RIA

L'échantillon fournit des composants globaux (modale, mixins, `FileDnd`,
`CodeEditor`, arborescence de médias) et des conventions Vue/Pinia utiles.
La conception reprend les **idées** et les contrats d'interface, pas
nécessairement le code :

- pile de modales avec `Teleport`, focus, Échap ;
- store `ui` avec attente/message/question/input/toast ;
- arborescence récursive paresseuse avec DnD ;
- éditeur CodeMirror et barre d'état ;
- client API fetch avec gestion CSRF et erreurs.

**Condition** : confirmer que le code source de l'échantillon RIA peut être
publié sous MIT (voir questions ouvertes). À défaut, réimplémentation propre
avec les mêmes comportements.

## 5. Compatibilité des licences

- Le projet est distribué sous MIT ; les dépendances MIT, Apache-2.0 et
  BSD-3-Clause sont compatibles avec une distribution MIT, sous réserve de
  conserver leurs notices.
- Aucune dépendance copyleft forte (GPL/AGPL) n'est incluse.
- Les notices de licence des dépendances sont incluses dans la release
  (`THIRD-PARTY-NOTICES.md`) et dans `vendor/` (fichiers natifs).
- `composer licenses` et `license-checker` npm sont exécutés en CI.
- Une dépendance dont la licence n'est pas claire est refusée jusqu'à
  vérification.

## 6. Sécurité de la chaîne d'approvisionnement

- Lockfiles versionnés (`composer.lock`, `package-lock.json`).
- `composer audit` et `npm audit` en CI, avec seuil bloquant pour les
  vulnérabilités critiques/hautes.
- Mises à jour groupées et testées ; pas de mise à jour automatique en
  production.
- Les releases sont construites en CI, jamais depuis un poste avec des
  dépendances locales non verrouillées.
- Les sommes de contrôle des artefacts sont publiées.
- `version.json` est publié sur la branche par défaut ; le workflow de release
  vérifie sa cohérence avec `app/Support/Version.php`.
- Aucun script post-installation non maîtrisé dans les dépendances ; vérifier
  les `scripts` Composer/npm avant ajout.

## 7. Décisions encore ouvertes

Les points qui peuvent modifier les ADR ci-dessus sont dans
[`13-QUESTIONS-OUVERTES.md`](13-QUESTIONS-OUVERTES.md) :

- versions PHP/MariaDB cibles ;
- exécution URL/CLI et cron externe ;
- périmètre exact de restauration ;
- gestion des comptes dans l'UI ;
- GSC en base ou en fichier ;
- réutilisation du code RIA/updater sous MIT ;
- release avec ou sans assets versionnés ;
- clé d'archive unique ou par groupe.
