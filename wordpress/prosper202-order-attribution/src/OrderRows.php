<?php

namespace Prosper202\OrderAttribution;

defined('ABSPATH') || exit;

/** The plugin's row for each WooCommerce order: its credit and its money. */
final class OrderRows
{
    /** Columns and how $wpdb binds them. */
    const COLUMNS = array(
        'order_id' => '%d', 'root_order_id' => '%d', 'kind' => '%s', 'created_gmt' => '%s', 'placed_gmt' => '%s', 'visitor' => '%s',
        'account_hash' => '%s', 'email_hash' => '%s', 'evidence' => '%s', 'ad_touch_id' => '%d', 'last_touch_id' => '%d',
        'first_touch_id' => '%d', 'woo_source' => '%s', 'gpc' => '%d', 'status' => '%s', 'counted' => '%d', 'currency' => '%s',
        'decimals' => '%d', 'gross' => '%d', 'tax' => '%d', 'shipping' => '%d', 'refunded' => '%d', 'net' => '%d',
        'synced_gmt' => '%s', 'order_key' => '%s',
    );
    /** What an ad is decided by, and what is decided. */
    const DECIDED = array('root_order_id', 'kind', 'placed_gmt', 'visitor', 'account_hash', 'email_hash', 'evidence', 'ad_touch_id', 'last_touch_id', 'first_touch_id');
    /** placed_gmt of a row that version 0.1 wrote, until the background run has dated it. */
    const UNDATED = '1970-01-01 00:00:00';

    /** SQL for when the order of a row counts as placed. Of a row without that, no more is known than WooCommerce's own date. */
    public static function placedSql(string $row): string
    {
        return "CASE WHEN $row.placed_gmt = '" . self::UNDATED . "' THEN $row.created_gmt ELSE $row.placed_gmt END";
    }

    /**
     * @return array<string, string>|null null when there is no row
     * @throws \RuntimeException when the read failed
     */
    public static function get(int $orderId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE order_id = %d', Schema::table('orders'), $orderId), ARRAY_A);
        if ($wpdb->last_error !== '') {
            throw DatabaseError::after('reading an order\'s row');
        }
        if ($row !== null && $row['placed_gmt'] === self::UNDATED) {
            $row['placed_gmt'] = $row['created_gmt'];
        }
        return $row;
    }

    /** The same as placedSql() for a row as it is stored, as a time. */
    public static function placedAt(array $row): int
    {
        return (int) strtotime(($row['placed_gmt'] === self::UNDATED ? $row['created_gmt'] : $row['placed_gmt']) . ' UTC');
    }

    /**
     * Inserts the order's row, or changes only the columns given when it exists.
     *
     * @param array<string, mixed> $values must hold every column when the row is new
     * @param array<string, mixed> $ifNew  more columns, for a new row only
     * @throws \RuntimeException when the write failed
     */
    public static function save(int $orderId, array $values, array $ifNew = array()): void
    {
        global $wpdb;
        unset($values['order_id']);
        $unknown = array_diff_key($values + $ifNew, self::COLUMNS);
        if ($unknown) {
            throw new \InvalidArgumentException('no such order column: ' . esc_html(implode(', ', array_keys($unknown))));
        }
        $table = Schema::table('orders');
        if (self::get($orderId) === null) {
            $row = array_merge(array('order_id' => $orderId), $values, $ifNew);
            $missing = array_diff(array('root_order_id', 'created_gmt', 'synced_gmt'), array_keys($row));
            if ($missing) {
                throw new \InvalidArgumentException('a new order row needs: ' . esc_html(implode(', ', $missing)));
            }
            $row += array('placed_gmt' => $row['created_gmt']);
            $names = implode(', ', array_keys($row));
            $marks = implode(', ', array_intersect_key(self::COLUMNS, $row) ? array_map(static function ($column) {
                return self::COLUMNS[$column];
            }, array_keys($row)) : array());
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- names and marks come from COLUMNS.
            $done = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i ($names) VALUES ($marks)", array_merge(array($table), array_values($row))));
            if ($done === 1) {
                return;
            }
            if ($done === false) {
                throw DatabaseError::after('storing an order\'s row');
            }
            // Another request stored it first: fall through and change that row.
        }
        if (!$values) {
            return;
        }
        $formats = array_map(static function ($column) {
            return self::COLUMNS[$column];
        }, array_keys($values));
        if ($wpdb->update($table, $values, array('order_id' => $orderId), $formats, array('%d')) === false) {
            throw DatabaseError::after('changing an order\'s row');
        }
    }

    /**
     * Changes the row only where what is DECIDED is still as it was read.
     *
     * @param array<string, mixed>  $values
     * @param array<string, string> $was the row that the values were worked out from
     * @return bool false when it was not
     * @throws \RuntimeException when the database refused
     */
    public static function change(int $orderId, array $values, array $was): bool
    {
        global $wpdb;
        $set = $where = $args = array();
        foreach ($values as $column => $value) {
            $set[] = '%i = ' . self::COLUMNS[$column];
            array_push($args, $column, $value);
        }
        $args[] = $orderId;
        foreach (self::DECIDED as $column) {
            // get() dates a row that is not dated yet.
            $where[] = $column === 'placed_gmt' ? 'placed_gmt IN (%s, %s)' : '%i = ' . self::COLUMNS[$column];
            array_push($args, ...($column === 'placed_gmt' ? array($was[$column], self::UNDATED) : array($column, $was[$column])));
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- only marks.
        $done = $wpdb->query($wpdb->prepare('UPDATE %i SET ' . implode(', ', $set) . ' WHERE order_id = %d AND ' . implode(' AND ', $where), array_merge(array(Schema::table('orders')), $args)));
        if ($done === false) {
            throw DatabaseError::after('changing an order\'s row');
        }
        if ($done > 0) {
            return true;
        }
        // None is counted either when the row holds all of it already.
        $row = self::get($orderId);
        return $row !== null && !array_diff_assoc(array_map('strval', $values), $row);
    }

    /**
     * For rows from before there was a key. To read 300,000 orders one by one only for that would take a quarter of an hour.
     *
     * @param array<int, string> $keys by order
     * @throws \RuntimeException when the database refused
     */
    public static function fillKeys(array $keys): void
    {
        global $wpdb;
        if (!$keys) {
            return;
        }
        $args = array(Schema::table('orders'));
        foreach ($keys as $id => $key) {
            array_push($args, $id, $key);
        }
        $list = implode(', ', array_map('intval', array_keys($keys)));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- marks for each value, and $list is integers.
        if ($wpdb->query($wpdb->prepare('UPDATE %i SET order_key = CASE order_id' . str_repeat(' WHEN %d THEN %s', count($keys)) . " ELSE order_key END WHERE order_key = '' AND order_id IN ($list)", $args)) === false) {
            throw DatabaseError::after('storing the keys of orders');
        }
    }

    /** SQL for how the ad of row `$order` was found: as its first order `$root` has it, or once that one is erased, as a renewal does that still names its buyer. */
    public static function evidenceSql(string $order, string $root): string
    {
        return "CASE WHEN $root.evidence = 'erased' AND ($order.account_hash <> '' OR $order.email_hash <> '') THEN $order.evidence ELSE COALESCE($root.evidence, 'none') END";
    }
}
