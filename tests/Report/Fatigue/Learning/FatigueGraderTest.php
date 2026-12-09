<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\FatigueModel;
use Prosper202\Report\Fatigue\Learning\FatigueGrader;
use Prosper202\Report\Fatigue\Learning\FatigueOutcomes;

final class FatigueGraderTest extends TestCase
{
    public function testEachReadIsGradedByItsDaysLabelAndUnclearDaysByNothing(): void
    {
        // Days 1-60 replayed; labels to day 46 (60 - 14): fell from 31, unclear on 10-12, none on 20.
        $replay = self::replay(60, static fn (int $d): array => [0.5, 0.0]);
        $labels = self::labels(46, static fn (int $d): ?string => match (true) {
            $d === 20 => null,
            $d >= 10 && $d <= 12 => FatigueOutcomes::UNCLEAR,
            $d >= 31 => FatigueOutcomes::FELL,
            default => FatigueOutcomes::STEADY,
        });
        $grade = FatigueGrader::grade($replay, $labels);
        self::assertSame(42, $grade['graded_days']);
        self::assertSame(4, $grade['unclear_days']);
        self::assertSame(46, $grade['last_graded']);
        $fell = array_map(static fn (array $o): bool => $o[2], $grade['onsets']);
        self::assertSame(26, count(array_filter($fell, static fn (bool $f): bool => !$f)));
        self::assertSame(16, count(array_filter($fell)));
    }

    public function testAFlagNeedsTwoDaysAndCountsOnceAtItsStepAndLooser(): void
    {
        // Steady throughout; days 30 and 31 pass step 4 (0.93, -7%) but not step 3 (0.95, -7%).
        $steady = self::labels(66, static fn (int $d): string => FatigueOutcomes::STEADY);
        $replay = self::replay(80, static fn (int $d): array => in_array($d, [30, 31], true) ? [0.94, -0.08] : [0.5, 0.0]);
        $grade = FatigueGrader::grade($replay, $steady);
        self::assertSame(0, FatigueGrader::at($grade, 3)['false_alarms']);
        $at4 = FatigueGrader::at($grade, 4);
        self::assertSame(1, $at4['false_alarms']);
        self::assertSame(1, $at4['flags']);
        self::assertSame(0, $at4['flags_right']);
        self::assertSame(1, FatigueGrader::at($grade, 8)['false_alarms']);

        $once = self::replay(80, static fn (int $d): array => $d === 30 ? [0.99, -0.3] : [0.5, 0.0]);
        self::assertSame(0, FatigueGrader::at(FatigueGrader::grade($once, $steady), 8)['false_alarms'], 'one day alone is no flag');

        $run = self::replay(80, static fn (int $d): array => $d >= 30 && $d <= 34 ? [0.94, -0.08] : [0.5, 0.0]);
        self::assertSame(1, FatigueGrader::at(FatigueGrader::grade($run, $steady), 4)['flags'], 'a run of flagged days is one flag');
    }

    public function testEachUnitIsRecordedAtAStepForPairingTwoReplays(): void
    {
        // Labels to day 66: blocks 39-66 (fell from 50), 11-38 (steady, flagged on 30-31 at step 4) and 1-10.
        $labels = self::labels(66, static fn (int $d): string => $d >= 50 ? FatigueOutcomes::FELL : FatigueOutcomes::STEADY);
        $replay = self::replay(80, static fn (int $d): array => match (true) {
            in_array($d, [30, 31], true) => [0.94, -0.08],
            $d >= 52 && $d <= 53 => [0.99, -0.2],
            default => [0.5, 0.0],
        });
        $grade = FatigueGrader::grade($replay, $labels);
        $at4 = FatigueGrader::unitsAt($grade, 4);
        self::assertSame(['type' => 'fell', 'hit' => 1, 'flags' => 1, 'right' => 1], $at4["ad\0" . 0]);
        self::assertSame(['type' => 'steady', 'hit' => 1, 'flags' => 1, 'right' => 0], $at4["ad\0" . 1]);
        self::assertSame(['type' => 'steady', 'hit' => 0, 'flags' => 0, 'right' => 0], $at4["ad\0" . 2]);
        $at3 = FatigueGrader::unitsAt($grade, 3);
        self::assertSame(['type' => 'steady', 'hit' => 0, 'flags' => 0, 'right' => 0], $at3["ad\0" . 1]);
        self::assertSame(1, $at3["ad\0" . 0]['hit']);
        // The units' sums are the record at() gives.
        foreach ([0, 3, 4, 8] as $step) {
            $units = FatigueGrader::unitsAt($grade, $step);
            $at = FatigueGrader::at($grade, $step);
            $sum = static fn (string $type, string $k): int => array_sum(array_map(
                static fn (array $u): int => $u['type'] === $type ? $u[$k] : 0,
                $units
            ));
            self::assertSame($at['false_alarms'], $sum('steady', 'hit'), "step $step");
            self::assertSame($at['caught'], $sum('fell', 'hit'), "step $step");
            self::assertSame($at['flags'], array_sum(array_column($units, 'flags')), "step $step");
            self::assertSame($at['flags_right'], array_sum(array_column($units, 'right')), "step $step");
        }
    }

