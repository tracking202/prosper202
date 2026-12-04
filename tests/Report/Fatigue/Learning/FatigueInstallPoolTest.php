<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\FatigueModel;
use Prosper202\Report\Fatigue\Learning\FatigueInstallPool;

final class FatigueInstallPoolTest extends TestCase
{
    public function testAccountsThatDifferByNoMoreThanTheirErrorsAreAllGivenTheInstallsMean(): void
    {
        // Spread less than the errors: no spread between accounts is left, so no account keeps any of its own.
        $each = [[1.0, 1.0], [1.2, 1.0], [0.9, 1.0], [1.1, 1.0]];
        [$value, $z] = FatigueInstallPool::credible($each, [1.2, 1.0]);
        self::assertSame(0.0, $z);
        self::assertEqualsWithDelta(1.05, $value, 1e-12);
    }

    public function testAnAccountKeepsItsOwnAsMuchAsItsErrorIsSmallBesideTheSpreadBetweenAccounts(): void
    {
        $each = [[0.0, 0.01], [1.0, 0.01], [2.0, 0.01], [3.0, 4.0]];
        [$sure, $zSure] = FatigueInstallPool::credible($each, [0.0, 0.01]);
        [$unsure, $zUnsure] = FatigueInstallPool::credible($each, [3.0, 4.0]);
        self::assertGreaterThan(0.95, $zSure);
        self::assertEqualsWithDelta(0.0, $sure, 0.1);
        self::assertLessThan(0.5, $zUnsure, 'an account with a wide error is drawn toward the install');
        self::assertLessThan(2.5, $unsure);
        [$mean, $zNone] = FatigueInstallPool::credible($each, null);
        self::assertSame(0.0, $zNone);
        self::assertGreaterThan(0.5, $mean);
        self::assertLessThan(2.5, $mean);
    }

    public function testAnAccountAloneIsShrunkTowardTheStartingPriorAndOneWithNothingLearnedHasNone(): void
    {
        $start = FatigueModel::prior([]);
        self::assertNull(FatigueInstallPool::prior(['a' => null, 'b' => self::raw(40, 0.5, 0.0004)], 'a', $start));
        $alone = FatigueInstallPool::prior(['a' => self::raw(20, log(3.0), 0.0004), 'b' => null], 'a', $start);
        self::assertSame(1, $alone['accounts']);
        self::assertSame(0.5, $alone['credibility']);
        self::assertEqualsWithDelta(3.0, $alone['prior']['phi'], 1e-9);
        self::assertEqualsWithDelta(sqrt((0.0004 + $start['tau'] ** 2) / 2), $alone['prior']['tau'], 1e-12);
        self::assertSame(array_fill(0, 7, 0.0), $alone['prior']['weekday']);
    }

    public function testPooledDispersionIsDrawnTowardTheOtherAccountsByItsOwnError(): void
    {
        $start = FatigueModel::prior([]);
        $raws = [
            'a' => self::raw(12, log(8.0), 0.0004, lphiVar: 1.0),
            'b' => self::raw(80, log(2.0), 0.0004, lphiVar: 0.001),
            'c' => self::raw(80, log(2.4), 0.0004, lphiVar: 0.001),
            'd' => self::raw(80, log(1.7), 0.0004, lphiVar: 0.001),
        ];
        $a = FatigueInstallPool::prior($raws, 'a', $start);
        $b = FatigueInstallPool::prior($raws, 'b', $start);
        self::assertSame(4, $a['accounts']);
        self::assertLessThan(4.0, $a['prior']['phi'], 'few samples: the install says more than the account');
        self::assertLessThan($b['credibility'], $a['credibility']);
        self::assertEqualsWithDelta(2.0, $b['prior']['phi'], 0.1, 'many samples: the account says more');
    }

    public function testThePooledRangeIsTheConformalRankOfEveryAccountsScores(): void
    {
        // Eight accounts whose scores interleave on one ladder: leaving any one out, the 80% rank of the rest
        // covers about 80% of its own.
        $forecasts = [];
        for ($a = 0; $a < 8; $a++) {
            for ($k = 0; $k < 10; $k++) {
                $forecasts["acct$a"][] = self::scored(($k * 8 + $a) / 80);
            }
        }
        $out = FatigueInstallPool::range($forecasts);
        self::assertSame(80, $out['checked']);
        self::assertSame(8, $out['accounts']);
        self::assertEqualsWithDelta(0.8, $out['checked_covered'] / 80, 0.05);
        self::assertTrue($out['holds']);
        // The ceil(81 * 0.8) = 65th smallest of 80 scores 0/80 .. 79/80.
        self::assertEqualsWithDelta(64 / 80, $out['q'], 1e-9);
    }

