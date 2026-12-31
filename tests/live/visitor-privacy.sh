#!/bin/bash
# The tracking domain's privacy page (tracking202/static/privacy.php) as a
# visitor's browser uses it: its id, a copy, the opt-out and what the next
# click then does, a request to be deleted, and what the page refuses. Then
# what a stranger's pixel can and cannot do to someone else's data.
#
#   P202_BASE, P202_API_KEY   the instance and its admin's key
#   P202_TRACKER              a tracker's public id (t202id)
#
# Clicks once more per step on that tracker, so not on an account in use.
set -u
BASE=${P202_BASE:?}; KEY=${P202_API_KEY:?}; TRACKER=${P202_TRACKER:?}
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
has() { if grep -qF -- "$3" "$2"; then ok "$1"; else bad "$1: no [$3]"; fi; }
hasnt() { if grep -qF -- "$3" "$2"; then bad "$1: found [$3]"; else ok "$1"; fi; }

PAGE=$BASE/tracking202/static/privacy.php
UA='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36'
click() { curl -sS -o /dev/null -A "$UA" -b "$work/$1" -c "$work/$1" "$BASE/tracking202/redirect/dl.php?t202id=$TRACKER&t202kw=visitor-page"; }
page() { curl -sS -D "$work/head" -o "$work/page" -w '%{http_code}' -b "$work/$1" -c "$work/$1" "$PAGE"; }
proof() { sed -n 's/.*name="proof" value="\([^"]*\)".*/\1/p' "$work/page" | head -1; }
post() { # jar action [proof] [extra curl arguments]
    local jar=$1 do=$2 with=${3-$(proof)}
    shift; shift; [ $# -gt 0 ] && shift
    curl -sS -D "$work/head" -o "$work/page" -w '%{http_code}' -b "$work/$jar" -c "$work/$jar" \
        --data-urlencode "do=$do" --data-urlencode "proof=$with" "$@" "$PAGE"
}
vid() { awk '$6 == "p202vid" {print $7}' "$work/$1"; }

touch "$work/a" "$work/b" "$work/none"
echo "a browser without an id"
is 'the page answers' "$(page none)" 200
has 'it says there is no id' "$work/page" 'This browser has no visitor id here'
is 'and gives it none' "$(vid none)" ''

echo "its id and a copy"
click a; click a; click b
A=$(vid a)
is 'the click gave it one' "${#A}" 32
is 'the page answers' "$(page a)" 200
has 'it shows the id' "$work/page" "$A"
has 'no other site may frame it' "$work/head" "frame-ancestors 'none'"
hasnt 'it loads nothing' "$work/page" '<script'
is 'a copy downloads' "$(post a export)" 200
has 'as a file' "$work/head" 'attachment; filename="my-visits.json"'
is 'with this browser'"'"'s two visits' "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(d["visitor_id"], len(d["visits"]), d["complete"])' "$work/page")" "$A 2 True"

echo "what it refuses"
page a >/dev/null; P=$(proof)
is 'a post without the proof' "$(post a optout '')" 403
is 'another browser'"'"'s proof' "$(post b optout "$P")" 403
is 'a post from another site' "$(post a optout "$P" -H 'Sec-Fetch-Site: cross-site')" 403
is 'a post with another origin' "$(post a optout "$P" -H 'Origin: https://evil.example')" 403
is 'an action it has not' "$(post a erase "$P")" 422
is 'another method' "$(curl -sS -o /dev/null -w '%{http_code}' -X DELETE "$PAGE")" 405
is 'and the id is still there' "$(vid a)" "$A"

echo "asked to be deleted"
page a >/dev/null
is 'the request is taken' "$(post a delete)" 200
has 'it says who carries it out' "$work/page" 'does not delete anything itself'
is 'the id is gone' "$(vid a)" ''
is 'the opt-out is set' "$(awk '$6 == "p202optout" {print $7}' "$work/a")" 1
curl -sS -H "Authorization: Bearer $KEY" "$BASE/api/v3/privacy/requests?state=received&limit=1" > "$work/requests"
ID=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["data"][0]["request_id"])' "$work/requests")
is 'the account sees where its page is' "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["visitor_page"].split("/tracking202/")[1])' "$work/requests")" static/privacy.php
is 'and what a deletion would take' "$(curl -sS -X POST -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' -d "{\"request_id\": $ID}" \
    "$BASE/api/v3/privacy/delete?dry_run=1" | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["would_delete"]["clicks"])')" 2
