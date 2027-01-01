#!/usr/bin/env bash
# Runs the plugin on many kinds of host, several at a time, and prints one line per host.
#   matrix.sh [ROW ...]      rows are the names in ROWS below; default all
# Each row: a fresh store, the integration tests inside it, then a real ad click and order over HTTP.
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
free="$HERE/../prosper202-order-attribution"
logs="$P202_BED_DIR/matrix"; mkdir -p "$logs"

row() {
  local name php db wp wc hpos memory extra port result note='' store
  IFS='|' read -r name php db wp wc hpos memory extra <<<"$1"; port=$2; store="mx-$name"
  exec >"$logs/$name.log" 2>&1
  local storage=posts; [ "$hpos" = yes ] && storage=hpos
  finish() { echo "$name|$php|$db|$wp|$wc|$storage|$memory|$1|$2" > "$logs/$name.result"; "$HERE/bed/store.sh" down "$store" >/dev/null 2>&1; }
  # shellcheck disable=SC2086
  if ! "$HERE/bed/store.sh" up "$store" --port "$port" --php "$php" --db "$db" --wp "$wp" --wc "$wc" --hpos "$hpos" --memory "$memory" --plugins "$free" $extra; then finish fails 'the store did not come up with the plugin on'; return; fi
  if ! P202_BED_DIR=$P202_BED_DIR timeout 240 "$HERE/run-integration.sh" "$store" "$port"; then finish fails "integration tests: $(grep -E '^(Tests:|PHP Fatal)' "$logs/$name.log" | tail -1)"; return; fi
  note=$(grep -E '^(OK|Tests:)' "$logs/$name.log" | tail -1)
  if ! node "$HERE/e2e/smoke.js" "$store" "$port"; then finish fails "a real order over HTTP: $(tail -1 "$logs/$name.log")"; return; fi
  finish runs "$note"
}

rm -f "$logs"/*.result; port=8150
for line in $ROWS; do
  name=${line%%|*}
  if [ $# -gt 0 ]; then case " $* " in *" $name "*) ;; *) continue;; esac; fi
  while [ "$(jobs -rp | wc -l)" -ge "$PARALLEL" ]; do wait -n; done
  ( row "$line" "$port" ) &
  port=$((port + 1))
done
wait
printf '%s\n' 'host|php|database|wordpress|woocommerce|order_storage|memory|result|note'
cat "$logs"/*.result
! grep -q '|fails|' "$logs"/*.result
