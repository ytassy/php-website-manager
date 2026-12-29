# 09 — Interface et expérience utilisateur

## 1. Direction

- Interface de travail sobre, dense et lisible, inspirée de KodExplorer pour
  le gestionnaire de fichiers.
- Français uniquement, sans sélecteur de langue.
- Bootstrap 5 pour la grille, les formulaires, les boutons et les couleurs ;
  composants interactifs maison pour les modales, menus contextuels et
  notifications, afin de maîtriser le focus, la CSP et l'accessibilité.
- Pas de thème sombre en v1 ; les variables CSS permettent de l'ajouter plus
  tard.
- Pas d'animation décorative ; transitions courtes, respect de
  `prefers-reduced-motion`.
- Aucune police distante, aucun CDN.
- Identité visuelle issue des ressources fournies : logo complet, icône
  applicative et favicon. Voir [`15-BRANDISATION.md`](15-BRANDISATION.md).

## 2. Coquille applicative

```text
┌──────────────────────────────────────────────────────────────────────────┐
│ [Icône] PHP Website Manager  Fichiers  Sauvegardes  Restaurations  Réglages │
│                                                    [Admin ▾] [Déconnexion] │
├──────────────────────────────────────────────────────────────────────────┤
│ contenu de la route                                                      │
└──────────────────────────────────────────────────────────────────────────┘
```

- Barre supérieure fixe, hauteur 56 px.
- La navigation active est soulignée.
- Menu utilisateur : Mon compte, Réglages (si admin), Déconnexion.
- Fil d'Ariane dans les pages qui en ont besoin.
- Les cartes, en-têtes et pieds de cartes sont sur fond blanc ; les champs et
  tableaux sont blancs.
- La page Fichiers est en pleine largeur et en pleine hauteur, avec défilement
  interne de la zone des fichiers.
- L'arborescence gauche est redimensionnable par glisser (200–560 px), avec
  mémorisation locale de la largeur.
- Les erreurs globales et les sessions expirées sont gérées par l'App.
- Pied de page : version de l'application et lien vers le dépôt GitHub.

### 2.1 Marque

- Barre supérieure : icône applicative `fav_icon_hd.webp` à 28 px + texte
  « PHP Website Manager ».
- Page de connexion : logo complet `icon_fond_blanc.webp` sur carte blanche,
  largeur 360 px ; sous-titre textuel « Gestionnaire de fichiers et de
  sauvegardes ».
- Favicon : `favicon.png` et déclinaisons générées ; `theme-color` `#252D78`.
- Le logo complet n'est pas utilisé dans les boutons ni comme icône d'action.
- Le logo transparent ne doit jamais être posé sur un fond sombre.

## 3. Pages

| Route | Écran | Accès |
| --- | --- | --- |
| `/login` | Connexion | Public |
| `/login/2fa` | Code ou validation de double authentification | Session intermédiaire |
| `/files` | Gestionnaire de fichiers | Authentifié |
| `/files/edit` | Fenêtre d'édition (au-dessus de `/files`) | Authentifié |
| `/backups` | Groupes, tâches, archives, services S3/notifications | Authentifié |
| `/restore` | Restaurations actives et archives | Authentifié |
| `/restore/:id` | Session de restauration | Authentifié |
| `/settings` | Réglages généraux | Authentifié |
| `/settings/users` | Comptes | Authentifié |
| `/system` | Journal et audit | Authentifié |
| `/settings/connections` | Tests de connexion | Authentifié |
| `/settings/system` | Système et journal | Authentifié |
| `/account` | Mon compte | Authentifié |
| `*` | Page 404 | Selon session |

Les routes sont définies dans Vue Router avec `history`. `index.php` sert la
même coquille pour toutes les routes non API ; Apache réécrit les URLs.

Le tableau de bord (`/`) comporte une carte « Mise à jour » : version
installée, dernière version, lien vers la release, SHA-256 attendu, bouton
« Préparer la mise à jour », lien vers l’utilitaire
`public/updater_<id>/` et suppression des dossiers temporaires. L’utilitaire
est une page PHP autonome, avec sa propre feuille de style et sa propre
progression ; il ne dépend ni de Vite ni de `vendor/`.

