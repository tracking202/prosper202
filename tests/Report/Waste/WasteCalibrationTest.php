<?php

declare(strict_types=1);

namespace Tests\Report\Waste;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Waste\WasteModel;
use Prosper202\Report\Waste\WasteScorer;
use Prosper202\Statistics\GammaPoisson;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Seeded simulations of accounts whose rows' true costs per conversion are
 * known, scored by the waste model and by the rule it replaced, which read
 * every row from one conversion at the target (Gamma(1, target)), called a
 * row waste at 90% on its own, and counted its observed overspend.
 *
 * Each row's spend is log-normal around two targets; its true rate is
 * log-normal (not the gamma the model assumes) around the account's. A call
 * is false when the row's true cost per conversion is within the target,
 * and the wasted total is compared with the true overspend of the rows
 * called, cost × (1 − target × rate)⁺. What these seeds measure (20
 * accounts of 200 rows each):
 *
 *   account                     old rule              model
 *   healthy (1.4, spread 0.5)   191 calls, 35% false,   68 calls, 18% false,
 *                               total 2.4x              total 1.35x
 *   wasteful (0.8, spread 0.7)  656 calls, 6% false,    1118 calls, 8% false,
 *                               total 1.33x             total 1.04x
 *   tight (1.4, spread 0.15)    107 calls, 97% false    no calls
 *   tight, 1 row in 20 broken   227 calls, 43% false    61 calls, 16% false
 *
 * The model aims at 10% false calls. On rates drawn from a gamma, as it
 * assumes, it measured 8% on 400-row accounts; the log-normal rates here
 * run it over on a healthy account, where few rows are over target and
 * the calls are few (13% on 400-row accounts).
 */
final class WasteCalibrationTest extends TestCase
{
    private const float TARGET = 50.0;
    private const int SEEDS = 20;
    private const int ROWS = 200;

    /**
     * @param int $brokenEvery every so many rows convert at a twentieth of the rate (0: none)
     * @return array{calls: int, false_share: float, total_ratio: float, broken_found: float}
     */
    private static function simulate(float $medianRoas, float $spread, bool $old, int $brokenEvery = 0): array
    {
        $t = self::TARGET;
        $calls = 0;
        $false = 0;
        $reported = 0.0;
        $true = 0.0;
        $broken = 0;
        $brokenCalled = 0;
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            $random = new Randomizer(new Mt19937($seed));
            $rows = [];
            $rates = [];
            for ($i = 0; $i < self::ROWS; $i++) {
                $cost = exp(log(2.0 * $t) + 1.2 * self::normal($random));
                $rate = $medianRoas / $t * exp($spread * self::normal($random));
                if ($brokenEvery > 0 && $i % $brokenEvery === 0) {
                    $rate /= 20.0;
                    $broken++;
                }
                $rows[] = ['id' => $i, 'name' => "row $i", 'total_clicks' => 1, 'total_cost' => $cost,
                    'total_leads' => self::poisson($random, $rate * $cost), 'total_income' => 0.0];
                $rates[$i] = $rate;
            }
            foreach ($old ? self::oldCalls($rows) : self::newCalls($rows) as $i => $overspend) {
                $calls++;
                if ($brokenEvery > 0 && $i % $brokenEvery === 0) {
                    $brokenCalled++;
                }
                if ($rates[$i] >= 1.0 / $t) {
                    $false++;
                }
                $reported += $overspend;
                $true += $rows[$i]['total_cost'] * max(0.0, 1.0 - $t * $rates[$i]);
            }
        }

