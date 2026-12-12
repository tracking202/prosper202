<?php

declare(strict_types=1);

namespace Tests\Report\ReviewPlan;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ReviewPlan\PlanBody;
use Prosper202\Report\ReviewPlan\PlanBuilder;
use Prosper202\Report\ReviewPlan\PlanCatalog;
use Prosper202\Report\ReviewPlan\PlanSuggestion;
use Prosper202\Report\ReviewPlan\ReportReader;

final class PlanSuggestionTest extends TestCase
{
    /** @param array<string, mixed> $totals */
    private static function reports(array $totals): ReportReader
    {
        return new class ($totals) implements ReportReader {
            /** @param array<string, mixed> $totals */
            public function __construct(private readonly array $totals)
            {
            }

            public function breakdown(array $params): array
            {
                throw new \LogicException('not read');
            }

            public function daypart(array $params): array
            {
                throw new \LogicException('not read');
            }

            public function summary(array $params): array
            {
                return ['data' => $this->totals, 'currency' => 'USD'];
            }

            public function lateSales(array $params): array
            {
                throw new \LogicException('not read');
            }
        };
    }

    /**
     * An account that spent and sold nothing has 0 sales a month, not the
     * budget / target the plan would estimate for an answer left out.
     */
    public function testAnAccountWithNoSalesIsPlannedAtNoSales(): void
    {
        $query = ['target' => '50', 'mode' => 'cpa', 'from_data' => '1', 'channels' => 'google'];
        [$answers] = PlanSuggestion::answers($query, 2026);
        [$answers, $filled] = PlanSuggestion::fill(
            $answers,
            self::reports(['total_cost' => 6000.0, 'total_leads' => 0, 'total_income' => 0.0]),
            1_764_547_200,
            new \DateTimeZone('UTC'),
        );
        self::assertSame(0.0, $answers['sales']);
        self::assertSame(0, $filled['sales_per_month']);
        self::assertSame(6000.0, $filled['budget']);

        $plan = PlanBuilder::plan($answers, PlanCatalog::ORDER);
        self::assertSame(0.0, $plan['sales_per_month']);
        self::assertNull($plan['test_weeks']);
        $text = json_encode([$plan['checks'], $plan['skipped']], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('120', $text, 'the plan names the estimate 6,000 / 50');
        self::assertContains('hours_of_day', array_column($plan['skipped'], 'key'));
        self::assertNotContains('hours_of_day', array_column($plan['checks'], 'key'));
    }

    /** A suggestion takes the decimals its draft can be saved with. */
    public function testATargetOrBudgetFinerThanItsColumnIsRefused(): void
    {
        [, $errors] = PlanSuggestion::answers(['target' => '40.123456', 'budget' => '1000.125'], 2026);
        self::assertArrayHasKey('target', $errors);
        self::assertArrayHasKey('budget', $errors);
        $query = ['target' => '40.12345', 'budget' => '1000.12', 'aov' => '80.123456'];
        [, $errors] = PlanSuggestion::answers($query, 2026);
        self::assertSame([], $errors);
    }

    /** A ROAS read as a percentage gains two decimals; the draft keeps five. */
    public function testADraftFromAPercentageRoasSaves(): void
    {
        $query = ['mode' => 'roas', 'target' => '250.12345', 'budget' => '1000', 'aov' => '80'];
        [$answers] = PlanSuggestion::answers($query, 2026);
        $available = PlanCatalog::available(dirname(__DIR__, 3));
        $plan = PlanSuggestion::suggest($answers, $available, dirname(__DIR__, 3));
        self::assertSame(2.50123, $plan['draft']['target']);
        self::assertSame([], PlanBody::errors($plan['draft'], $available, true));
    }

    public function testAnAccountWithSalesIsPlannedAtItsSales(): void
    {
        [$answers] = PlanSuggestion::answers(['target' => '50', 'mode' => 'cpa', 'from_data' => '1'], 2026);
        [$answers, $filled] = PlanSuggestion::fill(
            $answers,
            self::reports(['total_cost' => 6000.0, 'total_leads' => 300, 'total_income' => 0.0]),
            1_764_547_200,
            new \DateTimeZone('UTC'),
        );
        self::assertSame(300.0, $answers['sales']);
        self::assertSame(300, $filled['sales_per_month']);
    }
}