    public function testAccountsThatDisagreeOrTooFewForecastsShowNoPooledRange(): void
    {
        $forecasts = [];
        for ($k = 0; $k < 20; $k++) {
            $forecasts['narrow'][] = self::scored($k / 20);
            $forecasts['wide'][] = self::scored(5 + $k / 20);
        }
        $out = FatigueInstallPool::range($forecasts);
        self::assertSame(40, $out['checked']);
        self::assertSame(20, $out['checked_covered'], 'each account scored against the other: all or none inside');
        self::assertFalse($out['holds']);
        // Interleaved as above, 21 of 25 inside is within the tolerance, but 25 checked are under RANGE_MIN.
        $short = [];
        for ($a = 0; $a < 5; $a++) {
            for ($k = 0; $k < 5; $k++) {
                $short["acct$a"][] = self::scored(($k * 5 + $a) / 25);
            }
        }
        $out = FatigueInstallPool::range($short);
        self::assertSame(25, $out['checked']);
        self::assertSame(21, $out['checked_covered']);
        self::assertFalse($out['holds']);
        $few = ['a' => [self::scored(0.1), self::scored(0.2)], 'b' => [self::scored(0.15)]];
        self::assertFalse(FatigueInstallPool::range($few)['holds']);
        self::assertLessThan(FatigueInstallPool::RANGE_MIN, FatigueInstallPool::range($few)['checked']);
        self::assertSame(['q' => null, 'open' => true, 'checked' => 0, 'checked_covered' => 0, 'accounts' => 0, 'holds' => false],
            FatigueInstallPool::range([]));
    }

    public function testWhenTooManyForecastsNeverCameTrueOnlyTheEarlierEndIsSet(): void
    {
        // A quarter of each account's forecasts never came true against a closed range: no widening of both
        // ends holds 80%, so the later end opens and the earlier end is set from how early the rest came.
        $forecasts = [];
        for ($a = 0; $a < 6; $a++) {
            for ($k = 0; $k < 12; $k++) {
                $forecasts["acct$a"][] = $k % 4 === 3 ? [10.0, 20.0, INF] : [10.0, 20.0, 10.0 * exp(-($k * 6 + $a) / 72)];
            }
        }
        $out = FatigueInstallPool::range($forecasts);
        self::assertTrue($out['open']);
        self::assertSame(72, $out['checked']);
        self::assertGreaterThan(0.0, $out['q']);
        self::assertTrue($out['holds'], $out['checked_covered'] . ' of 72');
        self::assertSame(['in' => 10, 'lo' => 5, 'hi' => INF], FatigueInstallPool::widen(10, 8, 12, log(1.6), true));
    }

    public function testAScoreIsHowFarOutsideTheModelsRangeTheCrossingCame(): void
    {
        self::assertEqualsWithDelta(log(15 / 20), FatigueInstallPool::score([10.0, 20.0, 15.0]), 1e-12, 'inside: the nearer end, negative');
        self::assertEqualsWithDelta(log(30 / 20), FatigueInstallPool::score([10.0, 20.0, 30.0]), 1e-12, 'late');
        self::assertEqualsWithDelta(log(10 / 4), FatigueInstallPool::score([10.0, 20.0, 4.0]), 1e-12, 'early');
        self::assertSame(INF, FatigueInstallPool::score([10.0, 20.0, INF]), 'never, against a closed range');
        self::assertSame(-INF, FatigueInstallPool::score([10.0, INF, INF]), 'never, against an open one');
        self::assertSame(-INF, FatigueInstallPool::score([10.0, FatigueModel::HORIZON + 1.0, INF]), 'past the horizon is open');
    }

    public function testTheModelsRangeIsWidenedOutwardInWholeDays(): void
    {
        self::assertSame(['in' => 10, 'lo' => 4, 'hi' => 24], FatigueInstallPool::widen(10, 8, 12, log(2)));
        self::assertSame(['in' => 10, 'lo' => 8, 'hi' => 12], FatigueInstallPool::widen(10, 8, 12, 0.0));
        self::assertSame(['in' => 10, 'lo' => 10, 'hi' => 10], FatigueInstallPool::widen(10, 8, 12, -1.0), 'narrowed, never past the forecast');
        self::assertSame(INF, FatigueInstallPool::widen(40, 30, 60, log(2))['hi'], 'past the horizon is open');
        self::assertSame(INF, FatigueInstallPool::widen(10, 8, INF, log(2))['hi']);
        self::assertSame(1, FatigueInstallPool::widen(2, 0, 3, log(4))['lo']);
        self::assertNull(FatigueInstallPool::widen(null, null, null, 0.5));
        self::assertNull(FatigueInstallPool::widen(0, null, null, 0.5));
    }

    /** A forecast [10, 10, happened] whose score is $s: happened 10 e^s days. */
    private static function scored(float $s): array
    {
        return [10.0, 10.0, 10.0 * exp($s)];
    }

    private static function raw(int $samples, float $lphi, float $tau2, float $lphiVar = 0.01): array
    {
        return [
            'samples' => $samples, 'lphi' => [$lphi, $lphiVar], 'tau2' => [$tau2, 1e-8],
            'weekday' => null, 'phi_weight' => 10.0,
        ];
    }
}
