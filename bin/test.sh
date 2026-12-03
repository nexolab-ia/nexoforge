#!/usr/bin/env bash
# Run the NexoForge PHPUnit suite inside the WordPress container (needs bin/setup.sh once).
# Extra arguments go to phpunit, e.g. bin/test.sh --filter PluginTest
set -euo pipefail
cd "$(dirname "$0")/.."

docker compose exec -T db mariadb -uroot -proot \
  -e 'CREATE DATABASE IF NOT EXISTS wordpress_test' >/dev/null

if [ ! -d plugin/vendor ]; then
  bin/composer.sh install --no-interaction --no-progress
fi

docker compose exec -T -w /var/www/html/wp-content/plugins/nexoforge wordpress \
  php vendor/bin/phpunit "$@"
