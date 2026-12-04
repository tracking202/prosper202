<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use PHPUnit\Framework\TestCase;
use Prosper202\Benchmarks\ContributorId;
use Prosper202\Benchmarks\Definitions\FatigueWear;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;
use Prosper202\Benchmarks\Group;
use Prosper202\Benchmarks\Month;
use Prosper202\Benchmarks\PayloadBuilder;
use Prosper202\Benchmarks\Rule\Band;
use Prosper202\Benchmarks\Rule\Grid;
use Prosper202\Benchmarks\ValueRefused;

/**
 * Every field of both definitions onto its contract grid or band, at the
 * edges, and every figure that fits none refused with the field's path:
 * nothing is clamped, defaulted or dropped (CLAUDE.md #4, #11).
 */
final class BucketingTest extends TestCase
{
    public function testFatigueFiguresBecomeTheContractValues(): void
    {
        $values = PayloadBuilder::values(new FatigueWear(), Figures::fatigue());

        $this->assertSame([
            'source_type' => 'social',
            'spend_band' => '5k-25k',
            'ads_band' => '25-99',
            'wear_by_age' => [
                '0-6' => ['median_weekly_change' => 0.02, 'iqr' => 0.31],
                '7-13' => ['median_weekly_change' => -0.07, 'iqr' => 0.4],
                '14-27' => null,
                '28-55' => null,
                '56+' => null,
            ],
            'weekday_ratio' => [1.02, 1.01, 0.98, 0.97, 1.0, 1.03, 0.99],
            'flags_graded_band' => '10-49',
            'flag_precision' => 0.65,
        ], $values);
    }

    public function testPaybackFiguresBecomeTheContractValues(): void
    {
        $values = PayloadBuilder::values(new PaybackLifetime(), Figures::payback());

        $this->assertSame([
            'source_type' => 'search',
            'price_band' => '20-50',
            'customers_band' => '200-999',
            'churn_by_tenure' => [1 => 0.125, 2 => 0.08, 3 => 0.06, '4-6' => 0.05, '7-12' => null, '13-24' => null],
            'revenue_kept' => [3 => 0.82, 6 => 0.7, 12 => null],
            'annual_share' => 0.15,
            'backtest_bias_band' => '-20..-5%',
        ], $values);
    }

    /** @return iterable<string, array{string, string, int|float, string}> */
    public static function bandEdges(): iterable
    {
        $cases = [
            ['spend_band', 0, '<1k'], ['spend_band', 999.99, '<1k'], ['spend_band', 1000, '1k-5k'], ['spend_band', 4999.99, '1k-5k'],
            ['spend_band', 5000, '5k-25k'], ['spend_band', 25000, '25k-100k'], ['spend_band', 99999.99, '25k-100k'], ['spend_band', 100000, '100k+'],
            ['ads_band', 5, '5-9'], ['ads_band', 9, '5-9'], ['ads_band', 10, '10-24'], ['ads_band', 24, '10-24'], ['ads_band', 25, '25-99'],
            ['ads_band', 99, '25-99'], ['ads_band', 100, '100+'], ['ads_band', 1000000, '100+'],
            ['flags_graded_band', 0, '0'], ['flags_graded_band', 1, '1-9'], ['flags_graded_band', 9, '1-9'], ['flags_graded_band', 10, '10-49'],
            ['flags_graded_band', 49, '10-49'], ['flags_graded_band', 50, '50+'],
        ];
        foreach ($cases as [$field, $figure, $label]) {
            yield 'fatigue ' . $field . ' ' . $figure => ['fatigue', $field, $figure, $label];
        }
        $cases = [
            ['price_band', 0, '<20'], ['price_band', 19.99, '<20'], ['price_band', 20, '20-50'], ['price_band', 50, '50-150'],
            ['price_band', 150, '150-500'], ['price_band', 499.99, '150-500'], ['price_band', 500, '500+'],
            ['customers_band', 20, '20-49'], ['customers_band', 49, '20-49'], ['customers_band', 50, '50-199'], ['customers_band', 199, '50-199'],
            ['customers_band', 200, '200-999'], ['customers_band', 999, '200-999'], ['customers_band', 1000, '1000+'],
            ['backtest_bias_band', -0.9, '<-20%'], ['backtest_bias_band', -0.2001, '<-20%'], ['backtest_bias_band', -0.2, '-20..-5%'],
            ['backtest_bias_band', -0.0501, '-20..-5%'], ['backtest_bias_band', -0.05, '-5..5%'], ['backtest_bias_band', 0.0, '-5..5%'],
            ['backtest_bias_band', 0.0499, '-5..5%'], ['backtest_bias_band', 0.05, '5..20%'], ['backtest_bias_band', 0.1999, '5..20%'],
            ['backtest_bias_band', 0.2, '>20%'], ['backtest_bias_band', 3.0, '>20%'],
        ];
        foreach ($cases as [$field, $figure, $label]) {
            yield 'payback ' . $field . ' ' . $figure => ['payback', $field, $figure, $label];
        }
    }

