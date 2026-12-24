#!/bin/bash
# Live pass: the host agent makes a customer's cPanel account and its
# Prosper202 from one signed job, stops and resumes it, and ends one (58NA).
#
# agent/real_test.go's TestOnAWHMServer does the work: the agent as its own
# user, its helper through sudo as root, the installer as the new account, a
# real release zip, a real database and a real crontab. Then this script opens
# the claim link as the customer would, makes the first account, and sends a
# click through a tracking link.
#
# whmapi1 and uapi are stand-ins (tests/Install/fixtures/fake-whm.php), and so
# are crond and the licence service the account form asks. What a real cPanel
# server does is not shown here; build/cpanel/README.md says how to find out.
#
# Everything runs in mount and network namespaces of its own: users, /etc,
# /usr/local, /home and the crontabs are copies that go with it, and nothing
# leaves the machine. The databases are on the server named, all beginning
# with P202_DB_PREFIX, and are dropped at the end.
#
#   P202_RELEASE=<zip of 1.9.83 or newer> P202_DB_USER=root P202_DB_PASS=... \
#   bash tests/live/whm-provision.sh
#
# It needs root, go, php, python3, sudo, socat, unshare, overlayfs and crontab, or
# P202_CRONTAB naming one. P202_DB_USER may make databases and users over TCP.

set -uo pipefail

HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
PREFIX=${P202_DB_PREFIX:-p202_whm_test_}
SOCKET=${P202_DB_SOCKET:-/run/mysqld/mysqld.sock}
stop() { echo "stopped: $1" >&2; exit 2; }
# shellcheck source=tests/live/guard.sh
. "$HERE/guard.sh"

if [ "${P202_INSIDE:-}" != 1 ]; then
    p202_require_scratch_db "$PREFIX" || exit 2
    [[ $PREFIX =~ ^[a-z0-9_]{4,20}$ ]] || stop "P202_DB_PREFIX is 4 to 20 of a-z, 0-9 and _"
    [ "$(id -u)" = 0 ] || stop "root is required: the pass makes namespaces of its own"
    for tool in go php python3 openssl sudo socat unshare runuser useradd mysql unzip; do
        command -v "$tool" > /dev/null || stop "$tool is required"
    done
    [ -f "${P202_RELEASE:-}" ] || stop "P202_RELEASE names no release zip"
    P202_CRONTAB=${P202_CRONTAB:-$(command -v crontab)} || stop "crontab is required, or P202_CRONTAB"
    BUILT=$(mktemp -d /tmp/p202-whm-live.XXXXXX) || exit 2
    trap 'case "$BUILT" in /tmp/p202-whm-live.??????) rm -rf "$BUILT" ;; esac' EXIT
    (cd "$ROOT/agent" && go test -buildvcs=false -c -o "$BUILT/real.test" . \
        && CGO_ENABLED=0 go build -buildvcs=false -ldflags "-X main.version=0.0.1 -X main.releases=https://127.0.0.1:18999" -o "$BUILT/p202-agent" .) \
        || stop "the agent did not build"
    cp "$P202_RELEASE" "$BUILT/release.zip" && cp "$P202_CRONTAB" "$BUILT/crontab" || exit 2
    export P202_INSIDE=1 BUILT ROOT PREFIX SOCKET
    unshare --mount --net --propagation private bash "$HERE/whm-provision.sh"
    exit
fi

# --- inside: every directory written to is a copy --------------------------
mount -t tmpfs -o mode=0755 tmpfs /mnt && mkdir -p /mnt/src /mnt/built /mnt/up /mnt/work \
    && mount --bind "$ROOT" /mnt/src && mount --bind "$BUILT" /mnt/built || stop "no private mounts"
for part in etc usr var opt; do
    mkdir "/mnt/up/$part" "/mnt/work/$part" \
        && mount -t overlay overlay -o "lowerdir=/$part,upperdir=/mnt/up/$part,workdir=/mnt/work/$part" "/$part" \
        || stop "/$part could not be covered"
done
mount -t tmpfs -o mode=0755 tmpfs /home && mount -t tmpfs -o mode=1777 tmpfs /tmp || stop "no private /home"
cd /mnt || exit 2
unset HTTPS_PROXY HTTP_PROXY https_proxy http_proxy SSL_CERT_FILE
ip link set lo up || stop "no loopback"
socat "TCP-LISTEN:3306,bind=127.0.0.1,fork,reuseaddr" "UNIX-CONNECT:$SOCKET" & PIDS=($!)

