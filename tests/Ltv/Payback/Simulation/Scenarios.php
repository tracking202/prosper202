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
 * hundred customers), new_source (a source that began N days ago, its
 * customers' first week showing more refunds, in an account that never
 * launched a source before) and launches (an account that launched five
 * sources over the last two years and launches one more N days ago, each
 * launch drawn from the account's own launch distribution: how much worse
 * or better than its established sources a new one turns out).
 *
 * The young source of new_source and launches is the one with 'young' set;
 * its since_days is what a young-source run varies.
 *
 * A share of trials ends unpaid (signals.trial_conv, times each source's
 * trial_conv_mult): the newcomer of new_source converts fewer, and each
 * launch's conversion is drawn from the account's launch distribution too.
 * These are drawn after everything else, so the other parameters a seed
 * gives are the ones it gave before trials could end unpaid.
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
            case 'launches':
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
                'since_days' => null, 'buyer_mult' => 1.0, 'young' => false];
            $sources[$k]['rate'] = max(1.0, $s['rate'] * $scale);
        }
        if ($kind === 'worse_source') {
            $sources[2]['churn_mult'] = $j(1.9, 0.1);
            $sources[2]['rev_mult'] = $j(0.8, 0.05);
            $sources[2]['refund7_p'] = 0.2;
        }
        if ($kind === 'new_source') {
            $sources[] = ['id' => 5, 'name' => 'Newcomer', 'network' => 2, 'rate' => 45.0, 'cac_x' => 0.5,
                'churn_mult' => 1.0, 'rev_mult' => 1.0, 'refund7_p' => 0.35, 'since_days' => 30, 'buyer_mult' => 1.0,
                'young' => true];
        }
        if ($kind === 'launches') {
            // The account's launch distribution: a launch's churn and revenue
            // against the established sources', and its first-week refunds.
            // Its centre differs by account (some launch worse sources than
            // they keep, some about as good); each launch is a draw from it.
            $churnCentre = $j(1.25, 0.15);
            $revCentre = $j(0.93, 0.06);
            $launch = static fn (int $id, string $name, int $network, float $rate, ?int $since, bool $young): array => [
                'id' => $id, 'name' => $name, 'network' => $network, 'rate' => $rate, 'cac_x' => 0.5,
                'churn_mult' => $j($churnCentre, 0.2), 'rev_mult' => $j($revCentre, 0.08),
                'refund7_p' => min(0.5, 0.06 * $j(1.6, 0.4)), 'since_days' => $since, 'buyer_mult' => 1.0,
                'young' => $young,
            ];
            foreach ([690, 560, 430, 300, 190] as $k => $since) {
                $sources[] = $launch(5 + $k, 'Launch ' . ($k + 1), 1 + $k % 2, 25.0,
                    (int) round($since * $j(1.0, 0.08)), false);
            }
            $sources[] = $launch(10, 'Newcomer', 2, 45.0, 30, true);
        }
        $base['signals']['trial_conv'] = min(0.95, $j(0.6, 0.15));
        $convCentre = $j(0.85, 0.1);
        foreach ($sources as $k => $s) {
            $sources[$k]['trial_conv_mult'] = $kind === 'new_source' && $s['young'] ? 0.75
                : ($kind === 'launches' && $s['id'] >= 5 ? $j($convCentre, 0.15) : $j(1.0, 0.08));
        }
        $base['sources'] = $sources;

        return array_replace_recursive($base, $override);
    }
}
