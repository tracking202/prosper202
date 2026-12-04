<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use PHPUnit\Framework\TestCase;
use Prosper202\Benchmarks\ContributorId;
use Prosper202\Benchmarks\Definitions\FatigueWear;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;
use Prosper202\Benchmarks\Group;
use Prosper202\Benchmarks\Period;
use Prosper202\Benchmarks\Definition;
use Prosper202\Benchmarks\Rule\Rule;
use Prosper202\Benchmarks\PayloadBuilder;
use Prosper202\Benchmarks\Rule\Band;
use Prosper202\Benchmarks\Rule\Grid;
use Prosper202\Benchmarks\ValueRefused;

/**
 * Every field of both definitions onto its contract grid or band (contract
 * v2), at the edges, and every figure that fits none refused with the field's path:
 * nothing is clamped, defaulted or dropped (CLAUDE.md #4, #11).
 */
final class BucketingTest extends TestCase
{
    public function testFatigueFiguresBecomeTheContractValues(): void
    {
        $this->assertSame([
            'group' => ['source_type' => 'social'],
            'values' => ['wear_by_age' => ['0-13' => 0.02, '14-41' => -0.08, '42+' => null]],
        ], PayloadBuilder::bucket(new FatigueWear(), Figures::fatigue()));
    }

    public function testPaybackFiguresBecomeTheContractValues(): void
    {
        $this->assertSame([
            'group' => ['source_type' => 'search', 'price_band' => '<50'],
            'values' => ['churn' => ['1' => 0.12, '2-3' => 0.08, '4-12' => null], 'revenue_kept_12' => 0.6],
        ], PayloadBuilder::bucket(new PaybackLifetime(), Figures::payback()));
    }

    /** @return iterable<string, array{int|float, string}> */
    public static function priceEdges(): iterable
    {
        foreach ([[0, '<50'], [49.99, '<50'], [50, '50-200'], [199.99, '50-200'], [200, '200+'], [1e6, '200+']] as [$figure, $label]) {
            yield 'price ' . $figure => [$figure, $label];
        }
    }

    /** @dataProvider priceEdges */
    public function testPriceBandsTakeTheirLowerBoundAndStopBeforeTheNext(int|float $figure, string $label): void
    {
        $this->assertSame($label, self::groupRule(new PaybackLifetime(), 'price_band')->bucket($figure, 'price_band'));
    }

    /** The contract's grids: every edge, the rounding between points, and the step. */
    public function testTheDefinitionsUseTheContractGrids(): void
    {
        $wear = self::rule(new FatigueWear(), 'wear_by_age');
        $this->assertSame(['0-13' => -0.4, '14-41' => 0.2, '42+' => 0.02], $wear->bucket(['0-13' => -0.40, '14-41' => 0.2049, '42+' => 0.0101], 'wear_by_age'));
        $this->assertSame(['0-13' => -0.02, '14-41' => 0.0, '42+' => null], $wear->bucket(['0-13' => -0.0101, '14-41' => -0.0099, '42+' => null], 'wear_by_age'));
        $churn = self::rule(new PaybackLifetime(), 'churn');
        $this->assertSame(['1' => 0.6, '2-3' => 0.0, '4-12' => 0.01], $churn->bucket(['1' => 0.6049, '2-3' => 0.0049, '4-12' => 0.005], 'churn'));
        $kept = self::rule(new PaybackLifetime(), 'revenue_kept_12');
        $this->assertSame(3.0, $kept->bucket(3.024, 'revenue_kept_12'));
        $this->assertSame(0.05, $kept->bucket(0.025, 'revenue_kept_12'));
        $this->assertNull($kept->bucket(null, 'revenue_kept_12'));
    }

    /** The contract's F: the numeric fields each release publishes. */
    public function testTheStatFieldsAreTheContractsF(): void
    {
        $this->assertSame(['wear_by_age.0-13', 'wear_by_age.14-41', 'wear_by_age.42+'], PayloadBuilder::statFields(new FatigueWear()));
        $this->assertSame(['churn.1', 'churn.2-3', 'churn.4-12', 'revenue_kept_12'], PayloadBuilder::statFields(new PaybackLifetime()));
    }

