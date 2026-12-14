# 05 — Gestionnaire de fichiers

## 1. Objectif et inspiration

Reproduire l'expérience d'un explorateur de fichiers de bureau — et de
KodExplorer — dans le navigateur :

- arborescence à gauche, contenu au centre ;
- présentation en icônes ou en liste ;
- sélection multiple, menu contextuel, glisser-déposer ;
- opérations immédiates (renommer, supprimer, compresser, extraire,
  permissions, télécharger) ;
- édition de code dans une **fenêtre flottante à onglets**, déplaçable et redimensionnable, y compris les
  fichiers `.htaccess`.

L'interface reste en français, sans surcharge de fonctions inutiles.

## 2. Fonctions retenues et exclues

| Fonction | v1 | Remarque |
| --- | --- | --- |
| Arborescence des racines configurables | Oui | Chargement paresseux, plusieurs racines. |
| Favoris (racines, dossiers, fichiers) | Oui | Par utilisateur. |
| Grille / liste, tri, fichiers cachés | Oui | Préférences locales. |
| Sélection simple, multiple, plage | Oui | Ctrl/Cmd, Shift, clic sur fond. |
| Menu contextuel | Oui | Voir §6. |
| Renommer | Oui | F2. |
| Déplacer par glisser-déposer | Oui | Interne, multi-sélection, entre racines. |
| Copier / couper / coller | Oui | Menu et raccourcis. |
| Nouveau dossier / nouveau fichier | Oui | Nom saisi dans une modale. |
| Téléverser fichiers et dossiers | Oui | Glisser-déposer OS, sélecteur, progression. |
| Télécharger fichier / dossier | Oui | Dossier = ZIP temporaire. |
| Compresser en ZIP | Oui | Sélection multiple. |
| Extraire un ZIP | Oui | Ici ou dans un sous-dossier, protection zip slip. |
| Permissions (chmod) | Oui | Presets + octal, avertissements. |
| Éditer du code (PHP, CSS, SCSS, JS, TXT, `.htaccess`, etc.) | Oui | CodeMirror 6, modale à onglets. |
| Aperçu image | Oui | Lightbox, sans exécution de HTML. |
| Partager | Non | Explicitement exclu. |
| Ouvrir dans le navigateur | Non | Explicitement exclu. |
| Recherche récursive de fichiers / dossiers | Non | Explicitement exclu. |
| Corbeille | Non | Suppression après confirmation. |
| Historique de versions des fichiers | Non | Sauvegardes du site couvrent ce besoin. |
| Gestion de liens symboliques | Non | Ignorés / refusés. |
| Édition WYSIWYG / aperçu HTML rendu | Non | Le code est édité, pas exécuté. |
| Terminal / commandes shell | Non | Aucune exécution. |

## 3. Disposition de l'écran

```text
┌──────────────────────────────────────────────────────────────────────────┐
│ Barre supérieure : marque | Fichiers | Sauvegardes | Restaurations | ... │
├───────────────────┬──────────────────────────────────────────────────────┤
│ FAVORIS           │ [←] [→] [↑] [⟳]  Accueil / site / wp-content / ...   │
│  ★ Racine         ├──────────────────────────────────────────────────────┤
│                   │ [Nouveau dossier] [Téléverser ▾]  [Grille|Liste]      │
│ ARBORESCENCE      ├──────────────────────────────────────────────────────┤
│  ▾ Site principal │  ┌──────┐  ┌──────┐  ┌──────┐  ┌──────┐             │
│    ▸ wp-content   │  │ 📁   │  │ 📁   │  │ 📄   │  │ 📄   │             │
│    ▸ uploads      │  │plugins│ │themes│ │.htaccess│ │index.php│        │
│  ▸ Site secondaire│  └──────┘  └──────┘  └──────┘  └──────┘             │
│                   │                                                      │
│ [Afficher cachés] │  12 éléments · 3 sélectionnés        [pagination]    │
└───────────────────┴──────────────────────────────────────────────────────┘
```

- Barre latérale redimensionnable (240–420 px), largeur mémorisée dans
  `localStorage`.
