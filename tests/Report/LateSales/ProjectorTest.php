<?php

declare(strict_types=1);

namespace Tests\Report\LateSales;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\LateSales\NegativeBinomial;
use Prosper202\Report\LateSales\Projector;

/**
 * These answers are the reference implementation's own, run on the same
 * days with clicks as the exposure. Its one difference is a total too large
 * for the negative binomial walk (p^r underflows), where the reference widens
 * the normal by a rough quantile and this takes the normal's own. And a day
 * more than 99.9% in, where the reference gives no range, takes the range of
 * what it still has to come, so the mean is inside it.
 */
final class ProjectorTest extends TestCase
{
    /** @return iterable<string, array{list<array{units: int, arrived: float, seen: int}>, float, float, array{0: int, 1: int}, list<array{0: int, 1: int}>}> */
    public static function referenceAnswers(): iterable
    {
        yield 'a finished day beside young ones' => [
            [
                ['units' => 40736, 'arrived' => 0.955, 'seen' => 1148],
                ['units' => 0, 'arrived' => 0.6060000000000001, 'seen' => 0],
                ['units' => 340, 'arrived' => 0.903, 'seen' => 4],
                ['units' => 5, 'arrived' => 0.09, 'seen' => 0],
            ],
            54.79098251397393, 57.60670581449431, [45, 65], [[45, 64], [0, 0], [0, 2], [0, 1]],
        ];
        yield 'a week winding down' => [
            [
                ['units' => 1332, 'arrived' => 0.693, 'seen' => 2],
                ['units' => 38383, 'arrived' => 0.872, 'seen' => 489],
                ['units' => 46882, 'arrived' => 0.6120000000000001, 'seen' => 106],
                ['units' => 18588, 'arrived' => 0.444, 'seen' => 20],
                ['units' => 2, 'arrived' => 0.017, 'seen' => 0],
            ],
            169.0257014087701, 432.0206093149536, [143, 196], [[0, 4], [60, 83], [55, 82], [18, 38], [0, 0]],
        ];
        yield 'today barely started' => [
            [
                ['units' => 2, 'arrived' => 0.765, 'seen' => 0],
                ['units' => 15800, 'arrived' => 0.7016666666666667, 'seen' => 208],
                ['units' => 18206, 'arrived' => 0.078, 'seen' => 25],
            ],
            385.6992688391277, 3578.652580612317, [311, 464], [[0, 0], [74, 103], [225, 375]],
        ];
        yield 'a complete day in the middle' => [
            [
                ['units' => 27740, 'arrived' => 0.463, 'seen' => 40],
                ['units' => 17487, 'arrived' => 1.0, 'seen' => 493],
                ['units' => 42984, 'arrived' => 0.286, 'seen' => 30],
            ],
            129.8960848884996, 1247.2340441535596, [87, 177], [[36, 62], [0, 0], [60, 103]],
        ];
    }

    /**
     * @dataProvider referenceAnswers
     * @param list<array{units: int, arrived: float, seen: int}> $days
     * @param array{0: int, 1: int} $range
     * @param list<array{0: int, 1: int}> $dayRanges
     */
    public function testItAnswersAsTheReferenceDoes(array $days, float $toCome, float $variance, array $range, array $dayRanges): void
    {
        $p = Projector::project($days, 0.1, 0.9);

        self::assertEqualsWithDelta($toCome, $p['to_come'], 1e-9 * $toCome);
        self::assertEqualsWithDelta($variance, $p['variance'], 1e-9 * $variance);
        self::assertSame($range, NegativeBinomial::range($p['to_come'], $p['variance'], 0.1, 0.9));
        self::assertSame($dayRanges, array_map(static fn (array $d): array => [$d['low'], $d['high']], $p['days']));
    }

    public function testNoSaleIsNotNothingToCome(): void
    {
        // 530 clicks' worth of sales in and none came: the rate is under
        // about half a sale over them, not 0, and some may still come.
        $p = Projector::project([
            ['units' => 500, 'arrived' => 0.9, 'seen' => 0],
            ['units' => 800, 'arrived' => 0.1, 'seen' => 0],
        ], 0.1, 0.9);

        self::assertTrue($p['known']);
        self::assertEqualsWithDelta(0.5 / 530, $p['rate'], 1e-12);
        self::assertGreaterThan(0.0, $p['to_come']);
        self::assertLessThan(1.5, $p['to_come']);
        self::assertGreaterThanOrEqual($p['days'][1]['low'], $p['days'][1]['high']);
        // No clicks: nothing to come, and known.
        $none = Projector::project([['units' => 0, 'arrived' => 1.0, 'seen' => 0]], 0.1, 0.9);
        self::assertTrue($none['known']);
        self::assertSame(0.0, $none['to_come']);
    }

    public function testWithNoHistoryRateATooYoungRunIsNotKnown(): void
    {
        // Under a tenth of the run's sales can be in: neither its one sale
        // nor its none is a rate.
        foreach ([0, 1] as $seen) {
            $p = Projector::project([['units' => 1000, 'arrived' => 0.004, 'seen' => $seen]], 0.1, 0.9);
            self::assertFalse($p['known']);
            self::assertNull($p['rate']);
        }
        // More sales than the curve lets in is a rate above one per click:
        // the curve is wrong, not the clicks.
        self::assertFalse(Projector::project([['units' => 1000, 'arrived' => 0.3, 'seen' => 400]], 0.1, 0.9)['known']);
        // A history rate makes it known.
        $p = Projector::project([['units' => 1000, 'arrived' => 0.004, 'seen' => 1]], 0.1, 0.9, 0.01);
        self::assertTrue($p['known']);
        self::assertEqualsWithDelta(4 / (300 + 4), $p['rate'], 1e-12);
    }

