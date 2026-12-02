<?php

declare(strict_types=1);

namespace Tests\Stats;

use PHPUnit\Framework\TestCase;
use Prosper202\Stats\TestSizing;

/**
 * The test planner exists twice: the advent calendar's door 9 runs it in the
 * visitor's browser (door9-duration-engine.js, its engine as published), and
 * TestSizing runs it on Prosper202's own traffic. Two implementations of one
 * answer drift unless something compares them (CLAUDE.md #24), so this runs
 * the door's engine under node on the same inputs and requires the same plan,
 * every figure and every point of the curve.
 */
final class TestSizingParityTest extends TestCase
{
    /** @return list<array<string, mixed>> door 9's inputs */
    private static function cases(): array
    {
        return [
            ['k' => 2, 'base' => 0.1, 'mde' => 0.2, 'daily' => 1000],
            ['k' => 2, 'base' => 0.032, 'mde' => 0.1, 'daily' => 4000],
            ['k' => 3, 'base' => 0.032, 'mde' => 0.1, 'daily' => 4000, 'upstream' => 0.18, 'cost' => 0.42],
            ['k' => 4, 'base' => 0.02, 'mde' => 0.15, 'daily' => 1500, 'mode' => 'per', 'alpha' => 0.1, 'power' => 0.9],
            ['k' => 2, 'base' => 0.05, 'mde' => 0.3, 'daily' => 20000, 'sides' => 1],
            ['k' => 2, 'base' => 0.05, 'mde' => 0.3, 'daily' => 200, 'sides' => 1, 'alpha' => 0.1],
            ['k' => 5, 'base' => 0.4, 'mde' => 0.05, 'daily' => 800, 'correction' => 'none'],
            ['k' => 2, 'base' => 0.004, 'mde' => 0.5, 'daily' => 300],
            ['k' => 10, 'base' => 0.15, 'mde' => 0.08, 'daily' => 60000, 'power' => 0.95, 'alpha' => 0.01],
            // exactly 8 and 4 weeks, the edges of warn and ok
            ['k' => 2, 'base' => 0.032, 'mde' => 0.1, 'daily' => 1800],
            ['k' => 2, 'base' => 0.032, 'mde' => 0.1, 'daily' => 3600],
            // n / visitors a day is a whole number of weeks give or take a rounding error
            ['k' => 2, 'base' => 0.05, 'mde' => 0.2, 'daily' => 1165.4285714285713],
            ['k' => 2, 'base' => 0.1, 'mde' => 0.2, 'daily' => 1097.4285714285713],
            ['k' => 2, 'base' => 0.9, 'mde' => 0.2, 'daily' => 1000],
            ['k' => 1, 'base' => 0.1, 'mde' => 0.1, 'daily' => 1000],
            ['k' => 2, 'base' => 0, 'mde' => 0, 'daily' => 0],
        ];
    }

    /** @param array<string, mixed> $door */
    private static function ours(array $door): array
    {
        $in = ['variants' => $door['k'], 'base' => $door['base'], 'mde' => $door['mde'], 'daily' => $door['daily']];
        if (($door['mode'] ?? null) === 'per') {
            $in['per_variant'] = true;
        }
        foreach (['alpha', 'power', 'sides', 'correction', 'cost', 'upstream'] as $key) {
            if (array_key_exists($key, $door)) {
                $in[$key] = $door[$key];
            }
        }

        return TestSizing::plan($in);
    }

    public function testTheAppPlansWhatDoorNinePlans(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node is not installed; the door\'s engine cannot be run here');
        }
        $cases = self::cases();
        $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/duration-engine-harness.js') . ' '
            . escapeshellarg(json_encode($cases, JSON_THROW_ON_ERROR)) . ' 2>&1';
        exec($command, $lines, $status);
        $out = implode("\n", $lines);
        self::assertSame(0, $status, "door 9's engine ran under node: $out");
        $door = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($door);
        self::assertCount(count($cases), $door);

        $compared = 0;
        foreach ($cases as $i => $case) {
            $ours = self::ours($case);
            if (isset($door[$i]['problems'])) {
                self::assertSame($door[$i]['problems'], $ours['problems'] ?? null, "case $i: the door refuses these numbers");
                continue;
            }
            self::assertArrayNotHasKey('problems', $ours, "case $i");
            self::assertSame(array_keys($door[$i]), array_values(array_intersect(array_keys($ours), array_keys($door[$i]))), "case $i: the same figures");
            self::assertSameShape($door[$i], $ours, "case $i");
            $compared++;
        }
        self::assertGreaterThanOrEqual(9, $compared, 'most cases are plans, not refusals');
    }

    /**
     * @param array<array-key, mixed> $door
     * @param array<array-key, mixed> $ours
     */
    private static function assertSameShape(array $door, array $ours, string $what): void
    {
        foreach ($door as $key => $value) {
            self::assertArrayHasKey($key, $ours, "$what: $key");
            if (is_array($value)) {
                self::assertIsArray($ours[$key], "$what: $key");
                self::assertCount(count($value), $ours[$key], "$what: $key");
                self::assertSameShape($value, $ours[$key], "$what.$key");
                continue;
            }
            self::assertNear($value, $ours[$key], "$what.$key");
        }
    }

    private static function assertNear(mixed $door, mixed $ours, string $what): void
    {
        if (!is_int($door) && !is_float($door)) {
            self::assertSame($door, $ours, $what);

            return;
        }
        self::assertTrue(is_int($ours) || is_float($ours), "$what is a number");
        self::assertEqualsWithDelta((float) $door, (float) $ours, 1e-9 * max(1.0, abs((float) $door)), $what);
    }
}
