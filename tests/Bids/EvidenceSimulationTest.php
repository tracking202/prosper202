<?php

declare(strict_types=1);

namespace Tests\Bids;

use PHPUnit\Framework\TestCase;
use Prosper202\Bids\BidEngine;
use Prosper202\Bids\Evidence;

/**
 * Seeded simulations of the bids' two measured rates, against the ratios
 * the first version of the report used:
 *
 *  - a campaign's conversion rate, with the account's other campaigns
 *    beside it, drawn from one Beta and sampled at 10 to 1,000 clicks: the
 *    raw leads/clicks bid against the shrunk 20th percentile;
 *  - a campaign's monthly churn, half its subscribers there before the 90
 *    days and half joining during them: (cancellations / 3) / (active +
 *    cancelled) against the exposure hazard's 80th percentile.
 *
 * Each asserts the error before and after, and that the interval the bid
 * takes covers the true rate about as often as it says.
 */
final class EvidenceSimulationTest extends TestCase
{
    /** A seeded uniform on (0, 1). */
    private static function u(): float
    {
        return (mt_rand(1, mt_getrandmax() - 1)) / mt_getrandmax();
    }

    /** Gamma(shape, 1) by Marsaglia and Tsang. */
    private static function gamma(float $shape): float
    {
        if ($shape < 1) {
            return self::gamma($shape + 1) * self::u() ** (1 / $shape);
        }
        $d = $shape - 1 / 3;
        $c = 1 / sqrt(9 * $d);
        while (true) {
            do {
                $z = sqrt(-2 * log(self::u())) * cos(2 * M_PI * self::u());
                $v = (1 + $c * $z) ** 3;
            } while ($v <= 0);
            if (log(self::u()) < 0.5 * $z * $z + $d - $d * $v + $d * log($v)) {
                return $d * $v;
            }
        }
    }

    private static function beta(float $a, float $b): float
    {
        $x = self::gamma($a);

        return $x / ($x + self::gamma($b));
    }

    private static function binomial(int $n, float $p): int
    {
        $x = 0;
        for ($i = 0; $i < $n; $i++) {
            $x += self::u() < $p ? 1 : 0;
        }

        return $x;
    }

    public function testTheBidsConversionRateNoLongerOverbidsOnAFewLuckySales(): void
    {
        mt_srand(596);
        // Campaigns' true rates: mean 2%, as spread as Beta(8, 392).
        [$a, $b] = [8.0, 392.0];
        $sizes = [10, 30, 100, 300, 1000];
        $old = ['over' => 0, 'logErr' => 0.0, 'n' => 0];
        $new = ['over' => 0, 'logErr' => 0.0, 'n' => 0, 'covered' => 0, 'under' => 0, 'meanErr' => 0.0];
        for ($account = 0; $account < 60; $account++) {
            $units = [];
            $sales = 0;
            $clicks = 0;
            for ($k = 0; $k < 12; $k++) {
                $x = self::binomial(500, self::beta($a, $b));
                $units[] = [$x, 500];
                $sales += $x;
                $clicks += 500;
            }
            for ($t = 0; $t < 25; $t++) {
                $true = self::beta($a, $b);
                $n = $sizes[$t % count($sizes)];
                $x = self::binomial($n, $true);
                $est = Evidence::conversionRate(
                    $x,
                    $n,
                    $sales / $clicks,
                    Evidence::priorClicks([...$units, [$x, $n]])
                );
                $new['covered'] += $true >= $est['lower'] ? 1 : 0;
                if ($x === 0) {
                    // The old report gave no bid without a sale.
                    continue;
                }
                $raw = $x / $n;
                $old['n']++;
                $new['n']++;
                $old['over'] += $raw > 1.5 * $true ? 1 : 0;
                $new['over'] += $est['lower'] > 1.5 * $true ? 1 : 0;
                $old['logErr'] += abs(log($raw / $true));
                $new['logErr'] += abs(log($est['lower'] / $true));
                $new['meanErr'] += abs(log($est['mean'] / $true));
                $new['under'] += $est['lower'] < $true / 2 ? 1 : 0;
            }
        }
        $runs = 60 * 25;
        $oldOver = $old['over'] / $old['n'];
        $newOver = $new['over'] / $new['n'];
        $oldErr = $old['logErr'] / $old['n'];
        $newErr = $new['logErr'] / $new['n'];
        $meanErr = $new['meanErr'] / $new['n'];
        $summary = sprintf(
            'bids over 1.5x the true rate: before %.1f%%, after %.1f%% (under half: %.1f%%);'
                . ' mean |log error|: before %.3f, after %.3f (posterior mean %.3f)',
            $oldOver * 100,
            $newOver * 100,
            $new['under'] / $new['n'] * 100,
            $oldErr,
            $newErr,
            $meanErr
        );
        self::assertGreaterThan(0.25, $oldOver, $summary);
        self::assertLessThan(0.05, $newOver, $summary);
        self::assertLessThan($oldErr * 0.75, $newErr, $summary);
        self::assertLessThan($oldErr * 0.6, $meanErr, 'the shrunk estimate itself: ' . $summary);
        self::assertLessThan(0.1, $new['under'] / $new['n'], 'conservative, not starved: ' . $summary);
        // The 20th percentile: the true rate at or above it about 80% of the time.
        self::assertEqualsWithDelta(0.8, $new['covered'] / $runs, 0.06, 'coverage of the 20th percentile');

        // The reviewer's case: 1 sale in 10 clicks in an account converting at 2%.
        $one = Evidence::conversionRate(1, 10, 0.02, null);
        self::assertSame(0.1, $one['observed'], '5x the account\'s rate, as the bid used to take it');
        self::assertLessThan(0.03, $one['lower']);
        self::assertGreaterThan(0.01, $one['lower']);
    }

