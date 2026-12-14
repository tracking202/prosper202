<?php

declare(strict_types=1);

namespace Tests\Stats;

use PHPUnit\Framework\TestCase;
use Prosper202\Stats\PriceTestAnalysis;

/**
 * The price test calculator exists twice: the published calculator runs it
 * in the visitor's browser (price-test-reference-engine.js, its engine as
 * published), and PriceTestAnalysis runs it on Prosper202's own clicks. Two
 * implementations of one answer drift unless something compares them
 * (CLAUDE.md #24), so this runs the calculator's engine under node on the same
 * numbers and requires the same answer: the seeded Monte Carlo draw for
 * draw, so every chance, loss and interval to the last bit the two
 * runtimes' maths libraries allow.
 *
 * Where the app departs from the calculator on purpose it is held to the
 * calculator only up to that departure: a held call is compared by the
 * call it holds (`held`); a price with counted refunds starts from every
 * price's refund share rather than Beta(1, 1), which changes the draws, so
 * those cases compare what is read straight from the counts and not what is
 * drawn; a clear call also needs the sequential test (`sequential_p`), so a
 * calculator's clear call it does not back is safe or open here; and the traffic still needed is sized on `mde`, which the
 * calculator does not have (PriceTestAnalysisTest holds the plan).
 */
final class PriceTestAnalysisParityTest extends TestCase
{
    /**
     * The calculator's rows ({price, n, c, refund}) and options ({cost, conf, tol,
     * monthly, daily, draws}).
     *
     * @return list<array{rows: list<array<string, mixed>>, options: array<string, mixed>}>
     */
    private static function cases(): array
    {
        $row = static fn (float $price, int $n, int $c, ?array $refund = null): array => ['price' => $price, 'n' => $n, 'c' => $c, 'refund' => $refund];

        return [
            // Open, with counted refunds and a cost.
            ['rows' => [$row(29, 4100, 164, ['count' => 8]), $row(39, 4000, 130, ['count' => 5]), $row(49, 4050, 101, ['count' => 4])],
                'options' => ['cost' => 5, 'monthly' => 30000, 'daily' => 1000]],
            // A clear winner at the higher price.
            ['rows' => [$row(19, 8000, 400), $row(29, 8000, 390)], 'options' => []],
            // A stated refund rate, taken as known.
            ['rows' => [$row(49, 3000, 120, ['rate' => 0.08]), $row(59, 3000, 110, ['rate' => 0.12])], 'options' => ['monthly' => 9000]],
            // A safe pick at a looser tolerance, fewer draws.
            ['rows' => [$row(10, 20000, 1000), $row(10.5, 20000, 990)], 'options' => ['tol' => 0.05, 'draws' => 5000]],
            // Few sales, uneven traffic, prices given out of order.
            ['rows' => [$row(99, 900, 6, ['count' => 1]), $row(79, 2000, 9), $row(129.99, 1000, 3)], 'options' => ['cost' => 20, 'daily' => 150]],
            // Large counts: the beta draws take the normal approximation.
            ['rows' => [$row(5, 400000, 24000), $row(6, 400000, 21000)], 'options' => ['draws' => 3000, 'conf' => 0.9]],
            // Open with no traffic figure.
            ['rows' => [$row(25, 500, 20), $row(30, 500, 18), $row(35, 500, 15)], 'options' => []],
            // The calculator calls this clear on its chance alone; the sequential test does not back it.
            ['rows' => [$row(29, 3000, 150), $row(29.5, 3000, 190)], 'options' => []],
            // One price: the calculator refuses it.
            ['rows' => [$row(25, 500, 20)], 'options' => []],
        ];
    }

