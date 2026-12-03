#!/usr/bin/env bash
# Benchmark create-content / update-content per step (S12.1) on the local stack (bin/setup.sh once).
# Usage: bin/bench-content.sh [RUNS=7]   -> Markdown table on stdout, progress on stderr.
# Every measured run is its own PHP process (like one MCP request); bin/bench/content-bench.php
# deletes what it creates and bin/bench/report.php builds the table. Nothing here is shipped.
set -euo pipefail
cd "$(dirname "$0")/.."

runs="${1:-7}"
docker compose up -d --wait >/dev/null 2>&1

# Runs inside the cli container: plugin + bin/bench mounted, 1 GB for the 1900-node renders.
# shellcheck disable=SC2016  # expanded inside the container, not here
inner='
set -eu
wpx() { php -d memory_limit=1024M /usr/local/bin/wp --path=/var/www/html eval-file /bench/content-bench.php "$@"; }
# The trap runs on any exit (also after a failure) and keeps the original exit status.
trap "wpx cleanup >/dev/null 2>&1 || echo \"bench cleanup failed: run bin/bench-content.sh again or: wp eval-file bin/bench/content-bench.php cleanup\" >&2" EXIT
wpx prepare
for size in small medium large; do
  for op in create update update-identical; do
    echo "$size $op" >&2
    for i in $(seq 1 "$RUNS"); do wpx measure "$size" "$op" || { echo "measure $size $op failed" >&2; exit 1; }; done
  done
done > /tmp/bench.jsonl
php /bench/report.php < /tmp/bench.jsonl
'
docker compose run --rm -T \
  -v "$PWD/bin/bench:/bench:ro" \
  -e RUNS="$runs" \
  --entrypoint sh cli -c "$inner" 2> >(grep -v '^ Container' >&2)
