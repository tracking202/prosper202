<?php

declare(strict_types=1);

namespace Tests\Ltv\Cohort;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\Cohort\CohortCurves;

/**
 * The cohort curve model was written first in JavaScript, for a calculator
 * that runs in the browser; CohortCurves is its port. Two implementations of
 * one answer drift unless something compares them (CLAUDE.md #24), so
 * cohort-curves-reference-answers.json holds what the JavaScript answers for
 * each case (its input beside its answer), and CohortCurves has to give the
 * same answer field by field: the fits, the seeded draws behind every range,
 * the refits behind the all-cohort band, the trend and the verdict. The
 * reference engine is not in this repository.
 *
 * The cases: two years of cohorts with a discount; a few short cohorts;
 * three cohorts (the fewest the refits run on) and two (none); reactivations
 * (a later month above the one before); one cohort with only its first month
 * (nothing to fit); newer cohorts retaining clearly better; everyone retained;
 * and cohorts given out of order with very different sizes.
 */
final class CohortCurvesParityTest extends TestCase
{
    public function testThePortAnswersWhatTheReferenceAnswers(): void
    {
        $text = file_get_contents(__DIR__ . '/cohort-curves-reference-answers.json');
        self::assertIsString($text, 'the reference answers were read');
        $reference = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($reference);
        self::assertCount(9, $reference, 'one reference answer per case');

        $verdicts = [];
        foreach ($reference as $i => $case) {
            $ours = CohortCurves::analyse($case['input']['cohorts'], (float) $case['input']['discount']);
            if ($case['answer'] === null) {
                self::assertNull($ours, "case $i: nothing to fit");
                continue;
            }
            self::assertIsArray($ours, "case $i");
            self::assertSame(array_keys($case['answer']), array_keys($ours), "case $i: the fields");
            self::assertSameAnswer($case['answer'], $ours, "case $i");
            $verdicts[] = $ours['verdict']['dir'] ?? null;
        }
        // The cases reach each answer the verdict can give.
        self::assertContains('better', $verdicts);
        self::assertContains('worse', $verdicts);
        self::assertContains('flat', $verdicts);
    }

    public function testTheSameCohortsGiveTheSameAnswer(): void
    {
        $cohorts = [
            ['key' => 24300, 'counts' => [100, 80, 70, 64, 60]],
            ['key' => 24301, 'counts' => [120, 95, 84, 77]],
            ['key' => 24302, 'counts' => [90, 70, 62]],
        ];
        self::assertSame(
            json_encode(CohortCurves::analyse($cohorts, 0.1)),
            json_encode(CohortCurves::analyse($cohorts, 0.1)),
            'the draws are seeded per call'
        );
    }

    public function testACohortWithNoCustomersIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CohortCurves::analyse([['key' => 24300, 'counts' => [0, 0]]], 0.0);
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
        self::assertEqualsWithDelta((float) $expected, (float) $ours, 1e-8 * max(1.0, abs((float) $expected)), $what);
    }
}
