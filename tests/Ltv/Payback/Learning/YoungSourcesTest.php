<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\Learning\History;
use Prosper202\Ltv\Payback\Learning\PaybackLearner;
use Prosper202\Ltv\Payback\Learning\PaybackLearning;
use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;
use Prosper202\Ltv\Payback\Learning\YoungSources;

/**
 * A source in its first weeks: read as the account until its own history
 * comes in, moved and widened by how the account's past launches turned out
 * against their first weeks, and not judged on the account's figures alone.
 */
final class YoungSourcesTest extends TestCase
{
    private const int NOW = SyntheticHistory::NOW;
    private const int DAY = 86400;

    private const array SETTINGS = ['by' => 'ppc_account', 'gross_margin' => 0.8, 'horizon_months' => 60,
        'payback_window_months' => 12, 'target_ltv_cac' => 3.0, 'currency' => 'USD', 'now' => self::NOW];

    /** @var array<string, array<string, mixed>> */
    private static array $models = [];

    /**
     * An account billing since 30 months ago from source 1, four sources
     * launched into it 6 to 12 months ago that lose twice as many
     * subscribers, and source 20, nine days old.
     *
     * @return array<string, mixed>
     */
    private static function model(bool $launches): array
    {
        $key = $launches ? 'launches' : 'none';
        if (isset(self::$models[$key])) {
            return self::$models[$key];
        }
        $h = SyntheticHistory::subscriptions(1500, static fn (): float => 0.05, 50.0, 30, 3, static fn (): int => 1);
        if ($launches) {
            foreach ([11 => 12, 12 => 10, 13 => 8, 14 => 6] as $id => $months) {
                SyntheticHistory::subscriptions(120, static fn (): float => 0.12, 50.0, $months, $id,
                    static fn (): int => $id, $h);
            }
        }
        SyntheticHistory::subscriptions(25, static fn (): float => 0.12, 50.0, 0, 20, static fn (): int => 20, $h);

        return self::$models[$key] = PaybackLearner::fit($h, PriorChain::standard(), self::NOW);
    }

    /** @return array<string, mixed> */
    private static function row(int $id, float $spend, int $customers, int $trial = 0): array
    {
        return ['id' => $id, 'name' => "Source $id", 'spend' => $spend, 'new_customers' => $customers,
            'new_on_trial' => $trial, 'cac' => $spend / $customers, 'ltv' => 500.0, 'ltv_cac' => null,
            'ltv_cac_low' => null, 'ltv_cac_high' => null, 'payback_months' => null, 'payback_low' => null,
            'payback_high' => null, 'confidence' => null, 'verdict' => null, 'verdict_reason' => null,
            'problems' => null, 'customers_to_settle' => null,
            'measured' => ['arpa' => 50.0, 'refund_rate' => 0.0, 'logo_churn' => 0.05, 'other_currency_active' => 0]];
    }

    /** @return array<string, mixed> */
    private static function stored(array $model): array
    {
        return ['status' => 'fitted', 'message' => null, 'currency' => 'USD', 'model_version' => PaybackLearner::MODEL_VERSION,
            'fitted_at' => self::NOW - 3600, 'data_through' => self::NOW, 'fit_seconds' => 1.0, 'model' => $model];
    }

