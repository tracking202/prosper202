<?php

declare(strict_types=1);

namespace Tests\Report\Claims;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Claims\PlatformClaims;

final class PlatformClaimsTest extends TestCase
{
    /** @return array<int, array{name: string, conversions: int, revenue: float, cost: float}> */
    private static function tracked(): array
    {
        return [
            3 => ['name' => 'Facebook', 'conversions' => 300, 'revenue' => 15000.0, 'cost' => 6000.0],
            5 => ['name' => 'Google Ads', 'conversions' => 250, 'revenue' => 12000.0, 'cost' => 5000.0],
        ];
    }

    /** @return list<array{id: int, conversions: float, revenue: ?float, view_through: ?float}> */
    private static function claims(): array
    {
        return [
            ['id' => 3, 'conversions' => 480.0, 'revenue' => 24000.0, 'view_through' => 120.0],
            ['id' => 5, 'conversions' => 260.0, 'revenue' => 13000.0, 'view_through' => null],
        ];
    }

    /** The sales are counted whatever they were paid in; the revenue in one currency is not all a source earned. */
    public function testASourceThatEarnedInAnotherCurrencyHasNoRevenueToCompare(): void
    {
        $tracked = self::tracked();
        $tracked[3]['other_currency'] = true;
        [$meta, $google] = PlatformClaims::compare(self::claims(), $tracked, ['conversions' => 1000, 'revenue' => 50000.0], false)['data'];

        self::assertNull($meta['revenue_over_claim']);
        self::assertNull($meta['roas_tracked']);
        self::assertSame([1.6, 20.0, 4.0], [$meta['over_claim'], $meta['cpa_tracked'], $meta['roas_claimed']]);
        self::assertSame(2.4, $google['roas_tracked']);
    }

    public function testEachClaimIsMeasuredAgainstTheSourcesOwnCount(): void
    {
        $out = PlatformClaims::compare(self::claims(), self::tracked(), ['conversions' => 1000, 'revenue' => 50000.0], false);
        [$meta, $google] = $out['data'];

        self::assertSame(3, $meta['ppc_network_id']);
        self::assertSame('Meta', $meta['platform']);
        self::assertSame('7-day click, 1-day engage-through, 1-day view', $meta['platform_window']);
        self::assertSame(480.0, $meta['counted_conversions']);
        self::assertSame(300, $meta['tracked_conversions']);
        self::assertSame(180.0, $meta['extra_conversions']);
        self::assertSame(1.6, $meta['over_claim']);
        self::assertSame(1.6, $meta['revenue_over_claim']);
        self::assertSame(12.5, $meta['cpa_claimed']);
        self::assertSame(20.0, $meta['cpa_tracked']);
        self::assertSame(4.0, $meta['roas_claimed']);
        self::assertSame(2.5, $meta['roas_tracked']);
        self::assertSame(0.25, $meta['view_share']);
        // The calculator's modeled share over the 550 sales the two sources had:
        // 480 * (1 - (260 / 550) / 2).
        self::assertEqualsWithDelta(366.55, $meta['likely_share'], 0.005);
        self::assertFalse($meta['claim_above_sales']);

        self::assertSame(1.04, $google['over_claim']);
        self::assertNull($google['view_through']);
        self::assertNull($google['view_share']);

        $t = $out['totals'];
        self::assertSame(1000, $t['conversions']);
        self::assertSame(550, $t['claimed_sources_conversions']);
        self::assertSame(450, $t['other_conversions']);
        self::assertSame(740.0, $t['claimed']);
        self::assertSame(190.0, $t['extra_conversions']);
        self::assertSame(1.3455, $t['over_claim']);
        self::assertSame('over', $t['verdict']);
        self::assertSame(37000.0, $t['claimed_revenue']);
        self::assertSame(11000.0, $t['cost']);
        self::assertFalse($out['click_only']);
    }

    public function testClickOnlyTakesViewThroughOut(): void
    {
        $out = PlatformClaims::compare(self::claims(), self::tracked(), ['conversions' => 1000, 'revenue' => 50000.0], true);
        $meta = $out['data'][0];
        self::assertTrue($out['click_only']);
        self::assertSame(480.0, $meta['claimed_conversions']);
        self::assertSame(360.0, $meta['counted_conversions']);
        self::assertSame(1.2, $meta['over_claim']);
        self::assertSame(18000.0, $meta['counted_revenue']);
        self::assertSame(620.0, $out['totals']['claimed']);
    }