- En-tête de la barre latérale : section **Favoris**, puis **Arborescence**.
- Zone centrale : fil d'Ariane, barre d'outils, contenu, pied de zone.
- Pas de barre latérale sur les écrans Sauvegardes/Réglages.
- Desktop prioritaire ; sous 900 px, la barre latérale devient un panneau
  escamotable.

## 4. Arborescence et favoris

### 4.1 Racines

- Liste ordonnée selon la configuration.
- Chaque racine affiche une icône, son libellé et éventuellement un badge
  « lecture seule ».
- Un clic sélectionne la racine et liste son contenu.
- Le nœud se déplie indépendamment de la navigation : flèche de dépliage
  distincte du libellé.

### 4.2 Chargement paresseux

- `files.tree` renvoie uniquement les enfants d'un dossier demandé.
- Chaque nœud mémorise `loaded`, `loading`, `hasChildren` (indice fourni par
  l'API : présence d'au moins un sous-dossier) et `expanded`.
- Un dossier vide affiche « (vide) » désactivé, sans nouvel appel.
- Rafraîchissement : bouton global, ou rechargement du nœud après une
  opération.

### 4.3 Favoris

- Stockés par utilisateur dans `var/users/<id>/favorites.json`.
- Entrée : `{kind: root|dir|file, root_id, path, label, added_at}`.
- Ajout/retrait par l'étoile du menu contextuel ou l'en-tête d'un dossier.
- Les favoris de fichiers ouvrent l'éditeur ou le téléchargement selon le type.
- Un favori dont la cible n'existe plus est affiché grisé avec l'action
  « Retirer » ; l'API ne renvoie jamais une erreur bloquante pour un favori
  obsolète.
- Réordonnancement par glisser-déposer (phase 2) ; ordre alphabétique sinon.

## 5. Liste et grille

### 5.1 Grille

- Vignette compacte de 108 px de large, icône 2,25 rem, nom sur deux lignes maximum.
- Dossiers : icône dossier jaune ; fichiers : icône selon l'extension.
- Les images peuvent afficher une vignette uniquement si `thumbnails=true` et
  si une route de vignette légère existe (phase 2). Par défaut, icône de type.
- Une case à cocher apparaît au survol ou lorsque l'élément est sélectionné,
  comme dans KodExplorer.

### 5.2 Liste

Colonnes : nom, type, taille, date de modification, permissions (optionnel).
Tri client ou serveur ? Le tri est effectué côté serveur pour rester correct
sur les grandes paginations, avec un cache de la page courante.

### 5.3 Pagination / grandes listes

- `list_page_size` par défaut 1 000.
- L'API renvoie `total`, `page`, `has_more`.
- Un dossier de 1 000 entrées ou moins est affiché entièrement.
- Au-delà, le bouton **« Tout afficher »** charge l'intégralité du dossier ;
  les flèches de page restent disponibles pour revenir à une pagination de
  1 000 entrées.
- Le tri et le comptage sont faits par le serveur ; le fil d'Ariane reste
  cliquable pendant le chargement.

### 5.4 Sélection

- **Clic simple : sélectionne** l'élément, sans l'ouvrir, comme dans
  l'explorateur Windows.
- **Double-clic : ouvre** le fichier ou entre dans le dossier.
- Ctrl/Cmd + clic : ajout/retrait.
- Shift + clic : plage **depuis l'ancre** (le premier élément cliqué sans
  Shift), même après plusieurs Maj+clic successifs ; l'ancre ne se déplace
  pas tant que Shift reste enfoncé.
- Ctrl/Cmd + A : tout sélectionner sur la page chargée.
- Échap : désélectionner, fermer le menu.
- Clic sur le fond : désélectionner.
- **Sélection rectangulaire** : cliquer-glisser sur le fond dessine un
  rectangle bleu et sélectionne tous les fichiers/dossiers qu'il touche.
  Ctrl/Cmd enfoncé ajoute à la sélection existante au lieu de la remplacer.
- La **barre de sélection est toujours visible**, même vide, avec une hauteur
  fixe : le contenu ne se décale pas au premier clic. Elle affiche
  « Aucun élément sélectionné » ou « N sélectionné(s) ».
