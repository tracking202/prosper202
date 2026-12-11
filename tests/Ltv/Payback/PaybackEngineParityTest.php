<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Payback\PaybackEngine;

/**
 * The payback model was written first in JavaScript, for a calculator that
 * runs in the browser; PaybackEngine is its port. Two implementations of one
 * answer drift unless something compares them (CLAUDE.md #24), so
 * payback-reference-answers.json holds what the JavaScript answers on each
 * case below, and PaybackEngine has to give the same answer field by field.
 * The reference engine is not in this repository; regenerating the file
 * runs it on cases() and writes each input beside its answer.
 */
final class PaybackEngineParityTest extends TestCase
{
    /** @return list<array<string, ?float>> */
    public static function cases(): array
    {
        $saas = [
            'paid_spend' => 30000.0, 'other_spend' => 5000.0, 'paid_customers' => 100.0, 'all_customers' => 150.0,
            'arpa' => 49.0, 'gross_margin' => 0.8, 'logo_churn' => 0.03, 'revenue_churn' => 0.025,
            'expansion' => 0.01, 'annual_share' => 0.3, 'annual_discount' => 0.15, 'horizon_months' => 60.0,
        ];

        return [
            $saas,
            // Paid only: no blended figure.
            ['paid_spend' => 12000.0, 'paid_customers' => 40.0, 'arpa' => 99.0, 'gross_margin' => 0.75,
                'logo_churn' => 0.04],
            // Blended only: spend that no paid count goes with.
            ['other_spend' => 8000.0, 'all_customers' => 25.0, 'arpa' => 30.0, 'gross_margin' => 0.9,
                'logo_churn' => 0.02],
            // Expansion outgrows churn: no textbook formula, net-negative churn.
            ['paid_spend' => 50000.0, 'paid_customers' => 20.0, 'arpa' => 400.0, 'gross_margin' => 0.85,
                'logo_churn' => 0.01, 'revenue_churn' => 0.01, 'expansion' => 0.02],
            // Churn with no revenue figure and some expansion: revenue churn read from logo churn.
            ['paid_spend' => 9000.0, 'paid_customers' => 30.0, 'arpa' => 25.0, 'gross_margin' => 0.7,
                'logo_churn' => 0.05, 'expansion' => 0.005],
            // Never pays back within 600 months.
            ['paid_spend' => 100000.0, 'paid_customers' => 10.0, 'arpa' => 20.0, 'gross_margin' => 0.5,
                'logo_churn' => 0.2],
            // No churn at all: r = 1 exactly, lifetime infinite.
            ['paid_spend' => 1000.0, 'paid_customers' => 10.0, 'arpa' => 10.0, 'gross_margin' => 1.0,
                'logo_churn' => 0.0],
            // Everyone annual, a long horizon, and one clamped past its ends.
            ['paid_spend' => 6000.0, 'paid_customers' => 12.0, 'all_customers' => 12.0, 'arpa' => 60.0,
                'gross_margin' => 0.8, 'logo_churn' => 0.02, 'annual_share' => 1.0, 'annual_discount' => 0.2,
                'horizon_months' => 240.0],
            ['paid_spend' => 6000.0, 'paid_customers' => 12.0, 'arpa' => 60.0, 'gross_margin' => 0.8,
                'logo_churn' => 0.02, 'annual_share' => 1.4, 'annual_discount' => 0.95, 'horizon_months' => 999.0],
            ['paid_spend' => 6000.0, 'paid_customers' => 12.0, 'arpa' => 60.0, 'gross_margin' => 0.8,
                'logo_churn' => 0.02, 'horizon_months' => 3.0, 'expansion' => -0.5, 'other_spend' => -10.0],
            // Half a month rounds up.
            ['paid_spend' => 6000.0, 'paid_customers' => 12.0, 'arpa' => 60.0, 'gross_margin' => 0.8,
                'logo_churn' => 0.02, 'horizon_months' => 36.5],
            // Cheap enough to pay back in the first month.
            ['paid_spend' => 100.0, 'paid_customers' => 10.0, 'arpa' => 50.0, 'gross_margin' => 0.8,
                'logo_churn' => 0.03],
            // No churn, so payback and the ratio land exactly on the marks' edges:
            // 12 and 24 months, 3 and 1 times.
            ['paid_spend' => 1200.0, 'paid_customers' => 10.0, 'arpa' => 10.0, 'gross_margin' => 1.0,
                'logo_churn' => 0.0],
            ['paid_spend' => 2400.0, 'paid_customers' => 10.0, 'arpa' => 10.0, 'gross_margin' => 1.0,
                'logo_churn' => 0.0],
            ['paid_spend' => 2000.0, 'paid_customers' => 10.0, 'arpa' => 10.0, 'gross_margin' => 1.0,
                'logo_churn' => 0.0],
            ['paid_spend' => 6000.0, 'paid_customers' => 10.0, 'arpa' => 10.0, 'gross_margin' => 1.0,
                'logo_churn' => 0.0],
            // Refused: each problem the model refuses.
            ['paid_spend' => 100.0, 'paid_customers' => 10.0, 'arpa' => 0.0, 'gross_margin' => 0.8,
                'logo_churn' => 0.03],
            ['paid_spend' => 100.0, 'paid_customers' => 10.0, 'arpa' => 50.0, 'gross_margin' => 1.2,
                'logo_churn' => 0.03],
            ['paid_spend' => 100.0, 'paid_customers' => 10.0, 'arpa' => 50.0, 'gross_margin' => 0.8],
            ['paid_spend' => 100.0, 'paid_customers' => 10.0, 'arpa' => 50.0, 'gross_margin' => 0.8,
                'logo_churn' => 0.03, 'revenue_churn' => 1.0],
            ['arpa' => 50.0, 'gross_margin' => 0.8, 'logo_churn' => 0.03],
            ['paid_spend' => 100.0, 'paid_customers' => 20.0, 'all_customers' => 10.0, 'arpa' => 50.0,
                'gross_margin' => 0.8, 'logo_churn' => 0.03],
            [],
        ];
    }

