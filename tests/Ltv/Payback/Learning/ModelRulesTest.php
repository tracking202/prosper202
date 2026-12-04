<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\Learning\Backtest;
use Prosper202\Ltv\Payback\Learning\EarlySignals;
use Prosper202\Ltv\Payback\Learning\History;
use Prosper202\Ltv\Payback\Learning\InputChecks;
use Prosper202\Ltv\Payback\Learning\PoissonRidge;
use Prosper202\Ltv\Payback\Learning\Prior\DefaultPrior;
use Prosper202\Ltv\Payback\Learning\Prior\NoSharedPool;
use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;
use Prosper202\Ltv\Payback\Learning\Prior\PriorSource;
use Prosper202\Ltv\Payback\Learning\SourceCredibility;
use Prosper202\Ltv\Payback\Learning\Subscriptions;

/**
 * The rules the payback model reads a history by: when a cancellation
 * counts, the recent renewal rate, the first-week signals, a source's
 * credibility and where each prior comes from.
 */
final class ModelRulesTest extends TestCase
{
    private const int NOW = SyntheticHistory::NOW;

    private static function one(int $start, int $end, bool $annual = false): History
    {
        $h = new History(self::NOW, 'USD');
        $h->addSubscription($start, $start, $end, $annual, 50.0, false, 0, false, 1, 1,
            ['ppc_network' => 1, 'ppc_account' => 1, 'campaign' => 1]);

        return $h;
    }

    public function testACancellationCountsOnlyOnceTheRenewalItSkippedHasCome(): void
    {
        $m = History::MONTH_SECONDS;
        // Paid three times (months 0, 1, 2), cancelled in the third month:
        // it left at the renewal due at month 3.
        $start = (int) (self::NOW - 5.2 * $m);
        $cancelled = (int) ($start + 2.5 * $m);
        $o = Subscriptions::observe(self::one($start, $cancelled), 0);
        self::assertSame(['payments' => 3, 'churned' => true, 'entered' => 0], $o);
        // The same cancellation with its renewal still to come is censored:
        // the customer paid for a month others have not reached the end of.
        $start = (int) (self::NOW - 2.7 * $m);
        $cancelled = (int) ($start + 2.5 * $m);
        $o = Subscriptions::observe(self::one($start, $cancelled), 0);
        self::assertSame(3, $o['payments']);
        self::assertFalse($o['churned']);
        self::assertFalse(Subscriptions::churned(self::one($start, $cancelled), 0));
    }

    public function testAnImportedSubscriptionIsObservedFromItsFirstRecordedPayment(): void
    {
        $m = History::MONTH_SECONDS;
        $h = new History(self::NOW, 'USD');
        $start = (int) (self::NOW - 10.5 * $m);
        $h->addSubscription($start, (int) ($start + 6.2 * $m), 0, false, 50.0, false, 0, false, 1, 1,
            ['ppc_network' => 1, 'ppc_account' => 1, 'campaign' => 1]);
        self::assertSame(['payments' => 11, 'churned' => false, 'entered' => 6], Subscriptions::observe($h, 0));
    }

    public function testRecentRenewalsCountTheRenewalsDueInTheWindow(): void
    {
        $m = History::MONTH_SECONDS;
        $h = self::one((int) (self::NOW - 12.5 * $m), 0);
        // Still billing after 12 renewals; those due in the last 180 days
        // are the 7th to the 12th (5.92 months).
        $r = Subscriptions::recentRenewals($h);
        self::assertSame(0.0, $r['events']);
        self::assertSame(6.0, $r['exposure']);
        self::assertEqualsWithDelta(Subscriptions::UNSEEN_EVENTS / 6, $r['rate'], 1e-12);
        // One that left at its 3rd renewal two months ago adds one event and one renewal due.
        $start = (int) (self::NOW - 5.0 * $m);
        $h->addSubscription($start, $start, (int) ($start + 2.5 * $m), false, 50.0, false, 0, false, 2, 1,
            ['ppc_network' => 1, 'ppc_account' => 1, 'campaign' => 1]);
        $r = Subscriptions::recentRenewals($h);
        self::assertSame(1.0, $r['events']);
        self::assertSame(9.0, $r['exposure']);
        // A yearly plan is not a monthly renewal.
        $h2 = self::one((int) (self::NOW - 13 * $m), 0, true);
        self::assertNull(Subscriptions::recentRenewals($h2)['rate']);
    }

