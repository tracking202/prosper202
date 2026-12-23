<?php

declare(strict_types=1);

namespace Api\V3\Support;

/**
 * Each version's profit per visitor (its revenue less its cost, over its
 * visitors) and which version leads by it. This is what the test has seen,
 * never a certain result: the call SplitTestAnalysis makes is about the
 * conversion rate alone.
 *
 * A version's profit is null, never 0 and never its revenue, when a visitor
 * of its has no cost recorded, or when its revenue or its cost is not known
 * to be in one currency, the same for both. A leader is named only when the
 * profit of every tested version is known.
 */
final class SplitTestProfit
{
    /** Said with a leader, wherever one is named. */
    public const NOT_CERTAIN = 'Only the conversion rate is tested for certainty.';

    private function __construct()
    {
    }

    /**
     * @param list<array<string, mixed>> $versions name, tested, visitors, revenue (null when withheld), cost and cost_missing
     * @param string|null $revenueCurrency null when there is no revenue, or no single currency
     * @param array{0: ?string, 1: ?string} $cost the costs' currency, or null and why
     * @return array{versions: list<array{cost: ?float, profit_per_visitor: ?float}>, profit: array{currency: ?string, leader: ?string, ahead_by: ?float, note: ?string, summary: string}}
     */
    public static function of(array $versions, ?string $revenueCurrency, array $cost): array
    {
        [$currency, $note] = $cost;
        $withheld = array_filter($versions, static fn (array $v): bool => $v['revenue'] === null) !== [];
        $sameUnit = $currency !== null && !$withheld && ($revenueCurrency === null || $revenueCurrency === $currency);
        if ($note === null && $withheld) {
            $note = 'Profit per visitor is not known: this test\'s revenue is not in one currency that could be verified.';
        } elseif ($note === null && !$sameUnit) {
            $note = "Profit per visitor is not known: the revenue is in $revenueCurrency and the costs are in $currency.";
        }

        $rows = [];
        $known = [];
        $missing = [];
        $unvisited = [];
        foreach ($versions as $v) {
            $costed = $currency !== null && $v['cost_missing'] === 0;
            $profit = $sameUnit && $costed && $v['visitors'] > 0
                ? round(($v['revenue'] - $v['cost']) / $v['visitors'], 5)
                : null;
            $rows[] = ['cost' => $costed ? round($v['cost'], 5) : null, 'profit_per_visitor' => $profit];
            if (!$v['tested']) {
                continue;
            }
            if ($profit !== null) {
                $known[$v['name']] = $profit;
            } elseif ($v['visitors'] === 0) {
                $unvisited[] = $v['name'];
            } elseif ($v['cost_missing'] > 0) {
                $missing[] = number_format($v['cost_missing']) . ' of ' . number_format($v['visitors']) . ' visitors of ' . $v['name'];
            }
        }
        if ($note === null && $missing !== []) {
            $note = 'Profit per visitor is not known: ' . self::list($missing) . ' have no cost recorded.';
        } elseif ($note === null && $unvisited !== []) {
            $note = self::list($unvisited) . (count($unvisited) === 1 ? ' has' : ' have') . ' no visitors yet.';
        }

        [$leader, $aheadBy] = $note === null ? self::ahead($known) : [null, null];
        $summary = match (true) {
            $note !== null => $note,
            count($known) < 2 => 'Only one version gets visitors, so there is no other to compare its profit with.',
            $leader === null => 'No version is ahead by profit per visitor so far.',
            default => $leader . ($known[$leader] < 0 ? ' loses the least' : ' earns the most profit')
                . ' per visitor so far. ' . self::NOT_CERTAIN,
        };

        return ['versions' => $rows, 'profit' => [
            'currency' => $sameUnit ? $currency : null,
            'leader' => $leader,
            'ahead_by' => $aheadBy,
            'note' => $note,
            'summary' => $summary,
        ]];
    }

    /**
     * The one name whose value is above every other's, and by how much;
     * nulls when there is none.
     *
     * @param array<array-key, float> $values by name
     * @return array{0: ?string, 1: ?float}
     */
    public static function ahead(array $values): array
    {
        if (count($values) < 2) {
            return [null, null];
        }
        arsort($values);
        $names = array_keys($values);
        $by = round($values[$names[0]] - $values[$names[1]], 5);

        return $by > 0 ? [(string) $names[0], $by] : [null, null];
    }

    /** @param list<string> $names */
    private static function list(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names) . ' and ' . $last;
    }
}
