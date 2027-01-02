<?php

namespace Prosper202\OrderAttribution\Money;

defined('ABSPATH') || exit;

/** Money as whole numbers of a currency's smallest unit, read from decimal text without going through floats. */
final class Minor
{
    /** WooCommerce stores amounts to eight places; sums are made at this precision and rounded once. */
    const FINE = 8;

    /** ISO 4217 minor units; every code not named here has two. */
    const DIGITS = array(
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0, 'RWF' => 0,
        'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
    );
    /** Codes WooCommerce offers that are not in ISO 4217 and are divided more finely than money is. */
    const NOT_ISO = array('BTC');

    /**
     * The digits after the point for a currency. The currency decides, not the store's "number of decimals":
     * that setting is for showing prices, and two stores selling in yen must not differ by a factor of 100.
     * Any other three letters are taken for a currency with two. Only the codes in NOT_ISO, and a code that is not
     * three letters, fall back to the setting.
     */
    public static function digits(string $currency, int $storeDecimals = 2): int
    {
        $currency = strtoupper($currency);
        if (in_array($currency, self::NOT_ISO, true) || !preg_match('/^[A-Z]{3}$/', $currency)) {
            $digits = $storeDecimals;
        } else {
            $digits = self::DIGITS[$currency] ?? 2;
        }
        return max(0, min(self::FINE, (int) apply_filters('prosper202_oa_currency_digits', $digits, $currency)));
    }

    /**
     * Digits beyond $decimals are rounded half away from zero, as WooCommerce rounds.
     *
     * @param string $amount decimal text such as '19.90', '-5' or ''; '' is nothing, as WooCommerce writes an empty total
     * @throws \InvalidArgumentException when the text is not an amount, or is too large to hold
     */
    public static function from(string $amount, int $decimals): int
    {
        list($negative, $whole, $fraction) = self::parts($amount);
        $digits = ltrim($whole . substr(str_pad($fraction, $decimals, '0'), 0, $decimals), '0');
        if (strlen($digits) > 18) {
            throw new \InvalidArgumentException('an amount of money is too large: ' . substr($amount, 0, 40)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
        }
        $minor = (int) $digits;
        if (strlen($fraction) > $decimals && $fraction[$decimals] >= '5') {
            $minor++;
        }
        return $negative ? -$minor : $minor;
    }

    /**
     * Adds amounts exactly and rounds the sum once.
     *
     * @param string[] $amounts
     */
    public static function sum(array $amounts, int $decimals): int
    {
        if (!$amounts) {
            return 0;
        }
        $one = 10 ** self::FINE;
        $whole = $fine = 0;
        foreach ($amounts as $amount) {
            // Whole units and parts are added apart, or eight places would leave too few digits for a sum in rials.
            list($negative, $units, $fraction) = self::parts($amount);
            $sign = $negative ? -1 : 1;
            $whole += $sign * self::from($units, 0);
            $fine += $sign * self::from('0.' . $fraction, self::FINE);
        }
        $whole += intdiv($fine, $one);
        $fine %= $one;
        if ($whole !== 0 && $fine !== 0 && ($whole < 0) !== ($fine < 0)) {
            $step = $whole < 0 ? 1 : -1;
            $whole += $step;
            $fine -= $step * $one;
        }
        $text = abs($whole) . '.' . str_pad((string) abs($fine), self::FINE, '0', STR_PAD_LEFT);
        return self::from(($whole < 0 || $fine < 0 ? '-' : '') . $text, $decimals);
    }

    /** @return array{0: bool, 1: string, 2: string} whether it is negative, its whole units and the digits after the point */
    private static function parts(string $amount): array
    {
        $amount = trim($amount);
        if ($amount === '') {
            return array(false, '0', '');
        }
        if (preg_match('/^[+-]?[\d.]+e[+-]?\d+$/i', $amount)) {
            $amount = number_format((float) $amount, self::FINE, '.', '');
        }
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $amount, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new \InvalidArgumentException('not an amount of money: ' . substr($amount, 0, 40)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
        }
        return array($m[1] === '-', $m[2] === '' ? '0' : $m[2], $m[3] ?? '');
    }

    /** '-19.90' for (-1990, 2). */
    public static function text(int $minor, int $decimals): string
    {
        $digits = str_pad((string) abs($minor), $decimals + 1, '0', STR_PAD_LEFT);
        $sign = $minor < 0 ? '-' : '';
        return $decimals === 0 ? $sign . $digits : $sign . substr($digits, 0, -$decimals) . '.' . substr($digits, -$decimals);
    }
}
