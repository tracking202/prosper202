#!/usr/bin/env bash
# Makes a bed store that is up the first of two shops in one network: multisite.sh NAME PORT folder|subdomain
# The shops: http://localhost:PORT/ and /second/, or http://shop.localhost:PORT/ and http://second.shop.localhost:PORT/.
set -euo pipefail
name=$1 port=$2 kind=$3
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
wp() { "$here/store.sh" wp "$name" -- "$@"; }

if [ "$kind" = subdomain ]; then
  first="http://shop.localhost:$port" second="http://second.shop.localhost:$port" flag=--subdomains
  wp option update home "$first" --quiet; wp option update siteurl "$first" --quiet
  rules='RewriteRule . index.php [L]'
else
  first="http://localhost:$port" second="http://localhost:$port/second" flag=
  rules=$'RewriteRule ^([_0-9a-zA-Z-]+/)?(wp-(content|admin|includes).*) $2 [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?(.*\\.php)$ $2 [L]\nRewriteRule . index.php [L]'
fi
wp core multisite-convert --url="$first" $flag --quiet
printf '%s\n' 'RewriteEngine On' 'RewriteBase /' 'RewriteRule ^index\.php$ - [L]' 'RewriteCond %{REQUEST_FILENAME} -f [OR]' 'RewriteCond %{REQUEST_FILENAME} -d' 'RewriteRule ^ - [L]' "$rules" \
  | docker exec -i -u www-data "p202bed-$name" tee /var/www/html/.htaccess >/dev/null
wp site create --url="$first" --slug=second --quiet
wp plugin activate woocommerce --network --url="$first" --quiet
wp plugin activate prosper202-order-attribution --network --url="$first" --quiet
wp eval 'WC_Install::install();' --url="$second"
wp eval-file /tmp/seed.php --url="$second"
# Not "wp rewrite", which starts itself again without the bed's memory limit.
wp eval '$GLOBALS["wp_rewrite"]->set_permalink_structure("/%postname%/"); $GLOBALS["wp_rewrite"]->init(); do_action("init"); flush_rewrite_rules();' --url="$second"
for url in "$first" "$second"; do
  # *.localhost resolves in browsers, not everywhere else.
  host=${url#http://}; host=${host%%/*}; path=${url#http://"$host"}
  [ "$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $host" "http://127.0.0.1:$port$path/product/blue-mug/")" = 200 ] || { echo "$url is not a shop" >&2; exit 1; }
  echo "$url up"
done
