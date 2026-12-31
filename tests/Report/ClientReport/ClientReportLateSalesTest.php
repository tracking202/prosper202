<?php

declare(strict_types=1);

namespace Tests\Report\ClientReport;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ClientReport\ClientReport;
use Prosper202\Report\ClientReport\ClientReportText;

/**
 * A window whose late sales are still to come (options.arrived): read at what
 * it is expected to reach, one sale per click at most, nothing that rests on
 * conversions called until 95% of its sales are in, and its recent days kept
 * out of the tracking-gap and trend checks. Also which clicks it counted.
 */
final class ClientReportLateSalesTest extends TestCase
{
    private const array NOVEMBER = ['from' => '2026-11-01', 'to' => '2026-11-30'];

    private static function t(float $cost, float $clicks, float $conv, float $value = 0.0): array
    {
        return ['cost' => $cost, 'clicks' => $clicks, 'conv' => $conv, 'value' => $value];
    }

    /**
     * November read on December 1: its last days' sales not in yet, so 156
     * of the 200 it will reach, against a complete October of 200.
     *
     * @param ?float $arrived the share of November's sales in
     */
    private static function november(?float $arrived, bool $dayShares = true): array
    {
        $days = [];
        for ($d = 1; $d <= 30; $d++) {
            $late = $d >= 27;
            $day = ['date' => sprintf('2026-11-%02d', $d), 'cost' => 100, 'clicks' => 400];
            $days[] = $day + ['conv' => $late ? 0 : 6, 'value' => 0]
                + ($dayShares ? ['arrived' => $late ? 0.3 : 1.0] : []);
        }
        $options = [
            'currency' => 'USD',
            'current' => self::NOVEMBER,
            'previous' => ['from' => '2026-10-01', 'to' => '2026-10-31'],
        ];
        if ($arrived !== null) {
            $options['arrived'] = ['current' => $arrived, 'previous' => 1.0];
        }
        $campaigns = [
            ['name' => 'Search', 'id' => 1, 'c' => self::t(2000, 8000, 150), 'p' => self::t(2000, 8000, 180)],
            ['name' => 'Display', 'id' => 2, 'c' => self::t(1000, 4000, 6), 'p' => self::t(1000, 4000, 20)],
        ];

        return ClientReport::build(self::t(3000, 12000, 156), self::t(3000, 12000, 200), $campaigns, $days, $options);
    }

    /** @return list<string> the campaign verdicts among a report's next steps */
    private static function verdicts(array $report): array
    {
        $isVerdict = static fn (string $id): bool => in_array($id, ['cut_campaign', 'grow_campaign'], true);

        return array_values(array_filter(array_column($report['next_steps'], 'id'), $isVerdict));
    }

    public function testAFigureExpectedToStayWhereItIsIsSaidOnce(): void
    {
        $r = ClientReport::build(self::t(75, 6, 0), self::t(0, 0, 0), [], [], [
            'currency' => 'USD',
            'current' => self::NOVEMBER,
            'previous' => ['from' => '2026-10-01', 'to' => '2026-10-31'],
            'arrived' => ['current' => 0.94, 'previous' => 1.0],
        ]);
        self::assertSame('0 so far', array_column($r['figures'], 'value_text', 'metric')['conv']);
    }

