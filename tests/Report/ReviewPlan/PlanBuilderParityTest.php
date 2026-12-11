<?php

declare(strict_types=1);

namespace Tests\Report\ReviewPlan;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ReviewPlan\PlanBuilder;
use Prosper202\Report\ReviewPlan\PlanCatalog;
use Prosper202\Report\ReviewPlan\PlanInputException;

/**
 * PlanBuilder decides a plan the way the reference plan engine (JavaScript)
 * does: the same checks, cadences, setup steps, scores and order, the same
 * checks left out, the same first steps and the same months in the
 * calendar. plan-cases.json is the engine's answer for 100 answer sets drawn
 * with a fixed seed across business types, both target modes, budgets on
 * each side of every threshold the engine tests, and mixes of platforms and
 * problems; a check is written as its number, its position in
 * PlanCatalog::ORDER plus one.
 */
final class PlanBuilderParityTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>}> */
    public static function cases(): iterable
    {
        $cases = json_decode((string) file_get_contents(__DIR__ . '/plan-cases.json'), true, 16, JSON_THROW_ON_ERROR);
        self::assertCount(100, $cases);
        foreach ($cases as $i => $case) {
            yield 'case ' . $i => [$case];
        }
    }

    /**
     * @dataProvider cases
     * @param array<string, mixed> $case
     */
    public function testThePlanIsTheEnginesPlan(array $case): void
    {
        $a = $case['answers'];
        $plan = PlanBuilder::plan([
            'type' => $a['type'],
            'mode' => $a['mode'],
            'target' => $a['target'] === null ? null : (float) $a['target'],
            'budget' => (float) $a['budget'],
            'aov' => $a['aov'] === null ? null : (float) $a['aov'],
            'sales' => null,
            'channels' => $a['ch'],
            'other_channels' => 0,
            'problems' => $a['probs'],
            'currency' => 'USD',
            'year' => 2027,
        ], PlanCatalog::ORDER);

        $n = static fn (string $key): int => (int) array_search($key, PlanCatalog::ORDER, true) + 1;
        $checks = implode(' ', array_map(
            static fn (array $c): string => $n($c['key']) . ':' . $c['group'] . ':' . ($c['every'] ?? '') . ':' . $c['score'],
            $plan['checks']
        ));
        self::assertSame($case['checks'], $checks, 'checks, in order: number:group:cadence:score');
        self::assertSame($case['skipped'], implode(',', array_map(static fn (array $s): int => $n($s['key']), $plan['skipped'])));
        self::assertSame($case['start'], implode(',', array_map($n, $plan['start'])));
        self::assertSame($case['weekly'], implode(',', array_map($n, $plan['calendar'][0]['weekly'])));
        self::assertSame($case['calendar'], implode(' | ', array_map(
            static fn (array $month): string => implode(',', array_map(static fn (array $r): int => $n($r['key']), $month['run'])),
            $plan['calendar']
        )));
    }

    public function testChecksThisInstallCannotDoAreLeftOutWithoutReordering(): void
    {
        $answers = [
            'type' => 'saas', 'mode' => 'cpa', 'target' => 120.0, 'budget' => 40000.0, 'aov' => null, 'sales' => null,
            'channels' => ['google', 'meta'], 'other_channels' => 0, 'problems' => ['waste', 'agent', 'reporting'],
            'currency' => 'USD', 'year' => 2027,
        ];
        $all = PlanBuilder::plan($answers, PlanCatalog::ORDER);
        $available = PlanCatalog::available(dirname(__DIR__, 3));
        $here = PlanBuilder::plan($answers, $available);

        $expected = array_values(array_filter(array_column($all['checks'], 'key'), static fn (string $k): bool => in_array($k, $available, true)));
        self::assertSame($expected, array_column($here['checks'], 'key'));
        self::assertNotSame(array_column($all['checks'], 'key'), $expected, 'the case should hold a check this install lacks');
        foreach ($here['checks'] as $check) {
            self::assertArrayHasKey($check['key'], PlanCatalog::KINDS);
        }
        foreach ($here['calendar'] as $month) {
            foreach ($month['run'] as $run) {
                self::assertContains($run['key'], $available);
            }
        }
    }

    public function testNoTextNamesAnythingButTheChecks(): void
    {
        $plan = PlanBuilder::plan([
            'type' => 'ecom', 'mode' => 'roas', 'target' => 4.0, 'budget' => 15000.0, 'aov' => 70.0, 'sales' => null,
            'channels' => ['google', 'meta', 'tiktok', 'microsoft', 'linkedin'], 'other_channels' => 0,
            'problems' => array_keys(PlanBuilder::PROBLEMS), 'currency' => 'EUR', 'year' => 2027,
        ], PlanCatalog::ORDER);
        $text = json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['Claude', 'export'] as $word) {
            self::assertStringNotContainsStringIgnoringCase($word, $text);
        }
        self::assertStringContainsString('€', $text);
    }

    public function testABudgetIsRequired(): void
    {
        foreach ([0.0, -5.0, 2e9] as $budget) {
            try {
                PlanBuilder::plan([
                    'type' => 'ecom', 'mode' => 'cpa', 'target' => 30.0, 'budget' => $budget, 'aov' => null, 'sales' => null,
                    'channels' => [], 'other_channels' => 0, 'problems' => [], 'currency' => 'USD', 'year' => 2027,
                ], PlanCatalog::ORDER);
                self::fail('A budget of ' . $budget . ' was taken');
            } catch (PlanInputException $e) {
                self::assertSame('budget', $e->field);
            }
        }
    }
}
