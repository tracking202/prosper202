<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * Grades a replay (FatigueReplay) against what then happened to each ad
 * (FatigueOutcomes): a read on day d is graded by the label of the ad's day
 * d, fell or steady, from its own counts over the 14 days after d against
 * the 14 up to d. A day labelled unclear (too little data to say either
 * way) or with no label (the ad stopped, or the span ends within 14 days)
 * is counted and graded as neither.
 *
 * The bar an own fall must pass is chosen on a path from strict to loose
 * (PATH); each read is recorded by the strictest step its fall passes, so
 * one pass over the replay answers every step at once (a looser step flags
 * everything a stricter one does). A flag on day d needs that day's read
 * and the day before's, as analyze() does.
 *
 * False alarms are counted on units, each an ad's 28-day block of replayed
 * days (counted back from the last labelled day), so units are close to
 * independent: a unit is steady when none of its days fell and at least 7
 * are steady, and it is a false alarm at a step when the ad was flagged at
 * that step on one of its days. A unit with a day that fell is caught at a
 * step when the ad was flagged at it within 7 days of its first such day.
 */
final class FatigueGrader
{
    /** Days in a unit. */
    public const int BLOCK = 28;

    /** Steady days a steady unit needs. */
    public const int UNIT_DAYS = 7;

    /** Days either side of a unit's first fall a flag catches it in. */
    public const int CATCH_DAYS = 7;

    /** The bar's steps, strict to loose: [chance, week]. DEFAULT_STEP is FatigueModel's own. */
    public const array PATH = [
        [0.99, -0.15], [0.98, -0.10], [0.97, -0.07], [0.95, -0.07], [0.93, -0.07],
        [0.90, -0.06], [0.87, -0.05], [0.84, -0.04], [0.80, -0.03],
    ];

    public const int DEFAULT_STEP = 2;

    private function __construct()
    {
    }

    /**
     * @param array{days: array<int, array<string, list<float>>>, from: int, to: int} $replay
     * @param array<int, array<string, string>> $labels FatigueOutcomes::label()'s, by day and ad
     * @return array{steady: list<int>, fell: list<int>, onsets: list<array{0: int, 1: int, 2: bool}>,
     *   graded_days: int, unclear_days: int, last_graded: ?int,
     *   units: array<string, array{type: string, step: int, onsets: list<array{0: int, 1: int, 2: bool}>}>}
     *   steady: each steady unit's loosest-to-flag step (count(PATH) for never flagged);
     *   fell: each unit with a day that fell, the strictest step that flagged it within CATCH_DAYS of it;
     *   onsets: each graded day's [its step, the day before's step, fell];
     *   units: the same by unit (type steady, fell, or none for a unit that is neither), for pairing two
     *   replays graded on the same labels (FatiguePairedGate)
     */
    public static function grade(array $replay, array $labels): array
    {
        $days = $replay['days'];
        $never = count(self::PATH);
        $lastGraded = $replay['to'] - FatigueOutcomes::WINDOW;
        $units = [];
        $onsets = [];
        $unitOnsets = [];
        $graded = 0;
        $unclear = 0;
        foreach ($days as $d => $reads) {
            if ($d > $lastGraded) {
                break;
            }
            foreach ($reads as $name => $read) {
                $label = $labels[$d][$name] ?? null;
                $before = $days[$d - 1][$name] ?? null;
                $stepBefore = $before === null ? $never : self::step($before);
                $flag = max(self::step($read), $stepBefore);
                $key = $name . "\0" . intdiv($lastGraded - $d, self::BLOCK);
                $units[$key][] = [$d, $flag, $label];
                if ($label !== FatigueOutcomes::FELL && $label !== FatigueOutcomes::STEADY) {
                    $unclear++;
                    continue;
                }
                $graded++;
                $prevFlag = $before === null ? $never : max($stepBefore, self::step($days[$d - 2][$name] ?? null));
                $onset = [$flag, $prevFlag, $label === FatigueOutcomes::FELL];
                $onsets[] = $onset;
                $unitOnsets[$key][] = $onset;
            }
        }
        $steady = [];
        $fell = [];
        $byUnit = [];
        foreach ($units as $key => $rows) {
            $byUnit[$key] = ['type' => 'none', 'step' => $never, 'onsets' => $unitOnsets[$key] ?? []];
            $firstFell = null;
            $steadyDays = 0;
            $min = $never;
            foreach ($rows as [$d, $flag, $label]) {
                if ($label === FatigueOutcomes::FELL) {
                    $firstFell ??= $d;
                }
                $steadyDays += $label === FatigueOutcomes::STEADY ? 1 : 0;
                $min = min($min, $flag);
            }
            if ($firstFell === null) {
                if ($steadyDays >= self::UNIT_DAYS) {
                    $steady[] = $min;
                    $byUnit[$key]['type'] = 'steady';
                    $byUnit[$key]['step'] = $min;
                }
                continue;
            }
            $caughtAt = $never;
            foreach ($rows as [$d, $flag]) {
                if (abs($d - $firstFell) <= self::CATCH_DAYS) {
                    $caughtAt = min($caughtAt, $flag);
                }
            }
            $fell[] = $caughtAt;
            $byUnit[$key]['type'] = 'fell';
            $byUnit[$key]['step'] = $caughtAt;
        }

        return [
            'steady' => $steady, 'fell' => $fell, 'onsets' => $onsets, 'graded_days' => $graded,
            'unclear_days' => $unclear, 'last_graded' => $graded > 0 ? $lastGraded : null, 'units' => $byUnit,
        ];
    }

    /**
     * Each unit's record at one step: its type, whether it was flagged (a
     * steady unit) or caught (one that fell) at it, and the flags it raised
     * at it and how many were on a day that fell.
     *
     * @param array{units: array<string, array{type: string, step: int, onsets: list<array{0: int, 1: int, 2: bool}>}>} $grade
     * @return array<string, array{type: string, hit: int, flags: int, right: int}>
     */
    public static function unitsAt(array $grade, int $step): array
    {
        $out = [];
        foreach ($grade['units'] as $key => $u) {
            $flags = $right = 0;
            foreach ($u['onsets'] as [$flag, $prev, $fell]) {
                if ($flag <= $step && $prev > $step) {
                    $flags++;
                    $right += $fell ? 1 : 0;
                }
            }
            $out[$key] = ['type' => $u['type'], 'hit' => $u['step'] <= $step ? 1 : 0, 'flags' => $flags, 'right' => $right];
        }

        return $out;
    }

    /**
     * The track record at one step: steady units flagged, units that fell
     * caught, flags raised and right.
     *
     * @param array{steady: list<int>, fell: list<int>, onsets: list<array{0: int, 1: int, 2: bool}>} $grade
     * @return array{steady_units: int, false_alarms: int, fell_units: int, caught: int, flags: int, flags_right: int}
     */
    public static function at(array $grade, int $step): array
    {
        $fa = count(array_filter($grade['steady'], static fn (int $s): bool => $s <= $step));
        $caught = count(array_filter($grade['fell'], static fn (int $s): bool => $s <= $step));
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
            'fell_units' => count($grade['fell']), 'caught' => $caught,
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