    public function testAWindowStillWaitingForItsSalesIsNotCalledWorse(): void
    {
        $before = self::november(null, false);
        self::assertSame(
            'Conversions down 22%, but 4 days recorded none.',
            $before['headline'],
            'read as if complete, the missing late sales are a fall and a tracking gap'
        );

        $r = self::november(0.78);
        self::assertSame(
            '156 conversions so far, about 200 once late sales are in (about the same as October, not final).',
            $r['headline']
        );
        $f = array_column($r['figures'], null, 'metric');
        foreach (['conv', 'cpa', 'cvr'] as $k) {
            self::assertTrue($f[$k]['not_final'], $k);
            self::assertFalse($f[$k]['could_be_chance'], $k);
            self::assertNull($f[$k]['better'], $k);
        }
        self::assertSame(200.0, $f['conv']['value']);
        self::assertSame(156.0, $f['conv']['recorded']);
        self::assertSame('about 200 expected, 156 so far', $f['conv']['value_text']);
        self::assertFalse($f['cost']['not_final'], 'spend is in when it is spent');
        self::assertSame(
            ['share_arrived' => 0.78, 'previous_share_arrived' => 1.0, 'complete' => false, 'threshold' => 0.95],
            $r['late_sales']
        );
        self::assertStringContainsString(
            'about 78% of the sales expected from clicks in November 2026 have arrived',
            $r['worth_knowing'][0]
        );
        self::assertStringContainsString(
            "Conversions: about 200 expected, 156 so far (200 before, steady, not final)\n",
            ClientReportText::render($r)
        );
    }

    public function testNoCampaignIsCalledWhileTheSalesAreStillComing(): void
    {
        self::assertSame(
            ['cut_campaign', 'grow_campaign'],
            self::verdicts(self::november(1.0)),
            'Display, 6 conversions on a third of the spend, is cut and Search grown once complete'
        );
        self::assertSame([], self::verdicts(self::november(0.78)));
    }

    public function testRecentDaysWithSpendAndNoSalesYetAreNotATrackingGap(): void
    {
        $asIfComplete = self::november(null, false);
        self::assertNotNull($asIfComplete['tracking_gap'], 'the last four days, with no share given, read as a gap');
        self::assertNull(self::november(0.78)['tracking_gap'], 'days with 30% of their sales in are left out');
    }

    public function testAShareAtTheThresholdIsComplete(): void
    {
        $r = self::november(ClientReport::COMPLETE);
        $conv = array_column($r['figures'], null, 'metric')['conv'];

        self::assertTrue($r['late_sales']['complete']);
        self::assertSame(156.0, $conv['value'], 'a complete window is read as recorded');
        self::assertStringStartsWith('Conversions down 22%', $r['headline']);
    }

    public function testTheExpectedCountIsNeverMoreThanOneSalePerClick(): void
    {
        self::assertSame(
            ['cost' => 50.0, 'clicks' => 10.0, 'conv' => 10.0, 'value' => round(100.0 * 10 / 9, 6)],
            ClientReport::expected(self::t(50, 10, 9, 100), 0.5)
        );
        self::assertSame(
            ['cost' => 50.0, 'clicks' => 100.0, 'conv' => 18.0, 'value' => 200.0],
            ClientReport::expected(self::t(50, 100, 9, 100), 0.5)
        );
        self::assertSame(self::t(50.0, 100.0, 9.0, 100.0), ClientReport::expected(self::t(50, 100, 9, 100), 0.96));
    }

    public function testAShareOutsideZeroToOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::november(1.2);
    }

    public function testTheReportSaysWhichClicksItCounted(): void
    {
        $r = self::november(1.0);
        self::assertSame('all', $r['clicks_counted']);
        self::assertStringContainsString('Counts every click recorded', ClientReportText::render($r));

        $options = ['currency' => 'USD', 'current' => self::NOVEMBER];
        $real = ClientReport::build(self::t(10, 10, 1), null, [], [], $options + ['clicks_counted' => 'real']);
        self::assertSame('real', $real['clicks_counted']);
        self::assertStringContainsString(
            'clicks Prosper202 filtered out (bots, repeats, your own) and their cost are left out',
            $real['basis']
        );

        $this->expectException(\InvalidArgumentException::class);
        ClientReport::build(self::t(10, 10, 1), null, [], [], $options + ['clicks_counted' => 'leads']);
    }

    public function testAWindowWithNothingInItSaysItRecordedNothing(): void
    {
        $options = ['currency' => 'USD', 'current' => self::NOVEMBER];

        self::assertFalse(ClientReport::build(self::t(0, 0, 0), null, [], [], $options)['recorded']);
        self::assertTrue(self::november(1.0)['recorded']);
    }
}