    public function testFirstWeekSignalsNeedEnoughCancellationsAndCanBeTurnedOff(): void
    {
        $few = SyntheticHistory::subscriptions(40, static fn (): float => 0.1);
        $fit = EarlySignals::fit($few, array_fill(0, 24, 0.1));
        self::assertNull($fit['model']);
        self::assertStringContainsString('Fewer than ' . EarlySignals::MIN_EVENTS, $fit['reason']);
        $off = EarlySignals::off($few);
        self::assertNull($off['model']);
        self::assertSame('First-week signals are off.', $off['reason']);
    }

    public function testFirstWeekSignalsThatPredictNothingAreLeftOut(): void
    {
        // The first weeks differ, and churn depends on none of it.
        $signals = static fn ($rng): array => [$rng->uniform() < 0.3, $rng->uniform() < 0.2 ? 1 : 0,
            $rng->uniform() < 0.1, $rng->uniform() < 0.5 ? 50.0 : 30.0];
        $h = SyntheticHistory::subscriptions(3000, static fn (): float => 0.1, 50.0, 30, 21, null, null, $signals);
        $fit = EarlySignals::fit($h, array_fill(0, 40, 0.1));
        self::assertNotNull($fit['model']);
        self::assertGreaterThanOrEqual(30.0, $fit['lambda'], 'a signal-free book should be fitted under a heavy penalty');
    }

    public function testFirstWeekSignalsThatPredictAreKept(): void
    {
        // An early refund triples churn: one subscriber at a time, so each
        // one's churn follows its own signal.
        $h = new History(SyntheticHistory::NOW, 'USD');
        for ($i = 0; $i < 3000; $i++) {
            $refund = ($i * 7919) % 10 < 3;
            SyntheticHistory::subscriptions(1, static fn (): float => $refund ? 0.3 : 0.1, 50.0, 30, 1000 + $i, null, $h,
                static fn (): array => [false, 0, $refund, 50.0]);
        }
        $fit = EarlySignals::fit($h, array_fill(0, 40, 0.15));
        self::assertNotNull($fit['model']);
        self::assertLessThan(300.0, $fit['lambda']);
        $index = array_search('refund_first_week', EarlySignals::FEATURES, true);
        self::assertGreaterThan(0.0, $fit['model']['coefficients'][$index + 1]);
    }

    public function testMixedSurvivalOfOneMultiplierIsTheCurvesOwn(): void
    {
        $hazards = [0.2, 0.15, 0.1, 0.1];
        self::assertSame(Subscriptions::survival($hazards, 4), EarlySignals::mixedSurvival($hazards, [1.0], 4));
        // A mixture averages survival, not hazards: more survive than at the mean multiplier.
        $mixed = EarlySignals::mixedSurvival($hazards, [0.5, 1.5], 4)[4];
        self::assertGreaterThan(Subscriptions::survival($hazards, 4)[4], $mixed);
    }

    /** Trial x1.65, a first-week refund x e, each other payment day x0.82. */
    private static function ridge(): PoissonRidge
    {
        return new PoissonRidge([0.0, 0.5, 1.0, -0.2, 0.0], [0.0, 0.0, 0.0, 0.0], [1.0, 1.0, 1.0, 1.0],
            array_fill(0, 5, array_fill(0, 5, 0.0)), 1.0);
    }

    /**
     * $n monthly subscriptions begun $ago seconds before now, every $every-th
     * with a refund $refundAt seconds into its first week.
     */
    private static function week(History $h, int $n, int $ago, int $every = 0, int $refundAt = 4 * 86400): void
    {
        $base = $h->subscriptions();
        for ($i = 0; $i < $n; $i++) {
            $refund = $every > 0 && $i % $every === 0 && $ago > $refundAt;
            $h->addSubscription($h->now - $ago, $h->now - $ago, 0, false, 50.0, false, 0, $refund, $base + $i + 1, 1,
                ['ppc_network' => 1, 'ppc_account' => 1, 'campaign' => 1], $refund ? $refundAt : -1, []);
        }
    }

