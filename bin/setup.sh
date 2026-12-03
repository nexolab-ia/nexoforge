#!/usr/bin/env bash
# First-time setup of the NexoForge local stack: WordPress + Divi 5 + the plugin.
# Env: NEXOFORGE_PORT (default 8088), DIVI_ZIP (default ~/Downloads/Divi.zip).
# Without a Divi zip the Divi install is skipped (CI runs the tests that do not need Divi).
set -euo pipefail
cd "$(dirname "$0")/.."

PORT="${NEXOFORGE_PORT:-8088}"
DIVI_ZIP="${DIVI_ZIP:-$HOME/Downloads/Divi.zip}"

if [ -f "$DIVI_ZIP" ]; then
  INSTALL_DIVI=1
else
  INSTALL_DIVI=0
  echo "Divi zip not found: $DIVI_ZIP - skipping the Divi install (set DIVI_ZIP=/path/to/Divi.zip to include it)." >&2
  # Placeholder so the compose bind mount of the zip still resolves to a file.
  DIVI_ZIP=/dev/null
fi
export DIVI_ZIP

mkdir -p plugin
docker compose up -d --wait db wordpress

wp() { docker compose run --rm -T cli wp "$@"; }

# Wait until the WordPress container has copied core files into the volume.
for _ in $(seq 1 60); do
  if wp core version >/dev/null 2>&1; then break; fi
  sleep 2
done

if ! wp core is-installed >/dev/null 2>&1; then
  wp core install \
    --url="http://localhost:${PORT}" \
    --title="NexoForge Dev" \
    --admin_user=admin --admin_password=admin \
    --admin_email=admin@example.test --skip-email
fi

if [ "$INSTALL_DIVI" = 1 ]; then
  if ! wp theme is-installed Divi >/dev/null 2>&1; then
    wp theme install /tmp/Divi.zip
  fi
  wp theme activate Divi
fi
wp rewrite structure '/%postname%/' --hard
wp language core install es_ES --activate >/dev/null 2>&1 || true

if [ -f plugin/nexoforge.php ]; then
  [ -d plugin/vendor ] || bin/composer.sh install --no-interaction --no-progress
  wp plugin activate nexoforge
fi

echo "WordPress: http://localhost:${PORT}  (admin / admin)"
wp core version
wp theme list --status=active --fields=name,version