Le tableau de bord comporte aussi une carte « Installation » aux accents
neutres, qui regroupe des rubriques repliables (« menu ») :

- « URL CRON des sauvegardes » : rappelle que le cron est facultatif, fournit
  la commande de génération jeton + hash, un exemple de déclaration
  `security.worker_tokens` (`id`, `hash`, `actions`, `groups`, `enabled`) et les URLs
  d’exécution du worker (`runjobs.php?token=…`, avec `group` ou `pending=1`).
  Un encart explique l’hébergement mutualisé : construction par étapes,
  reprise automatique par loopback, et conseil d’un cron `&pending=1` toutes
  les 5 à 15 minutes pour garantir l’aboutissement sans recréer de tâches ;
- « Téléchargement des sauvegardes (NAS) » : présente l’API lecture seule
  `backups.php`, la déclaration des jetons
  `security.backup_download_tokens` (`id`, `hash`, `groups`, `enabled`) et le
  client PHP autonome `tools/download_backups/`, avec des liens vers le
  dossier et sa notice sur GitHub ;
- « Recommandations de sécurité » : protection HTTP Basic/IP des points
  d’entrée et exposition limitée au dossier `public/`.

Les rubriques sont fermées par défaut et s’ouvrent au clic sans style
d’avertissement.

## 4. Connexion et 2FA

### 4.1 Connexion

- Carte centrée, largeur 380 px, fond sobre.
- Logo complet au-dessus du formulaire, 320–360 px, sans ombre.
- Nom « PHP Website Manager » en titre accessible (`h1`), sous-titre court.
- Champs : identifiant (ou e-mail ? le choix est fixé : identifiant), mot de
  passe, bouton « Se connecter ».
- Lien discret « Mot de passe oublié ? » absent en v1 ; une note indique de
  contacter l'administrateur.
- Erreur générique sous le formulaire ; aucune indication sur l'existence du
  compte.
- Après 5 échecs : message « Trop de tentatives. Réessayez dans quelques
  minutes. ».
- Le bouton est désactivé pendant la requête ; pas de double soumission.

### 4.2 Code 2FA (e-mail ou Telegram)

- Champ code à 6 chiffres, `autocomplete="one-time-code"`, focus automatique.
- Rappel de la destination masquée (`a***@example.fr` ou `Telegram ••••1234`).
- Bouton « Renvoyer le code » avec compte à rebours (60 s).
- Bouton « Utiliser un autre compte » qui abandonne la session intermédiaire.
- Erreur après code invalide, sans révéler d'information.
- Expiration : retour à la connexion avec message.

### 4.3 Validation Telegram par numéro

- L'écran affiche un nombre à deux chiffres en très grand, avec la consigne
  d'appuyer sur le même numéro dans Telegram.
- Avertissement : ne jamais communiquer ce numéro, ne pas valider une
  connexion non déclenchée.
- La page interroge `auth.status` toutes les 2 secondes ; indicateur d'attente
  discret, puis succès ou refus.
- Bouton « Renvoyer la demande » (nouveau numéro) avec compte à rebours.
- Bouton « Utiliser un autre compte ».
- En cas de refus ou d'expiration, message explicite invitant à se reconnecter.
- Le message Telegram contient cinq boutons numériques et un bouton
  « Ce n'est pas moi » ; il ne contient jamais le nombre correct en clair.
  Une seule réponse est acceptée : un numéro erroné refuse la connexion.

## 5. Gestionnaire de fichiers

### 5.1 Barre latérale

- Largeur 280 px par défaut, poignée de redimensionnement, largeur mémorisée.
- Section **Favoris** :
  - étoile pleine, libellé, chemin court ;
  - un clic navigue ;
  - bouton de retrait au survol ;
  - section masquée si aucun favori, avec une ligne d'aide discrète.
- Section **Arborescence** :
  - une entrée par racine configurée ;
  - flèche de dépliage, icône, libellé, badge « lecture seule » ;
  - chargement paresseux avec petit spinner ;
  - dossier courant surligné ;
  - survol d'une cible de dépôt : contour bleu.
- Bas de la barre : bouton « Afficher les fichiers cachés », lien
  « Rafraîchir ».

### 5.2 Barre d'outils

