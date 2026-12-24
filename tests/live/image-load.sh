#!/bin/bash
# The app image under click load, on the stack it ships with: MySQL as the
# compose files run it, memcached, and the image itself, in containers of
# their own that are removed afterwards. Nothing else is read or written.
#
#   tests/live/image-load.sh <image> [clicks per second (100)] [seconds (20)]
#
# First the answers the tuning could change (the API's key and routes, what is
# never served), then the load: every click has to be redirected and saved,
# and 95 in 100 answered within P202_LOAD_P95_MS (1000).
#
# P202_LOAD_WORKERS (150) is the container's P202_PHP_WORKERS. With few of
# them a slow machine shows whether an idle visitor holds one: 20 workers held
# 2 seconds a visitor, as mod_php's were, answer 10 clicks a second.
# Needs docker, python3 3.11+ and curl. In CI: docker-image.yml.
set -euo pipefail

IMAGE=${1:?usage: image-load.sh <image> [clicks per second] [seconds]}
RATE=${2:-100}
SECONDS_LONG=${3:-20}
P95=${P202_LOAD_P95_MS:-1000}
WORKERS=${P202_LOAD_WORKERS:-150}
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
# shellcheck source=tests/Support/offline.sh
. "$ROOT/tests/Support/offline.sh"
RUN=p202-load-$$
PASSWORD=$(od -An -tx1 -N16 /dev/urandom | tr -d ' \n')
DB=p202_load_test

cleanup() {
    status=$?
    if [ "$status" != 0 ]; then
        echo "--- web container's last lines" >&2
        docker logs --tail 30 "$RUN-web" >&2 2>&1 || true
    fi
    docker rm -f -v "$RUN-web" "$RUN-db" "$RUN-mc" >/dev/null 2>&1 || true
    docker network rm "$RUN" >/dev/null 2>&1 || true
    exit "$status"
}
trap cleanup EXIT

fail() { echo "FAIL $1" >&2; exit 1; }
mysql_q() { docker exec -i -e MYSQL_PWD="$PASSWORD" "$RUN-db" mysql -h127.0.0.1 -uroot -N "$DB" "$@"; }

docker network create "$RUN" >/dev/null
docker run -d --name "$RUN-mc" --network "$RUN" --network-alias memcached memcached:1.6-alpine >/dev/null
docker run -d --name "$RUN-db" --network "$RUN" --network-alias db \
    -e MYSQL_ROOT_PASSWORD="$PASSWORD" -e MYSQL_DATABASE="$DB" \
    mysql:8.0 --max-connections=400 --skip-log-bin >/dev/null
docker run -d --name "$RUN-web" --network "$RUN" -v "$ROOT/tests:/var/www/html/tests:ro" \
    -e MYSQL_ROOT_PASSWORD="$PASSWORD" -e MYSQL_DATABASE="$DB" -e DB_HOST=db -e MC_HOST=memcached \
    -e P202_PHP_WORKERS="$WORKERS" -e P202_TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12,192.168.0.0/16 "$IMAGE" >/dev/null
ready=
for _ in $(seq 90); do
    # Over TCP: the image's first server, which sets the password, listens on the socket alone.
    if mysql_q -e 'SELECT 1' >/dev/null 2>&1; then ready=1; break; fi
    sleep 1
done
[ -n "$ready" ] || fail "MySQL did not start"
WEB=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$RUN-web")

KEY=$(docker exec -e P202_TEST_DB_HOST=db -e P202_TEST_DB_USER=root -e P202_TEST_DB_PASS="$PASSWORD" \
    -e P202_TEST_DB_NAME="$DB" "$RUN-web" php /var/www/html/tests/Api/V3/fixtures/install-runner.php)
[ -n "$KEY" ] || fail "the install printed no API key"
mysql_q <<'SQL'
SET sql_mode = '';
SET @u = (SELECT MIN(user_id) FROM 202_users);
INSERT INTO 202_aff_campaigns SET aff_campaign_id = 1, aff_campaign_id_public = 1001, user_id = @u,
    aff_campaign_name = 'Load', aff_campaign_url = 'https://offer.invalid/?sid=[[subid]]', aff_campaign_payout = 1;
INSERT INTO 202_trackers SET tracker_id = 1, tracker_id_public = 1001, user_id = @u, aff_campaign_id = 1;
SQL

answers() { # <what> <expected status> <path> [curl options]
    local what=$1 want=$2 path=$3 got
    shift 3
    got=$(curl --noproxy '*' -s -m 20 -o /dev/null -w '%{http_code}' "$@" "http://$WEB$path" || true)
    [ "$got" = "$want" ] || fail "$what: $path answered $got, not $want"
    echo "PASS $what ($got)"
}
answers 'health' 200 /health/
answers 'an API route, with its key' 200 /api/v3/campaigns -H "Authorization: Bearer $KEY"
answers 'the API without a key' 401 /api/v3/campaigns
answers 'an address with a dot and a directory index' 200 /.well-known/skadnetwork/report-attribution/
answers 'an upgrade zip or export' 403 /202-config/temp/x.csv
answers 'the GeoIP database' 403 /202-config/geo/GeoLite2-City.mmdb
answers 'a dotfile' 403 /.env
answers 'a script that is not there' 404 /no-such-page.php
answers 'a directory with no index' 403 /documentation/images/

saved() { mysql_q -e 'SELECT COUNT(*) FROM 202_clicks'; }
CLICK='/tracking202/redirect/dl.php?t202id=1001'
answers 'one click' 302 "$CLICK"
# PHP-FPM answers the click before it saves it, so wait for the row.
before=0
for _ in $(seq 20); do
    before=$(saved)
    if [ "$before" -ge 1 ]; then break; fi
    sleep 0.5
done
[ "$before" = 1 ] || fail "one click sent, $before saved"
result=$(python3 "$ROOT/tests/live/image-load.py" "$WEB" 80 "$CLICK" "$RATE" "$SECONDS_LONG")
after=$(saved)
echo "$result"
echo "clicks saved: $((after - before))"
python3 - "$result" "$((after - before))" "$P95" <<'PY'
import json, sys
result, saved, limit = json.loads(sys.argv[1]), int(sys.argv[2]), int(sys.argv[3])
wrong = []
if result["statuses"] != {"302": result["sent"]} or result["failures"]:
    wrong.append(f"not every click was redirected: {result['statuses']} {result['failures']}")
if saved != result["sent"]:
    wrong.append(f"{result['sent']} clicks sent, {saved} saved")
if not result["ms"] or result["ms"]["p95"] > limit:
    wrong.append(f"95 in 100 were to be answered within {limit} ms: {result['ms']}")
print("\n".join("FAIL " + w for w in wrong) or "PASS the load")
sys.exit(1 if wrong else 0)
PY
