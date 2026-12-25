#!/bin/bash
# The raw p202vid is written nowhere: a browser holding a known id clicks,
# loads a landing page's requests, fires the pixels, uses the privacy page
# and sends requests the endpoints refuse; then the id is looked for in the
# whole database, the server's log, the temp files and the API's answers.
#
#   P202_BASE, P202_API_KEY         the instance and its admin's key
#   P202_TRACKER                    a tracker's public id (t202id)
#   P202_LOG                        the server's log and PHP error log
#   P202_DB, P202_DB_HOST, P202_DB_USER, P202_DB_PASS
#   P202_TMP                        where the server writes temp files (/tmp)
#
# With 202-config/.click-debug in the instance the click tracer is read too.
set -u
BASE=${P202_BASE:?}; KEY=${P202_API_KEY:?}; TRACKER=${P202_TRACKER:?}; LOG=${P202_LOG:?}; DB=${P202_DB:?}
BASE=${BASE%/}
work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT
here=$(cd "$(dirname "$0")" && pwd)
. "$here/privacy.sh"
p202_track_in_full "$BASE" "$KEY" || exit 1

fails=0
ok() { printf '  ok    %s\n' "$1"; }
bad() { printf '  FAIL  %s\n' "$1"; fails=$((fails + 1)); }
is() { if [ "$2" = "$3" ]; then ok "$1"; else bad "$1: got [$2], wanted [$3]"; fi; }
sql() { MYSQL_PWD=${P202_DB_PASS:-} mysql -h "${P202_DB_HOST:-127.0.0.1}" -u "${P202_DB_USER:-root}" -N "$DB" -e "$1"; }

touch "$work/start"
ID=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
UA='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36'
get() { curl -sS -o "$work/out" -A "$UA" -H "Cookie: p202vid=$ID" -w '%{http_code}' "$BASE/$1"; }

echo "the browser's requests"
is 'a click' "$(get "tracking202/redirect/dl.php?t202id=$TRACKER&t202kw=raw-id")" 302
CLICK=$(sql 'SELECT MAX(click_id) FROM 202_clicks')
[ "$CLICK" -gt 0 ] && ok "it is click $CLICK" || bad 'no click was recorded'
is 'the click is linked to a visitor by this id' "$(sql "SELECT COUNT(*) FROM 202_identity_observations WHERE click_id = $CLICK AND signal_type = 'vid'")" 1
for url in \
    "tracking202/static/px.php?amount=5" \
    "tracking202/static/gpx.php?amount=5&subid=$CLICK" \
    "tracking202/static/upx.php?amount=5&subid=$CLICK" \
    "tracking202/static/gpb.php?amount=abc&subid=$CLICK" \
    "tracking202/static/record.php?lpip=999999" \
    "tracking202/static/landing.php?lpip=999999" \
    "tracking202/redirect/dl.php?t202id=999999" \
    "tracking202/redirect/dl.php?t202id[]=x" \
    "tracking202/redirect/off.php?acip=1" \
    "tracking202/redirect/go.php" \
    "tracking202/redirect/rtr.php?t202id=999999" \
    "tracking202/redirect/lp.php?lpip=999999" \
    "tracking202/static/consent.php" \
    "tracking202/static/event.php"; do
    status=$(get "$url")
    [ "$status" != 000 ] && ok "$url answers $status" || bad "$url did not answer"
    grep -qF "$ID" "$work/out" && bad "$url answers with the id"
done

echo "the privacy page and the API"
is 'the visitors'"'"' page answers' "$(get tracking202/static/privacy.php)" 200
grep -qF "$ID" "$work/out" && ok 'and shows the visitor their own id' || bad 'it does not show the id'
api() { curl -sS -o "$work/api" -w '%{http_code}' -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' "$@"; }
is 'an export by the id' "$(api -d "{\"visitor_id\":\"$ID\"}" "$BASE/api/v3/privacy/export")" 200
grep -qF "\"click_id\":$CLICK" "$work/api" && ok 'it holds the click' || bad 'the export does not hold the click'
grep -qF "$ID" "$work/api" && bad 'the export holds the raw id' || ok 'and not the raw id'
is 'a malformed id is refused' "$(api -d "{\"visitor_id\":\"${ID}zz\"}" "$BASE/api/v3/privacy/export")" 422
for path in "clicks?limit=50" "clicks/$CLICK" "conversions?limit=50" "privacy/requests" "reports/summary?period=today"; do
    is "GET /$path" "$(api "$BASE/api/v3/$path")" 200
    grep -qF "$ID" "$work/api" && bad "/$path holds the raw id"
done

echo "where it could have been written"
MYSQL_PWD=${P202_DB_PASS:-} mysqldump --no-tablespaces --skip-lock-tables --hex-blob -h "${P202_DB_HOST:-127.0.0.1}" -u "${P202_DB_USER:-root}" "$DB" >"$work/dump" 2>"$work/dump.err" \
    || bad "the dump failed: $(cat "$work/dump.err")"
is 'the dump holds the click' "$(grep -c 'raw-id' "$work/dump" | awk '{print ($1 > 0)}')" 1
HEX=$(printf '%s' "$ID" | od -An -tx1 | tr -d ' \n')
B64=$(printf '%s' "$ID" | base64 -w0); B64=${B64%%=*}
for form in "$ID" "$HEX" "$B64"; do
    grep -qiF -- "$form" "$work/dump" && bad "the database holds the id as $form"
done
[ -s "$LOG" ] && grep -qF 'dl.php' "$LOG" && ok 'the log saw the click' || bad "$LOG did not see the click"
grep -qF "$ID" "$LOG" && bad 'the log holds the id' || ok 'the log does not hold the id'
found=$(find "${P202_TMP:-/tmp}" -path "$work" -prune -o -type f -newer "$work/start" -size -50M -exec grep -lF "$ID" {} + 2>/dev/null | head -5)
is 'no temp file holds it' "$found" ''

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; exit 1; fi
