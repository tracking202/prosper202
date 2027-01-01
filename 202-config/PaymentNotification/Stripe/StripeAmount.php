<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification\Stripe;

use Prosper202\Destinations\MinorUnits;

/**
 * An amount as Stripe states it, an integer of the currency's smallest unit,
 * as the decimal a conversion holds (docs.stripe.com/currencies): two
 * decimals unless the currency has none or three. Stripe's exceptions to ISO
 * 4217 are its own: ISK and UGX have no decimals and are still stated in
 * hundredths, and MGA is stated whole.
 */
final class StripeAmount
{
    private const DECIMALS = ['ISK' => 2, 'UGX' => 2, 'MGA' => 0];

    private function __construct()
    {
    }

    public static function decimal(int $amount, string $currency): string
    {
        if ($amount < 0) {
            throw new \InvalidArgumentException('an amount of Stripe\'s is not negative');
        }
        $decimals = self::DECIMALS[$currency] ?? (
            MinorUnits::supports($currency)
            ? MinorUnits::exponent($currency)
            : 2
        );
        if ($decimals === 0) {
            return (string) $amount;
        }
        $digits = str_pad((string) $amount, $decimals + 1, '0', STR_PAD_LEFT);

        return substr($digits, 0, -$decimals) . '.' . substr($digits, -$decimals);
    }
}
