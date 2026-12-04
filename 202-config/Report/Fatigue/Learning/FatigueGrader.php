<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * Grades a replay (FatigueReplay) against what then happened, without any
 * truth but the account's own later days: an ad's read on day d is graded by
 * the model's read of the same ad 14 days later (hindsight), whose 28-day
 * window holds the 14 days before d and the 14 after it. An ad is graded
 * "fell" when that later read is at least 90% sure its own rate fell by
 * 3.5% a week or more (and "fell 10%" at 10% a week); otherwise "did not
 * fall". A day with no later read (the ad stopped, or the span ends within
 * 14 days) is not graded.
 *
 * The bar an own fall must pass is chosen on a path from strict to loose
 * (PATH); each read is recorded by the strictest step its fall passes, so
 * one pass over the replay answers every step at once (a looser step flags
 * everything a stricter one does). A flag on day d needs that day's read
 * and the day before's, as analyze() does.
 *
 * False alarms are counted on units, each an ad's 28-day block of graded
 * days (counted back from the last graded day), so units are close to
 * independent: a unit is steady when none of its graded days fell and it has
 * at least 7, and it is a false alarm at a step when the ad was flagged at
 * that step on one of them.
 */
final class FatigueGrader
{
    /** Days after a read that grade it. */
    public const int HINDSIGHT = 14;

    /** Days in a unit. */
    public const int BLOCK = 28;

    /** Graded days a steady unit needs. */
    public const int UNIT_DAYS = 7;

    /** The hindsight read's bar for "fell". */
    public const float FELL_CHANCE = 0.9;
    public const float FELL_WEEK = -0.035;
    public const float FELL10_WEEK = -0.10;

    /** The bar's steps, strict to loose: [chance, week]. DEFAULT_STEP is FatigueModel's own. */
    public const array PATH = [
        [0.99, -0.15], [0.97, -0.12], [0.95, -0.10], [0.93, -0.07],
        [0.90, -0.06], [0.87, -0.05], [0.84, -0.04], [0.80, -0.03],
    ];

    public const int DEFAULT_STEP = 3;

    private function __construct()
    {
    }

    /**
     * @param array{days: array<int, array<string, list<float>>>, from: int, to: int} $replay
     * @param ?array{days: array<int, array<string, list<float>>>} $hindsight the replay whose later reads grade
     *   (another made with a different prior is graded against the same hindsight); null: $replay's own
     * @return array{steady: list<int>, fell10: list<int>, onsets: list<array{0: int, 1: int, 2: bool}>,
     *   graded_days: int, last_graded: ?int}
     *   steady: each steady unit's loosest-to-flag step (count(PATH) for never flagged);
     *   fell10: each unit that fell 10% a week, the strictest step that flagged it within a week of it;
     *   onsets: each graded day's [its step, the day before's step, fell]
     */
    public static function grade(array $replay, ?array $hindsight = null): array
    {
        $days = $replay['days'];
        $later = ($hindsight ?? $replay)['days'];
        $never = count(self::PATH);
        $lastGraded = $replay['to'] - self::HINDSIGHT;
        $units = [];
        $onsets = [];
        $graded = 0;
        foreach ($days as $d => $reads) {
            if ($d > $lastGraded) {
                break;
            }
            foreach ($reads as $name => $read) {
                $then = $later[$d + self::HINDSIGHT][$name] ?? null;
                if ($then === null) {
                    continue;
                }
                $graded++;
                $fell = $then[FatigueReplay::P] >= self::FELL_CHANCE && $then[FatigueReplay::W] <= self::FELL_WEEK;
                $fell10 = $fell && $then[FatigueReplay::W] <= self::FELL10_WEEK;
                $before = $days[$d - 1][$name] ?? null;
                $stepToday = self::step($read);
                $stepBefore = $before === null ? $never : self::step($before);
                $flag = max($stepToday, $stepBefore);
                $prevFlag = $before === null ? $never : max($stepBefore, self::step($days[$d - 2][$name] ?? null));
                $onsets[] = [$flag, $prevFlag, $fell];
                $key = $name . "\0" . intdiv($lastGraded - $d, self::BLOCK);
                $units[$key][] = [$d, $flag, $fell, $fell10];
            }
        }
        $steady = [];
        $fell10 = [];
        foreach ($units as $rows) {
            $anyFell = false;
            $firstFell10 = null;
            foreach ($rows as [$d, , $fell, $f10]) {
                $anyFell = $anyFell || $fell;
                if ($f10 && $firstFell10 === null) {
                    $firstFell10 = $d;
                }
            }
            if (!$anyFell && count($rows) >= self::UNIT_DAYS) {
                $min = $never;
                foreach ($rows as [, $flag]) {
                    $min = min($min, $flag);
                }
                $steady[] = $min;
            }
            if ($firstFell10 !== null) {
                $min = $never;
                foreach ($rows as [$d, $flag]) {
                    if (abs($d - $firstFell10) <= 7) {
                        $min = min($min, $flag);
                    }
                }
                $fell10[] = $min;
            }
        }

        return [
            'steady' => $steady, 'fell10' => $fell10, 'onsets' => $onsets, 'graded_days' => $graded,
            'last_graded' => $graded > 0 ? $lastGraded : null,
        ];
    }

    /**
     * The track record at one step: steady units flagged, units that fell
     * 10% caught, flags raised and right.
     *
     * @param array{steady: list<int>, fell10: list<int>, onsets: list<array{0: int, 1: int, 2: bool}>} $grade
     * @return array{steady_units: int, false_alarms: int, fell_units: int, caught: int, flags: int, flags_right: int}
     */
    public static function at(array $grade, int $step): array
    {
        $fa = count(array_filter($grade['steady'], static fn (int $s): bool => $s <= $step));
        $caught = count(array_filter($grade['fell10'], static fn (int $s): bool => $s <= $step));
        $flags = 0;
        $right = 0;
        foreach ($grade['onsets'] as [$flag, $prev, $fell]) {
            if ($flag <= $step && $prev > $step) {
                $flags++;
                $right += $fell ? 1 : 0;
            }
        }

        return [
            'steady_units' => count($grade['steady']), 'false_alarms' => $fa,
            'fell_units' => count($grade['fell10']), 'caught' => $caught,
            'flags' => $flags, 'flags_right' => $right,
        ];
    }

    /**
     * The strictest step a read's own fall passes, count(PATH) for none.
     *
     * @param ?list<float> $read
     */
    public static function step(?array $read): int
    {
        if ($read === null) {
            return count(self::PATH);
        }
        foreach (self::PATH as $i => [$chance, $week]) {
            if ($read[FatigueReplay::P] >= $chance && $read[FatigueReplay::W] <= $week) {
                return $i;
            }
        }

        return count(self::PATH);
    }
}
