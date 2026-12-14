<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue;

use Prosper202\Conversion\Ledger\Amount;

/**
 * The fatigue model's input, read one ad at a time, keeping of each ad only
 * the days the model reads: its first three days with exposures (the launch
 * rate), and its days with exposures after the earliest day any of its
 * trends can start (the last WINDOW days before the earliest last day a read
 * takes, which is three days before the newest one, the settled one, or the
 * settled sales one). Every other day is folded into running sums as it is
 * read, in the order the model would have added it, so every total is the
 * same number to the last bit and the answer the same as with every day kept
 * (FatigueInputTest). A year of 500 ads is 180,000 days; kept, it is about 45
 * an ad.
 *
 * The days without exposures are folded and never kept: the model reads them
 * only in the account's sums, the first and last day and whether anything
 * cost, which are all folded here.
 */
final class FatigueInput
{
    /** @var list<array<string, mixed>> */
    private array $ads = [];

    /** @var array{impr: float, clicks: float, spend: float, conv: float} */
    private array $tot = ['impr' => 0.0, 'clicks' => 0.0, 'spend' => 0.0, 'conv' => 0.0];

    /** @var array{impr: float, clicks: float, spend: float, conv: float, revenueUnits: int, hasRevenue: bool, unverifiedRevenue: bool} */
    private array $sold = ['impr' => 0.0, 'clicks' => 0.0, 'spend' => 0.0, 'conv' => 0.0, 'revenueUnits' => 0,
        'hasRevenue' => false, 'unverifiedRevenue' => false];

    private ?int $first = null;
    private ?int $last = null;
    private bool $anySpend = false;
    private int $daysRead = 0;
    private int $daysKept = 0;

    /**
     * @param ?int $settled the last day whose events are all in, as analyze() is handed it
     * @param ?int $salesSettled the last day whose sales are all in, as analyze() is handed it (null: $settled)
     * @param bool $keepEveryDay keep every day as read (the answer compared against in tests)
     */
    public function __construct(
        private readonly ?int $settled,
        private readonly ?int $salesSettled,
        private readonly bool $keepEveryDay = false
    ) {
    }

    /**
     * One ad, with every day it has in the window, in order.
     *
     * @param array{name: string, has_conv?: bool, days: list<array<string, mixed>>} $ad
     */
    public function add(array $ad): void
    {
        $salesSettled = $this->salesSettled ?? $this->settled;
        $counted = $ad['has_conv'] ?? true;
        $days = $ad['days'];
        $prev = null;
        foreach ($days as $r) {
            if ($prev !== null && $r['d'] <= $prev) {
                throw new \LogicException("Ad {$ad['name']}'s days are not in order: day {$r['d']} after day $prev");
            }
            $prev = $r['d'];
            // The account's sums, every row in the order analyze() adds them.
            $this->tot['impr'] += $r['impr'];
            $this->tot['clicks'] += $r['clicks'];
            $this->tot['spend'] += $r['spend'] ?? 0;
            $this->tot['conv'] += $r['conv'] ?? 0;
            if ($counted && ($salesSettled === null || $r['d'] <= $salesSettled)) {
                $this->sold['impr'] += $r['impr'];
                $this->sold['clicks'] += $r['clicks'];
                $this->sold['spend'] += $r['spend'] ?? 0;
                $this->sold['conv'] += $r['conv'] ?? 0;
                $units = $r['revenue_units'] ?? Amount::toUnits($r['revenue'] ?? 0);
                $this->sold['revenueUnits'] += $units;
                $this->sold['hasRevenue'] = $this->sold['hasRevenue'] || ($r['has_revenue'] ?? $units !== 0);
                $this->sold['unverifiedRevenue'] = $this->sold['unverifiedRevenue'] || ($r['unverified_revenue'] ?? false);
            }
            $this->first = $this->first === null ? $r['d'] : min($this->first, $r['d']);
            $this->last = $this->last === null ? $r['d'] : max($this->last, $r['d']);
            $this->anySpend = $this->anySpend || ($r['spend'] ?? 0) > 0;
        }
        $this->daysRead += count($days);
        $kept = $this->keepEveryDay ? $days : $this->keep($ad, $days);
        $this->daysKept += count($kept['days'] ?? $kept);
        $this->ads[] = $this->keepEveryDay ? $ad : $kept;
    }

    /**
     * @param list<array<string, mixed>> $days
     * @return array<string, mixed>
     */
    private function keep(array $ad, array $days): array
    {
        unset($ad['days']);
        if ($days === []) {
            return $ad + ['days' => []];
        }
        // The earliest last day any read takes: yesterday's read is up to
        // three days back of the newest day (a mature ad ran in the last
        // three), each read up to the settled days as well.
        $cap = $days[count($days) - 1]['d'];
        foreach ([$this->settled, $this->salesSettled] as $s) {
            if ($s !== null) {
                $cap = min($cap, $s);
            }
        }
        $cap -= 3;
        $lastActive = null;
        foreach ($days as $r) {
            if ($r['impr'] > 0 && $r['d'] <= $cap) {
                $lastActive = $r['d'];
            }
        }
        // No trend window, 7-day figure or sale rate's newest day starts at or before this.
        $through = ($lastActive ?? $cap) - FatigueModel::WINDOW;
        $kept = [];
        $head = 0;
        $before = ['through' => $through, 'n' => 0, 'impr' => 0.0, 'clicks' => 0.0, 'spend' => 0.0, 'conv' => 0.0];
        foreach ($days as $r) {
            if (!($r['impr'] > 0)) {
                continue;
            }
            if ($r['d'] > $through) {
                $kept[] = $r;
                continue;
            }
            // Folded as readAd() sums its days, from its first on.
            $before['n']++;
            $before['impr'] += $r['impr'];
            $before['clicks'] += $r['clicks'];
            $before['spend'] += $r['spend'] ?? 0;
            $before['conv'] += $r['conv'] ?? 0;
            if ($head < 3) {
                // The launch rate's days, read again; their sums are in before's.
                $kept[] = $r;
                $head++;
            }
        }

        return $ad + ['days' => $kept, 'before' => $before];
    }

    /** Whether any day read cost anything. */
    public function anySpend(): bool
    {
        return $this->anySpend;
    }

    /** Days read, and days kept for the model. */
    public function daysRead(): int
    {
        return $this->daysRead;
    }

    public function daysKept(): int
    {
        return $this->daysKept;
    }

    /**
     * analyze()'s input: the ads as kept, the first and last day any of
     * them has, and the account's sums with the settled days they were
     * folded under (analyze() refuses other ones).
     *
     * @return array<string, mixed>
     */
    public function data(bool $hasSpend, bool $hasConv, ?int $first = null, ?int $last = null): array
    {
        return [
            'ads' => $this->ads, 'has_spend' => $hasSpend, 'has_conv' => $hasConv,
            'first' => $first ?? $this->first ?? 0, 'last' => $last ?? $this->last ?? 0,
            'folded' => [
                'tot' => $this->tot, 'sold' => $this->sold,
                'settled' => $this->settled, 'salesSettled' => $this->salesSettled ?? $this->settled,
            ],
        ];
    }
}
