<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Exception\ValidationException;
use Api\V3\Support\CampaignFigures;
use Api\V3\Support\TestPlanParams;
use PHPUnit\Framework\TestCase;
use Prosper202\Stats\TestSizing;

/**
 * GET /reports/test-plan's chain (TestPlansController::calculator) and the
 * mask a test's own plan answers a role without campaign data with.
 */
final class TestPlanParamsTest extends TestCase
{
    private const ONE_A_DAY = ['visitors_per_day' => '1'];

    /** @param array<string, string> $params */
    private static function calculator(array $params): array
    {
        $in = TestPlanParams::read($params) + TestPlanParams::shape($params);
        $in['start'] ??= '2026-12-01';

        return TestPlanParams::plan($in);
    }

    /**
     * @param array<string, string> $params
     * @dataProvider tooLong
     */
    public function testAPlanThatCannotFinishIsA422NamingWhy(array $params): void
    {
        try {
            self::calculator($params);
            self::fail('planned a test that cannot finish');
        } catch (ValidationException $e) {
            self::assertSame(['plan' => TestSizing::TOO_LONG], $e->getFieldErrors());
        }
    }

    /** @return array<string, array{array<string, string>}> */
    public static function tooLong(): array
    {
        return [
            'days past a date' => [['baseline' => '0.01', 'mde' => '0.01', 'weights' => '999999,1'] + self::ONE_A_DAY],
            'weeks past an int' => [['baseline' => '0.01', 'mde' => '1', 'weights' => '999999,1'] + self::ONE_A_DAY],
            'even split' => [['baseline' => '0.01', 'mde' => '0.01', 'visitors_per_day' => '1']],
            'ten years and a week' => [['baseline' => '1', 'mde' => '10', 'visitors_per_day' => '80']],
        ];
    }

    public function testTenYearsArePlanned(): void
    {
        $plan = self::calculator(['baseline' => '1', 'mde' => '50', 'visitors_per_day' => '5']);
        self::assertLessThanOrEqual(TestSizing::MAX_WEEKS, $plan['weeks']);
        self::assertSame('bad', $plan['status']);
    }

    /**
     * A masked plan carries nothing the test's traffic can be read back
     * from: two tests that differ only in their visitors a day, finishing in
     * the same week and needing the same more days, answer the same.
     */
    public function testAMaskedPlanIsTheSameAtAnyTrafficInTheSameWeek(): void
    {
        $answers = [];
        foreach ([1234.0, 1236.5] as $daily) {
            $plan = TestSizing::plan([
                'variants' => 3, 'base' => 0.032, 'mde' => 0.2, 'daily' => $daily, 'weights' => [50, 25, 25],
                'upstream' => 0.18, 'cost' => 0.42,
                'start' => '2026-11-20', 'end' => '2026-12-18', 'today' => '2026-12-01',
                'visitors_so_far' => [9000, 4500, 4400],
            ]);
            self::assertArrayNotHasKey('problems', $plan);
            $response = ['data' => [
                'versions' => [['id' => 1, 'weight' => 50, 'visitors' => 9000, 'conversions' => 288]],
                'measured' => ['days' => 11.5, 'baseline_rate' => 0.032, 'visitors_per_day' => $daily],
                'plan' => $plan,
            ]];
            $answers[] = CampaignFigures::mask(
                $response,
                [...CampaignFigures::SPLIT_TEST, ...CampaignFigures::TEST_PLAN]
            );
        }
        self::assertSame($answers[0]['data']['plan']['weeks'], $answers[1]['data']['plan']['weeks']);
        self::assertSame($answers[0], $answers[1]);
        self::assertNull($answers[0]['data']['plan']['exact_days']);
        self::assertNull($answers[0]['data']['plan']['faster']['looser']['exact_days']);
        foreach (['power_now', 'detectable_lift_now', 'visitors_per_variant'] as $read) {
            self::assertNull($answers[0]['data']['plan']['progress'][$read], "$read gives the visitors so far");
        }
        self::assertNull($answers[0]['data']['plan']['at_planned_end']['power']);
        $settings = $answers[0]['data']['plan']['settings'];
        self::assertSame(0.8, $settings['power'], 'the power asked for is a setting, not a figure');
    }
}
