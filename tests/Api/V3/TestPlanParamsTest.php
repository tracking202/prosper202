<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Exception\ValidationException;
use Api\V3\Support\TestPlanParams;
use PHPUnit\Framework\TestCase;
use Prosper202\Stats\TestSizing;

/**
 * GET /reports/test-plan's chain (TestPlansController::calculator).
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
        $plan = self::calculator(['baseline' => '1', 'mde' => '45', 'visitors_per_day' => '12']);
        self::assertGreaterThan(500, $plan['weeks'], 'a plan close to the bound');
        self::assertLessThanOrEqual(TestSizing::MAX_WEEKS, $plan['weeks']);
        self::assertSame('bad', $plan['status']);
    }

    public function testADayOutsideTheCenturiesAPlanCanNameIsRefused(): void
    {
        foreach (['start' => '9999-01-01', 'end' => '1999-12-31'] as $name => $day) {
            try {
                self::calculator(['baseline' => '3', 'visitors_per_day' => '1000', $name => $day]);
                self::fail("planned from $name $day");
            } catch (ValidationException $e) {
                self::assertArrayHasKey($name, $e->getFieldErrors());
            }
        }
        $plan = self::calculator(['baseline' => '3', 'visitors_per_day' => '1000', 'start' => TestPlanParams::LAST_DAY]);
        self::assertSame(4, strlen(explode('-', $plan['planned_end'])[0]), 'the last start still ends in a four-digit year');
    }

    /**
     * The split test results' rule is two-sided and splits the confidence
     * over the challengers, so a plan for them refuses a one-sided or
     * uncorrected test by name; Maxx's fixed-sample plan takes both.
     *
     * @param array<string, string> $params
     * @dataProvider fixedSampleOnly
     */
    public function testTheSplitTestRuleRefusesFixedSampleOptionsByName(array $params, string $field): void
    {
        $params += ['baseline' => '3.2', 'mde' => '20', 'visitors_per_day' => '1000', 'variants' => '3'];
        try {
            TestPlanParams::read($params);
            self::fail("took $field");
        } catch (ValidationException $e) {
            self::assertSame([$field], array_keys($e->getFieldErrors()));
        }
        $in = TestPlanParams::read($params, 'fixed') + TestPlanParams::shape($params);
        $in['start'] = '2026-12-01';
        self::assertSame('fixed', TestPlanParams::plan($in)['settings']['rule']);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function fixedSampleOnly(): array
    {
        return [
            'one-sided' => [['one_sided' => '1'], 'one_sided'],
            'uncorrected' => [['correction' => 'none'], 'correction'],
        ];
    }

    public function testAPlanIsForTheSplitTestRuleUnlessAskedOtherwise(): void
    {
        self::assertSame('sequential', self::calculator(['baseline' => '3.2', 'mde' => '20', 'visitors_per_day' => '1000'])['settings']['rule']);
    }
}
