<?php

namespace Prosper202\OrderAttribution\Orders;

use Prosper202\OrderAttribution\Cache;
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

    /**
     * The order as it is stored now. wc_get_order() answers from what this request read before, while a payment
     * service may have told the store since, in a request of its own, that the order is paid.
     *
     * @return \WC_Order|\WC_Order_Refund|false
     */
    public static function fresh(int $id)
    {
        if (self::usesOrderTables()) {
            $cache = 'Automattic\\WooCommerce\\Caches\\OrderCache';
            if (class_exists($cache)) {
                wc_get_container()->get($cache)->remove($id);
            }
            $data = \WC_Data_Store::load('order');
            if ($data->has_callable('clear_cached_data')) {
                $data->clear_cached_data(array($id));
            }
            // Under the names that those two use.
            foreach (array('orders', 'order_objects', 'orders_data', 'orders_meta') as $group) {
                Cache::drop(\WC_Cache_Helper::get_cache_prefix($group) . $id, $group);
            }
        } else {
            Cache::drop((string) $id, 'posts');
            Cache::drop((string) $id, 'post_meta');
        }
        Cache::drop(\WC_Order::generate_meta_cache_key($id, 'orders'), 'orders');
        return wc_get_order($id);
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

    /**
     * Values kept beside orders.
     *
     * @param int[]    $ids
     * @param string[] $keys
     * @return array<int, array<string, string[]>> order id to key to its values, keys in the order asked for; an order with none is left out
     */
    public static function metas(array $ids, array $keys): array
    {
        global $wpdb;
        if (!$ids) {
            return array();
        }
        $hpos = self::usesOrderTables();
        $owner = $hpos ? 'order_id' : 'post_id';
        $list = implode(', ', array_map('intval', $ids));
        $marks = implode(', ', array_fill(0, count($keys), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a fixed column name, integers, and one %s for each key.
        $rows = self::rows($wpdb->prepare("SELECT $owner AS id, meta_key, meta_value FROM %i WHERE $owner IN ($list) AND meta_key IN ($marks)", array_merge(array($hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta), $keys)));
        $found = array();
        foreach ($keys as $key) {
            foreach ($rows as $row) {
                if ($row['meta_key'] === $key) {
                    $found[(int) $row['id']][$key][] = (string) $row['meta_value'];
                }
            }
        }
        return $found;
    }

    /**
     * @param int[] $ids
     * @return array<int, array{customer: int, email: string}> whose these orders are; one no longer in the store is left out
     */
    public static function buyers(array $ids): array
    {
        global $wpdb;
        $buyers = array();
        if ($ids && self::usesOrderTables()) {
            $list = implode(', ', array_map('intval', $ids));
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $list is integers.
            foreach (self::rows($wpdb->prepare("SELECT o.id, o.customer_id AS customer, a.email FROM %i o LEFT JOIN %i a ON a.order_id = o.id AND a.address_type = 'billing' WHERE o.id IN ($list)", $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_order_addresses')) as $row) {
                $buyers[(int) $row['id']] = array('customer' => (int) $row['customer'], 'email' => (string) $row['email']);
            }
            return $buyers;
        }
        foreach (self::metas($ids, array('_customer_user', '_billing_email')) as $id => $values) {
            $buyers[$id] = array('customer' => (int) ($values['_customer_user'][0] ?? 0), 'email' => (string) ($values['_billing_email'][0] ?? ''));
        }
        return $buyers;
    }

    /** @param int[] $ids at least one. The order made first, the lower id where two were made in the same second; 0 when none is left. */
    public static function earliest(array $ids): int
    {
        global $wpdb;
        $list = implode(', ', array_map('intval', $ids));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $list is integers.
        $rows = self::rows(self::usesOrderTables()
            ? $wpdb->prepare("SELECT id FROM %i WHERE id IN ($list) ORDER BY date_created_gmt, id LIMIT 1", $wpdb->prefix . 'wc_orders')
            : $wpdb->prepare("SELECT ID AS id FROM %i WHERE ID IN ($list) ORDER BY post_date_gmt, ID LIMIT 1", $wpdb->posts));
        // phpcs:enable
        return $rows ? (int) $rows[0]['id'] : 0;
    }

    /** The oldest order still in the store that carries this value; 0 when there is none. */
    public static function oldestWith(string $key, string $value): int
    {
        global $wpdb;
        $drafts = self::drafts();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $drafts is a fixed list.
        $rows = self::rows(self::usesOrderTables()
            ? $wpdb->prepare("SELECT o.id FROM %i o INNER JOIN %i m ON m.order_id = o.id WHERE m.meta_key = %s AND m.meta_value = %s AND o.type = 'shop_order' AND o.status NOT IN ($drafts) ORDER BY o.date_created_gmt, o.id LIMIT 1", $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_orders_meta', $key, $value)
            : $wpdb->prepare("SELECT o.ID AS id FROM %i o INNER JOIN %i m ON m.post_id = o.ID WHERE m.meta_key = %s AND m.meta_value = %s AND o.post_type = 'shop_order' AND o.post_status NOT IN ($drafts) ORDER BY o.post_date_gmt, o.ID LIMIT 1", $wpdb->posts, $wpdb->postmeta, $key, $value));
        // phpcs:enable
        return $rows ? (int) $rows[0]['id'] : 0;
    }

    /**
     * Orders with ids below $below (0 for the newest), newest id first, with what is stored of their amounts, date
     * and customer. Currency and email are as WC_Order reads them, which takes no text that is none.
     *
     * @return array<int, array{status: string, currency: string, total: string, tax: string[], shipping: string, created: string, customer: string, email: string, key: string, anonymised: bool}>
     */
    public static function page(int $below, int $limit): array
    {
        global $wpdb;
        $hpos = self::usesOrderTables();
        $table = $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts;
        $below = $below ?: (int) self::rows($wpdb->prepare('SELECT MAX(id) AS n FROM %i', $table))[0]['n'] + 1;
        $drafts = self::drafts();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $drafts is a fixed list.
        $select = $hpos
            // WooCommerce takes an order's email from its address, and keeps the one beside the order for searches.
            ? $wpdb->prepare("SELECT o.id, o.status, o.currency, o.total_amount AS total, o.tax_amount AS tax, d.shipping_tax_amount AS shipping_tax, d.shipping_total_amount AS shipping, o.date_created_gmt AS created, o.customer_id AS customer, a.email, d.order_key FROM %i o LEFT JOIN %i d ON d.order_id = o.id LEFT JOIN %i a ON a.order_id = o.id AND a.address_type = 'billing' WHERE o.type = 'shop_order' AND o.status NOT IN ($drafts)", $table, $wpdb->prefix . 'wc_order_operational_data', $wpdb->prefix . 'wc_order_addresses')
            : $wpdb->prepare("SELECT o.ID AS id, o.post_status AS status, o.post_date_gmt AS created FROM %i o WHERE o.post_type = 'shop_order' AND o.post_status NOT IN ($drafts)", $table);
        // phpcs:enable
        // Asked for all ids below, MySQL reads every order there is to sort out the newest few. A stretch of ids it
        // finds at once; where a stretch holds few orders, the next one is longer.
        $orders = array();
        for ($span = 4 * $limit; $below > 1 && count($orders) < $limit; $span *= 4) {
            $from = max(1, $below - $span);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $select is prepared above.
            foreach (self::rows($select . $wpdb->prepare(' AND o.id < %d AND o.id >= %d ORDER BY o.id DESC LIMIT %d', $below, $from, $limit - count($orders))) as $row) {
                $orders[(int) $row['id']] = array(
                    'status' => self::status((string) $row['status']),
                    // Only the order tables can hold none at all, and WooCommerce then leaves it at that.
                    'currency' => $hpos && $row['currency'] === null ? '' : self::currency((string) ($row['currency'] ?? '')),
                    'total' => (string) ($row['total'] ?? ''),
                    'tax' => $hpos ? array((string) $row['tax'], (string) $row['shipping_tax']) : array(),
                    'shipping' => (string) ($row['shipping'] ?? ''),
                    'created' => (string) $row['created'],
                    'customer' => (string) ($row['customer'] ?? ''),
                    'email' => self::email((string) ($row['email'] ?? '')),
                    'key' => (string) ($row['order_key'] ?? ''),
                    'anonymised' => false,
                );
            }
            $below = $from;
        }
        $names = $hpos ? array() : array('_order_currency' => 'currency', '_order_total' => 'total', '_order_shipping' => 'shipping', '_customer_user' => 'customer', '_billing_email' => 'email', '_order_key' => 'key');
        $taxes = $hpos ? array() : array('_order_tax', '_order_shipping_tax');
        foreach (self::metas(array_keys($orders), array_merge(array('_anonymized'), array_keys($names), $taxes)) as $id => $values) {
            foreach ($values as $key => $texts) {
                if ($key === '_anonymized') {
                    $orders[$id]['anonymised'] = $texts[0] === 'yes';
                } elseif (isset($names[$key])) {
                    $name = $names[$key];
                    $orders[$id][$name] = $name === 'currency' ? self::currency($texts[0]) : ($name === 'email' ? self::email($texts[0]) : $texts[0]);
                } else {
                    $orders[$id]['tax'][] = $texts[0];
                }
            }
        }
        foreach ($orders as $id => $order) {
            $orders[$id]['anonymised'] = $order['anonymised'] || self::isNobodys($order['email']);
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

    /**
     * How many orders have no row of ours yet.
     *
     * @param int[] $except orders not to count
     */
    public static function unread(array $except = array()): int
    {
        global $wpdb;
        $drafts = self::drafts();
        $except = implode(', ', array_map('intval', $except)) ?: '0';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $drafts is a fixed list, $except integers.
        $rows = self::rows(self::usesOrderTables()
            ? $wpdb->prepare("SELECT COUNT(*) AS n FROM %i o LEFT JOIN %i r ON r.order_id = o.id WHERE o.type = 'shop_order' AND o.status NOT IN ($drafts) AND o.id NOT IN ($except) AND r.order_id IS NULL", $wpdb->prefix . 'wc_orders', Schema::table('orders'))
            : $wpdb->prepare("SELECT COUNT(*) AS n FROM %i o LEFT JOIN %i r ON r.order_id = o.ID WHERE o.post_type = 'shop_order' AND o.post_status NOT IN ($drafts) AND o.ID NOT IN ($except) AND r.order_id IS NULL", $wpdb->posts, Schema::table('orders')));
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

    /** As WC_Abstract_Order::set_currency() takes it. */
    private static function currency(string $stored): string
    {
        return $stored === '' ? get_woocommerce_currency() : (isset(get_woocommerce_currencies()[$stored]) ? $stored : '');
    }

    /** As WC_Order::set_billing_email() takes it. */
    private static function email(string $stored): string
    {
        return is_email($stored) ? sanitize_email($stored) : '';
    }

    /** Whether WooCommerce, or a tool that does the same, has taken the buyer off an order. */
    public static function isAnonymised(\WC_Order $order): bool
    {
        return $order->get_meta('_anonymized') === 'yes' || self::isNobodys((string) $order->get_billing_email());
    }

    /** The address WordPress puts in the place of an erased one, the same on every order. */
    public static function isNobodys(string $email): bool
    {
        return substr(strtolower(trim($email)), -13) === '@site.invalid';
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
