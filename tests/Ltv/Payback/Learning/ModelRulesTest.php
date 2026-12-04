<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\Learning\Backtest;
use Prosper202\Ltv\Payback\Learning\EarlySignals;
use Prosper202\Ltv\Payback\Learning\History;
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
