<?php

declare(strict_types=1);

namespace Tests\Report\ReviewPlan;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ReviewPlan\PlanBody;
use Prosper202\Report\ReviewPlan\PlanCatalog;

/**
 * A review plan's body is read strictly: every value as sent or refused by
 * name, never coerced (CLAUDE.md #4).
 */
final class PlanBodyTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function body(array $overrides = [], array $check = []): array
    {
        return $overrides + [
            'name' => 'Weekly review',
            'target_mode' => 'cpa',
            'target' => 40,
            'monthly_budget' => 12000,
            'checks' => [
                $check + ['check' => 'wasted_spend', 'cadence' => 'weekly'],
                ['check' => 'pacing', 'cadence' => 'weekly'],
            ],
        ];
    }

    /** @return list<string> */
    private static function available(): array
    {
        return PlanCatalog::ORDER;
    }

    public function testAGoodBodyReadsAsSent(): void
    {
        $body = self::body([], ['lookback_days' => 21, 'cut_multiple' => 2, 'min_cost' => 0]);
        self::assertSame([], PlanBody::errors($body, self::available(), true));
        $read = PlanBody::read($body);
        self::assertSame('Weekly review', $read['name']);
        self::assertSame(40.0, $read['target']);
        self::assertSame(12000.0, $read['monthly_budget']);
        self::assertSame(21, $read['checks'][0]['lookback_days']);
        self::assertSame(2.0, $read['checks'][0]['cut_multiple']);
        self::assertSame(0.0, $read['checks'][0]['min_cost']);
        self::assertNull($read['checks'][0]['scale_multiple']);
        self::assertSame([0, 1], array_column($read['checks'], 'position'));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'name as a number' => [self::body(['name' => 7]), 'name'];
        yield 'blank name' => [self::body(['name' => '  ']), 'name'];
        yield 'long name' => [self::body(['name' => str_repeat('a', 101)]), 'name'];
        yield 'unknown mode' => [self::body(['target_mode' => 'cac']), 'target_mode'];
        yield 'target as a string' => [self::body(['target' => '40']), 'target'];
        yield 'target as a bool' => [self::body(['target' => true]), 'target'];
        yield 'zero target' => [self::body(['target' => 0]), 'target'];
        yield 'roas as a percentage' => [self::body(['target_mode' => 'roas', 'target' => 300]), 'target'];
        yield 'budget as a string' => [self::body(['monthly_budget' => '12000']), 'monthly_budget'];
        yield 'no checks' => [self::body(['checks' => []]), 'checks'];
        yield 'checks as an object' => [self::body(['checks' => ['a' => ['check' => 'pacing', 'cadence' => 'weekly']]]), 'checks'];
        yield 'unknown check' => [self::body([], ['check' => 'nope']), 'checks.0.check'];
        yield 'unknown cadence' => [self::body([], ['cadence' => 'daily']), 'checks.0.cadence'];
        yield 'lookback as a string' => [self::body([], ['lookback_days' => '14']), 'checks.0.lookback_days'];
        yield 'lookback as a float' => [self::body([], ['lookback_days' => 14.0]), 'checks.0.lookback_days'];
        yield 'lookback of none' => [self::body([], ['lookback_days' => 0]), 'checks.0.lookback_days'];
        yield 'cut under the target' => [self::body([], ['cut_multiple' => 0.9]), 'checks.0.cut_multiple'];
        yield 'scale on a cut-only check' => [self::body([], ['scale_multiple' => 0.5]), 'checks.0.scale_multiple'];
        yield 'negative min cost' => [self::body([], ['min_cost' => -1]), 'checks.0.min_cost'];
        yield 'pace tolerance on a rows check' => [self::body([], ['pace_tolerance_pct' => 5]), 'checks.0.pace_tolerance_pct'];
        yield 'an id on create' => [self::body([], ['id' => 4]), 'checks.0.id'];
        yield 'pacing without a budget' => [self::body(['monthly_budget' => null]), 'checks.1.check'];
        yield 'one check twice' => [self::body(['checks' => [
            ['check' => 'pacing', 'cadence' => 'weekly'], ['check' => 'pacing', 'cadence' => 'monthly'],
        ]]), 'checks.1.check'];
        // Finer than the column keeps: stored as another number with no error.
        yield 'target finer than 5 places' => [self::body(['target' => 0.000001]), 'target'];
        yield 'budget finer than cents' => [self::body(['monthly_budget' => 12000.004]), 'monthly_budget'];
        yield 'cut finer than 3 places' => [self::body([], ['cut_multiple' => 1.0004]), 'checks.0.cut_multiple'];
        yield 'min cost finer than cents' => [self::body([], ['min_cost' => 0.004]), 'checks.0.min_cost'];
        yield 'scale finer than 3 places' => [self::body(['checks' => [
            ['check' => 'countries', 'cadence' => 'quarterly', 'scale_multiple' => 0.8005],
        ]]), 'checks.0.scale_multiple'];
        yield 'pace tolerance finer than 2 places' => [self::body(['checks' => [
            ['check' => 'pacing', 'cadence' => 'weekly', 'pace_tolerance_pct' => 0.004],
        ]]), 'checks.0.pace_tolerance_pct'];
        yield 'a rows field on a page check' => [self::body(['checks' => [
            ['check' => 'split_tests', 'cadence' => 'launch', 'lookback_days' => 7],
        ]]), 'checks.0.lookback_days'];
    }

    /**
     * @dataProvider refused
     * @param array<string, mixed> $body
     */
    public function testAMalformedValueIsRefusedByName(array $body, string $field): void
    {
        self::assertArrayHasKey($field, PlanBody::errors($body, self::available(), true));
    }

    public function testValuesAtTheirColumnsScaleAreTaken(): void
    {
        $body = self::body(['target' => 12.34567, 'monthly_budget' => 12000.05, 'checks' => [
            ['check' => 'countries', 'cadence' => 'quarterly',
                'cut_multiple' => 1.125, 'scale_multiple' => 0.875, 'min_cost' => 9.99],
            ['check' => 'pacing', 'cadence' => 'weekly', 'pace_tolerance_pct' => 7.25],
        ]]);
        self::assertSame([], PlanBody::errors($body, self::available(), true));
    }

    public function testACheckThisInstallLacksIsRefused(): void
    {
        $errors = PlanBody::errors(self::body(), ['pacing'], true);
        self::assertArrayHasKey('checks.0.check', $errors);
        self::assertStringContainsString('page this version', $errors['checks.0.check']);
    }

    public function testAnUpdateMayNameItsChecks(): void
    {
        $body = self::body([], ['id' => 4]);
        self::assertSame([], PlanBody::errors($body, self::available(), false));
        self::assertSame(4, PlanBody::read($body)['checks'][0]['id']);
        self::assertArrayHasKey('checks.0.id', PlanBody::errors(self::body([], ['id' => '4']), self::available(), false));
        $twice = self::body(['checks' => [
            ['id' => 4, 'check' => 'wasted_spend', 'cadence' => 'weekly'],
            ['id' => 4, 'check' => 'pacing', 'cadence' => 'weekly'],
        ]]);
        self::assertArrayHasKey('checks.1.id', PlanBody::errors($twice, self::available(), false));
    }
}
