<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\Learning\FatiguePairedGate;

final class FatiguePairedGateTest extends TestCase
{
    public function testTheSameRecordIsNeitherBetterNorWorse(): void
    {
        $units = self::units(fell: 20, caught: 10, steady: 40, flagged: 4);
        $out = FatiguePairedGate::judge($units, $units);
        self::assertFalse($out['accepted']);
        self::assertSame([0.0, 0.0], $out['catches']);
        self::assertSame([0.0, 0.0], $out['false_alarms']);
        self::assertSame([0.0, 0.0], $out['flags_right']);
    }

    public function testMoreCatchesByMoreThanTwoStandardErrorsWithNothingWorseIsAccepted(): void
    {
        // Six more of 20 caught, every other unit the same: the differences are six 1s and fourteen 0s.
        $base = self::units(fell: 20, caught: 10, steady: 40, flagged: 4);
        $alt = self::units(fell: 20, caught: 16, steady: 40, flagged: 4);
        $out = FatiguePairedGate::judge($base, $alt);
        self::assertSame(6.0, $out['catches'][0]);
        self::assertEqualsWithDelta(sqrt(20 * (6 * (1 - 0.3) ** 2 + 14 * 0.3 ** 2) / 19), $out['catches'][1], 1e-12);
        self::assertGreaterThan(2 * $out['catches'][1], $out['catches'][0]);
        self::assertTrue($out['accepted']);
    }

    public function testAnImprovementIsRefusedWhenAnotherMetricIsWorseByMoreThanOneStandardError(): void
    {
        // Six more caught, but five more steady units flagged.
        $base = self::units(fell: 20, caught: 10, steady: 40, flagged: 4);
        $alt = self::units(fell: 20, caught: 16, steady: 40, flagged: 9);
        $out = FatiguePairedGate::judge($base, $alt);
        self::assertSame(5.0, $out['false_alarms'][0]);
        self::assertGreaterThan($out['false_alarms'][1], $out['false_alarms'][0]);
        self::assertFalse($out['accepted']);
    }

    public function testASmallImprovementWithinTwoStandardErrorsIsNotEnough(): void
    {
        $base = self::units(fell: 40, caught: 20, steady: 40, flagged: 4);
        $alt = self::units(fell: 40, caught: 22, steady: 40, flagged: 4);
        $out = FatiguePairedGate::judge($base, $alt);
        self::assertSame(2.0, $out['catches'][0]);
        self::assertLessThan(2 * $out['catches'][1], $out['catches'][0]);
        self::assertFalse($out['accepted']);
    }

    public function testFewerFalseAlarmsAloneAreEnough(): void
    {
        $base = self::units(fell: 20, caught: 10, steady: 40, flagged: 12);
        $alt = self::units(fell: 20, caught: 10, steady: 40, flagged: 4);
        $out = FatiguePairedGate::judge($base, $alt);
        self::assertSame(-8.0, $out['false_alarms'][0]);
        self::assertTrue($out['accepted']);
    }

    public function testTheShareOfFlagsRightIsLinearisedOverItsUnits(): void
    {
        // The setting flags every unit that fell once and right, and no steady unit; the default also flags
        // every steady unit once: flags right rises from 20 of 60 to 20 of 20.
        $base = self::units(fell: 20, caught: 20, steady: 40, flagged: 40);
        $alt = self::units(fell: 20, caught: 20, steady: 40, flagged: 0);
        $out = FatiguePairedGate::judge($base, $alt);
        self::assertEqualsWithDelta(1.0 - 20 / 60, $out['flags_right'][0], 1e-12);
        self::assertGreaterThan(0.0, $out['flags_right'][1]);
        self::assertTrue($out['accepted']);
    }

    public function testReplaysGradedOnDifferentLabelsAreRefused(): void
    {
        $base = self::units(fell: 2, caught: 1, steady: 2, flagged: 0);
        $alt = $base;
        $alt['f0']['type'] = 'steady';
        try {
            FatiguePairedGate::judge($base, $alt);
            self::fail('different labels were paired');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('unit f0', $e->getMessage());
        }
        $alt = $base;
        $alt['extra'] = ['type' => 'none', 'hit' => 0, 'flags' => 0, 'right' => 0];
        $this->expectException(\InvalidArgumentException::class);
        FatiguePairedGate::judge($base, $alt);
    }

    /**
     * $fell units that fell, the first $caught caught with one right flag
     * each; $steady steady units, the first $flagged flagged once.
     *
     * @return array<string, array{type: string, hit: int, flags: int, right: int}>
     */
    private static function units(int $fell, int $caught, int $steady, int $flagged): array
    {
        $out = [];
        for ($i = 0; $i < $fell; $i++) {
            $hit = $i < $caught ? 1 : 0;
            $out["f$i"] = ['type' => 'fell', 'hit' => $hit, 'flags' => $hit, 'right' => $hit];
        }
        for ($i = 0; $i < $steady; $i++) {
            $hit = $i < $flagged ? 1 : 0;
            $out["s$i"] = ['type' => 'steady', 'hit' => $hit, 'flags' => $hit, 'right' => 0];
        }

        return $out;
    }
}
