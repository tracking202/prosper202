#!/bin/bash
# Live pass: an extension through a core upgrade (58NA, 3K0Y, DK0D, K86F).
#
# Installs this checkout into a directory and database of its own with the
# installer an operator runs, runs documentation/examples/conversion-counter
# as the extension's service over TLS, and drives both over HTTP, the cron
# job and the Go CLI:
#
#   0. a copy of the service with a secret of its own passes every check of
#      `p202 extension test`, and one started with another secret does not;
#   1. a signed manifest is installed and turned on; a click and a conversion
#      reach the service as a signed event; its page answers a slot token;
#   2. Prosper202 is upgraded to a later version, with a schema step of its
#      own: the same key, secret, settings and pages work, and the next
#      conversion is counted;
#   3. the extension is upgraded and taken back: its service migrates both
#      ways and loses nothing; a version whose records cannot go back is not
#      taken back;
#   4. Prosper202 is upgraded to one whose extension API it was not made for:
#      the upgrade is not held up, the extension is stopped (key, events and
#      pages), clicks are still recorded, and a version made for it starts it
#      again with the same credentials;
#   5. it is uninstalled: the service is told and deletes its records, and
#      the key is refused;
#   6. My Account > Extensions installs, turns on and removes an unsigned one
#      by its own forms.
#
# With a Playwright and a Chromium (tests/browser/README.md says where they
# are looked for) the frames are also opened in a browser; without, that part
# is reported as skipped.
#
# It cannot say what a real host's WHM/cPanel extension does.
#
# Everything runs in network and mount namespaces of its own, as an
# unprivileged user: the licence service is a stub inside them, nothing
# leaves the machine, and no address, hosts file or port outside is touched.
# So it needs root to start, and unshare, setpriv, socat, openssl, python3,
# mysql, curl, and go, P202_BIN or P202_RELEASE (which needs unzip). Takes
# about eight minutes, most of it waiting for the cron job's next minute.
#
#   P202_DB=p202_ext_live_test P202_DB_USER=p202 P202_DB_PASS=... \
#   P202_RUN_AS=nobody bash tests/live/extension-survives-upgrade.sh
#
# P202_DB is DROPPED and recreated. P202_DB_SOCKET is the server's socket
# (/var/run/mysqld/mysqld.sock). P202_KEEP=1 keeps the directory and database.
# P202_RELEASE is a release zip (build/scripts/package-release.sh) to install
# instead of this checkout, with the CLI inside it; the tests stay the checkout's.

set -uo pipefail

HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
DB=${P202_DB:-p202_ext_live_test}
DB_USER=${P202_DB_USER:-root}
DB_PASS=${P202_DB_PASS:-}
DB_SOCKET=${P202_DB_SOCKET:-/var/run/mysqld/mysqld.sock}
ADDR=6.7.8.9
SERVICE="https://$ADDR:8443"
# shellcheck source=tests/live/guard.sh
. "$HERE/guard.sh"
p202_require_scratch_db "$DB" || exit 2

