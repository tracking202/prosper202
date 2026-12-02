<?php

declare(strict_types=1);

namespace Tests\Stats;

use PHPUnit\Framework\TestCase;
use Prosper202\Stats\SplitTestAnalysis;

/**
 * The split test checker exists twice: the advent calendar's door 2 runs it in
 * the visitor's browser (door2-split-engine.js, its engine as published), and
 * SplitTestAnalysis runs it for Prosper202's own tests. Two implementations of
 * one answer drift unless something compares them (CLAUDE.md #24), so this
 * runs the door's engine under node on the same numbers and requires the same
 * answer: the seeded Monte Carlo draw for draw, so every chance, loss and
 * interval to the last bit the two runtimes' maths libraries allow.
 */
final class SplitTestAnalysisParityTest extends TestCase
{
    /** @return list<array{versions: list<array<string, mixed>>, options: array<string, mixed>}> */
    private static function cases(): array
    {
        $two = static fn (int $n1, int $c1, int $n2, int $c2): array => [
            ['name' => 'A', 'visitors' => $n1, 'conversions' => $c1],
            ['name' => 'B', 'visitors' => $n2, 'conversions' => $c2],
        ];

        return [
            ['versions' => $two(5000, 250, 5000, 300), 'options' => ['days' => 10]],
            ['versions' => $two(4000, 200, 4000, 201), 'options' => ['days' => 14, 'mde' => 0.2]],
            ['versions' => $two(20000, 900, 20000, 700), 'options' => ['days' => 21]],
            ['versions' => $two(300, 0, 310, 4), 'options' => ['days' => 2]],
            ['versions' => $two(60000, 3000, 60000, 3150), 'options' => ['days' => 30, 'draws' => 5000]],
            ['versions' => $two(5000, 100, 6000, 120), 'options' => []],
            ['versions' => [
                ['name' => 'Control', 'visitors' => 1000, 'conversions' => 50],
                ['name' => 'Short headline', 'visitors' => 1010, 'conversions' => 55],
                ['name' => 'Long form', 'visitors' => 990, 'conversions' => 48],
            ], 'options' => ['days' => 3]],
            ['versions' => [
                ['name' => 'A', 'visitors' => 3000, 'conversions' => 90],
                ['name' => 'B', 'visitors' => 3000, 'conversions' => 150],
                ['name' => 'C', 'visitors' => 3000, 'conversions' => 155],
            ], 'options' => ['days' => 9, 'confidence' => 0.9]],
            ['versions' => $two(7000, 350, 3000, 160), 'options' => ['days' => 5, 'weights' => [70, 30]]],
            ['versions' => $two(7000, 350, 3000, 160), 'options' => ['days' => 5, 'weights' => [50, 50]]],
            ['versions' => $two(100, 3, 0, 0), 'options' => []],
            ['versions' => $two(100, 3, 100, 101), 'options' => []],
        ];
    }

    public function testTheAppAnswersWhatDoorTwoAnswers(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node is not installed; the door\'s engine cannot be run here');
        }
        $cases = self::cases();
        $doorCases = array_map(static function (array $case): array {
            $o = $case['options'];
            $door = [];
            foreach (['days' => 'days', 'mde' => 'mde', 'draws' => 'draws', 'confidence' => 'conf', 'weights' => 'split'] as $ours => $theirs) {
                if (array_key_exists($ours, $o)) {
                    $door[$theirs] = $o[$ours];
                }
            }

            return ['versions' => $case['versions'], 'options' => (object) $door];
        }, $cases);
        $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/split-engine-harness.js') . ' '
            . escapeshellarg(json_encode($doorCases, JSON_THROW_ON_ERROR)) . ' 2>&1';
        exec($command, $lines, $status);
        $out = implode("\n", $lines);
        self::assertSame(0, $status, "door 2's engine ran under node: $out");
        $door = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($door);
        self::assertCount(count($cases), $door);

        foreach ($cases as $i => $case) {
            $ours = SplitTestAnalysis::analyze($case['versions'], $case['options']);
            if (isset($door[$i]['problems'])) {
                self::assertArrayHasKey('problems', $ours, "case $i: the door refuses these numbers");
                self::assertCount(count($door[$i]['problems']), $ours['problems'], "case $i");
                continue;
            }
            self::assertArrayNotHasKey('problems', $ours, "case $i");
            self::assertSame($door[$i]['verdict'], array_intersect_key($ours['verdict'], ['kind' => 1, 'best' => 1]), "case $i: the verdict");
            self::assertSame($door[$i]['warnings'], $ours['warnings'], "case $i: the warnings");
            self::assertSame($door[$i]['sample_ratio']['mismatch'], $ours['sample_ratio']['mismatch'], "case $i");
            self::assertSame($door[$i]['sample_ratio']['furthest_off'], $ours['sample_ratio']['furthest_off'], "case $i");
            self::assertNear($door[$i]['sample_ratio']['chi_square'], $ours['sample_ratio']['chi_square'], "case $i: chi-square");
            self::assertNear($door[$i]['sample_ratio']['p_value'], $ours['sample_ratio']['p_value'], "case $i: the mismatch p-value");
            foreach ($door[$i]['plan'] as $key => $value) {
                self::assertNear($value, $ours['plan'][$key], "case $i: plan $key");
            }
            foreach ($door[$i]['versions'] as $j => $version) {
                foreach ($version as $key => $value) {
                    self::assertNear($value, $ours['versions'][$j][$key], "case $i, {$version['name']}: $key");
                }
            }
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
