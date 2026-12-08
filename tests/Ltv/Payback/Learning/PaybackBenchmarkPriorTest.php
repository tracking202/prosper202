<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\Learning\History;
use Prosper202\Ltv\Payback\Learning\LifeTable;
use Prosper202\Ltv\Payback\Learning\PaybackBenchmarkPrior;
use Prosper202\Ltv\Payback\Learning\PaybackLearner;
use Prosper202\Ltv\Payback\Learning\PaybackLearning;
use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;
use Prosper202\Ltv\Payback\Learning\Rng;
use Prosper202\Ltv\Payback\Learning\ShiftedBetaGeometric;

/**
 * The shared benchmark read back into the churn curve: the bands become
 * the hazards of renewals 1-12, the pseudo cohort weighs as MONTHS months of
 * the account's own new subscribers and fades out with its history, and a
 * young account's fit takes the curve fitted with it.
 */
final class PaybackBenchmarkPriorTest extends TestCase
{
    private const array STATS = [
        'churn.1' => ['p25' => 0.08, 'p50' => 0.12, 'p75' => 0.15],
        'churn.2-3' => ['p25' => 0.06, 'p50' => 0.09, 'p75' => 0.11],
        'churn.4-12' => ['p25' => 0.04, 'p50' => 0.06, 'p75' => 0.08],
        'revenue_kept_12' => null,
    ];

    private static function benchmark(array $stats = self::STATS, array $more = []): array
    {
        return ['benchmark' => ['stats' => $stats, 'period' => '2026-H1', 'group_level' => 'all'] + $more];
    }

    /** $n monthly subscriptions begun over the last $months months, each leaving at a renewal with chance 0.1. */
    private static function history(int $n, float $months, int $seed = 3): History
    {
        return SyntheticHistory::subscriptions($n, static fn (Rng $r): float => 0.1, 40.0, (int) ceil($months), $seed);
    }

    public function testTheBandsAreTheHazardsOfRenewalsOneToTwelveUpToTheFirstNullBand(): void
    {
        $h = PaybackBenchmarkPrior::hazards(self::STATS);
        self::assertSame([0.12, 0.09, 0.09, 0.06, 0.06, 0.06, 0.06, 0.06, 0.06, 0.06, 0.06, 0.06], $h);
        $stats = self::STATS;
        $stats['churn.2-3'] = null;
        self::assertSame([0.12], PaybackBenchmarkPrior::hazards($stats), 'A null band ends the hazards: 4-12 is not used past a gap.');
        $stats['churn.1'] = null;
        self::assertSame([], PaybackBenchmarkPrior::hazards($stats));
    }