if [ "${P202_INSIDE:-}" != 1 ]; then
    [ "$(id -u)" = 0 ] || { echo "root is required: the pass makes namespaces of its own" >&2; exit 2; }
    for tool in unshare setpriv socat openssl python3 mysql curl; do
        command -v "$tool" >/dev/null || { echo "$tool is required" >&2; exit 2; }
    done
    RUN_AS=${P202_RUN_AS:-nobody}
    [ "$(id -u "$RUN_AS")" != 0 ] || { echo "P202_RUN_AS must not be root" >&2; exit 2; }
    WORK=$(mktemp -d /tmp/p202-ext-live.XXXXXX) || exit 2
    BIN=${P202_BIN:-}
    if [ -n "${P202_RELEASE:-}" ]; then
        case "$(uname -m)" in x86_64) ARCH=amd64 ;; aarch64|arm64) ARCH=arm64 ;; *) echo "the release has no CLI for $(uname -m)" >&2; exit 2 ;; esac
        cp "$P202_RELEASE" "$WORK/release.zip" && unzip -p "$WORK/release.zip" "prosper202/go-cli/dist/linux-$ARCH/p202" > "$WORK/p202" \
            && chmod +x "$WORK/p202" || { echo "$P202_RELEASE is not a release zip" >&2; exit 2; }
    elif [ -n "$BIN" ]; then
        cp "$BIN" "$WORK/p202" || exit 2
    else
        (cd "$ROOT/go-cli" && go build -o "$WORK/p202" .) || { echo "the Go CLI did not build; set P202_BIN" >&2; exit 2; }
    fi
    printf '127.0.0.1 localhost my.prosper202.com\n' > "$WORK/hosts"
    chown -R "$RUN_AS" "$WORK"
    export P202_INSIDE=1 WORK RUN_AS ADDR HERE
    unshare -m -n bash -c '
        ip link set lo up && ip addr add "$ADDR/32" dev lo \
            && echo 0 > /proc/sys/net/ipv4/ip_unprivileged_port_start \
            && mount --bind "$WORK/hosts" /etc/hosts || exit 2
        exec setpriv --reuid="$(id -u "$RUN_AS")" --regid="$(id -g "$RUN_AS")" --clear-groups --no-new-privs \
            env -u HTTPS_PROXY -u HTTP_PROXY -u https_proxy -u http_proxy HOME="$WORK" TMPDIR="$WORK" \
            bash "$HERE/extension-survives-upgrade.sh"'
    STATUS=$?
    if [ "${P202_KEEP:-}" = 1 ]; then
        echo "kept: $WORK and database $DB"
    else
        case "$WORK" in /tmp/p202-ext-live.??????) rm -rf "$WORK" ;; esac
    fi
    exit "$STATUS"
fi

