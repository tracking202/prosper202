<?php

namespace Prosper202\OrderAttribution\Orders;

use Prosper202\OrderAttribution\Plugin;

defined('ABSPATH') || exit;

/**
 * Keeps each order's row equal to WooCommerce. A hook only notes that an order may have changed; the row is
 * recomputed once per request, from a fresh read, when everything else in the request is done.
 */
final class MoneySync
{
    /** A long import settles its orders in groups of this many rather than holding them all to the end. */
    const HOLD = 50;

    /** @var array<int, true> */
    private static $changed = array();

    public static function register(): void
    {
        // Each hands over the order itself. after_order_object_save also covers a change that fires nothing else.
        add_action('woocommerce_after_order_object_save', array(self::class, 'noteOrder'), 20, 1);
        foreach (array('woocommerce_new_order', 'woocommerce_update_order', 'woocommerce_before_delete_order') as $hook) {
            add_action($hook, array(self::class, 'noteIdAndOrder'), 20, 2);
        }
        foreach (array('woocommerce_order_status_changed', 'woocommerce_order_refunded', 'woocommerce_trash_order', 'woocommerce_untrash_order', 'woocommerce_delete_order') as $hook) {
            add_action($hook, array(self::class, 'noteId'), 20, 1);
        }
        add_action('woocommerce_after_order_refund_object_save', array(self::class, 'noteRefund'), 20, 1);
        add_action('woocommerce_update_order_refund', array(self::class, 'noteIdAndRefund'), 20, 2);
        // Before it goes: older versions of WooCommerce name no order once a refund is deleted.
        add_filter('woocommerce_pre_delete_order_refund', array(self::class, 'noteRefundGoing'), 20, 2);
        // The order list of the posts storage trashes, restores and deletes through WordPress alone.
        foreach (array('trashed_post', 'untrashed_post', 'before_delete_post') as $hook) {
            add_action($hook, array(self::class, 'notePost'), 20, 1);
        }
        add_action('shutdown', array(self::class, 'flush'), 20, 0);
    }

    public static function noteId($id): void
    {
        $id = is_numeric($id) ? (int) $id : 0;
        if ($id > 0) {
            unset(self::$changed[$id]);
            self::$changed[$id] = true;
            if (count(self::$changed) > self::HOLD) {
                self::settle(array_slice(array_keys(self::$changed), 0, -1));
            }
        }
    }

    public static function noteOrder($order): void
    {
        if (Store::isOrder($order)) {
            self::noteId($order->get_id());
        }
    }

    public static function noteIdAndOrder($id, $order = null): void
    {
        $order instanceof \WC_Order ? self::noteOrder($order) : self::noteId($id);
    }

    public static function noteRefund($refund): void
    {
        if ($refund instanceof \WC_Abstract_Order) {
            self::noteId($refund->get_parent_id());
        }
    }

    public static function noteIdAndRefund($id, $refund = null): void
    {
        self::noteRefund($refund);
    }

    /** @return mixed $check, untouched */
    public static function noteRefundGoing($check, $refund = null)
    {
        self::noteRefund($refund);
        return $check;
    }

    public static function notePost($id): void
    {
        $type = get_post_type($id);
        if ($type === 'shop_order') {
            self::noteId($id);
        } elseif ($type === 'shop_order_refund') {
            self::noteId(wp_get_post_parent_id($id));
        }
    }

    /** Settles every order noted so far. Work done here may note more; that is settled too, a few times over at most. */
    public static function flush(): void
    {
        for ($round = 0; $round < 3 && self::$changed; $round++) {
            self::settle(array_keys(self::$changed));
        }
    }

    /** @param int[] $ids */
    private static function settle(array $ids): void
    {
        foreach ($ids as $id) {
            unset(self::$changed[$id]);
            Plugin::quietly(static function () use ($id) {
                self::sync($id);
            }, 'order ' . $id . ' could not be brought up to date');
        }
    }

    /**
     * Makes one order's row say what WooCommerce says now: a new row when there is none, none when the order is gone.
     *
     * @return string 'placed', 'changed', 'same' or 'removed'
     * @throws \Throwable when the order or the row could not be read or written
     */
    public static function sync(int $orderId): string
    {
        $order = Store::fresh($orderId);
        if (!$order) {
            // wc_get_order() answers false for a failed read as well; only a read that worked may remove a row.
            $record = Store::record($orderId);
            if ($record !== null && $record['type'] === 'shop_order') {
                throw new \RuntimeException('WooCommerce could not read the order');
            }
            return Recorder::remove($orderId) ? 'removed' : 'same';
        }
        if (!Store::isOrder($order)) {
            // Also a refund or a subscription that got the number of an order.
            return Recorder::remove($orderId) ? 'removed' : 'same';
        }
        return Recorder::refresh($order);
    }
}
