<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

/**
 * How much of a sale a reversal may take back: the one rule every path that
 * records a reversal asks (the API, postbacks, pixels, the conversion import,
 * payment notifications, Shopify refunds, a reversal of a click's carried
 * value). A reversal never takes back more than is left of its sale. Paths
 * whose sender states amounts the ledger cannot correct (a payment provider's
 * fee, Shopify's refunds) cap at what is left; every other path refuses,
 * naming what is left, so the sender can send it again right.
 */
final class ReversalLimit
{
    /**
     * What is left of a sale: its amount less what its live reversals took
     * back, never below 0. Amounts are units; their signs are ignored, as a
     * reversal's row holds its amount below 0.
     *
     * @param iterable<int> $reversalUnits
     */
    public static function remaining(int $saleUnits, iterable $reversalUnits): int
    {
        $left = abs($saleUnits);
        foreach ($reversalUnits as $units) {
            $left -= abs($units);
        }

        return max(0, $left);
    }

    /**
     * The units (0 or more) a reversal takes back from a sale with
     * $remainingUnits left: the amount it asks for, whatever its sign, or
     * all that is left when it asks for none.
     *
     * @param string $sale names the sale for the refusal ("Conversion 12 (transaction id "A") on click 7")
     * @param string $currency the currency the amounts are in, or '' when it is not known
     * @throws ReversalException (CONFLICT, EXCEEDS_SALE) when it asks for more than is left and may not be capped
     */
    public static function take(?int $askedUnits, int $remainingUnits, bool $capAtRemaining, string $sale, string $currency = ''): int
    {
        if ($remainingUnits < 0) {
            throw new \InvalidArgumentException('what is left of a sale is never below 0');
        }
        $asked = $askedUnits === null ? $remainingUnits : abs($askedUnits);
        if ($asked <= $remainingUnits || $capAtRemaining) {
            return min($asked, $remainingUnits);
        }
        $in = $currency !== '' ? ' ' . $currency : '';
        $left = Amount::fromUnits($remainingUnits);

        throw new ReversalException(
            $sale . ' has ' . $left . $in . ' left to reverse, and this reversal states ' . Amount::fromUnits($asked) . $in
                . '. Send at most ' . $left . ', or no amount to reverse all that is left. Nothing was recorded.',
            ReversalException::CONFLICT,
            ReversalException::EXCEEDS_SALE,
            $left
        );
    }
}
