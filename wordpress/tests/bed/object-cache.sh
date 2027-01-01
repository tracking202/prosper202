#!/usr/bin/env bash
# Gives a bed store that is up a Redis object cache, with the drop-in of the Redis Object Cache plugin:
# object-cache.sh NAME [apart]
# apart: as where the command line has no Redis extension. Its cron reads and writes the database alone, and the pages
# never hear of it. store.sh down NAME takes the Redis server too.
set -euo pipefail
name=$1 apart=${2:-}
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
bed="${P202_BED_DIR:-${TMPDIR:-/tmp}/p202-bed}"
box="p202bed-$name" content=/var/www/html/wp-content
wp() { "$here/store.sh" wp "$name" -- "$@"; }

zip="$bed/dl/redis-cache.zip"
[ -s "$zip" ] || curl -sSfL --retry 3 -o "$zip" https://downloads.wordpress.org/plugin/redis-cache.zip
docker rm -f "$box-redis" >/dev/null 2>&1 || true
docker run -d --name "$box-redis" --network p202bed redis:7-alpine redis-server --save '' >/dev/null
files=$(mktemp -d); trap 'rm -r "$files"' EXIT
unzip -q "$zip" -d "$files"
docker cp -q "$files/redis-cache" "$box:$content/plugins/"
docker exec "$box" chown -R www-data: "$content/plugins/redis-cache"
wp config set WP_REDIS_HOST "$box-redis" --quiet
wp config set WP_REDIS_DISABLED "$([ "$apart" = apart ] && echo "PHP_SAPI === 'cli'" || echo false)" --raw --quiet
docker exec -u www-data "$box" cp "$content/plugins/redis-cache/includes/object-cache.php" "$content/object-cache.php"
wp plugin activate redis-cache --quiet
port=$(docker port "$box" | sed 's/.*://;q')
curl -s -o /dev/null "http://localhost:$port/"
[ "$(docker exec "$box-redis" redis-cli dbsize)" -gt 20 ] || { echo "the pages of $name do not use Redis" >&2; exit 1; }
[ "$(wp eval 'echo wp_using_ext_object_cache() ? "yes" : "no";')" = "$([ "$apart" = apart ] && echo no || echo yes)" ] || { echo "the command line of $name has the wrong cache" >&2; exit 1; }
echo "$name keeps its object cache in Redis${apart:+, its command line none}"
