# 16 — Mises à jour intégrées

## 1. Principe

L’application peut vérifier la dernière release GitHub puis préparer un
utilitaire de mise à jour autonome, servi depuis
`public/updater_<16 hex>/`. L’utilitaire remplace le code de l’application
sans toucher à `config/`, `var/`, `public/.htaccess`, `public/.htpasswd` ni
aux fichiers ajoutés à la main dans `public/`.

La mise à jour est volontairement **semi-automatique** :

1. le tableau de bord vérifie la disponibilité ;
2. l’administrateur clique « Préparer la mise à jour » ;
3. l’utilitaire télécharge, vérifie, décompresse et affiche le SHA-256 ;
4. l’administrateur contrôle le SHA et la liste des suppressions ;
5. il clique « Appliquer » ; les étapes 3 à 5 remplacent le code ;
6. le tableau de bord détecte le dossier temporaire et propose de le
   supprimer.

Aucun jeton d’authentification dédié n’est utilisé. L’accès à l’utilitaire
repose sur l’URL aléatoire et, si elle est activée, sur la protection HTTP
Basic de l’installation. Le contrôle d’origine, le verrou d’exécution et
l’absence de paramètre de version, d’URL ou de chemin limitent l’action à la
release préparée.

## 2. Configuration

```php
'updates' => [
    'enabled' => true,
    'repository' => 'https://github.com/ytassy/php-website-manager',
    'check_ttl_minutes' => 360,
],
```

| Clé | Rôle |
| --- | --- |
| `enabled` | Désactive le contrôle et la préparation. Laisser `false` en développement. |
| `repository` | URL GitHub `https://github.com/owner/repo`, éventuellement un fork. Seul `github.com` est accepté. |
| `check_ttl_minutes` | Durée du cache du contrôle (5 à 10080 minutes). |

Le service refuse la préparation depuis un checkout git (`.git` à la racine).
Le parcours complet nécessite que PHP puisse écrire dans la racine, `app/`,
`bin/`, `config/`, `public/`, `resources/`, `updater/` et `var/`, et que les
extensions `zip` et `curl` soient disponibles.

## 3. Contrôle de la dernière version

Le contrôle périodique lit :

```text
https://raw.githubusercontent.com/owner/repo/HEAD/version.json
```

`HEAD` désigne la branche par défaut, ce qui fonctionne aussi pour un fork.
Le fichier `version.json` est versionné à la racine du dépôt :

```json
{
  "version": "0.9.7",
  "tag": "v0.9.7"
}
```

`raw.githubusercontent.com` n’est pas l’API REST : le contrôle ne consomme
pas le quota de 60 requêtes/heure par IP. Le résultat est mis en cache
`check_ttl_minutes`. Si `version.json` est inaccessible et qu’aucun cache
n’existe, un seul appel de repli à l’API GitHub est effectué.

L’API GitHub n’est appelée **qu’à la préparation** d’une mise à jour, pour
obtenir l’URL de l’archive et son SHA-256. Comme l’API non authentifiée est
limitée à 60 requêtes/heure et que l’exemption des réponses `304` ne vaut
qu’avec un en-tête `Authorization`, le cache et `version.json` sont la vraie
protection. En cas de quota atteint, l’utilitaire utilise l’URL déterministe
de l’archive et de son fichier `.sha256`, qui ne passent pas par l’API.

## 4. Préparation

`updates.prepare` :

1. vérifie la configuration, les permissions, l’espace disque, ZIP et cURL ;
2. relit `version.json` (cache) et résout la release par l’API ;
3. récupère l’URL de l’archive et son `digest` SHA-256 (ou l’asset `.sha256`) ;
4. crée `var/updates/<id>/state.json` (0600) ;
5. copie `updater/` dans `public/updater_<id>/` (0755) ;
6. retourne l’URL de l’utilitaire et le SHA-256 attendu.

L’état contient la version courante, la release, l’URL et le SHA-256. Il est
privé : il reste dans `var/`, jamais dans `public/`.

## 5. Les cinq étapes

### 5.1 Téléchargement

L’utilitaire lit l’état, télécharge l’archive GitHub dans
`var/updates/<id>/release.zip.part`, vérifie la taille si elle est connue,
calcule le SHA-256 et compare avec la valeur attendue. En cas d’écart, le
fichier est supprimé et l’étape échoue avant toute modification.

### 5.2 Décompression

L’archive est décompressée par lots de 300 fichiers dans
`var/updates/<id>/release/`. Les entrées sont validées : pas de chemin absolu,
pas de `..`, pas de backslash, pas de NUL, pas de lien symbolique. La version
de `app/Support/Version.php` et la contrainte PHP de `composer.json` sont
vérifiées. `updater/removals.json` de la nouvelle release est lu et affiché.

**L’utilitaire s’arrête ici.** L’administrateur compare le SHA-256 attendu
avec la page GitHub et relit les suppressions avant de cliquer sur
« Appliquer ».

### 5.3 Préparation

- activation de `var/maintenance` (les points d’entrée répondent 503) ;
- renommage des anciens dossiers en `.old-<horodatage>` :
  `app`, `bin`, `Docs`, `resources`, `vendor`, `updater`, `public/assets`,
  `public/brand` — uniquement si la nouvelle release contient le remplacement ;
- suppression des chemins listés dans `updater/removals.json` ;
- aucune suppression dans `config/` ni dans `var/`, hors liste explicite.

### 5.4 Application

- déplacement des nouveaux dossiers (`app`, `bin`, `Docs`, `resources`,
  `vendor`, `updater`, `public/assets`, `public/brand`) ;
