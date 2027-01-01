#!/bin/bash
# Live pass on a real cPanel server that can be thrown away: the host agent
# makes a customer's account (58NA) and the plugin installs in another (SAA6).
# build/cpanel/README.md says what else to look at by hand.
#
# In a checkout, with the release zip:   tests/live/cpanel-server.sh pack prosper202-<version>.zip
# On the server, as root, in the unpacked kit, one after the other:
#   ./cpanel-server.sh prepare --hostname=<a name whose DNS points here>     it restarts the server
#   ./cpanel-server.sh cpanel                                                then log in to WHM and start the trial
#   ./cpanel-server.sh agent --domain=<name> --email=<address>
#   ./cpanel-server.sh plugin --domain=<another name> --email=<address>      then install from the page it opens
#   ./cpanel-server.sh results
#
# It changes the whole machine, so it runs only on one with nothing else on it.

set -uo pipefail
umask 077

HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd) || exit 2
CP=/usr/local/cpanel
PHP=/opt/cpanel/ea-php83/root/usr/bin/php
OUT=$HERE/results
CUSTOMER=cptest
PLUGGED=cpplug

stop() { echo "Stopped: $1" >&2; exit 2; }
say()  { printf '\n== %s\n' "$1"; }
# The links let whoever has them make the account.
redact() { sed -E 's/p202own_[A-Za-z0-9_-]+/.../g; s#cpsess[0-9]+#cpsess...#g; s/(session=)[^" ]+/\1.../g'; }

STAGE=${1:-}; shift || true
DOMAIN='' EMAIL='' NAME=''
if [ "$STAGE" = pack ]; then
    ZIP=${1:-}; shift || true
fi
for argument in "$@"; do
    case $argument in
        --domain=*) DOMAIN=${argument#*=} ;;
        --email=*) EMAIL=${argument#*=} ;;
        --hostname=*) NAME=${argument#*=} ;;
        *) stop "'$argument' is not an option; see the top of this file" ;;
    esac
done
is_name() { [[ $1 =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.){2,}[a-z]{2,}$ ]]; }

if [ "$STAGE" = pack ]; then
    ROOT=$(cd "$HERE/../.." && pwd) || exit 2
    [ -f "$ZIP" ] || stop "name the release zip: pack prosper202-<version>.zip"
    ZIP=$(readlink -f "$ZIP")
    BUILT=$(mktemp -d "${TMPDIR:-/tmp}/p202-cpanel-kit.XXXXXX") || exit 2
    trap 'case "$BUILT" in */p202-cpanel-kit.??????) rm -rf "$BUILT" ;; esac' EXIT
    KIT=$BUILT/p202-cpanel-test
    mkdir -p "$KIT/bin" "$KIT/build" || exit 2
    (cd "$ROOT/agent" && export GOOS=linux GOARCH=amd64 CGO_ENABLED=0 \
        && go test -buildvcs=false -c -o "$KIT/real.test" . \
        && go build -buildvcs=false -ldflags "-X main.releases=https://127.0.0.1:18999" -o "$KIT/p202-agent" .) \
        || stop "the agent did not build"
    cp "$ROOT/tests/live/cpanel-server.sh" "$ROOT/agent/packaging/p202-agent.sudoers" "$KIT/" \
        && cp "$ROOT/bin/p202-bootstrap" "$KIT/bin/" && cp -R "$ROOT/build/cpanel" "$KIT/build/" \
        && cp "$ZIP" "$KIT/release.zip" || stop "a file of the kit was not copied"
    chmod -R u+rwX,go+rX "$KIT" && chmod 0755 "$KIT/cpanel-server.sh" "$KIT/real.test" "$KIT/p202-agent" "$KIT/build/cpanel/install.sh"
    (cd "$KIT" && find . -type f ! -name SHA256SUMS -print0 | sort -z | xargs -0 sha256sum > SHA256SUMS) || exit 2
    tar -C "$BUILT" --owner=0 --group=0 -czf "$PWD/p202-cpanel-test.tar.gz" p202-cpanel-test || stop "the kit was not packed"
    echo "$PWD/p202-cpanel-test.tar.gz"
    exit 0
