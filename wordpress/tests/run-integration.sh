#!/usr/bin/env bash
# Integration tests inside a running test-bed store: run-integration.sh STORE PORT [phpunit arguments]
# The plugin under wordpress/ is copied into the store first, so the tests see the current code. P202_PLUGIN_DIR and
# P202_TESTS_DIR name other copies of the free plugin and of these tests.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BED_DIR="${P202_BED_DIR:-${TMPDIR:-/tmp}/p202-bed}"
store=$1; port=$2; shift 2
box="p202bed-$store"
tests="${P202_TESTS_DIR:-$HERE/tests/integration}"
for plugin in prosper202-order-attribution prosper202-order-attribution-pro; do
  docker exec "$box" test -d "/var/www/html/wp-content/plugins/$plugin" || continue
  docker exec "$box" rm -rf "/var/www/html/wp-content/plugins/$plugin"
  from="$HERE/$plugin"; [ "$plugin" = prosper202-order-attribution ] && from="${P202_PLUGIN_DIR:-$from}"
  docker cp -q "$from" "$box:/var/www/html/wp-content/plugins/$plugin"
done
docker exec "$box" rm -rf /tmp/integration
# Pro*.php test the paid plugin, so they go only into a store that has it.
skip=(); docker exec "$box" test -d /var/www/html/wp-content/plugins/prosper202-order-attribution-pro || skip=(--exclude='Pro[A-Z]*.php')
[ ${#skip[@]} -eq 0 ] || echo "left out, no paid plugin in this store: $(cd "$tests" && ls | grep -c '^Pro[A-Z].*\.php$') Pro*.php files"
docker exec "$box" mkdir /tmp/integration
tar -C "$tests" ${skip[@]+"${skip[@]}"} -cf - . | docker exec -i "$box" tar -xf - -C /tmp/integration
docker cp -q "$BED_DIR/dl/phpunit-9.phar" "$box:/tmp/phpunit.phar"
# --stderr: what PHPUnit prints would otherwise count as a page whose headers are out, where no cookie can be set.
docker exec -u www-data -e HOME=/tmp -e P202_STORE_HOST="localhost:$port" "$box" php -d memory_limit=512M /tmp/phpunit.phar \
  --stderr --bootstrap /tmp/integration/bootstrap.php --do-not-cache-result "$@" /tmp/integration 2>&1
