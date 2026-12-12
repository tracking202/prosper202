<?php

declare(strict_types=1);

namespace Tests\AgentGuard;

use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\GuardEngine;

/**
 * The kill switch's false alarm rate and power, measured: seeded campaigns
 * whose true cost per sale (or return) is known are checked the way the
 * guard checks them, every hour over the last `hours` hours, and a day
 * counts as tripped when any of its 24 checks trips (a trip stays until a
 * person resets it, so the day is what an owner lives with).
 */
final class KillSwitchCalibrationTest extends TestCase
{
    private const HOURS = 6;
    private const TARGET = 40.0;

    private static function u(): float
    {
        return (mt_rand() + 0.5) / (mt_getrandmax() + 1.0);
    }

    private static function poisson(float $mean): int
    {
        $limit = exp(-$mean);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= self::u();
        } while ($p > $limit);

        return $k - 1;
    }

    /** Of $n sales, those in by now when each is in with chance $share. */
    private static function thin(int $n, float $share): int
    {
        $in = 0;
        for ($i = 0; $i < $n; $i++) {
            $in += self::u() < $share ? 1 : 0;
        }

        return $in;
    }

    /**
     * Checks $days days of a campaign whose spend would bring $perHour sales
     * an hour at the target, and whose true cost per sale is $cpaRatio times
     * the target. Spend varies by hour (half to one and a half times), and
     * the newest hours of each window have only part of their sales in.
     * Each hour's sales are drawn once, so the overlapping windows share
     * them as a day's checks do.
     *
     * @return array{windows: float, days: float}
     */
    private static function cpaRates(float $perHour, float $cpaRatio, int $days, int $seed): array
    {
        mt_srand($seed);
        $policy = ['kill_switch' => ['target_cpa' => self::TARGET, 'cpa_multiple' => 1, 'hours' => self::HOURS, 'min_spend' => 0, 'roas_floor' => 0]];
        $checks = 0;
        $windowTrips = 0;
        $dayTrips = 0;
        for ($d = 0; $d < $days; $d++) {
            $hours = [];
            for ($h = 0; $h < 24 + self::HOURS - 1; $h++) {
                $spend = $perHour * self::TARGET * (0.5 + self::u());
                $hours[] = ['spend' => $spend, 'sales' => self::poisson($spend / (self::TARGET * $cpaRatio))];
            }
            $tripped = false;
            for ($end = self::HOURS; $end <= count($hours); $end++) {
                $window = [];
                foreach (array_slice($hours, $end - self::HOURS, self::HOURS) as $i => $h) {
                    // The newest hour has 60% of its sales in, the next 80%, the rest all.
                    $arrived = [0.6, 0.8][self::HOURS - 1 - $i] ?? 1.0;
                    $window[] = ['spend' => $h['spend'], 'sales' => self::thin($h['sales'], $arrived), 'value' => 0, 'arrived' => $arrived];
                }
                $checks++;
                if (GuardEngine::killStatus($policy, ['killed' => false, 'kill_hours' => $window])['tripped']) {
                    $windowTrips++;
                    $tripped = true;
                }
            }
            $dayTrips += $tripped ? 1 : 0;
        }

        return ['windows' => $windowTrips / $checks, 'days' => $dayTrips / $days];
    }

    /**
     * The same for the return floor: sales at $perHour an hour, each worth
     * a draw from $values (mean 60), on spend at which the true return is
     * $roasRatio times the floor of 2.
     *
     * @return array{windows: float, days: float}
     */
    private static function roasRates(float $perHour, float $roasRatio, string $values, int $days, int $seed): array
    {
        mt_srand($seed);
        $mean = 60.0;
        $floor = 2.0;
        $draw = $values === 'exponential'
            ? static fn (): float => -$mean * log(self::u())
            : static fn (): float => exp(log($mean) - 0.5 + sqrt(-2 * log(self::u())) * cos(2 * M_PI * self::u()));
        // E[v²] / E[v]: 2 × mean for an exponential, mean × e^σ² for a lognormal with σ = 1.
        $dispersion = $values === 'exponential' ? 2 * $mean : $mean * exp(1.0);
        $policy = ['kill_switch' => ['target_cpa' => 0, 'cpa_multiple' => 1, 'hours' => self::HOURS, 'min_spend' => 0, 'roas_floor' => $floor]];
        $spend = $perHour * $mean / ($floor * $roasRatio);
        $checks = 0;
        $windowTrips = 0;
        $dayTrips = 0;
        for ($d = 0; $d < $days; $d++) {
            $hours = [];
            for ($h = 0; $h < 24 + self::HOURS - 1; $h++) {
                $n = self::poisson($perHour);
                $value = 0.0;
                for ($i = 0; $i < $n; $i++) {
                    $value += $draw();
                }
                $hours[] = ['spend' => $spend, 'sales' => $n, 'value' => $value, 'arrived' => 1.0];
            }
            $tripped = false;
            for ($end = self::HOURS; $end <= count($hours); $end++) {
                $checks++;
                $state = ['killed' => false, 'kill_hours' => array_slice($hours, $end - self::HOURS, self::HOURS), 'sale_value_dispersion' => $dispersion];
                if (GuardEngine::killStatus($policy, $state)['tripped']) {
                    $windowTrips++;
                    $tripped = true;
                }
            }
            $dayTrips += $tripped ? 1 : 0;
        }

        return ['windows' => $windowTrips / $checks, 'days' => $dayTrips / $days];
    }

    public function testACampaignOnTargetTripsOnFewerThanOneDayInAHundred(): void
    {
        foreach ([1.0 => 6131, 2.0 => 6132, 5.0 => 6133, 10.0 => 6134] as $perHour => $seed) {
            $rates = self::cpaRates((float) $perHour, 1.0, 1200, $seed);
            self::assertLessThanOrEqual(0.01, $rates['windows'], "$perHour sales an hour on target: share of checks that trip");
            self::assertLessThanOrEqual(0.01, $rates['days'], "$perHour sales an hour on target: share of days that trip");
        }
    }

    public function testACampaignAtTwiceTheTargetCostIsStoppedTheSameDay(): void
    {
        $rates = self::cpaRates(5.0, 2.0, 400, 6135);
        // Measured: 95% of days, 25% of single checks.
        self::assertGreaterThanOrEqual(0.9, $rates['days'], 'about 28 sales expected in six hours, half came: tripped on the day');
        $rates = self::cpaRates(10.0, 2.0, 400, 6136);
        self::assertGreaterThanOrEqual(0.7, $rates['windows'], 'about 55 expected, half came: most single checks trip');
        self::assertGreaterThanOrEqual(0.99, $rates['days']);
        // At a sale an hour, six hours hold too few sales to tell twice the target from chance.
        self::assertLessThan(0.05, self::cpaRates(1.0, 2.0, 400, 6137)['days']);
    }

    public function testTheReturnFloorOnTargetTripsOnFewerThanOneDayInAHundredAndCatchesHalfTheFloor(): void
    {
        foreach (['exponential' => 6138, 'lognormal' => 6139] as $values => $seed) {
            foreach ([2.0, 10.0] as $perHour) {
                $rates = self::roasRates($perHour, 1.0, $values, 600, $seed);
                self::assertLessThanOrEqual(0.01, $rates['days'], "$values values, $perHour sales an hour, return on the floor");
            }
        }
        self::assertGreaterThanOrEqual(0.95, self::roasRates(10.0, 0.5, 'exponential', 300, 6140)['days'], 'half the floor, exponential values');
        self::assertGreaterThanOrEqual(0.95, self::roasRates(10.0, 0.5, 'lognormal', 300, 6141)['days'], 'half the floor, values that vary more');
    }

    public function testTooLittleSpendToExpectASaleNeverTrips(): void
    {
        $roas = ['kill_switch' => ['target_cpa' => 0, 'cpa_multiple' => 1, 'hours' => 6, 'min_spend' => 0, 'roas_floor' => 2]];
        $hours = array_fill(0, 6, ['spend' => 0.5 / 6, 'sales' => 0, 'value' => 0, 'arrived' => 1.0]);
        self::assertFalse(GuardEngine::killStatus($roas, ['killed' => false, 'kill_hours' => $hours, 'sale_value_dispersion' => 120])['tripped'], '50 cents spent and no sale');
        $cpa = ['kill_switch' => ['target_cpa' => 40, 'cpa_multiple' => 1, 'hours' => 6, 'min_spend' => 0, 'roas_floor' => 0]];
        // 7 sales expected and none came: chance once in 1,100, not enough for a switch checked every hour.
        $hours = array_fill(0, 6, ['spend' => 280 / 6, 'sales' => 0, 'value' => 0, 'arrived' => 1.0]);
        self::assertFalse(GuardEngine::killStatus($cpa, ['killed' => false, 'kill_hours' => $hours])['tripped']);
        $hours = array_fill(0, 6, ['spend' => 320 / 6, 'sales' => 0, 'value' => 0, 'arrived' => 1.0]);
        self::assertSame('kill_cpa', GuardEngine::killStatus($cpa, ['killed' => false, 'kill_hours' => $hours])['code'] ?? null, '8 expected, none came: once in 3,000');
        self::assertSame(1.0, GuardEngine::poissonCdf(0.0, 0.0));
        self::assertEqualsWithDelta(0.0108117, GuardEngine::poissonCdf(10.0, 20.0), 1e-6);
        self::assertEqualsWithDelta(exp(-8.0), GuardEngine::poissonCdf(0.0, 8.0), 1e-12);
    }
}