# --- inside, unprivileged ----------------------------------------------
cd "$WORK" || exit 2
PORT=8130
BASE="http://127.0.0.1:$PORT"
ID=com.example.conversion-counter
PASS=0; FAIL=0; PIDS=()
say()  { printf '\n\033[1m== %s\033[0m\n' "$1"; }
ok()   { PASS=$((PASS+1)); printf '  \033[32mPASS\033[0m %s\n' "$1"; }
bad()  { FAIL=$((FAIL+1)); printf '  \033[31mFAIL\033[0m %s\n' "$1"; }
eq()   { if [ "$1" = "$2" ]; then ok "$3"; else bad "$3 (got '$1' want '$2')"; fi; }
like() { case "$1" in *"$2"*) ok "$3" ;; *) bad "$3 (got '$(printf '%.300s' "$1")', want '$2' in it)" ;; esac; }
export MYSQL_PWD="$DB_PASS"
M()    { mysql -u "$DB_USER" -S "$DB_SOCKET" -N "$@"; }
Q()    { M "$DB" -e "$1"; }
json() { php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $d = is_array($d) ? ($d[$k] ?? null) : null; } echo is_bool($d) ? var_export($d, true) : (is_scalar($d) ? $d : json_encode($d));' "$1"; }
api()  { curl -s -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' "$@"; }
cli()  { ./p202 "$@" --json 2> cli.err; }
SERVICE_PID=
cleanup() {
    [ -n "$SERVICE_PID" ] && kill "$SERVICE_PID" 2>/dev/null
    [ -f site-run/php-server.pid ] && kill "$(cat site-run/php-server.pid)" 2>/dev/null
    for pid in "${PIDS[@]}"; do kill "$pid" 2>/dev/null; done
    [ "${P202_KEEP:-}" = 1 ] || M -e "DROP DATABASE IF EXISTS \`$DB\`" 2>/dev/null
}
trap cleanup EXIT
stop() { echo "stopped: $1" >&2; exit 2; }

say "an install of ${P202_RELEASE:-this checkout}, a licence stub and the extension's TLS address"
mkdir site-run || stop "no directory for the install"
if [ -n "${P202_RELEASE:-}" ]; then
    unzip -q release.zip -d unpacked && mv unpacked/prosper202 site || stop "$P202_RELEASE could not be unpacked"
    mkdir -p site/tests && cp -R "$ROOT/tests/fixtures" "$ROOT/tests/Support" site/tests/ || stop "the installer's script could not be copied"
else
    mkdir site && (cd "$ROOT" && tar --exclude=./.git --exclude=./go-cli --exclude=./202-config.php --exclude=./build/logs \
        --exclude=node_modules -cf - .) | tar -xf - -C site || stop "the checkout could not be copied"
fi
openssl req -x509 -newkey rsa:2048 -nodes -keyout ca.key -out ca.pem -days 1 -subj '/CN=p202 extension pass CA' 2>/dev/null || stop "no CA"
openssl req -newkey rsa:2048 -nodes -keyout tls.key -out tls.csr -subj '/CN=p202 extension pass' 2>/dev/null || stop "no key"
printf 'subjectAltName=IP:%s,DNS:my.prosper202.com\nbasicConstraints=CA:FALSE\nextendedKeyUsage=serverAuth\n' "$ADDR" > tls.cnf
openssl x509 -req -in tls.csr -CA ca.pem -CAkey ca.key -CAcreateserial -out tls.pem -days 1 -extfile tls.cnf 2>/dev/null || stop "no certificate"
mkdir ini && printf 'curl.cainfo=%s/ca.pem\nopenssl.cafile=%s/ca.pem\n' "$WORK" "$WORK" > ini/pass.ini
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$WORK/ini"
cat > licence.py <<'PY'
import http.server, json, ssl, sys
class Stub(http.server.BaseHTTPRequestHandler):
    def answer(self):
        self.rfile.read(int(self.headers.get('Content-Length') or 0))
        body = json.dumps({'code': 200, 'msg': 'Key valid', 'paid': True} if 'validate-customers-key' in self.path else {}).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)
    do_GET = do_POST = answer
    def log_message(self, *args):
        pass
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain('tls.pem', 'tls.key')
server = http.server.ThreadingHTTPServer(('127.0.0.1', 443), Stub)
server.handle_error = lambda *_: None  # a browser that hangs up is no failure
server.socket = context.wrap_socket(server.socket, server_side=True)
server.serve_forever()
PY
python3 licence.py & PIDS+=($!)
socat TCP-LISTEN:3306,bind=127.0.0.1,reuseaddr,fork "UNIX-CONNECT:$DB_SOCKET" & PIDS+=($!)
socat "OPENSSL-LISTEN:8443,bind=$ADDR,reuseaddr,fork,cert=tls.pem,key=tls.key,verify=0" TCP:127.0.0.1:8808 2>/dev/null & PIDS+=($!)
for _ in $(seq 20); do curl -s --cacert ca.pem https://my.prosper202.com/ >/dev/null && break; sleep 0.3; done
M -e "DROP DATABASE IF EXISTS \`$DB\`; CREATE DATABASE \`$DB\`" || stop "the database could not be made"
UI_PASS="ext-live-$(head -c8 /dev/urandom | od -An -tx1 | tr -d ' \n')"
KEY=$(cd site && P202_DB_HOST=127.0.0.1 P202_DB_PORT=3306 P202_DB_NAME="$DB" P202_DB_USER="$DB_USER" P202_DB_PASS="$DB_PASS" \
    P202_HTTP_PORT=$PORT P202_ADMIN_NAME=extlive P202_ADMIN_PASS="$UI_PASS" P202_EVAL_RUNTIME_DIR="$WORK/site-run" \
    bash tests/fixtures/agent-eval/ci/install-instance.sh 2> install.log) || { tail -5 site/install.log >&2; stop "the install failed"; }
CODE=$(php -r 'require $argv[1]; echo PROSPER202_VERSION;' site/202-config/version.php)
NEXT=$(php -r '$v = explode(".", $argv[1]); $v[2]++; echo implode(".", $v);' "$CODE")
AFTER=$(php -r '$v = explode(".", $argv[1]); $v[2]++; echo implode(".", $v);' "$NEXT")
eq "$(Q 'SELECT version FROM 202_version')" "$CODE" "Prosper202 $CODE is installed"
./p202 config set-url "$BASE" >/dev/null && ./p202 config set-key "$KEY" >/dev/null || stop "the CLI could not be set up"
# Writes are bound to this installation and account, which an AI agent running the pass must do.
WHO=$(cli whoami)
eq "$(printf '%s' "$WHO" | json data.url)/$(printf '%s' "$WHO" | json data.user_id)" "$BASE/$(Q 'SELECT MIN(user_id) FROM 202_users')" "the CLI is connected to it, as its owner"
P202_TASK_TARGET=$(printf '%s' "$WHO" | json data.task_target)
case "$P202_TASK_TARGET" in ''|null) stop "whoami gave no task target: $WHO" ;; esac
export P202_TASK_TARGET