    public function testASourceWithNoConversionsHasNoRatio(): void
    {
        $tracked = self::tracked();
        $tracked[5]['conversions'] = 0;
        $tracked[5]['revenue'] = 0.0;
        $out = PlatformClaims::compare(self::claims(), $tracked, ['conversions' => 1000, 'revenue' => 50000.0], false);
        self::assertNull($out['data'][1]['over_claim']);
        self::assertNull($out['data'][1]['cpa_tracked']);
        self::assertNull($out['data'][1]['revenue_over_claim']);
        self::assertSame(260.0, $out['data'][1]['extra_conversions']);
    }

    public function testNoSalesAtAllGiveNoVerdict(): void
    {
        $tracked = self::tracked();
        foreach ($tracked as &$s) {
            $s['conversions'] = 0;
            $s['revenue'] = 0.0;
            $s['cost'] = 0.0;
        }
        unset($s);
        $out = PlatformClaims::compare(self::claims(), $tracked, ['conversions' => 0, 'revenue' => 0.0], false);
        self::assertNull($out['totals']['verdict']);
        self::assertNull($out['totals']['over_claim']);
        self::assertNull($out['totals']['likely_unclaimed']);
        self::assertNull($out['data'][0]['likely_share']);
        self::assertNull($out['data'][0]['cpa_claimed']);
        // A claim against no sales is still above them: the flag needs no share.
        self::assertTrue($out['data'][0]['claim_above_sales']);
    }

    public function testAClaimedSourceWithoutFiguresIsAnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PlatformClaims::compare([['id' => 9, 'conversions' => 1.0, 'revenue' => null, 'view_through' => null]], self::tracked(), ['conversions' => 1, 'revenue' => 0.0], false);
    }

    public function testAClaimAgainstNoneOfItsSourcesSalesIsAnOverClaim(): void
    {
        // The claimed sources counted nothing while other sources sold: a
        // platform claiming sales Prosper202 never saw from it.
        $tracked = [3 => ['name' => 'Facebook', 'conversions' => 0, 'revenue' => 0.0, 'cost' => 100.0]];
        $claims = [['id' => 3, 'conversions' => 50.0, 'revenue' => null, 'view_through' => null]];
        $out = PlatformClaims::compare($claims, $tracked, ['conversions' => 40, 'revenue' => 2000.0], false);
        self::assertSame('over', $out['totals']['verdict']);
        self::assertSame(0, $out['totals']['claimed_sources_conversions']);
        self::assertSame(40, $out['totals']['other_conversions']);
        self::assertNull($out['totals']['over_claim']);
        self::assertTrue($out['data'][0]['claim_above_sales']);
    }

    public function testVerdictBand(): void
    {
        self::assertSame('matches', PlatformClaims::verdict(103.0, 100, 100));
        self::assertSame('over', PlatformClaims::verdict(103.01, 100, 100));
        self::assertSame('matches', PlatformClaims::verdict(97.0, 100, 100));
        self::assertSame('under', PlatformClaims::verdict(96.99, 100, 100));
        self::assertSame('over', PlatformClaims::verdict(5.0, 0, 40));
        self::assertSame('matches', PlatformClaims::verdict(0.0, 0, 40));
        self::assertNull(PlatformClaims::verdict(5.0, 0, 0));
    }

    public function testClaimedRevenueIsHeldToTheRevenueBeforeRefunds(): void
    {
        // Facebook kept 15,000 after 1,000 of refunds: the platform still credits the 16,000 it saw sold.
        $tracked = self::tracked();
        $tracked[3]['refunds'] = 1000.0;
        $out = PlatformClaims::compare(
            [['id' => 3, 'conversions' => 300.0, 'revenue' => 16000.0, 'view_through' => null]],
            $tracked,
            ['conversions' => 1000, 'revenue' => 50000.0, 'refunds' => 1500.0],
            false
        );
        $meta = $out['data'][0];
        self::assertSame(15000.0, $meta['tracked_revenue']);
        self::assertSame(16000.0, $meta['tracked_revenue_before_refunds']);
        self::assertSame(1000.0, $meta['refunded']);
        self::assertSame(1.0, $meta['revenue_over_claim']);
        self::assertSame(2.5, $meta['roas_tracked']);
        self::assertSame(51500.0, $out['totals']['revenue_before_refunds']);
        self::assertSame(16000.0, $out['totals']['claimed_sources_revenue_before_refunds']);
    }
}
