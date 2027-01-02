#!/usr/bin/env bash
# Stands up a throwaway WooCommerce store in containers. See README.md.
set -euo pipefail

BED_DIR="${P202_BED_DIR:-${TMPDIR:-/tmp}/p202-bed}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
NET=p202bed
WP_DEFAULT=7.2
WC_DEFAULT=11.4.2

die() { echo "store.sh: $*" >&2; exit 1; }

usage() {
  cat >&2 <<'USAGE'
store.sh up NAME --port N [--php 8.3] [--db mariadb:10.11] [--wp 7.2] [--wc 11.4.2]
                [--plugins "zip-or-dir-or-wporg-slug ..."] [--hpos yes|no] [--memory 128M] [--no-cron]
store.sh wp NAME -- <wp-cli arguments>
store.sh down NAME
store.sh list
USAGE
  exit 2
}

fetch() { # url file
  [ -s "$2" ] && return 0
  mkdir -p "$(dirname "$2")"
  curl -sSfL --retry 3 -o "$2.part.$$" "$1" && mv "$2.part.$$" "$2"
}

wpcli() { # name args...
  local name=$1; shift
  docker exec ${WPCLI_STDIN:+-i} -u www-data -e HOME=/tmp "p202bed-$name" php -d memory_limit=768M -d error_reporting='E_ALL & ~E_DEPRECATED' /wp-cli.phar --path=/var/www/html "$@"
}

db_up() { # image -> container name
  local image=$1 name lock
  name="p202bed-db-$(echo "$image" | tr ':/.' '---')"
  lock="$BED_DIR/$name.lock"
  (
    flock 9
    if ! docker inspect "$name" >/dev/null 2>&1; then
      # Ten of these side by side: MySQL's replication logs and statistics would fill the memory they live in.
      local small=(--innodb-buffer-pool-size=64M); case $image in mysql:*) small+=(--skip-log-bin --performance-schema=OFF);; esac
      docker run -d --name "$name" --network "$NET" --tmpfs /var/lib/mysql:rw,size=3g \
        -e MYSQL_ROOT_PASSWORD=bed -e MARIADB_ROOT_PASSWORD=bed "$image" "${small[@]}" >/dev/null
    fi
    local client i
    for i in $(seq 1 90); do
      client=$(docker exec "$name" sh -c 'command -v mariadb || command -v mysql' 2>/dev/null || true)
      if [ -n "$client" ] && docker exec "$name" "$client" -h127.0.0.1 -uroot -pbed -e 'SELECT 1' >/dev/null 2>&1; then exit 0; fi
      sleep 1
    done
    echo "database $image did not start" >&2; exit 1
  ) 9>"$lock"
  echo "$name"
}

place_plugin() { # site-dir spec
  local site=$1 spec=$2 zip
  if [ -d "$spec" ]; then cp -a "$spec" "$site/wp-content/plugins/$(basename "$spec")"; basename "$spec"; return; fi
  if [ -f "$spec" ]; then zip=$spec; else zip="$BED_DIR/dl/$spec.zip"; fetch "https://downloads.wordpress.org/plugin/$spec.zip" "$zip"; fi
  unzip -q -o "$zip" -d "$site/wp-content/plugins"
  unzip -Z1 "$zip" | awk -F/ 'NR == 1 { print $1 }'
}

# A test store talks to this docker network and itself, never to a real ad platform.
cut_off() { # container
  local pid subnet t
  pid=$(docker inspect -f '{{.State.Pid}}' "$1"); subnet=$(docker network inspect -f '{{(index .IPAM.Config 0).Subnet}}' "$NET")
  for t in iptables ip6tables; do
    nsenter -t "$pid" -n $t -A OUTPUT -o lo -j ACCEPT
    [ $t = ip6tables ] || nsenter -t "$pid" -n $t -A OUTPUT -d "$subnet" -j ACCEPT
    nsenter -t "$pid" -n $t -A OUTPUT -j REJECT
    nsenter -t "$pid" -n $t -P OUTPUT DROP
  done
  ! docker exec "$1" curl -ks -m 5 -o /dev/null https://1.1.1.1/ || die "$1 can reach the outside world"
}

