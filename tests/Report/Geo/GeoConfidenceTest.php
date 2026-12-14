<?php

declare(strict_types=1);

namespace Tests\Report\Geo;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Geo\GeoConfidence;
use Prosper202\Report\Geo\GeoConfidenceException;
use Prosper202\Report\Geo\GeoInputs;

/**
 * The port answers what the JavaScript model it ports answers. The fixtures
 * are that model's output (its statistics and model copied verbatim) run
 * under Node on engine-cases.json: country, region and ROAS
 * sets with sure winners, sure losers, spend with no sale, a sale with no
 * cost, the account's target and a set one.
 */
final class GeoConfidenceTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fixture(string $name): array
    {
        $text = file_get_contents(__DIR__ . '/fixtures/' . $name);
        self::assertIsString($text);

        return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function close(float $want, float $got, string $what): void
    {
        self::assertEqualsWithDelta($want, $got, max(1e-9, abs($want) * 1e-9), $what);
    }

    public function testEveryCaseMatchesTheEngine(): void
    {
        $cases = self::fixture('engine-cases.json')['cases'];
        $answers = self::fixture('engine-answers.json');
        self::assertCount(4, $cases);
        self::assertCount(count($cases), $answers);
        foreach ($cases as $i => $case) {
            $locations = array_map(static fn (array $l): array => [
                'key' => (string) $l['key'],
                'cost' => (float) $l['cost'],
                'sales' => (float) $l['sales'],
                'income' => (float) $l['income'],
            ], $case['locs']);
            $got = GeoConfidence::model(
                $locations,
                $case['metric'],
                $case['target'] === null ? null : (float) $case['target'],
                (float) $case['cap']
            );
            $want = $answers[$i];
            self::close($want['target'], $got['model']['target'], "case $i target");
            self::close($want['a0'], $got['model']['prior_sales'], "case $i prior");
            self::assertSame(array_column($want['rows'], 'key'), array_map('strval', array_keys($got['rows'])), "case $i order");
            foreach ($want['rows'] as $row) {
                $mine = $got['rows'][$row['key']];
                $where = "case $i {$row['key']}";
                self::assertSame($row['cls'], $mine['class'], "$where class");
                self::close((float) $row['adj'], $mine['bid_adjustment'], "$where adjustment");
                self::close($row['pBeat'], $mine['chance_beats_target'], "$where chance");
                self::close($row['est'], $mine['estimate'], "$where estimate");
                self::close($row['estLo'], $mine['estimate_low'], "$where low");
                self::close($row['estHi'], $mine['estimate_high'], "$where high");
                if ($row['raw'] === null) {
                    self::assertNull($mine['seen'], "$where seen");
                } else {
                    self::close((float) $row['raw'], $mine['seen'], "$where seen");
                }
                self::close(max(0.0, (float) $row['lost']), $mine['spend_not_earning'], "$where not earning");
            }
        }
    }

    /** The fixtures reach every class but the engine's 'win', which needs impression share. */
    public function testTheFixturesReachEveryClass(): void
    {
        $seen = [];
        foreach (self::fixture('engine-answers.json') as $answer) {
            foreach ($answer['rows'] as $row) {
                $seen[$row['cls']] = true;
            }
        }
        foreach (GeoConfidence::CLASSES as $class) {
            self::assertArrayHasKey($class, $seen, "no case reaches $class");
        }
    }

    public function testTotalsAddUpTheClasses(): void
    {
        $got = GeoConfidence::judge([
            ['key' => 'a', 'cost' => 1000.0, 'sales' => 60.0, 'income' => 0.0],
            ['key' => 'b', 'cost' => 1000.0, 'sales' => 2.0, 'income' => 0.0],
            ['key' => 'c', 'cost' => 1000.0, 'sales' => 30.0, 'income' => 0.0],
            ['key' => 'd', 'cost' => 5.0, 'sales' => 0.0, 'income' => 0.0],
        ], 'cpa', null, 0.5);
        $classes = $got['totals']['classes'];
        self::assertSame(4, array_sum(array_column($classes, 'locations')));
        self::assertEqualsWithDelta(3005.0, array_sum(array_column($classes, 'cost')), 1e-9);
        self::assertEqualsWithDelta(92.0, array_sum(array_column($classes, 'sales')), 1e-9);
        self::assertSame('scale', $got['rows']['a']['class']);
        self::assertContains($got['rows']['b']['class'], ['pull', 'exclude']);
        self::assertSame('early', $got['rows']['d']['class']);
        self::assertEqualsWithDelta(
            $classes['pull']['cost'] + $classes['exclude']['cost'],
            $got['totals']['pull_and_exclude_cost'],
            1e-9
        );
        self::assertEqualsWithDelta(1.0, array_sum(array_column($got['rows'], 'share_of_spend')), 1e-12);
    }

    public function testRefusesWhatCannotBeJudgedAndSaysWhy(): void
    {
        $cases = [
            'no sales' => [[['key' => 'a', 'cost' => 10.0, 'sales' => 0.0, 'income' => 0.0]], 'cpa', null],
            'no cost' => [[['key' => 'a', 'cost' => 0.0, 'sales' => 3.0, 'income' => 9.0]], 'cpa', null],
            'roas without income' => [[['key' => 'a', 'cost' => 10.0, 'sales' => 3.0, 'income' => 0.0]], 'roas', 'metric'],
        ];
        foreach ($cases as $what => [$locations, $metric, $field]) {
            try {
                GeoConfidence::judge($locations, $metric, null, 0.5);
                self::fail("$what was judged");
            } catch (GeoConfidenceException $e) {
                self::assertSame($field, $e->field, $what);
                self::assertNotSame('', $e->reason, $what);
            }
        }
    }

    public function testRefusesAMalformedLocation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GeoConfidence::judge([['key' => 'a', 'cost' => NAN, 'sales' => 3.0, 'income' => 0.0]], 'cpa', null, 0.5);
    }

    /**
     * A location with sales and no cost says nothing about what a sale
     * costs: it is early with no odds, out of the exports' classes and out
     * of the account's target, under both metrics.
     */
    public function testALocationWithNoCostIsSetAsideAndLeftOutOfTheTarget(): void
    {
        $locations = [
            ['key' => 'US', 'cost' => 1000.0, 'sales' => 100.0, 'income' => 5000.0],
            ['key' => 'MX', 'cost' => 0.0, 'sales' => 20.0, 'income' => 40.0],
            ['key' => 'CA', 'cost' => -5.0, 'sales' => 1.0, 'income' => 10.0],
        ];
        foreach (['cpa' => 50.0, 'roas' => 1.0] as $metric => $target) {
            $got = GeoConfidence::judge($locations, $metric, null, 0.5);
            $what = "$metric: break-even is the paid location's sale value";
            self::assertEqualsWithDelta($target, $got['model']['target'], 1e-9, $what);
            foreach (['MX', 'CA'] as $key) {
                $row = $got['rows'][$key];
                self::assertSame('early', $row['class'], "$metric $key");
                self::assertSame(0.0, $row['bid_adjustment'], "$metric $key");
                self::assertNull($row['chance_beats_target'], "$metric $key");
                self::assertNull($row['estimate'], "$metric $key");
                self::assertNull($row['seen'], "$metric $key");
            }
            $what = "$metric: the only paid location earns five times its cost";
            self::assertSame('scale', $got['rows']['US']['class'], $what);
            self::assertSame(['locations' => 2, 'sales' => 21.0], $got['totals']['no_cost'], $metric);
            self::assertSame(2, $got['totals']['classes']['early']['locations'], $metric);
            self::assertSame(['US', 'MX', 'CA'], array_map('strval', array_keys($got['rows'])), $metric);
        }
    }

    public function testSalesOnlyWhereNoCostIsRecordedAreNotJudgedAndSaySo(): void
    {
        try {
            GeoConfidence::judge([
                ['key' => 'US', 'cost' => 100.0, 'sales' => 0.0, 'income' => 0.0],
                ['key' => 'MX', 'cost' => 0.0, 'sales' => 4.0, 'income' => 40.0],
            ], 'cpa', null, 0.5);
            self::fail('judged');
        } catch (GeoConfidenceException $e) {
            self::assertNull($e->field);
            self::assertStringContainsString('no cost', $e->reason);
        }
    }

    /**
     * A correction larger than a location's sales leaves its income below
     * 0: it is judged as earning none under roas, its seen return is the
     * negative one, and cpa does not read income at all.
     */
    public function testALocationWithIncomeBelowZeroIsJudged(): void
    {
        $locations = [
            ['key' => 'US', 'cost' => 1000.0, 'sales' => 100.0, 'income' => 5000.0],
            ['key' => 'GB', 'cost' => 3000.0, 'sales' => 1.0, 'income' => -20.0],
        ];
        $asNone = [$locations[0], ['income' => 0.0] + $locations[1]];

        $roas = GeoConfidence::judge($locations, 'roas', null, 0.5);
        $none = GeoConfidence::judge($asNone, 'roas', null, 0.5);
        self::assertSame($none['rows']['GB']['class'], $roas['rows']['GB']['class']);
        self::assertContains($roas['rows']['GB']['class'], ['pull', 'exclude']);
        self::assertEqualsWithDelta(-20.0 / 3000.0, $roas['rows']['GB']['seen'], 1e-12);
        self::assertSame($none['rows']['GB']['chance_beats_target'], $roas['rows']['GB']['chance_beats_target']);

        self::assertEqualsWithDelta(4980.0 / 4000.0, $roas['model']['account_roas'], 1e-12);
        self::assertSame($none['model']['target'], $roas['model']['target'], 'the default model target is regularized');

        $cpa = GeoConfidence::judge($locations, 'cpa', null, 0.5);
        $cpaWithoutRefund = GeoConfidence::judge($asNone, 'cpa', null, 0.5);
        self::assertEqualsWithDelta(4980.0 / 4000.0, $cpa['model']['account_roas'], 1e-12);
        self::assertSame($cpaWithoutRefund['rows'], $cpa['rows']);
        self::assertSame($cpaWithoutRefund['model']['target'], $cpa['model']['target']);
    }

    /**
     * Two locations of 2e5 sales each at exactly the account's rate are a
     * coin toss: the series under P(a, x) has to run past any fixed cap.
     */
    public function testBusyLocationsAtTheTargetAreACoinToss(): void
    {
        $got = GeoConfidence::judge([
            ['key' => 'US', 'cost' => 2.0e6, 'sales' => 2.0e5, 'income' => 0.0],
            ['key' => 'GB', 'cost' => 1.0e7, 'sales' => 1.0e6, 'income' => 0.0],
        ], 'cpa', null, 0.5);
        foreach (['US', 'GB'] as $key) {
            self::assertEqualsWithDelta(0.5, $got['rows'][$key]['chance_beats_target'], 0.005, $key);
            self::assertSame('keep', $got['rows'][$key]['class'], $key);
            $middle = ($got['rows'][$key]['estimate_low'] + $got['rows'][$key]['estimate_high']) / 2.0;
            self::assertEqualsWithDelta(10.0, $middle, 0.01, $key);
        }
    }

    /**
     * @param list<array{0: string, 1: float, 2: float, 3: float}> $rows key, cost, sales, income
     * @return list<array{key: string, cost: float, sales: float, income: float}>
     */
    private static function locations(array $rows): array
    {
        return array_map(static fn (array $r): array => [
            'key' => $r[0], 'cost' => (float) $r[1], 'sales' => (float) $r[2], 'income' => (float) $r[3],
        ], $rows);
    }

    /**
     * Under roas one sale worth 400 on a cost of 2 is a sale value of one
     * sale, which the chance cannot carry: it is not a winner, and it does
     * not raise the account's target until the mature locations read as
     * missing it.
     */
    public function testOneLuckySaleUnderRoasIsNotAWinnerAndDoesNotMoveTheTarget(): void
    {
        $got = GeoConfidence::judge(self::locations([
            ['US', 50000, 5000, 250000], ['CA', 5000, 500, 25000], ['Town', 2, 1, 400],
        ]), 'roas', 5.0, 0.5);
        self::assertSame('early', $got['rows']['Town']['class'], 'one sale is not a winner');
        self::assertSame(0.0, $got['rows']['Town']['bid_adjustment']);
        self::assertHeldBack($got['rows']['Town'], 'Town');
        self::assertSame('keep', $got['rows']['US']['class']);
        self::assertSame('keep', $got['rows']['CA']['class']);
        self::assertSame(0, $got['totals']['classes']['scale']['locations']);

        $got = GeoConfidence::judge(self::locations([['US', 1000, 100, 5000], ['X', 1, 1, 1000]]), 'roas', null, 0.5);
        self::assertSame('break_even', $got['model']['target_basis'], 'one sale does not set the target');
        self::assertSame(1.0, $got['model']['target']);
        $what = 'X counts at the sale value of the rest';
        self::assertEqualsWithDelta(50.0, $got['model']['average_sale_value'], 1e-9, $what);
        $got = GeoConfidence::judge(self::locations([['US', 1000, 100, 5000], ['X', 1, 1, 1000]]), 'roas', 5.0, 0.5);
        $what = 'the mature location at its own return is not pulled back';
        self::assertSame('keep', $got['rows']['US']['class'], $what);
        self::assertSame('early', $got['rows']['X']['class']);
        self::assertHeldBack($got['rows']['X'], 'X');
    }

    /**
     * An account that spends more than it earns has no average worth
     * matching: with no target set, the bar is break-even, so a location
     * beating the account but still losing money is not scaled.
     */
    public function testALosingAccountIsJudgedAgainstBreakEven(): void
    {
        $losing = self::locations([['A', 20000, 2000, 30000], ['B', 20000, 2000, 10000], ['C', 20000, 2000, 6000]]);
        $roas = GeoConfidence::judge($losing, 'roas', null, 0.5);
        self::assertSame('break_even', $roas['model']['target_basis']);
        self::assertSame(1.0, $roas['model']['target']);
        self::assertSame('scale', $roas['rows']['A']['class'], 'A returns 1.5');
        self::assertContains($roas['rows']['B']['class'], ['pull', 'exclude'], 'B beats the account at 0.5 but loses half its spend');

        // Sales worth 8 each: A pays 5 a sale, B pays 10, the account 12.
        $cpa = GeoConfidence::judge(
            self::locations([['A', 20000, 4000, 32000], ['B', 20000, 2000, 16000], ['C', 40000, 1000, 8000]]),
            'cpa',
            null,
            0.5
        );
        self::assertSame('break_even', $cpa['model']['target_basis']);
        self::assertEqualsWithDelta(8.0, $cpa['model']['target'], 1e-9, 'a sale is worth what sales bring in');
        self::assertSame('scale', $cpa['rows']['A']['class']);
        self::assertContains($cpa['rows']['B']['class'], ['pull', 'exclude'], 'B beats the account but pays more than a sale brings');

        $set = GeoConfidence::judge($losing, 'roas', 0.4, 0.5);
        self::assertSame('set', $set['model']['target_basis']);
        self::assertSame(0.4, $set['model']['target']);

        $earning = self::locations([['A', 20000, 2000, 60000], ['B', 20000, 2000, 30000]]);
        foreach (['roas' => 1.0, 'cpa' => 22.5] as $metric => $breakEven) {
            $got = GeoConfidence::judge($earning, $metric, null, 0.5);
            self::assertSame('break_even', $got['model']['target_basis'], $metric);
            self::assertEqualsWithDelta($breakEven, $got['model']['target'], 1e-9, $metric);
        }
        $noIncome = self::locations([['A', 20000, 2000, 0], ['B', 20000, 1000, 0]]);
        self::assertSame('account', GeoConfidence::judge($noIncome, 'cpa', null, 0.5)['model']['target_basis'], 'no income, no break-even');
    }

    /**
     * A winner held back on a sale value too few sales show gives no odds,
     * estimate or range, which would rest on that value.
     *
     * @param array<string, mixed> $row
     */
    private static function assertHeldBack(array $row, string $what): void
    {
        foreach (['chance_beats_target', 'estimate', 'estimate_low', 'estimate_high', 'performance'] as $field) {
            self::assertNull($row[$field], "$what $field");
        }
        self::assertSame(0.0, $row['spend_not_earning'], $what);
    }

    /**
     * The other side of that floor: a location with few sales is judged at
     * the higher of its sale value and the account's, so few big sales, or
     * few small ones on little spend, are not pulled back, few small ones on
     * a lot of spend still are, and one with enough sales can be a winner on
     * its own value.
     */
    public function testFewSalesUnderRoasAreJudgedAtTheHigherSaleValue(): void
    {
        $b = static fn (array $b): string => GeoConfidence::judge(
            self::locations([['US', 10000, 1000, 50000], ['B', ...$b]]),
            'roas',
            5.0,
            0.5
        )['rows']['B']['class'];
        self::assertSame('early', $b([300, 3, 3000]));
        self::assertSame('keep', $b([30, 9, 45]), 'nine small sales on little spend are not sure to miss');
        self::assertContains($b([300, 3, 30]), ['pull', 'exclude']);
        self::assertSame('exclude', $b([100, 0, 0]), 'ten targets of spend with no sale');
        self::assertSame('scale', $b([1000, 100, 10000]));
    }

    /**
     * On one or two sales in the whole account nothing is sure: no location
     * is scaled, pulled back or excluded, whatever its own figures.
     */
    public function testAYoungAccountHasEveryLocationEarly(): void
    {
        $cases = [
            'one sale' => [['A', 0.01, 1, 0], ['B', 100, 0, 0]],
            'two sales' => [['A', 0.10, 2, 0], ['B', 100, 0, 0]],
            'one short of the minimum' => [['A', 0.10, 2, 0], ['B', 1000, 0, 0], ['C', 70, 7, 0]],
        ];
        foreach ($cases as $what => $rows) {
            $got = GeoConfidence::judge(self::locations($rows), 'cpa', null, 0.5);
            foreach ($got['rows'] as $key => $row) {
                self::assertSame('early', $row['class'], "$what: $key");
                self::assertSame(0.0, $row['bid_adjustment'], "$what: $key");
                self::assertNotNull($row['chance_beats_target'], "$what: $key keeps its odds");
            }
            self::assertSame(GeoConfidence::MIN_ACCOUNT_SALES, $got['model']['min_account_sales']);
            $set = GeoConfidence::judge(self::locations($rows), 'cpa', 5.0, 0.5);
            $classes = array_column($set['rows'], 'class');
            self::assertSame([], array_diff($classes, ['early']), "$what, a target set");
        }
        $atMinimum = self::locations([['A', 0.10, 2, 0], ['B', 1000, 0, 0], ['C', 80, 8, 0]]);
        $got = GeoConfidence::judge($atMinimum, 'cpa', null, 0.5);
        self::assertContains($got['rows']['B']['class'], ['pull', 'exclude'], 'at the minimum, judged');
    }

    /**
     * An account whose locations spread widely fits the weakest prior (1
     * sale), and the ported model then calls 2 sales on $0.05 a sure winner
     * and no sale on one target's spend a pull back. judge() holds the prior
     * to MIN_PRIOR_SALES.
     */
    public function testADiverseAccountsPriorIsWorthAtLeastFiveSales(): void
    {
        $diverse = [];
        foreach ([30, 1, 20, 0, 15, 2, 10, 0, 25, 3] as $i => $sales) {
            $diverse[] = ["L$i", 100, $sales, 0];
        }
        $rate = 106 / 1000;
        $items = array_map(static fn (array $r): array => ['C' => (float) $r[2], 'E' => $r[1] * $rate], $diverse);
        $what = 'the weakest prior is the fitted one';
        self::assertSame(GeoConfidence::STRENGTH_MIN, GeoConfidence::strength($items), $what);

        $city = self::locations([...$diverse, ['City', 0.05, 2, 0]]);
        self::assertSame('scale', GeoConfidence::model($city, 'cpa', null, 0.5)['rows']['City']['class'], 'as ported');
        $got = GeoConfidence::judge($city, 'cpa', null, 0.5);
        self::assertSame(GeoConfidence::MIN_PRIOR_SALES, $got['model']['prior_sales']);
        self::assertNotSame('scale', $got['rows']['City']['class']);
        self::assertLessThan(GeoConfidence::SURE, $got['rows']['City']['chance_beats_target']);

        $zero = self::locations([...$diverse, ['Zero', 1000 / 106, 0, 0]]);
        self::assertSame('pull', GeoConfidence::model($zero, 'cpa', null, 0.5)['rows']['Zero']['class'], 'as ported');
        $what = 'no sale on one target of spend happens 37% of the time at the target';
        $class = GeoConfidence::judge($zero, 'cpa', null, 0.5)['rows']['Zero']['class'];
        self::assertNotContains($class, ['pull', 'exclude'], $what);
    }

    /**
     * Sales drawn at random (seeded) for locations whose true cost per sale
     * spreads by at most ±$spread around 10, each judged against the
     * account's own target: how many are called (scale, pull back or
     * exclude) and how many of those calls point the wrong way.
     *
     * @return array{locations: int, calls: int, wrong: int}
     */
    private static function calls(float $spread, int $count, int $seeds): array
    {
        $poisson = self::poisson(...);
        $out = ['locations' => 0, 'calls' => 0, 'wrong' => 0];
        for ($seed = 0; $seed < $seeds; $seed++) {
            mt_srand(1000 + $seed);
            $locations = $truth = [];
            for ($i = 0; $i < $count; $i++) {
                $cost = 10.0 * exp(mt_rand() / mt_getrandmax() * 8.0);
                $truth["L$i"] = 10.0 * exp($spread * (mt_rand() / mt_getrandmax() * 2.0 - 1.0));
                $sales = $poisson($cost / $truth["L$i"]);
                $locations[] = ['key' => "L$i", 'cost' => $cost, 'sales' => $sales, 'income' => 0.0];
            }
            $got = GeoConfidence::judge($locations, 'cpa', null, 0.5);
            $target = $got['model']['target'];
            foreach ($got['rows'] as $key => $row) {
                $out['locations']++;
                if (!in_array($row['class'], ['scale', 'pull', 'exclude'], true)) {
                    continue;
                }
                $out['calls']++;
                $right = $row['class'] === 'scale' ? $truth[$key] < $target : $truth[$key] > $target;
                $out['wrong'] += $right ? 0 : 1;
            }
        }

        return $out;
    }

    /** A Poisson draw from mt_rand, normal above a mean of 500. */
    private static function poisson(float $mean): float
    {
        if ($mean > 500.0) {
            $u = max(1e-300, mt_rand() / mt_getrandmax());
            $v = mt_rand() / mt_getrandmax();

            return max(0.0, round($mean + sqrt($mean) * sqrt(-2.0 * log($u)) * cos(2.0 * M_PI * $v)));
        }
        $floor = exp(-$mean);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= mt_rand() / mt_getrandmax();
        } while ($p > $floor);

        return (float) ($k - 1);
    }

    /**
     * judge() sizes every bid change at breakEvenChange(), rounded to 5%
     * and held to its limits: a location 50% ahead gets a third more, one
     * at two thirds of the target is cut by half.
     */
    public function testABidChangeStopsWhereTheNextUnitOfSpendBreaksEven(): void
    {
        self::assertEqualsWithDelta(1.0 / 3.0, GeoConfidence::breakEvenChange(1.5), 1e-12);
        self::assertEqualsWithDelta(-0.5, GeoConfidence::breakEvenChange(2.0 / 3.0), 1e-12);
        self::assertSame(0.0, GeoConfidence::breakEvenChange(1.0));
        $seen = ['scale' => 0, 'pull' => 0];
        foreach (self::accounts() as $name => [$locations, $metric]) {
            try {
                $judged = GeoConfidence::judge($locations, $metric, null, 0.5);
            } catch (GeoConfidenceException) {
                continue;
            }
            foreach ($judged['rows'] as $key => $row) {
                if (!isset($seen[$row['class']])) {
                    continue;
                }
                $seen[$row['class']]++;
                $change = round(GeoConfidence::breakEvenChange($row['performance']) * 20.0) / 20.0;
                $want = $row['class'] === 'scale'
                    ? max(GeoConfidence::MIN_CHANGE, min(0.5, $change))
                    : min(-GeoConfidence::MIN_CHANGE, max(-GeoConfidence::MAX_CUT, $change));
                self::assertEqualsWithDelta($want, $row['bid_adjustment'], 1e-9, "$name $key");
            }
        }
        self::assertGreaterThan(50, $seen['scale']);
        self::assertGreaterThan(50, $seen['pull']);
    }

    /**
     * Under roas a location's chance carries the doubt in its sale value:
     * with each sale worth an exponential draw around its location's
     * value (as often half or double as order values are), locations read
     * as 60% to 90% sure to beat the target do so about as often as they
     * read. Holding the value to a point, they read surer than they were.
     */
    public function testAReturnsChanceCarriesTheDoubtInItsSaleValue(): void
    {
        $read = $beat = 0.0;
        $n = 0;
        for ($seed = 0; $seed < 30; $seed++) {
            mt_srand(7000 + $seed);
            $locations = $roas = [];
            for ($i = 0; $i < 40; $i++) {
                $cost = 10.0 * exp(mt_rand() / mt_getrandmax() * 7.0);
                $cpa = 20.0 * exp(0.3 * (mt_rand() / mt_getrandmax() * 2.0 - 1.0));
                $value = 40.0 * exp(0.3 * (mt_rand() / mt_getrandmax() * 2.0 - 1.0));
                $sales = self::poisson($cost / $cpa);
                $income = 0.0;
                for ($k = 0; $k < $sales; $k++) {
                    $income -= $value * log(max(1e-12, mt_rand() / mt_getrandmax()));
                }
                $roas["L$i"] = $value / $cpa;
                $locations[] = ['key' => "L$i", 'cost' => $cost, 'sales' => $sales, 'income' => $income];
            }
            try {
                $judged = GeoConfidence::judge($locations, 'roas', 2.0, 0.5);
            } catch (GeoConfidenceException) {
                continue;
            }
            foreach ($judged['rows'] as $key => $row) {
                $chance = $row['chance_beats_target'];
                if ($row['class'] === 'early' || $chance < 0.6 || $chance > 0.9) {
                    continue;
                }
                $n++;
                $read += $chance;
                $beat += $roas[$key] > $judged['model']['target'] ? 1.0 : 0.0;
            }
        }
        self::assertGreaterThan(100, $n);
        self::assertLessThan(0.08, abs($read - $beat) / $n, "read as {$read} sure, beat {$beat} times, of $n");
    }

    /**
     * "80% sure" has to hold across many locations at once. Where the
     * locations are alike (no spread, or ±2%), almost none is called, where
     * enough are called to count, at most 1 in 5 points the wrong way, and a
     * spread that is real (±30%) is still called. Before the margin, 14% of
     * identical locations were told to move their bid 10%, half of them the
     * wrong way.
     */
    public function testSureCallsAreRightFourTimesInFiveAcrossManyLocations(): void
    {
        foreach ([0.0, 0.02] as $spread) {
            $got = self::calls($spread, 50, 20);
            self::assertLessThanOrEqual(
                0.01 * $got['locations'],
                $got['calls'],
                "spread ±$spread: {$got['calls']} of {$got['locations']} alike locations called"
            );
        }
        foreach ([0.05, 0.1, 0.3] as $spread) {
            $got = self::calls($spread, 50, 20);
            if ($got['calls'] >= 20) {
                self::assertLessThanOrEqual(
                    0.2 * $got['calls'],
                    $got['wrong'],
                    "spread ±$spread: {$got['wrong']} of {$got['calls']} calls the wrong way"
                );
            }
        }
        $real = self::calls(0.3, 50, 20);
        self::assertGreaterThanOrEqual(0.2 * $real['locations'], $real['calls'], 'a real spread is still called');
    }

    /**
     * One location that really differs among many alike keeps its call:
     * the prior is not let grow so strong that it shrinks the one away.
     */
    public function testOneLocationThatReallyDiffersIsStillCalled(): void
    {
        $cases = [
            'a third cheaper on 430 sales' => [7.0, 3000.0, 'scale'],
            'half as dear again on 67 sales' => [15.0, 1000.0, 'pull'],
        ];
        foreach ($cases as $what => [$cpa, $cost, $class]) {
            $called = 0;
            for ($seed = 0; $seed < 20; $seed++) {
                mt_srand(5000 + $seed);
                $locations = [];
                for ($i = 0; $i < 49; $i++) {
                    $c = 10.0 * exp(mt_rand() / mt_getrandmax() * 8.0);
                    $locations[] = ['key' => "L$i", 'cost' => $c, 'sales' => round($c / 10.0), 'income' => 0.0];
                }
                $locations[] = ['key' => 'X', 'cost' => $cost, 'sales' => round($cost / $cpa), 'income' => 0.0];
                $row = GeoConfidence::judge($locations, 'cpa', null, 0.5)['rows']['X'];
                $called += in_array($row['class'], $class === 'scale' ? ['scale'] : ['pull', 'exclude'], true) ? 1 : 0;
            }
            self::assertSame(20, $called, $what);
        }
    }

    /**
     * Random accounts, cpa and roas, each location moved as stop_at and
     * call_at say: spend to stop_at with no further sale and judge() pulls
     * it back (it may come sooner, never later); spend to call_at at its
     * pace and it is mostly called the way call_toward says, within a
     * quarter more spend, since the prior's strength is held.
     *
     * @return \Generator<string, array{0: list<array{key: string, cost: float, sales: float, income: float}>, 1: string}>
     */
    public static function accounts(): \Generator
    {
        mt_srand(11);
        for ($i = 0; $i < 400; $i++) {
            $locations = [];
            for ($j = 0, $n = mt_rand(3, 9); $j < $n; $j++) {
                $cost = (float) mt_rand(50, 20000);
                $sales = (float) max(0, round($cost / mt_rand(10, 200) * mt_rand(50, 150) / 100));
                // Every other account earns more than it spends; every other
                // cpa one records no income, so both targets are met: the
                // account's own and break-even.
                $income = $sales * mt_rand(30, 90) * ($i % 2 === 0 ? 1 : 4);
                $locations[] = ['key' => "L$j", 'cost' => $cost, 'sales' => $sales, 'income' => $i % 3 !== 0 && $i % 2 === 1 ? 0.0 : $income];
            }
            yield "account $i" => [$locations, $i % 3 === 0 ? 'roas' : 'cpa'];
        }
    }

    public function testATestBudgetSaysWhenALocationIsCalled(): void
    {
        $stops = $calls = $onTime = 0;
        foreach (self::accounts() as $name => [$locations, $metric]) {
            try {
                $judged = GeoConfidence::judge($locations, $metric, null, 0.5);
            } catch (GeoConfidenceException) {
                continue;
            }
            foreach ($locations as $i => $l) {
                $row = $judged['rows'][$l['key']];
                $open = in_array($row['class'], ['keep', 'early'], true);
                if (!$open) {
                    self::assertNull($row['stop_at'], "$name {$l['key']}: a called location has no test budget");
                    self::assertNull($row['call_at']);
                    continue;
                }
                $moved = static function (float $total, float $pace) use ($locations, $i, $l, $row, $metric): string {
                    $x = $total - $l['cost'];
                    $locations[$i]['cost'] = $total;
                    $locations[$i]['sales'] += $pace * $x;
                    $locations[$i]['income'] += $pace * $x * (float) ($row['sale_value'] ?? 0.0);

                    return GeoConfidence::judge($locations, $metric, null, 0.5)['rows'][$l['key']]['class'];
                };
                if ($row['stop_at'] !== null) {
                    $stops++;
                    self::assertGreaterThanOrEqual($l['cost'], $row['stop_at']);
                    $at = $l['cost'] + ($row['stop_at'] - $l['cost']) * 1.02 + 0.01;
                    self::assertContains($moved($at, 0.0), ['pull', 'exclude'], "$name {$l['key']}: pulled back by stop_at");
                }
                if ($row['call_at'] !== null) {
                    $calls++;
                    self::assertContains($row['call_toward'], ['scale', 'pull']);
                    $pace = $metric === 'cpa' ? 1.0 / $row['estimate'] : $row['estimate'] / $row['sale_value'];
                    $at = $l['cost'] + ($row['call_at'] - $l['cost']) * 1.25;
                    $want = $row['call_toward'] === 'scale' ? ['scale'] : ['pull', 'exclude'];
                    $onTime += in_array($moved($at, $pace), $want, true) ? 1 : 0;
                } else {
                    self::assertNull($row['call_toward']);
                }
            }
        }
        self::assertGreaterThan(250, $stops, 'the accounts reach stop_at');
        self::assertGreaterThan(25, $calls, 'the accounts reach call_at');
        self::assertGreaterThanOrEqual(0.85 * $calls, $onTime, "most calls land by a quarter more spend: $onTime of $calls");
    }

    /**
     * The spend on locations to pull back or exclude, priced at the winners'
     * pooled rate: what it bought, and what it would likely have bought,
     * with the range around it.
     */
    public function testTheMoneyHeadlinePricesTheLosersAtTheWinnersPace(): void
    {
        $got = GeoConfidence::judge(self::locations([
            ['US', 10000, 400, 20000], ['UK', 3000, 20, 1000], ['BR', 2000, 4, 200], ['DE', 4000, 160, 8000], ['FR', 3000, 60, 3000],
        ]), 'cpa', null, 0.5);
        $moved = $got['totals']['move_to_scale'];
        self::assertNotNull($moved);
        $losers = $winners = ['cost' => 0.0, 'sales' => 0.0];
        foreach (['US' => 10000, 'UK' => 3000, 'BR' => 2000, 'DE' => 4000, 'FR' => 3000] as $key => $cost) {
            $class = $got['rows'][$key]['class'];
            $sales = ['US' => 400, 'UK' => 20, 'BR' => 4, 'DE' => 160, 'FR' => 60][$key];
            if ($class === 'pull' || $class === 'exclude') {
                $losers['cost'] += $cost;
                $losers['sales'] += $sales;
            } elseif ($class === 'scale') {
                $winners['cost'] += $cost;
                $winners['sales'] += $sales;
            }
        }
        self::assertGreaterThan(0.0, $losers['cost'], 'the case has losers');
        self::assertGreaterThan(0.0, $winners['cost'], 'the case has winners');
        self::assertSame($losers['cost'], $moved['spend']);
        self::assertSame($losers['sales'], $moved['sales']);
        $a0 = $got['model']['prior_sales'];
        $rate = 644.0 / 22000.0;
        $want = ($winners['sales'] + $a0) / ($winners['cost'] + $a0 / $rate) * $losers['cost'];
        self::close($want, $moved['likely_sales'], 'likely sales at the pooled winners\' rate');
        self::assertLessThan($moved['likely_sales'], $moved['likely_sales_low']);
        self::assertGreaterThan($moved['likely_sales'], $moved['likely_sales_high']);
        self::assertGreaterThan($moved['sales'], $moved['likely_sales_low'], 'the move is worth sales');
        self::assertNull($moved['likely_income'], 'cpa prices no income');

        $roas = GeoConfidence::judge(self::locations([
            ['US', 10000, 400, 20000], ['UK', 3000, 20, 1000], ['DE', 4000, 160, 8000],
        ]), 'roas', null, 0.5)['totals']['move_to_scale'];
        if ($roas !== null) {
            self::assertGreaterThan(0.0, $roas['likely_income']);
            self::assertLessThan($roas['likely_income'], $roas['likely_income_low']);
        }

        $none = GeoConfidence::judge(self::locations([['US', 1000, 40, 0], ['UK', 1000, 40, 0]]), 'cpa', null, 0.5);
        self::assertNull($none['totals']['move_to_scale'], 'nothing to move');
    }

    /**
     * Sales still to come: a location whose cost is half its sales' age is
     * judged on half its cost, so a slow location is not pulled back for
     * sales that have not had time; arrived 1 everywhere is no change at all.
     */
    public function testSalesStillToComeAreNotReadAsMisses(): void
    {
        $rows = [['US', 4000, 200, 0], ['CA', 2000, 100, 0], ['UK', 2000, 60, 0], ['DE', 2000, 100, 0], ['FR', 2000, 100, 0]];
        $plain = GeoConfidence::judge(self::locations($rows), 'cpa', null, 0.5);
        $whole = array_map(static fn (array $l): array => $l + ['arrived' => 1.0], self::locations($rows));
        self::assertEquals($plain, GeoConfidence::judge($whole, 'cpa', null, 0.5), 'arrived 1 changes nothing');
        self::assertSame('pull', $plain['rows']['UK']['class'], 'the case: UK seen at 60 sales on 2000 reads as a miss');

        $late = self::locations($rows);
        $late[2]['arrived'] = 0.6; // UK's clicks are recent: 60% of their sales are in
        $got = GeoConfidence::judge($late, 'cpa', null, 0.5);
        $uk = $got['rows']['UK'];
        self::assertNotSame('pull', $uk['class'], 'UK at its pace so far is on target once its sales to come count');
        self::assertGreaterThan($plain['rows']['UK']['chance_beats_target'], $uk['chance_beats_target']);
        self::assertEqualsWithDelta(0.6, $uk['arrived'], 1e-12);
        $a0 = $got['model']['prior_sales'];
        $rate = 560.0 / (12000.0 - 800.0);
        $locRate = (60.0 + $a0) / (1200.0 + $a0 / $rate);
        self::close($locRate * 800.0, $uk['sales_to_come'], 'sales to come: its rate on the cost whose sales are not in');
        self::close(11200.0 / 560.0, $got['model']['account_cpa'], 'the account\'s own cost per sale counts what is in');
        self::close(11200.0 / 12000.0, $got['model']['arrived'], 'the account\'s share in, by cost');
        self::assertSame(1.0, $got['rows']['US']['arrived']);
        self::assertSame(0.0, $got['rows']['US']['sales_to_come']);

        $this->expectException(\InvalidArgumentException::class);
        GeoConfidence::judge([['key' => 'US', 'cost' => 10.0, 'sales' => 1.0, 'income' => 0.0, 'arrived' => 1.5]], 'cpa', null, 0.5);
    }

    /** The quantile inverts the gamma CDF the chances come from. */
    /**
     * Sales worth 50 and an account paying 20 a sale: a location paying 35
     * a sale earns 15 on each, so with no target set it is scaled, not
     * pulled back toward the account's average; one paying 60 a sale loses.
     */
    public function testWithIncomeAndNoTargetTheBarIsBreakEven(): void
    {
        $locations = [
            ['key' => 'A', 'cost' => 20000.0, 'sales' => 1500.0, 'income' => 75000.0],
            ['key' => 'B', 'cost' => 14000.0, 'sales' => 400.0, 'income' => 20000.0],
            ['key' => 'C', 'cost' => 6000.0, 'sales' => 100.0, 'income' => 5000.0],
        ];
        foreach (['cpa' => 50.0, 'roas' => 1.0] as $metric => $target) {
            $got = GeoConfidence::judge($locations, $metric, null, 0.5);
            self::assertSame('break_even', $got['model']['target_basis'], $metric);
            self::assertEqualsWithDelta($target, $got['model']['target'], 1e-9, $metric);
            self::assertSame('scale', $got['rows']['B']['class'], "$metric: B earns 15 on every sale");
            self::assertNotSame('scale', $got['rows']['C']['class'], "$metric: C loses 10 on every sale");
        }
        $none = array_map(static fn (array $l): array => ['income' => 0.0] + $l, $locations);
        $got = GeoConfidence::judge($none, 'cpa', null, 0.5);
        self::assertSame('account', $got['model']['target_basis'], 'with no income, the account\'s own cost per sale');
        self::assertEqualsWithDelta(40000.0 / 2000.0, $got['model']['target'], 1e-9);
    }

    /**
     * Cities of a country where a sale costs 30 are shrunk toward 30, not
     * toward the account's 20 that a cheaper country pulls down: a city
     * there with a lucky run is not scaled against a 20 target. Before, 14
     * of 800 such cities were; the cheaper country's cities lost no calls.
     */
    public function testACityIsShrunkTowardItsCountry(): void
    {
        $poisson = self::poisson(...);
        $scaled = ['US' => 0, 'IN' => 0];
        $cities = 0;
        for ($seed = 0; $seed < 40; $seed++) {
            mt_srand(300 + $seed);
            $locations = [];
            foreach (['US' => 10.0, 'IN' => 30.0] as $country => $cpa) {
                for ($i = 0; $i < 20; $i++) {
                    $cost = 20.0 * exp(mt_rand() / mt_getrandmax() * 6.0);
                    $locations[] = ['key' => "$country$i", 'cost' => $cost, 'sales' => $poisson($cost / $cpa),
                        'income' => 0.0, 'parent' => $country];
                }
            }
            $got = GeoConfidence::judge($locations, 'cpa', 20.0, 0.5);
            foreach ($got['rows'] as $key => $row) {
                $scaled[substr((string) $key, 0, 2)] += $row['class'] === 'scale' ? 1 : 0;
            }
            $cities += 20;
        }
        self::assertSame(0, $scaled['IN'], "IN cities scaled of $cities");
        self::assertGreaterThanOrEqual(0.95 * $cities, $scaled['US'], 'US cities scaled');
        self::assertSame('country', $got['model']['shrunk_toward'] ?? null);

        $flat = array_map(static fn (array $l): array => array_diff_key($l, ['parent' => 1]), $locations);
        self::assertSame('account', GeoConfidence::judge($flat, 'cpa', 20.0, 0.5)['model']['shrunk_toward']);
    }

    /**
     * Fifty alike locations whose daily rate wanders (a gamma factor of
     * variance 0.15 a day) over 30 days. Read as Poisson, 51 of 500 were
     * called; with the dispersion GeoInputs measures from the days, few
     * are, while a real ±30% spread is still called.
     */
    public function testSalesThatVaryMoreThanPoissonAreCalledLess(): void
    {
        foreach ([[0.0, 0.02], [0.3, null]] as [$spread, $most]) {
            $locations = $calls = 0;
            $phis = [];
            for ($seed = 0; $seed < 10; $seed++) {
                [$judged, $phi] = self::wandering(900 + $seed, 0.15, $spread);
                $phis[] = $phi;
                foreach ($judged['rows'] as $row) {
                    $locations++;
                    $calls += in_array($row['class'], ['scale', 'pull', 'exclude'], true) ? 1 : 0;
                }
            }
            self::assertGreaterThan(2.0, min($phis), "spread ±$spread: the wander is measured");
            if ($most !== null) {
                self::assertLessThanOrEqual($most * $locations, $calls, "spread ±$spread: $calls of $locations alike locations called");
            } else {
                self::assertGreaterThanOrEqual(0.1 * $locations, $calls, 'a real spread is still called');
            }
        }
        [, $phi] = self::wandering(900, 0.0, 0.0);
        self::assertLessThan(1.3, $phi, 'Poisson days read as Poisson');
    }

    /**
     * @return array{0: array<string, mixed>, 1: float} judge()'s answer and the dispersion it was given
     */
    private static function wandering(int $seed, float $kappa, float $spread): array
    {
        mt_srand($seed);
        $locations = $days = [];
        for ($i = 0; $i < 50; $i++) {
            $total = 10.0 * exp(mt_rand() / mt_getrandmax() * 8.0);
            $cpa = 10.0 * exp($spread * (mt_rand() / mt_getrandmax() * 2.0 - 1.0));
            $sales = 0.0;
            for ($d = 0; $d < 30; $d++) {
                $factor = $kappa > 0.0 ? self::gamma(1.0 / $kappa) * $kappa : 1.0;
                $n = self::poisson($total / 30.0 / $cpa * $factor);
                $sales += $n;
                $days["L$i"][] = ['exposure' => $total / 30.0, 'sales' => $n];
            }
            $locations[] = ['key' => "L$i", 'cost' => $total, 'sales' => $sales, 'income' => 0.0];
        }
        $phi = GeoInputs::dispersion($days)['dispersion'];

        return [GeoConfidence::judge($locations, 'cpa', 10.0, 0.5, $phi), $phi];
    }

    /** A gamma draw of shape $k and scale 1 (Marsaglia and Tsang). */
    private static function gamma(float $k): float
    {
        $u = static fn (): float => max(1e-300, mt_rand() / mt_getrandmax());
        $normal = static fn (): float => sqrt(-2.0 * log($u())) * cos(2.0 * M_PI * $u());
        if ($k < 1.0) {
            return self::gamma($k + 1.0) * $u() ** (1.0 / $k);
        }
        $d = $k - 1.0 / 3.0;
        $c = 1.0 / sqrt(9.0 * $d);
        while (true) {
            do {
                $x = $normal();
                $v = 1.0 + $c * $x;
            } while ($v <= 0.0);
            $v = $v ** 3;
            if (log($u()) < 0.5 * $x * $x + $d - $d * $v + $d * log($v)) {
                return $d * $v;
            }
        }
    }

    public function testRefusesADispersionBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GeoConfidence::judge([['key' => 'A', 'cost' => 100.0, 'sales' => 20.0, 'income' => 0.0]], 'cpa', null, 0.5, 0.9);
    }

    public function testQuantileInvertsTheDistribution(): void
    {
        foreach ([[0.1, 1.5, 20.0], [0.9, 40.0, 900.0], [0.5, 1.0, 1.0]] as [$p, $a, $b]) {
            $x = GeoConfidence::quantile($p, $a, $b);
            self::assertEqualsWithDelta($p, \Prosper202\Statistics\GammaPoisson::lowerRegularized($a, $x * $b), 1e-9);
        }
    }
}
