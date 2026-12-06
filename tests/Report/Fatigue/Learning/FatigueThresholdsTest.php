<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\Learning\FatigueGrader;
use Prosper202\Report\Fatigue\Learning\FatigueThresholds;

final class FatigueThresholdsTest extends TestCase
{
    private const int NEVER = 8;

    public function testTooFewSteadyUnitsKeepTheModelsOwnBar(): void
    {
        $bar = FatigueThresholds::choose(self::grade(array_fill(0, 44, self::NEVER)));
        self::assertFalse($bar['held']);
        self::assertSame(FatigueGrader::DEFAULT_STEP, $bar['step']);
        self::assertSame([0.93, -0.07], [$bar['chance'], $bar['week']]);
        self::assertGreaterThan(0.05, $bar['false_alarm_upper']);
    }

    public function testEnoughCleanUnitsHoldTheLoosestStep(): void
    {
        $bar = FatigueThresholds::choose(self::grade(array_fill(0, 45, self::NEVER)));
        self::assertTrue($bar['held']);
        self::assertSame(count(FatigueGrader::PATH) - 1, $bar['step']);
        self::assertLessThanOrEqual(0.05, $bar['false_alarm_upper']);
    }

    public function testTestingStopsAtTheFirstStepThatIsNotHeld(): void
    {
        // One steady unit flagged from step 5 on: steps 0-4 have none, step 5 has 1 of 60 (bound above 5%).
        $steady = array_fill(0, 60, self::NEVER);
        $steady[0] = 5;
        $bar = FatigueThresholds::choose(self::grade($steady));
        self::assertTrue($bar['held']);
        self::assertSame(4, $bar['step']);
        self::assertSame(0, $bar['record']['false_alarms']);
    }

    public function testAFailedFirstStepHoldsNothingEvenWhereALaterCountWouldPass(): void
    {
        // Flagged at the strictest step: every step has 1 false alarm; 1 of 45 is above 5% at 90%.
        $steady = array_fill(0, 45, self::NEVER);
        $steady[0] = 0;
        $bar = FatigueThresholds::choose(self::grade($steady));
        self::assertFalse($bar['held']);
        self::assertSame(FatigueGrader::DEFAULT_STEP, $bar['step']);
        self::assertSame(1, $bar['default_record']['false_alarms']);
    }

    public function testNoSteadyUnitsHoldNothingAndBoundNothing(): void
    {
        $bar = FatigueThresholds::choose(self::grade([]));
        self::assertFalse($bar['held']);
        self::assertNull($bar['false_alarm_upper']);
    }

    /** @param list<int> $steady */
    private static function grade(array $steady): array
    {
        return ['steady' => $steady, 'fell' => [], 'onsets' => [], 'graded_days' => 0, 'unclear_days' => 0, 'last_graded' => null];
    }
}
