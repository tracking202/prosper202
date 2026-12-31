<?php

declare(strict_types=1);

namespace Tests\Report\Pacing;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Pacing\PaceEngine;

/**
 * The pacing forecast exists twice: a JavaScript reference engine
 * (pace-engine-reference.js) and PaceEngine, which runs it for Prosper202. Two implementations of one answer
 * drift unless something compares them (CLAUDE.md #24), so this runs the
 * reference engine under node on the same days and requires the same answer,
 * the 2,000 simulated months included, to the last bit the two runtimes'
 * arithmetic allows.
 *
 * Both are handed today. The cases cover spend data that stops before
 * yesterday, sales still to come on recent clicks, lone odd days and the 1st
 * of a month.
 */
final class PaceEngineParityTest extends TestCase
{
    /** @return list<array{rows: list<array<string, mixed>>, hasRev: bool, opts: array<string, mixed>, today: int}> */
    private static function cases(): array
    {
        mt_srand(2026);
        $cases = [];
        $platforms = ['google', 'microsoft', 'meta', 'none'];
        for ($n = 0; $n < 36; $n++) {
            // Yesterday: a day of some month in 2025-2027 that is not its last.
            $year = 2025 + $n % 3;
            $month = 1 + $n % 12;
            $dim = (int) gmdate('t', gmmktime(0, 0, 0, $month, 1, $year));
            $yesterday = PaceEngine::dayOf(sprintf('%04d-%02d-%02d', $year, $month, mt_rand(1, $dim)));
            $history = [1, 3, 5, 9, 20, 40, 63, 70][$n % 8];
            $base = [3.0, 80.0, 450.0, 2600.0][$n % 4];
            $cpa = [12.0, 45.0, 140.0][$n % 3];
            $week = [1.0, 0.8 + mt_rand(0, 40) / 100, 1.1, 1.05, 1.0, 0.95, 0.7 + mt_rand(0, 30) / 100];
            $grow = (mt_rand(0, 60) - 30) / 1000;
            $hasRev = $n % 3 !== 0;
            $rows = [];
            for ($d = $yesterday - $history + 1; $d <= $yesterday; $d++) {
                if ($n % 5 === 2 && $d < $yesterday && mt_rand(0, 6) === 0) {
                    // A day with no clicks has no row. The reference reads its month off
                    // the last row, so yesterday has one.
                    continue;
                }
                $spend = $n % 7 === 4 && mt_rand(0, 3) === 0
                    ? 0.0
                    : round(
                        $base * (1 + $grow) ** ($d - $yesterday) * $week[PaceEngine::dow($d)]
                            * (0.75 + mt_rand(0, 50) / 100),
                        2
                    );
                if ($n % 5 === 3 && $d === $yesterday - 9) {
                    $spend = round($spend * ($n % 2 === 0 ? 6 : 0.1), 2);
                }
                $conv = $n % 11 === 6 ? 0 : (int) round($spend / $cpa * (0.5 + mt_rand(0, 100) / 100));
                $row = [
                    'date' => $d,
                    'spend' => $spend,
                    'conv' => $conv,
                    'rev' => $hasRev ? round($conv * (60 + mt_rand(0, 80)), 2) : null,
                ];
                if ($n % 3 === 2 && $yesterday - $d < 12 && $conv > 0) {
                    $toCome = $conv * 0.4 * exp(-($yesterday - $d) / 4);
                    $row += [
                        'toCome' => $toCome,
                        'toComeVar' => $toCome * (1 + $n % 4 / 2),
                        'revToCome' => $hasRev ? $toCome * 90 : 0.0,
                        'complete' => $toCome < 0.05 * ($conv + $toCome),
                    ];
                }
                $rows[] = $row;
            }
            if ($rows === []) {
                $rows[] = ['date' => $yesterday, 'spend' => 1.5, 'conv' => 0, 'rev' => $hasRev ? 0.0 : null];
            }
            $opts = ['platform' => $platforms[$n % 4], 'today' => $yesterday + 1];
            if ($n % 4 === 1) {
                $opts['spendThrough'] = $yesterday - 1 - $n % 3;
            }
            if ($n % 6 !== 5) {
                $opts['budget'] = round($base * $dim * [0.6, 0.95, 1.0, 1.2, 2.5][$n % 5], 2);
            }
            if ($n % 4 !== 3) {
                $opts['target'] = round($cpa * [0.7, 1.0, 1.3, 3.0][$n % 4], 2);
            }
            if ($n % 3 !== 1) {
                $opts['dailyBudget'] = round($base * [0.6, 1.0, 1.4][$n % 3], 2);
            }
            $cases[] = ['rows' => $rows, 'hasRev' => $hasRev, 'opts' => $opts, 'today' => $yesterday + 1];
        }
        // Spend winding down to nearly nothing, so the level's fit lands just
        // above 0 with an ordinary error. The first is the series that once
        // forecast INF and NAN.
        for ($n = 0; $n < 12; $n++) {
            $today = PaceEngine::dayOf('2026-12-10') + $n * 3;
            $step = $n === 0 ? 10.0 : mt_rand(5, 40);
            $off = $n === 0 ? -0.675 : -mt_rand(0, 1000) / 1000 * $step;
            $noise = $n === 0 ? 4.0 : mt_rand(0, 100) / 100 * $step;
            $rows = [];
            for ($i = 63; $i >= 1; $i--) {
                $spend = $i > 21 ? 300.0 : max(0.0, $step * ($i - 1) + $off + (($i % 3) - 1) * $noise);
                $rows[] = ['date' => $today - $i, 'spend' => round($spend, 2), 'conv' => 5, 'rev' => null];
            }
            $cases[] = [
                'rows' => $rows,
                'hasRev' => false,
                'opts' => ['platform' => $platforms[$n % 4], 'budget' => 9000.0, 'target' => 40.0],
                'today' => $today,
            ];
        }

        return $cases;
    }

