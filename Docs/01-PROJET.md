# 01 — Projet, périmètre et vocabulaire

## 1. Résumé

**PHP Website Manager** est une application web auto-hébergée, écrite en PHP
sans framework, destinée aux personnes qui administrent un ou plusieurs sites
sur un hébergement mutualisé ou un serveur.

Elle réunit deux outils :

1. **un gestionnaire de fichiers en ligne** inspiré de l'explorateur Windows et
   de KodExplorer, avec arborescence latérale, favoris, glisser-déposer,
   opérations multiples et éditeur de code multi-onglets ;
2. **un gestionnaire de sauvegardes** qui archive des dossiers de site, des
   bases de données, des boîtes IMAP, des documents Google Drive et des données
   Google Search Console, chiffre l'archive, l'envoie éventuellement sur S3 et
   notifie le résultat.

L'application ne dispose pas de base de données propre : la configuration et
l'état d'exécution sont des fichiers privés.

## 2. Objectifs

| Objectif | Critère de réussite |
| --- | --- |
| Remplacer un gestionnaire de fichiers vieillissant | Les opérations courantes d'un explorateur sont disponibles, avec une interface lisible et rapide. |
| Sauvegarder sans dépendre d'un panneau d'hébergement | Une sauvegarde complète (fichiers + base + sources distantes) produit une archive vérifiable et chiffrée. |
| Pouvoir restaurer | Une base et des fichiers peuvent être restaurés depuis l'interface, sans timeout, avec une trace et une sauvegarde de sécurité. |
| Rester installable sur mutualisé | PHP 8.3+, extensions courantes, Apache, URL/CLI, pas de Node en production, pas de base applicative. |
| Être publiable | Licence MIT, dépendances compatibles, documentation et tests, aucun secret dans le dépôt. |
| Être sûr malgré l'absence de framework | Authentification, 2FA, CSRF, chemins confinés, archives chiffrées, journaux, défense en profondeur. |

## 3. Non-objectifs

Les éléments suivants sont explicitement hors du périmètre de la version 1 :

- partage public de fichiers ou de dossiers ;
- ouverture d'un fichier dans le navigateur depuis le gestionnaire ;
- recherche récursive de fichiers ou de dossiers (l'arborescence et le
  classement suffisent) ;