    /** @dataProvider bandEdges */
    public function testBandsTakeTheirLowerBoundAndStopBeforeTheNext(string $def, string $field, int|float $figure, string $label): void
    {
        $definition = $def === 'fatigue' ? new FatigueWear() : new PaybackLifetime();
        $this->assertSame($label, self::rule($definition, $field)->bucket($figure, $field));
    }

    public function testNoBacktestIsNone(): void
    {
        $this->assertSame('none', self::rule(new PaybackLifetime(), 'backtest_bias_band')->bucket(null, 'backtest_bias_band'));
    }

    /** @return iterable<string, array{float, float, float, float, float}> step, min, max, figure, expected */
    public static function gridPoints(): iterable
    {
        yield 'change 0.005 rounds away from zero' => [0.01, -1.0, 1.0, 0.005, 0.01];
        yield 'change -0.004' => [0.01, -1.0, 1.0, -0.004, 0.0];
        yield 'change at -1' => [0.01, -1.0, 1.0, -1.0, -1.0];
        yield 'change 1.004 rounds into range' => [0.01, -1.0, 1.0, 1.004, 1.0];
        yield 'iqr 2' => [0.01, 0.0, 2.0, 2.0, 2.0];
        yield 'precision 0.674' => [0.05, 0.0, 1.0, 0.674, 0.65];
        yield 'precision 0.675' => [0.05, 0.0, 1.0, 0.676, 0.7];
        yield 'churn 0.0026' => [0.005, 0.0, 1.0, 0.0026, 0.005];
        yield 'churn 0.0024' => [0.005, 0.0, 1.0, 0.0024, 0.0];
        yield 'churn 0.9976' => [0.005, 0.0, 1.0, 0.9976, 1.0];
        yield 'kept 4.996' => [0.01, 0.0, 5.0, 4.996, 5.0];
        yield 'share 0.124' => [0.05, 0.0, 1.0, 0.124, 0.1];
    }