fi

case $STAGE in prepare | cpanel | agent | plugin | results) ;; *) stop "say prepare, cpanel, agent, plugin or results" ;; esac
[ "$(id -u)" = 0 ] || stop "run it as root: sudo -i, then again"
[ -f "$HERE/release.zip" ] || stop "run it from the unpacked kit"
(cd "$HERE" && sha256sum --quiet -c SHA256SUMS) || stop "the kit is damaged; copy it here again"
mkdir -p "$OUT" || exit 2

whm()  { "$CP/bin/whmapi1" --output=json "$@"; }
# What a call answered under a dotted path; "" when it is not there.
at()   { python3 -c 'import json, sys
try:
    value = json.load(sys.stdin)
    for key in sys.argv[1].split("."):
        value = value[key]
    print(value)
except (ValueError, KeyError, TypeError):
    pass' "$1"; }
# Runs a call and stops with cPanel's own reason when it refuses.
done_by_whm() {
    local answer; answer=$(whm "$@")
    [ "$(at metadata.result <<< "$answer")" = 1 ] || stop "WHM refused $1: $(at metadata.reason <<< "$answer")"
}
points_here() {
    local here there
    here=$(curl -fsS -m 20 https://myip.cpanel.net/v1.0/) || stop "the server's public address could not be read"
    there=$(getent ahostsv4 "$1" | awk '{ print $1; exit }')
    # The server's own name can be in /etc/hosts with its private address.
    [ "$there" = "$here" ] || [[ " $(hostname -I) " == *" ${there:-none} "* ]] \
        || stop "$1 points to ${there:-nothing}, and this server is $here. Correct the DNS record (in Cloudflare: DNS only, the grey cloud), wait a few minutes, then run this again."
}
needs_cpanel() {
    [ -x "$CP/bin/whmapi1" ] && [ -x "$PHP" ] || stop "cPanel or its PHP 8.3 is not there; run the cpanel step first"
    [ "$(whm version | at metadata.result)" = 1 ] \
        || stop "WHM does not answer. Log in at https://$(hostname):2087 as root and start the trial first."
}
needs_owner() {
    is_name "$DOMAIN" || stop "--domain is a name such as cptest.example.com, in lower case"
    [[ $EMAIL =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]] || stop "--email is your address"
    points_here "$DOMAIN"
}

case $STAGE in
prepare)
    grep -qE '^ID="?almalinux"?$' /etc/os-release && [ "$(uname -m)" = x86_64 ] || stop "this is made for AlmaLinux on x86_64"
    [ ! -e "$CP" ] || stop "cPanel is there already; go on with the next step"
    is_name "$NAME" || stop "--hostname is a full name such as cpserver.example.com, in lower case"
    points_here "$NAME"
    say "What cPanel asks of a server: its name, no SELinux, no firewall of the system's"
    hostnamectl set-hostname "$NAME" || stop "the name was not set"
    # cloud-init would put Amazon's name back at every start.
    [ ! -d /etc/cloud/cloud.cfg.d ] || echo 'preserve_hostname: true' > /etc/cloud/cloud.cfg.d/99-p202-hostname.cfg || exit 2
    sed -i 's/^SELINUX=.*/SELINUX=disabled/' /etc/selinux/config && grep -q '^SELINUX=disabled$' /etc/selinux/config \
        || stop "SELinux was not switched off in /etc/selinux/config"
    ! systemctl is-enabled -q firewalld 2> /dev/null || systemctl disable -q --now firewalld || stop "firewalld was not switched off"
    dnf -y -q install perl curl tar unzip sudo || stop "the packages were not installed"
    dnf -y -q update || stop "the system was not updated"
    echo "Ready. The server restarts now. Log in again in about a minute and run: ./cpanel-server.sh cpanel"
    systemctl reboot
    ;;

cpanel)
    [ "$(getenforce 2> /dev/null || echo Disabled)" = Disabled ] || stop "SELinux is still on; run the prepare step first"
    if [ ! -e "$HERE/cpanel.status" ]; then
        if ! pgrep -f "$HERE/[c]panel-install.sh" > /dev/null; then
            [ ! -e "$CP" ] || stop "cPanel is there, but was not installed by this script"
            printf '%s\n' '#!/bin/bash' 'cd /home && curl -fsSL -o latest https://securedownloads.cpanel.net/latest && sh latest' \
                "echo \$? > '$HERE/cpanel.status'" > "$HERE/cpanel-install.sh" || exit 2
            HOME=/root setsid nohup bash "$HERE/cpanel-install.sh" > "$OUT/cpanel-install.log" 2>&1 < /dev/null &
            sleep 2
        fi
        say "Installing cPanel. It goes on when the connection drops: log in and run this step again to watch it"
        until [ -s "$HERE/cpanel.status" ]; do
            tail -n 1 "$OUT/cpanel-install.log" | cut -c1-150
            sleep 30
        done
    fi
    [ "$(cat "$HERE/cpanel.status")" = 0 ] || stop "cPanel's installer failed; send $OUT/cpanel-install.log"
    say "PHP 8.3"
    dnf -y -q install ea-php83 ea-php83-php-cli ea-php83-php-fpm ea-php83-php-mysqlnd ea-php83-php-curl \
        ea-php83-php-mbstring ea-php83-php-xml ea-php83-php-gd ea-php83-php-zip ea-php83-php-posix || stop "EasyApache's PHP 8.3 was not installed"
    "$PHP" -m > "$OUT/php-modules.txt" || stop "PHP 8.3 does not run"
    for module in mysqli curl mbstring zip; do grep -qix "$module" "$OUT/php-modules.txt" || stop "PHP 8.3 has no $module"; done
    echo
    echo "cPanel is installed. Give root a password now, with: passwd"
    echo "Then open https://$(hostname):2087, log in as root and start the free trial."
    ;;

