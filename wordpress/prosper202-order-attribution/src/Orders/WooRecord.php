<?php

namespace Prosper202\OrderAttribution\Orders;

use Prosper202\OrderAttribution\Capture\ClickParams;
use Prosper202\OrderAttribution\Settings;
use Prosper202\OrderAttribution\Touches;

defined('ABSPATH') || exit;

/** Reads what WooCommerce's own Order Attribution wrote on an order. Never writes there: that data is WooCommerce's. */
final class WooRecord
{
    const PREFIX = '_wc_order_attribution_';

    /** WooCommerce's own origin, untranslated: 'organic:google', 'referral:example.com', 'typein', '' when unknown. */
    public static function source(\WC_Order $order): string
    {
        $type = self::value($order, 'source_type');
        $source = trim(self::value($order, 'utm_source'), '() ');
        return mb_substr($type !== '' && $source !== '' && in_array($type, array('utm', 'organic', 'referral'), true) ? $type . ':' . $source : $type, 0, 190);
    }

    /**
     * Stores the ad click in the entry address WooCommerce kept for the order's visit, for orders this plugin has
     * nothing better for: mostly those placed before it was installed. The visit's start is the click's time.
     * The click belongs to a visitor made up for this order alone, so it can never be given to another order.
     *
     * @return array<string, string>|null the stored touch, or null when the address holds no ad click inside the window
     */
    public static function touch(\WC_Order $order, int $orderTime, int $windowDays): ?array
    {
        $entry = wp_parse_url(self::value($order, 'session_entry'));
        if (empty($entry['query'])) {
            return null;
        }
        $touch = ClickParams::read(ClickParams::parse($entry['query']), ClickParams::host(self::value($order, 'referrer')), $entry['path'] ?? '/', (string) $order->get_customer_user_agent());
        if ($touch === null || (int) $touch['is_ad'] < 1) {
            return null;
        }
        $at = strtotime(self::value($order, 'session_start_time') . ' UTC');
        $at = $at === false || $at > $orderTime ? $orderTime : $at;
        if ($at < $orderTime - $windowDays * 86400) {
            return null;
        }
        // WooCommerce cleans the address as text, which drops its %-escapes; its own fields kept the words whole.
        foreach (array('utm_source' => 'source', 'utm_medium' => 'medium', 'utm_campaign' => 'campaign', 'utm_content' => 'content', 'utm_term' => 'term') as $name => $column) {
            if ($touch[$column] !== '' && self::value($order, 'source_type') === 'utm' && self::value($order, $name) !== '') {
                $touch[$column] = self::value($order, $name);
            }
        }
        $touch['seen_by'] = 'woo';
        return Touches::get(Touches::store(self::visitor($order->get_id()), $touch, $at));
    }

    /** The made-up visitor that holds an order's touch from WooCommerce's record. */
    public static function visitor(int $orderId): string
    {
        return substr(hash_hmac('sha256', 'woocommerce-entry:' . $orderId, Settings::secret()), 0, 32);
    }

    private static function value(\WC_Order $order, string $name): string
    {
        $value = $order->get_meta(self::PREFIX . $name);
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
