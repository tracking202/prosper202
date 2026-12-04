<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Simulation;

use Prosper202\Ltv\Payback\Learning\Rng;

/**
 * Simulated books whose truth is known: each kind of account the payback
 * model has to judge, with its parameters jittered by a seed so a set of
 * seeds is a set of different accounts of that kind.
 *
 * Kinds: steady (one constant churn, the report's own assumption),
 * falling (churn that falls with tenure: customers differ, sBG), seasonal
 * (cohorts of two months churn faster, and the window holds them),
 * worse_source (one source churns faster and pays less, partly visible in
 * its customers' first week), annual (a large share on yearly plans),
 * repeat_buyers (no subscriptions: customers who buy again and again),
 * mixed (subscriptions and repeat buyers), small (a book of a couple of
 * hundred customers) and new_source (a source that began N days ago, its
 * customers' first week showing more refunds).
 */
final class Scenarios
{
    public const array KINDS = ['steady', 'falling', 'seasonal', 'worse_source', 'annual', 'repeat_buyers', 'mixed',
        'small'];

    public const int NOW = 1795132800; // 2026-11-20 00:00 UTC

    /** @return array<string, mixed> */
    public static function make(string $kind, int $seed, array $override = []): array
    {
        $rng = new Rng(crc32($kind) ^ ($seed * 2654435761));
        $j = static fn (float $x, float $spread): float => $x * exp($spread * $rng->normal());
        $base = [
            'kind' => $kind,
            'seed' => $seed,
            'now' => self::NOW,
            'months' => 30,
            'margin' => 0.8,
            'currency' => 'USD',
            'kinds' => ['monthly' => 1.0, 'annual' => 0.0, 'buyer' => 0.0],
            'churn' => ['type' => 'constant', 'p' => $j(0.05, 0.3)],
            'season' => [],
            'price' => ['median' => $j(49.0, 0.3), 'sigma' => 0.35, 'intro_p' => 0.25, 'intro_factor' => 0.5,
                'growth' => $j(0.006, 0.5)],
            'annual' => ['price_factor' => 10.0, 'loyalty' => 0.5],
            'signals' => ['trial_p' => 0.3, 'trial_mult' => 1.3, 'refund7_p' => 0.06, 'refund7_mult' => 2.5,
                'orders7_p' => 0.15, 'orders7_mult' => 0.7],
            'refund_payment_p' => 0.02,
            'buyers' => ['r' => $j(0.6, 0.2), 'alpha' => $j(3.0, 0.2), 'a' => $j(1.2, 0.2), 'b' => $j(4.0, 0.2),
                'p' => 4.0, 'q' => 4.0, 'gamma' => $j(60.0, 0.2), 'first_mult' => 1.4],
            'sources' => [],
        ];
        $scale = 1.0;
        switch ($kind) {
            case 'steady':
                break;
            case 'falling':
                $base['churn'] = ['type' => 'sbg', 'a' => $j(0.7, 0.25), 'b' => $j(5.0, 0.25)];
                break;
            case 'seasonal':
                $base['churn'] = ['type' => 'sbg', 'a' => $j(1.0, 0.2), 'b' => $j(12.0, 0.2)];
                // Cohorts begun in September to November churn faster; the
                // window (the last 90 days before 20 November) is mostly them.
                $m = $j(1.8, 0.15);
                $base['season'] = [9 => $m, 10 => $m, 11 => $m];
                break;
            case 'worse_source':
                $base['churn'] = ['type' => 'sbg', 'a' => $j(1.0, 0.2), 'b' => $j(10.0, 0.2)];
                break;
            case 'annual':
                $base['churn'] = ['type' => 'sbg', 'a' => $j(0.9, 0.2), 'b' => $j(8.0, 0.2)];
                $base['kinds'] = ['monthly' => 0.55, 'annual' => 0.45, 'buyer' => 0.0];
                break;
            case 'repeat_buyers':
                $base['kinds'] = ['monthly' => 0.0, 'annual' => 0.0, 'buyer' => 1.0];
                break;
            case 'mixed':
                $base['churn'] = ['type' => 'sbg', 'a' => $j(0.9, 0.2), 'b' => $j(8.0, 0.2)];
                $base['kinds'] = ['monthly' => 0.5, 'annual' => 0.1, 'buyer' => 0.4];
                break;
            case 'small':
                $base['churn'] = ['type' => 'sbg', 'a' => $j(0.8, 0.25), 'b' => $j(6.0, 0.25)];
                $scale = 0.12;
                break;
            case 'new_source':
                $base['churn'] = ['type' => 'sbg', 'a' => $j(1.0, 0.2), 'b' => $j(10.0, 0.2)];
                break;
            default:
                throw new \InvalidArgumentException("No scenario kind $kind");
        }
        // Four sources: CAC set so their true LTV:CAC spreads around break-even and above.
        $sources = [
            ['id' => 1, 'name' => 'Search', 'network' => 1, 'rate' => 60.0, 'cac_x' => 0.25],
            ['id' => 2, 'name' => 'Social', 'network' => 2, 'rate' => 35.0, 'cac_x' => 0.6],
            ['id' => 3, 'name' => 'Video', 'network' => 2, 'rate' => 18.0, 'cac_x' => 1.1],
            ['id' => 4, 'name' => 'Native', 'network' => 1, 'rate' => 10.0, 'cac_x' => 0.4],
        ];
        foreach ($sources as $k => $s) {
            $sources[$k] += ['churn_mult' => $j(1.0, 0.08), 'rev_mult' => $j(1.0, 0.08), 'refund7_p' => null,
                'since_days' => null, 'buyer_mult' => 1.0];
            $sources[$k]['rate'] = max(1.0, $s['rate'] * $scale);
        }
        if ($kind === 'worse_source') {
            $sources[2]['churn_mult'] = $j(1.9, 0.1);
            $sources[2]['rev_mult'] = $j(0.8, 0.05);
            $sources[2]['refund7_p'] = 0.2;
        }
        if ($kind === 'new_source') {
            $sources[] = ['id' => 5, 'name' => 'Newcomer', 'network' => 2, 'rate' => 45.0, 'cac_x' => 0.5,
                'churn_mult' => 1.0, 'rev_mult' => 1.0, 'refund7_p' => 0.35, 'since_days' => 30, 'buyer_mult' => 1.0];
        }
        $base['sources'] = $sources;

        return array_replace_recursive($base, $override);
    }
}