        return [
            'calls' => $calls,
            'false_share' => $false / max(1, $calls),
            'total_ratio' => $reported / max(1e-9, $true),
            'broken_found' => $brokenCalled / max(1, $broken),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, float> the waste rows' overspend, by row id
     */
    private static function newCalls(array $rows): array
    {
        $model = WasteModel::settle(
            self::TARGET,
            null,
            null,
            array_sum(array_column($rows, 'total_cost')),
            array_sum(array_column($rows, 'total_leads')),
            0.0
        );
        $calls = [];
        foreach (WasteScorer::fitted($model, $rows)->score($rows) as $row) {
            if ($row['verdict'] === WasteScorer::VERDICT_WASTE) {
                $calls[$row['id']] = $row['overspend'];
            }
        }

        return $calls;
    }

    /**
     * The rule the model replaced, in cpa mode: odds from Gamma(1 + y,
     * target + cost); a cut (no sale, or sales paying for under 30% of the
     * spend) judged against the target, a bid-down against the target plus
     * 25%; waste at 90% with an observed overspend, which is the total.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, float>
     */
    private static function oldCalls(array $rows): array
    {
        $t = self::TARGET;
        $calls = [];
        foreach ($rows as $row) {
            [$cost, $y] = [$row['total_cost'], (float) $row['total_leads']];
            $overspend = max(0.0, $cost - $t * $y);
            $cut = $y <= 0.0 || $t * $y / $cost < 0.3;
            $odds = GammaPoisson::lowerRegularized(1.0 + $y, ($t + $cost) / ($cut ? $t : 1.25 * $t));
            if ($overspend > 0.0 && $odds >= 0.9) {
                $calls[$row['id']] = $overspend;
            }
        }

        return $calls;
    }

    private static function normal(Randomizer $r): float
    {
        return sqrt(-2.0 * log(1.0 - $r->nextFloat())) * cos(2.0 * M_PI * $r->nextFloat());
    }

    /** Knuth's method, in pieces of at most 200 so e^−mean stays a number. */
    private static function poisson(Randomizer $r, float $mean): int
    {
        if ($mean > 200.0) {
            return self::poisson($r, 200.0) + self::poisson($r, $mean - 200.0);
        }
        $limit = exp(-$mean);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= $r->nextFloat();
        } while ($p > $limit);

        return $k - 1;
    }

    /**
     * A healthy account: rows typically earn 1.4 times their target, a
     * spread of 0.5 (most are within target, some are not).
     */
    public function testAHealthyAccountsWasteCallsAreMostlyRight(): void
    {
        $old = self::simulate(1.4, 0.5, true);
        $new = self::simulate(1.4, 0.5, false);
        $both = json_encode(['old' => $old, 'new' => $new]);
        self::assertGreaterThan(0.3, $old['false_share'], 'the old rule, reproduced: ' . $both);
        self::assertGreaterThan(2.0, $old['total_ratio'], 'the old rule, reproduced: ' . $both);
        self::assertGreaterThan(30, $new['calls'], 'the model still calls waste on a healthy account: ' . $both);
        self::assertLessThan(0.2, $new['false_share'], $both);
        self::assertLessThan(1.45, $new['total_ratio'], $both);
        self::assertGreaterThan(0.8, $new['total_ratio'], $both);
    }

    /** A wasteful account: rows typically earn 0.8 of their target, a spread of 0.7. */
    public function testAWastefulAccountsWasteIsFoundAndCountedClose(): void
    {
        $old = self::simulate(0.8, 0.7, true);
        $new = self::simulate(0.8, 0.7, false);
        $both = json_encode(['old' => $old, 'new' => $new]);
        self::assertGreaterThan(1.25, $old['total_ratio'], 'the old rule, reproduced: ' . $both);
        self::assertGreaterThan($old['calls'], $new['calls'], 'more of the waste is found: ' . $both);
        self::assertLessThan(0.1, $new['false_share'], $both);
        self::assertLessThan(1.1, $new['total_ratio'], $both);
        self::assertGreaterThan(0.95, $new['total_ratio'], $both);
    }

    /**
     * Rows that agree closely (spread 0.15): the old rule called a row with
     * no sale waste at 1.3 targets of spend however its siblings converted.
     * The model calls none of them, and still finds rows that convert at a
     * twentieth of the rest once they have spent enough to show it.
     */
    public function testRowsThatAgreeAreLeftAloneAndABrokenOneIsFound(): void
    {
        $old = self::simulate(1.4, 0.15, true);
        $new = self::simulate(1.4, 0.15, false);
        $both = json_encode(['old' => $old, 'new' => $new]);
        self::assertGreaterThan(50, $old['calls'], 'the old rule, reproduced: ' . $both);
        self::assertGreaterThan(0.9, $old['false_share'], 'the old rule, reproduced: ' . $both);
        self::assertLessThanOrEqual(2, $new['calls'], $both);

        $old = self::simulate(1.4, 0.15, true, 20);
        $new = self::simulate(1.4, 0.15, false, 20);
        $both = json_encode(['old' => $old, 'new' => $new]);
        self::assertGreaterThan(0.35, $old['false_share'], 'the old rule, reproduced: ' . $both);
        self::assertGreaterThan(0.15, $new['broken_found'], $both);
        self::assertLessThan(0.22, $new['false_share'], $both);
    }
}