LAST_MINUTE=
cron() {
    for _ in 1 2 3; do
        while [ "$(date +%Y%m%d%H%M)" = "$LAST_MINUTE" ]; do sleep 1; done
        LAST_MINUTE=$(date +%Y%m%d%H%M)
        (cd site && php 202-cronjobs/index.php) > cron.out 2>&1
        grep -q 'Processing Seconds Jobs' cron.out && return 0
    done
    bad "the minutely tier did not run in three minutes: $(head -c 300 cron.out)"
}
start_service() { # $1 api key, $2 signing secret, $3 the copy's name
    local name=${3:-counter}
    [ -n "$SERVICE_PID" ] && { kill "$SERVICE_PID"; wait "$SERVICE_PID" 2>/dev/null; }
    P202_URL="$BASE" P202_API_KEY="$1" P202_SIGNING_SECRET="$2" \
        python3 "$ROOT/documentation/examples/conversion-counter/service.py" 8808 "$name.sqlite3" 2>> "$name.log" &
    SERVICE_PID=$!
    for _ in $(seq 20); do curl -s --cacert ca.pem "$SERVICE/health" >/dev/null && return 0; sleep 0.3; done
    bad "the extension's service did not start: $(tail -3 "$name.log")"
}
manifest() { # $1 file, $2 version, $3 PHP that changes $m
    php -r '$m = json_decode(file_get_contents($argv[1]), true); $m["version"] = $argv[3]; $m["runtime"]["base_url"] = $argv[4]; eval($argv[5]);
        file_put_contents($argv[2], json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));' \
        "$ROOT/documentation/examples/conversion-counter/manifest.json" "$1" "$2" "$SERVICE" "${3:-}"
    cli extension sign "$1" --key-file signing.key >/dev/null || stop "$1 could not be signed: $(cat cli.err)"
}
convert() { # a visit through the redirect, then its conversion
    local status click
    status=$(curl -s -o /dev/null -w '%{http_code}' -A 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36' "$LINK")
    eq "$status" 302 "a visit is redirected"
    click=$(Q 'SELECT MAX(click_id) FROM 202_clicks')
    [ "$click" != "${LAST_CLICK:-}" ] && ok "and recorded as click $click" || bad "no new click"
    LAST_CLICK=$click
    eq "$(api -X POST "$BASE/api/v3/conversions" -d "{\"click_id\":$click,\"payout\":5,\"transaction_id\":\"live-$click\"}" | json data.click_id)" "$click" "its conversion is recorded"
}
counted() { python3 -c 'import sqlite3,sys; r=sqlite3.connect("counter.sqlite3").execute("SELECT COALESCE(SUM(conversions),0) FROM counts").fetchone(); print(r[0])'; }
view() { api "$BASE/api/v3/extensions/$ID" | json "$1"; }
as_extension() { curl -s -o self.json -w '%{http_code}' -H "Authorization: Bearer $EXT_KEY" "$BASE/api/v3$1"; }
frame() { curl -s -b jar -c jar -D frame.head -o frame.html -w '%{http_code}' "$BASE/202-account/extension-frame.php?extension=$ID&slot=$1&campaign_id=${2:-}"; }
slot_token() { # $1 slot, $2 campaign
    curl -s -b jar -c jar --data-urlencode "token=$(grep -o 'data-token="[^"]*"' frame.html | cut -d'"' -f2)" \
        --data-urlencode "extension=$ID" --data-urlencode "slot=$1" --data-urlencode "campaign_id=$2" "$BASE/202-account/extension-frame.php"
}
sign_in() {
    rm -f jar
    curl -s -c jar -b jar "$BASE/202-login.php" -o login.html
    curl -s -c jar -b jar -o /dev/null -w '%{http_code}' "$BASE/202-login.php" \
        --data-urlencode "token=$(grep -o 'name="token" value="[^"]*"' login.html | head -1 | sed 's/.*value="//; s/"$//')" \
        --data-urlencode "user_name=extlive" --data-urlencode "user_pass=$UI_PASS"
}
core_upgrade() { # $1 = from, $2 = to: the page an operator opens, its form posted as it is
    curl -s -c up.jar -b up.jar "$BASE/202-config/upgrade.php" -o up.html
    curl -s -c up.jar -b up.jar "$BASE/202-config/upgrade.php" -o upped.html \
        --data-urlencode "token=$(grep -o 'name="token" value="[^"]*"' up.html | head -1 | sed 's/.*value="//; s/"$//')"
    like "$(cat upped.html)" 'Success!' "the upgrade from $1 finishes"
    eq "$(Q 'SELECT version FROM 202_version')" "$2" "and the install is version $2"
}
# The next version of Prosper202, in the served copy: its number, and a step
# of the ladder that changes a table.
next_core() { # $1 from, $2 to, $3 the step's column
    php -r '[$f, $from, $to, $column] = array_slice($argv, 1);
        $v = "$f/202-config/version.php"; $s = file_get_contents($v); $n = str_replace("\x27$from\x27", "\x27$to\x27", $s, $c);
        if ($c !== 1) { exit("version.php"); } file_put_contents($v, $n);
        $u = "$f/202-config/functions-upgrade.php"; $s = file_get_contents($u); $mark = "        //This will enable p202 to downgrade";
        if (substr_count($s, $mark) !== 1) { exit("ladder"); }
        $step = "        if (\$prosper202_version == \x27$from\x27) {\n            if (_upgrade_query(\"ALTER TABLE 202_users_pref ADD COLUMN $column int NOT NULL DEFAULT 0\") !== false\n"
            . "                && _upgrade_query(\"UPDATE 202_version SET version=\x27$to\x27\") !== false) {\n                \$prosper202_version = \x27$to\x27;\n            }\n        }\n\n";
        $s = str_replace($mark, $step . $mark, $s); $tail = strpos($s, $mark);
        $s = substr($s, 0, $tail) . str_replace("\x27$from\x27", "\x27$to\x27", substr($s, $tail)); file_put_contents($u, $s);' site "$1" "$2" "$3" > next.err || stop "the next version could not be made"
    [ -s next.err ] && stop "the next version could not be made: $(cat next.err)"
    php -l site/202-config/functions-upgrade.php >/dev/null || stop "the next version does not parse"
    sleep 4   # the server reads a changed file within two seconds
}

say "0. the extension's service passes the publisher's own test"
php -r '$m = json_decode(file_get_contents($argv[1]), true); $m["runtime"]["base_url"] = $argv[2]; file_put_contents("tested.json", json_encode($m));' \
    "$ROOT/documentation/examples/conversion-counter/manifest.json" "$SERVICE"
printf 'whsec_%s' "$(openssl rand -base64 32)" > tested.secret
check() { SSL_CERT_FILE="$WORK/ca.pem" cli extension test tested.json --signing-secret-file tested.secret --install-url "$BASE" --with-hooks; }
start_service ext_none "$(cat tested.secret)" tested
CHECKED=$(check)
eq "$(printf '%s' "$CHECKED" | json data.result)/$(printf '%s' "$CHECKED" | json data.failed)/$(printf '%s' "$CHECKED" | json data.skipped)" passed/0/0 "every check was asked, and passed"
start_service ext_none "whsec_$(openssl rand -base64 32)" tested
eq "$(check | json data.result)" failed "a service that checks with another secret fails"
like "$(cat cli.err)" partial_failure "and the command says so in its exit"

say "1. a signed extension, installed and turned on with the CLI"
NETWORK=$(api -X POST "$BASE/api/v3/aff-networks" -d '{"aff_network_name":"Live"}' | json data.aff_network_id)
CAMPAIGN=$(api -X POST "$BASE/api/v3/campaigns" -d "{\"aff_network_id\":$NETWORK,\"aff_campaign_name\":\"Live campaign\",\"aff_campaign_url\":\"https://offer.example.com/?s=[[subid]]\",\"aff_campaign_payout\":5}" | json data.aff_campaign_id)
SOURCE=$(api -X POST "$BASE/api/v3/ppc-networks" -d '{"ppc_network_name":"Live source"}' | json data.ppc_network_id)
ACCOUNT=$(api -X POST "$BASE/api/v3/ppc-accounts" -d "{\"ppc_network_id\":$SOURCE,\"ppc_account_name\":\"Live account\"}" | json data.ppc_account_id)
TRACKER=$(api -X POST "$BASE/api/v3/trackers" -d "{\"aff_campaign_id\":$CAMPAIGN,\"ppc_account_id\":$ACCOUNT}" | json data.tracker_id)
LINK=$(api "$BASE/api/v3/trackers/$TRACKER/url" | json data.direct_url)
case "$LINK" in http*) ;; *) stop "no tracking link: $(api "$BASE/api/v3/trackers/$TRACKER/url")" ;; esac
FINGERPRINT=$(cli extension keygen --key-file signing.key | json data.fingerprint)
manifest one.json 1.0.0
eq "$(cli extension validate one.json | json data.compatible)" true "the manifest reads, and works with this version"
cli extension install one.json --grant conversions:read,campaigns:read >/dev/null
like "$(cat cli.err)" "$FINGERPRINT" "a signed one is refused until its publisher's key is trusted"
eq "$(cli extension install one.json --grant conversions:read,campaigns:read --trust-publisher-key "$FINGERPRINT" | json data.status)" installed "installed, and off"
ACTIVATED=$(cli extension activate $ID)
EXT_KEY=$(printf '%s' "$ACTIVATED" | json data.credentials.api_key)
SECRET=$(printf '%s' "$ACTIVATED" | json data.credentials.signing_secret)
eq "$(Q "SELECT COUNT(*) FROM 202_api_keys WHERE api_key = '$EXT_KEY'")" 0 "its key is not stored as it is"
start_service "$EXT_KEY" "$SECRET"
eq "$(cli extension health-check $ID | json data.status)" ok "its service answers"
eq "$(cli extension settings $ID --set label=Sales | json data.settings.label)" Sales "a setting is saved"
eq "$(as_extension /extensions/self)" 200 "its key reads what it was given"
eq "$(json data.settings.label < self.json)" Sales "the setting among it"
eq "$(as_extension /campaigns)" 200 "its key reads what it was granted"
eq "$(as_extension /users)" 403 "and not users"
eq "$(as_extension "/extensions/$ID")" 403 "nor the extensions of the account"
convert
cron
eq "$(counted)" 1 "the service was sent the conversion, and its check of the signature passed"
eq "$(sign_in)" 302 "the owner signs in"
eq "$(frame campaign.sidebar "$CAMPAIGN")" 200 "the campaign's frame is drawn"
like "$(cat frame.head)" "frame-src $SERVICE; frame-ancestors 'self'" "its policy frames the service's origin and nothing else"
like "$(cat frame.html)" 'sandbox="allow-scripts allow-forms allow-same-origin"' "sandboxed"
TOKEN=$(slot_token campaign.sidebar "$CAMPAIGN" | json token)
COUNT=$(curl -s --cacert ca.pem -H "Authorization: Bearer $TOKEN" "$SERVICE/ui/count")
eq "$(printf '%s' "$COUNT" | json count)/$(printf '%s' "$COUNT" | json campaign_id)/$(printf '%s' "$COUNT" | json label)" "1/$CAMPAIGN/Sales" "the slot token opens the service's page for this campaign"
eq "$(curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bearer $TOKEN" "$BASE/api/v3/campaigns")" 401 "and opens nothing of Prosper202's"
eq "$(frame campaign.sidebar 999999)" 404 "a campaign that is not the account's is refused"
eq "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/202-account/extension-frame.php?extension=$ID&slot=dashboard.widgets")" 302 "somebody not signed in is sent to sign in"

