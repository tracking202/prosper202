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
 * oldest order of that subscription still in the store began it. An order that renews several subscriptions belongs
 * to the earliest of their first orders.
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

    /**
     * Where the renewals of an order that is gone belong now, as if each were read anew: with the order that began
     * another subscription they renew, or with the oldest renewal of the same subscription, which takes the place of
     * the one that is gone.
     *
     * @param int[] $renewals oldest first
     * @return array<int, int> renewal to its first order, or to itself when it is now one
     * @throws \RuntimeException when the read failed
     */
    public static function heirs(array $renewals): array
    {
        $roots = $firsts = array();
        foreach (array_chunk($renewals, 500) as $some) {
            foreach (self::subscriptions($some) as $id => $subscriptions) {
                $began = array();
                foreach ($subscriptions as $name => $subscription) {
                    $began[] = $firsts[$name] = $firsts[$name] ?? (self::firstOf($subscription[0], $subscription[1]) ?: $id);
                }
                $first = self::earliest($began, $id);
                $roots[$id] = $first === 0 ? $id : ($roots[$first] ?? (int) (OrderRows::get($first)['root_order_id'] ?? $first));
            }
        }
        return $roots;
    }

    /**
     * @param int[] $renewals
     * @return array<int, array<string, array{0: string, 1: int}>> what each renews, by name. A plugin known only through the filter does not say: '' for all of its orders.
     */
    private static function subscriptions(array $renewals): array
    {
        $found = array_fill_keys($renewals, array());
        foreach (Store::metas($renewals, array('_subscription_renewal', 'wps_sfw_subscription', 'subscriptions')) as $id => $values) {
            foreach ($values as $key => $texts) {
                foreach ($found[$id] ? array() : $texts as $text) {
                    foreach (array_filter(array_map('intval', (array) maybe_unserialize($text))) as $subscription) {
                        $found[$id][$key . ':' . $subscription] = array($key, $subscription);
                    }
                }
            }
        }
        return array_map(static function ($subscriptions) {
            return $subscriptions ?: array('' => array('', 0));
        }, $found);
    }

    /** The first orders of every subscription an order renews come down to the one that was made first. */
    private static function firstOrder(\WC_Order $order): int
    {
        // WooCommerce Subscriptions, and plugins built on it. One order can renew several subscriptions.
        $firsts = array();
        foreach ((array) $order->get_meta('_subscription_renewal', false) as $meta) {
            $firsts[] = is_object($meta) ? self::firstOf('_subscription_renewal', (int) $meta->value) : 0;
        }
        if (array_filter($firsts)) {
            return self::earliest($firsts, $order->get_id());
        }
        // Subscriptions for WooCommerce (WP Swings). The parent can be the word "manual".
        if ($order->get_meta('wps_sfw_renewal_order') === 'yes') {
            $firsts[] = self::existing((int) $order->get_meta('wps_sfw_parent_order_id')) ?: self::firstOf('wps_sfw_subscription', (int) $order->get_meta('wps_sfw_subscription'));
        } elseif ($order->get_meta('is_a_renew') === 'yes') {
            foreach ((array) $order->get_meta('subscriptions') as $subscription) {
                $firsts[] = self::firstOf('subscriptions', (int) $subscription);
            }
        }
        return self::earliest($firsts, $order->get_id());
    }

    /** The order that began a subscription, or the oldest one left; 0 when there is none. */
    private static function firstOf(string $key, int $subscription): int
    {
        if ($subscription <= 0) {
            return 0;
        }
        if ($key === 'subscriptions') {
            // YITH WooCommerce Subscription, whose subscriptions are posts in either order storage.
            $orders = array_map('intval', (array) get_post_meta($subscription, 'order_ids', true));
            return self::existing((int) get_post_meta($subscription, 'order_id', true)) ?: self::earliest(array_map(array(self::class, 'existing'), $orders));
        }
        $parent = $key === '_subscription_renewal' ? Store::record($subscription)['parent'] ?? 0 : (int) Store::meta($subscription, 'wps_parent_order');
        return self::existing($parent) ?: Store::oldestWith($key, (string) $subscription);
    }

    /** @param int[] $orders ids, among which 0 is none */
    private static function earliest(array $orders, int $not = 0): int
    {
        $orders = array_values(array_unique(array_diff($orders, array(0, $not))));
        return count($orders) > 1 ? Store::earliest($orders) : ($orders[0] ?? 0);
    }

    /** The id when it is an order still in the store, else 0. */
    private static function existing(int $id): int
    {
        $record = $id > 0 ? Store::record($id) : null;
        return $record !== null && $record['type'] === 'shop_order' && !in_array($record['status'], Store::DRAFTS, true) ? $id : 0;
    }
}
