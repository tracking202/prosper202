<?php

declare(strict_types=1);

namespace Prosper202\Conversion;

/**
 * The `amount` of a postback or pixel request, read once for every endpoint
 * that takes one (gpb.php, gpx.php, upx.php, their events, and the Inbound
 * Log's "record it now").
 *
 * A decimal number is read however it is written (`.50`, `5.`, `+5`). None
 * (absent, blank, or the network's unfilled macro) is the campaign's payout.
 * Anything else is a refusal, never the campaign's payout: `12,50` is not
 * guessed at.
 */
final class SentAmount
{
    /** Whole digits the ledger reads (Ledger\Amount::toUnits()); what a row holds is checked where it is written. */
    private const MAX_WHOLE_DIGITS = 13;

    /**
     * @param string|null $value the amount as a plain decimal, null when none was sent or it cannot be read
     * @param string|null $refusal why it cannot be read
     */
    private function __construct(public readonly ?string $value, public readonly ?string $refusal)
    {
    }

    public static function of(mixed $sent): self
    {
        if (UnfilledPlaceholder::isMissing($sent)) {
            return new self(null, null);
        }
        // A query string turns "+5" into " 5".
        if (!is_string($sent) || preg_match('/\A([+-]?)(\d*)(?:(\.)(\d*))?\z/D', trim($sent), $m) !== 1
            || $m[2] . ($m[4] ?? '') === '' || strlen(ltrim($m[2], '0')) > self::MAX_WHOLE_DIGITS) {
            return new self(null, 'amount must be a decimal number such as 12.50: a point before the decimals, and no currency'
                . ' sign or thousands separator.');
        }
        $whole = ltrim($m[2], '0');
        $decimals = $m[4] ?? '';

        return new self(
            ($m[1] === '-' ? '-' : '') . ($whole === '' ? '0' : $whole) . ($decimals === '' ? '' : '.' . $decimals),
            null
        );
    }
}