browser() { # $1 = what is expected in the frames, $2 = when
    local out
    if ! out=$(P202_BASE="$BASE" P202_USER=extlive P202_PASS="$UI_PASS" P202_CAMPAIGN="$CAMPAIGN" P202_EXPECT="$1" P202_EXTENSION="$ID" \
        P202_SERVICE="$SERVICE" P202_SHOTS="$WORK/shots" P202_SPKI="$(openssl x509 -in tls.pem -pubkey -noout | openssl pkey -pubin -outform der | openssl dgst -sha256 -binary | base64)" \
        node "$HERE/extension-frames-browser.js" 2>&1); then
        case "$out" in *'Could not load playwright'*|*'node: '*) printf '  SKIP the frames in a browser, %s: %s\n' "$2" "$(printf '%s' "$out" | head -1)"; return ;; esac
    fi
    printf '%s\n' "$out"
    PASS=$((PASS + $(printf '%s\n' "$out" | grep -c '^  PASS')))
    FAIL=$((FAIL + $(printf '%s\n' "$out" | grep -vc '^  \(PASS\|NOTE\)')))
}
browser '1 Sales' "before the upgrade"

say "2. Prosper202 is upgraded to $NEXT"
AS_IT_WAS="SELECT CONCAT_WS('/', e.installation_id, e.status, e.version, e.granted_scopes, e.settings, e.webhook_id, k.key_hash)
    FROM 202_extensions e JOIN 202_api_keys k ON k.extension_id = e.installation_id"