    public function testAMixtureKeepsItsGroupsMeanItsFewHighestMultipliersIncluded(): void
    {
        $h = new History(self::NOW, 'USD');
        self::week($h, 100, 60 * 86400, 16);
        $members = range(0, 99);
        $mixture = EarlySignals::mixture($h, self::ridge(), 50.0, $members);
        self::assertCount(EarlySignals::MIXTURE_POINTS, $mixture);
        // 7 of 100 refunded (0, 16, ..., 96): mean 0.93 + 0.07e.
        self::assertEqualsWithDelta(0.93 + 0.07 * M_E, array_sum($mixture) / count($mixture), 1e-5);
        self::assertSame(1.0, $mixture[0]);
        self::assertGreaterThan(1.0, $mixture[count($mixture) - 1]);
    }

    public function testAFirstWeekStillRunningCountsAsWhatItMayYetShow(): void
    {
        $h = new History(self::NOW, 'USD');
        // The account's finished weeks: 30 of 100 refunded, each on day 4.
        self::week($h, 100, 60 * 86400, 10);
        self::week($h, 20, 60 * 86400);
        $stats = EarlySignals::weekStats($h);
        self::assertEqualsWithDelta(10 / 120, $stats['refund'], 1e-12);
        $p = 10 / 120;
        $ridge = self::ridge();
        $young = $h->subscriptions();
        self::week($h, 1, 86400);
        $late = $h->subscriptions();
        self::week($h, 1, 5 * 86400);
        $seen = $h->subscriptions();
        self::week($h, 1, 5 * 86400, 1);
        // A day in, no refund yet: one may still come, with the account's chance (none of its refunds come so soon).
        $out = EarlySignals::outcomes($h, $ridge, 50.0, $young, $stats);
        self::assertCount(2, $out);
        self::assertEqualsWithDelta($p, $out[1][1], 1e-12);
        self::assertEqualsWithDelta(M_E * $out[0][0], $out[1][0], 1e-9);
        // Five days in: every refund the account has had came by day 4, so none is still coming.
        self::assertEqualsWithDelta(0.0, EarlySignals::outcomes($h, $ridge, 50.0, $late, $stats)[1][1], 1e-12);
        // A refund already seen is certain.
        self::assertSame([[M_E, 1.0]], EarlySignals::outcomes($h, $ridge, 50.0, $seen, $stats));
        // The days still to come carry the account's other payments: none here.
        self::assertSame(0.0, $out[0][0] - 1.0);
        // So a group read only from its first days does not read as never refunding.
        $mean = array_sum(EarlySignals::mixture($h, $ridge, 50.0, [$young])) / 1;
        self::assertEqualsWithDelta((1 - $p) + $p * M_E, $mean, 1e-5);
        self::assertSame(1.0, EarlySignals::seen($h, 0));
        self::assertEqualsWithDelta(1 / 7, EarlySignals::seen($h, $young), 1e-12);
    }

    public function testTrialsNotYetPaidCountInTheirGroupsMixtureAtTheShareThatPays(): void
    {
        $h = new History(self::NOW, 'USD');
        self::week($h, 10, 60 * 86400);
        for ($i = 0; $i < 3; $i++) {
            $h->addSubscription(self::NOW - 90 * 86400, self::NOW - 90 * 86400, 0, false, 50.0, true, 0, false, 100 + $i,
                1, ['ppc_network' => 1, 'ppc_account' => 2, 'campaign' => 1]);
        }
        $h->trialsUnpaid = 1;
        // 3 trials paid, 1 did not: (3 + 1) / (3 + 1 + 1 + 1).
        self::assertEqualsWithDelta(4 / 6, $h->trialConversion(), 1e-12);
        $h->addPendingTrial(self::NOW - 3 * 86400, false, ['ppc_network' => 1, 'ppc_account' => 1, 'campaign' => 1]);
        $without = EarlySignals::mixture($h, self::ridge(), 50.0, range(0, 9));
        $with = EarlySignals::mixture($h, self::ridge(), 50.0, range(0, 9), 1);
        self::assertSame(1.0, array_sum($without) / count($without));
        // Ten paid at 1 and two thirds of a trial at e^0.5.
        $expected = (10 + 4 / 6 * exp(0.5)) / (10 + 4 / 6);
        self::assertEqualsWithDelta($expected, array_sum($with) / count($with), 1e-5);
    }

