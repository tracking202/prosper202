#!/usr/bin/env bash
# Integration tests inside a running test-bed store: run-integration.sh STORE PORT [phpunit arguments]
# The plugin under wordpress/ is copied into the store first, so the tests see the current code.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BED_DIR="${P202_BED_DIR:-${TMPDIR:-/tmp}/p202-bed}"
store=$1; port=$2; shift 2
box="p202bed-$store"
for plugin in prosper202-order-attribution prosper202-order-attribution-pro; do
  docker exec "$box" test -d "/var/www/html/wp-content/plugins/$plugin" || continue
  docker exec "$box" rm -rf "/var/www/html/wp-content/plugins/$plugin"
  docker cp -q "$HERE/$plugin" "$box:/var/www/html/wp-content/plugins/$plugin"
done
docker exec "$box" rm -rf /tmp/integration
docker cp -q "$HERE/tests/integration" "$box:/tmp/integration"
docker cp -q "$BED_DIR/dl/phpunit-9.phar" "$box:/tmp/phpunit.phar"
docker exec -u www-data -e HOME=/tmp -e P202_STORE_HOST="localhost:$port" "$box" php -d memory_limit=512M /tmp/phpunit.phar \
  --bootstrap /tmp/integration/bootstrap.php --do-not-cache-result "$@" /tmp/integration
