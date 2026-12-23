<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\PriceTestsController;
use PHPUnit\Framework\TestCase;

/**
 * A price test read by segment makes one call per group: at 95% each, ten
 * groups with no difference name a winner somewhere about four times in ten.
 * PriceTestsController::holm() lets a group's clear call stand only under
 * Holm's step-down across the groups judged, and holds the rest.
 */
final class PriceTestSegmentsAreReadTogetherTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function row(string $name, string $kind, float $p): array
    {
        return [
            'name' => $name,
            'verdict' => ['kind' => $kind, 'pick' => 'B', 'price' => 29.0, 'held' => null, 'held_by' => [], 'sequential_p' => $p, 'summary' => 'as it was'],
            // The chances are not what the step-down reads.
            'prices' => [['name' => 'A', 'chance_best' => 0.5], ['name' => 'B', 'chance_best' => 0.5]],
            'differs' => $kind !== 'open',
            'problems' => [],
            'warnings' => [],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function holm(array $rows, float $confidence = 0.95): array
    {
        $method = new \ReflectionMethod(PriceTestsController::class, 'holm');

        return $method->invoke(null, $rows, $confidence);
    }

    public function testACallStandsOnlyWhereItsPValueClearsItsRank(): void
    {
        // Five groups judged: the surest call needs its sequential p-value within 0.05 / 5,
        // the next within 0.05 / 4, and a call fails once one before it has.
        $rows = [
            self::row('US', 'clear', 0.04),
            self::row('CA', 'clear', 0.001),
            self::row('GB', 'clear', 0.01),
            self::row('DE', 'open', 0.3),
            self::row('FR', 'safe', 0.4),
            ['name' => 'AU', 'verdict' => null, 'prices' => [], 'differs' => false, 'problems' => ['No price has a sale yet.'], 'warnings' => []],
        ];
        $out = self::holm($rows);
        self::assertSame(['open', 'clear', 'clear', 'open', 'safe'], array_column(array_column(array_slice($out, 0, 5), 'verdict'), 'kind'));
        self::assertSame('clear', $out[0]['verdict']['held']);
        self::assertSame(['many_segments'], $out[0]['verdict']['held_by']);
        self::assertFalse($out[0]['differs']);
        self::assertStringStartsWith('Too early to call in this group: B (29) is ahead', $out[0]['verdict']['summary']);
        self::assertTrue($out[1]['differs']);
        self::assertSame('as it was', $out[2]['verdict']['summary']);
        self::assertSame($rows[3], $out[3]);
        self::assertSame($rows[4], $out[4], 'a safe call rests on what it risks and stands');
        self::assertSame($rows[5], $out[5]);

        // A call fails once one before it has: the surest of three needs
        // 0.05 / 3, so none stands here, though the last's 0.022 is within
        // the 0.05 its own rank would allow.
        $out = self::holm([self::row('US', 'clear', 0.02), self::row('CA', 'clear', 0.021), self::row('GB', 'clear', 0.022)]);
        self::assertSame(['open', 'open', 'open'], array_column(array_column($out, 'verdict'), 'kind'));
        // The second of two needs only 0.05: 0.035 stands, where 0.05 / 2 for each would not.
        $out = self::holm([self::row('US', 'clear', 0.01), self::row('CA', 'clear', 0.035)]);
        self::assertSame(['clear', 'clear'], array_column(array_column($out, 'verdict'), 'kind'));

        // One group judged is read at the confidence asked.
        self::assertSame('clear', self::holm([self::row('US', 'clear', 0.049)])[0]['verdict']['kind']);
    }
}
