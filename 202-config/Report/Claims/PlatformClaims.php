<?php

declare(strict_types=1);

namespace Prosper202\Report\Claims;

/**
 * What each ad platform claims, beside what Prosper202 counted for that
 * traffic source over the same window: the platform over-claim check on the
 * install's own data.
 *
 * The standalone calculator could only guess each platform's share from the claims and one
 * total. Prosper202 knows each source's own conversions, each credited to
 * the one click it came from, its revenue and its cost, and how many sales
 * came from sources nobody claimed. So
 * `over_claim` is measured: counted claim / Prosper202's count. The calculator's
 * modeled share (`likely_share` and its range, ClaimsEngine) stays beside it
 * as the cross-check: a source whose own count is far below its likely
 * share is worth checking for missing conversions.
 *
 * Pure: the controller reads the rows, this does the arithmetic.
 */
final class PlatformClaims
{
    /** Claims within 3% of the sales they cover read as matching them (the calculator's band). */
    public const float BAND = 0.03;

    private function __construct()
    {
    }

    /**
     * @param list<array{id: int, conversions: float, revenue: ?float, view_through: ?float}> $claims
     * @param array<int, array{name: string, conversions: int, revenue: float, refunds?: float, cost: float, other_currency?: bool}> $tracked
     *     Prosper202's figures for each claimed source (a source with no
     *     traffic in the window is 0s, never missing): revenue after
     *     refunds, and what the refunds took back
     * @param array{conversions: int, revenue: float, refunds?: float} $total every source's, the claimed ones included
     *
     * A platform keeps a sale it was told of when it is refunded later, so a
     * claimed revenue is compared with the revenue before refunds; ROAS on
     * Prosper202's side stays after refunds, which is what the account kept.
     * @return array{data: list<array<string, mixed>>, totals: array<string, mixed>, click_only: bool}
     */
    public static function compare(array $claims, array $tracked, array $total, bool $clickOnly): array
    {
        $rows = [];
        $trackedConv = 0;
        $trackedRev = 0.0;
        $trackedGross = 0.0;
        $cost = 0.0;
        foreach ($claims as $claim) {
            if (!isset($tracked[$claim['id']])) {
                throw new \InvalidArgumentException('No tracked figures for traffic source ' . $claim['id']);
            }
            $source = $tracked[$claim['id']];
            $trackedConv += $source['conversions'];
            $trackedRev += $source['revenue'];
            $trackedGross += $source['revenue'] + ($source['refunds'] ?? 0.0);
            $cost += $source['cost'];
            $rows[] = [
                'conv' => $claim['conversions'],
                'rev' => $claim['revenue'],
                'spend' => $source['cost'],
                'view' => $claim['view_through'],
            ];
        }

        $totalGross = $total['revenue'] + ($total['refunds'] ?? 0.0);
        $checked = ClaimsEngine::check($rows, [
            'orders' => (float) $total['conversions'],
            'revenue' => $totalGross,
            'other' => (float) max(0, $total['conversions'] - $trackedConv),
            'otherRev' => max(0.0, $totalGross - $trackedGross),
            'clickOnly' => $clickOnly,
        ]);

        $data = [];
        $claimed = 0.0;
        $claimedRev = 0.0;
        $anyRevenue = false;
        foreach ($claims as $n => $claim) {
            $source = $tracked[$claim['id']];
            $r = $checked['rows'][$n];
            $platform = ClaimsEngine::platformOf($source['name']);
            $counted = (float) $r['c'];
            $claimed += $counted;
            if ($r['revC'] !== null) {
                $anyRevenue = true;
                $claimedRev += $r['revC'];
            }
            $sc = $r['sc'];
            $gross = $source['revenue'] + ($source['refunds'] ?? 0.0);
            // Part of what the source earned is in another currency, which
            // nothing converts: the tracked revenue is not all of it.
            $oneCurrency = ($source['other_currency'] ?? false) === false;
            $data[] = [
                'ppc_network_id' => $claim['id'],
                'name' => $source['name'],
                'platform' => $platform['name'] ?? null,
                'platform_window' => $platform['window'] ?? null,
                'claimed_conversions' => self::count($claim['conversions']),
                'view_through' => $claim['view_through'] === null ? null : self::count($claim['view_through']),
                'counted_conversions' => self::count($counted),
                'tracked_conversions' => $source['conversions'],
                'extra_conversions' => self::count($counted - $source['conversions']),
                'over_claim' => $source['conversions'] > 0 ? self::ratio($counted / $source['conversions']) : null,
                'likely_share' => $sc === null ? null : self::count($sc['est']),
                'likely_share_low' => $sc === null ? null : self::count($sc['lo']),
                'likely_share_high' => $sc === null ? null : self::count($sc['hi']),
                'claim_above_sales' => $counted > $trackedConv,
                'claimed_revenue' => $claim['revenue'] === null ? null : self::money($claim['revenue']),
                'counted_revenue' => $r['revC'] === null ? null : self::money($r['revC']),
                'tracked_revenue' => self::money($source['revenue']),
                'tracked_revenue_before_refunds' => self::money($gross),
                'refunded' => self::money($source['refunds'] ?? 0.0),
                'revenue_over_claim' => $oneCurrency && $r['revC'] !== null && $gross > 0 ? self::ratio($r['revC'] / $gross) : null,
                'cost' => self::money($source['cost']),
                'cpa_claimed' => $source['cost'] > 0 && $counted > 0 ? self::money($source['cost'] / $counted) : null,
                'cpa_tracked' => $source['cost'] > 0 && $source['conversions'] > 0 ? self::money($source['cost'] / $source['conversions']) : null,
                'roas_claimed' => $source['cost'] > 0 && $r['revC'] !== null ? self::ratio($r['revC'] / $source['cost']) : null,
                'roas_tracked' => $oneCurrency && $source['cost'] > 0 ? self::ratio($source['revenue'] / $source['cost']) : null,
                'view_share' => $r['viewShare'] === null ? null : self::ratio($r['viewShare']),
            ];
        }

        $conv = $checked['conv'];
        $overClaim = $trackedConv > 0 ? $claimed / $trackedConv : null;

        return [
            'data' => $data,
            'totals' => [
                'conversions' => $total['conversions'],
                'claimed_sources_conversions' => $trackedConv,
                'other_conversions' => max(0, $total['conversions'] - $trackedConv),
                'claimed' => self::count($claimed),
                'extra_conversions' => self::count($claimed - $trackedConv),
                'over_claim' => $overClaim === null ? null : self::ratio($overClaim),
                'verdict' => self::verdict($claimed, $trackedConv, $total['conversions']),
                'likely_unclaimed' => $conv === null ? null : self::count($conv['unclaimed']),
                'revenue' => self::money($total['revenue']),
                'claimed_sources_revenue' => self::money($trackedRev),
                'claimed_sources_revenue_before_refunds' => self::money($trackedGross),
                'revenue_before_refunds' => self::money($totalGross),
                'claimed_revenue' => $anyRevenue ? self::money($claimedRev) : null,
                'cost' => self::money($cost),
            ],
            'click_only' => $checked['clickOnly'],
        ];
    }

    /**
     * `over` when the claims add up to more than the sales of the sources
     * that claim them (a claim against none of their sales included), `under`
     * when to fewer, `matches` within BAND; null only when Prosper202 counted
     * no sales at all, from any source.
     */
    public static function verdict(float $claimed, int $sales, int $allSales): ?string
    {
        if ($allSales <= 0) {
            return null;
        }
        if ($sales <= 0) {
            return $claimed > 0 ? 'over' : 'matches';
        }
        if ($claimed > $sales * (1 + self::BAND)) {
            return 'over';
        }
        if ($claimed < $sales * (1 - self::BAND)) {
            return 'under';
        }

        return 'matches';
    }

    private static function count(float $v): float
    {
        return round($v, 2);
    }

    private static function money(float $v): float
    {
        return round($v, 2);
    }

    private static function ratio(float $v): float
    {
        return round($v, 4);
    }
}