- Boutons précédent / suivant / remonter / rafraîchir (icônes, infobulles).
- Fil d'Ariane : accueil (racine), segments cliquables, troncature au milieu
  pour les chemins longs.
- Bouton « Nouveau dossier » avec menu « Nouveau fichier ».
- Bouton « Téléverser » avec menu « Fichiers… / Dossier… ».
- Sélecteur grille/liste.
- Menu de tri (nom, type, taille, date) et sens.
- Le tout tient sur une ligne avec repli sur deux lignes en dessous de 1 100 px.

### 5.3 Contenu

- Grille : cartes, cases de sélection, icônes colorées, nom sur deux lignes.
- Liste : lignes compactes, colonnes nom / type / taille / date / permissions.
- Sélection : fond bleu clair, bordure bleue ; case cochée.
- Glisser : opacité réduite ; cible : contour bleu ; cible invalide : curseur
  interdit.
- Barre de sélection contextuelle en bas si plusieurs éléments : nombre,
  actions rapides (télécharger, compresser, supprimer), bouton désélectionner.
- Pagination : bouton « Charger plus » ou sentinelle ; indicateur
  « 200 sur 1 240 ».
- Aucune image lourde chargée dans la grille par défaut.

### 5.4 Menu contextuel

- Carte blanche, ombre portée, largeur 240 px, groupes séparés.
- Icône + libellé + raccourci aligné à droite.
- Entrées désactivées grisées avec infobulle.
- Sous-menu « Nouveau » pour fichier/dossier.
- Fermeture au clic extérieur, Échap, changement de route.

### 5.5 Modales d'opération

| Modale | Contenu |
| --- | --- |
| Créer | Nom, type, dossier courant, bouton Créer. |
| Renommer | Nom prérempli, extension sélectionnée, collision signalée. |
| Supprimer | Nombre d'éléments, avertissement irréversible, bouton rouge. |
| Conflit | Liste des collisions, choix Remplacer / Ignorer / Renommer / Appliquer à tous. |
| Permissions | Octal, symbolique, presets, avertissements. |
| Compresser | Nom du ZIP, destination, nombre d'entrées, taille estimée. |
| Sources distantes | Types IMAP/Drive/Search Console, avertissements de tâche. |
| Extraire ici / dans un dossier du même nom | Deux actions distinctes ; avertissement zip slip. |
| Compresser avec cryptage | Modale de mot de passe + confirmation, ZIP AES-256. |
| Extraire ici l’archive cryptée | Modale de mot de passe, extraction ici. |
| Progression | Barre, fichier courant, vitesse, annuler si possible. |

### 5.6 Éditeur multi-onglets

- Fenêtre flottante non bloquante, déplaçable et redimensionnable ; taille par
  défaut 1100 × 760 px, bouton agrandir/restaurer, indépendante du conteneur
  `.app-main`. L’explorateur reste utilisable derrière ; les fichiers texte
  s’ajoutent en onglets.
- En-tête : icône, chemin relatif, bouton fermer.
- Barre d'outils : enregistrer, tout enregistrer, annuler, rétablir,
  rechercher, remplacer, aller à la ligne, indentation, paramètres.
- Onglets : nom, indicateur de modification, croix ; défilement horizontal si
  nombreux onglets ; bouton « + » ouvrant un sélecteur de fichier ? Non : les
  fichiers s'ouvrent depuis l'explorateur ; un onglet se ferme, la modale
  reste sur l'onglet voisin.
- Zone CodeMirror avec numéros de ligne, repli, coloration, recherche.
- Barre d'état : ligne:colonne, langage, UTF-8, tabulation, fin de ligne,
  état.
- Pied : bouton « Enregistrer » et « Fermer » ; raccourcis affichés dans une
  infobulle.
- `.htaccess` : titre « Apache Conf », coloration des directives, aucune
  exécution.
- Un onglet non modifié se ferme sans confirmation ; un onglet modifié
  demande confirmation.
- L'éditeur ne s'ouvre pas pour un fichier binaire ou trop volumineux.

### 5.7 Sélection et barre permanente

- Clic simple = sélection ; double-clic = ouverture.
- La barre de sélection est toujours affichée, même vide, avec une hauteur
  fixe de 46 px : le contenu ne se décale pas au premier clic.