    /** @return iterable<string, array{float, float, float, float, float}> step, min, max, figure, expected */
    public static function gridPoints(): iterable
    {
        yield 'wear 0.01 rounds away from zero' => [0.02, -0.40, 0.20, 0.01, 0.02];
        yield 'wear -0.0099' => [0.02, -0.40, 0.20, -0.0099, 0.0];
        yield 'wear at -0.40' => [0.02, -0.40, 0.20, -0.40, -0.4];
        yield 'wear 0.209 rounds into range' => [0.02, -0.40, 0.20, 0.209, 0.2];
        yield 'wear -0.4099 rounds into range' => [0.02, -0.40, 0.20, -0.4099, -0.4];
        yield 'churn 0.0051' => [0.01, 0.0, 0.60, 0.0051, 0.01];
        yield 'churn 0.0049' => [0.01, 0.0, 0.60, 0.0049, 0.0];
        yield 'churn 0.6049' => [0.01, 0.0, 0.60, 0.6049, 0.6];
        yield 'kept 2.974' => [0.05, 0.0, 3.0, 2.974, 2.95];
        yield 'kept 2.976' => [0.05, 0.0, 3.0, 2.976, 3.0];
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
        yield 'a source type v1 had' => ['fatigue', static fn (array $f) => ['source_type' => 'push'] + $f, 'source_type'];
        yield 'weekly change past -0.40' => ['fatigue', static fn (array $f) => array_replace_recursive($f, ['wear_by_age' => ['0-13' => -0.42]]), 'wear_by_age.0-13'];
        yield 'weekly change past 0.20' => ['fatigue', static fn (array $f) => array_replace_recursive($f, ['wear_by_age' => ['42+' => 0.211]]), 'wear_by_age.42+'];
        yield 'weekly change as text' => ['fatigue', static fn (array $f) => array_replace_recursive($f, ['wear_by_age' => ['0-13' => '0.02']]), 'wear_by_age.0-13'];
        yield 'weekly change not finite' => ['fatigue', static fn (array $f) => array_replace_recursive($f, ['wear_by_age' => ['0-13' => NAN]]), 'wear_by_age.0-13'];
        yield 'an age band missing' => ['fatigue', static function (array $f) {
            unset($f['wear_by_age']['42+']);
            return $f;
        }, 'wear_by_age.42+'];
        yield 'an age band of v1' => ['fatigue', static fn (array $f) => array_replace_recursive($f, ['wear_by_age' => ['0-6' => null]]), 'wear_by_age.0-6'];
        yield 'every age empty' => ['fatigue', static fn (array $f) => ['wear_by_age' => array_fill_keys(FatigueWear::AGES, null)] + $f, 'wear_by_age'];
        yield 'a figure the definition does not read' => ['fatigue', static fn (array $f) => $f + ['campaign_name' => 'Spring sale'], 'figures.campaign_name'];
        yield 'spend, a v1 figure' => ['fatigue', static fn (array $f) => $f + ['spend' => 12000.0], 'figures.spend'];
        yield 'a figure missing' => ['fatigue', static function (array $f) {
            unset($f['source_type']);
            return $f;
        }, 'source_type'];
        yield 'churn past 0.60' => ['payback', static fn (array $f) => array_replace($f, ['churn' => ['1' => 0.61] + $f['churn']]), 'churn.1'];
        yield 'negative churn' => ['payback', static fn (array $f) => array_replace($f, ['churn' => ['2-3' => -0.01] + $f['churn']]), 'churn.2-3'];
        yield 'a tenure of v1' => ['payback', static fn (array $f) => array_replace($f, ['churn' => ['13-24' => null] + $f['churn']]), 'churn.13-24'];
        yield 'kept past 3' => ['payback', static fn (array $f) => ['revenue_kept_12' => 3.03] + $f, 'revenue_kept_12'];
        yield 'every churn and kept empty' => ['payback', static fn (array $f) => ['churn' => array_fill_keys(PaybackLifetime::TENURES, null), 'revenue_kept_12' => null] + $f, 'revenue_kept_12'];
        yield 'churn 0.60 in month 1 yet more revenue kept' => ['payback', static fn (array $f) => array_replace($f, ['churn' => ['1' => 0.6] + $f['churn'], 'revenue_kept_12' => 1.05]), 'revenue_kept_12'];
        yield 'negative price' => ['payback', static fn (array $f) => ['monthly_revenue_per_customer' => -5.0] + $f, 'price_band'];
        yield 'price as text' => ['payback', static fn (array $f) => ['monthly_revenue_per_customer' => '49.99'] + $f, 'price_band'];
        yield 'price not finite' => ['payback', static fn (array $f) => ['monthly_revenue_per_customer' => INF] + $f, 'price_band'];
        yield 'paying customers is a gate, revenue a v1 figure' => ['payback', static fn (array $f) => $f + ['revenue' => 1.0], 'figures.revenue'];
    }