is 'which it carries out' "$(curl -sS -X POST -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' -d "{\"request_id\": $ID}" \
    "$BASE/api/v3/privacy/delete" | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["deleted"]["clicks"])')" 2

echo "the next click of a browser that opted out"
click a
is 'gets no id' "$(vid a)" ''
is 'nor with a yes on the link' "$(curl -sS -o /dev/null -A "$UA" -b "$work/a" -c "$work/a" "$BASE/tracking202/redirect/dl.php?t202id=$TRACKER&t202kw=visitor-page&p202_consent=1"; vid a)" ''
page a >/dev/null
has 'the page says so' "$work/page" 'You are opted out'
is 'it can be undone' "$(post a optin)" 200
click a
is 'and the next click gives an id again' "$(vid a | wc -c)" 33

echo "what a stranger can send"
api() { # method path [body]
    curl -sS -X "$1" -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' ${3:+-d "$3"} "$BASE/api/v3/$2"
}
read_json() { python3 -c 'import json,sys; d=json.load(sys.stdin); print(eval(sys.argv[1], {"d": d.get("data"), "len": len, "max": max}))' "$1"; }
clicks_of() { api POST 'privacy/delete?dry_run=1' "{\"visitor_id\": \"$1\"}"; }
# The pixel is in the page, so whoever reads the page has its token.
TOKEN=$(api GET conversions/postback-auth | read_json 'd["token"] or ""')
CUST=$(printf 'ada-%s@example.com' "$$" | sha256sum | cut -c1-64)
click v; V=$(vid v); click w; W=$(vid w)
MINE=$(clicks_of "$V" | read_json 'd["click_ids"][0]'); THEIRS=$(clicks_of "$W" | read_json 'd["click_ids"][0]')
api POST conversions "{\"click_id\": $MINE, \"payout\": \"5\", \"transaction_id\": \"live-$$\", \"customer_ref\": \"$CUST\", \"customer_ref_type\": \"email_sha256\"}" >/dev/null
curl -sS -o /dev/null "$BASE/tracking202/static/gpx.php?p202_token=$TOKEN&subid=$THEIRS&t202txid=w-$$&cust=$CUST&cust_type=email_sha256"
is 'an unsigned customer id on a pixel does not reach the customer' "$(clicks_of "$W" | read_json '(d["click_ids"], d["customer_ids"], [r["what"] for r in d["left_out"]][0])')" "([$THEIRS], [], 'customers')"
is 'nor the customer the stranger'"'"'s click' "$(api POST 'privacy/delete?dry_run=1' "{\"email_sha256\": \"$CUST\"}" | read_json '(d["click_ids"], d["left_out"][0]["ids"])')" "([$MINE], [$THEIRS])"
is 'unless the operator says they are one person' "$(api POST 'privacy/delete?dry_run=1' "{\"visitor_id\": \"$W\", \"include_linked\": true}" | read_json 'len(d["click_ids"])')" 2
echo "a browser that opted out gets no tracking cookie"
page v >/dev/null; post v optout >/dev/null
click v
is 'from a tracking link' "$(awk '$6 ~ /^(p202vid|tracking202)/ && $5 != 0 {print $6}' "$work/v" | sort -u)" ''

echo "a made-up request is turned down"
click x; page x >/dev/null; post x delete >/dev/null
ID=$(api GET 'privacy/requests?state=received&limit=1' | read_json 'd[0]["request_id"]')
is 'the operator dismisses it' "$(api POST privacy/requests/dismiss "{\"request_ids\": [$ID]}" | read_json '(d["dismissed"], d["not_waiting"])')" "([$ID], [])"
is 'and it cannot be carried out' "$(curl -sS -o /dev/null -w '%{http_code}' -X POST -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' -d "{\"request_id\": $ID}" "$BASE/api/v3/privacy/delete")" 409

echo "abuse"
code=
for _ in $(seq 1 12); do code=$(post b export x); done
is 'more than ten posts a minute from one address' "$code" 429

echo
[ "$fails" -eq 0 ] && echo "visitor-privacy: all passed" || echo "visitor-privacy: $fails failed"
[ "$fails" -eq 0 ]
