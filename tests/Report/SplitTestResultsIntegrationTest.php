<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Controllers\SplitTestsController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\Database\Connection;
use Prosper202\Setup\LandingPageSplitTest;

/**
 * GET /landing-pages/{id}/split-test and /rotators/{id}/rules/{ruleId}/split-test
 * over the rows the click path leaves: a landing page variant is the click's
 * C4 (202_clicks_tracking, compared case-folded), a redirector destination
 * the click's 202_clicks_rotator.rule_redirect_id. The clicks are rolled up
 * into 202_dataengine by the real rollup, with another account's clicks on
 * the same page, rotator and C4 names beside them. A landing page's test
 * counts from when its variants were last set; a conversion is a click
 * that kept a sale.
 *
 * @group integration
 */
final class SplitTestResultsIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 5721;
    private const OTHER = 5722;

    /** @var array<string, int> */
    private static array $ids = [];

    private static int $now = 0;

    /** When the landing page's variants were set: 30 days back. */
    private static int $setAt = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::seed();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            foreach (['202_clicks_rotator', '202_clicks_tracking', '202_clicks_record'] as $t) {
                self::$db->query("DELETE x FROM $t x INNER JOIN 202_clicks c ON c.click_id = x.click_id WHERE c.user_id = $u");
            }
            self::$db->query("DELETE FROM 202_clicks WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_conversion_logs WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users_pref WHERE user_id = $u");
            self::$db->query("DELETE rr FROM 202_rotator_rules_redirects rr INNER JOIN 202_rotator_rules ru ON ru.id = rr.rule_id"
                . " INNER JOIN 202_rotators ro ON ro.id = ru.rotator_id WHERE ro.user_id = $u");
            self::$db->query("DELETE ru FROM 202_rotator_rules ru INNER JOIN 202_rotators ro ON ro.id = ru.rotator_id WHERE ro.user_id = $u");
            self::$db->query("DELETE FROM 202_rotators WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_landing_page_split_tests WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_landing_pages WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_aff_campaigns WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
        self::$db->query("DELETE FROM 202_tracking_c4 WHERE c4 IN ('stishort', 'STILONG', 'stiOld', 'stiNone')");
    }

    private static function page(int $user, string $name): int
    {
        return self::insert("INSERT INTO 202_landing_pages SET user_id = $user, aff_campaign_id = 0,"
            . ' landing_page_nickname = ' . self::str($name) . ", landing_page_url = 'https://example.com/lp',"
            . ' landing_page_time = ' . time());
    }

    private static function campaign(int $user, string $name): int
    {
        return self::insert("INSERT INTO 202_aff_campaigns SET user_id = $user, aff_network_id = 0,"
            . ' aff_campaign_name = ' . self::str($name) . ", aff_campaign_url = 'https://example.com/o',"
            . ' aff_campaign_payout = 1, aff_campaign_time = 0, aff_campaign_foreign_payout = 0');
    }

    private static function seed(): void
    {
        self::user(self::USER);
        self::user(self::OTHER);
        $i = &self::$ids;
        $i['lp'] = self::page(self::USER, 'sti page');
        $i['lpNoTest'] = self::page(self::USER, 'sti page no test');
        $i['lpOther'] = self::page(self::OTHER, 'sti other page');
        self::$setAt = time() - 86400 * 30;
        self::row('202_landing_page_split_tests', [
            'landing_page_id' => $i['lp'], 'user_id' => self::USER, 'split_status' => 1, 'split_overwrite_c4' => 0,
            'split_variants' => '[{"name":"stiShort","weight":50},{"name":"stiLong","weight":50},{"name":"stiOld","weight":0}]',
            'split_updated_at' => self::$setAt,
        ]);
        self::row('202_landing_page_split_tests', [
            'landing_page_id' => $i['lpOther'], 'user_id' => self::OTHER, 'split_status' => 1, 'split_overwrite_c4' => 0,
            'split_variants' => '[{"name":"stiShort","weight":50},{"name":"stiLong","weight":50}]',
            'split_updated_at' => time(),
        ]);
        // 202_tracking_c4 is shared and its rows are spelled as the first
        // visit wrote them: the variants are found whatever the case.
        foreach (['short' => 'stishort', 'long' => 'STILONG', 'old' => 'stiOld', 'none' => 'stiNone'] as $k => $c4) {
            $i["c4$k"] = self::insert('INSERT INTO 202_tracking_c4 SET c4 = ' . self::str($c4));
        }

        $i['rot'] = self::insert('INSERT INTO 202_rotators SET public_id = 0, user_id = ' . self::USER . ", name = 'sti rotator'");
        $i['rotOther'] = self::insert('INSERT INTO 202_rotators SET public_id = 0, user_id = ' . self::OTHER . ", name = 'sti other'");
        $i['rule'] = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = {$i['rot']}, rule_name = 'sti split', status = 1");
        $i['ruleOne'] = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = {$i['rot']}, rule_name = 'sti single', status = 1");
        $i['ruleOther'] = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = {$i['rotOther']}, rule_name = 'sti theirs', status = 1");
        $i['camp'] = self::campaign(self::USER, 'sti offer');
        $i['campOther'] = self::campaign(self::OTHER, 'sti their offer');
        $dest = static fn (int $rule, array $row): int => self::insert('INSERT INTO 202_rotator_rules_redirects SET rule_id = ' . $rule
            . ', ' . implode(', ', array_map(
                static fn (string $k, mixed $v): string => "`$k` = " . ($v === null ? 'NULL' : (is_string($v) ? self::str($v) : $v)),
                array_keys($row),
                $row
            )));
        $i['dA'] = $dest($i['rule'], ['name' => 'Offer A', 'weight' => '50', 'redirect_url' => 'https://example.com/a']);
        $i['dB'] = $dest($i['rule'], ['name' => '', 'weight' => '50', 'redirect_campaign' => $i['camp']]);
        // A weight getSplitTestValue() reads as 0, and a destination naming
        // another account's campaign: neither is sent visitors, and the
        // campaign's name is not this account's to show.
        $i['dC'] = $dest($i['rule'], ['name' => '', 'weight' => 'ab', 'redirect_url' => 'https://example.com/c']);
        $i['dD'] = $dest($i['rule'], ['name' => '', 'weight' => '0', 'redirect_campaign' => $i['campOther']]);
        $dest($i['ruleOne'], ['name' => 'Only', 'weight' => '100', 'redirect_url' => 'https://example.com/o']);
        $dest($i['ruleOther'], ['name' => 'X', 'weight' => '50', 'redirect_url' => 'https://example.com/x']);
        $dest($i['ruleOther'], ['name' => 'Y', 'weight' => '50', 'redirect_url' => 'https://example.com/y']);

        self::$now = time() - 600;
        $n = 0;
        $click = static function (array $c, ?int $c4, ?array $rotator, int $out = 0) use (&$n): int {
            $n++;
            $id = 572100 + $n;
            self::row('202_clicks', $c + [
                'click_id' => $id, 'user_id' => self::USER, 'aff_campaign_id' => 0, 'landing_page_id' => 0,
                'ppc_account_id' => 0, 'click_cpc' => 0.1, 'click_payout' => 0, 'click_lead' => 0,
                'click_filtered' => 0, 'click_bot' => 0, 'click_alp' => 0, 'click_time' => self::$now,
                'rotator_id' => 0, 'rule_id' => 0,
            ]);
            if (($c['click_payout'] ?? 0) !== 0) {
                self::row('202_conversion_logs', [
                    'click_id' => $id, 'user_id' => $c['user_id'] ?? self::USER,
                    'campaign_id' => 0, 'click_payout' => $c['click_payout'],
                    'click_time' => $c['click_time'] ?? self::$now, 'conv_time' => self::$now,
                    'time_difference' => '', 'pixel_type' => 0, 'user_agent' => '',
                    'dedupe_key' => 'split-currency-fixture', 'currency' => 'USD',
                ]);
            }
            self::row('202_clicks_record', ['click_id' => $id, 'click_id_public' => $id, 'click_out' => $out]);
            if ($c4 !== null) {
                self::row('202_clicks_tracking', ['click_id' => $id, 'c1_id' => 0, 'c2_id' => 0, 'c3_id' => 0, 'c4_id' => $c4]);
            }
            if ($rotator !== null) {
                self::row('202_clicks_rotator', ['click_id' => $id] + $rotator);
            }

            return $id;
        };
        $lp = ['landing_page_id' => $i['lp']];
        $lead = static fn (float $payout): array => ['click_lead' => 1, 'click_payout' => $payout];
        // stiShort: 4 visitors, 2 leads (20.00), 1 click-through; a filtered click besides.
        $click($lp + $lead(10), $i['c4short'], null, 1);
        $click($lp + $lead(10), $i['c4short'], null);
        $click($lp, $i['c4short'], null);
        $click($lp, $i['c4short'], null);
        $click($lp + ['click_filtered' => 1], $i['c4short'], null, 1);
        // stiLong: 3 visitors, 1 lead (5.00), 2 click-throughs.
        $click($lp + $lead(5), $i['c4long'], null, 1);
        $click($lp, $i['c4long'], null, 1);
        $click($lp, $i['c4long'], null);
        // stiOld (weight 0): listed, not compared. A C4 no variant names and
        // a click with none: the page's clicks outside the test.
        $click($lp, $i['c4old'], null);
        $click($lp, $i['c4none'], null);
        $click($lp, null, null);
        // Outside the window; another account's click on its page with the
        // same C4, and one naming this account's page id.
        $click($lp + ['click_time' => self::$now - 86400 * 400], $i['c4short'], null);
        $click(['user_id' => self::OTHER, 'landing_page_id' => $i['lpOther']], $i['c4short'], null);
        $click(['user_id' => self::OTHER, 'landing_page_id' => $i['lp']] + $lead(99), $i['c4long'], null);

        $through = static fn (int $d): array => ['rotator_id' => $i['rot'], 'rule_id' => $i['rule'], 'rule_redirect_id' => $d];
        $r = ['rotator_id' => $i['rot']];
        // Offer A: 3 visitors, 1 lead; the campaign: 2 visitors, 2 leads; C: 1.
        $click($r + $lead(7), null, $through($i['dA']));
        $click($r, null, $through($i['dA']));
        $click($r, null, $through($i['dA']));
        $click($r + $lead(7), null, $through($i['dB']));
        $click($r + $lead(7), null, $through($i['dB']));
        $click($r, null, $through($i['dC']));
        $click($r + ['click_bot' => 1, 'click_filtered' => 1], null, $through($i['dB']));
        $click(['user_id' => self::OTHER, 'rotator_id' => $i['rot']] + $lead(50), null, $through($i['dA']));

        // Older clicks, inside the pace test's month and outside the others'
        // hour: the tested versions' first click 20 days back, and earlier
        // clicks the tests do not compare.
        $daysAgo = static fn (int $d): array => ['click_time' => self::$now - 86400 * $d];
        $click($lp + $daysAgo(20), $i['c4short'], null);
        $click($lp + $daysAgo(25), $i['c4old'], null);
        $click($lp + $daysAgo(25), $i['c4none'], null);
        $click($r + $daysAgo(20), null, $through($i['dA']));
        $click($r + $daysAgo(25), null, $through($i['dC']));
        $click($r + $daysAgo(25), null, $through($i['dD']));

        // Ten days back, stiLong: a sale refunded in full (its click keeps
        // the lead at no payout, and the ledger holds the sale and its
        // counted reversal), and a lead at no payout that nothing reversed.
        // Only the second is a conversion.
        $refunded = $click($lp + $daysAgo(10) + $lead(0), $i['c4long'], null);
        $tenDaysAgo = self::$now - 86400 * 10;
        $sale = self::insert(
            'INSERT INTO 202_conversion_logs SET ' . self::conversionLog($refunded, 9.0, $tenDaysAgo, 'sale')
        );
        self::q('INSERT INTO 202_conversion_logs SET ' . self::conversionLog($refunded, -9.0, $tenDaysAgo, 'refund')
            . ", reverses_conv_id = $sale");
        $click($lp + $daysAgo(10) + $lead(0), $i['c4long'], null);
        // Forty days back, before the variants were set: a stiShort sale the
        // test does not count.
        $click($lp + $daysAgo(40) + $lead(10), $i['c4short'], null);

        self::q(ClickRollupSql::insertSelect('202_dataengine', '2c.user_id IN (' . self::USER . ', ' . self::OTHER . ')'));
    }

    private static function conversionLog(
        int $clickId,
        float $payout,
        int $time,
        string $key,
        string $currency = 'USD'
    ): string {
        return "click_id = $clickId, campaign_id = 0, click_payout = $payout, user_id = " . self::USER
            . ", click_time = $time, conv_time = $time, time_difference = '', pixel_type = 0, user_agent = '',"
            . ' dedupe_key = ' . self::str($key) . ', currency = ' . self::str($currency);
    }

    /** @return array<string, string> */
    private static function window(array $more = []): array
    {
        return ['time_from' => (string) (self::$now - 3600), 'time_to' => (string) (self::$now + 3600)] + $more;
    }

    private function controller(int $user = self::USER): SplitTestsController
    {
        return new SplitTestsController(self::$db, $user);
    }

    /** @return array<string, array{bool, int, int, float}> name => tested, visitors, conversions, revenue */
    private static function versions(array $data): array
    {
        $out = [];
        foreach ($data['versions'] as $v) {
            $out[$v['name']] = [$v['tested'], $v['visitors'], $v['conversions'], round($v['revenue'], 5)];
        }

        return $out;
    }

    public function testALandingPageTestCountsEachVariantByItsC4WhateverTheCase(): void
    {
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window())['data'];

        self::assertSame([
            'stiShort' => [true, 4, 2, 20.0],
            'stiLong' => [true, 3, 1, 5.0],
            'stiOld' => [false, 1, 0, 0.0],
        ], self::versions($data));
        self::assertSame(2, $data['clicks_outside_test']);
        self::assertSame(['kind' => 'landing_page', 'landing_page_id' => self::$ids['lp'], 'name' => 'sti page',
            'running' => true, 'metric' => 'conversions'], $data['test']);
        self::assertSame([], $data['problems']);
        self::assertSame(['stiShort', 'stiLong'], array_column($data['analysis']['versions'], 'name'), 'only tested versions are compared');
        self::assertSame([4, 3], array_column($data['analysis']['versions'], 'visitors'));
        self::assertSame('test', $data['analysis']['sample_ratio']['weights']);
        self::assertSame(self::$now, $data['first_click_at']);
        self::assertSame('USD', $data['currency']);
        self::assertArrayHasKey('revenue_per_visitor', $data['analysis']);
    }

    public function testHistoricalCurrencyStaysOnTheMoneyAndMixedOrUnknownUnitsWithholdIt(): void
    {
        $user = self::USER;
        self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'EUR'");
        try {
            $read = fn (): array => $this->controller()->landingPage(self::$ids['lp'], self::window())['data'];
            $historical = $read();
            self::assertSame('USD', $historical['currency']);
            self::assertSame([20.0, 5.0, 0.0], array_column($historical['versions'], 'revenue'));
            self::assertArrayHasKey('revenue_per_visitor', $historical['analysis']);

            foreach (['EUR', ''] as $currency) {
                self::q("UPDATE 202_conversion_logs SET currency = '$currency' WHERE user_id = $user AND click_id = 572106");
                $unsafe = $read();
                self::assertNull($unsafe['currency']);
                self::assertSame([null, null, null], array_column($unsafe['versions'], 'revenue'));
                self::assertStringContainsString('a single recorded currency', $unsafe['revenue_note']);
                self::assertArrayNotHasKey('revenue_per_visitor', $unsafe['analysis']);
                self::assertSame([2, 1, 0], array_column($unsafe['versions'], 'conversions'));
                self::assertSame($historical['analysis']['versions'], $unsafe['analysis']['versions']);
            }
        } finally {
            self::q("UPDATE 202_conversion_logs SET currency = 'USD' WHERE user_id = $user AND click_id = 572106");
            self::q("DELETE FROM 202_users_pref WHERE user_id = $user");
        }
    }

    public function testClickThroughsAreTheOtherMetric(): void
    {
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window(['metric' => 'click_throughs']))['data'];
        self::assertSame([1, 2, 0], array_column($data['versions'], 'conversions'));
        self::assertSame('click_throughs', $data['test']['metric']);
    }

    public function testShowAllCountsTheFilteredClick(): void
    {
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window(['show' => 'all']))['data'];
        self::assertSame(5, $data['versions'][0]['visitors']);
    }

    public function testTheControlIsTheVersionNamed(): void
    {
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window(['control' => 'STILONG']))['data'];
        self::assertSame(['stiLong', 'stiShort'], array_column($data['analysis']['versions'], 'name'));
        self::assertTrue($data['analysis']['versions'][0]['control']);
    }

    public function testARotatorRuleCountsEachDestinationItsClicksRecord(): void
    {
        $i = self::$ids;
        $data = $this->controller()->rotatorRule($i['rot'], $i['rule'], self::window())['data'];

        self::assertSame([
            'Offer A' => [true, 3, 1, 7.0],
            'sti offer' => [true, 2, 2, 14.0],
            'https://example.com/c' => [false, 1, 0, 0.0],
            'Destination ' . $i['dD'] => [false, 0, 0, 0.0],
        ], self::versions($data));
        self::assertSame([$i['dA'], $i['dB'], $i['dC'], $i['dD']], array_column($data['versions'], 'id'));
        self::assertSame([50, 50, 0, 0], array_column($data['versions'], 'weight'));
        self::assertSame('sti rotator › sti split', $data['test']['name']);
        self::assertSame(['Offer A', 'sti offer'], array_column($data['analysis']['versions'], 'name'));

        $byId = $this->controller()->rotatorRule($i['rot'], $i['rule'], self::window(['control' => (string) $i['dB']]))['data'];
        self::assertSame('sti offer', $byId['analysis']['versions'][0]['name']);
    }

    public function testControlIdTakesPrecedenceOverAnIdenticalDestinationName(): void
    {
        $i = self::$ids;
        $control = $i['dA'];
        $other = $i['dB'];
        self::q("UPDATE 202_rotator_rules_redirects SET name = '$control' WHERE id = $other");
        try {
            $data = $this->controller()->rotatorRule($i['rot'], $i['rule'], self::window(['control' => (string) $control]))['data'];
            self::assertSame('Offer A', $data['analysis']['versions'][0]['name']);
        } finally {
            self::q("UPDATE 202_rotator_rules_redirects SET name = '' WHERE id = $other");
        }
    }

    /**
     * The pace (first click, days run, visitors a day) is the tested
     * versions' own: a version at weight 0 and a click outside the test
     * move neither the start nor the last 7 days' count.
     */
    public function testThePaceCountsOnlyTheTestedVersions(): void
    {
        $i = self::$ids;
        $month = ['time_from' => (string) (self::$now - 86400 * 30), 'time_to' => (string) (self::$now + 3600)];
        $answers = [
            // stiShort 4 and stiLong 3 in the last 7 days; stiOld, stiNone and the no-C4 click are not counted.
            'landing page' => [$this->controller()->landingPage($i['lp'], $month)['data'], 7],
            // Offer A 3 and the campaign 2; destination C (weight "ab") and D (weight 0) are not counted.
            'rotator rule' => [$this->controller()->rotatorRule($i['rot'], $i['rule'], $month)['data'], 5],
        ];
        foreach ($answers as $what => [$data, $recent]) {
            self::assertSame(self::$now - 86400 * 20, $data['first_click_at'], $what);
            $plan = $data['analysis']['plan'];
            self::assertEqualsWithDelta(20.0, $plan['days_run'], 0.1, $what);
            self::assertEqualsWithDelta($recent / 7, $plan['visitors_per_day'], 1e-9, $what);
        }
    }

    /**
     * Over the month: the refunded-in-full sale is a visitor and not a
     * conversion, the lead at no payout is both, and the stiShort sale from
     * before the variants were set is neither, with counted_from saying so.
     */
    public function testAConversionIsAClickThatKeptASale(): void
    {
        $month = ['time_from' => (string) (self::$now - 86400 * 30), 'time_to' => (string) (self::$now + 3600)];
        $data = $this->controller()->landingPage(self::$ids['lp'], $month)['data'];
        self::assertSame([
            'stiShort' => [true, 5, 2, 20.0],
            'stiLong' => [true, 5, 2, 5.0],
            'stiOld' => [false, 2, 0, 0.0],
        ], self::versions($data));
        self::assertSame(self::$setAt, $data['counted_from']);
        self::assertSame('USD', $data['currency']);
    }

    public function testALandingPageTestCountsFromWhenItsVariantsWereSet(): void
    {
        $lp = self::$ids['lp'];
        $since = static fn (int $days): array => [
            'time_from' => (string) (self::$now - 86400 * $days), 'time_to' => (string) (self::$now + 3600),
        ];
        $wide = $this->controller()->landingPage($lp, $since(60))['data'];
        self::assertSame(self::$setAt, $wide['counted_from']);
        $visitors = static fn (array $data): array => array_slice(array_column($data['versions'], 'visitors'), 0, 2);
        self::assertSame([5, 5], $visitors($wide), 'the click from 40 days back is not counted');
        self::assertSame(self::$now - 86400 * 20, $wide['first_click_at']);

        $allTime = $this->controller()->landingPage($lp, [])['data'];
        self::assertSame(self::$setAt, $allTime['counted_from']);
        self::assertSame([5, 5], $visitors($allTime));

        $recent = $this->controller()->landingPage($lp, $since(15))['data'];
        self::assertNull($recent['counted_from'], 'a window that starts after the variants were set is read as asked');
        self::assertSame([4, 5], $visitors($recent));

        $rotator = $this->controller()->rotatorRule(self::$ids['rot'], self::$ids['rule'], [])['data'];
        self::assertNull($rotator['counted_from']);
    }

    /** Turning a test off and on keeps when its variants were set; changing a weight moves it. */
    public function testSavingTheSameVariantsKeepsWhenTheyWereSet(): void
    {
        $store = new LandingPageSplitTest(new Connection(self::$db));
        $page = self::$ids['lpNoTest'];
        $test = ['status' => 1, 'overwrite_c4' => 0, 'variants' => [
            ['name' => 'a', 'weight' => 50], ['name' => 'b', 'weight' => 50],
        ]];
        try {
            $store->save(self::USER, $page, $test);
            self::q("UPDATE 202_landing_page_split_tests SET split_updated_at = 1000 WHERE landing_page_id = $page");
            $store->save(self::USER, $page, ['status' => 0] + $test);
            $store->save(self::USER, $page, ['overwrite_c4' => 1] + $test);
            self::assertSame(1000, $store->variantsSetAt(self::USER, $page));
            self::assertNull($store->variantsSetAt(self::OTHER, $page));

            $before = time();
            $store->save(self::USER, $page, ['variants' => [
                ['name' => 'a', 'weight' => 60], ['name' => 'b', 'weight' => 40],
            ]] + $test);
            self::assertGreaterThanOrEqual($before, $store->variantsSetAt(self::USER, $page));
        } finally {
            self::q("DELETE FROM 202_landing_page_split_tests WHERE landing_page_id = $page");
        }
    }

    /** A tested click with a sale in another currency withholds the revenue, and revenue per visitor is not compared. */
    public function testRevenueInAnotherCurrencyIsNotCompared(): void
    {
        $month = ['time_from' => (string) (self::$now - 86400 * 30), 'time_to' => (string) (self::$now + 3600)];
        $before = $this->controller()->landingPage(self::$ids['lp'], $month)['data'];
        self::assertArrayHasKey('revenue_per_visitor', $before['analysis']);
        $at = self::$now - 86400 * 5;
        $id = self::insert(
            'INSERT INTO 202_conversion_logs SET ' . self::conversionLog(572101, 30.0, $at, 'eur', 'EUR')
        );
        try {
            $data = $this->controller()->landingPage(self::$ids['lp'], $month)['data'];
            self::assertNull($data['currency']);
            self::assertStringContainsString('a single recorded currency', $data['revenue_note']);
            self::assertArrayNotHasKey('revenue_per_visitor', $data['analysis']);
        } finally {
            self::q("DELETE FROM 202_conversion_logs WHERE conv_id = $id");
        }
    }

    public function testAnotherAccountsRecordsAreNotFound(): void
    {
        $i = self::$ids;
        $refused = [
            'their page' => fn () => $this->controller()->landingPage($i['lpOther'], []),
            'a page with no test' => fn () => $this->controller()->landingPage($i['lpNoTest'], []),
            'their rotator' => fn () => $this->controller()->rotatorRule($i['rotOther'], $i['ruleOther'], []),
            'their rule under this rotator' => fn () => $this->controller()->rotatorRule($i['rot'], $i['ruleOther'], []),
            'a rule with one destination' => fn () => $this->controller()->rotatorRule($i['rot'], $i['ruleOne'], []),
            'this page, asked by the other account' => fn () => $this->controller(self::OTHER)->landingPage($i['lp'], []),
        ];
        foreach ($refused as $what => $call) {
            try {
                $call();
                self::fail("$what was answered");
            } catch (NotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testMalformedSettingsAreRefusedByName(): void
    {
        $lp = self::$ids['lp'];
        foreach ([
            ['confidence' => '150'], ['confidence' => '95abc'], ['confidence' => '50'], ['mde' => '0'],
            ['mde' => '-5'], ['metric' => 'leads'], ['control' => 'stiOld'], ['control' => 'nope'],
        ] as $bad) {
            try {
                $this->controller()->landingPage($lp, self::window($bad));
                self::fail('answered ' . json_encode($bad));
            } catch (ValidationException $e) {
                self::assertArrayHasKey(array_key_first($bad), $e->getFieldErrors(), json_encode($bad));
            }
        }
        try {
            $this->controller()->rotatorRule(self::$ids['rot'], self::$ids['rule'], ['metric' => 'conversions']);
            self::fail('a rotator rule took metric');
        } catch (ValidationException) {
            self::addToAssertionCount(1);
        }
    }
}
