<?php

namespace Prosper202\OrderAttribution;

defined('ABSPATH') || exit;

/** The plugin's tables. Changing one means raising VERSION; dbDelta() does the rest on the next request. */
final class Schema
{
    const VERSION = '6';
    const OPTION = 'prosper202_oa_schema';
    /**
     * Columns and keys a table got later. One that exists gets them in the background: with 300,000 orders that takes longer
     * than a shopper should wait, and where the database refuses it all the rest goes on. So no VERSION is raised for them,
     * and whoever uses such a column asks has() first.
     */
    const LATER = array('orders' => array('order_key', 'KEY last_touch_id', 'KEY first_touch_id'));

    /** What dbDelta() is given of each table. One column or key a line, two spaces after PRIMARY KEY. */
    const DEFINITIONS = array(
        'touches' => "
  touch_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  touch_key char(32) NOT NULL,
  visitor char(32) NOT NULL,
  touched_gmt datetime NOT NULL,
  stored_gmt datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  is_ad tinyint(3) unsigned NOT NULL DEFAULT 0,
  platform varchar(30) NOT NULL DEFAULT '',
  channel varchar(30) NOT NULL DEFAULT '',
  click_id_type varchar(20) NOT NULL DEFAULT '',
  click_id text NOT NULL,
  source varchar(150) NOT NULL DEFAULT '',
  medium varchar(100) NOT NULL DEFAULT '',
  campaign varchar(190) NOT NULL DEFAULT '',
  content varchar(190) NOT NULL DEFAULT '',
  term varchar(190) NOT NULL DEFAULT '',
  campaign_id varchar(64) NOT NULL DEFAULT '',
  adgroup_id varchar(64) NOT NULL DEFAULT '',
  ad_id varchar(64) NOT NULL DEFAULT '',
  landing_path varchar(190) NOT NULL DEFAULT '',
  referrer_host varchar(190) NOT NULL DEFAULT '',
  device varchar(10) NOT NULL DEFAULT '',
  seen_by varchar(10) NOT NULL DEFAULT '',
  gpc tinyint(3) unsigned NOT NULL DEFAULT 0,
  account_hash varchar(64) NOT NULL DEFAULT '',
  PRIMARY KEY  (touch_id),
  UNIQUE KEY touch_key (touch_key),
  KEY visitor (visitor, touched_gmt),
  KEY touched_gmt (touched_gmt),
  KEY account_hash (account_hash)",
        'identities' => "
  identity_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL,
  hash char(64) NOT NULL,
  visitor char(32) NOT NULL,
  seen_gmt datetime NOT NULL,
  PRIMARY KEY  (identity_id),
  UNIQUE KEY link (kind, hash, visitor),
  KEY visitor (visitor)",
        'orders' => "
  order_id bigint(20) unsigned NOT NULL,
  root_order_id bigint(20) unsigned NOT NULL,
  kind varchar(12) NOT NULL DEFAULT 'order',
  created_gmt datetime NOT NULL,
  placed_gmt datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  visitor char(32) NOT NULL DEFAULT '',
  account_hash char(64) NOT NULL DEFAULT '',
  email_hash char(64) NOT NULL DEFAULT '',
  evidence varchar(12) NOT NULL DEFAULT 'none',
  ad_touch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  last_touch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  first_touch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  woo_source varchar(190) NOT NULL DEFAULT '',
  gpc tinyint(3) unsigned NOT NULL DEFAULT 0,
  status varchar(40) NOT NULL DEFAULT '',
  counted tinyint(3) unsigned NOT NULL DEFAULT 0,
  currency varchar(10) NOT NULL DEFAULT '',
  decimals tinyint(3) unsigned NOT NULL DEFAULT 2,
  gross bigint(20) NOT NULL DEFAULT 0,
  tax bigint(20) NOT NULL DEFAULT 0,
  shipping bigint(20) NOT NULL DEFAULT 0,
  refunded bigint(20) NOT NULL DEFAULT 0,
  net bigint(20) NOT NULL DEFAULT 0,
  synced_gmt datetime NOT NULL,
  order_key char(32) NOT NULL DEFAULT '',
  PRIMARY KEY  (order_id),
  KEY root_order_id (root_order_id),
  KEY created_gmt (created_gmt),
  KEY ad_touch_id (ad_touch_id),
  KEY last_touch_id (last_touch_id),
  KEY first_touch_id (first_touch_id),
  KEY account_hash (account_hash),
  KEY email_hash (email_hash),
  KEY visitor (visitor)",
        'labels' => "
  label_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  platform varchar(30) NOT NULL,
  kind varchar(10) NOT NULL,
  external_id varchar(64) NOT NULL,
  name varchar(190) NOT NULL,
  written_by varchar(10) NOT NULL DEFAULT 'hand',
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (label_id),
  UNIQUE KEY named (platform, kind, external_id)",
    );

