#!/usr/bin/env bash
# Build an installable release zip: dist/nexoforge-<version>.zip
# Production dependencies only (composer --no-dev), no tests or dev tooling.
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(sed -n 's/^ \* Version: *//p' plugin/nexoforge.php | tr -d '[:space:]')
[ -n "$version" ] || { echo "Cannot read the plugin version" >&2; exit 1; }

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
dest="$work/nexoforge"
mkdir -p "$dest" dist

rsync -a \
  --exclude vendor --exclude tests --exclude phpunit.xml.dist \
  --exclude .phpunit.result.cache --exclude '.DS_Store' \
  plugin/ "$dest/"

docker run --rm -u "$(id -u):$(id -g)" -v "$dest":/app -w /app \
  -e COMPOSER_HOME=/tmp/composer composer:2 \
  composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet

rm -f "$dest/composer.lock"
zip_path="$PWD/dist/nexoforge-$version.zip"
rm -f "$zip_path"
(cd "$work" && zip -qr "$zip_path" nexoforge)
echo "$zip_path"
