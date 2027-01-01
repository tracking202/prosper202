<?php

namespace Prosper202\OrderAttribution;

defined('ABSPATH') || exit;

/** The plugin's tables. Changing one means raising VERSION; dbDelta() does the rest on the next request. */
final class Schema
{
    const VERSION = '3';
    const OPTION = 'prosper202_oa_schema';

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'prosper202_' . $name;
    }

    /** @return string[] */
    public static function names(): array
    {
        return array('touches', 'identities', 'orders', 'labels');
    }

    public static function isCurrent(): bool
    {
        return get_option(self::OPTION) === self::VERSION;
    }

    /** Creates or updates the tables. The version is stored only once every table is really there. */
    public static function install(): bool
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();

        dbDelta('CREATE TABLE ' . self::table('touches') . " (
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
  PRIMARY KEY  (touch_id),
  UNIQUE KEY touch_key (touch_key),
  KEY visitor (visitor, touched_gmt),
  KEY touched_gmt (touched_gmt)
) $collate;");

        dbDelta('CREATE TABLE ' . self::table('identities') . " (
  identity_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL,
  hash char(64) NOT NULL,
  visitor char(32) NOT NULL,
  seen_gmt datetime NOT NULL,
  PRIMARY KEY  (identity_id),
  UNIQUE KEY link (kind, hash, visitor),
  KEY visitor (visitor)
) $collate;");

        dbDelta('CREATE TABLE ' . self::table('orders') . " (
  order_id bigint(20) unsigned NOT NULL,
  root_order_id bigint(20) unsigned NOT NULL,
  kind varchar(12) NOT NULL DEFAULT 'order',
  created_gmt datetime NOT NULL,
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
  PRIMARY KEY  (order_id),
  KEY root_order_id (root_order_id),
  KEY created_gmt (created_gmt),
  KEY ad_touch_id (ad_touch_id),
  KEY account_hash (account_hash),
  KEY email_hash (email_hash)
) $collate;");

        dbDelta('CREATE TABLE ' . self::table('labels') . " (
  label_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  platform varchar(30) NOT NULL,
  kind varchar(10) NOT NULL,
  external_id varchar(64) NOT NULL,
  name varchar(190) NOT NULL,
  written_by varchar(10) NOT NULL DEFAULT 'hand',
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (label_id),
  UNIQUE KEY named (platform, kind, external_id)
) $collate;");

        foreach (self::names() as $name) {
            $table = self::table($name);
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return false;
            }
        }
        update_option(self::OPTION, self::VERSION, true);
        return true;
    }

    public static function drop(): void
    {
        global $wpdb;
        foreach (self::names() as $name) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::table($name)));
        }
        delete_option(self::OPTION);
    }
}