    public function testTheAppAnswersWhatTheCalculatorAnswers(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node is not installed; the calculator\'s engine cannot be run here');
        }
        $cases = self::cases();
        $engineCases = array_map(static fn (array $case): array => [
            'rows' => $case['rows'],
            'options' => (object) $case['options'],
        ], $cases);
        $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/price-engine-harness.js') . ' '
            . escapeshellarg(json_encode($engineCases, JSON_THROW_ON_ERROR)) . ' 2>&1';
        exec($command, $lines, $status);
        $out = implode("\n", $lines);
        self::assertSame(0, $status, "the calculator's engine ran under node: $out");
        $engine = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($engine);
        self::assertCount(count($cases), $engine);

        $unbacked = 0;
        foreach ($cases as $i => $case) {
            $o = $case['options'];
            $prices = array_map(static fn (array $r): array => [
                'name' => (string) $r['price'],
                'price' => (float) $r['price'],
                'visitors' => $r['n'],
                'buyers' => $r['c'],
                'refunds' => $r['refund']['count'] ?? null,
                'refund_rate' => isset($r['refund']['rate']) ? (float) $r['refund']['rate'] : null,
            ], $case['rows']);
            $options = [];
            foreach (['cost' => 'cost_per_sale', 'conf' => 'confidence', 'tol' => 'tolerance', 'draws' => 'draws', 'monthly' => 'monthly_visitors', 'daily' => 'visitors_per_day'] as $theirs => $ours) {
                if (array_key_exists($theirs, $o)) {
                    $options[$ours] = $o[$theirs];
                }
            }
            $result = PriceTestAnalysis::analyze($prices, $options);
            if (isset($engine[$i]['problems'])) {
                self::assertArrayHasKey('problems', $result, "case $i: the calculator refuses these numbers");
                continue;
            }
            self::assertArrayNotHasKey('problems', $result, "case $i");
            $refundsCounted = array_filter(array_column($prices, 'refunds'), static fn (?int $r): bool => $r !== null) !== [];
            $drawn = ['buyer_rate_low', 'buyer_rate_high', 'revenue_per_visitor', 'revenue_per_visitor_low',
                'revenue_per_visitor_high', 'chance_best', 'expected_loss', 'loss_per_month'];
            if (!$refundsCounted) {
                $kind = $result['verdict']['held'] ?? $result['verdict']['kind'];
                if ($engine[$i]['verdict']['kind'] === 'clear' && $result['verdict']['sequential_p'] > 1 - ($case['options']['conf'] ?? 0.95)) {
                    // The calculator's clear call that the sequential test does not back.
                    self::assertContains($kind, ['safe', 'open'], "case $i: the verdict");
                    $unbacked++;
                } else {
                    self::assertSame($engine[$i]['verdict']['kind'], $kind, "case $i: the verdict");
                }
                self::assertSame($prices[$engine[$i]['verdict']['pick']]['name'], $result['verdict']['pick'], "case $i: the pick");
            }
            $few = array_map(static fn (mixed $p): string => (string) $p, $engine[$i]['few_sales']);
            self::assertSame($few, $result['few_sales'], "case $i: few sales");
            self::assertSame($engine[$i]['uneven'], in_array('uneven_traffic', $result['warnings'], true), "case $i: uneven traffic");
            foreach ($engine[$i]['prices'] as $j => $price) {
                foreach ($price as $key => $value) {
                    if ($refundsCounted && in_array($key, $drawn, true)) {
                        continue;
                    }
                    if ($key === 'vs_previous' && is_array($value)) {
                        foreach ($value as $vk => $vv) {
                            self::assertNear($vv, $result['prices'][$j]['vs_previous'][$vk], "case $i, price $j: vs_previous $vk");
                        }
                        continue;
                    }
                    self::assertNear($value, $result['prices'][$j][$key], "case $i, price $j: $key");
                }
            }
        }
        self::assertGreaterThan(0, $unbacked, 'a case holds the calculator\'s clear call that the sequential test does not back');
    }

    private static function assertNear(mixed $engine, mixed $ours, string $what): void
    {
        if (!is_int($engine) && !is_float($engine)) {
            self::assertSame($engine, $ours, $what);

            return;
        }
        self::assertTrue(is_int($ours) || is_float($ours), "$what is a number");
        self::assertEqualsWithDelta((float) $engine, (float) $ours, 1e-9 * max(1.0, abs((float) $engine)), $what);
    }
}
