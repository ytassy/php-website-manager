# 15 — Identité visuelle et ressources graphiques

## 1. Rôle des ressources fournies

Les fichiers de `Docs/ressources/` constituent l'**identité visuelle** du
projet :

- le logo complet (symbole + mot-symbole `php-website-manager`) ;
- l'icône applicative (fenêtre de code + engrenage) ;
- le favicon simplifié.

Ils ne constituent **pas** un jeu d'icônes d'interface. Les icônes de
l'interface (dossiers, fichiers, actions, navigation) restent des icônes
Bootstrap Icons, homogènes en taille, en trait et en couleur. Le logo n'est
jamais utilisé comme pictogramme d'un bouton.

## 2. Inventaire

| Fichier | Dimensions | Format | Fond | Usage prévu |
| --- | --- | --- | --- | --- |
| `icon_hq.webp` | 1358 × 850 | WebP alpha | Transparent | Logo complet haute résolution ; source principale. |
| `icon.webp` | 799 × 500 | WebP alpha | Transparent | Logo complet standard ; documentation, écrans. |
| `icon_fond_blanc_hq.webp.webp` | 1358 × 850 | WebP | Blanc | Logo haute résolution pour fond clair ; à renommer `icon_fond_blanc_hq.webp`. |
| `icon_fond_blanc.webp` | 799 × 500 | WebP | Blanc | Logo standard pour README, connexion, fonds clairs. |
| `fav_icon_hd.webp` | 511 × 500 | WebP alpha | Transparent (coins arrondis) | Icône applicative ; source des tailles PWA et du favicon. |
| `favicon.png` | 64 × 64 | PNG RGBA | Bleu | Favicon simplifié ; source des petites tailles. |

> Le fichier `icon_fond_blanc_hq.webp.webp` a une double extension. Il est
> conservé tel quel ; la version renommée sera utilisée au lot 1. Aucun fichier
> source n'est supprimé.

![Logo PHP Website Manager](ressources/icon_fond_blanc.webp)

![Icône applicative](ressources/fav_icon_hd.webp)

## 3. Déclinaisons et rôles

| Contexte | Ressource | Règle |
| --- | --- | --- |
| Page de connexion | Logo complet, fond blanc | Largeur 320–420 px, centré, sans ombre. |
| Barre supérieure | Icône applicative + texte « PHP Website Manager » | Icône 28–32 px ; le logo complet est trop large. |
| README / documentation | `icon_fond_blanc.webp` | Jamais sur fond sombre sans variante dédiée. |
| Favicon navigateur | `favicon.png` puis déclinaisons 16/32 px | Ne pas utiliser le logo complet. |
| Icône PWA / écran d'accueil | `fav_icon_hd.webp` → 192/512 px | Version `maskable` avec fond bleu plein. |
| Partage social | Logo sur fond blanc, 1200 × 630 | Optionnel ; pas de texte marketing inventé. |
| Pied de page / à propos | Logo complet | Alt = « PHP Website Manager ». |

## 4. Palette

Couleurs relevées dans les fichiers fournis :

| Couleur | Hex | Rôle | Usage |
| --- | --- | --- | --- |
| Bleu nuit | `#252D78` | Primaire | Boutons principaux, titres, navigation active. |
| Bleu nuit profond | `#1E2550` | Texte fort | Corps de texte, en-têtes. |
| Lavande claire | `#D5D9F3` | Surface | Sélection, badges, fonds secondaires. |
| Turquoise | `#13B7BE` | Accent décoratif | Traits, illustrations, états informatifs ; jamais texte normal sur blanc. |
| Bleu-vert | `#2382B0` | Accent secondaire | Icônes larges, graphiques, survols. |
| Bleu icône | `#003FA5` | Icône applicative | Réservé au favicon et à l'icône PWA. |
| Blanc | `#FFFFFF` | Surface | Fond des cartes et du logo sur fond blanc. |
| Fond application | `#F7F8FC` | Surface | Arrière-plan général. |
| Succès | `#198754` | Statut | Succès, sauvegarde terminée. |
| Avertissement | `#B58100` | Statut | Avertissements, archives partielles. |
| Danger | `#B02A37` | Statut | Erreurs, suppressions. |

Contrastes vérifiés :

- `#252D78` sur blanc : 12,2:1 ;
- blanc sur `#252D78` : 12,2:1 ;
- `#1B6A8F` (liens) sur blanc : 6,0:1 ;
- `#2382B0` sur blanc : 4,3:1 (grands textes, icônes uniquement) ;
- `#13B7BE` sur blanc : 2,5:1 (décoratif uniquement).

Le lien texte utilise `#1B6A8F` plutôt que `#2382B0` pour rester conforme AA.
Le turquoise `#13B7BE` ne porte jamais une information seule : il accompagne
une icône ou un libellé.

## 5. Règles d'utilisation

### À faire

- Conserver les proportions et l'espace de protection (au moins 25 % de la
  hauteur du symbole).
- Utiliser le logo complet à partir de 160 px de large ; en dessous, utiliser
  l'icône.
- Utiliser la version fond blanc sur un fond chargé ou une image.
- Écrire `PHP Website Manager` en texte à côté de l'icône dans la barre
  supérieure ; le mot-symbole du logo est en minuscules, le nom affiché reste
  lisible.
- Fournir un texte alternatif : `alt="PHP Website Manager"` lorsque le logo
  est le seul contenu ; `alt=""` lorsqu'un texte adjacent porte déjà le nom.
- Vérifier le rendu à 100 %, 200 % et en contraste élevé.

### À ne pas faire

