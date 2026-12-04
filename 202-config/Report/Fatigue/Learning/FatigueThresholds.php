<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * The bar an ad's own fall must pass for this account, chosen so steady ads
 * are flagged at most FALSE_ALARM_TARGET of the time with CONFIDENCE.
 *
 * The steps of FatigueGrader::PATH are tested in order, strictest first
 * (fixed-sequence testing, "learn then test"): a step is held when the
 * exact upper bound on its false-alarm rate over the account's steady units
 * is at or below the target, and testing stops at the first step that is
 * not. The loosest held step is used. Testing in a fixed order keeps the
 * chance that any held step's true rate is above the target within
 * 1 - CONFIDENCE without dividing it among the steps.
 *
 * Until the steady units are enough for some step to be held (45 at the
 * least, at 5% and 90%), FatigueModel's own bar stands unchanged.
 */
final class FatigueThresholds
{
    public const float FALSE_ALARM_TARGET = 0.05;

    public const float CONFIDENCE = 0.9;

    private function __construct()
    {
    }

    /**
     * @param array{steady: list<int>, fell10: list<int>, onsets: list<array{0: int, 1: int, 2: bool}>} $grade
     * @return array{step: int, held: bool, chance: float, week: float, false_alarm_upper: ?float,
     *   record: array<string, int>, default_record: array<string, int>}
     */
    public static function choose(
        array $grade,
        float $target = self::FALSE_ALARM_TARGET,
        float $confidence = self::CONFIDENCE
    ): array {
        $n = count($grade['steady']);
        $held = null;
        $upper = null;
        if ($n > 0) {
            foreach (array_keys(FatigueGrader::PATH) as $step) {
                $k = FatigueGrader::at($grade, $step)['false_alarms'];
                $bound = BinomialBound::upper($k, $n, $confidence);
                if ($bound > $target) {
                    break;
                }
                $held = $step;
                $upper = $bound;
            }
        }
        $step = $held ?? FatigueGrader::DEFAULT_STEP;
        if ($held === null && $n > 0) {
            $upper = BinomialBound::upper(FatigueGrader::at($grade, $step)['false_alarms'], $n, $confidence);
        }
        [$chance, $week] = FatigueGrader::PATH[$step];

        return [
            'step' => $step,
            'held' => $held !== null,
            'chance' => $chance,
            'week' => $week,
            'false_alarm_upper' => $upper,
            'record' => FatigueGrader::at($grade, $step),
            'default_record' => FatigueGrader::at($grade, FatigueGrader::DEFAULT_STEP),
        ];
    }
}
