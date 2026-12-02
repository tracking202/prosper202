<?php

declare(strict_types=1);

namespace Tests\Report\Claims;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Claims\ClaimsEngine;

/**
 * The over-claim check exists twice: the standalone calculator runs it in
 * the visitor's browser (claims-calculator.js, as published),
 * and ClaimsEngine runs it for Prosper202. Two implementations of one answer
 * drift unless something compares them (CLAUDE.md #24), so this runs the
 * calculator under node on the same numbers and requires the same answer,
 * to the last bit the two runtimes' arithmetic allows.
 *
 * The one known difference, an `otherRev` of 0 (the calculator guesses, Prosper202
 * takes it as 0), is kept out of these cases and pinned in ClaimsEngineTest.
 */
final class ClaimsEngineParityTest extends TestCase
{
    /** @return list<array{rows: list<array<string, mixed>>, opts: array<string, mixed>}> */
    private static function cases(): array
    {
        $row = static fn (string $name, ?float $conv, ?float $rev = null, ?float $spend = null, ?float $view = null): array
            => ['name' => $name, 'conv' => $conv, 'rev' => $rev, 'spend' => $spend, 'view' => $view];

        $cases = [
            // The calculator's own example shape: three platforms over-claiming 1,000 sales.
            ['rows' => [$row('Meta', 620, 41000, 12000, 140), $row('Google Ads', 540, 36000, 15000, 60), $row('TikTok', 210, 9000, 4000, 90)],
                'opts' => ['orders' => 1000, 'revenue' => 70000, 'other' => 150, 'otherRev' => 8000, 'clickOnly' => false]],
            ['rows' => [$row('Meta', 620, 41000, 12000, 140), $row('Google Ads', 540, 36000, 15000, 60), $row('TikTok', 210, 9000, 4000, 90)],
                'opts' => ['orders' => 1000, 'revenue' => 70000, 'other' => 150, 'otherRev' => 8000, 'clickOnly' => true]],
            // Under-claiming: the claims add up to fewer than the sales.
            ['rows' => [$row('facebook ads', 100, null, 900), $row('bing', 50, null, 300)],
                'opts' => ['orders' => 400, 'other' => 20]],
            // A claim above every sale is capped; equal claims tie in the nested order.
            ['rows' => [$row('LinkedIn', 500, 2000, 100), $row('Linked In 2', 500, 2000, 100), $row('Native', 10)],
                'opts' => ['orders' => 300, 'revenue' => 9000]],
            // Revenue on some rows only; other revenue guessed by the calculator (otherRev not given).
            ['rows' => [$row('Google', 80, 5000, 1000), $row('tik tok', 40, null, 700, 10), $row('IG', 30, 1500, 0)],
                'opts' => ['orders' => 200, 'revenue' => 12000, 'other' => 30, 'clickOnly' => true]],
            // Nothing to compare with: no orders.
            ['rows' => [$row('Meta', 10, 100, 50)], 'opts' => ['orders' => 0, 'revenue' => 0]],
            // Other sources at least as many as every sale: an empty pool.
            ['rows' => [$row('Meta', 10, 100, 50)], 'opts' => ['orders' => 100, 'revenue' => 1000, 'other' => 120, 'otherRev' => 1200]],
            // One platform alone.
            ['rows' => [$row('YouTube', 33.5, 999.99, 120.5, 3.25)], 'opts' => ['orders' => 31, 'revenue' => 1000, 'clickOnly' => true]],
        ];

        mt_srand(8);
        for ($n = 0; $n < 40; $n++) {
            $names = ['Meta', 'Google Ads', 'TikTok', 'LinkedIn', 'Microsoft Ads', 'Taboola', 'Reddit', 'Snap'];
            $orders = mt_rand(1, 5000);
            $rows = [];
            $m = mt_rand(1, 6);
            for ($i = 0; $i < $m; $i++) {
                $conv = round(mt_rand(0, $orders * 150) / 100, 2);
                $view = mt_rand(0, 2) === 0 ? null : round($conv * mt_rand(0, 100) / 100, 2);
                $rows[] = $row(
                    $names[$i],
                    $conv,
                    mt_rand(0, 3) === 0 ? null : round(mt_rand(0, 10_000_00) / 100, 2),
                    mt_rand(0, 3) === 0 ? null : round(mt_rand(0, 5_000_00) / 100, 2),
                    $view
                );
            }
            $opts = ['orders' => $orders, 'revenue' => mt_rand(0, 1) === 0 ? 0 : mt_rand(1, 200_000), 'other' => mt_rand(0, $orders), 'clickOnly' => mt_rand(0, 1) === 1];
            if (mt_rand(0, 1) === 1) {
                $opts['otherRev'] = mt_rand(1, 50_000);
            }
            $cases[] = ['rows' => $rows, 'opts' => $opts];
        }

        return $cases;
    }

