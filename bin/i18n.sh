#!/usr/bin/env bash
# Regenerate the translation template, merge it into every .po and compile .mo/.json files.
set -euo pipefail
cd "$(dirname "$0")/.."

wp() { docker compose run --rm -T -w /var/www/html/wp-content/plugins/nexoforge cli wp "$@"; }

wp i18n make-pot . languages/nexoforge.pot --exclude=vendor,tests --slug=nexoforge
wp i18n update-po languages/nexoforge.pot languages/
wp i18n make-mo languages/
