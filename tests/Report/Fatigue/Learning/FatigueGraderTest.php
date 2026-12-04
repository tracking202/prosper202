<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\Learning\FatigueGrader;

final class FatigueGraderTest extends TestCase
{
    public function testAHindsightReadGradesTheReadFourteenDaysBefore(): void
    {
        // Days 1-60 read flat; days 45 on read as falling for sure: days 31 on are graded "fell".
        $replay = self::replay(60, static fn (int $d): array => $d >= 45 ? [0.99, -0.2] : [0.5, 0.0]);
        $grade = FatigueGrader::grade($replay);
        self::assertSame(46, $grade['graded_days']); // days 1-46 have a read 14 days later
        self::assertSame(46, $grade['last_graded']);
        $fell = array_map(static fn (array $o): bool => $o[2], $grade['onsets']);
        self::assertSame(array_fill(0, 30, false), array_slice($fell, 0, 30));
        self::assertSame(array_fill(0, 16, true), array_slice($fell, 30));
    }

    public function testAFlagNeedsTwoDaysAndCountsOnceAtItsStepAndLooser(): void
    {
        // Steady throughout (graded by a flat hindsight, so the flagged reads grade nothing themselves);
        // days 30 and 31 pass the default bar (0.93, -7%) but not step 2's (0.95, -10%).
        $flat = self::replay(80, static fn (int $d): array => [0.5, 0.0]);
        $replay = self::replay(80, static fn (int $d): array => in_array($d, [30, 31], true) ? [0.94, -0.08] : [0.5, 0.0]);
        $grade = FatigueGrader::grade($replay, $flat);
        self::assertSame(0, FatigueGrader::at($grade, 2)['false_alarms']);
        $at3 = FatigueGrader::at($grade, 3);
        self::assertSame(1, $at3['false_alarms']);
        self::assertSame(1, $at3['flags']);
        self::assertSame(0, $at3['flags_right']);
        self::assertSame(1, FatigueGrader::at($grade, 7)['false_alarms']);

        $once = self::replay(80, static fn (int $d): array => $d === 30 ? [0.99, -0.3] : [0.5, 0.0]);
        self::assertSame(0, FatigueGrader::at(FatigueGrader::grade($once, $flat), 7)['false_alarms'], 'one day alone is no flag');

        $run = self::replay(80, static fn (int $d): array => $d >= 30 && $d <= 34 ? [0.94, -0.08] : [0.5, 0.0]);
        self::assertSame(1, FatigueGrader::at(FatigueGrader::grade($run, $flat), 3)['flags'], 'a run of flagged days is one flag');
    }

    public function testUnitsAreTwentyEightDayBlocksAndAShortOneIsNotCounted(): void
    {
        // 80 days: graded 1-66; blocks counted back from 66 are 39-66, 11-38 and 1-10 (10 days: counted).
        $grade = FatigueGrader::grade(self::replay(80, static fn (int $d): array => [0.5, 0.0]));
        self::assertCount(3, $grade['steady']);
        $short = FatigueGrader::grade(self::replay(20, static fn (int $d): array => [0.5, 0.0], 1));
        self::assertSame([], $short['steady'], '6 graded days are no unit');
    }

    public function testAnotherReplayCanSupplyTheHindsight(): void
    {
        $flat = self::replay(60, static fn (int $d): array => [0.5, 0.0]);
        $falling = self::replay(60, static fn (int $d): array => [0.99, -0.2]);
        $own = FatigueGrader::grade($falling);
        $judged = FatigueGrader::grade($falling, $flat);
        self::assertSame([], $own['steady']);
        self::assertCount(2, $judged['steady'], 'graded by the flat replay, every unit is steady');
        self::assertSame(2, FatigueGrader::at($judged, 0)['false_alarms']);
    }

    public function testStepIsTheStrictestBarAReadPasses(): void
    {
        $read = static fn (float $p, float $w): array => [$p, $w, 0.0, 0.01, 10.0, -1.0, 1.0, 1.0, 0.02, 1.0, 9.0, 0.01];
        self::assertSame(0, FatigueGrader::step($read(0.995, -0.2)));
        self::assertSame(3, FatigueGrader::step($read(0.93, -0.07)));
        self::assertSame(7, FatigueGrader::step($read(0.8, -0.03)));
        self::assertSame(8, FatigueGrader::step($read(0.99, -0.02)), 'sure, but too slow for any step');
        self::assertSame(8, FatigueGrader::step(null));
    }

    /**
     * @param callable(int): array{0: float, 1: float} $read
     */
    private static function replay(int $days, callable $read, int $from = 1): array
    {
        $out = [];
        for ($d = $from; $d <= $days; $d++) {
            [$p, $w] = $read($d);
            $out[$d] = ['ad' => [$p, $w, 0.0, 0.01, 10.0, -1.0, 1000.0, 1000.0, 0.02, 1.5, 20.0, 0.01]];
        }

        return ['days' => $out, 'from' => $from, 'to' => $days, 'ad_reads' => $days - $from + 1, 'cut' => false];
    }
}
