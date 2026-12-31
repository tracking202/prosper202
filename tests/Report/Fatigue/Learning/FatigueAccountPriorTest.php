<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\Learning\FatigueAccountPrior;
use Prosper202\Report\Fatigue\Learning\FatigueDefaultPrior;
use Prosper202\Report\Fatigue\Learning\FatiguePriorSource;

final class FatigueAccountPriorTest extends TestCase
{
    private const array CYCLE = [0.2, -0.1, 0.0, 0.1, -0.3, 0.05, 0.05];

    public function testTheWeeklyCycleIsRecoveredByTheModelsWeekdayIndex(): void
    {
        $est = FatigueAccountPrior::estimate(self::history(self::CYCLE), self::replay(30, 1.0), new FatigueDefaultPrior());
        self::assertSame('default', $est['from']);
        // A constant is the intercept's, so the cycle is compared as each day against the first.
        $got = $est['prior']['weekday'];
        foreach (self::CYCLE as $w => $v) {
            self::assertEqualsWithDelta($v - self::CYCLE[0], $got[$w] - $got[0], 0.002, "weekday $w");
        }
        self::assertEqualsWithDelta(0.0, array_sum($got) / 7, 0.02, 'centred');
    }

    public function testNoCycleLearnsNone(): void
    {
        $est = FatigueAccountPrior::estimate(self::history(array_fill(0, 7, 0.0)), self::replay(30, 1.0), new FatigueDefaultPrior());
        foreach ($est['prior']['weekday'] as $v) {
            self::assertEqualsWithDelta(0.0, $v, 1e-6);
        }
    }

    public function testWeekdaysShownAtHoursThatClickLessAreNoWeekdayCycle(): void
    {
        // No weekday cycle; two weekdays shown at hours that click 30% less. Read by its hours, the account
        // has no cycle (the model takes the hours out itself); read by its days, those weekdays look 30% down.
        $hours = [1.0, 1.0, 1.0, 1.0, 0.7, 0.7, 1.0];
        $history = self::history(array_map(static fn (float $m): float => log($m), $hours));
        $byDay = FatigueAccountPrior::estimate($history, self::replay(30, 1.0), new FatigueDefaultPrior())['prior']['weekday'];
        self::assertLessThan(-0.2, $byDay[4] - $byDay[0]);
        foreach ($history['ads'] as $a => $ad) {
            foreach ($ad['days'] as $k => $r) {
                $history['ads'][$a]['days'][$k]['mix'] = 0.02 * $hours[($r['d'] + 4) % 7];
            }
        }
        foreach (FatigueAccountPrior::estimate($history, self::replay(30, 1.0), new FatigueDefaultPrior())['prior']['weekday'] as $v) {
            self::assertEqualsWithDelta(0.0, $v, 0.002);
        }
        // One day without its hours: that ad is read by its days, as the model reads it.
        $history['ads'][0]['days'][5]['mix'] = null;
        $raw = FatigueAccountPrior::raw($history, self::replay(30, 1.0));
        self::assertLessThan(-0.01, $raw['weekday'][0][4] - $raw['weekday'][0][0]);
    }

    public function testADispersionAllAdsShareIsPooledWithWeight(): void
    {
        $same = FatigueAccountPrior::estimate(self::history([]), self::replay(30, 3.0), new FatigueDefaultPrior())['prior'];
        self::assertEqualsWithDelta(3.0, $same['phi'], 1e-9);
        self::assertEqualsWithDelta(30 * 30 / 50, $same['phiWeight'], 1e-9);
        // Dispersions far apart: the pooled one is worth little to any ad.
        $apart = FatigueAccountPrior::estimate(self::history([]), self::replay(30, 3.0, 2.5), new FatigueDefaultPrior())['prior'];
        self::assertLessThan(3.0, $apart['phiWeight']);
    }

    public function testTheTrendsSpreadIsShrunkTowardTheStartingPrior(): void
    {
        // Trends spread by 0.05 a day around each day's median, read without error: 32 samples against 20 of 0.03.
        $prior = FatigueAccountPrior::estimate(self::history([]), self::replay(32, 1.0, 0.0, 0.05), new FatigueDefaultPrior())['prior'];
        self::assertEqualsWithDelta(sqrt((32 * 0.05 ** 2 + 20 * 0.03 ** 2) / 52), $prior['tau'], 1e-12);
        $start = new class implements FatiguePriorSource {
            public function prior(): array
            {
                return ['tau' => 0.01, 'phi' => 1.0, 'phiWeight' => 0.0, 'weekday' => array_fill(0, 7, 0.0)];
            }

            public function name(): string
            {
                return 'pooled';
            }
        };
        $pooled = FatigueAccountPrior::estimate(self::history([]), self::replay(32, 1.0, 0.0, 0.05), $start);
        self::assertSame('pooled', $pooled['from']);
        self::assertEqualsWithDelta(sqrt((32 * 0.05 ** 2 + 20 * 0.01 ** 2) / 52), $pooled['prior']['tau'], 1e-12);
    }

    public function testTooFewSamplesLearnNothing(): void
    {
        $est = FatigueAccountPrior::estimate(self::history([]), self::replay(FatigueAccountPrior::MIN_SAMPLES - 1, 1.0), new FatigueDefaultPrior());
        self::assertNull($est['prior']);
        self::assertSame(FatigueAccountPrior::MIN_SAMPLES - 1, $est['samples']);
    }

    /**
     * Six ads over 120 days at 2% a click, each weekday's rate moved by
     * $cycle (by the model's index, (d + 4) % 7), counted without noise.
     *
     * @param list<float> $cycle
     */
    private static function history(array $cycle): array
    {
        $ads = [];
        for ($a = 0; $a < 6; $a++) {
            $rows = [];
            for ($d = 20000; $d < 20120; $d++) {
                $impr = 100000 + 7919 * $a;
                $rows[] = ['d' => $d, 'impr' => $impr, 'clicks' => (int) round($impr * 0.02 * exp($cycle[($d + 4) % 7] ?? 0.0))];
            }
            $ads[] = ['name' => "ad$a", 'days' => $rows];
        }

        return ['ads' => $ads, 'has_spend' => true, 'has_conv' => true, 'first' => 20000, 'last' => 20119];
    }

    /**
     * $n fitted reads on sampled days (every 14th back from the last, four
     * a day), with dispersion $phi (alternately +- $phiApart) read from 20
     * days, trends alternately +- $slopeApart around 0 read without error.
     */
    private static function replay(int $n, float $phi, float $phiApart = 0.0, float $slopeApart = 0.0): array
    {
        $days = [];
        $to = 20119;
        for ($i = 0; $i < $n; $i++) {
            $d = $to - 14 * intdiv($i, 4);
            $sign = $i % 2 === 0 ? 1 : -1;
            $days[$d]["ad$i"] = [
                0.5, 0.0, $sign * $slopeApart, 0.0, 10.0, -1.0, 1000.0, 1000.0, 0.02,
                $phi + $sign * $phiApart, 20.0, 0.01,
            ];
            // An unsampled day's read is not counted.
            $days[$d - 1]["ad$i"] = [0.5, 0.0, 9.0, 0.0, 10.0, -1.0, 1000.0, 1000.0, 0.02, 40.0, 20.0, 0.01];
        }
        ksort($days);

        return ['days' => $days, 'from' => array_key_first($days), 'to' => $to];
    }
}
