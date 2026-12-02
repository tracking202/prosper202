<?php

declare(strict_types=1);

namespace Tests\Report\Budget;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Budget\BudgetPlanner;

/**
 * The budget returns curves exist twice: a JavaScript reference engine runs
 * them in a browser (budget-reference-engine.js, the engine as published),
 * and BudgetPlanner runs them on Prosper202's own spend and sales.
 * Two implementations of one answer drift unless something compares them
 * (CLAUDE.md #24), so this runs the reference engine under node on the same days
 * and requires the same plan: every fit, budget, range and gain, the seeded
 * draws included, to within what the two runtimes' maths libraries allow.
 */
final class BudgetPlannerParityTest extends TestCase
{
    private const int LAST = 20441;

    /**
     * @return list<array{
     *     groups: list<array<string, mixed>>, last: int, has_revenue: bool, options: array<string, mixed>
     * }>
     */
    private static function cases(): array
    {
        $shoes = [
            ['name' => 'Brand - Exact', 'spend' => 520.0, 'sales' => 34.0, 'bend' => 0.2, 'value' => 96.0],
            ['name' => 'Generic - Running shoes', 'spend' => 380.0, 'sales' => 12.0, 'bend' => 0.85, 'value' => 104.0],
            ['name' => 'Competitor terms', 'spend' => 210.0, 'sales' => 2.2, 'bend' => 0.6, 'value' => 88.0],
            ['name' => 'PMax - All products', 'spend' => 450.0, 'sales' => 11.0, 'bend' => 0.7, 'value' => 92.0],
        ];
        $leads = [
            ['name' => 'Demo - IT directors', 'spend' => 300.0, 'sales' => 2.6, 'bend' => 0.55, 'value' => 0.0],
            ['name' => 'Demo - Ops managers', 'spend' => 220.0, 'sales' => 3.1, 'bend' => 0.75, 'value' => 0.0],
            ['name' => 'Ebook - Retargeting', 'spend' => 180.0, 'sales' => 1.1, 'bend' => 0.4, 'value' => 0.0],
        ];
        $balanced = [
            ['name' => 'Spark', 'spend' => 400.0, 'sales' => 12.0, 'bend' => 0.6, 'value' => 0.0],
            ['name' => 'Broad', 'spend' => 300.0, 'sales' => 9.0, 'bend' => 0.6, 'value' => 0.0],
            ['name' => 'Interests', 'spend' => 200.0, 'sales' => 6.0, 'bend' => 0.6, 'value' => 0.0],
        ];
        $mixed = [
            ['name' => 'Search', 'spend' => 300.0, 'sales' => 9.0, 'bend' => 0.5, 'value' => 70.0],
            ['name' => 'Social', 'spend' => 250.0, 'sales' => 5.0, 'bend' => 0.8, 'value' => 65.0],
            [
                'name' => 'Stopped last week',
                'spend' => 100.0,
                'sales' => 2.0,
                'bend' => 0.6,
                'value' => 60.0,
                'to' => 30,
            ],
            ['name' => 'New this week', 'spend' => 80.0, 'sales' => 1.5, 'bend' => 0.6, 'value' => 60.0, 'from' => 37],
            ['name' => 'Never sells', 'spend' => 90.0, 'sales' => 0.0, 'bend' => 0.6, 'value' => 60.0],
        ];
        $one = [
            ['name' => 'Only curve', 'spend' => 300.0, 'sales' => 9.0, 'bend' => 0.5, 'value' => 70.0],
            ['name' => 'New', 'spend' => 80.0, 'sales' => 1.5, 'bend' => 0.6, 'value' => 60.0, 'from' => 38],
        ];

        $case = static fn (array $sources, int $seed, bool $rev, array $options): array => [
            'groups' => (new BudgetDays($seed))->make($sources, 42),
            'last' => self::LAST,
            'has_revenue' => $rev,
            'options' => $options,
        ];

        return [
            $case($shoes, 6, true, []),
            $case($shoes, 6, true, ['goal' => 'conv']),
            $case($shoes, 11, true, ['step' => 0.5, 'budget' => 2000.0]),
            $case($shoes, 12, true, ['step' => 0.1, 'budget' => 900.0, 'seed' => 99]),
            $case($leads, 3, false, []),
            $case($balanced, 2, false, ['step' => 0.3]),
            // two and a half times today's total: the steps meet the spend seen
            $case($balanced, 2, false, ['step' => 1.0, 'budget' => 2250.0]),
            $case($mixed, 4, true, []),
            $case($one, 5, true, []),
            $case($shoes, 8, true, ['draws' => 50]),
        ];
    }

