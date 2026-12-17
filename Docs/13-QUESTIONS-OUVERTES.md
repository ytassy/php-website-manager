# 13 — Questions ouvertes

Les questions ci-dessous sont classées par impact. Chaque entrée propose une
recommandation par défaut ; une réponse explicite est attendue avant le lot
concerné. Tant qu'une question n'est pas tranchée, le développement utilise la
recommandation, clairement identifiée comme hypothèse.

Légende :

- **Bloquant** : la réponse change l'architecture ou le format.
- **Important** : la réponse change le comportement ou l'ergonomie.
- **Différable** : peut être ajusté après la v1.

---

## A. Environnement et hébergement

### Q1 — Version PHP et extensions disponibles

**Question** : quelle version PHP minimale et quelles extensions sont garanties
sur l'hébergement cible ? `ZipArchive` avec AES-256, `pdo_mysql`, `curl`,
`mbstring`, `openssl`, `intl`, `fileinfo` sont-elles disponibles ?

**Décision** : PHP 8.3 minimum, testé 8.3 à 8.6 ; extensions listées
dans le document 12. Si `intl` ou `fileinfo` manquent, l'application doit
fonctionner en dégradé (dates en `date()`, types déduits par extension).

**Impact** : tranché (lot 1).

### Q2 — Moteurs de bases de données cibles

**Question** : faut-il prendre en charge MariaDB uniquement, ou aussi MySQL 8 ?

**Décision** : MariaDB 10.6+ uniquement. MySQL 8 n'est pas une cible supportée
en v1 ; l'adaptateur reste isolé pour permettre un ajout ultérieur.

**Impact** : tranché (lot 5).

### Q3 — Déclenchement et exécution

**Décision** : l'appel URL exécute immédiatement la sauvegarde, sans horaire
configuré. Sans paramètre, tous les groupes ; avec `group`/`groups`, une
sélection. Le CLI fait de même. Le cron externe est facultatif et non fiable :
l'interface crée une tâche et propose, si le déclenchement automatique échoue,
un lien d'exécution signé à usage limité. Les limites `proc_open`, loopback et
`max_execution_time` restent à vérifier sur l'hébergement, mais ne bloquent pas
le lancement manuel.

**Impact** : tranché (lot 5).

### Q4 — Hébergement et serveur web

**Décision** : Apache avec `.htaccess` et `mod_rewrite` en cible principale.
Le sous-dossier est supporté dès le lot 1 via `app.base_path` (`/manager` en
développement). Nginx sera documenté comme variante ultérieurement.

**Impact** : tranché (lot 1, routage).

### Q5 — Volumes et limites réelles

**Question** : combien de sites/groupes ? Taille des bases et des dossiers ?
Nombre de fichiers ? Volume de mails et de Drive ? Espace disque disponible ?

**Recommandation** : concevoir pour 1 à 20 groupes, bases < 5 Go, dossiers
< 50 Go, 50 000 fichiers par groupe, mails < 10 Go. Les limites restent
configurables.

**Impact** : important (lots 5, 8).

---

## B. Restauration

### Q6 — Périmètre de restauration

**Décision** : fichiers + base uniquement. Les mails et Drive sont
extractibles/téléchargeables mais ne sont pas réinjectés. La réinjection IMAP ou
Drive est hors périmètre v1.

**Impact** : tranché (lot 8).

### Q7 — Cible d'une restauration de base

**Question** : restaurer toujours dans la base configurée du groupe, ou
autoriser une autre base (dev, préproduction, autre serveur) ?

**Décision** : uniquement la base configurée du groupe ; pas de DSN ni de nom de
base arbitraire en requête. Le remappage reste désactivé en v1.

**Impact** : tranché (lot 8).

### Q8 — Mode de restauration des fichiers

**Question** : écraser en place par défaut, ou extraire d'abord dans un dossier
de sécurité ? Faut-il un mode « miroir » qui supprime les fichiers absents de
l'archive ?

**Décision** : `overwrite` en place par défaut avec sauvegarde de sécurité,
ou `alternate` pour inspection ; `mirror` reste hors v1. Aucun mode destructif
silencieux.

**Impact** : tranché (lot 8).

### Q9 — Sauvegarde de sécurité

**Question** : faut-il créer automatiquement une sauvegarde avant chaque
restauration, ou exiger une archive récente existante ?

**Recommandation** : exiger une archive réussie de moins de 24 h ; l'UI propose
de la créer. Ne pas lancer une sauvegarde longue dans une étape de restauration.

