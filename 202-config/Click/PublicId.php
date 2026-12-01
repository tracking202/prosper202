<?php

declare(strict_types=1);

namespace Prosper202\Click;

/**
 * A public id read from a link or a cookie: a landing page's lpip, a
 * tracker's t202id, a campaign's acip, a click's pci. The column is an
 * integer, so a value compared as text was cast by MySQL first: `12abc`
 * named record 12 and `1e3` record 1000. Exactly one id or none, by the
 * rule ClickId::parse() reads a click id with.
 */
final class PublicId
{
    private function __construct()
    {
    }

    /** 202_aff_campaigns and 202_landing_pages: INT UNSIGNED. */
    public const UNSIGNED_INT_MAX = 4294967295;

    /** 202_rotators.public_id: INT. */
    public const SIGNED_INT_MAX = 2147483647;

    public static function parse(mixed $value): ?int
    {
        return ClickId::parse($value);
    }

    /**
     * A new row's public id: a random digit, the row id, a random digit, so
     * two rows of a table never share one (the middle digits are the id).
     * The leading digit is drawn from those that keep it at most $max, the
     * column's largest value: a larger one was clamped to the maximum by a
     * non-strict server, one id for every row past it, and refused by a
     * strict one. A row id for which no digit fits is refused.
     */
    public static function forRow(int $rowId, int $max): int
    {
        if ($rowId < 1) {
            throw new \InvalidArgumentException('A public id is made for a row id of at least 1, not ' . $rowId);
        }
        $lead = 9;
        while ($lead > 1 && (int) ($lead . $rowId . '9') > $max) {
            $lead--;
        }
        $text = random_int(1, $lead) . $rowId . random_int(1, 9);
        if (strlen($text) > 19 || (int) $text > $max) {
            throw new \RangeException('No public id of row ' . $rowId . ' fits its column (at most ' . $max . ')');
        }

        return (int) $text;
    }
}
