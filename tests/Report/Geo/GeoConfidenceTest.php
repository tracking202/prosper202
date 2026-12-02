<?php

declare(strict_types=1);

namespace Tests\Report\Geo;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Geo\GeoConfidence;
use Prosper202\Report\Geo\GeoConfidenceException;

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
        foreach (['cpa' => 10.0, 'roas' => 5.0] as $metric => $target) {
            $got = GeoConfidence::judge($locations, $metric, null, 0.5);
            $what = "$metric: the target is the paid location's own";
            self::assertEqualsWithDelta($target, $got['model']['target'], 1e-9, $what);
            foreach (['MX', 'CA'] as $key) {
                $row = $got['rows'][$key];
                self::assertSame('early', $row['class'], "$metric $key");
                self::assertSame(0.0, $row['bid_adjustment'], "$metric $key");
                self::assertNull($row['chance_beats_target'], "$metric $key");
                self::assertNull($row['estimate'], "$metric $key");
                self::assertNull($row['seen'], "$metric $key");
            }
            $what = "$metric: the only paid location is at its own target";
            self::assertSame('keep', $got['rows']['US']['class'], $what);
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
            ['key' => 'GB', 'cost' => 300.0, 'sales' => 1.0, 'income' => -20.0],
        ];
        $asNone = [$locations[0], ['income' => 0.0] + $locations[1]];

        $roas = GeoConfidence::judge($locations, 'roas', null, 0.5);
        $none = GeoConfidence::judge($asNone, 'roas', null, 0.5);
        self::assertSame($none['rows']['GB']['class'], $roas['rows']['GB']['class']);
        self::assertContains($roas['rows']['GB']['class'], ['pull', 'exclude']);
        self::assertEqualsWithDelta(-20.0 / 300.0, $roas['rows']['GB']['seen'], 1e-12);
        self::assertSame($none['rows']['GB']['chance_beats_target'], $roas['rows']['GB']['chance_beats_target']);

        self::assertEquals(
            GeoConfidence::judge($asNone, 'cpa', null, 0.5),
            GeoConfidence::judge($locations, 'cpa', null, 0.5)
        );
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

    /** The quantile inverts the gamma CDF the chances come from. */
    public function testQuantileInvertsTheDistribution(): void
    {
        foreach ([[0.1, 1.5, 20.0], [0.9, 40.0, 900.0], [0.5, 1.0, 1.0]] as [$p, $a, $b]) {
            $x = GeoConfidence::quantile($p, $a, $b);
            self::assertEqualsWithDelta($p, \Prosper202\Statistics\GammaPoisson::lowerRegularized($a, $x * $b), 1e-9);
        }
    }
}