    public function testAMedianOutsideTheGridOrMissingIsRefused(): void
    {
        foreach ([['p50' => 0.61], ['p50' => -0.01], ['p25' => 0.1], ['p50' => '0.1x']] as $bad) {
            $stats = self::STATS;
            $stats['churn.2-3'] = $bad;
            try {
                PaybackBenchmarkPrior::hazards($stats);
                self::fail('Accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('churn.2-3', $e->getMessage());
            }
        }
    }

    public function testThePseudoCohortCarriesExactlyTheBenchmarksHazards(): void
    {
        $prior = PaybackBenchmarkPrior::of(self::history(90, 1.0), self::benchmark());
        self::assertNotNull($prior);
        $table = new LifeTable();
        $prior->addTo($table);
        self::assertEqualsWithDelta($prior->subscribers, $table->count(), 1e-9, 'The cohort weighs its subscribers, no more.');
        $alive = $prior->subscribers;
        $byPayments = [];
        foreach ($table->cells() as $cell) {
            $byPayments[$cell['payments']][$cell['churned'] ? 1 : 0] = $cell['count'];
            self::assertSame(0, $cell['entered']);
        }
        foreach ($prior->hazards as $i => $hazard) {
            $left = $byPayments[$i + 1][1];
            self::assertEqualsWithDelta($hazard, $left / $alive, 1e-12, 'renewal ' . ($i + 1));
            $alive -= $left;
        }
        self::assertEqualsWithDelta($alive, $byPayments[13][0], 1e-9, 'The rest bill on past the twelfth renewal.');
    }

    public function testItWeighsAsThreeMonthsOfTheAccountsNewSubscribersAndFadesWithItsHistory(): void
    {
        // Businesses that do not differ: nothing but the months caps the weight.
        $same = self::STATS;
        $same['churn.1'] = ['p25' => 0.12, 'p50' => 0.12, 'p75' => 0.12];
        self::assertSame(INF, PaybackBenchmarkPrior::spreadCount($same));
        // 90 subscribers over the last month: 90 a month (measured over its one month of history).
        $young = self::history(90, 1.0);
        $prior = PaybackBenchmarkPrior::of($young, self::benchmark($same));
        self::assertNotNull($prior);
        $length = (float) PaybackBenchmarkPrior::historyMonths($young);
        $expectedIntake = 90 / max(7 * 86400 / History::MONTH_SECONDS, $length);
        self::assertEqualsWithDelta($expectedIntake, $prior->intake, 1e-9);
        self::assertSame(PaybackBenchmarkPrior::MONTHS, $prior->months);
        self::assertEqualsWithDelta(PaybackBenchmarkPrior::MONTHS * $expectedIntake, $prior->subscribers, 1e-9);

        // Nine months of history: half way through the fade, intake over the last three months.
        $mid = SyntheticHistory::subscriptions(270, static fn (Rng $r): float => 0.1, 40.0, 9, 5);
        $midLength = (float) PaybackBenchmarkPrior::historyMonths($mid);
        $midPrior = PaybackBenchmarkPrior::of($mid, self::benchmark($same));
        self::assertNotNull($midPrior);
        $fade = (PaybackBenchmarkPrior::FADE_TO_MONTHS - $midLength) / (PaybackBenchmarkPrior::FADE_TO_MONTHS - PaybackBenchmarkPrior::FADE_FROM_MONTHS);
        self::assertEqualsWithDelta(PaybackBenchmarkPrior::MONTHS * $fade, $midPrior->months, 1e-9);

        self::assertNull(PaybackBenchmarkPrior::of(SyntheticHistory::subscriptions(300, static fn (Rng $r): float => 0.1, 40.0, 14, 5), self::benchmark()),
            'Past FADE_TO_MONTHS of history the account stands on its own.');
        self::assertNull(PaybackBenchmarkPrior::of($young, []), 'No benchmark, no prior.');
    }

    public function testTheBenchmarksSpreadCapsWhatItStandsFor(): void
    {
        // p25 0.08, p75 0.15 around 0.12: sd 0.07 / 1.349, a beta of 0.12 x 0.88 / sd^2 - 1 subscribers.
        $sd = 0.07 / 1.3489795003921634;
        $count = 0.12 * 0.88 / ($sd * $sd) - 1;
        self::assertEqualsWithDelta($count, PaybackBenchmarkPrior::spreadCount(self::STATS), 1e-9);
        $prior = PaybackBenchmarkPrior::of(self::history(90, 1.0), self::benchmark());
        self::assertNotNull($prior);
        self::assertEqualsWithDelta($count, $prior->subscribers, 1e-9, '270 subscribers of three months are capped at the spread.');
        self::assertEqualsWithDelta($count / $prior->intake, $prior->months, 1e-9);
        $unordered = self::STATS;
        $unordered['churn.1'] = ['p25' => 0.13, 'p50' => 0.12, 'p75' => 0.15];
        $this->expectException(\InvalidArgumentException::class);
        PaybackBenchmarkPrior::spreadCount($unordered);
    }

    public function testAWeightAboveTheCapIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PaybackBenchmarkPrior::of(self::history(30, 1.0), self::benchmark(self::STATS, ['months' => 3.5]));
    }

