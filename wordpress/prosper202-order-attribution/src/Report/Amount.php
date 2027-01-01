<?php

namespace Prosper202\OrderAttribution\Report;

use Prosper202\OrderAttribution\Money\Minor;

defined('ABSPATH') || exit;

/** Money as WooCommerce shows it, from minor units. */
final class Amount
{
    /** @return string HTML from wc_price() */
    public static function html(int $minor, int $decimals, string $currency): string
    {
        return wc_price((float) Minor::text($minor, $decimals), array('currency' => $currency, 'decimals' => $decimals));
    }

    public static function text(int $minor, int $decimals, string $currency): string
    {
        return trim(html_entity_decode(wp_strip_all_tags(self::html($minor, $decimals, $currency)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
