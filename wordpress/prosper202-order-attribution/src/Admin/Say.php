<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Report\Words;

defined('ABSPATH') || exit;

/** What more than one screen or file says, so that they say the same. */
final class Say
{
    /** "81 orders and 7 renewals", and only the kind there is when there is only one. */
    public static function orders(int $orders, int $renewals): string
    {
        /* translators: %s: number of orders */
        $first = sprintf(_n('%s order', '%s orders', $orders, 'prosper202-order-attribution'), number_format_i18n($orders));
        if ($renewals === 0) {
            return $first;
        }
        /* translators: 1: such as "49 orders", 2: such as "7 renewals" */
        return $orders === 0 ? self::renewals($renewals) : sprintf(__('%1$s and %2$s', 'prosper202-order-attribution'), $first, self::renewals($renewals));
    }

    public static function renewals(int $renewals): string
    {
        /* translators: %s: number of renewals */
        return sprintf(_n('%s renewal', '%s renewals', $renewals, 'prosper202-order-attribution'), number_format_i18n($renewals));
    }

    /** The head of the column that names the ad: it says so when the ad is not chosen by the usual rule. */
    public static function cameFrom(string $credit): string
    {
        $words = __('Came from', 'prosper202-order-attribution');
        /* translators: 1: "Came from", 2: such as "the first visit, ad or not" */
        return $credit === 'ad' ? $words : sprintf(__('%1$s (%2$s)', 'prosper202-order-attribution'), $words, RangeForm::credits()[$credit]);
    }

    /** How an order and its ad were matched, or why they were not, in a word or two; '' when that is not known. */
    public static function matched(array $row): string
    {
        if ($row['evidence'] === 'erased') {
            return __('No longer kept', 'prosper202-order-attribution');
        }
        if ($row['group'] === 'none') {
            return Words::reasons()[$row['evidence']] ?? '';
        }
        return $row['kind'] === 'renewal' ? __('First order\'s ad', 'prosper202-order-attribution') : (Words::matches()[$row['evidence']] ?? '');
    }

    /** The same in a sentence. A renewal was placed by no browser: its ad is the first order's. */
    public static function evidence(array $row): string
    {
        if ($row['evidence'] === 'woocommerce' && (string) $row['click_id'] === '') {
            return __('The tags of the ad\'s link were in WooCommerce\'s own record of the visit.', 'prosper202-order-attribution');
        }
        return $row['kind'] === 'renewal' && $row['evidence'] === 'browser'
            ? __('The browser that clicked the ad placed the first order.', 'prosper202-order-attribution')
            : Words::evidence($row['evidence']);
    }

    /**
     * @param int[] $ids
     * @return array<int, \WC_Order> by id, those that are still in WooCommerce
     */
    public static function load(array $ids): array
    {
        $orders = array();
        foreach ($ids ? wc_get_orders(array('include' => $ids, 'post__in' => $ids, 'limit' => count($ids), 'type' => 'shop_order', 'status' => 'any')) : array() as $order) {
            $orders[$order->get_id()] = $order;
        }
        // 'any' leaves out the trash, and a status whose plugin is gone.
        foreach (array_diff($ids, array_keys($orders)) as $id) {
            $order = wc_get_order($id);
            if ($order instanceof \WC_Order && $order->get_type() === 'shop_order') {
                $orders[(int) $id] = $order;
            }
        }
        return $orders;
    }

    public static function status(string $status): string
    {
        return $status === 'trash' ? __('In the trash', 'prosper202-order-attribution') : wc_get_order_status_name($status);
    }

    /** Where an order is opened, or '': WooCommerce opens none that is in the trash. */
    public static function address(?\WC_Order $order): string
    {
        return $order !== null && $order->get_status() !== 'trash' ? $order->get_edit_order_url() : '';
    }

    /**
     * The numbers the store shows for orders, which a plugin may have made other than their ids.
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    public static function numbers(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $numbers = array_combine($ids, array_map('strval', $ids));
        foreach (has_filter('woocommerce_order_number') ? self::load($ids) : array() as $id => $order) {
            $numbers[$id] = (string) $order->get_order_number();
        }
        return $numbers;
    }
}