    public function testTheAppAnswersWhatTheReferenceAnswers(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node is not installed; the reference engine cannot be run here');
        }
        $cases = self::cases();
        $input = tempnam(sys_get_temp_dir(), 'p202-pace-');
        self::assertIsString($input);
        try {
            $written = file_put_contents($input, json_encode(array_map(
                static fn (array $c): array => [
                    'rows' => $c['rows'],
                    'hasRev' => $c['hasRev'],
                    'opts' => (object) $c['opts'],
                ],
                $cases
            ), JSON_THROW_ON_ERROR));
            self::assertNotFalse($written, 'the cases could not be written for the reference');
            $harness = escapeshellarg(__DIR__ . '/pace-engine-harness.js');
            exec(escapeshellarg($node) . ' ' . $harness . ' ' . escapeshellarg($input) . ' 2>&1', $lines, $status);
        } finally {
            unlink($input);
        }
        $out = implode("\n", $lines);
        self::assertSame(0, $status, "the reference engine ran under node: $out");
        $reference = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($reference);
        self::assertCount(count($cases), $reference);

        $compared = 0;
        foreach ($cases as $i => $case) {
            $rows = array_map(static fn (array $r): array => [
                'date' => $r['date'],
                'spend' => (float) $r['spend'],
                'conv' => (float) $r['conv'],
                'rev' => $r['rev'] === null ? null : (float) $r['rev'],
            ] + $r, $case['rows']);
            $ours = PaceEngine::forecast($rows, $case['hasRev'], $case['today'], $case['opts']);
            foreach ($reference[$i] as $key => $theirs) {
                self::assertArrayHasKey($key, $ours, "case $i: $key");
                $compared += self::assertClose($theirs, $ours[$key], "case $i: $key");
            }
        }
        self::assertGreaterThan(5000, $compared, 'every figure was compared');
    }

    private static function assertClose(mixed $expected, mixed $actual, string $what): int
    {
        if (is_array($expected) || is_array($actual)) {
            self::assertIsArray($expected, $what);
            self::assertIsArray($actual, $what);
            $theirs = array_keys($expected);
            $mine = array_keys($actual);
            sort($theirs);
            sort($mine);
            self::assertSame($theirs, $mine, "$what: the same fields");
            $n = 0;
            foreach ($expected as $k => $v) {
                $n += self::assertClose($v, $actual[$k], "$what.$k");
            }

            return $n;
        }
        if (is_bool($expected) || $expected === null) {
            self::assertSame($expected, $actual, $what);

            return 1;
        }
        self::assertTrue(is_int($actual) || is_float($actual), "$what is a number");
        $scale = max(1.0, abs((float) $expected));
        self::assertEqualsWithDelta((float) $expected, (float) $actual, 1e-9 * $scale, $what);

        return 1;
    }
}