up() {
  local name=${1:-}; shift || usage
  [[ "$name" =~ ^[a-z0-9-]+$ ]] || die "a store name is lower-case letters, digits and hyphens"
  local port='' php=8.3 db=mariadb:10.11 wp=$WP_DEFAULT wc=$WC_DEFAULT plugins='' hpos=yes memory=128M cron=yes
  while [ $# -gt 0 ]; do
    case $1 in
      --port) port=$2; shift 2;; --php) php=$2; shift 2;; --db) db=$2; shift 2;; --wp) wp=$2; shift 2;;
      --wc) wc=$2; shift 2;; --plugins) plugins=$2; shift 2;; --hpos) hpos=$2; shift 2;;
      --memory) memory=$2; shift 2;; --no-cron) cron=no; shift;; *) usage;;
    esac
  done
  [ -n "$port" ] || die "--port is required"
  mkdir -p "$BED_DIR/dl" "$BED_DIR/sites"
  docker network inspect "$NET" >/dev/null 2>&1 || docker network create "$NET" >/dev/null 2>&1 || true
  docker inspect "p202bed-$name" >/dev/null 2>&1 && die "$name is already up (store.sh down $name)"

  fetch "https://downloads.wordpress.org/release/wordpress-$wp.zip" "$BED_DIR/dl/wordpress-$wp.zip"
  fetch "https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar" "$BED_DIR/dl/wp-cli.phar"
  fetch "https://downloads.wordpress.org/plugin/woocommerce.$wc.zip" "$BED_DIR/dl/woocommerce.$wc.zip"

  local site="$BED_DIR/sites/$name" slug slugs=''
  rm -rf "${site:?}"; mkdir -p "$site"
  unzip -q "$BED_DIR/dl/wordpress-$wp.zip" -d "$site"; mv "$site/wordpress" "$site/html"; site="$site/html"
  unzip -q "$BED_DIR/dl/woocommerce.$wc.zip" -d "$site/wp-content/plugins"
  for spec in $plugins; do slug=$(place_plugin "$site" "$spec"); slugs="$slugs $slug"; done
  mkdir -p "$site/wp-content/mu-plugins"; cp "$HERE"/mu-plugins/*.php "$site/wp-content/mu-plugins/"

  local dbc schema
  dbc=$(db_up "$db"); schema="bed_${name//-/_}"
  docker exec "$dbc" sh -c "\$(command -v mariadb || command -v mysql) -h127.0.0.1 -uroot -pbed -e 'DROP DATABASE IF EXISTS $schema; CREATE DATABASE $schema CHARACTER SET utf8mb4'" 2>/dev/null

  cat > "$BED_DIR/sites/$name/bed.ini" <<INI
memory_limit = $memory
max_execution_time = 30
error_log = /var/www/html/wp-content/php-errors.log
log_errors = On
display_errors = Off
INI
  # php_admin_value: WordPress raises the limit on admin screens wherever the host lets it.
  # The site listens on its public port inside the container too, so loopback requests (WP-Cron) work.
  docker run -d --name "p202bed-$name" --network "$NET" -p "127.0.0.1:$port:$port" \
    -v "$site:/var/www/html" -v "$BED_DIR/dl/wp-cli.phar:/wp-cli.phar:ro" \
    -v "$BED_DIR/sites/$name/bed.ini:/usr/local/etc/php/conf.d/zz-bed.ini:ro" \
    --entrypoint bash "wordpress:php$php-apache" -c "chown -R www-data:www-data /var/www/html; sed -i 's/^Listen .*/Listen $port/' /etc/apache2/ports.conf; sed -i 's/:80>/:$port>/' /etc/apache2/sites-available/000-default.conf; echo 'php_admin_value memory_limit $memory' > /etc/apache2/conf-enabled/memory.conf; exec apache2-foreground" >/dev/null
  cut_off "p202bed-$name" || die "$name could not be cut off from the outside world (needs root, nsenter and iptables)"
  local i; for i in $(seq 1 60); do docker exec "p202bed-$name" curl -s -o /dev/null "http://localhost:$port/" && break; [ "$i" -lt 60 ] || die "$name did not answer on port $port"; sleep 0.5; done

  WPCLI_STDIN=1 wpcli "$name" config create --dbname="$schema" --dbuser=root --dbpass=bed --dbhost="$dbc" --skip-check --quiet --extra-php <<PHP
