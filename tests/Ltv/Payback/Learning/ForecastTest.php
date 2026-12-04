<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\Learning\Backtest;
use Prosper202\Ltv\Payback\Learning\PaybackLearner;
use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;
use Prosper202\Ltv\Payback\Learning\Projection;
use Prosper202\Ltv\Payback\Learning\Rng;
use Prosper202\Ltv\Payback\Learning\Special;

/**
 * The fitted model against books whose truth is known in closed form: the
 * forecast lifetime revenue, the churn curve the backtest chooses, and how
 * far a source's own cancellations move it.
 */
final class ForecastTest extends TestCase
{
    /** Lifetime revenue over $months of a subscriber paying $price at each renewal with survival $s(t). */
    private static function lifetime(callable $s, float $price, int $months): float
    {
        $sum = 0.0;
        for ($t = 0; $t < $months; $t++) {
            $sum += $price * $s($t);
        }

        return $sum;
    }

    public function testAConstantChurnBookIsForecastWithinTenPercentAndItsRangeHoldsTheTruth(): void
    {
        $h = SyntheticHistory::subscriptions(6000, static fn (): float => 0.08, 50.0, 30, 3);
        $model = PaybackLearner::fit($h, PriorChain::standard(), SyntheticHistory::NOW);
        $truth = self::lifetime(static fn (int $t): float => 0.92 ** $t, 50.0, 240);
        $group = Projection::group($model, null, null);
        $point = array_sum(Projection::revenue($model, $group, 240));
        self::assertEqualsWithDelta($truth, $point, 0.10 * $truth, "forecast $point against $truth");
        $sums = array_map('array_sum', Projection::draws($model, $group, 240, 200, new Rng(1)));
        sort($sums);
        self::assertLessThanOrEqual($truth, $sums[19]);
        self::assertGreaterThanOrEqual($truth, $sums[179]);
    }

    public function testChurnThatFallsWithTenureIsChosenByBacktestAndForecast(): void
    {
        // Each subscriber's churn is Beta(0.7, 3): the ones who leave go
        // early and the book's churn falls with tenure (an sBG book).
        $h = SyntheticHistory::subscriptions(6000, static fn (Rng $r): float => $r->beta(0.7, 3.0), 50.0, 30, 4);
        $backtest = Backtest::run($h, PriorChain::standard());
        self::assertSame('sbg', $backtest['chosen'], $backtest['reason']);
        self::assertLessThan($backtest['scores']['constant'], $backtest['scores']['sbg']);
        self::assertStringContainsString('sBG', $backtest['reason']);

        $model = PaybackLearner::fit($h, PriorChain::standard(), SyntheticHistory::NOW);
        $lb = Special::logBeta(0.7, 3.0);
        $truth = self::lifetime(static fn (int $t): float => exp(Special::logBeta(0.7, 3.0 + $t) - $lb), 50.0, 240);
        $point = array_sum(Projection::revenue($model, Projection::group($model, null, null), 240));
        self::assertEqualsWithDelta($truth, $point, 0.15 * $truth, "forecast $point against $truth");
        // The constant rate fitted on the same book misses: it holds the early churn for life.
        $constant = PaybackLearner::core($h, PriorChain::standard(), 'constant', false);
        $flat = array_sum(Projection::revenue($constant, Projection::group($constant, null, null), 240));
        self::assertLessThan($point, $flat);
    }

    public function testABookTooYoungToBacktestKeepsTheConstantRateAndSaysWhy(): void
    {
        $h = SyntheticHistory::subscriptions(300, static fn (): float => 0.1, 50.0, 3, 5);
        $backtest = Backtest::run($h, PriorChain::standard());
        self::assertSame('constant', $backtest['chosen']);
        self::assertStringContainsString('constant rate', $backtest['reason']);
        self::assertNull($backtest['bias']);
        self::assertSame(1.0, $backtest['calibration']['factor']);
    }

    public function testASourceMovesByItsOwnCancellationsInProportionToHowManyItHasSeen(): void
    {
        // Sources 1 and 2 churn at 5% and 15% with thousands each; source 3
        // churns at 15% with twenty subscribers.
        $sourceOf = static fn (int $i): int => $i < 2500 ? 1 : ($i < 5000 ? 2 : 3);
        $churn = static function (Rng $r) {
            static $i = 0;
            $p = $i < 2500 ? 0.05 : 0.15;
            $i++;

            return $p;
        };
        $h = SyntheticHistory::subscriptions(5020, $churn, 50.0, 30, 6, $sourceOf);
        $model = PaybackLearner::core($h, PriorChain::standard(), 'sbg', true);
        $churnEst = $model['sources']['ppc_account']['churn'];
        $g1 = $churnEst['groups'][1];
        $g2 = $churnEst['groups'][2];
        $g3 = $churnEst['groups'][3];
        self::assertGreaterThan(0.9, $g1['z']);
        self::assertGreaterThan(0.9, $g2['z']);
        self::assertLessThan($g2['z'], $g3['z']);
        self::assertLessThan(1.0, $g1['value'] / $churnEst['mean']);
        self::assertGreaterThan(1.0, $g2['value'] / $churnEst['mean']);
        // Source 1 is worth more than source 2.
        $ltv = static fn (int $id): float => array_sum(Projection::revenue($model, Projection::group($model, 'ppc_account', $id), 120));
        self::assertGreaterThan(1.5 * $ltv(2), $ltv(1));
    }
}
