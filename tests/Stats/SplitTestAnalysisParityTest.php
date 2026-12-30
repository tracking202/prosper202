<?php

declare(strict_types=1);

namespace Tests\Stats;

use PHPUnit\Framework\TestCase;
use Prosper202\Stats\SplitTestAnalysis;

/**
 * The split test checker exists twice: the web checker runs it in the
 * visitor's browser (split-test-checker-engine.js, its engine as published), and
 * SplitTestAnalysis shares its descriptive figures. Two implementations of
 * one answer drift unless something compares them (CLAUDE.md #24), so this
 * runs the checker's engine under node on the same numbers and requires the
 * same rates, observed lifts, fixed-sample z-tests with their Holm
 * correction, sample ratio check and warnings. The app's chances,
 * intervals, call and plan are its own (a sceptical prior and a sequential
 * test, which a test read every day needs; SplitTestAnalysis says why), so
 * they are not compared: SplitTestAnalysisTest holds them to how often they
 * are right.
 */
final class SplitTestAnalysisParityTest extends TestCase
{
    /** A version's figures the app computes as the checker does. */
    private const SHARED = [
        'name', 'control', 'conversion_rate', 'expected_visitors', 'split_share', 'lift', 'z', 'p_value', 'p_value_holm',
    ];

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

    public function testTheAppAnswersWhatTheCheckerAnswers(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node is not installed; the checker\'s engine cannot be run here');
        }
        $cases = self::cases();
        $checkerCases = array_map(static function (array $case): array {
            $o = $case['options'];
            $checker = [];
            foreach (['days' => 'days', 'mde' => 'mde', 'draws' => 'draws', 'confidence' => 'conf', 'weights' => 'split'] as $ours => $theirs) {
                if (array_key_exists($ours, $o)) {
                    $checker[$theirs] = $o[$ours];
                }
            }

            return ['versions' => $case['versions'], 'options' => (object) $checker];
        }, $cases);
        $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/split-engine-harness.js') . ' '
            . escapeshellarg(json_encode($checkerCases, JSON_THROW_ON_ERROR)) . ' 2>&1';
        exec($command, $lines, $status);
        $out = implode("\n", $lines);
        self::assertSame(0, $status, "the checker's engine ran under node: $out");
        $checker = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($checker);
        self::assertCount(count($cases), $checker);

        foreach ($cases as $i => $case) {
            $ours = SplitTestAnalysis::analyze($case['versions'], $case['options']);
            if (isset($checker[$i]['problems'])) {
                self::assertArrayHasKey('problems', $ours, "case $i: the checker refuses these numbers");
                self::assertCount(count($checker[$i]['problems']), $ours['problems'], "case $i");
                continue;
            }
            self::assertArrayNotHasKey('problems', $ours, "case $i");
            self::assertSame($checker[$i]['warnings'], $ours['warnings'], "case $i: the warnings");
            self::assertSame($checker[$i]['sample_ratio']['mismatch'], $ours['sample_ratio']['mismatch'], "case $i");
            self::assertSame($checker[$i]['sample_ratio']['furthest_off'], $ours['sample_ratio']['furthest_off'], "case $i");
            self::assertNear($checker[$i]['sample_ratio']['chi_square'], $ours['sample_ratio']['chi_square'], "case $i: chi-square");
            self::assertNear($checker[$i]['sample_ratio']['p_value'], $ours['sample_ratio']['p_value'], "case $i: the mismatch p-value");
            $compared = 0;
            foreach ($checker[$i]['versions'] as $j => $version) {
                foreach (self::SHARED as $key) {
                    if (array_key_exists($key, $version)) {
                        $what = "case $i, {$version['name']}: $key";
                        self::assertNear($version[$key], $ours['versions'][$j][$key], $what);
                        $compared++;
                    }
                }
            }
            $what = "case $i: the checker's figures are read";
            self::assertGreaterThan(count($checker[$i]['versions']), $compared, $what);
        }
    }

    private static function assertNear(mixed $checker, mixed $ours, string $what): void
    {
        if (!is_int($checker) && !is_float($checker)) {
            self::assertSame($checker, $ours, $what);

            return;
        }
        self::assertTrue(is_int($ours) || is_float($ours), "$what is a number");
        self::assertEqualsWithDelta((float) $checker, (float) $ours, 1e-9 * max(1.0, abs((float) $checker)), $what);
    }
}
