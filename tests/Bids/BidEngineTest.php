<?php

declare(strict_types=1);

namespace Tests\Bids;

use PHPUnit\Framework\TestCase;
use Prosper202\Bids\BidEngine;

/**
 * BidEngine is a port of a JavaScript bid calculator. Its answers are held
 * to the calculator's own: fixtures/bid-calculator-goldens.json is
 * the JavaScript engine's output for these inputs (run under node), and
 * every figure here must match it to 1e-9, the drivers in the same order.
 * One difference is kept on purpose: the calculator stopped the margin
 * driver's better swing at 99%, this stops it at 100%, the most a margin
 * can be, so the two margin drivers past 83% (saas, course) carry this
 * engine's figure.
 */
final class BidEngineTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}> */
    public static function goldens(): array
    {
        $json = file_get_contents(__DIR__ . '/fixtures/bid-calculator-goldens.json');
        self::assertIsString($json);
        $cases = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($cases as $name => $case) {
            $out[$name] = [$case, self::inputs($case['input'])];
        }

        return $out;
    }

    /**
     * @dataProvider goldens
     * @param array<string, mixed> $case
     * @param array<string, mixed> $inputs
     */
    public function testAnswersAsTheCalculatorDoes(array $case, array $inputs): void
    {
        $got = BidEngine::analyze($inputs);
        $want = $case['output'];

        self::assertSame(array_column($want['tornado'], 'k'), array_column($got['tornado'], 'k'), 'drivers in order');
        self::assertSame(array_key_exists('current', $want), array_key_exists('current', $got));
        self::assertSame($want['firstLoss'], $got['firstLoss']);
        self::assertNumbers($want, $got, 'analyze');

        foreach ([0, 1, 2, 5, 12, 60] as $n => $months) {
            self::assertNumber($case['profit'][$n], BidEngine::profit($inputs, $months), "profit($months)");
            self::assertNumber($case['revenue'][$n], BidEngine::revenue($inputs, $months), "revenue($months)");
        }
    }

    public function testADriverAtItsMostStaysThere(): void
    {
        $inputs = self::inputs([
            'model' => 'orders', 'price' => 100, 'churn' => 0, 'repeat' => 2, 'horizon' => 12,
            'margin' => 1, 'fees' => 0, 'refunds' => 1, 'fixed' => 0, 'cr' => 0.05, 'close' => 1, 'keep' => 0.3,
            'current' => 0, 'platforms' => [],
        ]);
        $margin = ['margin' => 0.8] + $inputs;
        $better = array_column(BidEngine::drivers($margin), null, 'k');
        self::assertSame(
            BidEngine::core(['margin' => 0.96] + $inputs)['tgtCpc'] - BidEngine::core($margin)['tgtCpc'],
            $better['margin']['better'],
            'a margin moved 20% is that margin'
        );

        $refunds = ['refunds' => 0.9] + $inputs;
        $worse = array_column(BidEngine::drivers($refunds), null, 'k');
        self::assertSame(
            BidEngine::core(['refunds' => 1.0] + $inputs)['tgtCpc'] - BidEngine::core($refunds)['tgtCpc'],
            $worse['refunds']['worse'],
            'refunds moved past 100% stop at 100%'
        );

        $refunds = ['refunds' => 0.1] + $inputs;
        $atMost = array_column(BidEngine::drivers($refunds), null, 'k');
        self::assertSame(0.0, $atMost['margin']['better'], 'a margin of 100% cannot get better');
    }

    public function testRefusesWhatTheCalculatorRefuses(): void
    {
        $inputs = self::inputs([
            'model' => 'subscription', 'price' => 0, 'churn' => 1, 'repeat' => 0, 'horizon' => 12,
            'margin' => 0, 'fees' => 0, 'refunds' => 0, 'fixed' => 0, 'cr' => 1.5, 'close' => 0, 'keep' => 0,
            'current' => 0, 'platforms' => [],
        ]);
        self::assertSame([
            'Enter a price or order value above zero.',
            'Click conversion rate has to be between 0% and 100%.',
            'Close rate has to be between 0% and 100%.',
            'Gross margin has to be between 0% and 100%.',
            'Monthly churn has to be under 100%.',
        ], BidEngine::problems($inputs));
        $this->expectException(\InvalidArgumentException::class);
        BidEngine::analyze($inputs);
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private static function inputs(array $raw): array
    {
        $floats = ['price', 'churn', 'repeat', 'margin', 'fees', 'refunds', 'fixed', 'cr', 'close', 'keep', 'current'];
        foreach ($floats as $k) {
            $raw[$k] = (float) $raw[$k];
        }
        $raw['horizon'] = (int) $raw['horizon'];
        $raw['platforms'] = array_map(
            static fn (array $p): array => [
                'name' => (string) $p['name'], 'ctr' => (float) $p['ctr'], 'crMult' => (float) $p['crMult'],
            ],
            $raw['platforms']
        );

        return $raw;
    }

    private static function assertNumbers(mixed $want, mixed $got, string $path): void
    {
        if (is_array($want)) {
            self::assertIsArray($got, $path);
            foreach ($want as $k => $v) {
                self::assertArrayHasKey($k, $got, "$path.$k");
                self::assertNumbers($v, $got[$k], "$path.$k");
            }

            return;
        }
        if (is_int($want) || is_float($want)) {
            self::assertNumber((float) $want, $got, $path);

            return;
        }
        self::assertSame($want, $got, $path);
    }

    private static function assertNumber(float $want, mixed $got, string $path): void
    {
        self::assertTrue(is_int($got) || is_float($got), "$path is a number");
        self::assertEqualsWithDelta($want, (float) $got, 1e-9 * max(1.0, abs($want)), $path);
    }
}
