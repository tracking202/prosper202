<?php

namespace Prosper202\OrderAttribution\Orders;

use Prosper202\OrderAttribution\DatabaseError;
use Prosper202\OrderAttribution\Schema;

defined('ABSPATH') || exit;

/**
 * Reads WooCommerce's order storage in sets, in either layout (its own order tables, or WordPress posts).
 * Only reads: one order's truth is still the WC_Order, and every difference found here is settled through it.
 * Every method throws when a read failed, so that an error is never taken for "there is none".
 */
final class Store
{
    /** Statuses of a cart that is not an order yet. */
    const DRAFTS = array('checkout-draft', 'auto-draft', 'draft', 'new');

    public static function usesOrderTables(): bool
    {
        return class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil')
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    /** Subscriptions are WC_Order objects too, and fire the same hooks. */
    public static function isOrder($order): bool
    {
        return $order instanceof \WC_Order && $order->get_type() === 'shop_order' && !in_array($order->get_status(), self::DRAFTS, true);
    }

    /** @return array{type: string, status: string, parent: int}|null null when no such record is stored */
    public static function record(int $id): ?array
    {
        global $wpdb;
        $rows = self::rows(self::usesOrderTables()
            ? $wpdb->prepare('SELECT type, status, parent_order_id AS parent FROM %i WHERE id = %d', $wpdb->prefix . 'wc_orders', $id)
            : $wpdb->prepare('SELECT post_type AS type, post_status AS status, post_parent AS parent FROM %i WHERE ID = %d', $wpdb->posts, $id));
        return $rows ? array('type' => (string) $rows[0]['type'], 'status' => self::status((string) $rows[0]['status']), 'parent' => (int) $rows[0]['parent']) : null;
    }

    /** One value kept beside an order or a subscription; '' when there is none. */
    public static function meta(int $id, string $key): string
    {
        global $wpdb;
        $rows = self::rows(self::usesOrderTables()
            ? $wpdb->prepare('SELECT meta_value FROM %i WHERE order_id = %d AND meta_key = %s ORDER BY id LIMIT 1', $wpdb->prefix . 'wc_orders_meta', $id, $key)
            : $wpdb->prepare('SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1', $wpdb->postmeta, $id, $key));
        return $rows ? (string) $rows[0]['meta_value'] : '';
    }

    /** The oldest order still in the store that carries this value; 0 when there is none. */
    public static function oldestWith(string $key, string $value): int
    {
        global $wpdb;
        $rows = self::rows(self::usesOrderTables()
            ? $wpdb->prepare("SELECT o.id FROM %i o INNER JOIN %i m ON m.order_id = o.id WHERE m.meta_key = %s AND m.meta_value = %s AND o.type = 'shop_order' ORDER BY o.date_created_gmt, o.id LIMIT 1", $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_orders_meta', $key, $value)
            : $wpdb->prepare("SELECT o.ID AS id FROM %i o INNER JOIN %i m ON m.post_id = o.ID WHERE m.meta_key = %s AND m.meta_value = %s AND o.post_type = 'shop_order' ORDER BY o.post_date_gmt, o.ID LIMIT 1", $wpdb->posts, $wpdb->postmeta, $key, $value));
        return $rows ? (int) $rows[0]['id'] : 0;
    }

    /**
     * Orders with ids below $below (0 for the newest), newest id first, with their amounts as stored.
     *
     * @return array<int, array{status: string, currency: string, total: string, tax: string[], shipping: string}>
     */
    public static function page(int $below, int $limit): array
    {
        global $wpdb;
        $below = $below ?: PHP_INT_MAX;
        $drafts = self::drafts();
        $orders = array();
        if (self::usesOrderTables()) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $drafts is a fixed list.
            $sql = $wpdb->prepare("SELECT o.id, o.status, o.currency, o.total_amount AS total, o.tax_amount AS tax, d.shipping_tax_amount AS shipping_tax, d.shipping_total_amount AS shipping FROM %i o LEFT JOIN %i d ON d.order_id = o.id WHERE o.type = 'shop_order' AND o.id < %d AND o.status NOT IN ($drafts) ORDER BY o.id DESC LIMIT %d", $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_order_operational_data', $below, $limit);
            foreach (self::rows($sql) as $row) {
                $orders[(int) $row['id']] = array('status' => self::status((string) $row['status']), 'currency' => (string) $row['currency'], 'total' => (string) $row['total'], 'tax' => array((string) $row['tax'], (string) $row['shipping_tax']), 'shipping' => (string) $row['shipping']);
            }
            return $orders;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $drafts is a fixed list.
        $sql = $wpdb->prepare("SELECT ID AS id, post_status AS status FROM %i WHERE post_type = 'shop_order' AND ID < %d AND post_status NOT IN ($drafts) ORDER BY ID DESC LIMIT %d", $wpdb->posts, $below, $limit);
        foreach (self::rows($sql) as $row) {
            $orders[(int) $row['id']] = array('status' => self::status((string) $row['status']), 'currency' => '', 'total' => '', 'tax' => array(), 'shipping' => '');
        }
        if (!$orders) {
            return $orders;
        }
        $ids = implode(', ', array_keys($orders));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids are integers read above.
        $sql = $wpdb->prepare("SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN ($ids) AND meta_key IN ('_order_currency', '_order_total', '_order_tax', '_order_shipping_tax', '_order_shipping')", $wpdb->postmeta);
        $names = array('_order_currency' => 'currency', '_order_total' => 'total', '_order_shipping' => 'shipping');
        foreach (self::rows($sql) as $row) {
            $id = (int) $row['post_id'];
            if (isset($names[$row['meta_key']])) {
                $orders[$id][$names[$row['meta_key']]] = (string) $row['meta_value'];
            } else {
                $orders[$id]['tax'][] = (string) $row['meta_value'];
            }
        }
        return $orders;
    }

    /**
     * The amounts refunded, as stored. Read here and not from WC_Order::get_total_refunded(), which keeps its
     * answer in the object cache and is not told when a refund is deleted.
     *
     * @param int[] $orderIds
     * @return array<int, string[]> order id to its refunds' amounts; an order with none is left out
     */
    public static function refunds(array $orderIds): array
    {
        global $wpdb;
        if (!$orderIds) {
            return array();
        }
        $ids = implode(', ', array_map('intval', $orderIds));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids are integers.
        $hpos = self::usesOrderTables();
        $rows = self::rows($hpos
            ? $wpdb->prepare("SELECT parent_order_id AS parent, total_amount AS amount FROM %i WHERE type = 'shop_order_refund' AND parent_order_id IN ($ids)", $wpdb->prefix . 'wc_orders')
            : $wpdb->prepare("SELECT p.post_parent AS parent, m.meta_value AS amount FROM %i p INNER JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_refund_amount' WHERE p.post_type = 'shop_order_refund' AND p.post_parent IN ($ids)", $wpdb->posts, $wpdb->postmeta));
        // phpcs:enable
        $refunds = array();
        foreach ($rows as $row) {
            $amount = (string) $row['amount'];
            if ($hpos) {
                // The order tables hold a refund as a negative total.
                $amount = strncmp($amount, '-', 1) === 0 ? substr($amount, 1) : '-' . $amount;
            }
            $refunds[(int) $row['parent']][] = $amount;
        }
        return $refunds;
    }

    /** How many orders have no row of ours yet. */
    public static function unread(): int
    {
        global $wpdb;
        $drafts = self::drafts();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $drafts is a fixed list.
        $rows = self::rows(self::usesOrderTables()
            ? $wpdb->prepare("SELECT COUNT(*) AS n FROM %i o LEFT JOIN %i r ON r.order_id = o.id WHERE o.type = 'shop_order' AND o.status NOT IN ($drafts) AND r.order_id IS NULL", $wpdb->prefix . 'wc_orders', Schema::table('orders'))
            : $wpdb->prepare("SELECT COUNT(*) AS n FROM %i o LEFT JOIN %i r ON r.order_id = o.ID WHERE o.post_type = 'shop_order' AND o.post_status NOT IN ($drafts) AND r.order_id IS NULL", $wpdb->posts, Schema::table('orders')));
        // phpcs:enable
        return (int) $rows[0]['n'];
    }

    /**
     * @param string $sql prepared
     * @return array<int, array<string, string|null>>
     * @throws \RuntimeException when the read failed
     */
    public static function rows(string $sql): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- every caller hands over a prepared statement.
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            throw DatabaseError::after('a read');
        }
        return $rows;
    }

    private static function drafts(): string
    {
        return "'" . implode("', '", self::DRAFTS) . "', 'wc-" . implode("', 'wc-", self::DRAFTS) . "'";
    }

    private static function status(string $status): string
    {
        return strncmp($status, 'wc-', 3) === 0 ? substr($status, 3) : $status;
    }
}
