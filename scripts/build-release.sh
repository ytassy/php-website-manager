#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

version="$(php -r 'require "app/Support/Version.php"; echo WebsiteManager\Support\Version::CURRENT;')"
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
  app bin public resources vendor "$destination/"
cp config/Configuration.sample.php config/users.sample.json config/users.README.md "$destination/config/"
cp README.md INSTALL.md DEPLOYMENT.md SECURITY.md CONTRIBUTING.md CHANGELOG.md LICENSE composer.json composer.lock "$destination/"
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