**Impact** : important (lot 8).

### Q35 — Format de rejeu de la restauration UI

**Question** : la restauration pilotée par l'interface doit-elle rejouer le
**JSONL** (conçu pour le bout par bout, avec index et reprise), ou découper
l'**export SQL** en instructions ?

**Décision** : JSONL pour la restauration intégrée, car il est plus sûr à
reprendre et ne nécessite pas d'analyseur SQL complet. Le SQL reste dans
l'archive pour les outils externes.

**Impact** : tranché (lot 8).

---

## C. Comptes et authentification

### Q10 — Gestion des utilisateurs dans l'interface

**Décision** : `config/users.json` séparé, géré par l'UI pour les
administrateurs, seedé par CLI. `Configuration.php` reste pour les paramètres et
secrets. Tous les comptes sont administrateurs.

**Impact** : tranché (lots 1, 9).

### Q11 — Procédure de récupération de mot de passe

**Question** : faut-il un « mot de passe oublié » par e-mail, ou la
réinitialisation reste-elle administrateur/CLI ?

**Recommandation** : pas de réinitialisation par e-mail en v1 (surface
d'attaque et complexité sans base). Un administrateur réinitialise ; le CLI
permet de récupérer un accès perdu. La 2FA peut être désactivée par un
administrateur.

**Impact** : important (lot 1).

### Q12 — Transport des e-mails 2FA

**Question** : SMTP authentifié ou `mail()` de l'hébergement ?

**Recommandation** : SMTP en priorité, `mail()` en repli configurable. Tester
l'envoi depuis l'interface avant d'activer la 2FA.

**Impact** : important (lot 1).

---

## D. Sauvegardes et sources

### Q13 — Search Console : fichier ou base

**Décision** : fichiers CSV/JSONL dans l'archive, sans écriture dans la base du
site. Une option d'upsert en base pourra être étudiée plus tard, désactivée par
défaut.

**Impact** : tranché (lot 7).

### Q14 — IMAP : fournisseurs et périmètre

**Question** : quels fournisseurs (IMAP classique, Gmail, Outlook) ? Faut-il
OAuth2 ou mot de passe applicatif ? Toutes les boîtes ou une liste ? Faut-il
conserver les messages supprimés côté serveur ?

**Recommandation** : IMAP avec mot de passe/TLS en v1 ; toutes les boîtes sauf
exclusions configurables ; miroir append-only (les suppressions serveur sont
conservées avec une date). OAuth Gmail en phase ultérieure.

**Impact** : important (lot 7).

### Q15 — Drive : périmètre

**Question** : uniquement les documents Google natifs (Docs/Sheets/Slides), ou
aussi les fichiers binaires (PDF, images, ZIP) ? Drive personnel, partagé, ou
les deux ? Faut-il conserver l'arborescence ?

**Recommandation** : documents natifs exportés en Office en v1 ; binaires en
option ; miroir plat nommé par identifiant ; dossiers partagés pris en charge
par compte de service. Arborescence conservée en phase 2.

**Impact** : important (lot 7).

### Q16 — S3 : disques et portée

**Question** : un bucket/préfixe global ou un disque par groupe ? Faut-il
plusieurs fournisseurs simultanément ? Chiffrement côté serveur en plus du ZIP ?

**Recommandation** : disques nommés réutilisables, un disque + préfixe par
groupe, plusieurs disques possibles. SSE optionnel. Rétention par groupe.

**Impact** : important (lot 6).

### Q17 — Clé de chiffrement des archives

**Décision** : une clé par groupe, stockée dans un registre global
`backups.encryption.keys` et sélectionnée par `groups.<id>.encryption_key`.
Les anciennes clés restent dans le registre pour la restauration ; le `key_id`
du sidecar sélectionne la bonne clé.

**Impact** : tranché (lots 5, 8).

### Q18 — Notifications

**Question** : quels canaux sont réellement utilisés (Telegram, Discord,
Slack) ? Faut-il aussi un e-mail de notification ? Un canal par groupe ou un
canal global ?

**Recommandation** : les trois canaux, configurables globalement et par groupe,
plus un e-mail optionnel. Destinations d'erreur distinctes possibles.

**Impact** : important (lot 6).

### Q19 — Rétention

**Question** : combien de temps conserver les archives locales et S3 ? Faut-il
une politique grand-père/père/fils (quotidien/hebdomadaire/mensuel) plutôt
qu'une simple durée ?

**Recommandation** : durée simple (31 jours local, 90 jours S3) en v1 ; GFS en
phase 2. Ne jamais supprimer une archive référencée par une restauration active
ou une sauvegarde de sécurité récente.

**Impact** : important (lots 5, 6).

---

## E. Gestionnaire de fichiers

### Q20 — Types de fichiers éditables et uploadés

**Question** : faut-il autoriser l'upload de `.php`, `.phtml`, `.htaccess` et
d'archives, ou restreindre les extensions ? Quelle taille maximale ?

**Décision** : tout autoriser dans les racines éditables (PHP, `.htaccess`,
archives, médias), sans limite applicative supplémentaire ; seules les limites
PHP de l'hébergement s'appliquent. L'upload multiple et le dépôt de dossier
affichent une modale avec une progression par fichier. Les `.htaccess` sont
éditables (demandé).

**Impact** : tranché (lots 3, 4).

### Q21 — Favoris

**Question** : les favoris doivent-ils pointer uniquement des dossiers, ou
aussi des fichiers ? Sont-ils personnels ou partagés ?

**Décision** : personnels, dossiers et fichiers, stockés par utilisateur dans
`var/users/<id>/favorites.json`.

**Impact** : tranché (lot 3).

### Q22 — Corbeille

**Question** : une suppression doit-elle passer par une corbeille ?

**Décision** : suppression définitive avec confirmation ; pas de corbeille en
v1. Les sauvegardes du site couvrent la récupération.

**Impact** : tranché (lot 3).

### Q23 — Recherche

**Question** : confirmer l'absence de recherche récursive en v1 ?

**Recommandation** : oui, hors périmètre (demande explicite).

**Impact** : aucun.

### Q24 — Comportement de l'éditeur

**Question** : les onglets doivent-ils être restaurés après un rechargement de
page ? Faut-il un thème sombre ? Une minimap ?

**Décision** : éditeur CodeMirror multi-onglets au lot 4 dans une **fenêtre
flottante non bloquante**, déplaçable, redimensionnable et agrandissable ;
100vw × 100vh uniquement en mode agrandi ; onglets conservés pendant la
session ; thème clair v1.

**Impact** : tranché (lot 4).

---

## F. Projet, licence et publication

### Q25 — Titularité et réutilisation du code des échantillons

**Décision** : le code des composants RIA et du dumper de l'updater appartient
au titulaire du projet et peut être publié sous MIT. Il peut être adapté, avec
une note d'origine dans les fichiers concernés. `druidfi/mysqldump-php` (GPL)
n'est pas utilisé.

**Impact** : tranché (tous les lots).

### Q26 — Identité publique du dépôt

**Question** : URL GitHub, nom du projet affiché, auteur/copyright, adresse de
contact pour `SECURITY.md` ?

**Recommandation** : nom « PHP Website Manager », dépôt
`github.com/<compte>/php-website-manager`, copyright Yann Tassy (LICENSE
existante), contact de sécurité à définir.

**Impact** : important (documentation, release).

### Q36 — Licence des assets de marque

**Question** : le logo, le favicon et l'icône applicative fournis sont-ils
couverts par la licence MIT du dépôt, ou restent-ils la propriété du projet
(marketing) avec une autorisation d'usage limitée ?

**Recommandation** : option A pour un projet personnel : assets inclus dans le
dépôt sous MIT, avec une note dans `Docs/15-BRANDISATION.md`. Option B si le
logo doit rester une marque distincte : le code est MIT, les assets ne le sont
pas.

**Impact** : documentation et notice de licence (lot 9).

### Q27 — Stratégie de release front

**Décision** : jamais dans le dépôt ; releases CI avec vendor + assets +
licences + sommes de contrôle. Le dépôt reste propre et reproductible.

**Impact** : tranché (lot 9).

### Q28 — CI

**Question** : GitHub Actions est-il disponible ? Faut-il un workflow de
publication automatique sur tag ?

**Recommandation** : GitHub Actions, tests sur PR, release sur tag, pas de
déploiement automatique.

**Impact** : important (lot 9).

### Q29 — Licence et notices

**Question** : conserver MIT seul, ou ajouter une notice `THIRD-PARTY-NOTICES`
et une politique de contribution ?

**Recommandation** : MIT, notices tierces, `CONTRIBUTING.md`, `CODE_OF_CONDUCT`
si nécessaire, `SECURITY.md`.

**Impact** : important (lot 9).

---

## G. Sécurité et exploitation

### Q30 — Politique `DEFINER`

**Question** : supprimer les definers à l'export (portable), les remplacer par
l'utilisateur courant, ou les conserver ?

**Recommandation** : `strip` par défaut ; `preserve` uniquement si l'opérateur a
les privilèges et le besoin. Le choix est visible dans le manifeste.

**Impact** : important (lot 5).

### Q31 — Rétention des journaux et audit

**Question** : durées souhaitées ? Faut-il masquer les IP dans l'audit ?

**Recommandation** : audit 180 jours, journaux de tâche 90 jours, journal
applicatif 30 jours. IP complète pour la sécurité, avec documentation et purge.

**Impact** : faible (lot 9).

### Q32 — Protection supplémentaire de l'interface

**Question** : faut-il recommander ou imposer une authentification HTTP/IP en
plus, ou une URL secrète pour `api.php`/`index.php` (comme le conseil
`.htaccess`) ?

**Recommandation** : ne pas en dépendre ; documenter une restriction IP ou
Basic Auth facultative pour les installations sensibles. Une URL secrète n'est
pas une sécurité suffisante et complique l'usage.

**Impact** : important (sécurité, installation).

### Q33 — Proxy et HTTPS

**Question** : l'hébergement est-il derrière un proxy/CDN (Cloudflare, etc.) ?
Faut-il faire confiance à `X-Forwarded-*` ?

**Recommandation** : `trusted_proxies` vide par défaut ; configuration explicite
si proxy. HTTPS obligatoire en production, HSTS seulement si confirmé.

**Impact** : important (lot 1).

### Q34 — 2FA : e-mail, Telegram, TOTP

**Question** : quelles méthodes proposer en v1 ?

**Décision** : code par e-mail (défaut), code par Telegram et validation
Telegram par correspondance de numéro. La validation par numéro remplace les
boutons « Approuver / Refuser » : le nombre correct n'est jamais écrit dans
Telegram, ce qui limite le MFA fatigue et les validations réflexes. TOTP reste
possible ultérieurement comme méthode supplémentaire.

**Impact** : moyen (configuration du bot, webhook facultatif).

---

### Q37 — Mise à jour intégrée

**Question** : comment mettre à jour l’application sur un mutualisé sans
Composer ni Node, en préservant `config/`, `var/` et les personnalisations de
`public/` ?

**Décision** : contrôle de `version.json` sur raw (cache), API GitHub
uniquement à la préparation, utilitaire autonome
`public/updater_<16 hex>/`, SHA-256 affiché, suppressions explicites
(`updater/removals.json`), remplacement en bloc des dossiers de code et des
dossiers générés, préservation de `config/`, `var/`, `.htaccess`,
`.htpasswd`, `.user.ini` et des fichiers ajoutés, maintenance et nettoyage.
Pas de jeton dédié ; HTTP Basic recommandé.

**Impact** : tranché (lot 10). Voir [`16-MISES-A-JOUR.md`](16-MISES-A-JOUR.md).

---

## H. Récapitulatif des questions structurantes

| Réf. | Sujet | Lot concerné | Statut |
| --- | --- | --- | --- |
| Q1 | PHP et extensions | 1 | Tranché (PHP 8.3 à 8.6) |
| Q2 | MariaDB uniquement | 5 | Tranché |
| Q3 | URL/CLI et exécution | 5 | Tranché |
| Q6 | Périmètre de restauration | 8 | Tranché (fichiers + base) |
| Q7 | Cible de restauration DB | 8 | Ouverte |
| Q8 | Mode de restauration des fichiers | 8 | Ouverte |
| Q10 | Gestion des comptes | 1 | Tranché (users.json + UI) |
| Q13 | GSC fichier ou base | 7 | Tranché (fichiers) |
| Q17 | Clé d'archive par groupe | 5, 8 | Tranché |
| Q25 | Titularité du code | tous | Tranché (MIT) |
| Q27 | Releases CI | 9 | Tranché |
| Q35 | JSONL ou SQL pour le rejeu UI | 8 | Tranché (JSONL) |
| Q37 | Mise à jour intégrée | 10 | Tranché |

Les autres questions restent ouvertes et n'empêchent pas le lot 1. Les
réponses sont consignées dans ce document et répercutées dans les ADR
correspondantes. Une réponse qui contredit une recommandation doit être
accompagnée de la mise à jour des documents concernés.