    public function testTooFewLaunchesLeaveNoShiftAndTheDefaultSpread(): void
    {
        $launch = static fn (int $id, float $s7, float $s14): array
            => ['id' => $id, 'first_seen' => 0, 'shift' => [7 => $s7, 14 => $s14]];
        self::assertSame(['basis' => 'default', 'shift' => [7 => 0.0, 14 => 0.0],
            'spread' => [7 => YoungSources::DEFAULT_SPREAD, 14 => YoungSources::DEFAULT_SPREAD]],
            YoungSources::summary([$launch(1, -0.5, -0.4), $launch(2, -0.3, -0.2)]));

        $xs = [-0.5, -0.3, -0.1, -0.3];
        $out = YoungSources::summary(array_map(static fn (int $i): array => $launch($i, $xs[$i], 0.0), array_keys($xs)));
        self::assertSame('launches', $out['basis']);
        // Four launches against one launch's worth of no shift.
        self::assertEqualsWithDelta(4 / 5 * -0.3, $out['shift'][7], 1e-6);
        $ss = 0.04 + 0.0 + 0.04 + 0.0;
        $between = ($ss + YoungSources::DEFAULT_SPREAD ** 2) / (3 + 1);
        self::assertEqualsWithDelta(sqrt($between * (1 + 1 / 5)), $out['spread'][7], 1e-6);
        self::assertSame(0.0, $out['shift'][14]);
    }

    public function testACorrectionReachesOnlyARecentLaunchInProportionToWhatItsOwnHistoryDoesNotCarry(): void
    {
        $model = ['now' => self::NOW, 'young_sources' => ['ppc_account' => [
            'first_seen' => [1 => self::NOW - 900 * self::DAY, 5 => self::NOW - 400 * self::DAY,
                6 => self::NOW - 3 * self::DAY, 7 => self::NOW - 10 * self::DAY, 8 => self::NOW - 20 * self::DAY],
            'account_first' => self::NOW - 900 * self::DAY,
            'launches' => [['id' => 2], ['id' => 3], ['id' => 4]],
            'basis' => 'launches', 'shift' => [7 => -0.4, 14 => -0.2], 'spread' => [7 => 0.5, 14 => 0.3],
        ]]];
        self::assertNull(YoungSources::correction($model, 'ppc_account', 1, 0.0), 'there from the start: no launch');
        self::assertNull(YoungSources::correction($model, 'ppc_account', 5, 0.0), 'launched over a year ago');
        self::assertNull(YoungSources::correction($model, 'campaign', 6, 0.0));

        $three = YoungSources::correction($model, 'ppc_account', 6, 0.0);
        self::assertSame([7, 3, true, 1.0], [(int) round(log($three['value']) / -0.4 * 7), $three['age_days'],
            $three['young'], $three['weight']], 'before day 7 it takes the day-7 read');
        $ten = YoungSources::correction($model, 'ppc_account', 7, 0.25);
        self::assertEqualsWithDelta(exp(0.75 * -0.4), $ten['value'], 1e-12);
        self::assertEqualsWithDelta($ten['value'] ** 2 * (exp((0.75 * 0.5) ** 2) - 1), $ten['variance'], 1e-12);
        self::assertTrue($ten['young']);
        $twenty = YoungSources::correction($model, 'ppc_account', 8, 0.6);
        self::assertEqualsWithDelta(exp(0.4 * -0.2), $twenty['value'], 1e-12);
        self::assertFalse($twenty['young'], 'its own cancellations carry most of its figures');
    }

    public function testPastLaunchesThatLostMoreThanTheirFirstWeeksShowedMoveAYoungSourceDown(): void
    {
        $with = self::model(true)['young_sources']['ppc_account'];
        self::assertSame('launches', $with['basis']);
        self::assertSame([11, 12, 13, 14], array_column($with['launches'], 'id'));
        self::assertLessThan(-0.15, $with['shift'][7], 'twice the churn is less than the account\'s value');
        $without = self::model(false)['young_sources']['ppc_account'];
        self::assertSame(['default', []], [$without['basis'], $without['launches']]);

        $young = PaybackLearning::apply(['rows' => [self::row(20, 1000.0, 10)], 'total' => [], 'summary' => []],
            self::stored(self::model(true)), self::SETTINGS)['rows'][0];
        self::assertTrue($young['learning']['young']['young']);
        self::assertSame('Based on your account until this source\'s first weeks come in, moved by how your 4 earlier'
            . ' launches turned out against their first weeks.', $young['learning']['young']['label']);
        self::assertLessThan(0.0, $young['learning']['young']['shift']);

        $alone = PaybackLearning::apply(['rows' => [self::row(20, 1000.0, 10)], 'total' => [], 'summary' => []],
            self::stored(self::model(false)), self::SETTINGS)['rows'][0];
        self::assertSame(['unsure', 'low'], [$alone['verdict'], $alone['confidence']],
            'on the account\'s figures alone a young source is not judged');
        self::assertSame('Not settled: Based on your account until this source\'s first weeks come in.',
            $alone['verdict_reason']);
        self::assertGreaterThan($young['ltv'], $alone['ltv'], 'no launches to move it');

        $old = PaybackLearning::apply(['rows' => [self::row(1, 1000.0, 10)], 'total' => [], 'summary' => []],
            self::stored(self::model(false)), self::SETTINGS)['rows'][0];
        self::assertNull($old['learning']['young']);
    }