BEFORE=$(Q "$AS_IT_WAS")
[ -n "$BEFORE" ] && ok "it is on record, with its key" || bad "it is not on record"
next_core "$CODE" "$NEXT" ext_live_step
eq "$(as_extension /extensions/self)" 200 "between the files and the upgrade its key goes on working"
core_upgrade "$CODE" "$NEXT"
eq "$(Q "$AS_IT_WAS")" "$BEFORE" "the extension is as it was"
eq "$(as_extension /extensions/self)" 200 "the same key works"
convert
cron
eq "$(counted)" 2 "the next conversion is counted, signed with the same secret"
like "$(Q 'SELECT checked_for FROM 202_extensions')" "$NEXT" "it was checked against $NEXT"
sign_in >/dev/null
eq "$(frame dashboard.widgets)" 200 "its page is still shown"
browser '2 Sales' "after the upgrade"

say "3. the extension is upgraded, and taken back"
manifest two.json 1.1.0 '$m["migrations"]["reversible"] = true;'
eq "$(cli extension upgrade two.json | json data.version)" 1.1.0 "upgraded to 1.1.0 after its service migrated"
convert
cron
eq "$(counted)" 3 "it goes on counting"
eq "$(cli extension rollback $ID --force | json data.version)" 1.0.0 "taken back to 1.0.0"
eq "$(grep -c 'POST "POST /migrate HTTP/1.1" 200' counter.log)" 2 "its service migrated both ways"
eq "$(as_extension /extensions/self)/$(counted)" 200/3 "the key and its records are as they were"
manifest three.json 1.2.0 '$m["migrations"]["reversible"] = false;'
eq "$(cli extension upgrade three.json | json data.version)" 1.2.0 "upgraded to 1.2.0, which cannot take its records back"
cli extension rollback $ID --force >/dev/null
like "$(cat cli.err)" conflict "so it is not taken back"
eq "$(view data.version)" 1.2.0 "and stays on 1.2.0"
sed 's/"Conversion Counter"/"Conversion  Counter"/' three.json | sed 's/1\.2\.0/1.3.0/' > forged.json; cp three.json.sig forged.json.sig
cli extension upgrade forged.json --acknowledge-unsigned >/dev/null
like "$(cat cli.err)" 'does not match the manifest' "a changed manifest is refused, whatever is acknowledged"

