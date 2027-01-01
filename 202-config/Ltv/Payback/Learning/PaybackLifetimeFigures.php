<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Prosper202\Benchmarks\SourceKinds;

/**
 * The exact figures the payback.lifetime benchmark summarises
 * (Benchmarks\Definitions\PaybackLifetime), worked out from the History the
 * payback model fits, with its own counting, over the 12 months up to the
 * history's now. Monthly plans only: churn by month of tenure is a monthly
 * plan's, and the model's churn curve is fitted on them.
 *
 *   churn            each band of renewals (1, 2-3, 4-12): the subscriptions
 *                    that left at a renewal of the band over those that came
 *                    due for it, counted as Subscriptions::observe() counts
 *                    them (a renewal in the window, left truncation kept),
 *                    null with fewer than MIN_DUES due
 *   revenue_kept_12  revenue at month 12 (tenure 11) over revenue at month
 *                    1 of the same subscriptions' start months (so per
 *                    starting subscription), for the start months whose
 *                    month 12 ended in the window and whose every
 *                    subscription is seen from its start; null with fewer
 *                    than MIN_STARTS of them
 *   monthly_revenue_per_customer  revenue over the months billed, in the
 *                    window, by start month and tenure as the model keeps it
 *   source_type      the kind (SourceKinds) most new paying subscribers of
 *                    the window came from, null when the picks do not tell
 *   paying_customers customers whose monthly plan began to bill in the window
 *   days_of_data     days of the window since the account's first activity
 *
 * The prior (PaybackBenchmarkPrior) reads the benchmark's figures back into
 * the model with the same counting, so what is shared is what the model uses.
 */
final class PaybackLifetimeFigures
{
    /** Renewals due a churn band needs to be measured. */
    public const int MIN_DUES = 20;

    /** Starting subscriptions revenue_kept_12 needs. */
    public const int MIN_STARTS = 20;

    /** The renewals each churn band holds, by its key. */
    public const array BANDS = ['1' => [1, 1], '2-3' => [2, 3], '4-12' => [4, 12]];

    private function __construct()
    {
    }

    /** The band key of renewal $k (1 .. 12), null past 12. */
    public static function band(int $k): ?string
    {
        foreach (self::BANDS as $key => [$from, $to]) {
            if ($k >= $from && $k <= $to) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * @param array<int, array{name: string, removed: bool, kind: ?string}> $sources SourceKinds::of()
     * @return array{figures: ?array<string, mixed>, source_type_why: ?string} null figures when the history holds nothing
     */
    public static function of(History $h, array $sources): array
    {
        $asOf = $h->now;
        $from = $asOf - (int) round(12 * History::MONTH_SECONDS);
        $earliest = null;
        $first = static function (int $t) use (&$earliest): void {
            $earliest = $earliest === null ? $t : min($earliest, $t);
        };
        foreach ($h->subSigned as $t) {
            $first($t);
        }
        foreach ($h->buyerFirst as $t) {
            $first($t);
        }
        foreach ($h->pendingTrials as $p) {
            $first($p['start']);
        }
        foreach ($h->unpaidTrials as $p) {
            $first($p['start']);
        }
        if ($earliest === null) {
            return ['figures' => null, 'source_type_why' => null];
        }
        $days = intdiv(max(0, $asOf - max($earliest, $from)), 86400);

        $dues = array_fill_keys(array_keys(self::BANDS), 0);
        $left = array_fill_keys(array_keys(self::BANDS), 0);
        $customers = [];
        $byNetwork = [];
        // Billing subscriptions by start block and tenure, and the blocks with one seen only from later.
        $alive = [];
        $truncated = [];
        $starts = [];
        foreach ($h->subStart as $i => $start) {
            if ($h->subAnnual[$i]) {
                continue;
            }
            $o = Subscriptions::observe($h, $i);
            $last = $o['churned'] ? $o['payments'] : $o['payments'] - 1;
            for ($k = max(1, $o['entered'] + 1); $k <= min($last, 12); $k++) {
                $at = $start + $k * History::MONTH_SECONDS;
                if ($at >= $from && $at <= $asOf) {
                    $band = (string) self::band($k);
                    $dues[$band]++;
                    $left[$band] += $o['churned'] && $k === $last ? 1 : 0;
                }
            }
            $c = History::block($start);
            for ($t = 0; $t < $o['payments']; $t++) {
                $alive[$c][$t] = ($alive[$c][$t] ?? 0) + 1;
            }
            $starts[$c] = ($starts[$c] ?? 0) + 1;
            if ($h->subFrom[$i] !== $start) {
                $truncated[$c] = true;
            }
            if ($start >= $from && $start <= $asOf) {
                $customers[$h->subCustomer[$i]] = true;
                $network = $h->subSource['ppc_network'][$i];
                $byNetwork[$network][$h->subCustomer[$i]] = true;
            }
        }
        $churn = [];
        foreach (array_keys(self::BANDS) as $band) {
            $churn[(string) $band] = $dues[$band] >= self::MIN_DUES ? $left[$band] / $dues[$band] : null;
        }

        // Revenue and months billed whose month (start block plus tenure, at its middle) lies in the window.
        $revenue = $h->revenue[0];
        $nowBlock = History::block($asOf);
        $inWindow = static fn (int $c, int $t): bool => ($mid = History::blockStart($c) + ($t + 0.5) * History::MONTH_SECONDS) >= $from
            && $mid <= $asOf;
        $billed = 0;
        $earned = 0.0;
        foreach ($alive as $c => $byT) {
            foreach ($byT as $t => $n) {
                if ($inWindow($c, $t)) {
                    $billed += $n;
                    $earned += $revenue[$c][$t] ?? 0.0;
                }
            }
        }
        $perCustomer = $billed > 0 ? $earned / $billed : null;

        $kept = null;
        $month1 = 0.0;
        $month12 = 0.0;
        $started = 0;
        foreach ($starts as $c => $n) {
            // Month 12 is tenure 11; it has ended by the start of block c + 13 and its middle lies in the window.
            if (isset($truncated[$c]) || $c + 13 > $nowBlock || !$inWindow($c, 11)) {
                continue;
            }
            $started += $n;
            $month1 += $revenue[$c][0] ?? 0.0;
            $month12 += $revenue[$c][11] ?? 0.0;
        }
        if ($started >= self::MIN_STARTS && $month1 > 0) {
            $kept = $month12 / $month1;
        }

        $counts = [];
        foreach ($byNetwork as $network => $who) {
            $counts[$network] = count($who);
        }
        $largest = SourceKinds::largest($counts, $sources, 'new paying customers');

        return [
            'figures' => [
                'source_type' => $largest['kind'],
                'monthly_revenue_per_customer' => $perCustomer,
                'churn' => $churn,
                'revenue_kept_12' => $kept,
                'paying_customers' => count($customers),
                'days_of_data' => $days,
            ],
            'source_type_why' => $largest['why'],
        ];
    }
}