- Déformer, étirer, incliner, recadrer ou ajouter une ombre portée.
- Changer les couleurs du logo ou du favicon.
- Poser le logo transparent sur un fond sombre : le bleu nuit disparaît.
- Utiliser le logo complet comme icône de dossier, de fichier ou de bouton.
- Utiliser le favicon bleu `#003FA5` comme couleur d'interface générale.
- Remplacer le mot-symbole par une autre police ou un autre texte.
- Générer un SVG « vectorisé » automatiquement à partir du PNG/WebP : le
  résultat serait approximatif.

## 6. Déclinaisons techniques

Les sources restent dans `Docs/ressources/`. Les fichiers servis par
l'application sont générés à partir d'elles :

| Fichier public | Taille | Source |
| --- | --- | --- |
| `favicon-16.png` | 16 × 16 | `favicon.png` |
| `favicon-32.png` | 32 × 32 | `favicon.png` |
| `apple-touch-icon.png` | 180 × 180 | `fav_icon_hd.webp` |
| `icon-192.png` | 192 × 192 | `fav_icon_hd.webp` |
| `icon-512.png` | 512 × 512 | `fav_icon_hd.webp` |
| `icon-maskable-512.png` | 512 × 512 | `fav_icon_hd.webp`, fond bleu plein |
| `site.webmanifest` | — | Déclaration PWA minimale |

- Le favicon peut être servi en PNG (`<link rel="icon" type="image/png">`) ;
  un `.ico` 16/32/48 est optionnel pour les navigateurs anciens. S'il est
  produit, il est généré en CI, pas à la main.
- L'icône `maskable` ajoute une marge de sécurité et un fond plein : les coins
  arrondis de l'icône source ne doivent pas être rognés par le masque.
- La génération utilise `sharp` (dev/CI, Apache-2.0) dans un script
  `scripts/build-icons.mjs`, exécuté par `npm run build` ou une commande
  dédiée. Aucun outil graphique propriétaire n'est requis.
- Les fichiers générés sont inclus dans la release, pas versionnés dans le
  dépôt. En développement, Vite ou le script les produit avant le démarrage.
- `public/site.webmanifest` déclare au minimum : nom, nom court, icônes 192 et
  512, `start_url`, `display: standalone`, `background_color: #F7F8FC`,
  `theme_color: #252D78`.

## 7. Intégration dans l'interface

- **Connexion** : logo complet centré, 360 px, sur carte blanche ; sous-titre
  « Gestionnaire de fichiers et de sauvegardes » en texte, pas dans l'image.
- **Barre supérieure** : icône 28 px, texte « PHP Website Manager », navigation
  à droite. Sur petit écran, seul le symbole reste.
- **Favicon** : déclinaisons ci-dessus, plus `theme-color` `#252D78`.
- **Page 404 / erreur** : logo discret en haut, message utile, pas de mascotte.
- **README** : logo fond blanc en haut, largeur 480 px.
- **E-mails 2FA** : pas de logo lourd ; un texte propre et, éventuellement, une
  image hébergée par l'application. L'e-mail ne doit pas dépendre d'un CDN.
- **Capture d'écran / documentation** : utiliser le logo réel, jamais une
  approximation.

## 8. Accessibilité

- Le logo est décoratif lorsqu'il accompagne le nom en texte ; sinon il porte
  un texte alternatif.
- Les couleurs de statut ne sont jamais seules : libellé + icône + couleur.
- La palette respecte AA pour le texte ; les accents turquoise sont décoratifs.
- Le favicon n'a pas de texte alternatif.
- Pas de clignotement, pas d'animation du logo.
- Le contraste du logo sur son fond est vérifié dans les deux thèmes prévus
  (v1 clair uniquement).

## 9. Licence et statut des fichiers

Le code est publié sous MIT. Le statut des fichiers d'identité visuelle doit
être explicité :

- option A (recommandée pour un projet personnel) : les assets sont inclus
  dans le dépôt et couverts par la même licence MIT ;
- option B : le code est MIT, mais le logo et le favicon restent la propriété
  du projet et ne sont pas réutilisables comme marque.

Tant que ce point n'est pas tranché, la documentation indique que les assets
sont fournis pour l'usage du projet et ne doivent pas être présentés comme une
marque tierce. Voir
[`13-QUESTIONS-OUVERTES.md`](13-QUESTIONS-OUVERTES.md), question Q36.

## 10. Nettoyage des fichiers

- Renommer `icon_fond_blanc_hq.webp.webp` en `icon_fond_blanc_hq.webp` lors de
  la copie vers les sources de build.
- Supprimer les métadonnées inutiles (aucune donnée personnelle, pas de profil
  colorimétrique propriétaire).
- Conserver les originaux haute résolution ; ne pas travailler uniquement sur
  les versions 64 px.
- Vérifier que les fichiers sont lisibles par les navigateurs cibles : WebP est
  supporté par les navigateurs modernes ; les favicons sont en PNG.
- Ne pas ajouter de fichiers de type `.psd`, `.ai` ou de polices propriétaires
  sans licence explicite.

## 11. Critères d'acceptation

- [ ] Le logo complet et l'icône applicative sont utilisés aux bons endroits.
- [ ] Le favicon et les icônes PWA sont générés à partir des sources fournies.
- [ ] La palette de l'interface est alignée sur le bleu nuit et le turquoise.
- [ ] Aucun logo n'est déformé, recoloré ou utilisé comme icône d'action.
- [ ] Les textes alternatifs sont corrects.
- [ ] Les contrastes des textes et des boutons sont conformes AA.
- [ ] Le README affiche le logo sans casser le rendu GitHub clair/sombre.
- [ ] Le statut de licence des assets est tranché.