    public function testACustomerOnTrialIsBoughtAtTheShareOfTrialsThatPays(): void
    {
        $model = self::model(false);
        $out = PaybackLearning::apply(['rows' => [self::row(1, 1000.0, 10, 6)], 'total' => [], 'summary' => []],
            self::stored($model), self::SETTINGS)['rows'][0];
        self::assertGreaterThan(0.0, $model['trial_conversion']);
        self::assertEqualsWithDelta(1000.0 / (10 + 6 * $model['trial_conversion']), $out['cac'], 1e-6);
    }

    public function testTheHistoryAsOfADateCountsASubscriptionStillOnTrialThenAsAPendingTrial(): void
    {
        $h = new History(self::NOW, 'USD');
        $signed = self::NOW - 60 * self::DAY;
        $paid = $signed + 14 * self::DAY;
        $sources = ['ppc_network' => 1, 'ppc_account' => 2, 'campaign' => 3];
        $h->addSubscription($paid, $paid, 0, false, 50.0, true, 0, false, 1, 1, $sources, null, null, $signed);
        $h->addSubscription($paid, $paid, 0, false, 50.0, false, 0, false, 2, 1, $sources);

        $during = $h->asOf($signed + 7 * self::DAY);
        self::assertSame(0, $during->subscriptions());
        self::assertSame([['start' => $signed, 'annual' => false, 'sources' => $sources]], $during->pendingTrials);
        self::assertSame([], $h->asOf($signed - self::DAY)->pendingTrials, 'not yet signed up');
        $after = $h->asOf($paid + self::DAY);
        self::assertSame([2, []], [$after->subscriptions(), $after->pendingTrials]);
        self::assertSame($signed, $after->subSigned[0]);
    }
    public function testOnlyTheMostRecentLaunchesAreReadSoAnAccountOfManyStaysWithinItsBudget(): void
    {
        $h = SyntheticHistory::subscriptions(1500, static fn (): float => 0.05, 50.0, 30, 3, static fn (): int => 1);
        for ($id = 100; $id < 100 + YoungSources::MAX_LAUNCHES + 3; $id++) {
            SyntheticHistory::subscriptions(40, static fn (): float => 0.08, 50.0, 6 + intdiv($id - 100, 4), $id,
                static fn (): int => $id, $h);
        }
        $fit = PaybackLearner::fit($h, PriorChain::standard(), self::NOW)['young_sources']['ppc_account'];
        $candidates = array_filter($fit['first_seen'], static fn (int $seen, int $id): bool => $id >= 100
            && $seen <= self::NOW - YoungSources::ENDED_AFTER_DAYS * self::DAY, ARRAY_FILTER_USE_BOTH);
        self::assertGreaterThan(YoungSources::MAX_LAUNCHES, count($candidates));
        arsort($candidates);
        $recent = array_keys(array_slice($candidates, 0, YoungSources::MAX_LAUNCHES, true));
        sort($recent);
        $read = array_column($fit['launches'], 'id');
        sort($read);
        self::assertSame($recent, $read);
    }
}