    public function testNoDayExpectsMoreThanItsClicksLessItsSales(): void
    {
        $p = Projector::project([
            ['units' => 1000, 'arrived' => 0.3, 'seen' => 290],
            ['units' => 50, 'arrived' => 0.0001, 'seen' => 0],
        ], 0.1, 0.9, 0.9);

        foreach ([[1000, 290], [50, 0]] as $i => [$units, $seen]) {
            self::assertLessThanOrEqual($units - $seen, $p['days'][$i]['to_come']);
            self::assertLessThanOrEqual($units - $seen, $p['days'][$i]['high']);
        }
        self::assertLessThanOrEqual(760, $p['to_come']);
    }

    public function testARunWithNoSaleUsesTheRateItIsGiven(): void
    {
        $days = [
            ['units' => 500, 'arrived' => 0.9, 'seen' => 0],
            ['units' => 800, 'arrived' => 0.1, 'seen' => 0],
        ];
        $p = Projector::project($days, 0.1, 0.9, 0.01);

        // The history rate, PRIOR_STRENGTH sales strong, against the run's
        // 530 clicks' worth of no sale.
        $rate = 3 / (3 / 0.01 + 530);
        self::assertEqualsWithDelta($rate, $p['rate'], 1e-12);
        // Each day: PRIOR_STRENGTH sales' worth of the rate against its own
        // clicks arrived, over the clicks still to arrive.
        $mean = static fn (int $units, float $arrived): float => 3 * $units * (1 - $arrived) / (3 / $rate + $units * $arrived);
        self::assertEqualsWithDelta($mean(500, 0.9) + $mean(800, 0.1), $p['to_come'], 1e-9);
        self::assertGreaterThan(0, $p['days'][1]['high']);
        // A rate not measured on these clicks is not widened as if it were:
        // a run barely begun would otherwise read as knowing nothing.
        $young = Projector::project([['units' => 10000, 'arrived' => 0.001, 'seen' => 0]], 0.1, 0.9, 0.01);
        self::assertEqualsWithDelta($young['days'][0]['variance'], $young['variance'], 1e-9);

        // A run with sales of its own still leans on the history rate.
        $days[0]['seen'] = 9;
        self::assertEqualsWithDelta(9 / (450 + 80), Projector::project($days, 0.1, 0.9)['rate'], 1e-12);
        self::assertEqualsWithDelta(12 / (6 + 530), Projector::project($days, 0.1, 0.9, 0.5)['rate'], 1e-12);
        // A history rate of 0 is no history rate: the run's own is read.
        $run = [['units' => 50, 'arrived' => 0.5, 'seen' => 0]];
        self::assertSame(Projector::project($run, 0.1, 0.9), Projector::project($run, 0.1, 0.9, 0.0));
    }

    public function testAFallbackRateThatIsNoRateIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Projector::project([['units' => 5, 'arrived' => 0.5, 'seen' => 0]], 0.1, 0.9, NAN);
    }

    public function testAYoungDayLeansOnThePooledRate(): void
    {
        // 2% of the clicks converted on the old days; today a tenth is in
        // and nothing arrived yet. Its own count says 0 to come; the pooled
        // rate, PRIOR_STRENGTH sales strong against today's 100 clicks'
        // worth of nothing, says 3 / (3 / rate + 100) per click.
        $p = Projector::project([
            ['units' => 1000, 'arrived' => 1.0, 'seen' => 20],
            ['units' => 1000, 'arrived' => 1.0, 'seen' => 20],
            ['units' => 1000, 'arrived' => 0.1, 'seen' => 0],
        ], 0.1, 0.9);
        $rate = 40 / 2100;

        self::assertEqualsWithDelta($rate, $p['rate'], 1e-12);
        self::assertEqualsWithDelta(3 / (3 / $rate + 100) * 900, $p['days'][2]['to_come'], 1e-9);
        self::assertSame(0.0, $p['days'][0]['to_come']);
        self::assertSame([0, 0], [$p['days'][0]['low'], $p['days'][0]['high']]);
    }

    public function testANearlyCompleteDayStillHasTheRangeOfWhatIsToCome(): void
    {
        // 20,000 sales seen with 99.95% in: about 10 still to come, and a
        // range around them, not [0, 0] under a mean of 10.
        $p = Projector::project([['units' => 1_000_000, 'arrived' => 0.9995, 'seen' => 20_000]], 0.1, 0.9);
        $day = $p['days'][0];

        self::assertEqualsWithDelta(10.0, $day['to_come'], 0.5);
        self::assertLessThanOrEqual($day['to_come'], $day['low']);
        self::assertGreaterThanOrEqual($day['to_come'], $day['high']);
        self::assertGreaterThan(0, $day['high']);
    }

    public function testNegativeCountsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Projector::project([['units' => -1, 'arrived' => 0.5, 'seen' => 0]], 0.1, 0.9);
    }
}
