#!/usr/bin/env bash
# Run the NexoForge PHPUnit suite inside the WordPress container (needs bin/setup.sh once).
# Env: NEXOFORGE_TESTS_WITHOUT_DIVI=1 simulates a stack without Divi.
# Extra arguments go to phpunit, e.g. bin/test.sh --filter PluginTest
set -euo pipefail
cd "$(dirname "$0")/.."

docker compose exec -T db mariadb -uroot -proot \
  -e 'CREATE DATABASE IF NOT EXISTS wordpress_test' >/dev/null

if [ ! -d plugin/vendor ]; then
  bin/composer.sh install --no-interaction --no-progress
fi

# Propagate the no-Divi simulation flag; exec returns phpunit's exit code.
env_args=()
if [ -n "${NEXOFORGE_TESTS_WITHOUT_DIVI:-}" ]; then
  env_args+=(-e "NEXOFORGE_TESTS_WITHOUT_DIVI=$NEXOFORGE_TESTS_WITHOUT_DIVI")
fi

exec docker compose exec -T "${env_args[@]+"${env_args[@]}"}" -w /var/www/html/wp-content/plugins/nexoforge wordpress \
  php vendor/bin/phpunit "$@"
