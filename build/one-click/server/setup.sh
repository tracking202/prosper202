#!/bin/bash
# Prosper202 on a fresh Ubuntu 24.04 server. As root:
#   setup.sh packages                              what the site needs
#   setup.sh release <version> <sha256>            the checked release
#   setup.sh site                                  database, config, tables, cron, Nginx
# Each can be run again. `site` belongs to one server and never to an image:
# it makes the passwords.
set -euo pipefail

SITE=/var/www/prosper202
HERE=/opt/prosper202-setup

packages() {
    export DEBIAN_FRONTEND=noninteractive
    apt-get update
    apt-get install -y nginx mariadb-server memcached cron curl unzip ca-certificates \
        certbot python3-certbot-nginx \
        php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-curl php8.3-xml \
        php8.3-gd php8.3-zip php8.3-intl php8.3-bcmath php8.3-memcached
}

release() {
    local version=$1 sha256=$2 zip
    [[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Not a version: $version" >&2; exit 2; }
    [[ $sha256 =~ ^[0-9a-f]{64}$ ]] || { echo "Not a SHA-256: $sha256" >&2; exit 2; }
    if [ -e "$SITE/202-config/version.php" ]; then
        echo "$SITE already has a Prosper202; leaving it."
        return
    fi
    zip=$(mktemp /tmp/prosper202-XXXXXX.zip)
    curl -fsSL --retry 5 -o "$zip" \
        "${P202_RELEASE_BASE:-https://github.com/tracking202/prosper202/releases/download}/v$version/prosper202-$version.zip"
    php "$HERE/p202-bootstrap" --zip="$zip" --sha256="$sha256" --target="$SITE"
    rm -f "$zip"
    chown -R www-data:www-data "$SITE"
}

site() {
    systemctl enable --now mariadb php8.3-fpm memcached cron nginx
    # The claim link this makes is thrown away; prosper202-finish makes the
    # owner's, once the site has HTTPS. 3 is "done, cron not seen yet".
    local status=0
    (umask 077; php "$SITE/bin/p202-install" install --db-admin-user=root --cache-host=127.0.0.1 \
        --web-user=www-data --cron --json > "$HERE/install.json") || status=$?
    if [ "$status" -ne 0 ] && [ "$status" -ne 3 ]; then
        echo "The install did not finish; $HERE/install.json says why. Run: $HERE/setup.sh site" >&2
        exit "$status"
    fi
    if [ ! -e /etc/nginx/sites-available/prosper202 ]; then
        install -m 0644 "$HERE/nginx.conf" /etc/nginx/sites-available/prosper202
        rm -f /etc/nginx/sites-enabled/default
        ln -s /etc/nginx/sites-available/prosper202 /etc/nginx/sites-enabled/prosper202
    fi
    nginx -t
    systemctl reload nginx
}

case "${1:-}" in
    packages | site) "$1" ;;
    release) release "${2:?version}" "${3:?sha256}" ;;
    *) sed -n '2,7p' "$0" >&2; exit 2 ;;
esac