    /** @var array<string, true> */
    private static $has = array();

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'prosper202_' . $name;
    }

    /** @return string[] */
    public static function names(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    public static function isCurrent(): bool
    {
        return get_option(self::OPTION) === self::VERSION;
    }

    /** Whether the last attempt to make this version's tables failed. */
    public static function hasFailed(): bool
    {
        return get_option(self::OPTION) === 'failed ' . self::VERSION;
    }

    /** False when a table is gone, as after a move that took only WordPress's own. True also when the database does not say. */
    public static function isWhole(): bool
    {
        global $wpdb;
        $found = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like(self::table('')) . '%'));
        // Some servers keep every name in lower case.
        return $wpdb->last_error !== '' || !array_diff(array_map('strtolower', array_map(array(self::class, 'table'), self::names())), array_map('strtolower', $found));
    }

    /** Creates or updates the tables. The version is stored only once every table is really there. */
    public static function install(): bool
    {
        $done = self::make();
        Options::save(self::OPTION, $done ? self::VERSION : 'failed ' . self::VERSION, true);
        return $done;
    }

    private static function make(): bool
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        foreach (self::DEFINITIONS as $name => $lines) {
            if (isset(self::LATER[$name]) && self::exists($name)) {
                $lines = preg_replace('/^  (?:' . implode('|', self::LATER[$name]) . ') .*\n/m', '', $lines);
            }
            if (!self::shape(self::table($name), $lines)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Gives one table its columns and keys, and says whether it has them all now. Several of the first visitors may do
     * this at once: all but one then hear that it is there already, or are stopped as a deadlock. That is no fault, so
     * only what is missing after two tries is tried where WordPress writes the reason in the log.
     */
    private static function shape(string $table, string $lines): bool
    {
        global $wpdb;
        preg_match_all('/^ *(?:PRIMARY KEY|(?:UNIQUE )?KEY (\w+)|(\w+)) /m', $lines, $names);
        $shown = $wpdb->suppress_errors(true);
        $isWhole = false;
        foreach (array(true, true, $shown) as $isQuiet) {
            $wpdb->suppress_errors($isQuiet);
            dbDelta("CREATE TABLE $table ($lines\n) " . $wpdb->get_charset_collate() . ';');
            $wpdb->suppress_errors(true);
            $columns = $wpdb->get_col($wpdb->prepare('DESCRIBE %i', $table));
            $keys = $wpdb->get_col($wpdb->prepare('SHOW INDEX FROM %i', $table), 2);
            $isWhole = !array_diff(array_filter($names[2]), $columns) && !array_diff(array_filter($names[1]), $keys);
            if ($isWhole) {
                break;
            }
        }
        $wpdb->suppress_errors($shown);
        return $isWhole;
    }

    private static function exists(string $name): bool
    {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like(self::table($name))));
    }

    /** Whether a table has one of its LATER columns. False also when the database does not say. */
    public static function has(string $name, string $column): bool
    {
        global $wpdb;
        $table = self::table($name);
        if (!isset(self::$has[$table . '.' . $column]) && in_array($column, (array) $wpdb->get_col($wpdb->prepare('DESCRIBE %i', $table)), true)) {
            self::$has[$table . '.' . $column] = true;
        }
        return isset(self::$has[$table . '.' . $column]);
    }

    /** @return array<string, string[]> what is LATER and still missing, by table */
    public static function missing(): array
    {
        global $wpdb;
        $missing = array();
        foreach (self::LATER as $name => $later) {
            $found = $wpdb->get_col($wpdb->prepare('DESCRIBE %i', self::table($name)));
            $failed = $wpdb->last_error;
            foreach ($wpdb->get_col($wpdb->prepare('SHOW INDEX FROM %i', self::table($name)), 2) as $key) {
                $found[] = 'KEY ' . $key;
            }
            if ($failed . $wpdb->last_error !== '') {
                throw DatabaseError::after('reading the columns and keys of a table');
            }
            $missing[$name] = array_values(array_diff($later, $found));
        }
        return array_filter($missing);
    }

    /**
     * Adds them while the table goes on being read and written. Where the database cannot do that, or something holds the
     * table and every shopper would queue behind this, it is left for another time.
     *
     * @param array<string, string[]> $missing
     * @return string why not, or ''
     */
    public static function add(array $missing): string
    {
        global $wpdb;
        $shown = $wpdb->suppress_errors(true);
        $wait = $wpdb->get_var('SELECT @@SESSION.lock_wait_timeout');
        $failed = '';
        if ($wait !== null) {
            $wpdb->query('SET SESSION lock_wait_timeout = 2');
        }
        foreach ($missing as $name => $later) {
            preg_match_all('/^  ((?:' . implode('|', $later) . ') .*),$/m', self::DEFINITIONS[$name], $lines);
            $add = 'ADD ' . implode(', ADD ', $lines[1]);
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $add is lines of DEFINITIONS.
            if ($wpdb->query($wpdb->prepare("ALTER TABLE %i $add, ALGORITHM=INPLACE, LOCK=NONE", self::table($name))) === false) {
                $failed = $wpdb->last_error;
            }
        }
        if ($wait !== null) {
            $wpdb->query($wpdb->prepare('SET SESSION lock_wait_timeout = %d', $wait));
        }
        $wpdb->suppress_errors($shown);
        return $failed;
    }

    /** Runs the work on every site of a network in turn, or on the only site. */
    public static function onEverySite(callable $work): void
    {
        if (!is_multisite()) {
            $work();
            return;
        }
        $from = 0;
        do {
            $sites = get_sites(array('fields' => 'ids', 'number' => 100, 'offset' => $from, 'orderby' => 'id'));
            foreach ($sites as $site) {
                switch_to_blog((int) $site);
                try {
                    $work();
                } finally {
                    restore_current_blog();
                }
            }
            $from += 100;
        } while (count($sites) === 100);
    }

    /**
     * WordPress deletes only its own tables with a site of a network, and would leave its buyers' data behind.
     *
     * @param mixed $tables
     * @param mixed $site
     * @return mixed
     */
    public static function withSite($tables, $site)
    {
        global $wpdb;
        foreach (is_array($tables) ? self::names() : array() as $name) {
            $tables[] = $wpdb->get_blog_prefix((int) $site) . 'prosper202_' . $name;
        }
        return $tables;
    }

    public static function drop(): void
    {
        global $wpdb;
        foreach (self::names() as $name) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::table($name)));
        }
        Options::delete(self::OPTION);
    }
}