    public function testThePossibleEdgesAreNotRefused(): void
    {
        $atEdge = array_replace(Figures::payback(), ['churn' => ['1' => 0.6, '2-3' => null, '4-12' => null], 'revenue_kept_12' => 1.0]);
        $this->assertSame(1.0, PayloadBuilder::bucket(new PaybackLifetime(), $atEdge)['values']['revenue_kept_12']);
        $onlyKept = array_replace(Figures::payback(), ['churn' => array_fill_keys(PaybackLifetime::TENURES, null)]);
        $this->assertSame(0.6, PayloadBuilder::bucket(new PaybackLifetime(), $onlyKept)['values']['revenue_kept_12']);
    }

    /** @return iterable<string, array{string, callable(array<string, mixed>): array<string, mixed>, bool}> */
    public static function gates(): iterable
    {
        yield 'fatigue at the minimum' => ['fatigue', static fn (array $f) => ['ads_with_spend' => 5, 'days_of_data' => 90] + $f, true];
        yield 'fatigue with 4 ads' => ['fatigue', static fn (array $f) => ['ads_with_spend' => 4] + $f, false];
        yield 'fatigue with 89 days' => ['fatigue', static fn (array $f) => ['days_of_data' => 89] + $f, false];
        yield 'fatigue with days as text' => ['fatigue', static fn (array $f) => ['days_of_data' => '365'] + $f, false];
        yield 'fatigue with ads as a float' => ['fatigue', static fn (array $f) => ['ads_with_spend' => 31.0] + $f, false];
        yield 'payback at the minimum' => ['payback', static fn (array $f) => ['paying_customers' => 20] + $f, true];
        yield 'payback with 19 customers' => ['payback', static fn (array $f) => ['paying_customers' => 19] + $f, false];
        yield 'payback with no days' => ['payback', static function (array $f) {
            unset($f['days_of_data']);
            return $f;
        }, false];
    }

