<?php

declare(strict_types=1);

namespace Tests\Report\Claims;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Claims\ClaimsEngine;

final class ClaimsEngineTest extends TestCase
{
    public function testSharesSplitEachSharedSaleEvenly(): void
    {
        // Two platforms each claiming every one of 100 sales keep 50 apiece,
        // whichever overlap guess is made.
        $sh = ClaimsEngine::shares([100.0, 100.0], 100.0);
        foreach (['ind', 'nest', 'spread', 'lo', 'hi'] as $guess) {
            self::assertEqualsWithDelta([50.0, 50.0], $sh[$guess], 1e-9, $guess);
        }
        self::assertEqualsWithDelta(0.0, $sh['unclaimed'], 1e-9);
        self::assertSame([false, false], $sh['capped']);
    }

    public function testIndependentShareOfTwoClaims(): void
    {
        // p = 0.8 and 0.5: the first keeps its sales the other does not
        // claim, and half of those it does: 100 * 0.8 * (0.5 + 0.5 / 2) = 60.
        $sh = ClaimsEngine::shares([80.0, 50.0], 100.0);
        self::assertEqualsWithDelta([60.0, 30.0], $sh['ind'], 1e-9);
        self::assertEqualsWithDelta(10.0, $sh['unclaimed'], 1e-9);
    }

    public function testAClaimAboveEverySaleIsCapped(): void
    {
        $sh = ClaimsEngine::shares([150.0, 10.0], 100.0);
        self::assertSame([true, false], $sh['capped']);
        self::assertEqualsWithDelta(1.0, $sh['p'][0], 1e-12);
    }

    public function testNoSalesGiveNoShare(): void
    {
        $sh = ClaimsEngine::shares([10.0], 0.0);
        self::assertSame([0.0], $sh['ind']);
        self::assertSame([true], $sh['capped']);
    }

    public function testPoibinIsADistribution(): void
    {
        $d = ClaimsEngine::poibin([0.2, 0.5, 0.9]);
        self::assertCount(4, $d);
        self::assertEqualsWithDelta(1.0, array_sum($d), 1e-12);
        self::assertEqualsWithDelta(0.8 * 0.5 * 0.1, $d[0], 1e-12);
    }

    public function testOtherRevenueOfZeroIsZero(): void
    {
        // The calculator reads 0 as "not given" and guessed 40% of 1,000 from the
        // other sources' share of sales; Prosper202 knows it is 0.
        $rows = [['conv' => 60.0, 'rev' => 600.0, 'spend' => null, 'view' => null]];
        $known = ClaimsEngine::check($rows, ['orders' => 100.0, 'revenue' => 1000.0, 'other' => 40.0, 'otherRev' => 0.0]);
        self::assertSame(1000.0, $known['rev']['pool']);
        $guessed = ClaimsEngine::check($rows, ['orders' => 100.0, 'revenue' => 1000.0, 'other' => 40.0]);
        self::assertEqualsWithDelta(600.0, $guessed['rev']['pool'], 1e-9);
    }

    public function testClickOnlyNeedsAViewThroughFigure(): void
    {
        $rows = [['conv' => 60.0, 'rev' => null, 'spend' => null, 'view' => null]];
        self::assertFalse(ClaimsEngine::check($rows, ['orders' => 100.0, 'clickOnly' => true])['clickOnly']);
        $rows[0]['view'] = 20.0;
        $checked = ClaimsEngine::check($rows, ['orders' => 100.0, 'clickOnly' => true]);
        self::assertTrue($checked['clickOnly']);
        self::assertSame(40.0, $checked['rows'][0]['c']);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function names(): iterable
    {
        yield 'Facebook' => ['Facebook Ads', 'meta'];
        yield 'IG word' => ['IG Stories', 'meta'];
        yield 'ig inside a word' => ['Digital', null];
        yield 'pmax' => ['PMax', 'google'];
        yield 'YouTube' => ['YouTube', 'google'];
        yield 'Tik Tok' => ['Tik Tok', 'tiktok'];
        yield 'Linked In' => ['Linked In', 'linkedin'];
        yield 'Bing' => ['Bing Ads', 'microsoft'];
        yield 'unknown' => ['Taboola', null];
        yield 'empty' => ['', null];
    }

    /** @dataProvider names */
    public function testPlatformOfAName(string $name, ?string $id): void
    {
        self::assertSame($id, ClaimsEngine::platformOf($name)['id'] ?? null);
    }
}
