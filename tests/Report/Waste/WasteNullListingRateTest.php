<?php

declare(strict_types=1);

namespace Tests\Report\Waste;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Waste\WasteModel;
use Prosper202\Report\Waste\WasteScorer;

/**
 * "90% sure it loses money" has to mean it: on an account whose rows run at
 * their target, a row whose true cost per conversion is exactly its target
 * is called waste at most one time in ten, at every spend, and a row that
 * beats its target less often still. The chance is summed exactly over the
 * row's Poisson conversion count, not drawn, so it holds for every spend on
 * the grid, including 1.3-1.4 times the target, where a prior of one
 * conversion at the target called about a quarter of such rows waste.
 *
 * The odds start from the account's rows (WasteScorer::fitted()), here 200
 * rows of 1 to 11 targets of spend whose sales are Poisson draws at the
 * target: where the account's rows run at twice their target, a row with
 * little spend of its own is read like them, and one at its target is
 * called more often than one time in ten; with no rows at all the prior is
 * the wide reference alone, and a row with no sale is called once it has
 * spent about one target. The share of calls that are wrong across the account's own rows
 * is what WasteCalibrationTest holds.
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

    /**
     * 200 rows of an account whose rows run at their $target: 1 to 11
     * targets of spend each, sales drawn from a Poisson at one per $target.
     *
     * @return list<array<string, mixed>>
     */
    private static function rowsAtTarget(float $target, ?float $valuePerSale): array
    {
        mt_srand(20261204);
        $rows = [];
        for ($i = 0; $i < 200; $i++) {
            $cost = $target * (1.0 + mt_rand(0, 40) / 4.0);
            $mean = $cost / $target;
            $p = exp(-$mean);
            $cdf = $p;
            $u = mt_rand() / mt_getrandmax();
            $k = 0;
            while ($u > $cdf && $k < 1000) {
                $k++;
                $p *= $mean / $k;
                $cdf += $p;
            }
            $rows[] = [
                'id' => $i + 1,
                'name' => "row $i",
                'total_cost' => $cost,
                'total_leads' => $k,
                'total_income' => $valuePerSale === null ? 0.0 : $k * $valuePerSale,
            ];
        }
        mt_srand();

        return $rows;
    }

    /** @return array<string, array{0: WasteScorer, 1: float, 2: ?float}> scorer, target, value per sale */
    public static function models(): array
    {
        return [
            'cpa, target $50' => [WasteScorer::fitted(WasteModel::settle(50.0, null, null, 10000.0, 200.0, 0.0), self::rowsAtTarget(50.0, null)), 50.0, null],
            // Break-even on $50 a sale: every row's target is $50 a conversion.
            'roas, break-even' => [WasteScorer::fitted(WasteModel::settle(null, null, null, 10000.0, 200.0, 10000.0), self::rowsAtTarget(50.0, 50.0)), 50.0, 50.0],
            // ROAS 2 on $100 a sale, on an account at $50 a sale: every row's target is $50 a conversion.
            'roas 2, $100 a sale' => [WasteScorer::fitted(WasteModel::settle(null, 2.0, null, 10000.0, 200.0, 20000.0), self::rowsAtTarget(50.0, 100.0)), 50.0, 100.0],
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
        // A row with no sale is waste from the spend its own odds reach 90% at, and not a cent before.
        $need = $scorer->judge(0.0, 0.0, 0.0)['spend_to_be_sure'];
        self::assertSame(WasteScorer::VERDICT_WASTE, $scorer->judge($need, 0.0, 0.0)['verdict']);
        self::assertNotSame(WasteScorer::VERDICT_WASTE, $scorer->judge($need - 0.01, 0.0, 0.0)['verdict']);
        self::assertLessThan(10.0 * $target, $need);
    }
}