    /**
     * @dataProvider gates
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    public function testTheGatesDecideWhetherThereIsAnythingToSend(string $def, callable $change, bool $enough): void
    {
        $definition = $def === 'fatigue' ? new FatigueWear() : new PaybackLifetime();
        $this->assertSame($enough, PayloadBuilder::enough($definition, $change($def === 'fatigue' ? Figures::fatigue() : Figures::payback())));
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
            PayloadBuilder::bucket($definition, $figures);
            $this->fail('Built a payload from figures that fit no bucket.');
        } catch (ValueRefused $refused) {
            $this->assertSame($field, $refused->field, $refused->getMessage());
        }
    }

    public function testTheContributionCarriesOnlyTheContractEnvelope(): void
    {
        $id = ContributorId::make();
        $payload = PayloadBuilder::contribution(new PaybackLifetime(), Figures::payback(), '2026-H2', Group::of('ecommerce', 'europe'), $id, true);
        $decoded = json_decode($payload->json, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['contributor_id', 'contribution'], array_keys($decoded));
        $this->assertSame(['tool', 'version', 'period', 'encoding', 'replaces', 'group', 'values'], array_keys($decoded['contribution']));
        $this->assertSame($id, $decoded['contributor_id']);
        $this->assertSame('plain-v1', $decoded['contribution']['encoding']);
        $this->assertSame('2026-H2', $decoded['contribution']['period']);
        $this->assertSame(['business_type' => 'ecommerce', 'region' => 'europe', 'source_type' => 'search', 'price_band' => '<50'], $decoded['contribution']['group']);
        $this->assertTrue($decoded['contribution']['replaces']);
        $this->assertSame(1, $decoded['contribution']['version']);
        $this->assertSame(['churn', 'revenue_kept_12'], array_keys($decoded['contribution']['values']));
        $this->assertStringNotContainsString('days_of_data', $payload->json);
        $this->assertStringNotContainsString('paying_customers', $payload->json);
    }

    public function testTheBodyCarriesThePayloadBytesAfterTheIdentity(): void
    {
        $payload = PayloadBuilder::contribution(new FatigueWear(), Figures::fatigue(), '2026-H1', Group::of('agency', 'global'), ContributorId::make());
        $identity = ['api_key' => 'k', 'install_hash' => 'h', 'p202_version' => '1.9.81'];
        $body = PayloadBuilder::body($identity, $payload->json);

        $this->assertStringContainsString(substr($payload->json, 1, -1), $body);
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($identity, $decoded['identity']);
        unset($decoded['identity']);
        $this->assertSame(json_decode($payload->json, true), $decoded);
    }

    public function testABodyOver64KbIsRefused(): void
    {
        $this->expectException(\LengthException::class);
        PayloadBuilder::body(['api_key' => str_repeat('k', 70000), 'install_hash' => 'h', 'p202_version' => 'v'], '{"a":1}');
    }

    public function testPeriodsAndGroupsAndIdsAreRefusedWhenMalformed(): void
    {
        foreach (['2026-H3', '2026-h1', '2026-11', '26-H1', '', '2026-H1 '] as $period) {
            $this->assertFalse(Period::isPeriod($period), $period);
        }
        try {
            PayloadBuilder::contribution(new FatigueWear(), Figures::fatigue(), '2026-11', Group::of('other', 'global'), ContributorId::make());
            $this->fail('A month was sent as a period.');
        } catch (ValueRefused $refused) {
            $this->assertSame('contribution.period', $refused->field);
        }
        try {
            PayloadBuilder::contribution(new FatigueWear(), Figures::fatigue(), '2026-H1', Group::of('other', 'global'), 'user-12');
            $this->fail('A contributor id that is not 32 hex characters was sent.');
        } catch (ValueRefused $refused) {
            $this->assertSame('contributor_id', $refused->field);
        }
        $this->expectException(ValueRefused::class);
        Group::of('affiliates', 'europe');
    }

    public function testTheOpenPeriodIsTheUtcHalfYear(): void
    {
        $this->assertSame('2026-H1', Period::current(gmmktime(23, 59, 59, 6, 30, 2026)));
        $this->assertSame('2026-H2', Period::current(gmmktime(0, 0, 0, 7, 1, 2026)));
        $this->assertSame('2026-H2', Period::current(gmmktime(23, 59, 59, 12, 31, 2026)));
        $this->assertSame('2027-H1', Period::current(gmmktime(0, 0, 0, 1, 1, 2027)));
        $this->assertSame('2026-H2', Period::previous('2027-H1'));
        $this->assertSame('2026-H1', Period::previous('2026-H2'));
        $this->assertSame('2027-H1', Period::next('2026-H2'));
        $this->assertSame(gmmktime(0, 0, 0, 7, 1, 2026), Period::startsAt('2026-H2'));
        $this->assertFalse(Period::isClosed('2026-H2', gmmktime(23, 59, 59, 12, 31, 2026)));
        $this->assertTrue(Period::isClosed('2026-H2', gmmktime(0, 0, 0, 1, 1, 2027)));
        $this->assertSame('July to December 2026', Period::words('2026-H2'));
    }

    private static function rule(Definition $definition, string $name): Rule
    {
        foreach ($definition->fields() as $field) {
            if ($field->name === $name) {
                return $field->rule;
            }
        }
        throw new \LogicException('No field ' . $name);
    }

    private static function groupRule(Definition $definition, string $name): Rule
    {
        foreach ($definition->groupFields() as $field) {
            if ($field->name === $name) {
                return $field->rule;
            }
        }
        throw new \LogicException('No group field ' . $name);
    }

    public function testThePriceBandIsAPriceNotASize(): void
    {
        $price = self::groupRule(new PaybackLifetime(), 'price_band');
        $this->assertInstanceOf(Band::class, $price);
        $this->assertSame(Band::PRICE, $price->kind);
    }
}