    public function testATrialCountsTowardConversionOnlyOnceItHasHadTheTimeToEndEitherWay(): void
    {
        $src = static fn (int $id): array => ['ppc_network' => 1, 'ppc_account' => $id, 'campaign' => 1];
        $old = self::NOW - (History::TRIAL_RESOLVED_DAYS + 5) * 86400;
        $recent = self::NOW - 10 * 86400;
        $h = new History(self::NOW, 'USD');
        // Source 1: two old trials paid, one old trial ended unpaid; a recent trial paid and one ended unpaid.
        foreach ([$old, $old, $recent] as $i => $signed) {
            $h->addSubscription($signed + 14 * 86400, $signed + 14 * 86400, 0, false, 50.0, true, 0, false, $i, 1, $src(1),
                null, null, $signed);
        }
        $h->addUnpaidTrial($old, $old + 10 * 86400, false, $src(1));
        $h->addUnpaidTrial($recent, $recent + 3 * 86400, false, $src(1));
        // Source 2: one old trial ended unpaid.
        $h->addUnpaidTrial($old, $old + 5 * 86400, false, $src(2));

        self::assertSame(2, $h->trialsUnpaid);
        // Two paid of four ended, one of each added: (2 + 1) / (2 + 2 + 2).
        self::assertEqualsWithDelta(3 / 6, $h->trialConversion(), 1e-12);
        self::assertSame([1 => [[1.0, 1.0], [1.0, 1.0], [0.0, 1.0]], 2 => [[0.0, 1.0]]], $h->trialOutcomes('ppc_account'));
        // The ended ones ran 14 days to their first payment (twice), and 10 and 5 days unpaid.
        self::assertSame(['paid' => [14 * 86400, 14 * 86400], 'unpaid' => [10 * 86400, 5 * 86400]], $h->trialDurations());
        $timing = \Prosper202\Ltv\Payback\Learning\PaybackLearner::trialTiming($h);
        self::assertSame([2, 2], array_slice($timing['paid']['longer'], 12, 2), 'both still running on days 12 and 13');
        self::assertSame(0, $timing['paid']['longer'][14]);
        self::assertSame([2, 1, 1, 0], [$timing['unpaid']['longer'][4], $timing['unpaid']['longer'][5],
            $timing['unpaid']['longer'][9], $timing['unpaid']['longer'][10]]);

        // Before they ended, the recent unpaid trial and the recent paid one were both pending.
        $then = $h->asOf($recent + 86400);
        $pending = ['start' => $recent, 'annual' => false, 'sources' => $src(1)];
        self::assertSame([$pending, $pending], array_values(array_filter(
            $then->pendingTrials, static fn (array $p): bool => $p['start'] === $recent)));
        self::assertSame(0, $then->trialsUnpaid, 'the old unpaid trials had ended, but not yet had the time to count');
        self::assertSame(2, $h->asOf(self::NOW - 86400)->trialsUnpaid);
        $earlier = $h->asOf($old + 2 * 86400);
        self::assertSame(0, $earlier->trialsUnpaid);
        self::assertCount(4, $earlier->pendingTrials, 'the two old paid trials and the two old unpaid ones');
    }

    public function testTheHistoryAsOfADateSeesTheFirstWeekOnlyAsFarAsItHadGone(): void
    {
        $h = new History(self::NOW, 'USD');
        $start = self::NOW - 60 * 86400;
        $h->addSubscription($start, $start, 0, false, 50.0, false, 2, true, 1, 1,
            ['ppc_network' => 1, 'ppc_account' => 1, 'campaign' => 1], 4 * 86400, [1, 5]);
        $early = $h->asOf($start + 2 * 86400);
        self::assertSame([false, 1, -1, [1]], [$early->subRefund7[0], $early->subOrders7[0], $early->subRefundAt[0],
            $early->subOrderDays[0]]);
        $later = $h->asOf($start + 8 * 86400);
        self::assertSame([true, 2, 4 * 86400, [1, 5]], [$later->subRefund7[0], $later->subOrders7[0],
            $later->subRefundAt[0], $later->subOrderDays[0]]);
        // Without the week's times, the flags are taken as seen at once.
        $h->addSubscription($start, $start, 0, false, 50.0, false, 1, true, 2, 1,
            ['ppc_network' => 1, 'ppc_account' => 1, 'campaign' => 1]);
        self::assertSame([0, [1]], [$h->subRefundAt[1], $h->subOrderDays[1]]);
    }

