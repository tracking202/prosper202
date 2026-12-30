<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

/**
 * What a postback's `status` says about a sale: `reversed` is ours, `RFND`
 * is what a JVZoo affiliate postback's {transaction_type} becomes on a
 * refund (SALE on a sale). Read by the endpoints and by the replay of a
 * logged request, so the two cannot disagree.
 */
final class ReversalStatus
{
    public const REVERSED = 'reversed';
    public const REFUND = 'rfnd';

    private function __construct()
    {
    }

    public static function reverses(mixed $status): bool
    {
        return in_array(self::read($status), [self::REVERSED, self::REFUND], true);
    }

    /**
     * Whether a refund's amount is to be read as none given, which takes back
     * the whole sale. JVZoo does not say what a refund's {affiliate_amount}
     * is; 0 would record a refund of nothing, and a sale is reversed once.
     */
    public static function takesBackAll(mixed $status, mixed $amount): bool
    {
        return self::read($status) === self::REFUND && is_numeric($amount) && (float) $amount === 0.0;
    }

    private static function read(mixed $status): string
    {
        return is_scalar($status) ? strtolower(trim((string) $status)) : '';
    }
}