export MYSQL_PWD=${P202_DB_PASS:-}
M() { mysql -h 127.0.0.1 -u "${P202_DB_USER:-root}" -N "$@"; }
databases() { M -e "SHOW DATABASES LIKE '${PREFIX//_/\\_}%'"; }
users() { M -e "SELECT user FROM mysql.user WHERE user LIKE '${PREFIX//_/\\_}%'"; }
cleanup() {
    kill "${PIDS[@]}" 2> /dev/null; wait "${PIDS[@]}" 2> /dev/null # the port is free again
    [ -z "${DROP:-}" ] || {
        socat "TCP-LISTEN:3306,bind=127.0.0.1,fork,reuseaddr" "UNIX-CONNECT:$SOCKET" & s=$!; sleep 1
        for name in $(databases); do M -e "DROP DATABASE \`$name\`"; done
        for name in $(users); do M -e "DROP USER '$name'@'%'"; done
        kill "$s"
    }
}
trap cleanup EXIT
sleep 1
FOUND=$(databases && users) || stop "the database server did not answer"
[ -z "$FOUND" ] || stop "there are databases or users beginning with $PREFIX already; they are left alone"
DROP=1

FAIL=0
ok()  { printf '  PASS %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; }
eq()  { if [ "$1" = "$2" ]; then ok "$3"; else bad "$3 (got '$1', want '$2')"; fi; }

# A cPanel server, as far as the agent can tell.
mkdir -p /usr/local/cpanel/bin /opt/cpanel/ea-php83/root/usr/bin /var/cpanel/fake /var/spool/cron/crontabs
chmod 0700 /var/cpanel/fake; chmod 1777 /var/spool/cron/crontabs
ln -s "$(readlink -f "$(command -v php)")" /opt/cpanel/ea-php83/root/usr/bin/php
install -m 0755 /mnt/built/crontab /usr/local/bin/crontab
for name in whmapi1 uapi; do
    printf '#!/bin/sh\nexec /usr/bin/php /mnt/src/tests/Install/fixtures/fake-whm.php %s "$@"\n' "$name" > "/usr/local/cpanel/bin/$name"
    chmod 0755 "/usr/local/cpanel/bin/$name"
done
php -r 'echo json_encode(["db_user" => $argv[1], "db_pass" => $argv[2], "prefix" => $argv[3], "php" => "ea-php74"]);' \
    "${P202_DB_USER:-root}" "$MYSQL_PWD" "$PREFIX" > /var/cpanel/fake/settings.json

# The agent, as agent/PROTOCOL.md installs it.
useradd --system --home-dir /var/lib/p202-agent --shell /usr/sbin/nologin p202-agent || stop "no user for the agent"
install -m 0755 /mnt/built/p202-agent /usr/local/bin/
install -D -m 0644 /mnt/src/bin/p202-bootstrap /usr/local/lib/p202-agent/p202-bootstrap
install -m 0440 /mnt/src/agent/packaging/p202-agent.sudoers /etc/sudoers.d/p202-agent

# crond's part: each account's own line, as that account.
( while sleep 3; do
    for table in /var/spool/cron/crontabs/*; do
        [ -f "$table" ] || continue
        line=$(sed -n 's/^\* \* \* \* \* //p' "$table")
        [ -z "$line" ] || runuser -u "$(basename "$table")" -- /bin/sh -c "$line" > /dev/null 2>&1
    done
done ) & PIDS+=($!)

VERSION=$(unzip -p /mnt/built/release.zip prosper202/202-config/version.php | sed -n "s/^\$version_string = '\([0-9.]*\)';.*/\1/p")
echo "== TestOnAWHMServer, release $VERSION"
export P202_AGENT_THROWAWAY=yes P202_AGENT_STANDIN=yes P202_AGENT_RELEASE=/mnt/built/release.zip P202_AGENT_VERSION=$VERSION
export P202_AGENT_DOMAIN=shop.example P202_AGENT_USERNAME=whmshop P202_AGENT_EMAIL=owner@shop.example
(cd /mnt/built && ./real.test -test.v -test.run TestOnAWHMServer) > /mnt/out 2>&1; STATUS=$?
sed 's/code=p202own_[A-Za-z0-9_-]*/code=.../g' /mnt/out
eq "$STATUS" 0 "TestOnAWHMServer"
eq "$(grep -c '^--- PASS: TestOnAWHMServer' /mnt/out)" 1 "it ran"
[ "$FAIL" = 0 ] || exit 1
eq "$(databases | wc -l) $(users | wc -l) $(ls /home)" "1 1 whmshop" "one database, one database user and one account are there after one that ended and two failed jobs"
grep -q 'create_user' /var/cpanel/fake/calls && ! grep 'create_user' /var/cpanel/fake/calls | grep -q password \
    && ok "no password in an argument" || bad "the password's way to cPanel"

echo "== the customer's side"
SITE=/home/whmshop/public_html
CODE=$(sed -n 's/.*claim it at .*#code=\(p202own_[A-Za-z0-9_-]*\).*/\1/p' /mnt/out)
openssl req -x509 -newkey rsa:2048 -nodes -keyout /mnt/tls.key -out /mnt/tls.pem -days 1 -subj /CN=my.prosper202.com \
    -addext subjectAltName=DNS:my.prosper202.com 2> /dev/null || stop "no certificate for the licence stand-in"
echo '127.0.0.1 localhost my.prosper202.com' > /etc/hosts
mkdir /mnt/ini && echo 'curl.cainfo=/mnt/tls.pem' > /mnt/ini/pass.ini
python3 - <<'PY' & PIDS+=($!)
import http.server, ssl
class Licence(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        self.rfile.read(int(self.headers.get('Content-Length') or 0))
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b'{"code": 200, "msg": "Key valid", "paid": true}')
    do_GET = do_POST
    def log_message(self, *args):
        pass
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain('/mnt/tls.pem', '/mnt/tls.key')
server = http.server.ThreadingHTTPServer(('127.0.0.1', 443), Licence)
server.socket = context.wrap_socket(server.socket, server_side=True)
server.serve_forever()
PY
(cd "$SITE" && PHP_INI_SCAN_DIR=:/mnt/src/tests/Support/offline:/mnt/ini exec runuser -u whmshop -- php -S 127.0.0.1:8140 -t "$SITE") > /mnt/server.log 2>&1 & PIDS+=($!)
sleep 1
BASE=http://127.0.0.1:8140/p202
page() { curl -sS -m 900 -c /mnt/jar -b /mnt/jar "$@"; }
token() { grep -o 'name="token" value="[^"]*"' "$1" | head -1 | sed 's/.*value="//;s/"$//'; }
eq "$(page -o /mnt/install.html -w '%{http_code} %{redirect_url}' "$BASE/202-config/install.php")" "302 $BASE/202-config/claim.php" "a visitor without the link is stopped"
page "$BASE/202-config/claim.php" -o /mnt/claim.html
eq "$(page -d "token=$(token /mnt/claim.html)" --data-urlencode "proof=$CODE" -o /dev/null -w '%{http_code}' "$BASE/202-config/claim.php")" 303 "the link's code opens the account page"
page "$BASE/202-config/install.php" -o /mnt/install.html
page -o /mnt/made.html -d "token=$(token /mnt/install.html)" --data-urlencode "user_email=owner@shop.example" \
    -d user_api=a-licence-key -d user_name=owner -d user_timezone=UTC --data-urlencode "user_pass=Pass-of-the-pass-1" --data-urlencode "verify_user_pass=Pass-of-the-pass-1" \
    "$BASE/202-config/install.php"
eq "$(M "$(databases)" -e 'SELECT user_name FROM 202_users')" owner "the customer has made the first account"
KEY=$(grep -oE '[0-9a-f]{64}' /mnt/made.html | head -1)
json() { php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $d = $d[$k] ?? null; } echo is_scalar($d) ? $d : json_encode($d);' "$1"; }
api()  { curl -sS -m 900 -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' "$BASE/api/v3/$1" "${@:2}"; }
NETWORK=$(api aff-networks -d '{"aff_network_name":"Network"}' | json data.aff_network_id)
CAMPAIGN=$(api campaigns -d "{\"aff_campaign_name\":\"Offer\",\"aff_network_id\":$NETWORK,\"aff_campaign_url\":\"$BASE/offer\",\"aff_campaign_payout\":10}" | json data.aff_campaign_id)
SOURCE=$(api ppc-networks -d '{"ppc_network_name":"Source"}' | json data.ppc_network_id)
ACCOUNT=$(api ppc-accounts -d "{\"ppc_account_name\":\"Account\",\"ppc_network_id\":$SOURCE}" | json data.ppc_account_id)
TRACKER=$(api trackers -d "{\"aff_campaign_id\":$CAMPAIGN,\"ppc_account_id\":$ACCOUNT}" | json data.tracker_id)
LINK=$(api "trackers/$TRACKER/url" | json data.direct_url)
installer() { runuser -u whmshop -- /opt/cpanel/ea-php83/root/usr/bin/php "$SITE/p202/bin/p202-install" verify --cron-wait=0 --json | json "$1"; }
eq "$(installer first_click_at)" null "no click yet"
eq "$(curl -sS -m 900 -o /mnt/click.html -w '%{redirect_url}' "$LINK")" "$BASE/offer" "a click through the tracking link goes to the offer"
FIRST=$(installer first_click_at)
[[ $FIRST =~ ^20[0-9-]+T ]] && ok "verify reports the first click, $FIRST" || bad "verify reports no click: $FIRST"
eq "$(installer installed)" 1 "verify reports the install claimed"

[ "$FAIL" = 0 ] && echo "All passed." || { echo "$FAIL failed; the link was $LINK"; tail -20 /mnt/server.log; exit 1; }
