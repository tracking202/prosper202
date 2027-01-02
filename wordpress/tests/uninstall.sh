#!/usr/bin/env bash
# Deletes the plugin from a bed store as an owner does: uninstall.sh STORE [address of each shop of a network ...]
# The first shop asked for its data to be deleted. Any further shop did not, and must keep all of it. Before that, a shop
# of its own is added to a network and deleted again.
# OBJECT_CACHE=1 puts a Redis object cache into the store just before the plugin is deleted.
set -euo pipefail
name=$1; shift
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
wp() { "$here/bed/store.sh" wp "$name" -- "$@"; }
shops=("${@:-}")
on() { if [ -n "$1" ]; then wp eval "$2" --url="$1"; else wp eval "$2"; fi; }

left='global $wpdb; $n = $wpdb->esc_like("prosper202_");
  echo implode(" ", array_merge($wpdb->get_col("SHOW TABLES LIKE \"" . $wpdb->esc_like($wpdb->prefix . "prosper202_") . "%\""),
    $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE \"%{$n}%\""),
    $wpdb->get_col("SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE \"%{$n}%\""),
    $wpdb->get_col("SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE \"%{$n}%\""),
    $wpdb->get_col("SELECT hook FROM {$wpdb->prefix}actionscheduler_actions WHERE status = \"pending\" AND hook LIKE \"%{$n}%\""),
    $wpdb->get_col("SELECT DISTINCT CONCAT(\"job:\", hook) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook LIKE \"%{$n}%\""),
    $wpdb->get_col("SELECT CONCAT(\"group:\", slug) FROM {$wpdb->prefix}actionscheduler_groups WHERE slug LIKE \"prosper202%\""),
    $wpdb->get_col("SELECT DISTINCT \"log-of-nothing\" FROM {$wpdb->prefix}actionscheduler_logs l LEFT JOIN {$wpdb->prefix}actionscheduler_actions a ON a.action_id = l.action_id WHERE a.action_id IS NULL"),
    array_filter(array_map(static function ($jobs) use ($n) { return strpos((string) wp_json_encode($jobs), "prosper202_") !== false ? "cron" : ""; }, _get_cron_array()))));'

first=${shops[0]}
if [ -n "$first" ]; then
  tables='global $wpdb; echo count($wpdb->get_col("SHOW TABLES LIKE \"%prosper202\\_%\""));'
  before=$(on "$first" "$tables")
  id=$(wp site create --url="$first" --slug="gone$$" --porcelain)
  gone=$(wp site list --url="$first" --site__in="$id" --field=url)
  on "$gone" 'if (!Prosper202\OrderAttribution\Schema::isCurrent()) { exit(1); }'
  [ "$(on "$first" "$tables")" = $((before + 4)) ] || { echo "FAIL the added shop has no tables of its own"; exit 1; }
  wp site delete "$id" --url="$first" --yes --quiet
  [ "$(on "$first" "$tables")" = "$before" ] || { echo "FAIL tables left behind by a deleted shop"; exit 1; }
  echo "ok   $name: a shop deleted from the network takes its data with it"
fi

i=0
for shop in "${shops[@]}"; do
  # One of everything, and an option of the paid plugin, which is not this one'"'"'s to delete.
  on "$shop" 'use Prosper202\OrderAttribution as P; update_option("bed_new_visitors_max", 5); $_SERVER["REMOTE_ADDR"] = "8.8.8.8";
    P\Settings::save(array("delete_on_uninstall" => '"$([ "$i" = 0 ] && echo true || echo false)"'));
    $ok = P\Capture\Visit::store(P\Capture\Visit::touch(array("gclid" => "Uninstall_1"), "", "/", "page", false), time());
    set_transient("prosper202_oa_flash_1", array("words" => "x"), 300); update_option("prosper202_oa_pro_kept", "1");
    if (!$ok) { exit(1); } P\Background::run(5);'
  before=$(on "$shop" "$left")
  for needed in touches prosper202_oa_secret transient_prosper202_oa_new_ transient_prosper202_oa_flash_1 oa_background_place prosper202_oa_run job:prosper202_oa_run group:prosper202; do
    case " $before " in *"$needed"*) ;; *) echo "FAIL nothing to delete under $needed: $before"; exit 1;; esac
  done
  eval "before_$i=\$before"; i=$((i + 1))
done

# A store that got its object cache after all that was written: what is short-lived is looked for there from now on.
[ -z "${OBJECT_CACHE:-}" ] || "$here/bed/object-cache.sh" "$name"

# A page that read each option just as it was stored has left it in the cache under its own name too.
names='foreach (array("settings", "secret", "schema", "installed_gmt", "background", "background_place", "background_looked") as $n) { $n = "prosper202_oa_$n"; '
[ -z "${OBJECT_CACHE:-}" ] || on "$first" "$names"'wp_cache_set($n, get_option($n), "options"); }'

# An owner who renamed the folder and installed a fresh copy has two. The second one on does no harm, and deleting one of
# them leaves what both use.
old=prosper202-order-attribution-old
wp eval 'exec("cp -RL " . escapeshellarg(WP_PLUGIN_DIR . "/prosper202-order-attribution") . " " . escapeshellarg(WP_PLUGIN_DIR . "/'"$old"'"), $out, $code); exit($code);'
wp plugin activate "$old" ${first:+--network --url="$first"} --quiet
said=$(wp eval 'wp_set_current_user(1); do_action("admin_notices");' ${first:+--url="$first"} --user=1 2>&1)
case "$said" in *"already defined"*) echo "FAIL two copies get in each other's way: $said"; exit 1;; *"Two copies of"*"in the folder $old is running"*) ;; *) echo "FAIL nobody says that there are two copies: $said"; exit 1;; esac
wp plugin deactivate "$old" ${first:+--network --url="$first"} --quiet
wp plugin uninstall "$old" ${first:+--url="$first"} --quiet
case " $(on "$first" "$left") " in *touches*prosper202_oa_secret*) echo "ok   $name: one of two copies deleted, and nothing lost";; *) echo "FAIL deleting a second copy took what the first one uses"; exit 1;; esac

wp plugin deactivate prosper202-order-attribution ${first:+--network --url="$first"} --quiet
for shop in "${shops[@]}"; do
  case " $(on "$shop" "$left") " in *" prosper202_oa_run "*) echo "FAIL ${shop:-the store} still has the job of a plugin that is off"; exit 1;; esac
done
wp plugin uninstall prosper202-order-attribution ${first:+--url="$first"} --quiet

i=0
for shop in "${shops[@]}"; do
  after=$(on "$shop" "$left"); was=before_$i
  if [ "$i" = 0 ]; then
    [ "$after" = prosper202_oa_pro_kept ] || { echo "FAIL left behind: $after"; exit 1; }
    cached=$(on "$shop" 'wp_cache_delete("notoptions", "options"); '"$names"'if (get_option($n) !== false) { echo "$n "; } }')
    [ -z "$cached" ] || { echo "FAIL still read from the cache: $cached"; exit 1; }
  else
    for one in ${!was}; do
      case "$one" in cron|prosper202_oa_run|prosper202_oa_background_looked) continue;; esac # Work that stops with the plugin.
      case " $after " in *" $one "*) ;; *) echo "FAIL $shop lost $one"; exit 1;; esac
    done
  fi
  on "$shop" 'delete_option("prosper202_oa_pro_kept"); delete_option("bed_new_visitors_max");'
  i=$((i + 1))
done
echo "ok   $name: deleted where asked, kept elsewhere"
