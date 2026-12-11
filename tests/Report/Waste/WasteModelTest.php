<?php

declare(strict_types=1);

namespace Tests\Report\Waste;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Waste\WasteModel;
use Prosper202\Report\Waste\WasteModelException;

final class WasteModelTest extends TestCase
{
    public function testRoasIsTheDefaultAndValuesEachRowByItsOwnSales(): void
    {
        $m = WasteModel::settle(null, null, null, 1000.0, 10.0, 2000.0);
        self::assertSame(WasteModel::MODE_ROAS, $m->mode);
        // No sales of its own: worth one account-average sale ($200).
        self::assertSame(200.0, $m->valuePerConversion(0.0, 0.0));
        // One $900 sale is pulled toward the average: (900 + 200) / 2.
        self::assertSame(550.0, $m->valuePerConversion(1.0, 900.0));
        self::assertSame(550.0, $m->targetCostFor(1.0, 900.0));
        // The account's own rate, half a conversion added, centres a prior with nothing to fit.
        self::assertSame(10.5 / 1000.0, $m->fallbackRate());
    }

    public function testTargetRoasRaisesTheBar(): void
    {
        $m = WasteModel::settle(null, 2.0, null, 1000.0, 10.0, 2000.0);
        self::assertSame(100.0, $m->targetCostFor(0.0, 0.0));
        self::assertSame(2.0, $m->describe([])['target_roas']);
    }

    public function testPayoutValuesEveryConversionTheSame(): void
    {
        $m = WasteModel::settle(null, null, 25.0, 100.0, 0.0, 0.0);
        self::assertSame(25.0, $m->valuePerConversion(3.0, 999.0));
        self::assertSame(25.0, $m->targetCostFor(3.0, 999.0));
    }

    public function testCpaModeIgnoresIncome(): void
    {
        $m = WasteModel::settle(50.0, null, null, 1000.0, 20.0, 0.0);
        self::assertSame(WasteModel::MODE_CPA, $m->mode);
        self::assertNull($m->valuePerConversion(1.0, 500.0));
        self::assertSame(50.0, $m->targetCostFor(1.0, 500.0));
        $d = $m->describe(['rows' => 3]);
        self::assertSame('cpa', $d['mode']);
        self::assertNull($d['target_roas']);
        self::assertSame(['rows' => 3], $d['prior']);
        self::assertSame(WasteModel::FALSE_SHARE_MAX, $d['false_share_max']);
        self::assertSame(0.75, $d['bid_quantile']);
        self::assertArrayNotHasKey('prior_cpa', $d, 'no row starts from one conversion at a set cost any more');
    }

    public function testAnAccountWithNoSpendCentresOnItsTarget(): void
    {
        self::assertSame(1.0 / 40.0, WasteModel::settle(40.0, null, null, 0.0, 0.0, 0.0)->fallbackRate());
    }

    public function testAnAccountThatEarnedNothingCanAffordNothing(): void
    {
        $m = WasteModel::settle(null, null, 10.0, 100.0, 0.0, 0.0);
        self::assertGreaterThan(0.0, $m->targetCostFor(0.0, 0.0));
    }

    /** @return iterable<string, array{0: ?float, 1: ?float, 2: ?float, 3: float, 4: float, 5: float, 6: string, 7: string}> */
    public static function refusals(): iterable
    {
        yield 'cpa with roas' => [50.0, 2.0, null, 100.0, 1.0, 10.0, 'target_cpa', 'takes neither'];
        yield 'cpa with payout' => [50.0, null, 20.0, 100.0, 1.0, 10.0, 'target_cpa', 'takes neither'];
        yield 'no revenue to judge by' => [null, null, null, 100.0, 0.0, 0.0, 'target_cpa', 'no recorded revenue'];
        yield 'conversions but no revenue' => [null, null, null, 100.0, 4.0, 0.0, 'target_cpa', 'no recorded revenue'];
        yield 'negative cpa' => [-1.0, null, null, 100.0, 1.0, 10.0, 'target_cpa', 'above 0'];
        yield 'zero roas' => [null, 0.0, null, 100.0, 1.0, 10.0, 'target_roas', 'above 0'];
        yield 'infinite payout' => [null, null, INF, 100.0, 1.0, 10.0, 'payout', 'above 0'];
    }

    /** @dataProvider refusals */
    public function testRefusalsNameTheParameter(
        ?float $cpa,
        ?float $roas,
        ?float $payout,
        float $cost,
        float $conversions,
        float $income,
        string $field,
        string $reason
    ): void {
        try {
            WasteModel::settle($cpa, $roas, $payout, $cost, $conversions, $income);
            self::fail('settle() accepted it');
        } catch (WasteModelException $e) {
            self::assertSame($field, $e->field);
            self::assertStringContainsString($reason, $e->reason);
        }
    }

    public function testNegativeAccountTotalsAreAProgrammingError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        WasteModel::settle(50.0, null, null, -1.0, 0.0, 0.0);
    }
}
