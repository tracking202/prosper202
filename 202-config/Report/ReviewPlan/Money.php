<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

/** Amounts in a review plan's text: whole above 100, cents below. */
final class Money
{
    private const SYMBOL = ['USD' => '$', 'EUR' => '€', 'GBP' => '£', 'CAD' => 'CA$', 'AUD' => 'A$', 'JPY' => '¥', 'INR' => '₹'];

    private function __construct()
    {
    }

    public static function format(float $amount, string $currency): string
    {
        $places = abs($amount) >= 100 || floor($amount) === $amount ? 0 : 2;
        $digits = number_format(abs($amount), $places);
        $sign = $amount < 0 ? '-' : '';

        return isset(self::SYMBOL[$currency])
            ? $sign . self::SYMBOL[$currency] . $digits
            : $sign . $currency . ' ' . $digits;
    }
}