define('WP_DEBUG', true);
define('WP_DEBUG_LOG', '/var/www/html/wp-content/debug.log');
define('WP_DEBUG_DISPLAY', false);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('WP_ACCESSIBLE_HOSTS', 'localhost');
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_ENVIRONMENT_TYPE', 'local');
$([ "$cron" = no ] && echo "define('DISABLE_WP_CRON', true);")
PHP
  wpcli "$name" core install --url="http://localhost:$port" --title="Bed store $name" --admin_user=admin --admin_password=admin --admin_email=owner@example.test --skip-email --quiet
  # WP-CLI guesses these from its own path when it installs; state them.
  wpcli "$name" option update home "http://localhost:$port" --quiet
  wpcli "$name" option update siteurl "http://localhost:$port" --quiet
  wpcli "$name" rewrite structure '/%postname%/' --quiet
  docker exec -u www-data "p202bed-$name" sh -c 'printf "%s\n" "<IfModule mod_rewrite.c>" "RewriteEngine On" "RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]" "RewriteBase /" "RewriteRule ^index\.php$ - [L]" "RewriteCond %{REQUEST_FILENAME} !-f" "RewriteCond %{REQUEST_FILENAME} !-d" "RewriteRule . /index.php [L]" "</IfModule>" > /var/www/html/.htaccess'
  wpcli "$name" plugin activate woocommerce --quiet
  docker cp -q "$HERE/seed.php" "p202bed-$name:/tmp/seed.php"
  wpcli "$name" eval-file /tmp/seed.php
  # WooCommerce's set-up wizard redirects the first admin request, which ends the first activation unsaid.
  for slug in $slugs; do
    wpcli "$name" plugin activate "$slug" --quiet
    wpcli "$name" plugin is-active "$slug" || wpcli "$name" plugin activate "$slug" --quiet
    wpcli "$name" plugin is-active "$slug" || die "$slug did not stay active"
  done
  # Last: on its first requests WooCommerce switches an empty store to the new order tables by itself.
  curl -s -o /dev/null "http://localhost:$port/"
  wpcli "$name" option update woocommerce_custom_orders_table_enabled "$hpos" --quiet
  curl -s -o /dev/null "http://localhost:$port/"
  [ "$(wpcli "$name" eval 'echo Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? "yes" : "no";')" = "$hpos" ] || die "$name does not keep its orders where --hpos $hpos says"
  # Without these an empty log says nothing, and a plugin can reach real hosts.
  [ "$(wpcli "$name" eval 'echo json_encode(array(WP_DEBUG, WP_DEBUG_LOG, WP_HTTP_BLOCK_EXTERNAL, defined("DISABLE_WP_CRON") && DISABLE_WP_CRON));')" = "[true,\"\/var\/www\/html\/wp-content\/debug.log\",true,$([ "$cron" = no ] && echo true || echo false)]" ] || die "$name runs without its settings in wp-config.php"
  echo "http://localhost:$port up: wp $wp, wc $wc, php $php, $db, hpos $hpos, plugins:${slugs:- none} (admin / admin)"
}

down() {
  local name=${1:-}; [ -n "$name" ] || usage
  docker rm -f "p202bed-$name" "p202bed-$name-redis" >/dev/null 2>&1 || true
  docker run --rm -v "$BED_DIR/sites:/sites" --entrypoint rm "wordpress:php8.3-apache" -rf "/sites/$name"
}

cmd=${1:-}; shift || usage
case $cmd in
  up) up "$@";;
  down) down "$@";;
  wp) n=$1; shift; [ "${1:-}" = -- ] && shift; wpcli "$n" "$@";;
  list) docker ps --filter name=p202bed- --format '{{.Names}} {{.Ports}}';;
  *) usage;;
esac