- Actions : Copier, Couper, Coller en ignorant les conflits, Coller en
  écrasant, Supprimer, Télécharger, Permissions, Favori, Désélectionner.

## 6. Sauvegardes

### 6.1 Tableau de bord

- Cartes par groupe :
  - libellé, sources (icônes + nombre), S3 activé/inactif ;
  - dernière sauvegarde (succès/partiel/échec, date, taille) ;
  - bouton « Lancer » ;
  - lien « Archives » et « Restaurer ».
- Bandeau « Une tâche est déjà en cours » si applicable.
- Si aucun groupe n'est configuré : état vide avec lien vers la configuration.

### 6.2 Tâche en cours

- Carte de progression : groupe, phase, pourcentage, compteurs, archive
  attendue.
- Journal repliable (dernières lignes, monospace, sans secret).
- Bouton « Annuler » si l'implémentation le permet ; sinon bouton désactivé
  avec explication.
- Si la tâche attend un exécuteur ou est en pause entre deux étapes : message
  clair « En attente d'exécution », bouton « Exécuter la tâche » (lien signé,
  15 minutes) et commande CLI équivalente. Aucun cron n'est requis.
- Si la tâche est `interrupted` ou `failed` : bouton « Relancer la tâche »
  (reprise du dernier point de contrôle pour `interrupted`, reconstruction pour
  `failed`).

### 6.3 Historique

