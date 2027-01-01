<?php

declare(strict_types=1);

namespace Prosper202\Report\Geo;

/**
 * Geo Confidence's headline: what the spend on pull back and exclude
 * locations bought, and what it would likely have bought at the winners'
 * pace. The likely figure counts sales still to come, so the bought side
 * names them too.
 */
final class MoveHeadline
{
    /**
     * @param array<string, mixed> $moved totals.move_to_scale as GET /reports/geo serves it
     * @param int $pulled how many locations are pull or exclude
     * @param callable(float): string $money formats an amount as HTML-safe text
     */
    public static function html(array $moved, string $metric, int $pulled, callable $money): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $count = static fn (float $n): string => $e(number_format($n));
        $range = static fn (float $low, float $high, callable $as): string => $as($low) . ' to ' . $as($high);
        $where = $pulled === 1 ? 'the location' : 'the ' . number_format($pulled) . ' locations';
        $spent = $money((float) $moved['spend']) . " went to $where to pull back or exclude and ";
        if ($metric === 'roas') {
            return $spent . 'earned ' . $money((float) $moved['income'])
                . self::toCome((float) ($moved['income_to_come'] ?? 0.0), $money)
                . '. Spent where your winners are, it would likely have earned ' . $money((float) $moved['likely_income'])
                . ' (' . $range((float) $moved['likely_income_low'], (float) $moved['likely_income_high'], $money) . ').';
        }
        $sales = (float) $moved['sales'];

        return $spent . 'bought ' . $count($sales) . ($sales == 1.0 ? ' sale' : ' sales')
            . self::toCome((float) ($moved['sales_to_come'] ?? 0.0), $count)
            . '. Spent where your winners are, it would likely have bought ' . $count((float) $moved['likely_sales'])
            . ' (' . $range((float) $moved['likely_sales_low'], (float) $moved['likely_sales_high'], $count) . ').';
    }

    /** " (about N more still to come)", or nothing when N rounds to less than one. */
    private static function toCome(float $amount, callable $as): string
    {
        return round($amount) >= 1 ? ' (about ' . $as($amount) . ' more still to come)' : '';
    }
}