agent)
    needs_cpanel; needs_owner
    id p202-agent > /dev/null 2>&1 || useradd --system --home-dir /var/lib/p202-agent --shell /usr/sbin/nologin p202-agent \
        || stop "no user for the agent"
    install -m 0755 "$HERE/p202-agent" /usr/local/bin/ && install -d -m 0755 /usr/local/lib/p202-agent \
        && install -m 0644 "$HERE/bin/p202-bootstrap" /usr/local/lib/p202-agent/p202-bootstrap \
        && install -m 0440 "$HERE/p202-agent.sudoers" /etc/sudoers.d/p202-agent || stop "the agent was not put in place"
    # A run before this one: its pairing, its accounts and what the helper kept of them.
    if [ -e "$HERE/agent.log" ]; then
        say "Removing what the run before this one left"
        # Its control plane went with that run, so the answer is always that it did not confirm.
        /usr/local/bin/p202-agent revoke > /dev/null 2>&1
        for user in "$CUSTOMER" "${CUSTOMER}x"; do
            ! id "$user" > /dev/null 2>&1 || done_by_whm removeacct username="$user"
        done
        rm -f /var/lib/p202-agent-helper/installs/*.json || stop "the helper's records were not removed"
    fi
    ! id "$CUSTOMER" > /dev/null 2>&1 || stop "there is an account $CUSTOMER that this script did not make"
    VERSION=$(unzip -p "$HERE/release.zip" prosper202/202-config/version.php | sed -n "s/^\$version_string = '\([0-9.]*\)';.*/\1/p")
    [ -n "$VERSION" ] || stop "the release zip does not say its version"
    say "The agent makes, stops, resumes and ends accounts with release $VERSION. It takes a few minutes"
    # Every command line cPanel is given, to look for a password in.
    : > "$HERE/calls.txt"
    (while sleep 0.05; do ps -eo args | grep -E '(uapi|whmapi1) ' | grep -v grep >> "$HERE/calls.txt"; done) & WATCH=$!
    (cd "$HERE" && umask 022 && P202_AGENT_THROWAWAY=yes P202_AGENT_RELEASE=$HERE/release.zip P202_AGENT_VERSION=$VERSION \
        P202_AGENT_DOMAIN=$DOMAIN P202_AGENT_USERNAME=$CUSTOMER P202_AGENT_EMAIL=$EMAIL \
        ./real.test -test.v -test.run TestOnAWHMServer) > "$HERE/agent.log" 2>&1
    STATUS=$?
    kill "$WATCH"; wait "$WATCH" 2> /dev/null
    redact < "$HERE/agent.log" | tee "$OUT/agent.txt"
    {
        echo "exit status: $STATUS"
        echo "cPanel commands seen: $(sort -u "$HERE/calls.txt" | wc -l)"
        echo "with a password in them: $(sort -u "$HERE/calls.txt" | grep -ciE '(^|[^a-z])pass(word)?[=":]')"
    } | tee "$OUT/agent-summary.txt"
    rm -f "$HERE/calls.txt"
    [ "$STATUS" = 0 ] && grep -q '^--- PASS: TestOnAWHMServer' "$HERE/agent.log" \
        || stop "the test did not pass. Run the results step and send what it makes."
    whm start_autossl_check_for_one_user username="$CUSTOMER" > /dev/null || echo "AutoSSL was not started; run it in WHM under Manage AutoSSL"
    echo
    echo "PASS. In about five minutes, open this link in your browser. It is only for you:"
    sed -n 's/.*claim it at //p' "$HERE/agent.log" | tail -n 1
    ;;

