#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

version="$(php -r 'require "app/Support/Version.php"; echo WebsiteManager\Support\Version::CURRENT;')"
php -r 'require "app/Support/Version.php"; $v = json_decode(file_get_contents("version.json"), true); if (!is_array($v) || ($v["version"] ?? null) !== WebsiteManager\Support\Version::CURRENT) { fwrite(STDERR, "version.json ne correspond pas à app/Support/Version.php.\n"); exit(1); }'
php -r '$v = json_decode(file_get_contents("updater/removals.json"), true); if (!is_array($v) || !is_array($v["remove"] ?? null) || !array_is_list($v["remove"])) { fwrite(STDERR, "updater/removals.json est invalide.\n"); exit(1); }'
stage="$(mktemp -d)"
destination="$stage/php-website-manager-$version"

cleanup() { rm -rf "$stage"; }
trap cleanup EXIT

echo "Construction de la release $version"
rm -rf build
mkdir -p build "$destination/config" "$destination/var" "$destination/public"

# Dépendances de production et assets compilés.
composer install --no-dev --classmap-authoritative --no-interaction --prefer-dist
npm ci --no-audit --no-fund
npm run build

# Copie sélective : jamais de config réelle, var, node_modules ou Docker.
rsync -a --exclude='.git' --exclude='node_modules' --exclude='var/*' \
  --exclude='tools/download_backups/conf.php' \
  --exclude='tools/download_backups/backups' \
  --exclude='*.sync.lock' --exclude='*.part.*' \
  app bin public resources tools vendor updater "$destination/"
cp config/Configuration.sample.php config/users.sample.json config/users.README.md "$destination/config/"
cp .htaccess.sample.txt README.md INSTALL.md DEPLOYMENT.md SECURITY.md CONTRIBUTING.md CHANGELOG.md LICENSE version.json composer.json composer.lock "$destination/"
cp -a Docs "$destination/Docs"
chmod +x "$destination/bin/wm"
chmod 700 "$destination/config" "$destination/var"

archive="build/php-website-manager-$version.zip"
(
  cd "$stage"
  zip -qr "$root/$archive" "php-website-manager-$version"
)
sha256sum "$archive" > "$archive.sha256"
echo "Release : $archive"
echo "Somme   : $archive.sha256"