- copie du reste de `public/` par-dessus, sans supprimer les fichiers inconnus ;
- copie des fichiers d’exemple de `config/`, jamais `Configuration.php`,
  `users.json`, `users.json.*` ni `credentials/` ;
- copie des fichiers racine (`README.md`, `CHANGELOG.md`, `composer.json`,
  `version.json`, etc.) ;
- `public/.htaccess` : conservé. S’il diffère de celui de la release, la
  nouvelle version est écrite dans `public/.htaccess.new` et un avertissement
  demande une fusion manuelle ;
- `public/.htpasswd` et `public/.user.ini` : jamais touchés ;
- `bin/wm` en 0755.

### 5.5 Clôture

- vérification de `app/Support/Version.php`, `vendor/autoload.php`,
  `public/index.php`, `public/assets/.vite/manifest.json` et
  `config/Configuration.php` ;
- suppression des `.old-<horodatage>`, de l’archive et du staging ;
- invalidation OPcache si disponible ;
- retrait de `var/maintenance`, état `done`.

En cas d’échec aux vérifications finales, les `.old` sont conservés, l’état
passe à `error` et l’utilitaire propose « Réessayer ». Une restauration
manuelle reste possible par FTP en renommant les `.old` à la place des
nouveaux dossiers.

## 6. Suppressions explicites

Les dossiers générés (`public/assets`, `public/brand`) et les dossiers de code
sont remplacés en bloc : aucun fichier à lister. Pour les autres suppressions,
la release embarque `updater/removals.json` :

```json
{
  "remove": [
    "public/ancien-fichier.php",
    "public/old-feature/",
    "var/cache/ancienne-cle.json"
  ]
}
```

Règles :

- chemins relatifs, séparateur `/` ;
- uniquement sous `public/` ou `var/` ;
- au moins deux segments (interdit `public` ou `var` seuls) ;
- refus de `..`, des chemins absolus, du NUL, du backslash et des symlinks ;
- protection dure de `public/.htaccess`, `public/.htpasswd`,
  `public/.user.ini`, `public/updater_*`, `var/updates/` et `config/` ;
- chemin absent ignoré ; échec journalisé, la mise à jour continue ;
- liste affichée dans l’utilitaire avant l’application.

`public/` n’est donc pas comparé au contenu du ZIP : un fichier ajouté à la
main y reste, sauf s’il est explicitement listé.

## 7. Sécurité

- URL `public/updater_<16 hex>/` non devinable ; 64 bits d’aléa.
- Pas de paramètre de version, d’URL ou de chemin dans les requêtes : l’état
  préparé par le tableau de bord authentifié fixe la cible.
- `POST` uniquement pour les étapes, contrôle de l’origine et `Sec-Fetch-Site`,
  verrou `flock` contre deux exécutions simultanées.
- Aucun chargement de `vendor/autoload.php` ni de classe de `app/` : ces
  dossiers sont remplacés pendant l’exécution.
- SHA-256 vérifié avant décompression ; validation anti-zip-slip et refus des
  symlinks.
- Aucun secret dans `public/updater_*` : l’état est dans `var/`.
- HTTP Basic recommandé. Le bloc `<FilesMatch "^(index|api)\.php$">` de
  `public/.htaccess` couvre aussi `public/updater_<id>/index.php`, car
  `<FilesMatch>` porte sur le nom de fichier et s’applique aux sous-dossiers.
  Un exemple `<DirectoryMatch>` est fourni en commentaire dans
  `public/.htaccess`.
- Le SHA-256 attendu est fourni par l’API GitHub (`digest`) ou l’asset
  `.sha256`. Il protège contre un téléchargement altéré, pas contre une
  compromission du compte GitHub ou de la CI ; une signature de release
  pourra être ajoutée ultérieurement.

## 8. Nettoyage

Après la clôture, le dossier `public/updater_<id>/` reste en place pour
permettre le retour au tableau de bord. Le tableau de bord le détecte et
propose « Supprimer ». Le nettoyage supprime aussi
`var/updates/<id>/`. Il est refusé tant que l’état est actif (préparé, en
cours ou en attente) et récent ; `force` permet de passer outre.

## 9. Release et premier passage

- `scripts/build-release.sh` copie `updater/` et `version.json` dans l’archive.
- `version.json` doit rester synchronisé avec `app/Support/Version.php` ; le
  workflow de release et le script de build refusent un écart. Le tag de
  release doit correspondre à `Version.php`.
- La release `0.9.7` est la première à embarquer l’utilitaire. Une
  installation `0.9.6` ne peut donc pas s’auto-mettre à jour : la première
  mise à jour vers `0.9.7` se fait manuellement (archive ou FTP), puis les
  suivantes passent par l’interface.
- Le dossier `updater/` de la racine est remplacé par la nouvelle release ;
  la copie en cours d’exécution reste `public/updater_<id>/`.

## 10. Dépannage

| Symptôme | Cause probable |
| --- | --- |
| « Les mises à jour intégrées sont désactivées » | `updates.enabled=false`. |
| « Mise à jour indisponible depuis un checkout de développement » | `.git` présent à la racine. |
| « PHP ne peut pas écrire dans … » | Permissions du dossier indiquées ; corriger par FTP/panneau. |
| « Le SHA-256 ne correspond pas » | Archive altérée ou release modifiée ; ne pas appliquer. |
| « Quota GitHub atteint » | L’API a refusé ; réessayer après l’heure indiquée ou utiliser le repli `.sha256`. |
| « La release n’est pas encore publiée » | `version.json` est en avance sur la publication GitHub ; réessayer. |
| L’application répond 503 | `var/maintenance` présent ; rouvrir l’utilitaire pour reprendre ou supprimer le fichier après réparation. |
| Le dossier temporaire reste | Le supprimer depuis le tableau de bord après la clôture. |