plugin)
    needs_cpanel; needs_owner
    say "The plugin"
    (umask 022 && bash "$HERE/build/cpanel/install.sh" --zip="$HERE/release.zip" --sha256="$(sha256sum "$HERE/release.zip" | cut -d' ' -f1)") 2>&1 \
        | tee "$OUT/plugin-install.txt"
    [ "${PIPESTATUS[0]}" = 0 ] || stop "the plugin was not installed. Run the results step and send what it makes."
    if ! id "$PLUGGED" > /dev/null 2>&1; then
        done_by_whm createacct username="$PLUGGED" domain="$DOMAIN" contactemail="${EMAIL//+/%2B}" showpass=n
    fi
    done_by_whm php_set_vhost_versions version=ea-php83 vhost="$DOMAIN"
    whm start_autossl_check_for_one_user username="$PLUGGED" > /dev/null || echo "AutoSSL was not started; run it in WHM under Manage AutoSSL"
    LINK=$(whm create_user_session user="$PLUGGED" service=cpaneld | at data.url)
    [ -n "$LINK" ] || stop "WHM gave no link into the account; open it in WHM under List Accounts, the cP icon"
    echo
    echo "Open this in your browser. It works once and is only for you:"
    echo "$LINK"
    ;;

results)
    {
        echo "== server"; cat /etc/redhat-release; "$CP/cpanel" -V; getenforce 2> /dev/null; "$PHP" -v | head -n 1
        whm php_get_installed_versions | at data.versions
        [ -s /var/cpanel/cpnat ] && echo "behind Amazon's address translation, and cPanel knows it"
        for user in "$CUSTOMER" "$PLUGGED"; do
            echo; echo "== $user"
            home=$(getent passwd "$user" | cut -d: -f6)
            [ -n "$home" ] || { echo "no such account"; continue; }
            echo "cron lines: $(crontab -u "$user" -l 2> /dev/null | grep -c '202-cronjobs/index.php')"
            "$CP/bin/uapi" --user="$user" --output=json Mysql list_databases | at result.data
            found=0
            while IFS= read -r installer; do
                found=1
                echo "-- ${installer#"$home"/}"
                runuser -u "$user" -- "$PHP" "$installer" verify 2>&1
            done < <(find "$home/public_html" -maxdepth 4 -path '*/bin/p202-install' -type f)
            [ "$found" = 1 ] || echo "no install found"
        done
    } 2>&1 | redact | tee "$OUT/server.txt"
    ! grep -rlE 'p202own_|session=[^.]' "$OUT" || stop "a link is in the file above, so nothing was packed; tell us its name only"
    tar -C "$HERE" -czf "$HERE/p202-cpanel-results.tar.gz" results || stop "the results were not packed"
    echo; echo "Send back: $HERE/p202-cpanel-results.tar.gz"
    ;;
esac