    /** @dataProvider gridPoints */
    public function testGridsRoundToTheNearestPoint(float $step, float $min, float $max, float $figure, float $expected): void
    {
        $grid = new Grid($step, $min, $max);
        $got = $grid->bucket($figure, 'f');
        $this->assertSame($expected, $got);
        $this->assertTrue($grid->holds($got));
        $this->assertNotSame('-0.0', json_encode($got, JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return iterable<string, array{string, callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function refusals(): iterable
    {
        yield 'unknown source type' => ['fatigue', static fn (array $f) => ['source_type' => 'facebook.com'] + $f, 'source_type'];
        yield 'spend as text' => ['fatigue', static fn (array $f) => ['spend' => '12000'] + $f, 'spend_band'];
        yield 'negative spend' => ['fatigue', static fn (array $f) => ['spend' => -1] + $f, 'spend_band'];
        yield 'spend not finite' => ['fatigue', static fn (array $f) => ['spend' => NAN] + $f, 'spend_band'];
        yield 'ads as a float' => ['fatigue', static fn (array $f) => ['ads_with_spend' => 31.0] + $f, 'ads_band'];
        yield 'ads below the minimum band' => ['fatigue', static fn (array $f) => ['ads_with_spend' => 4] + $f, 'ads_band'];
        yield 'weekly change past -1' => ['fatigue', static fn (array $f) => array_replace_recursive($f, ['wear_by_age' => ['0-6' => ['median_weekly_change' => -1.2]]]), 'wear_by_age.0-6.median_weekly_change'];
        yield 'iqr past 2' => ['fatigue', static fn (array $f) => array_replace_recursive($f, ['wear_by_age' => ['7-13' => ['iqr' => 2.5]]]), 'wear_by_age.7-13.iqr'];
        yield 'an age band missing' => ['fatigue', static function (array $f) {
            unset($f['wear_by_age']['56+']);
            return $f;
        }, 'wear_by_age.56+'];
        yield 'an age band not in the contract' => ['fatigue', static fn (array $f) => array_replace_recursive($f, ['wear_by_age' => ['90+' => null]]), 'wear_by_age.90+'];
        yield 'an extra key in a wear cell' => ['fatigue', static fn (array $f) => array_replace_recursive($f, ['wear_by_age' => ['0-6' => ['ads' => 3]]]), 'wear_by_age.0-6.ads'];
        yield 'every age empty' => ['fatigue', static fn (array $f) => ['wear_by_age' => array_fill_keys(FatigueWear::AGES, null)] + $f, 'wear_by_age'];
        yield 'six weekdays' => ['fatigue', static fn (array $f) => ['weekday_ratio' => [1, 1, 1, 1, 1, 2]] + $f, 'weekday_ratio'];
        yield 'weekdays not adding to 7' => ['fatigue', static fn (array $f) => ['weekday_ratio' => [1, 1, 1, 1, 1, 1, 1.2]] + $f, 'weekday_ratio'];
        yield 'a weekday past 5' => ['fatigue', static fn (array $f) => ['weekday_ratio' => [5.5, 0.25, 0.25, 0.25, 0.25, 0.25, 0.25]] + $f, 'weekday_ratio.0'];
        yield 'precision with 1-9 graded' => ['fatigue', static fn (array $f) => ['flags_graded' => 9] + $f, 'flag_precision'];
        yield 'no precision with 10 graded' => ['fatigue', static fn (array $f) => ['flags_graded' => 10, 'flag_precision' => null] + $f, 'flag_precision'];
        yield 'precision past 1' => ['fatigue', static fn (array $f) => ['flag_precision' => 1.1] + $f, 'flag_precision'];
        yield 'a figure the definition does not send' => ['fatigue', static fn (array $f) => $f + ['campaign_name' => 'Spring sale'], 'figures.campaign_name'];
        yield 'a figure missing' => ['fatigue', static function (array $f) {
            unset($f['spend']);
            return $f;
        }, 'spend_band'];
        yield 'customers as text' => ['payback', static fn (array $f) => ['paying_customers' => '240'] + $f, 'customers_band'];
        yield 'churn past 1' => ['payback', static fn (array $f) => array_replace($f, ['churn_by_tenure' => ['1' => 1.2] + $f['churn_by_tenure']]), 'churn_by_tenure.1'];
        yield 'every tenure empty' => ['payback', static fn (array $f) => ['churn_by_tenure' => array_fill_keys(PaybackLifetime::TENURES, null)] + $f, 'churn_by_tenure'];
        yield 'kept past 5' => ['payback', static fn (array $f) => array_replace($f, ['kept_ratio' => ['12' => 5.2] + $f['kept_ratio']]), 'revenue_kept.12'];
        yield 'everyone gone in month 1 yet revenue kept' => ['payback', static fn (array $f) => array_replace($f, ['churn_by_tenure' => ['1' => 1.0] + $f['churn_by_tenure']]), 'revenue_kept.3'];
        yield 'annual share missing a value' => ['payback', static fn (array $f) => ['annual_share' => null] + $f, 'annual_share'];
        yield 'negative price' => ['payback', static fn (array $f) => ['monthly_revenue_per_customer' => -5.0] + $f, 'price_band'];
    }

    /**
     * @dataProvider refusals
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    public function testAFigureThatFitsNoBucketIsRefusedNamingItsField(string $def, callable $change, string $field): void
    {
        $definition = $def === 'fatigue' ? new FatigueWear() : new PaybackLifetime();
        $figures = $change($def === 'fatigue' ? Figures::fatigue() : Figures::payback());
        try {
            PayloadBuilder::values($definition, $figures);
            $this->fail('Built a payload from figures that fit no bucket.');
        } catch (ValueRefused $refused) {
            $this->assertSame($field, $refused->field, $refused->getMessage());
        }
    }

    public function testTheContributionCarriesOnlyTheContractEnvelope(): void
    {
        $id = ContributorId::make();
        $payload = PayloadBuilder::contribution(new FatigueWear(), Figures::fatigue(), '2026-11', Group::of('ecommerce', 'europe'), $id);
        $decoded = json_decode($payload->json, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['contributor_id', 'contribution'], array_keys($decoded));
        $this->assertSame(['tool', 'version', 'month', 'replaces', 'group', 'values'], array_keys($decoded['contribution']));
        $this->assertSame($id, $decoded['contributor_id']);
        $this->assertSame(['business_type' => 'ecommerce', 'region' => 'europe'], $decoded['contribution']['group']);
        $this->assertFalse($decoded['contribution']['replaces']);
        $this->assertSame(1, $decoded['contribution']['version']);
    }

    public function testTheBodyCarriesThePayloadBytesAfterTheIdentity(): void
    {
        $payload = PayloadBuilder::contribution(new PaybackLifetime(), Figures::payback(), '2026-10', Group::of('agency', 'global'), ContributorId::make());
        $identity = ['api_key' => 'k', 'install_hash' => 'h', 'p202_version' => '1.9.81'];
        $body = PayloadBuilder::body($identity, $payload->json);

        $this->assertStringContainsString(substr($payload->json, 1, -1), $body);
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($identity, $decoded['identity']);
        unset($decoded['identity']);
        $this->assertSame(json_decode($payload->json, true), $decoded);
    }

    public function testMonthsAndGroupsAndIdsAreRefusedWhenMalformed(): void
    {
        foreach (['2026-13', '2026-1', '2026-11-04', ''] as $month) {
            $this->assertFalse(Month::isMonth($month), $month);
        }
        $this->expectException(ValueRefused::class);
        Group::of('affiliates', 'europe');
    }

    public function testTheLastCompletedMonthIsTheAccountsZones(): void
    {
        // 2026-12-01 03:00 UTC is still 30 November in Los Angeles.
        $now = gmmktime(3, 0, 0, 12, 1, 2026);
        $this->assertSame('2026-11', Month::lastCompleted('UTC', $now));
        $this->assertSame('2026-10', Month::lastCompleted('America/Los_Angeles', $now));
        $this->assertSame('2025-12', Month::lastCompleted('UTC', gmmktime(0, 0, 0, 1, 15, 2026)));
    }

    private static function rule(object $definition, string $name): \Prosper202\Benchmarks\Rule\Rule
    {
        foreach ($definition->fields() as $field) {
            if ($field->name === $name) {
                return $field->rule;
            }
        }
        throw new \LogicException('No field ' . $name);
    }

    public function testBandKindsAreWhatTheFigureIs(): void
    {
        $spend = self::rule(new FatigueWear(), 'spend_band');
        $this->assertInstanceOf(Band::class, $spend);
        $this->assertSame(Band::MONEY, $spend->kind);
    }
}
