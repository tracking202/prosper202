<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\CampaignFigures;
use PHPUnit\Framework\TestCase;
use Prosper202\Stats\SplitTestAnalysis;

/**
 * Every count of visitors or conversions a split test answers is in the
 * list a role without campaign data gets as null: a count the analysis
 * adds later is otherwise handed to that role.
 */
final class SplitTestFiguresAreMaskedTest extends TestCase
{
    public function testEveryVisitorOrConversionCountIsMasked(): void
    {
        $analysis = SplitTestAnalysis::analyze([
            ['name' => 'A', 'visitors' => 4000, 'conversions' => 200, 'revenue' => 900.0, 'revenue_squares' => 9000.0],
            ['name' => 'B', 'visitors' => 4100, 'conversions' => 240, 'revenue' => 1100.0, 'revenue_squares' => 11000.0],
        ], ['days' => 10, 'visitors_per_day' => 300]);
        self::assertArrayNotHasKey('problems', $analysis);

        $keys = [];
        $walk = static function (array $node) use (&$walk, &$keys): void {
            foreach ($node as $key => $value) {
                if (is_string($key)) {
                    $keys[$key] = true;
                }
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($analysis);

        $counts = array_values(array_filter(
            array_keys($keys),
            static fn (string $key): bool => preg_match('/visitors|conversions/', $key) === 1
        ));
        self::assertContains('visitors_needed_per_version', $counts, 'the walk reads the plan');
        self::assertSame([], array_values(array_diff($counts, CampaignFigures::SPLIT_TEST)));
    }
}