    public function testTheAppPlansWhatTheReferenceEnginePlans(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node is not installed; the reference engine cannot be run here');
        }
        $cases = self::cases();
        $input = tempnam(sys_get_temp_dir(), 'p202-budget-');
        self::assertIsString($input);
        try {
            $json = json_encode($cases, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            self::assertNotFalse(file_put_contents($input, $json));
            $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/budget-engine-harness.js') . ' '
                . escapeshellarg($input) . ' 2>&1';
            exec($command, $lines, $status);
        } finally {
            @unlink($input);
        }
        $out = implode("\n", $lines);
        self::assertSame(0, $status, "the reference engine ran under node: $out");
        $reference = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($reference);
        self::assertCount(count($cases), $reference);

        $states = [];
        foreach ($cases as $i => $case) {
            $plan = BudgetPlanner::plan($case['groups'], $case['last'], $case['has_revenue'], $case['options']);
            $ours = self::shape($plan);
            self::compare($reference[$i], $ours, "case $i");
            foreach ($ours['camps'] as $camp) {
                $states[$camp['state']] = true;
            }
        }
        // The cases reach every state a source can be in, so each path is compared.
        ksort($states);
        self::assertSame(['fit', 'held', 'none', 'paused'], array_keys($states));
    }

    /**
     * BudgetPlanner's plan in the harness's shape: the same keys, and
     * non-finite numbers as the strings JavaScript prints for them.
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private static function shape(array $plan): array
    {
        $num = static fn (mixed $v): mixed => match (true) {
            !is_float($v) || is_finite($v) => $v,
            is_nan($v) => 'NaN',
            $v > 0 => 'Infinity',
            default => '-Infinity',
        };
        $top = [
            'goal', 'step', 'budget', 'curTotal', 'fixed', 'sameY', 'nextY', 'endY', 'gain', 'gainRaw', 'bias',
            'gainEnd', 'gainLo', 'gainHi', 'pBetter', 'spread', 'moved', 'steps', 'fits',
        ];
        $out = [];
        foreach ($top as $k) {
            $out[$k] = $num($plan[$k]);
        }
        $out['camps'] = [];
        foreach ($plan['camps'] as $c) {
            $row = [];
            $keys = [
                'name', 'state', 'cur', 'spend', 'conv', 'rev', 'y', 'base', 'next', 'end', 'lo', 'hi', 'prior',
                'avgNow', 'flat', 'outside', 'margNow', 'margNext', 'margEnd',
            ];
            foreach ($keys as $k) {
                if (array_key_exists($k, $c)) {
                    $row[$k] = $num($c[$k]);
                }
            }
            if (isset($c['fit'])) {
                $fit = [];
                foreach (['a', 'b', 'm', 'phi', 'n', 'own', 'sdx', 'sMin', 'sMax'] as $k) {
                    $fit[$k] = $num($c['fit'][$k]);
                }
                $fit['cov'] = array_map(static fn (array $r): array => array_map($num, $r), $c['fit']['cov']);
                $row['fit'] = $fit;
                $row['curve'] = ['A' => $num($c['curve']['A']), 'b' => $num($c['curve']['b'])];
            }
            $out['camps'][] = $row;
        }

        return $out;
    }

    private static function compare(mixed $reference, mixed $ours, string $path): void
    {
        if (is_array($reference)) {
            self::assertIsArray($ours, $path);
            self::assertSame(array_keys($reference), array_keys($ours), "$path: the same fields");
            foreach ($reference as $k => $v) {
                self::compare($v, $ours[$k], "$path.$k");
            }

            return;
        }
        if ((is_int($reference) || is_float($reference)) && (is_int($ours) || is_float($ours))) {
            $tolerance = 1e-9 * max(1.0, abs((float) $reference));
            self::assertEqualsWithDelta(
                (float) $reference,
                (float) $ours,
                $tolerance,
                "$path: reference $reference, app $ours"
            );

            return;
        }
        self::assertSame($reference, $ours, $path);
    }
}
