<?php

namespace Prosper202\OrderAttribution\Money;

use Prosper202\OrderAttribution\Orders\Store;

defined('ABSPATH') || exit;

/** What an order is worth, read whole from WooCommerce every time. */
final class OrderMoney
{
    /** The statuses WooCommerce's own revenue reports leave out. Every other one counts, a plugin's own included. */
    const NOT_COUNTED = array('pending', 'failed', 'cancelled', 'trash');

    /** @return array<string, int|string> the money columns of the orders table */
    public static function of(\WC_Order $order): array
    {
        $id = $order->get_id();
        return self::columns(
            $order->get_status(),
            $order->get_currency(),
            self::decimal($order->get_total()),
            array(self::decimal($order->get_total_tax())),
            self::decimal($order->get_shipping_total()),
            Store::refunds(array($id))[$id] ?? array()
        );
    }

    /**
     * The same columns from stored amounts, to find orders whose row is out of date without loading each one.
     *
     * @param array{status: string, currency: string, total: string, tax: string[], shipping: string} $stored
     * @param string[] $refunds
     * @return array<string, int|string>
     */
    public static function ofStored(array $stored, array $refunds): array
    {
        // WC_Order rounds the total, and the sum of the two taxes, to the store's decimals when it reads them; the other amounts stay as stored.
        $decimals = wc_get_price_decimals();
        $total = self::isRound($stored['total'], $decimals) ? $stored['total'] : (string) wc_format_decimal($stored['total'], $decimals);
        $taxes = array_filter($stored['tax'], static function ($tax) {
            return trim($tax, '0.') !== '';
        });
        $tax = $taxes ? (string) wc_format_decimal(round(array_sum(array_map('floatval', $taxes)), $decimals)) : '';
        return self::columns($stored['status'], $stored['currency'], $total, array($tax), $stored['shipping'], $refunds);
    }

    /** Whether an amount has nothing to round off: wc_format_decimal() takes as long as all the rest, for every order every hour. */
    private static function isRound(string $amount, int $decimals): bool
    {
        return strlen($amount) <= 20 && preg_match('/^-?\d{1,10}(?:\.(\d*))?$/', $amount, $m) && trim(substr($m[1] ?? '', $decimals), '0') === '';
    }

    private static function columns(string $status, string $currency, string $total, array $tax, string $shipping, array $refunds): array
    {
        $decimals = Minor::digits($currency, wc_get_price_decimals());
        $gross = Minor::from($total, $decimals);
        $refunded = Minor::sum($refunds, $decimals);
        $counted = in_array($status, self::NOT_COUNTED, true) ? 0 : 1;
        return array(
            'status' => substr($status, 0, 40),
            'counted' => $counted,
            'currency' => substr($currency, 0, 10),
            'decimals' => $decimals,
            'gross' => $gross,
            'tax' => Minor::sum($tax, $decimals),
            'shipping' => Minor::from($shipping, $decimals),
            'refunded' => $refunded,
            'net' => $counted ? $gross - $refunded : 0,
        );
    }

    /** WooCommerce hands amounts over as text; a plugin's filter may hand over a float. */
    private static function decimal($amount): string
    {
        return is_float($amount) ? number_format($amount, Minor::FINE, '.', '') : (string) $amount;
    }
}
