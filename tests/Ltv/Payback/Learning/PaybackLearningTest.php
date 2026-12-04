<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\Learning\PaybackLearner;
use Prosper202\Ltv\Payback\Learning\PaybackLearning;
use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;
use Prosper202\Ltv\Payback\PaybackReport;

/**
 * The fitted model applied to the payback report: when a stored model is
 * used, what each row then says, the verdict rules, the payback and the
 * cost ceiling.
 */
final class PaybackLearningTest extends TestCase
{
    private const array SETTINGS = ['by' => 'ppc_account', 'gross_margin' => 0.8, 'horizon_months' => 60,
        'payback_window_months' => 12, 'target_ltv_cac' => 3.0, 'currency' => 'USD', 'now' => SyntheticHistory::NOW];

    /** @var ?array<string, mixed> */
    private static ?array $model = null;

    /** @return array<string, mixed> */
    private static function model(): array
    {
        return self::$model ??= PaybackLearner::fit(
            SyntheticHistory::subscriptions(3000, static fn (): float => 0.08, 50.0, 30, 9),
            PriorChain::standard(),
            SyntheticHistory::NOW
        );
    }

    /** @return array<string, mixed> */
    private static function stored(array $over = []): array
    {
        return $over + ['status' => 'fitted', 'message' => null, 'currency' => 'USD', 'model_version' => 1,
            'fitted_at' => SyntheticHistory::NOW - 3600, 'data_through' => SyntheticHistory::NOW, 'fit_seconds' => 1.0,
            'model' => self::model()];
    }

    /** @return array<string, mixed> */
    private static function row(int $id, float $spend, int $customers): array
    {
        return ['id' => $id, 'name' => "Source $id", 'spend' => $spend, 'new_customers' => $customers, 'new_on_trial' => 0,
            'cac' => $customers > 0 ? $spend / $customers : null, 'ltv' => 500.0, 'ltv_cac' => null, 'ltv_cac_low' => null,
            'ltv_cac_high' => null, 'payback_months' => null, 'payback_low' => null, 'payback_high' => null,
            'confidence' => null, 'verdict' => null, 'verdict_reason' => 'Not judged: no churn measured.',
            'problems' => ['logo_churn' => 'No churn measured.'], 'customers_to_settle' => null];
    }

    public function testAStoredModelIsUsedOnlyWhenItIsFittedCurrentAndInTheAccountsCurrency(): void
    {
        self::assertSame('none', PaybackLearning::status(null, self::SETTINGS)['status']);
        $failed = PaybackLearning::status(self::stored(['status' => 'failed', 'message' => 'The last fit failed.',
            'model' => null]), self::SETTINGS);
        self::assertSame(['unusable', 'The last fit failed.'], [$failed['status'], $failed['reason']]);
        $old = self::stored(['model' => ['version' => PaybackLearner::MODEL_VERSION - 1] + self::model()]);
        self::assertSame('unusable', PaybackLearning::status($old, self::SETTINGS)['status']);
        $euro = PaybackLearning::status(self::stored(['currency' => 'EUR']), self::SETTINGS);
        self::assertSame('unusable', $euro['status']);
        self::assertStringContainsString('EUR', $euro['reason']);
        $stale = self::stored(['fitted_at' => SyntheticHistory::NOW - PaybackLearning::STALE_AFTER_SECONDS - 86400]);
        self::assertSame('stale', PaybackLearning::status($stale, self::SETTINGS)['status']);
        self::assertSame('fitted', PaybackLearning::status(self::stored(), self::SETTINGS)['status']);
    }

    public function testWithoutAModelTheReportIsAsMeasured(): void
    {
        $report = ['rows' => [self::row(1, 1000.0, 10)], 'total' => ['ltv' => 1.0], 'summary' => ['sources' => 1]];
        $out = PaybackLearning::apply($report, null, self::SETTINGS);
        self::assertSame($report['rows'], $out['rows']);
        self::assertSame($report['total'], $out['total']);
        self::assertSame('none', $out['learning']['status']);
    }

