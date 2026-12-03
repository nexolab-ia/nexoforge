#!/usr/bin/env bash
# Run Composer for the plugin in a container (no host PHP needed).
set -euo pipefail
cd "$(dirname "$0")/../plugin"
exec docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app \
  -e COMPOSER_HOME=/tmp/composer composer:2 composer "$@"