- gestion fine des droits : tous les comptes authentifiés sont administrateurs ;
- multilinguisme : l'interface et les messages sont en français uniquement ;
- base de données applicative, ORM ou migrations ;
- éditeur WYSIWYG, aperçu HTML rendu, exécution de code depuis l'interface ;
- sauvegarde ou restauration de la messagerie vers IMAP, et de Drive vers
  Google (les archives permettent l'extraction et le téléchargement) ;
- planificateur interne : l'appel URL/CLI déclenche, un cron externe reste facultatif ;
- application mobile native ; l'interface reste utilisable sur petit écran mais
  est conçue pour un poste de travail ;
- haute disponibilité, multi-instance et orchestration.

## 4. Utilisateurs

| Profil | Usage |
| --- | --- |
| Administrateur de sites | Modifie des fichiers, corrige un `.htaccess`, restaure un fichier ou une base après incident. |
| Responsable technique | Lance et vérifie les sauvegardes, consulte les archives locales et S3, teste les connexions. |
| Exploitant | Reçoit les notifications Telegram/Discord/Slack, intervient sur un échec. |

Tous les comptes disposent des mêmes droits. La différence entre comptes porte
uniquement sur l'activation de la double authentification et sur les favoris
(personnels).

## 5. Contraintes

| Contrainte | Conséquence de conception |
| --- | --- |
| PHP sans framework | Autoload Composer, petites classes explicites, pas de conteneur d'injection complexe. |
| Pas de base applicative | État en JSON/JSONL, verrous `flock`, écritures atomiques, aucune session en base. |
| Hébergement mutualisé | Pas de Node en production, dépendances Composer figées, worker par URL ou CLI, limites de temps et de mémoire prises en compte. |
| Apache + `public/` | Un seul dossier exposé ; configuration, code applicatif, `var/`, `vendor/` hors racine web. |
| UI Vue | Build statique servi par PHP ; aucune dépendance CDN ; CSP stricte. |
| Projet public MIT | Aucune dépendance GPL, aucun secret, documentation complète et reproductible. |

## 6. Vocabulaire

| Terme | Définition |
| --- | --- |
| **Racine éditable** | Dossier déclaré dans `Configuration.php`, seul périmètre accessible au gestionnaire de fichiers. Identifiée par un `id` stable. |
| **Groupe de sauvegarde** | Ensemble cohérent de sources (dossier, base, IMAP, Drive, GSC) sauvegardé dans une même archive. Identifié par un `id` stable. |
| **Source** | Élément d'un groupe : `dir`, `database`, `imap`, `google_drive`, `google_search_console`. |
| **Archive** | Fichier ZIP produit par une exécution de sauvegarde, éventuellement chiffré, accompagné d'un fichier de métadonnées. |
| **JSONL base** | Format ligne à ligne, produit par le dumper applicatif, adapté à une restauration progressive et contrôlée. |
| **SQL base** | Export SQL classique, dérivé du même instantané, destiné aux outils externes (client MariaDB, phpMyAdmin). |
| **Tâche** | Exécution asynchrone d'une sauvegarde ou d'un téléchargement S3, suivie par l'interface. |
| **Exécuteur** | `public/runjobs.php`, seul programme qui exécute les sauvegardes. Utilisable en CLI, par URL à jeton, par lien signé ou par appel interne. |
| **Session de restauration** | Petit état serveur qui mémorise l'avancement d'une restauration pilotée par l'interface. |
| **Sauvegarde de sécurité** | Archive de sauvegarde exigée avant toute restauration destructive. |
| **Clé d'archive** | Mot de passe de chiffrement ZIP, identifié par un `key_id` et stocké uniquement dans la configuration. |
| **Favori** | Référence personnelle à une racine, un dossier ou un fichier, stockée par utilisateur. |
| **Jeton d'exécution** | Secret serveur autorisant l'exécuteur par URL, avec une portée limitée aux groupes prévus. |

## 7. Principes directeurs

1. **Moindre privilège réel.** L'application n'accède qu'aux racines, bases et
   comptes déclarés. Aucun paramètre de requête ne choisit un hôte, un chemin
   racine ou un identifiant de base.
2. **Sécurité avant confort.** Un chemin ambigu, une archive douteuse ou une
   option de chiffrement indisponible provoquent un refus explicite, jamais un
   repli silencieux.
3. **Réversibilité.** Toute action destructive exige une confirmation et une
   sauvegarde de sécurité ; une restauration interrompue peut être reprise ou
   abandonnée sans laisser l'interface dans un état faux.
4. **Simplicité de l'état.** Pas de base applicative : des fichiers privés
   petits, atomiques, inspectables et supprimables.
5. **Traçabilité.** Chaque action sensible produit une ligne d'audit et chaque
   tâche un journal consultable.
6. **Sobriété.** Pas de dépendance qui apporte plus de surface d'attaque que de
   valeur ; licences compatibles MIT ; pas de service externe obligatoire.
7. **Français uniquement.** Les libellés, erreurs et notifications sont en
   français, sans infrastructure i18n.

## 8. Indicateurs de succès de la v1

- Installation sur un mutualisé Apache/PHP 8.3 sans Node ni accès root.
- Connexion, 2FA par e-mail ou Telegram et déconnexion fonctionnelles.
- Explorateur : navigation, upload, renommage, déplacement, suppression,
  permissions, ZIP/dézip, édition `.php`, `.css`, `.scss`, `.js`, `.htaccess`.
- Sauvegarde d'un groupe contenant fichiers + base + IMAP + Drive + GSC.
- Archive ZIP chiffrée AES-256, vérifiée, déposée localement puis sur S3.
- Restauration d'une base de taille moyenne par étapes, reprise après
  interruption, sans timeout HTTP.
- Notification de succès et d'échec sur au moins Telegram, Discord et Slack.
- Suite de tests reproductible dans Docker et CI verte.