    public function testTheAppAnswersWhatTheCalculatorAnswers(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node is not installed; the calculator cannot be run here');
        }
        $cases = self::cases();
        $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/claims-engine-harness.js') . ' '
            . escapeshellarg(json_encode(array_map(
                static fn (array $c): array => ['rows' => $c['rows'], 'opts' => (object) $c['opts']],
                $cases
            ), JSON_THROW_ON_ERROR)) . ' 2>&1';
        exec($command, $lines, $status);
        $out = implode("\n", $lines);
        self::assertSame(0, $status, "the calculator ran under node: $out");
        $calculator = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($calculator);
        self::assertCount(count($cases), $calculator);

        $compared = 0;
        foreach ($cases as $i => $case) {
            $rows = array_map(static fn (array $r): array => [
                'conv' => $r['conv'] === null ? null : (float) $r['conv'],
                'rev' => $r['rev'] === null ? null : (float) $r['rev'],
                'spend' => $r['spend'] === null ? null : (float) $r['spend'],
                'view' => $r['view'] === null ? null : (float) $r['view'],
            ], $case['rows']);
            $opts = array_map(static fn (mixed $v): mixed => is_int($v) ? (float) $v : $v, $case['opts']);
            $ours = ClaimsEngine::check($rows, $opts);

            self::assertSame($calculator[$i]['clickOnly'], $ours['clickOnly'], "case $i: click only");
            self::assertClose($calculator[$i]['conv'], $ours['conv'], "case $i: conversions");
            self::assertClose($calculator[$i]['rev'], $ours['rev'], "case $i: revenue");
            self::assertClose($calculator[$i]['spend'], $ours['spend'], "case $i: spend");
            foreach ($calculator[$i]['rows'] as $n => $theirs) {
                $mine = $ours['rows'][$n];
                foreach (['c', 'revC', 'sc', 'sr', 'cpaClaim', 'cpaReal', 'cpaRealLo', 'cpaRealHi', 'roasClaim', 'roasReal', 'roasRealLo', 'roasRealHi', 'viewShare'] as $key) {
                    self::assertClose($theirs[$key], $mine[$key] ?? null, "case $i row $n: $key");
                    $compared++;
                }
                $platform = ClaimsEngine::platformOf($case['rows'][$n]['name']);
                self::assertSame($theirs['platform'], $platform['id'] ?? null, "case $i row $n: platform of {$case['rows'][$n]['name']}");
            }
        }
        self::assertGreaterThan(500, $compared, 'every row was compared');
    }

    private static function assertClose(mixed $expected, mixed $actual, string $what): void
    {
        if (is_array($expected) || is_array($actual)) {
            self::assertIsArray($expected, $what);
            self::assertIsArray($actual, $what);
            self::assertSame(array_keys($expected), array_keys($actual), "$what: the same fields");
            foreach ($expected as $k => $v) {
                self::assertClose($v, $actual[$k], "$what.$k");
            }

            return;
        }
        if (is_bool($expected) || $expected === null) {
            self::assertSame($expected, $actual, $what);

            return;
        }
        self::assertTrue(is_int($actual) || is_float($actual), "$what is a number");
        $scale = max(1.0, abs((float) $expected));
        self::assertEqualsWithDelta((float) $expected, (float) $actual, 1e-9 * $scale, $what);
    }
}
