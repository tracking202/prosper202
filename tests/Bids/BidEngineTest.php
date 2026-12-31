<?php

declare(strict_types=1);

namespace Tests\Bids;

use PHPUnit\Framework\TestCase;
use Prosper202\Bids\BidEngine;

/**
 * BidEngine is a port of a JavaScript bid calculator. Its answers are held
 * to the calculator's own where the model is the same: fixtures/
 * bid-calculator-goldens.json is the JavaScript engine's output for these
 * inputs (run under node), and with no discount and no repeat decay every
 * figure of a case without refunds must match it to 1e-9, the drivers in
 * the same order. One difference is kept on purpose: the calculator
 * stopped the margin driver's better swing at 99%, this stops it at 100%,
 * the most a margin can be.
 *
 * Refunds differ on purpose: the calculator took a refund off the first
 * sale and let the refunded customer go on renewing or reordering; here a
 * refunded customer brings nothing after, so the refund share comes off
 * the whole stream. For the cases with refunds the revenue still matches
 * the calculator's, and the profit is held to the new rule.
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
        if ($inputs['refunds'] > 0) {
            foreach ([0, 1, 2, 5, 12, 60] as $n => $months) {
                $revenue = BidEngine::revenue($inputs, $months);
                self::assertNumber($case['revenue'][$n], $revenue, "revenue($months)");
                self::assertNumber(
                    $revenue * (1 - $inputs['refunds']) * ($inputs['margin'] - $inputs['fees']) - $inputs['fixed'],
                    BidEngine::profit($inputs, $months),
                    "profit($months): a refunded customer brings nothing after"
                );
            }
            self::assertNumber(
                $case['output']['first'],
                BidEngine::core($inputs)['first'],
                'the first sale is as it was'
            );

            return;
        }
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

    public function testARefundedCustomerNeitherRenewsNorReorders(): void
    {
        $sub = self::inputs([
            'model' => 'subscription', 'price' => 40, 'churn' => 0.05, 'repeat' => 0, 'horizon' => 12,
            'margin' => 1, 'fees' => 0, 'refunds' => 0.2, 'fixed' => 0, 'cr' => 0.05, 'close' => 1, 'keep' => 0,
            'current' => 0, 'platforms' => [],
        ]);
        $stream = 40 * (1 - 0.95 ** 12) / 0.05;
        self::assertEqualsWithDelta(0.8 * $stream, BidEngine::profit($sub, 12), 1e-9);
        // The calculator's rule, which kept the refunded fifth renewing.
        $before = $stream - 40 * 0.2;
        self::assertGreaterThan(1.2, $before / BidEngine::profit($sub, 12), 'the old rule overstated it by 20%+');
        self::assertEqualsWithDelta(32.0, BidEngine::profit($sub, 1), 1e-9, 'the first sale is as before');
    }

    public function testFutureRevenueIsDiscountedAndRepeatOrdersDecay(): void
    {
        $orders = self::inputs([
            'model' => 'orders', 'price' => 100, 'churn' => 0, 'repeat' => 12, 'horizon' => 24,
            'margin' => 1, 'fees' => 0, 'refunds' => 0, 'fixed' => 0, 'cr' => 0.05, 'close' => 1, 'keep' => 0,
            'current' => 0, 'platforms' => [],
        ]);
        self::assertEqualsWithDelta(100 * (1 + 23), BidEngine::revenue($orders, 24), 1e-9, 'no decay, no discount');

        $decayed = ['halfLife' => 12.0] + $orders;
        $h = 0.5 ** (1 / 12);
        $sum = 0.0;
        for ($t = 1; $t < 24; $t++) {
            $sum += $h ** $t;
        }
        self::assertEqualsWithDelta(100 * (1 + $sum), BidEngine::revenue($decayed, 24), 1e-9);
        self::assertEqualsWithDelta(
            100 * 0.5,
            BidEngine::revenue($decayed, 13) - BidEngine::revenue($decayed, 12),
            1e-9,
            'a year on, the month\'s repeat orders are half the measured rate\'s'
        );

        $sub = self::inputs([
            'model' => 'subscription', 'price' => 10, 'churn' => 0.1, 'repeat' => 0, 'horizon' => 36,
            'margin' => 1, 'fees' => 0, 'refunds' => 0, 'fixed' => 0, 'cr' => 0.05, 'close' => 1, 'keep' => 0,
            'current' => 0, 'platforms' => [],
        ]);
        $discounted = ['discount' => 0.1] + $sub;
        $d = 1.1 ** (-1 / 12);
        $want = 0.0;
        for ($t = 0; $t < 36; $t++) {
            $want += 10 * 0.9 ** $t * $d ** $t;
        }
        self::assertEqualsWithDelta($want, BidEngine::revenue($discounted, 36), 1e-9);
        self::assertEqualsWithDelta(10.0, BidEngine::revenue($discounted, 1), 1e-12, 'the first payment is today\'s');
        self::assertLessThan(BidEngine::revenue($sub, 36), BidEngine::revenue($discounted, 36));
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