    public function testChurnIsNoLongerReadLowFromAFewSubscribers(): void
    {
        mt_srand(5960);
        $window = 3.0;
        $sizes = [10, 20, 40, 80];
        $runs = 1600;
        $oldSevere = 0;
        $newSevere = 0;
        $oldZero = 0;
        $covered = 0;
        $oldRatio = 0.0;
        $oldLtvHigh = 0;
        $newLtvHigh = 0;
        $ltv = static fn (float $churn): float => BidEngine::revenue([
            'model' => 'subscription', 'price' => 1.0, 'churn' => $churn, 'repeat' => 0.0, 'horizon' => 24,
            'margin' => 1.0, 'fees' => 0.0, 'refunds' => 0.0, 'fixed' => 0.0, 'cr' => 0.01, 'close' => 1.0,
            'keep' => 0.0, 'current' => 0.0, 'platforms' => [],
        ], 24);
        for ($r = 0; $r < $runs; $r++) {
            // True monthly hazards around 5% (Gamma, shape 3).
            $hazard = self::gamma(3.0) * 0.0513 / 3;
            $true = 1 - exp(-$hazard);
            $n = $sizes[$r % count($sizes)];
            $cancels = 0;
            $months = 0.0;
            for ($i = 0; $i < $n; $i++) {
                // Half there all 90 days, half joining during them.
                $from = $i % 2 === 0 ? 0.0 : self::u() * $window;
                $life = -log(self::u()) / $hazard;
                if ($from + $life < $window) {
                    $cancels++;
                    $months += $life;
                } else {
                    $months += $window - $from;
                }
            }
            $before = ($cancels / 3) / $n;
            $after = Evidence::churn($cancels, $months, 0.05)['upper'];
            $oldRatio += $before / $true;
            $oldZero += $cancels === 0 ? 1 : 0;
            $oldSevere += $before < $true / 2 ? 1 : 0;
            $newSevere += $after < $true / 2 ? 1 : 0;
            $covered += $true <= $after ? 1 : 0;
            $oldLtvHigh += $ltv($before) > 1.2 * $ltv($true) ? 1 : 0;
            $newLtvHigh += $ltv($after) > 1.2 * $ltv($true) ? 1 : 0;
        }
        $summary = sprintf(
            'churn read under half the true rate: before %.1f%% (0%% in %.1f%%), after %.1f%%;'
                . ' 24-month value overstated by 20%%+: before %.1f%%, after %.1f%%; before averaged %.2f of the true',
            $oldSevere / $runs * 100,
            $oldZero / $runs * 100,
            $newSevere / $runs * 100,
            $oldLtvHigh / $runs * 100,
            $newLtvHigh / $runs * 100,
            $oldRatio / $runs
        );
        self::assertLessThan(0.85, $oldRatio / $runs, 'the old estimator is biased low: ' . $summary);
        self::assertGreaterThan(0.2, $oldSevere / $runs, $summary);
        self::assertLessThan(0.03, $newSevere / $runs, $summary);
        self::assertLessThan($oldLtvHigh / 4, $newLtvHigh, $summary);
        // The 80th percentile, under a prior fixed at 5% while the true
        // hazards spread around it: measured at 77% coverage, not 80%.
        self::assertGreaterThanOrEqual(0.75, $covered / $runs, 'coverage of the 80th percentile: ' . $summary);
        self::assertLessThan(0.97, $covered / $runs, 'not so wide it says nothing: ' . $summary);

        // 0 cancellations in 20 subscriptions over the 90 days is not 0%.
        $none = Evidence::churn(0, 60.0, 0.05);
        self::assertSame(0.0, $none['observed']);
        self::assertGreaterThan(0.01, $none['upper']);
    }
}
