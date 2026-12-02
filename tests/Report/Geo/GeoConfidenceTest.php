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
            $got = GeoConfidence::judge(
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
        GeoConfidence::judge([['key' => 'a', 'cost' => -1.0, 'sales' => 3.0, 'income' => 0.0]], 'cpa', null, 0.5);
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