- Tableau : date, groupe, statut, durée, taille, S3, actions (dont
  « Relancer » si un lien d'exécution est disponible).
- Bouton « Annuler » sur les tâches `pending` ou `running` (confirmation
  demandée) ; pendant l'annulation d'une tâche en cours, le bouton affiche
  « Annulation… ».
- Bouton « Purger » dans l'en-tête de l'historique : supprime toutes les tâches
  terminées (succès, échec, annulation, interruption) avec confirmation ; les
  tâches `pending` et `running` sont conservées.
- Filtres : groupe, statut, période.
- Pagination.
- Statuts avec pastille et libellé, pas seulement une couleur.

### 6.4 Archives

- Onglets « Locales » / « S3 ».
- Tableau : nom, date, taille, chiffrement, intégrité, source, actions
  (télécharger, inspecter, restaurer).
- L'intégrité est vérifiée à la demande (bouton) ; pas de scan complet de
  toutes les archives à l'ouverture.
- Les archives expirées ou supprimées disparaissent après rafraîchissement.

## 7. Restauration

- Liste des sessions actives avec reprise.
- Assistant en quatre étapes (voir [`07-RESTAURATION.md`](07-RESTAURATION.md)).
- Indicateur d'étape : Choisir → Inspecter → Configurer → Restaurer.
- Avertissements en encadré jaune/rouge, jamais une simple couleur.
- Confirmation destructive : saisie du nom du groupe, bouton rouge, rappel de
  la sauvegarde de sécurité.
- Progression : moyenne de tâches égales (une par source sélectionnée, plus
  une tâche « Vidage » par base en mode miroir et une tâche de déchiffrement
  pour une archive chiffrée), détail de chaque tâche, phase, table/fichier
  courant, compteurs, journal.
- Après succès : résumé et liens.
- Après échec : cause lisible, état, bouton « Voir la sauvegarde de sécurité »,
  bouton « Reprendre » si applicable.

## 8. Réglages

### 8.1 Général

- Lecture seule de la configuration (URL, timezone, version) ; la modification
  se fait dans `Configuration.php`, avec un encart explicatif.
- État des capacités : ZIP AES, extensions PHP, limites.
- Bouton « Vérifier la configuration » (diagnostic).

### 8.2 Comptes

- Tableau : nom, identifiant, e-mail, 2FA, actif, dernière connexion.
- Créer / modifier / désactiver / réinitialiser.
- Le mot de passe temporaire est affiché une seule fois dans une modale, avec
  bouton copier.
- Tous les comptes sont administrateurs : mention explicite.
- Un compte ne peut pas se désactiver lui-même s'il est le dernier actif.

### 8.3 Connexions

- Cartes : base de données, IMAP, Google Drive, Search Console, S3, e-mail,
  notifications.
- Bouton « Tester » par connexion ; résultat succès/échec et message court.
- Aucune valeur secrète réaffichée ; seulement « configuré / non configuré ».

### 8.4 Système

- PHP, extensions, serveur, espace disque, version de l'application.
- Journal applicatif récent (filtre niveau, pagination).
- Audit (filtre action, utilisateur, période).
- Export du diagnostic (fichier texte sans secret) pour un rapport de bug.

## 9. Système de modales et de notifications

Reprise du principe des composants globaux de l'échantillon RIA, réécrit pour
le projet :

- Store Pinia `ui` :
  - `wait` (opération en cours) ;
  - `message` (info, succès, avertissement, danger, erreur) ;
  - `question` (Oui/Non ou choix multiples, promesse) ;
  - `input` (saisie simple, promesse) ;
  - `toast` (succès court, non bloquant).
- Composant `Modal.vue` : téléporté dans `body`, piège de focus, `aria-modal`,
  fermeture Échap, clic sur fond selon option, en-tête/corps/pied par slots.
- Composant `ModalHost.vue` monté une fois dans `App.vue`.
- Mixin `useModals` pour les raccourcis `confirm`, `alert`, `askInput`, `wait`.
- Règle : aucune action destructive sans `confirm` explicite.
- Les erreurs API passent par le même canal, avec un message français.
- Échap ferme la modale la plus haute (pile), pas toutes.
- Pas de `window.confirm` ni `alert`.

Toasts : succès d'une opération courte, 3 secondes, empilables, avec action
« Annuler » si pertinent.

## 10. Composants et conventions

| Composant | Rôle |
| --- | --- |
| `AppShell` | Barre supérieure, navigation, slot de route. |
| `SidePanel` | Barre latérale redimensionnable. |
| `FileTree` / `FileTreeNode` | Arborescence paresseuse, DnD. |
| `FileGrid` / `FileList` | Présentation, sélection, DnD. |
| `FileContextMenu` | Menu contextuel accessible. |
| `FileEditorWindow` | Fenêtre multi-onglets CodeMirror déplaçable/redimensionnable. |
| `CodeEditor` | Enveloppe CodeMirror, langage, statut. |
| `UploadQueue` | Progression des uploads. |
| `JobCard` | Progression et journal d'une tâche. |
| `ArchiveTable` | Archives locales/S3. |
| `RestoreWizard` | Assistant de restauration. |
| `StatusBadge` | Statut avec texte + icône, pas seulement couleur. |
| `EmptyState` | État vide avec action. |
| `Spinner` / `Skeleton` | Chargements. |
| `ModalHost` | Pile de modales globale. |

Conventions Vue :

- `<script setup>` pour les composants simples ; options API pour les
  composants complexes si cela clarifie (comme les échantillons).
- Props typées, `emits` explicites, pas de mutation de props.
- Aucun accès direct à `window` hors utilitaires (testabilité).
- Les appels API passent par les stores, pas dans les composants de
  présentation.
- Les libellés français sont centralisés par écran ; pas de `vue-i18n`.
- Les icônes sont des composants ou des classes Bootstrap Icons, jamais des
  emojis dans l'interface professionnelle.

## 11. Couleurs et typographie

| Élément | Valeur indicative |
| --- | --- |
| Fond application | `#F7F8FC` |
| Surface | `#FFFFFF` |
| Bordure | `#DEE2E6` |
| Texte | `#1E2550` |
| Texte secondaire | `#6C757D` |
| Primaire (boutons, titres) | `#252D78` |
| Lien / accent accessible | `#1B6A8F` |
| Accent décoratif | `#13B7BE` |
| Accent secondaire (icônes) | `#2382B0` |
| Icône applicative | `#003FA5` (favicon uniquement) |
| Succès | `#198754` |
| Avertissement | `#B58100` (texte) / `#FFF3CD` (fond) |
| Danger | `#B02A37` / `#F8D7DA` |
| Dossier | `#F0C04A` |
| Sélection | `#D5D9F3` + bordure `#252D78` |

- Police système : `system-ui, -apple-system, "Segoe UI", Roboto, sans-serif`.
- Code : `ui-monospace, SFMono-Regular, Menlo, Consolas, monospace`.
- Tailles : base 14 px, titres 20/18/16 px, petits textes 12 px.
- Espacement par multiples de 4 px.
- Contraste vérifié AA. Le turquoise `#13B7BE` est décoratif ; le bleu-vert
  `#2382B0` est réservé aux grands textes et icônes ; les liens utilisent
  `#1B6A8F`.

## 12. États et retours

| Situation | Retour |
| --- | --- |
| Chargement initial | Squelette de page, pas un écran blanc. |
| Requête courte | Spinner local sur le bouton. |
| Opération moyenne | Modale d'attente avec texte. |
| Opération longue | Progression avec journal. |
| Succès court | Toast. |
| Succès important | Modale de succès avec résumé. |
| Erreur de validation | Message sous le champ + focus. |
| Erreur API | Modale d'erreur avec code et identifiant de requête. |
| Session expirée | Modale, redirection, retour à la route. |
| Hors ligne | Bandeau, bouton Réessayer. |
| File d'attente worker | Bandeau « En attente d'un exécuteur » + bouton d'exécution. |

## 13. Responsive et impression

- Desktop prioritaire (≥ 1 280 px).
- Entre 900 et 1 280 px : barre latérale réduite, colonnes masquées.
- Sous 900 px : navigation condensée, barre latérale en drawer, grille 2–3
  colonnes ; les opérations restent disponibles.
- Pas de support tactile avancé (glisser tactile) en v1 ; les menus restent
  utilisables.
- Impression : pages de résumé de sauvegarde/restauration propres, sans menu.

## 14. Accessibilité

- Structure de titres cohérente (`h1` unique par page).
- Lien d'évitement « Aller au contenu ».
- Focus visible, ordre logique, pas de piège hors modales.
- Menus et modales avec rôles ARIA et navigation clavier.
- Libellés explicites ; pas de placeholder comme seul libellé.
- Messages d'erreur annoncés (`aria-live`).
- Zones de progression avec `role="progressbar"` et valeurs.
- Tableaux avec en-têtes et résumé.
- Flèches pour naviguer dans la grille (phase 2) ; au minimum Tab.
- Respect de `prefers-reduced-motion`.
- Tests clavier manuels dans la Definition of Done des lots UI.

## 15. Performance perçue

- Ne pas charger l'arborescence complète.
- Ne pas charger les vignettes d'images par défaut.
- Ne pas vérifier toutes les archives au chargement de la page.
- Paginer les listes et les journaux.
- Utiliser des squelettes plutôt qu'un spinner plein écran.
- Les actions courtes répondent en moins de 300 ms côté serveur ; au-delà,
  afficher un état d'attente.
- Les opérations longues ont un bouton d'annulation ou un message honnête.

## 16. Contenus et ton

- Tutoiement ou vouvoiement ? **Vouvoiement** pour l'interface publique.
- Messages directs, sans jargon : « Le fichier a été enregistré. », « Le nom
  est déjà utilisé dans ce dossier. ».
- Les erreurs techniques sont traduites : « La connexion à la base a échoué.
  Vérifiez les identifiants dans la configuration. ».
- Pas d'humour, pas d'emoji, pas de messages personnalisés.
- Les noms de fichiers sont affichés tels quels, échappés.
- Les dates sont au format `13/12/2026 10:05`.
- Les tailles sont formatées en français (`1,2 Go`).
- Les libellés de statut : En attente, En cours, Terminé, Terminé avec
  avertissements, En échec, Interrompu, Annulé.

## 17. Critères d'acceptation UI

- [ ] La navigation entre les écrans conserve la session et l'état attendu.
- [ ] Le menu contextuel, les modales et l'éditeur sont utilisables au clavier.
- [ ] L'éditeur ouvre plusieurs onglets, affiche l'état modifié et protège la
  fermeture.
- [ ] Les actions destructives demandent une confirmation explicite.
- [ ] Les erreurs API sont lisibles, avec un identifiant de requête.
- [ ] Les états vides, chargements et erreurs sont dessinés.
- [ ] Aucune couleur seule ne porte une information.
- [ ] Le rendu reste correct de 900 px à 1 920 px.