    public function testAMonthWithNextToNoPaymentsBetweenFullOnesAndNoRefundsAtAllAreFlagged(): void
    {
        $h = new History(self::NOW, 'USD');
        $now = History::block(self::NOW);
        for ($b = $now - 20; $b < $now; $b++) {
            $h->paymentsByBlock[$b] = 100;
        }
        self::assertNull(InputChecks::run($h)['data_gap']);
        self::assertNotNull(InputChecks::run($h)['refunds_missing'], '2000 payments over 20 months, none refunded');
        $h->refundsByBlock[$now - 3] = 1;
        self::assertNull(InputChecks::run($h)['refunds_missing']);

        $h->paymentsByBlock[$now - 6] = 24;
        $gap = InputChecks::run($h)['data_gap'];
        self::assertSame([gmdate('Y-m-d', History::blockStart($now - 6))], $gap['months']);
        $h->paymentsByBlock[$now - 6] = 25;
        self::assertNull(InputChecks::run($h)['data_gap'], 'a quarter of its neighbours is not empty');
        // The month now is in is still filling, and the last complete one has no month after it.
        $h->paymentsByBlock[$now - 1] = 1;
        $h->paymentsByBlock[$now] = 1;
        self::assertNull(InputChecks::run($h)['data_gap']);

        $short = new History(self::NOW, 'USD');
        for ($b = $now - 11; $b < $now; $b++) {
            $short->paymentsByBlock[$b] = 100;
        }
        self::assertNull(InputChecks::run($short)['refunds_missing'], 'under a year of history');
    }

    public function testASeasonIsIndexedOnlyAgainstTheSameMonthOfAnotherYear(): void
    {
        $build = static function (int $months): History {
            $h = new History(self::NOW, 'USD');
            $rng = new \Prosper202\Ltv\Payback\Learning\Rng(5);
            $period = History::MONTH_SECONDS;
            for ($i = 0; $i < 6000; $i++) {
                $start = (int) (self::NOW - $rng->uniform() * $months * $period);
                $month = (int) gmdate('n', $start);
                $p = in_array($month, [9, 10, 11], true) ? 0.2 : 0.08;
                $payments = 1;
                $end = 0;
                while ($start + $payments * $period <= self::NOW) {
                    if ($rng->uniform() < $p) {
                        $end = (int) ($start + ($payments - 0.5) * $period);
                        break;
                    }
                    $payments++;
                }
                $h->addSubscription($start, $start, $end, false, 50.0, false, 0, false, $i + 1, $month,
                    ['ppc_network' => 1, 'ppc_account' => 1, 'campaign' => 1]);
            }

            return $h;
        };
        $cum = EarlySignals::cumulative(array_fill(0, 40, 0.1));
        $short = $build(11);
        $none = SourceCredibility::seasons($short, array_fill(0, $short->subscriptions(), 1.0), $cum);
        self::assertNull($none['k'], 'under a year: no month has been seen twice');
        self::assertSame([], $none['groups']);

        $long = $build(30);
        $index = SourceCredibility::seasons($long, array_fill(0, $long->subscriptions(), 1.0), $cum);
        self::assertSame(SourceCredibility::SEASON_TENURE, $index['tenure']);
        self::assertCount(12, $index['groups']);
        $autumn = SourceCredibility::relative($index, 10, 0.0)['value'];
        $spring = SourceCredibility::relative($index, 4, 0.0)['value'];
        self::assertGreaterThan(1.6, $autumn / $spring, 'October cohorts churn faster than April ones');
    }

    public function testAnUnseenSourceTakesTheAccountsFigureWithTheWholeSpread(): void
    {
        $est = SourceCredibility::estimate([1 => [[1.4, 30.0], [1.2, 20.0]], 2 => [[0.8, 30.0], [0.7, 25.0]]], 1.0);
        $unseen = SourceCredibility::relative($est, 99, 0.01);
        self::assertSame(1.0, $unseen['value']);
        self::assertSame(0.0, $unseen['z']);
        $seen = SourceCredibility::relative($est, 1, 0.01);
        self::assertGreaterThan(1.0, $seen['value']);
        self::assertLessThan($unseen['variance'], $seen['variance']);
    }

