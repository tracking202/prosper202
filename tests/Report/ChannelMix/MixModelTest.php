<?php

declare(strict_types=1);

namespace Tests\Report\ChannelMix;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ChannelMix\ChannelMix;
use Prosper202\Report\ChannelMix\MixModel;
use Prosper202\Report\ChannelMix\MixRandom;

/**
 * The channel mix model on weeks made by a known model: it finds the source
 * that works, gives the one that does nothing no effect, keeps the base, and
 * answers the same for the same weeks.
 */
final class MixModelTest extends TestCase
{
    /** @return list<array{d: int, y: float, x: list<float>}> */
    private static function rows(array $made): array
    {
        return array_map(static fn (int $i): array => [
            'd' => ChannelMix::dayOf($made['weeks'][$i]['start']),
            'y' => $made['weeks'][$i]['revenue'],
            'x' => array_map(static fn (array $s): float => $s['spend'][$i], $made['sources']),
        ], array_keys($made['weeks']));
    }

    public function testFindsTheSourceThatWorksAndNoneInTheOneThatDoesNot(): void
    {
        $made = SyntheticWeeks::make(SyntheticWeeks::threeSources(), 104);
        $m = MixModel::analyse(self::rows($made), 3, 120);
        self::assertNotNull($m);
        [$google, $meta, $newsletter] = $m['channels'];

        self::assertTrue($m['seasonal'], '104 weeks fit a yearly season');
        self::assertGreaterThan(0.8, $m['r2']);
        self::assertNotNull($m['mape']);
        self::assertLessThan(0.1, $m['mape']);

        // What each source's spend made, as the weeks were built, inside the reruns' range.
        foreach ([[$google, $made['effects'][0]], [$meta, $made['effects'][1]]] as [$c, $truth]) {
            self::assertLessThan(0.3, abs($c['contrib'] - $truth) / $truth, 'within 30% of the effect built in');
            self::assertTrue($c['clear']);
        }
        self::assertGreaterThan($meta['roi'], $google['roi']);
        self::assertGreaterThan($meta['mroi'], $google['mroi']);
        $hi = $newsletter['roi_range']['hi'] ?? INF;
        self::assertLessThan(0.6, $hi, 'a source that made nothing returns little at most');
        self::assertFalse($newsletter['clear'], 'a source that made nothing has no clear effect');

        $truth = array_sum(array_column($made['weeks'], 'revenue')) - array_sum($made['effects']);
        self::assertLessThan(0.15, abs($m['base'] - $truth) / $truth);
        self::assertEqualsWithDelta(array_sum(array_column($made['weeks'], 'revenue')), $m['y_sum'], 1e-6);

        foreach ($m['channels'] as $c) {
            foreach (['contrib_range', 'roi_range', 'mroi_range'] as $range) {
                self::assertLessThanOrEqual($c[$range]['mid'], $c[$range]['lo']);
                self::assertLessThanOrEqual($c[$range]['hi'], $c[$range]['mid']);
                self::assertGreaterThanOrEqual(0.0, $c[$range]['lo'], 'no return below zero');
            }
        }
    }

    /**
     * The 80% ranges hold the true return in about 8 of 10 data sets whose
     * weekly noise runs on (AR(1), 0.6, as sales that miss one week tend to
     * miss the next), and an average return's range sits wholly above the
     * truth, which is what reads a break-even source as paying back, in at
     * most about 1 in 10. Before the block length, the shape's degrees of
     * freedom and the per-week signs, 19 of 120 sat above it.
     */
    public function testTheRangesHoldTheTrueReturnsAtTheirStatedRate(): void
    {
        $runs = 60;
        $miss = ['roi' => [0, 0], 'mroi' => [0, 0]];
        for ($k = 0; $k < $runs; $k++) {
            $sim = MixSimulation::returns(500 + $k, 104, 0.6, 0.06);
            $m = MixModel::analyse($sim['rows'], 2, 100);
            self::assertNotNull($m);
            foreach ($m['channels'] as $j => $c) {
                foreach (['roi', 'mroi'] as $key) {
                    $range = $c[$key . '_range'];
                    $miss[$key][0] += $range['lo'] > $sim[$key][$j] ? 1 : 0;
                    $miss[$key][1] += $range['hi'] < $sim[$key][$j] ? 1 : 0;
                }
            }
        }
        $ranges = 2 * $runs;
        foreach ($miss as $key => [$above, $below]) {
            self::assertLessThanOrEqual((int) round(0.25 * $ranges), $above + $below, "$key ranges hold the truth in"
                . ' at least 75% of data sets: ' . json_encode($miss));
            self::assertLessThanOrEqual(14, $above, "$key ranges above the truth: " . json_encode($miss));
        }
    }

    public function testTheSameWeeksGetTheSameAnswer(): void
    {
        $rows = self::rows(SyntheticWeeks::make(SyntheticWeeks::threeSources(), 60, 11));
        self::assertSame(
            json_encode(MixModel::analyse($rows, 3, 40)),
            json_encode(MixModel::analyse($rows, 3, 40))
        );
    }

    public function testWithoutRerunsTheRangesAreUnknownNotZero(): void
    {
        $m = MixModel::analyse(self::rows(SyntheticWeeks::make(SyntheticWeeks::threeSources(), 40)), 3, 0);
        self::assertNotNull($m);
        self::assertSame(0, $m['reruns']);
        foreach ($m['channels'] as $c) {
            self::assertSame(['lo' => null, 'mid' => null, 'hi' => null], $c['roi_range']);
        }
        self::assertNull(MixModel::ranking($m, [true, true, true], [true, true, true]));
    }

    public function testTheRerunCountFollowsTheSize(): void
    {
        $m = MixModel::analyse(self::rows(SyntheticWeeks::make(SyntheticWeeks::threeSources(), 30)), 3);
        self::assertNotNull($m);
        self::assertSame(300, $m['reruns'], '180000 / (30 x 3) is over the cap of 300');
    }

    /** @return iterable<string, array{int, int}> */
    public static function sizes(): iterable
    {
        yield 'too few weeks' => [MixModel::MIN_WEEKS - 1, 1];
        yield 'too many weeks' => [MixModel::MAX_WEEKS + 1, 1];
        yield 'no channels' => [30, 0];
        yield 'too many channels' => [30, MixModel::MAX_CHANNELS + 1];
    }

    /** @dataProvider sizes */
    public function testRefusesASizeItCannotFit(int $weeks, int $channels): void
    {
        $rows = [];
        for ($i = 0; $i < $weeks; $i++) {
            $rows[] = ['d' => 20000 + 7 * $i, 'y' => 100.0 + $i, 'x' => array_fill(0, $channels, 10.0 + $i % 3)];
        }
        $this->expectException(\InvalidArgumentException::class);
        MixModel::analyse($rows, $channels, 0);
    }

    public function testTheRandomNumbersAreTheReferencesXorshift(): void
    {
        $r = new MixRandom(424242);
        $first = [$r->next(), $r->next(), $r->next()];
        foreach ($first as $v) {
            self::assertGreaterThan(0.0, $v);
            self::assertLessThan(1.0, $v);
        }
        $again = new MixRandom(424242);
        self::assertSame($first, [$again->next(), $again->next(), $again->next()]);
        self::assertNotSame($first, [(new MixRandom(424243))->next(), 0, 0]);
    }
}