- Les actions du menu contextuel s'appliquent à toute la sélection.

### 5.5 Tri et affichage

- Tri : nom, type, taille, date ; ascendant/descendant.
- Dossiers avant fichiers par défaut (`directories_first`).
- Tri naturel insensible à la casse pour les noms.
- Option « Afficher les fichiers cachés », **cochée par défaut** ; préférence
  locale, non persistée côté serveur.
- Taille lisible (`o`, `Ko`, `Mo`, `Go`) ; date au format français.

## 6. Menu contextuel

### 6.1 Fichier ou sélection

| Entrée | Condition | Comportement |
| --- | --- | --- |
| Ouvrir / Modifier | 1 fichier éditable | Ouvre la modale d'édition. |
| Aperçu | 1 image ou 1 fichier texte non éditable | Lightbox ou lecture seule. |
| Télécharger | Toujours | Téléchargement direct ; dossier = ZIP. |
| Renommer | 1 élément, racine modifiable | Modale de saisie. |
| Copier | Sélection, racine modifiable | Mémorise la sélection dans le presse-papiers interne. |
| Couper | Sélection, racine modifiable | Idem + marque les éléments. |
| Coller en ignorant les conflits | Presse-papiers non vide | Copie/déplace sans toucher aux cibles existantes. |
| Coller en écrasant | Presse-papiers non vide | Remplace uniquement les fichiers en collision ; ne supprime pas les autres. |
| Supprimer | Sélection, racine modifiable | Confirmation ; confirmation renforcée pour dossier non vide. |
| Compresser en ZIP | Sélection | Crée une archive dans le dossier courant. |
| Compresser avec cryptage | Sélection | Archive ZIP AES-256 ; mot de passe demandé. |
| Extraire ici | 1 fichier `.zip` | Extrait dans le dossier courant. |
| Extraire ici l’archive cryptée | 1 fichier `.zip` | Demande le mot de passe puis extrait ici. |
| Extraire dans un dossier du même nom | 1 fichier `.zip` | Extrait dans un sous-dossier du nom de l’archive. |
| Permissions | 1 élément, racine modifiable | Modale chmod. |
| Ajouter aux favoris / Retirer | 1 élément | Met à jour les favoris. |
| Nouveau dossier | Dossier courant modifiable | Modale de création. |
| Nouveau fichier | Dossier courant modifiable | Modale nom + extension. |
| Rafraîchir | Toujours | Recharge le dossier. |
| Propriétés | 1 élément | Taille, dates, permissions, chemin relatif. |

### 6.2 Comportement

- Menu positionné au curseur, clampé dans la fenêtre ; fermeture au clic
  extérieur, à Échap, au défilement ou au changement de route.
- Entrées désactivées avec `aria-disabled` et explication dans une infobulle
  (« lecture seule », « sélection multiple »).
- Navigation clavier complète (flèches, Entrée, Échap) ; `Shift+F10` ou la
  touche Menu ouvre le menu sur l'élément sélectionné.
- Aucune action destructive sans confirmation.

## 7. Glisser-déposer

### 7.1 Interne

- Un élément ou une sélection peut être déposé sur un dossier de la grille, un
  nœud de l'arborescence, un fil d'Ariane ou le bouton « remonter ».
- Survol d'une cible valide : contour bleu ; cible invalide : curseur
  `not-allowed`.
- Une cible est invalide si elle est l'élément lui-même, un de ses descendants,
  l'un des dossiers sélectionnés (ou un descendant d'un dossier sélectionné),
  ou une racine en lecture seule. Le déplacement est alors bloqué en totalité,
  sans déplacement partiel.
- Pendant le survol, la cible valide est signalée par un liseré/fond bleu :
  nœuds de l'arborescence, dossiers de la grille, fil d'Ariane et zone centrale
  vide. Aucun indicateur n’est affiché pour un dépôt sans effet : dossier
  courant, élément sur lui-même, ou sous-dossier d’un élément sélectionné.