    public function testPriorsComeFromTheLastSourceThatAnswersAndTheSharedSlotAnswersNothing(): void
    {
        $standard = PriorChain::standard();
        self::assertSame(['default', 'shared_pool'], $standard->names());
        self::assertSame('default', $standard->churnCurve()['source']);
        $pool = new NoSharedPool();
        self::assertNull($pool->churnCurve());
        self::assertNull($pool->repeatPurchases());
        self::assertNull($pool->spend());

        $benchmark = new class implements PriorSource {
            public function name(): string
            {
                return 'benchmark';
            }

            public function churnCurve(): ?array
            {
                return ['mean' => [0.1, 2.0], 'sd' => [0.5, 0.5]];
            }

            public function repeatPurchases(): ?array
            {
                return null;
            }

            public function spend(): ?array
            {
                return ['mean' => [0.0], 'sd' => [1.0, 1.0]];
            }
        };
        $chain = new PriorChain(new DefaultPrior(), $benchmark);
        self::assertSame('benchmark', $chain->churnCurve()['source']);
        self::assertSame('default', $chain->repeatPurchases()['source']);
        $this->expectException(\UnexpectedValueException::class);
        $chain->spend();
    }
    /**
     * Scored backtest points of the sBG curve: each a forecast of 100 against
     * an actual off by exp($error), with the spread the model gave it.
     *
     * @param list<float> $errors
     * @return list<array<string, mixed>>
     */
    private static function points(array $errors, float $sd): array
    {
        return array_map(static fn (float $e): array => ['horizon' => 3, 'actual' => 100 * exp($e),
            'sbg' => ['forecast' => 100.0, 'sd' => $sd]], $errors);
    }

    public function testABiasIsCorrectedAsFarAsItsEvidenceGoes(): void
    {
        $steady = [];
        for ($i = 0; $i < 30; $i++) {
            $steady[] = log(1.2) + ($i % 2 === 0 ? 0.001 : -0.001);
        }
        [$bias] = Backtest::correction(self::points($steady, 0.1), 'sbg');
        self::assertEqualsWithDelta(1.2, $bias['factor'], 0.002, 'thirty steady points: the whole bias');
        self::assertGreaterThan(0.99, $bias['z']);

        [$bias] = Backtest::correction(self::points([0.6, -0.2, 0.5, -0.17], 0.1), 'sbg');
        self::assertGreaterThan(1.0, $bias['factor']);
        self::assertLessThan(1.05, $bias['factor'], 'four scattered points: little of a 20% mean');
        self::assertLessThan(0.2, $bias['z']);

        [$bias, $calibration] = Backtest::correction(self::points([0.2, 0.2, 0.2], 0.1), 'sbg');
        self::assertNull($bias, 'fewer than four points: no correction');
        self::assertSame(['too_few', 1.0], [$calibration['basis'], $calibration['factor']]);
    }

    public function testRangesThatHeldTooFewAreWidenedBySplitConformal(): void
    {
        $wide = [];
        $narrow = [];
        for ($i = 0; $i < 20; $i++) {
            $wide[] = $i % 2 === 0 ? 0.3 : -0.3;
            $narrow[] = $i % 2 === 0 ? 0.05 : -0.05;
        }
        [, $calibration] = Backtest::correction(self::points($wide, 0.1), 'sbg');
        self::assertSame('conformal', $calibration['basis']);
        self::assertSame(0.0, $calibration['coverage_before']);
        self::assertEqualsWithDelta(3.0 / Backtest::Z80, $calibration['factor'], 1e-6, 'errors three spreads wide');

        [, $calibration] = Backtest::correction(self::points($narrow, 0.1), 'sbg');
        self::assertSame([1.0, 1.0], [$calibration['factor'], $calibration['coverage_before']], 'ranges that held stay');

        [, $calibration] = Backtest::correction(self::points(array_slice($wide, 0, 9), 0.1), 'sbg');
        self::assertSame(['too_few', 1.0], [$calibration['basis'], $calibration['factor']]);
    }
}
