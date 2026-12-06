<?php

declare(strict_types=1);

namespace Tests\Report\ReviewPlan;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ReviewPlan\ActionPoints;

/**
 * Where a report row crosses a plan's action points, in both target modes.
 */
final class ActionPointsTest extends TestCase
{
    public function testCostPerConversion(): void
    {
        // Target $40: cut over $60, scale under $32 with 3 conversions; judged from $60 spent.
        $p = ActionPoints::of('cpa', 40.0, null, null, null, null);
        self::assertSame(60.0, $p->cutAt());
        self::assertSame(32.0, $p->scaleAt());
        self::assertSame(60.0, $p->minCost);
        self::assertNull($p->judge(59.99, 0, 0.0), 'too little spend to judge');
        self::assertSame('cut', $p->judge(60.0, 0, 0.0), 'spent with no conversion');
        self::assertSame('cut', $p->judge(121.0, 2, 0.0));
        self::assertNull($p->judge(120.0, 2, 0.0), 'exactly at the cut point');
        self::assertSame('scale', $p->judge(93.0, 3, 0.0));
        self::assertNull($p->judge(62.0, 2, 0.0), 'cheap, but too few conversions to scale on');
        self::assertNull($p->judge(0.0, 4, 0.0), 'no spend');
    }

    public function testReturnOnAdSpend(): void
    {
        // Target 3x: cut under 2x, scale over 3.75x with 3 conversions.
        $p = ActionPoints::of('roas', 3.0, null, null, 50.0, null);
        self::assertSame(2.0, $p->cutAt());
        self::assertSame(3.75, $p->scaleAt());
        self::assertSame('cut', $p->judge(100.0, 1, 199.0));
        self::assertNull($p->judge(100.0, 1, 200.0));
        self::assertSame('scale', $p->judge(100.0, 3, 376.0));
        self::assertNull($p->judge(100.0, 2, 500.0), 'too few conversions to scale on');
        self::assertNull($p->judge(49.0, 0, 0.0), 'under min_cost');
    }

    public function testTheMinimumSpendDefaultsFromWhatThePlanKnows(): void
    {
        self::assertSame(37.5, ActionPoints::of('roas', 4.0, null, null, null, null, 100.0)->minCost);
        self::assertSame(120.0, ActionPoints::of('roas', 4.0, null, null, null, null, null, 12000.0)->minCost);
        self::assertSame(0.0, ActionPoints::of('roas', 4.0, null, null, null, null)->minCost);
        self::assertSame(0.0, ActionPoints::of('cpa', 40.0, 2.0, 0.5, 0.0, 1)->minCost, 'an explicit 0 is kept');
        self::assertSame(80.0, ActionPoints::of('cpa', 40.0, 2.0, null, null, null)->minCost);
    }

    /** @return iterable<string, array{string, float, ?float, ?float}> */
    public static function refused(): iterable
    {
        yield 'unknown mode' => ['cac', 40.0, null, null];
        yield 'zero target' => ['cpa', 0.0, null, null];
        yield 'cut at the target' => ['cpa', 40.0, 1.0, null];
        yield 'scale at the target' => ['cpa', 40.0, null, 1.0];
        yield 'scale of nothing' => ['cpa', 40.0, null, 0.0];
    }

    /** @dataProvider refused */
    public function testPointsThatCannotBeActedOnAreRefused(string $mode, float $target, ?float $cut, ?float $scale): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ActionPoints::of($mode, $target, $cut, $scale, null, null);
    }
}
