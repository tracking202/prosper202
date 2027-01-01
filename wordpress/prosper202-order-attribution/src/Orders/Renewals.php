<?php

namespace Prosper202\OrderAttribution\Orders;

use Prosper202\OrderAttribution\OrderRows;

defined('ABSPATH') || exit;

/**
 * Which order began the subscription that an order renews.
 *
 * An order is a renewal only when the subscription plugin itself says so on that order. Everything else a
 * plugin copies from one order to the next (addresses, WooCommerce's own source, other plugins' notes) is ignored.
 * A resubscribe or a switch is an order the customer placed, so it stays an order with an ad of its own, and the
 * renewals of the subscription it began point at it. When the first order is gone, or there never was one, the
 * oldest order of that subscription still in the store began it.
 *
 * Read from what is stored, not through the plugins' functions, so history stays right once one is switched off.
 */
final class Renewals
{
    /** @return array{root_order_id: int, kind: string} kind is 'order' or 'renewal' */
    public static function describe(\WC_Order $order): array
    {
        return self::follow($order, array());
    }

    /** @param int[] $seen orders already followed. Orders that name each other in a ring belong to the oldest of them. */
    private static function follow(\WC_Order $order, array $seen): array
    {
        $id = $order->get_id();
        /**
         * The order that began the subscription this order renews; 0 when it renews none.
         * For subscription plugins this one does not know.
         *
         * @param int       $first
         * @param \WC_Order $order
         */
        $first = (int) apply_filters('prosper202_oa_renewal_of', self::firstOrder($order), $order);
        if ($first <= 0 || $first === $id) {
            return array('root_order_id' => $id, 'kind' => 'order');
        }
        $ring = array_search($first, $seen, true);
        if ($ring !== false) {
            $root = min(array_merge(array_slice($seen, $ring), array($id)));
            return array('root_order_id' => $root, 'kind' => $root === $id ? 'order' : 'renewal');
        }
        $known = OrderRows::get($first);
        if ($known !== null) {
            $root = (int) $known['root_order_id'];
        } else {
            $parent = wc_get_order($first);
            $root = $parent instanceof \WC_Order ? self::follow($parent, array_merge($seen, array($id)))['root_order_id'] : $first;
        }
        return array('root_order_id' => $root, 'kind' => $root === $id ? 'order' : 'renewal');
    }

    private static function firstOrder(\WC_Order $order): int
    {
        // WooCommerce Subscriptions, and plugins built on it. One order can renew several subscriptions.
        $found = array();
        foreach ((array) $order->get_meta('_subscription_renewal', false) as $meta) {
            $subscription = is_object($meta) ? (int) $meta->value : 0;
            if ($subscription > 0) {
                $record = Store::record($subscription);
                $found[] = self::existing($record['parent'] ?? 0) ?: Store::oldestWith('_subscription_renewal', (string) $subscription);
            }
        }
        $found = array_filter($found);
        if ($found) {
            return min($found);
        }

        // Subscriptions for WooCommerce (WP Swings). The parent can be the word "manual".
        if ($order->get_meta('wps_sfw_renewal_order') === 'yes') {
            $parent = self::existing((int) $order->get_meta('wps_sfw_parent_order_id'));
            $subscription = (int) $order->get_meta('wps_sfw_subscription');
            if ($parent || !$subscription) {
                return $parent;
            }
            return self::existing((int) Store::meta($subscription, 'wps_parent_order')) ?: Store::oldestWith('wps_sfw_subscription', (string) $subscription);
        }

        // YITH WooCommerce Subscription, whose subscriptions are posts in either order storage.
        if ($order->get_meta('is_a_renew') === 'yes') {
            foreach (array_map('intval', (array) $order->get_meta('subscriptions')) as $subscription) {
                $orders = (array) get_post_meta($subscription, 'order_ids', true);
                sort($orders);
                array_unshift($orders, get_post_meta($subscription, 'order_id', true));
                foreach ($orders as $candidate) {
                    if (self::existing((int) $candidate)) {
                        return (int) $candidate;
                    }
                }
            }
        }
        return 0;
    }

    /** The id when it is an order still in the store, else 0. */
    private static function existing(int $id): int
    {
        $record = $id > 0 ? Store::record($id) : null;
        return $record !== null && $record['type'] === 'shop_order' && !in_array($record['status'], Store::DRAFTS, true) ? $id : 0;
    }
}