    public function testUnitsAreTwentyEightDayBlocksAndAShortOneIsNotCounted(): void
    {
        // 80 days: labelled 1-66; blocks counted back from 66 are 39-66, 11-38 and 1-10 (10 days: counted).
        $steady = static fn (int $d): string => FatigueOutcomes::STEADY;
        $grade = FatigueGrader::grade(self::replay(80, static fn (int $d): array => [0.5, 0.0]), self::labels(66, $steady));
        self::assertCount(3, $grade['steady']);
        $short = FatigueGrader::grade(self::replay(20, static fn (int $d): array => [0.5, 0.0], 1), self::labels(6, $steady));
        self::assertSame([], $short['steady'], '6 graded days are no unit');
        // A block whose steady days are under 7 (the rest unclear) is no steady unit either.
        $thin = self::labels(66, static fn (int $d): string => $d >= 39 && $d <= 60 ? FatigueOutcomes::UNCLEAR : FatigueOutcomes::STEADY);
        self::assertCount(2, FatigueGrader::grade(self::replay(80, static fn (int $d): array => [0.5, 0.0]), $thin)['steady']);
    }

    public function testAFallIsCaughtByAFlagWithinAWeekOfItsFirstDay(): void
    {
        // The unit 39-66 falls from day 50; a flag on days 41-42 (8 days before) misses, one on 43-44 catches.
        $labels = self::labels(66, static fn (int $d): string => $d >= 50 ? FatigueOutcomes::FELL : FatigueOutcomes::STEADY);
        $early = self::replay(80, static fn (int $d): array => in_array($d, [41, 42], true) ? [0.99, -0.2] : [0.5, 0.0]);
        $grade = FatigueGrader::grade($early, $labels);
        self::assertSame(1, FatigueGrader::at($grade, 8)['fell_units']);
        self::assertSame(0, FatigueGrader::at($grade, 8)['caught']);
        $inTime = self::replay(80, static fn (int $d): array => in_array($d, [42, 43], true) ? [0.99, -0.2] : [0.5, 0.0]);
        self::assertSame(1, FatigueGrader::at(FatigueGrader::grade($inTime, $labels), 0)['caught']);
    }

    public function testThePathRunsStrictToLooseThroughTheModelsOwnBar(): void
    {
        self::assertSame(
            [FatigueModel::OWN_FALL_CHANCE, FatigueModel::OWN_FALL_WEEK],
            FatigueGrader::PATH[FatigueGrader::DEFAULT_STEP]
        );
        for ($i = 1; $i < count(FatigueGrader::PATH); $i++) {
            [$c0, $w0] = FatigueGrader::PATH[$i - 1];
            [$c1, $w1] = FatigueGrader::PATH[$i];
            self::assertTrue(
                $c1 <= $c0 && $w1 >= $w0 && [$c1, $w1] !== [$c0, $w0],
                "step $i flags all step " . ($i - 1) . ' does'
            );
        }
    }

    public function testStepIsTheStrictestBarAReadPasses(): void
    {
        $read = static fn (float $p, float $w): array => [$p, $w, 0.0, 0.01, 10.0, -1.0, 1.0, 1.0, 0.02, 1.0, 9.0, 0.01];
        self::assertSame(0, FatigueGrader::step($read(0.995, -0.2)));
        self::assertSame(2, FatigueGrader::step($read(0.97, -0.07)));
        self::assertSame(4, FatigueGrader::step($read(0.93, -0.07)));
        self::assertSame(8, FatigueGrader::step($read(0.8, -0.03)));
        self::assertSame(9, FatigueGrader::step($read(0.99, -0.02)), 'sure, but too slow for any step');
        self::assertSame(9, FatigueGrader::step(null));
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

    /**
     * The ad's label on days 1 to $last (null: none).
     *
     * @param callable(int): ?string $label
     * @return array<int, array<string, string>>
     */
    private static function labels(int $last, callable $label): array
    {
        $out = [];
        for ($d = 1; $d <= $last; $d++) {
            $l = $label($d);
            if ($l !== null) {
                $out[$d] = ['ad' => $l];
            }
        }

        return $out;
    }
}