    public function testAYoungAccountsCurveIsFittedWithTheBenchmarkAndSaysSo(): void
    {
        $h = self::history(60, 1.5, 11);
        $without = PaybackLearner::fit($h, PriorChain::standard(), $h->now);
        $with = PaybackLearner::fit($h, PriorChain::standard(), $h->now, self::benchmark());

        self::assertSame('constant', $without['subscriptions']['curve']['chosen']);
        self::assertNull($without['prior']['benchmark']);
        self::assertSame('sbg', $with['subscriptions']['curve']['chosen']);
        self::assertStringContainsString('shared benchmark', $with['subscriptions']['curve']['reason']);
        self::assertTrue($with['prior']['benchmark']['in_chosen_curve']);
        self::assertSame('payback.lifetime', $with['prior']['benchmark']['tool']);
        self::assertSame(12, $with['prior']['benchmark']['renewals']);
        // The fitted curve sits near the benchmark where the account has seen nothing (renewals 4-12).
        $hazards = ShiftedBetaGeometric::fromArray($with['subscriptions']['curve']['sbg'])->hazards(12);
        self::assertEqualsWithDelta(0.06, $hazards[8], 0.03);
        self::assertSame('used', PaybackLearning::described($with)['shared_benchmark']['state']);
        self::assertNull(PaybackLearning::described($without)['shared_benchmark']);
    }

    public function testAnAccountWhoseOwnBacktestsChooseTheCurveIsFittedAsWithoutTheBenchmark(): void
    {
        $h = SyntheticHistory::subscriptions(900, static fn (Rng $r): float => 0.1, 40.0, 14, 5);
        $model = PaybackLearner::fit($h, PriorChain::standard(), $h->now, self::benchmark());
        $without = PaybackLearner::fit($h, PriorChain::standard(), $h->now);
        self::assertNull($model['prior']['benchmark']);
        self::assertStringContainsString('backtests of your own history', (string) $model['prior']['benchmark_unused']);
        self::assertSame($without['subscriptions']['curve']['sbg'], $model['subscriptions']['curve']['sbg']);
        self::assertSame($without['subscriptions']['curve']['chosen'], $model['subscriptions']['curve']['chosen']);
        self::assertSame($without['backtest'], $model['backtest'], 'The backtests score the account\'s own history alone.');
        $model['prior']['benchmark_read'] = ['reason' => null, 'words' => ''];
        $said = PaybackBenchmarkPrior::described($model['prior']);
        self::assertSame('not_used', $said['state']);
        self::assertStringContainsString('backtests of your own history', $said['sentence']);
        self::assertSame('none', PaybackBenchmarkPrior::described(['benchmark' => null, 'benchmark_read' => ['reason' => 'contribute_to_read', 'words' => 'Contribute first.']])['state']);
        self::assertNull(PaybackBenchmarkPrior::described(['benchmark' => null, 'benchmark_read' => null]), 'Sharing off: nothing to say.');
        self::assertNull(PaybackBenchmarkPrior::described([]), 'A model stored before the benchmark says nothing.');
    }

    public function testABenchmarkReadAndNotBlendedShowsItsMedianChurnOfEachBand(): void
    {
        self::assertFalse(PaybackBenchmarkPrior::BLEND_BY_DEFAULT, 'The sealed run did not meet the ship rule: read, not blended.');
        $shown = PaybackBenchmarkPrior::shown(self::benchmark()['benchmark']);
        self::assertSame(['period' => '2026-H1', 'group_level' => 'all', 'churn' => ['1' => 0.12, '2-3' => 0.09, '4-12' => 0.06]], $shown);
        $said = PaybackBenchmarkPrior::described(['benchmark' => null, 'benchmark_read' => ['reason' => null, 'words' => '', 'shown' => $shown]]);
        self::assertSame('shown', $said['state']);
        self::assertStringContainsString('12% at the first renewal, 9% at renewals 2-3, 6% at renewals 4-12', $said['sentence']);
        self::assertStringContainsString('not blended', $said['sentence']);
        $gap = self::STATS;
        $gap['churn.2-3'] = null;
        self::assertSame(['1' => 0.12], PaybackBenchmarkPrior::shown(['stats' => $gap])['churn']);
        foreach ([['stats' => ['churn.1' => null]], ['stats' => ['churn.1' => ['p50' => 0.7]]], []] as $bad) {
            try {
                PaybackBenchmarkPrior::shown($bad);
                self::fail('Shown: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