    public function testAFittedModelReplacesARowsFiguresAndKeepsTheMeasuredOnes(): void
    {
        $report = ['rows' => [self::row(1, 1000.0, 10), self::row(2, 0.0, 0)], 'total' => [], 'summary' => []];
        $out = PaybackLearning::apply($report, self::stored(), self::SETTINGS);
        [$costed, $free] = $out['rows'];
        self::assertSame(100.0, $costed['cac']);
        self::assertNotNull($costed['ltv_cac']);
        self::assertNull($costed['problems'], 'what stopped the measured figures does not stop the model');
        self::assertSame(['logo_churn' => 'No churn measured.'], $costed['learning']['baseline']['problems']);
        self::assertSame(500.0, $costed['learning']['baseline']['ltv']);
        self::assertLessThanOrEqual($costed['ltv_cac'], $costed['ltv_cac_low']);
        self::assertGreaterThanOrEqual($costed['ltv_cac'], $costed['ltv_cac_high']);
        self::assertSame(PaybackLearning::verdict(
            $costed['ltv_cac_low'],
            $costed['ltv_cac_high'],
            $costed['payback_high']
        )[0], $costed['verdict']);
        self::assertSame($costed['ltv'] / 100.0, $costed['ltv_cac']);

        $ceiling = $costed['learning']['cac_ceiling'];
        self::assertSame(min($ceiling['by_ltv_cac'], $ceiling['by_payback']), $ceiling['value']);
        self::assertSame($ceiling['by_payback'] < $ceiling['by_ltv_cac'] ? 'payback' : 'ltv_cac', $ceiling['binding']);
        self::assertSame(100.0, $ceiling['cac']);
        self::assertEqualsWithDelta($ceiling['value'] / 100.0 - 1, $ceiling['headroom'], 1e-4);
        self::assertFalse($costed['learning']['predicted_value']['sent']);

        // No spend: the measured figures stay, and the ceiling is still worked out.
        self::assertNull($free['ltv_cac']);
        self::assertNotNull($free['learning']['cac_ceiling']);
        self::assertNull($free['learning']['cac_ceiling']['cac']);

        self::assertSame(1, $out['summary']['sources'] - 1);
        self::assertSame('fitted', $out['learning']['status']);
        self::assertArrayHasKey('track_record', $out['learning']['backtest']);
        self::assertArrayHasKey('learning', $out['total']);
    }

    public function testTheCeilingTightensWithAShorterWindowAndAHigherTarget(): void
    {
        $report = ['rows' => [self::row(1, 1000.0, 10)], 'total' => [], 'summary' => []];
        $loose = PaybackLearning::apply($report, self::stored(), self::SETTINGS)['rows'][0]['learning']['cac_ceiling'];
        $tight = PaybackLearning::apply($report, self::stored(), ['payback_window_months' => 3, 'target_ltv_cac' => 6.0]
            + self::SETTINGS)['rows'][0]['learning']['cac_ceiling'];
        self::assertLessThan($loose['by_payback'], $tight['by_payback']);
        self::assertEqualsWithDelta($loose['by_ltv_cac'] / 2, $tight['by_ltv_cac'], 0.01);
    }

    public function testVerdictRulesAreTheReportsOnTheLearnedRange(): void
    {
        self::assertSame('scale', PaybackLearning::verdict(PaybackReport::SCALE_LTV_CAC, 6.0, 11.0)[0]);
        self::assertSame('keep', PaybackLearning::verdict(PaybackReport::SCALE_LTV_CAC, 6.0, 13.0)[0]);
        self::assertSame('keep', PaybackLearning::verdict(1.0, 2.0, null)[0]);
        self::assertSame('cut', PaybackLearning::verdict(0.4, 0.99, null)[0]);
        self::assertSame('unsure', PaybackLearning::verdict(0.8, 1.3, 20.0)[0]);
    }

    public function testPaybackIsTheMonthGrossProfitReachesTheCost(): void
    {
        // 0.5 x 100 = 50 a month: 120 is reached 0.4 of the way through month 2.
        self::assertSame(2.4, PaybackLearning::paybackOf([100.0, 100.0, 100.0, 100.0], 0.5, 120.0));
        self::assertNull(PaybackLearning::paybackOf([10.0, 10.0], 0.5, 120.0));
        self::assertSame(0.0, PaybackLearning::paybackOf([100.0], 0.5, 0.0));
        self::assertEqualsWithDelta(2.5, PaybackLearning::quantile([1.0, 2.0, 3.0, 4.0], 0.5), 1e-12);
    }
}