say "4. Prosper202 is upgraded to $AFTER, whose extension API is 2.0"
sed -i "s/public const string VERSION = '1.0';/public const string VERSION = '2.0';/" site/202-config/Extension/ExtensionApi.php
grep -q "VERSION = '2.0'" site/202-config/Extension/ExtensionApi.php || stop "the extension API was not changed"
next_core "$NEXT" "$AFTER" ext_live_step_two
core_upgrade "$NEXT" "$AFTER"
eq "$(as_extension /extensions/self)" 401 "its key is refused at once, before the cron job runs"
eq "$(view data.status)" quarantined "it is stopped"
like "$(view data.status_reason)" 2.0 "and says why"
sign_in >/dev/null
eq "$(frame dashboard.widgets)" 404 "its page is not shown"
eq "$(curl -s -b jar -o home.html -w '%{http_code}' "$BASE/202-account/")" 200 "the home page is"
convert
cron
eq "$(counted)" 3 "it is sent nothing"
manifest four.json 2.0.0 '$m["extension_api"] = "^2.0";'
eq "$(cli extension upgrade four.json | json data.status)" active "a version made for 2.0 starts it again"
eq "$(as_extension /extensions/self)" 200 "with the same key"
convert
cron
eq "$(counted)" 4 "and it goes on counting"

