#!/usr/bin/env bash
# Unit tests on the oldest and newest PHP the plugins support: run-unit.sh [phpunit arguments]
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BED_DIR="${P202_BED_DIR:-${TMPDIR:-/tmp}/p202-bed}"
PHAR="$BED_DIR/dl/phpunit-9.phar"
mkdir -p "$BED_DIR/dl"; [ -s "$PHAR" ] || curl -sSfL -o "$PHAR" https://phar.phpunit.de/phpunit-9.phar
status=0; pids=()
for php in ${PHP_VERSIONS:-7.4 8.3}; do
  docker run --rm -v "$HERE:/w:ro" -v "$PHAR:/phpunit.phar:ro" -w /tmp --entrypoint php "wordpress:php$php-apache" \
    -d error_reporting=E_ALL /phpunit.phar --bootstrap /w/tests/unit/bootstrap.php --do-not-cache-result "$@" /w/tests/unit > "/tmp/p202-unit-$php.$$" 2>&1 &
  pids+=($!:$php)
done
for entry in "${pids[@]}"; do
  wait "${entry%%:*}" || status=1
  echo "== PHP ${entry##*:}"; tail -n 40 "/tmp/p202-unit-${entry##*:}.$$"; rm -f "/tmp/p202-unit-${entry##*:}.$$"
done
exit $status
