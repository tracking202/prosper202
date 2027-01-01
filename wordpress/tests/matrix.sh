#!/usr/bin/env bash
# Runs the plugin on many kinds of host, several at a time, and prints one line per host.
#   matrix.sh [ROW ...]      rows are the names in ROWS below; default all
# P202_PLUGIN_DIR and P202_TESTS_DIR are the plugin and the integration tests, by default the ones here. Both are copied
# once at the start, so every row tests the same code whatever is edited meanwhile; the line 'code' names it.
# Each row: a fresh store, the integration tests inside it, then a real ad click and order over HTTP
# and the owner's screens.
# The versions, order storage and memory printed are what the store's web server answers, and a row fails
# when they are not the ones asked for, when WP_DEBUG is off, or when a log names the plugin.
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
export P202_BED_DIR="${P202_BED_DIR:-${TMPDIR:-/tmp}/p202-bed}"
PARALLEL=${PARALLEL:-3}
# name|php|database|wordpress|woocommerce|order storage|memory|extra
ROWS='
oldest|7.4|mysql:5.7|6.4|8.2.4|no|128M|
php80|8.0|mariadb:10.3|6.5.5|8.9.3|yes|128M|
php81|8.1|mariadb:10.6|6.7.2|9.6.2|no|128M|
php82|8.2|mysql:8.0|6.8.3|10.3.6|yes|128M|
php83|8.3|mariadb:10.11|7.2|11.4.2|yes|128M|
php83posts|8.3|mariadb:10.11|7.2|11.4.2|no|128M|
php84|8.4|mysql:8.4|7.2|11.4.2|yes|128M|
php85|8.5|mariadb:11.4|7.2|11.4.2|yes|128M|
php74new|7.4|mariadb:10.6|7.2|11.4.2|yes|128M|
nocron|8.3|mysql:8.0|7.2|11.4.2|yes|128M|--no-cron
'
logs="$P202_BED_DIR/matrix"; mkdir -p "$logs"
code=$(mktemp -d "$logs/code.XXXXXX") && cp -R "${P202_PLUGIN_DIR:-$HERE/../prosper202-order-attribution}" "$code/prosper202-order-attribution" && cp -R "${P202_TESTS_DIR:-$HERE/integration}" "$code/integration" || exit 1
trap 'rm -rf "$code"' EXIT
export P202_PLUGIN_DIR="$code/prosper202-order-attribution" P202_TESTS_DIR="$code/integration"
state() { (cd "$1" && find . -type f "${@:2}" -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -c1-12); }
stamp="plugin $(state "$P202_PLUGIN_DIR"), tests $(state "$P202_TESTS_DIR" ! -name 'Pro[A-Z]*.php')"

row() {
  local name php db wp wc hpos memory extra port store box facts='' note='' engine got
  IFS='|' read -r name php db wp wc hpos memory extra <<<"$1"; port=$2; store="mx-$name"; box="p202bed-$store"
  exec >"$logs/$name.log" 2>&1
  local storage=posts; [ "$hpos" = yes ] && storage=hpos
  finish() { echo "$name|${facts:-not measured|||||||}|$1|$2" > "$logs/$name.result"; "$HERE/bed/store.sh" down "$store" >/dev/null 2>&1; }
  # shellcheck disable=SC2086
  if ! "$HERE/bed/store.sh" up "$store" --port "$port" --php "$php" --db "$db" --wp "$wp" --wc "$wc" --hpos "$hpos" --memory "$memory" --plugins "$P202_PLUGIN_DIR" $extra; then finish 'did not run' "the store did not come up with the plugin on: $(tail -1 "$logs/$name.log")"; return; fi
  if ! timeout 600 "$HERE/run-integration.sh" "$store" "$port"; then finish fails "integration tests: $(grep -E '^(Tests:|PHP Fatal)' "$logs/$name.log" | tail -1)"; return; fi
  note=$(grep -E '^(OK|Tests:)' "$logs/$name.log" | tail -1)
  if ! node "$HERE/e2e/smoke.js" "$store" "$port"; then finish fails "a real order over HTTP: $(tail -1 "$logs/$name.log")"; return; fi
  note="$note; $(tail -1 "$logs/$name.log")"

  docker cp -q "$HERE/bed/facts.php" "$box:/tmp/facts.php"
  docker exec "$box" sh -c "echo \"<?php require '/var/www/html/wp-load.php'; require '/tmp/facts.php';\" > /var/www/html/bed-facts.php"
  facts=$(curl -sS --max-time 60 "http://localhost:$port/bed-facts.php"); docker exec "$box" rm -f /var/www/html/bed-facts.php
  echo "facts: $facts"
  docker exec "$box" sh -c 'cd /var/www/html/wp-content && for log in debug.log php-errors.log; do [ ! -f $log ] || cp $log /tmp/; done; cd /tmp && grep -ih prosper202 debug.log php-errors.log 2>/dev/null | sort | uniq -c | sort -rn | head -40'
  engine=${db%%:*}; IFS='|' read -ra got <<<"$facts"
  if [ "${#got[@]}" -ne 8 ]; then facts=''; finish fails 'the store did not say what it runs on'; return; fi
  [ "$engine" = mariadb ] && engine=-MariaDB || engine=
  case "${got[0]} ${got[1]} ${got[2]} ${got[3]} ${got[4]} ${got[5]} ${got[6]}" in
    "$php".*" ${db#*:}."*"$engine $wp $wc $storage $memory on") ;;
    *) finish fails "asked for php $php, $db, wp $wp, wc $wc, $storage, $memory, WP_DEBUG on"; return;;
  esac
  if [ "${got[7]}" != 0 ]; then finish fails "${got[7]} log lines name the plugin ($logs/$name.log)"; return; fi
  finish runs "$note"
}

rm -f "$logs"/*.result; port=8150; started=0
for line in $ROWS; do
  name=${line%%|*}
  if [ $# -gt 0 ]; then case " $* " in *" $name "*) ;; *) continue;; esac; fi
  while [ "$(jobs -rp | wc -l)" -ge "$PARALLEL" ]; do wait -n; done
  ( row "$line" "$port" ) &
  port=$((port + 1)); started=$((started + 1))
done
wait
echo "code: $stamp"
printf '%s\n' 'host|php|database|wordpress|woocommerce|order_storage|memory|wp_debug|log_lines|result|note'
for line in $ROWS; do cat "$logs/${line%%|*}.result" 2>/dev/null; done
[ "$started" -gt 0 ] && [ "$(grep -l '|runs|' "$logs"/*.result | wc -l)" -eq "$started" ]
