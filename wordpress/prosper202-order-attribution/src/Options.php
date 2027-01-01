<?php

namespace Prosper202\OrderAttribution;

defined('ABSPATH') || exit;

/**
 * Options that several requests write at once. Also on a store whose pages keep an object cache that its cron or
 * command line does not have: what those write goes past the pages' cache.
 */
final class Options
{
    /** As it is stored now, for this request and the next ones. @return mixed false when there is none */
    public static function fresh(string $name)
    {
        foreach (array('alloptions', 'notoptions', $name) as $read) {
            Cache::drop($read, 'options');
        }
        return get_option($name);
    }

    /**
     * As it is stored now, for this request alone: cheap enough for each admin page.
     *
     * @return mixed false when there is none, or the database does not say
     */
    public static function stored(string $name)
    {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name));
        return $value === null ? false : maybe_unserialize($value);
    }

    /** update_option() trusts the cache for what is stored: when that is out of date it may write nothing, or leave it so. */
    public static function save(string $name, $value, bool $autoload): void
    {
        self::fresh($name);
        update_option($name, $value, $autoload);
    }

    /** Unlike add_option(), which writes over what another request has added meanwhile. @return bool whether it was added */
    public static function add(string $name, string $value, bool $autoload): bool
    {
        global $wpdb;
        $got = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, $value, $autoload ? 'yes' : 'no'));
        if ($got === false) {
            throw DatabaseError::after('adding the option ' . esc_html($name));
        }
        self::fresh($name);
        return $got === 1;
    }

    /**
     * delete_option() clears an option loaded with all others from there alone. A page that read it at the wrong moment
     * has kept it under its own name too, and with a shared cache that would be the option from then on.
     */
    public static function delete(string $name): void
    {
        delete_option($name);
        Cache::drop($name, 'options');
    }

    /** Only from what the caller has seen stored: of several requests that saw the same, one gets true. */
    public static function swap(string $name, string $was, string $value): bool
    {
        global $wpdb;
        $got = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $value, $name, $was));
        if ($got === false) {
            throw DatabaseError::after('changing the option ' . esc_html($name));
        }
        self::fresh($name);
        return $got === 1;
    }
}
