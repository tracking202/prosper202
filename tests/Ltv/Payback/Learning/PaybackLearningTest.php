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
        return $over + ['status' => 'fitted', 'message' => null, 'currency' => 'USD', 'model_version' => PaybackLearner::MODEL_VERSION,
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
            'problems' => ['logo_churn' => 'No churn measured.'], 'customers_to_settle' => null,
            'measured' => ['arpa' => 50.0, 'refund_rate' => 0.0, 'logo_churn' => null, 'other_currency_active' => 0]];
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

    public function testAProblemStopsALearnedRowUnlessItIsOnlyAboutTooLittleHistory(): void
    {
        $cases = [
            // problem code, measured figures, cause, decision
            ['arpa', ['arpa' => 50.0, 'refund_rate' => 1.0], 'refunds_took_everything', PaybackLearning::BLOCKS],
            ['arpa', ['arpa' => null, 'other_currency_active' => 2], 'other_currency', PaybackLearning::BLOCKS],
            ['arpa', ['arpa' => null, 'other_currency_active' => 0], 'no_active_subscription', PaybackLearning::HISTORY],
            ['gross_margin', [], 'gross_margin', PaybackLearning::BLOCKS],
            ['logo_churn', ['logo_churn' => null], 'no_churn_measured', PaybackLearning::HISTORY],
            ['logo_churn', ['logo_churn' => 0.9], 'churn_out_of_range', PaybackLearning::BLOCKS],
            ['revenue_churn', ['revenue_churn' => 1.0], 'everyone_stopped_paying', PaybackLearning::BLOCKS],
            ['spend', [], 'no_cost', PaybackLearning::NO_COST],
            ['paid_customers', [], 'paid_customers_exceed_all', PaybackLearning::BLOCKS],
            ['partial_cost', [], 'partial_costs', PaybackLearning::RATIOS],
            ['a_code_not_known', [], 'unknown', PaybackLearning::BLOCKS],
        ];
        $causes = [];
        foreach ($cases as [$code, $measured, $cause, $decision]) {
            $row = ['problems' => [$code => 'Measured problem.'], 'measured' => $measured
                + ['arpa' => 50.0, 'refund_rate' => 0.0, 'logo_churn' => 0.05, 'other_currency_active' => 0]]
                + self::row(1, 1000.0, 10);
            self::assertSame([$code => ['cause' => $cause, 'decision' => $decision]],
                PaybackLearning::problemDecisions($row), $code . ' read as ' . $cause);
            $causes[] = $cause;
            if ($decision === PaybackLearning::NO_COST) {
                continue;
            }
            $out = PaybackLearning::apply(['rows' => [$row], 'total' => [], 'summary' => []], self::stored(),
                self::SETTINGS)['rows'][0];
            if ($decision === PaybackLearning::BLOCKS) {
                self::assertSame([$code => 'Measured problem.'], $out['problems'], "$cause keeps the measured problem");
                self::assertNull($out['ltv_cac'], "$cause leaves no learned ratio");
                self::assertSame(500.0, $out['ltv'], "$cause leaves the measured lifetime value");
                self::assertSame([$code], $out['learning']['blocked_by']);
                self::assertNull($out['learning']['cac_ceiling']);
                self::assertNull($out['learning']['predicted_value']);
            } elseif ($decision === PaybackLearning::RATIOS) {
                self::assertSame([$code => 'Measured problem.'], $out['problems'], "$cause keeps the measured problem");
                self::assertNull($out['ltv_cac'], "$cause leaves no learned ratio");
                self::assertNull($out['verdict'], "$cause leaves no verdict");
                self::assertNotSame(500.0, $out['ltv'], "$cause keeps the learned lifetime value");
                self::assertNull($out['learning']['blocked_by']);
                self::assertNotNull($out['learning']['cac_ceiling']);
            } else {
                self::assertNull($out['problems'], "$cause is about history: the learned figures stand");
                self::assertNotNull($out['ltv_cac']);
                self::assertNull($out['learning']['blocked_by']);
            }
        }
        // Every cause the table names is read from some problem, and the table names every one but unknown.
        self::assertEqualsCanonicalizing(array_merge(array_keys(PaybackLearning::PROBLEM_CAUSES), ['unknown']), $causes);
    }

    public function testARowWithoutItsMeasuredInputsIsRefusedNotReadAsNone(): void
    {
        // Read as "none", a missing arpa would be no_active_subscription, which lets a learned row through.
        $row = ['problems' => ['arpa' => 'Measured problem.'], 'measured' => ['arpa' => 50.0]] + self::row(1, 1000.0, 10);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('without its measured arpa, refund_rate, logo_churn, other_currency_active');
        PaybackLearning::problemDecisions($row);
    }

    public function testInputsThatLookIncompleteLeaveTheLearnedFiguresAtLowConfidenceAndUnsettled(): void
    {
        $report = ['rows' => [self::row(1, 1000.0, 10)], 'total' => [], 'summary' => []];
        $clean = PaybackLearning::apply($report, self::stored(), self::SETTINGS)['rows'][0];
        self::assertNull($clean['learning']['input_warnings']);

        $checks = [
            'data_gap' => ['data_gap' => ['message' => 'Payments all but stop.', 'months' => ['2026-03-01']],
                'refunds_missing' => null],
            'refunds_missing' => ['data_gap' => null,
                'refunds_missing' => ['message' => 'Not one refund.', 'payments' => 900, 'months' => 20]],
        ];
        foreach ($checks as $code => $inputChecks) {
            $stored = self::stored(['model' => ['input_checks' => $inputChecks] + self::model()]);
            $row = PaybackLearning::apply($report, $stored, self::SETTINGS)['rows'][0];
            self::assertSame([$code], array_column($row['learning']['input_warnings'], 'code'));
            self::assertSame('low', $row['confidence'], $code);
            self::assertSame('unsure', $row['verdict'], $code);
            self::assertStringStartsWith('Not settled while the inputs look incomplete: ', $row['verdict_reason']);
            self::assertSame($clean['ltv'], $row['ltv'], 'the figures still show');
        }

        $other = ['measured' => ['other_currency_active' => 3] + self::row(1, 1000.0, 10)['measured']]
            + self::row(1, 1000.0, 10);
        $row = PaybackLearning::apply(['rows' => [$other], 'total' => [], 'summary' => []], self::stored(),
            self::SETTINGS)['rows'][0];
        self::assertSame(['other_currency'], array_column($row['learning']['input_warnings'], 'code'));
        self::assertStringContainsString('3 active subscriptions', $row['learning']['input_warnings'][0]['message']);
        self::assertSame('unsure', $row['verdict']);
    }

    public function testTheLearningBlockNamesItsCaveatsAndTheLastFailedFit(): void
    {
        $report = ['rows' => [self::row(1, 1000.0, 10)], 'total' => [], 'summary' => []];
        $learning = PaybackLearning::apply($report, self::stored(), self::SETTINGS)['learning'];
        self::assertNull($learning['last_failure']);
        self::assertSame(['plan_mix', 'refunds'], array_column(PaybackLearning::caveats(), 'code'));

        $failed = self::stored(['failures' => 3, 'failure' => 'a database read failed.', 'tried_at' => 1000]);
        $status = PaybackLearning::status($failed, self::SETTINGS);
        self::assertSame('fitted', $status['status'], 'a failed refit leaves the last good model in use');
        self::assertSame([
            'message' => 'Last fit failed: a database read failed.',
            'reason' => 'a database read failed.',
            'at' => 1000,
            'failures' => 3,
            'next_attempt_at' => 1000 + 4 * 3600,
        ], $status['last_failure']);
        $none = PaybackLearning::status(['status' => 'failed', 'message' => 'The last fit failed: x', 'model' => null,
            'currency' => 'USD', 'fitted_at' => null, 'failures' => 1, 'failure' => 'x', 'tried_at' => 5], self::SETTINGS);
        self::assertSame(5 + 3600, $none['last_failure']['next_attempt_at']);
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

    public function testTrialsCountAtTheirSourcesShareThatPaysAndItsSpreadWidensTheCostNotItsPoint(): void
    {
        $model = self::model();
        $group = \Prosper202\Ltv\Payback\Learning\Projection::group($model, 'ppc_account', 1);
        $at = static function (float $share, float $variance) use ($model, $group): array {
            $group['trial_conversion'] = ['value' => $share, 'variance' => $variance];

            return PaybackLearning::figures($model, $group, self::SETTINGS, 120, 1000.0, 10, 10, 1);
        };
        // Ten paid and ten on a trial: at 0.4 the spend bought 14 customers, at 0.8 it bought 18.
        self::assertEqualsWithDelta(1000.0 / 14, $at(0.4, 0.0)['cac'], 1e-9);
        self::assertEqualsWithDelta(1000.0 / 18, $at(0.8, 0.0)['cac'], 1e-9);
        $sure = $at(0.4, 0.0);
        $unsure = $at(0.4, 0.04);
        self::assertSame($sure['cac'], $unsure['cac']);
        self::assertGreaterThan($sure['cac_high'] / $sure['cac_low'], $unsure['cac_high'] / $unsure['cac_low']);
        self::assertGreaterThan($sure['ltv_cac_high'] / $sure['ltv_cac_low'], $unsure['ltv_cac_high'] / $unsure['ltv_cac_low']);

        $draws = PaybackLearning::shareDraws(0.4, 0.01, 4000, new \Prosper202\Ltv\Payback\Learning\Rng(7));
        $mean = array_sum($draws) / count($draws);
        $var = array_sum(array_map(static fn (float $x): float => ($x - $mean) ** 2, $draws)) / count($draws);
        self::assertEqualsWithDelta(0.4, $mean, 0.01);
        self::assertEqualsWithDelta(0.01, $var, 0.001);
        self::assertSame([0.4, 0.4], PaybackLearning::shareDraws(0.4, 0.0, 2, new \Prosper202\Ltv\Payback\Learning\Rng(7)));
    }

    public function testATrialRunningNowPaysAsLikelyAsTrialsThatWereStillRunningThatFarIn(): void
    {
        // Ended trials: 6 paid on day 14; 4 ended unpaid, one on each of days 2, 4, 6 and 20.
        $longer = static fn (array $days): array => array_map(
            static fn (int $day): int => count(array_filter($days, static fn (int $d): bool => $d > $day)),
            range(0, 30)
        );
        $timing = ['paid' => ['n' => 6, 'longer' => $longer(array_fill(0, 6, 14))],
            'unpaid' => ['n' => 4, 'longer' => $longer([2, 4, 6, 20])]];
        $at = static fn (int $day, float $c = 0.6): float => PaybackLearning::pendingShare($timing, [$day => 1], $c);
        // Day 0: all running. 0.6 x 6.5/7 against 0.4 x 4.5/5.
        self::assertEqualsWithDelta(0.6 * 6.5 / 7 / (0.6 * 6.5 / 7 + 0.4 * 4.5 / 5), $at(0), 1e-12);
        // Day 10: all paid ones still running, one unpaid one: more likely to pay than on day 0.
        self::assertGreaterThan($at(0), $at(10));
        self::assertEqualsWithDelta(0.6 * 6.5 / 7 / (0.6 * 6.5 / 7 + 0.4 * 1.5 / 5), $at(10), 1e-12);
        // Day 15: past every paid one's first payment, one unpaid still running: less likely.
        self::assertLessThan(0.6, $at(15));
        // Day 25: past every ended trial: the conversion itself.
        self::assertSame(0.6, $at(25));
        self::assertSame(0.6, PaybackLearning::pendingShare($timing, [], 0.6), 'none running: the conversion');
        // Two running, on days 0 and 10: their mean.
        self::assertEqualsWithDelta(($at(0) + $at(10)) / 2, PaybackLearning::pendingShare($timing, [0 => 1, 10 => 1], 0.6),
            1e-12);
    }
}