    public function testThePortAnswersWhatTheReferenceAnswers(): void
    {
        $text = file_get_contents(__DIR__ . '/payback-reference-answers.json');
        self::assertIsString($text, 'the reference answers were read');
        $reference = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        $cases = self::cases();
        self::assertIsArray($reference);
        self::assertCount(count($cases), $reference, 'one reference answer per case');

        foreach ($cases as $i => $case) {
            self::assertEquals($case, $reference[$i]['input'], "case $i: the reference answered these inputs");
            $answer = $reference[$i]['answer'];
            $ours = PaybackEngine::calc($case);
            if (isset($answer['problems'])) {
                self::assertArrayHasKey('problems', $ours, "case $i: the reference refuses these numbers");
                self::assertCount($answer['problems'], $ours['problems'], "case $i");
                continue;
            }
            self::assertArrayNotHasKey('problems', $ours, "case $i");
            $shared = array_values(array_intersect(array_keys($ours), array_keys($answer)));
            self::assertSame(array_keys($answer), $shared, "case $i: the fields");
            foreach ($answer as $key => $value) {
                self::assertSameAnswer($value, $ours[$key], "case $i: $key");
            }
        }
    }

    private static function assertSameAnswer(mixed $expected, mixed $ours, string $what): void
    {
        if (is_array($expected)) {
            self::assertIsArray($ours, $what);
            self::assertSame(array_keys($expected), array_keys($ours), $what);
            foreach ($expected as $key => $value) {
                self::assertSameAnswer($value, $ours[$key], "$what.$key");
            }

            return;
        }
        if (!is_int($expected) && !is_float($expected)) {
            self::assertSame($expected, $ours, $what);

            return;
        }
        self::assertTrue(is_int($ours) || is_float($ours), "$what is a number");
        self::assertEqualsWithDelta((float) $expected, (float) $ours, 1e-9 * max(1.0, abs((float) $expected)), $what);
    }
}
