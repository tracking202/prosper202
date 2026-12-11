<?php

declare(strict_types=1);

namespace Tests\Report\Waste;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Waste\WasteModel;
use Prosper202\Report\Waste\WasteScorer;

/**
 * "90% sure it loses money" has to mean it: a row whose true cost per
 * conversion is exactly its target is called waste at most one time in ten,
 * at every spend, and a row that beats its target less often still. The
 * chance is summed exactly over the row's Poisson conversion count, not
 * drawn, so it holds for every spend on the grid, including 1.3-1.4 times
 * the target, where a prior of one conversion at the target called about a
 * quarter of such rows waste.
 */
final class WasteNullListingRateTest extends TestCase
{
    private const array SPEND_IN_TARGETS = [0.5, 1.0, 1.3, 1.4, 1.6, 2.0, 2.3, 2.31, 2.5, 3.0, 4.0, 5.0, 7.5, 10.0, 20.0, 50.0, 100.0];

    /**
     * The chance a row spending $spendInTargets times its target is called
     * waste when it converts at one sale per $trueCpa.
     */
    private static function wasteRate(WasteScorer $scorer, float $target, float $trueCpa, float $spendInTargets, ?float $valuePerSale): float
    {
        $spend = $spendInTargets * $target;
        $mean = $spend / $trueCpa;
        $rate = 0.0;
        $p = exp(-$mean);
        $mass = 0.0;
        for ($k = 0; $mass < 1.0 - 1e-12 && $k < 10000; $k++) {
            if ($k > 0) {
                $p *= $mean / $k;
            }
            $mass += $p;
            $income = $valuePerSale === null ? 0.0 : $k * $valuePerSale;
            if ($scorer->judge($spend, (float) $k, $income)['verdict'] === WasteScorer::VERDICT_WASTE) {
                $rate += $p;
            }
        }

        return $rate;
    }

    /** @return array<string, array{0: WasteScorer, 1: float, 2: ?float}> scorer, target, value per sale */
    public static function models(): array
    {
        return [
            'cpa, target $50' => [new WasteScorer(WasteModel::settle(50.0, null, null, 10000.0, 200.0, 0.0)), 50.0, null],
            // Break-even on $50 a sale: every row's target is $50 a conversion.
            'roas, break-even' => [new WasteScorer(WasteModel::settle(null, null, null, 10000.0, 200.0, 10000.0)), 50.0, 50.0],
            'roas 2, $100 a sale' => [new WasteScorer(WasteModel::settle(null, 2.0, null, 10000.0, 100.0, 10000.0)), 50.0, 100.0],
        ];
    }

    /** @dataProvider models */
    public function testARowAtItsTargetIsCalledWasteAtMostOneTimeInTen(WasteScorer $scorer, float $target, ?float $value): void
    {
        foreach (self::SPEND_IN_TARGETS as $x) {
            $rate = self::wasteRate($scorer, $target, $target, $x, $value);
            self::assertLessThanOrEqual(0.10, $rate, sprintf('a row at its target, spending %.2f times it, is called waste %.1f%% of the time', $x, 100 * $rate));
        }
    }

    /** @dataProvider models */
    public function testARowThatBeatsItsTargetIsCalledWasteLessOften(WasteScorer $scorer, float $target, ?float $value): void
    {
        foreach (self::SPEND_IN_TARGETS as $x) {
            $atTarget = self::wasteRate($scorer, $target, $target, $x, $value);
            $beating = self::wasteRate($scorer, $target, 0.8 * $target, $x, $value);
            self::assertLessThanOrEqual($atTarget, $beating, sprintf('at %.2f times the target', $x));
            self::assertLessThanOrEqual(0.10, $beating);
        }
    }

    /** The bar is not met by calling nothing: a row at twice its target is found once it has spent enough. */
    public function testARowAtTwiceItsTargetIsFound(): void
    {
        [$scorer, $target, $value] = self::models()['cpa, target $50'];
        self::assertGreaterThan(0.9, self::wasteRate($scorer, $target, 2.0 * $target, 60.0, $value));
        // No sale on 2.31 times the target: 1 - e^-2.31 is just over 90% sure.
        self::assertSame(WasteScorer::VERDICT_WASTE, $scorer->judge(2.31 * $target, 0.0, 0.0)['verdict']);
        self::assertNotSame(WasteScorer::VERDICT_WASTE, $scorer->judge(2.29 * $target, 0.0, 0.0)['verdict']);
    }
}