- Dépôt sur le dossier courant : sans effet (pas de déplacement inutile).
- Déplacement entre racines : `rename` si même système de fichiers, sinon
  copie récursive contrôlée puis suppression après succès complet. En cas
  d'échec, les copies partielles sont supprimées et l'original conservé.
- Conflit de nom : modale « Remplacer / Ignorer / Renommer » ; l'application
  ne remplace jamais silencieusement.

### 7.2 Depuis le système d'exploitation

- Dépôt de fichiers : upload multiple vers le dossier courant ou la cible
  survolée.
- Dépôt de dossiers : si le navigateur expose `DataTransferItem.webkitGetAsEntry`,
  parcours récursif et recréation de l'arborescence ; sinon, message explicite
  invitant à utiliser le sélecteur de dossier (`webkitdirectory`).
- Les fichiers vides sont acceptés si la configuration le permet.
- Progression par fichier (XHR) avec vitesse indicative ; possibilité
  d'annuler avant la fin.
- Les chemins internes du dossier déposé sont assainis ; aucun `..`, aucun
  chemin absolu.
- La page ne doit pas naviguer vers le fichier déposé (annulation de
  l'événement par défaut sur toute la zone).

## 8. Upload

- Bouton **Téléverser** avec menu : « Fichiers… », « Dossier… ».
- Tous les types de fichiers sont acceptés (PHP, `.htaccess`, ZIP, médias) ;
  aucune limite applicative supplémentaire. La seule limite est celle de PHP /
  de l'hébergement (`upload_max_filesize`, `post_max_size`).
- Pour un glisser-déposer de dossier ou une sélection multiple, une modale
  affiche la liste des fichiers, la taille, l'état et **une barre de
  progression par fichier** ; une barre globale récapitule l'avancement.
- Les fichiers sont envoyés un par un pour que la progression de chacun reste
  exacte ; le dossier d'accueil du dépôt est recréé côté serveur.
- Écrasement : case « Remplacer les fichiers existants », désactivée par
  défaut ; sinon conflit explicite.
- Après upload : rafraîchissement du dossier, conservation de la modale pour
  lire les résultats.
- Aucun upload dans une racine `read_only`.
- Un rejet serveur ne laisse aucun fichier partiel : écriture temporaire puis
  `rename`.

## 9. Opérations de fichiers

### 9.1 Création

- Nouveau dossier : nom validé (pas de séparateur, pas de `.`/`..`, pas de nom
  réservé, pas de doublon), création `0755` (ou umask).
- Nouveau fichier : nom + contenu vide ; si l'extension est éditable, ouverture
  facultative de l'éditeur.
- Les noms sont affichés et enregistrés en UTF-8. Un nom interdit produit un
  message clair.

### 9.2 Renommage

- Modale préremplie, sélection du nom sans l'extension pour les fichiers.
- Refus des collisions, sauf demande de remplacement.
- Un renommage de dossier met à jour les favoris et les onglets d'édition
  ouverts vers l'ancien chemin : les onglets sont fermés avec avertissement
  plutôt que de pointer vers un chemin inexistant.
- Un fichier en cours d'édition peut être renommé depuis un autre onglet : au
  moment d'enregistrer, le serveur renvoie un conflit ; l'interface propose
  d'enregistrer sous le nouveau nom ou d'écraser le nouveau contenu.

### 9.3 Copie, coupe, collage

- Presse-papiers interne (pas le presse-papiers système), avec indication du
  nombre d'éléments.
- Deux modes de collage : **ignorer les conflits** (cible existante conservée,
  opération signalée comme ignorée) et **écraser** (même nom remplacé ; les
  autres fichiers du dossier cible sont conservés).
- Un collage écrasant ne supprime jamais un dossier existant ni son contenu
  supplémentaire : il fusionne les arborescences et remplace les collisions.
- Copie : duplication récursive contrôlée, limites de taille et de nombre.
- Coupe : déplacement ; annulation du marquage à Échap.
- Collage dans un dossier non inscriptible : refus explicite.
- Collision : dialogue par élément ou « appliquer à tous ».

### 9.4 Suppression

- Confirmation simple pour un fichier ; confirmation renforcée pour un dossier
  non vide (« Supprimer définitivement 42 fichiers ? »).
- Suppression récursive contrôlée, sans suivi de liens.
- Un échec partiel est listé ; les éléments supprimés ne sont pas restaurés
  automatiquement.
- Les racines ne peuvent pas être supprimées.

### 9.5 Permissions

- Modale : permissions actuelles en notation symbolique et octale.
- Presets : `0644`, `0664`, `0600`, `0755`, `0775`, `0700`, plus saisie
  personnalisée `[0-7]{3,4}`.
- Avertissements :
  - `setuid`/`setgid`/`sticky` ;
  - permissions `0777` ;
  - fichier PHP accessible en écriture par tous ;
  - dossier sans permission d'exécution.
- Application uniquement à l'élément (pas récursive) ; option « appliquer aux
  sous-éléments » explicitement cochée, avec confirmation.
- Journalisation de l'ancienne et de la nouvelle valeur.

### 9.6 Téléchargement

- Fichier : flux direct, nom d'origine via `Content-Disposition`, taille
  annoncée.
- Dossier : ZIP temporaire dans `var/tmp`, nom `<dossier>.zip`, suppression
  après envoi. Limite de taille et nombre d'entrées ; si dépassement, message
  invitant à sauvegarder le dossier via le moteur de sauvegarde.
- Plusieurs fichiers : ZIP temporaire de la sélection.
- Aucun téléchargement depuis une racine non lisible.

## 10. Archives ZIP dans l'explorateur

- **Compresser** : sélection → `archive.zip` dans le dossier courant ; nom
  modifiable ; collision confirmée. Compression deflate avec `ZipArchive`.
- **Compresser avec cryptage** : archive **ZIP AES-256** ; une modale demande
  le mot de passe et sa confirmation juste avant la création. Le mot de passe
  n’est jamais stocké ni journalisé ; HTTPS est requis en production.
- **Extraire ici** : fichier `.zip` → dossier courant.
- **Extraire ici l’archive cryptée** : fichier `.zip` chiffré → dossier courant ;
  modale de mot de passe. Un mot de passe absent ou incorrect renvoie une
  erreur explicite et ne laisse aucun fichier partiel.
- **Extraire dans un dossier du même nom** : fichier `.zip` → sous-dossier du
  même nom (sans `.zip`).
- Validation de chaque entrée (chemin, type, taille, ratio) avant création ;
  extraction vers un temporaire puis déplacement.
- Un ZIP contenant un lien symbolique est refusé pour les entrées concernées,
  avec rapport.
- Les archives volumineuses peuvent être traitées en tâche d'arrière-plan
  (phase 2) ; en v1, une limite de taille configurable déclenche un message
  clair plutôt qu'un timeout silencieux.

## 11. Éditeur de code multi-onglets

### 11.1 Présentation

L'éditeur s'ouvre dans une **fenêtre flottante non bloquante**, au-dessus de l'explorateur ; on peut continuer à naviguer et ouvrir d'autres fichiers en onglets,
comme dans KodExplorer :

```text
┌──────────────────────────────────────────────────────────────────────────┐
│ ✎ .../site-principal/public/.htaccess                              [×]  │
├──────────────────────────────────────────────────────────────────────────┤
│ [💾] [↶] [↷] [🔍] [⇄] [⤢] [⚙]                                            │
│ ┌ .htaccess × ┐ ┌ custom.scss × ┐ ┌ index.php ● ┐                       │
│ │             │ │               │ │             │                       │
│ │ 1  <Files...│ │ 1  $couleur...│ │ 1  <?php... │                       │
│ │ 2  ...      │ │ ...           │ │ ...         │                       │
│ └─────────────┘ └───────────────┘ └─────────────┘                       │
├──────────────────────────────────────────────────────────────────────────┤
│ 12:4   Apache Conf   UTF-8   Tabulation : 4   LF        [Enregistrer]    │
└──────────────────────────────────────────────────────────────────────────┘
```

- Fenêtre flottante 1100 × 760 px par défaut, **déplaçable par sa barre de
  titre** et redimensionnable par la poignée inférieure droite ; bouton
  agrandir/restaurer (100vw × 100vh) et fermeture. Indépendante du conteneur
  `.app-main`. Double-clic sur la barre de titre pour agrandir/restaurer.
- Le fond de la fenêtre n’assombrit pas l’application et ne bloque pas les
  clics : l’explorateur reste utilisable. Un fichier texte ouvert en double-clic
  s’ajoute aux onglets de l’éditeur au lieu de rouvrir un aperçu.
- En-tête avec le chemin relatif, onglets, barre d’outils, pied de statut.
- Onglets des fichiers ouverts, dans l'ordre d'ouverture ; chaque onglet
  affiche le nom, une étoile ou un point si modifié, et une croix de fermeture.
- Le dernier onglet fermé ferme la modale.
- État des onglets conservé tant que la page n'est pas rechargée ; après
  rechargement, réouverture possible depuis l'historique local des fichiers
  récents (option).
- Un seul CodeMirror instancié, dont le contenu est remplacé au changement
  d'onglet, ou une instance par onglet (à trancher en implémentation selon les
  performances ; la conception privilégie une instance par onglet pour
  conserver l'état de défilement et l'historique d'annulation).

### 11.2 Contenu et langages

- CodeMirror 6, thème clair, numéros de ligne, repli de code, coloration
  syntaxique, recherche/remplacement, sélection multiple, indentation.
- Langages : PHP, HTML, XML, CSS, SCSS/Sass, Less, JavaScript/TypeScript,
  JSON, Markdown, YAML, SQL, Apache Conf (`.htaccess`), INI, texte brut.
- `.htaccess` et fichiers `htaccess` sans extension : mode Apache Conf par
  défaut, avec coloration des directives et des expressions `FilesMatch`.
- Un fichier sans extension connue s'ouvre en texte brut.
- Détection d'encodage : UTF-8 uniquement en v1 ; un fichier non UTF-8 ou
  binaire est refusé en édition avec un message et proposé au téléchargement.
- Fins de ligne : détection LF/CRLF, conservation à l'enregistrement, indication
  dans la barre d'état, possibilité de convertir.
- Taille maximale `max_edit_bytes` (2 Mo par défaut) ; au-delà, lecture seule
  et téléchargement.

### 11.3 Barre d'outils

| Action | Raccourci | Détail |
| --- | --- | --- |
| Enregistrer | Ctrl/Cmd + S | Enregistre l'onglet actif ; bloqué si aucune modification. |
| Tout enregistrer | Ctrl/Cmd + Maj + S | Enregistre tous les onglets modifiés. |
| Annuler / Rétablir | Ctrl/Cmd + Z / Y | Par onglet. |
| Rechercher | Ctrl/Cmd + F | Panneau CodeMirror. |
| Remplacer | Ctrl/Cmd + H | Panneau CodeMirror. |
| Aller à la ligne | Ctrl/Cmd + G | Saisie du numéro de ligne. |
| Formatage / indentation | — | Réindentation du document ou de la sélection. |
| Paramètres de l'éditeur | — | Taille de tabulation, espaces, retour à la ligne, thème. |
| Fermer | Échap | Ferme l'onglet actif avec confirmation si modifié. |

Les fonctions non demandées (aperçu navigateur, partage) ne sont pas présentes.

### 11.4 Barre d'état

Affiche, pour l'onglet actif :

- position `ligne:colonne` ;
- langage détecté (« Apache Conf », « PHP », « SCSS »…) ;
- encodage (`UTF-8`) ;
- taille de tabulation (`Tabulation : 4`) et mode espaces ;
- fin de ligne (`LF` / `CRLF`) ;
- état de synchronisation (« Enregistré », « Modifié », « Conflit »).

### 11.5 Enregistrement et conflits

1. À l'ouverture, l'API renvoie le contenu, le `sha256`, la taille, la date de
   modification et la fin de ligne.
2. À l'enregistrement, le client envoie `base_hash`.
3. Le serveur relit le fichier :
   - hash identique → écriture atomique, nouveau hash renvoyé ;
   - hash différent → `409 CONFLICT` avec le hash courant et la date.
4. L'interface propose :
   - « Recharger » (perd les modifications locales) ;
   - « Enregistrer par-dessus » (écrase, avec confirmation) ;
   - « Comparer » (diff visuel, phase 2) ;
   - « Annuler ».
5. L'enregistrement conserve les permissions existantes ; si le fichier a
   disparu, l'interface propose de le recréer ou d'enregistrer sous un autre
   nom.
6. Aucun autosave. Aucune écriture si le contenu n'a pas changé.

### 11.6 Fermeture et navigation

- Fermer un onglet modifié demande « Enregistrer / Ne pas enregistrer /
  Annuler ».
- Fermer la modale avec plusieurs onglets modifiés applique la même règle à
  chaque onglet ou propose « Tout enregistrer ».
- Quitter la page avec des onglets modifiés déclenche l'avertissement natif du
  navigateur (`beforeunload`).
- Un changement de route ou une déconnexion respecte la même protection.

### 11.7 Préférences

Préférences locales (par navigateur) : taille de tabulation, espaces vs
tabulations, retour à la ligne, thème clair (v1), affichage des caractères
invisibles. Elles sont appliquées par défaut aux nouveaux onglets.

## 12. API du gestionnaire de fichiers

| Action | Méthode | Paramètres principaux | Réponse |
| --- | --- | --- | --- |
| `files.roots` | POST | — | Racines autorisées (id, label, read_only). |
| `files.tree` | POST | `root`, `path` | Enfants (dossiers) + `has_more`. |
| `files.list` | POST | `root`, `path`, `page`, `sort`, `direction`, `show_hidden` | Entrées, fil d'Ariane, total. |
| `files.read` | POST | `root`, `path` | Contenu, hash, taille, mtime, EOL, langage. |
| `files.write` | POST | `root`, `path`, `content`, `base_hash`, `eol` | Nouveau hash, taille, mtime. |
| `files.create` | POST | `root`, `path`, `type` (`file`/`dir`), `name` | Entrée créée. |
| `files.rename` | POST | `root`, `path`, `new_name` | Nouvelle entrée. |
| `files.move` | POST | `root`, `paths[]`, `destination` | Résultats par élément. |
| `files.copy` | POST | `root`, `paths[]`, `destination` | Résultats par élément. |
| `files.delete` | POST | `root`, `paths[]` | Résultats par élément. |
| `files.chmod` | POST | `root`, `path`, `mode`, `recursive` | Ancienne/nouvelle permission. |
| `files.zip` | POST | `root`, `paths[]`, `name`, `destination` | Archive créée. |
| `files.unzip` | POST | `root`, `path`, `destination`, `mode` | Résultat, entrées ignorées. |
| `files.upload` | POST multipart | `root`, `path`, `files[]` | Résultats, erreurs. |
| `files.download` | GET | `root`, `path` | Flux fichier. |
| `files.download_zip` | GET | `root`, `paths[]` | Flux ZIP. |
| `files.favorites.list` | POST | — | Favoris de l'utilisateur. |
| `files.favorites.add` | POST | `kind`, `root`, `path`, `label` | Favori. |
| `files.favorites.remove` | POST | `id` | OK. |

Détail des contrats dans [`08-API.md`](08-API.md).

## 13. Sécurité des chemins et des opérations

Les règles complètes sont dans [`03-SECURITE.md`](03-SECURITE.md). Points
d'application pour ce module :

- toute action reçoit `root` (identifiant) + `path` relatif, jamais un chemin
  absolu ;
- résolution canonique + refus des liens symboliques à chaque étape ;
- vérification de l'inode après ouverture pour les lectures/écritures ;
- pas de suivi de lien lors des copies, suppressions, ZIP et extractions ;
- `chmod` refusé sur un lien ;
- `.htaccess` est éditable mais jamais exécuté par l'application ; il est
  affiché et enregistré comme un fichier texte ;
- aucun appel à `exec` pour lister, copier, zipper ou supprimer ;
- audit de chaque mutation avec racine + chemin relatif.

## 14. Performance

| Situation | Objectif |
| --- | --- |
| Listage d'un dossier de 1 000 entrées | < 300 ms côté serveur (hors réseau), première page. |
| Arborescence | Un appel par dépliage, pas de chargement récursif complet. |
| Éditeur 2 Mo | Ouverture < 1 s sur un poste courant ; pas de blocage de l'interface. |
| Upload 50 Mo | Progression visible, pas de timeout silencieux. |
| ZIP de 10 000 entrées | Limite explicite et message si dépassement. |
| Mémoire PHP | Le listage ne charge qu'une page ; le contenu d'édition est borné. |

Le serveur ne parcourt jamais l'arborescence entière pour afficher un dossier.
Les opérations récursives (copie, suppression, ZIP) comptent et bornent leurs
entrées avant de commencer lorsque c'est possible.

## 15. Accessibilité et clavier

- Tous les contrôles sont atteignables au clavier ; focus visible.
- Menu contextuel : rôle `menu`, entrées `menuitem`, navigation par flèches,
  Échap, focus restitué à l'élément déclencheur.
- Modales : piège de focus, `aria-modal`, titre, fermeture Échap, focus initial.
- Cases à cocher et sélections annoncées (`aria-selected`, `aria-checked`).
- Contraste conforme WCAG AA ; pas d'information portée uniquement par la
  couleur.
- Messages d'erreur associés aux champs ; annonces `aria-live` pour les
  opérations longues.
- Raccourcis : F2 renommer, Suppr supprimer, Entrée ouvrir, Ctrl/Cmd+S
  enregistrer, Ctrl/Cmd+A tout sélectionner, Échap annuler/fermer,
  Shift+F10 menu contextuel.
- Préférence `prefers-reduced-motion` respectée.

## 16. États et messages

| État | Affichage |
| --- | --- |
| Chargement du dossier | Squelette de cartes ou spinner discret ; fil d'Ariane actif. |
| Dossier vide | Icône, « Ce dossier est vide », actions Nouveau dossier / Téléverser. |
| Racine en lecture seule | Badge « Lecture seule » ; actions de mutation désactivées. |
| Erreur de chargement | Bandeau avec message et bouton « Réessayer ». |
| Session expirée | Modale « Session expirée » puis redirection vers la connexion, retour à la route initiale. |
| Conflit d'édition | Modale dédiée, jamais un écrasement silencieux. |
| Fichier trop volumineux | Message, proposition de téléchargement. |
| Fichier binaire | Message, proposition de téléchargement. |
| Opération longue | Modale de progression annulable si l'implémentation le permet. |

## 17. Critères d'acceptation du module

- [ ] Les racines configurées apparaissent, aucune autre n'est accessible.
- [ ] Un chemin `../`, un lien symbolique ou un chemin absolu est refusé et
  audité.
- [ ] Navigation, tri, pagination et sélection multiple fonctionnent au clavier
  et à la souris.
- [ ] Créer, renommer, déplacer, copier, supprimer, chmoder, uploader,
  télécharger, zipper et dézipper un élément fonctionne.
- [ ] Le glisser-déposer interne et depuis le système fonctionne, avec
  confirmation des conflits.
- [ ] L'éditeur ouvre plusieurs fichiers dans des onglets, colore PHP, CSS,
  SCSS, JS, JSON, HTML, SQL et Apache Conf, et enregistre `.htaccess`.
- [ ] Un conflit d'enregistrement est détecté et propose les choix prévus.
- [ ] Aucun fichier partiel ne subsiste après un échec d'upload ou d'écriture.
- [ ] Les actions sensibles sont auditées.
- [ ] Les tests de traversée, zip slip et lien symbolique passent.


## 18. Barre de sélection permanente

La barre située sous la barre d'outils est rendue en permanence, même sans
sélection, avec une hauteur fixe de 46 px. Elle affiche un texte d'aide quand
elle est vide. Son contenu défile horizontalement si la fenêtre est étroite.
Objectif : aucun décalage vertical du contenu au premier clic, donc un
double-clic fiable.