say "5. it is uninstalled"
eq "$(cli extension uninstall $ID --dry-run | json data.service_records.on_uninstall)" delete "the preview says its records are deleted"
eq "$(cli extension uninstall $ID --force | json data.service_records.confirmed)" true "its service confirms"
eq "$(counted)" 0 "and has deleted them"
eq "$(as_extension /extensions/self)" 401 "its key is refused"
eq "$(Q 'SELECT CONCAT((SELECT COUNT(*) FROM 202_extensions), (SELECT COUNT(*) FROM 202_ltv_webhooks), (SELECT COUNT(*) FROM 202_extension_versions))')" 000 "nothing of it is left but the log"
eq "$(Q "SELECT COUNT(*) FROM 202_clicks")" 5 "and every click is still there"

say "6. the same from My Account > Extensions, unsigned"
PAGE_URL="$BASE/202-account/extensions.php"
extensions_page() { curl -s -b jar -c jar "$PAGE_URL${1:-}" -o page.html; TOKEN_FIELD=$(grep -o 'name="token" value="[^"]*"' page.html | head -1 | sed 's/.*value="//; s/"$//'); }
act() { # name=value...; the answer to page.html, its status to stdout
    local fields=(--data-urlencode "token=$TOKEN_FIELD") field
    for field in "$@"; do fields+=(--data-urlencode "$field"); done
    curl -s -b jar -c jar -o page.html -w '%{http_code}' "${fields[@]}" "$PAGE_URL"
}
sign_in >/dev/null
extensions_page
curl -s -b jar -c jar -o page.html --form-string "token=$TOKEN_FIELD" --form-string action=review -F "manifest=@four.json;type=application/json" "$PAGE_URL"
like "$(cat page.html)" 'conversions:read' "the page shows what the manifest asks for"
MANIFEST_FIELD=$(grep -o 'name="manifest_b64" value="[^"]*"' page.html | sed 's/.*value="//; s/"$//')
eq "$(printf '%s' "$MANIFEST_FIELD" | base64 -d | cmp - four.json && echo same)" same "and carries the file as it is"
act action=install extension= "manifest_b64=$MANIFEST_FIELD" 'grant[]=conversions:read' >/dev/null
like "$(cat page.html)" 'acknowledge_unsigned' "an unsigned one is refused without the acknowledgement"
extensions_page
eq "$(TOKEN_FIELD=wrong act action=install extension= "manifest_b64=$MANIFEST_FIELD" 'grant[]=conversions:read' acknowledge_unsigned=1)/$(Q 'SELECT COUNT(*) FROM 202_extensions')" 200/0 "and a form without the page's token installs nothing"
eq "$(act action=install extension= "manifest_b64=$MANIFEST_FIELD" 'grant[]=conversions:read' acknowledge_unsigned=1)" 303 "with it, it is installed"
extensions_page "?extension=$ID"
like "$(cat page.html)" '>unsigned<' "and labelled unsigned"
eq "$(act action=activate "extension=$ID")" 200 "it is turned on"
EXT_KEY=$(grep -oE 'ext_[A-Za-z0-9_-]{20,}' page.html | head -1)
eq "$(as_extension /extensions/self)/$(as_extension /campaigns)" 200/403 "the key the page shows works, for what was ticked and nothing else"
extensions_page "?extension=$ID"
eq "$(grep -cF "$EXT_KEY" page.html)" 0 "and is not shown again"
eq "$(act action=uninstall "extension=$ID" force=1)/$(Q 'SELECT COUNT(*) FROM 202_extensions')" 303/0 "it is uninstalled"
grep -E 'PHP (Fatal|Warning|Deprecated|Notice)' site-run/php-server.log > php.err
eq "$(wc -l < php.err | tr -d ' ')" 0 "the server logged no PHP error$(head -c 300 php.err)"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[ "$FAIL" -eq 0 ]
