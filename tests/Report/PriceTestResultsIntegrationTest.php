<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Controllers\PriceTestsController;
use Api\V3\Controllers\SplitTestsController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\SplitTestVersions;
use PHPUnit\Framework\TestCase;
use Tests\Support\SnapshotWatch;

/**
 * GET /landing-pages/{id}/price-test over 202_dataengine rows and the
 * conversion ledger: each variant's visitors, buyers, net revenue, the
 * counted refunds on its clicks and what they gave back, the price a buyer
 * paid on average, and the verdict by segment. Another account's click on
 * the same page and its ledger rows on this account's click sit beside
 * them. Which variant a click got (C4, case-folded) is the split test's
 * reading, held with the rollup by SplitTestResultsIntegrationTest.
 *
 * @group integration
 */
final class PriceTestResultsIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 5731;
    private const OTHER = 5732;
    private const FIRST_CLICK = 57310000;
    private const COUNTRIES = ['Y8' => 'pt Land', 'Y9' => 'pt Isle'];

    /** @var array<string, int> */
    private static array $ids = [];

    private static int $now = 0;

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
            foreach (['202_dataengine', '202_conversion_logs', '202_landing_page_split_tests', '202_landing_pages', '202_users_pref', '202_users'] as $t) {
                self::q("DELETE FROM $t WHERE user_id = $u");
            }
            self::q("DELETE rr FROM 202_rotator_rules_redirects rr INNER JOIN 202_rotator_rules ru ON ru.id = rr.rule_id"
                . " INNER JOIN 202_rotators ro ON ro.id = ru.rotator_id WHERE ro.user_id = $u");
            self::q("DELETE ru FROM 202_rotator_rules ru INNER JOIN 202_rotators ro ON ro.id = ru.rotator_id WHERE ro.user_id = $u");
            self::q("DELETE FROM 202_rotators WHERE user_id = $u");
        }
        self::q("DELETE FROM 202_tracking_c4 WHERE c4 IN ('ptcheap', 'PTDEAR', 'ptOff', 'ptQuietA', 'ptQuietB')");
        self::q("DELETE FROM 202_locations_country WHERE country_code IN ('Y8', 'Y9')");
        self::$ids = [];
    }

    private static function page(int $user, string $name, string $variants): int
    {
        $id = self::insert("INSERT INTO 202_landing_pages SET user_id = $user, aff_campaign_id = 0,"
            . ' landing_page_nickname = ' . self::str($name) . ", landing_page_url = 'https://example.com/lp',"
            . ' landing_page_time = ' . time());
        self::row('202_landing_page_split_tests', [
            'landing_page_id' => $id, 'user_id' => $user, 'split_status' => 1, 'split_overwrite_c4' => 0,
            'split_variants' => $variants, 'split_updated_at' => time() - 86400 * 500,
        ]);

        return $id;
    }

    private static function seed(): void
    {
        self::user(self::USER);
        self::user(self::OTHER);
        self::row('202_users_pref', ['user_id' => self::USER, 'user_account_currency' => 'USD']);
        $i = &self::$ids;
        $i['lp'] = self::page(self::USER, 'pt page', '[{"name":"ptCheap","weight":50},{"name":"ptDear","weight":50},{"name":"ptOff","weight":0}]');
        $i['quiet'] = self::page(self::USER, 'pt quiet', '[{"name":"ptQuietA","weight":50},{"name":"ptQuietB","weight":50}]');
        $i['lpOther'] = self::page(self::OTHER, 'pt their page', '[{"name":"ptCheap","weight":50},{"name":"ptDear","weight":50}]');
        foreach (['cheap' => 'ptcheap', 'dear' => 'PTDEAR', 'off' => 'ptOff', 'qa' => 'ptQuietA', 'qb' => 'ptQuietB'] as $k => $c4) {
            $i["c4$k"] = self::insert('INSERT INTO 202_tracking_c4 SET c4 = ' . self::str($c4));
        }
        foreach (self::COUNTRIES as $code => $name) {
            $i["country$code"] = self::insert('INSERT INTO 202_locations_country SET country_code = ' . self::str($code)
                . ', country_name = ' . self::str($name));
        }

        self::$now = time() - 600;
        $n = 0;
        $click = static function (int $page, int $c4, float $income = -1.0, array $more = []) use (&$n): int {
            $n++;
            $id = self::FIRST_CLICK + $n;
            $sale = $income >= 0;
            self::row('202_dataengine', $more + [
                'user_id' => self::USER, 'click_id' => $id, 'click_time' => self::$now, 'ppc_account_id' => 0,
                'landing_page_id' => $page, 'c4_id' => $c4, 'country_id' => self::$ids['countryY8'],
                'click_lead' => $sale ? 1 : 0, 'click_filtered' => 0, 'click_bot' => 0, 'clicks' => 1,
                'click_out' => 1, 'leads' => $sale ? 1 : 0, 'payout' => 0, 'income' => $sale ? $income : 0, 'cost' => 0,
            ]);

            return $id;
        };
        $conversion = static function (int $click, string $amount, array $more = [], int $user = self::USER): int {
            static $seq = 0;
            $seq++;

            return self::insert('INSERT INTO 202_conversion_logs SET ' . implode(', ', array_map(
                static fn (string $k, mixed $v): string => "`$k` = " . ($v === null ? 'NULL' : (is_string($v) ? self::str($v) : $v)),
                array_keys($row = $more + [
                    'click_id' => $click, 'user_id' => $user, 'campaign_id' => 0, 'click_payout' => $amount,
                    'click_time' => self::$now, 'conv_time' => self::$now, 'time_difference' => '', 'pixel_type' => 0,
                    'user_agent' => '', 'source' => 'postback', 'dedupe_key' => "pt:$seq", 'payable' => 1, 'deleted' => 0,
                    'currency' => 'USD',
                ]),
                $row
            )));
        };
        $lp = $i['lp'];
        $y9 = ['country_id' => $i['countryY9']];

        // ptCheap at 29: 40 visitors (10 of them in pt Isle), 8 buyers; one
        // refunded in full, so its click earned nothing net.
        for ($k = 0; $k < 7; $k++) {
            $id = $click($lp, $i['c4cheap'], 29.0, $k < 2 ? $y9 : []);
            $conversion($id, '29.00000');
        }
        $refunded = $click($lp, $i['c4cheap'], 0.0);
        $sale = $conversion($refunded, '29.00000');
        $conversion($refunded, '-29.00000', ['reverses_conv_id' => $sale]);
        for ($k = 0; $k < 32; $k++) {
            $click($lp, $i['c4cheap'], -1.0, $k < 8 ? $y9 : []);
        }
        // ptDear at 49: 40 visitors (10 in pt Isle), 5 buyers; one refunded
        // 10 of 49, and one whose refund was deleted (not counted).
        for ($k = 0; $k < 3; $k++) {
            $id = $click($lp, $i['c4dear'], 49.0, $k < 1 ? $y9 : []);
            $conversion($id, '49.00000');
            if ($k === 0) {
                $i['isleSaleClick'] = $id;
            }
        }
        $partial = $click($lp, $i['c4dear'], 39.0);
        $sale = $conversion($partial, '49.00000');
        $conversion($partial, '-6.25000', ['reverses_conv_id' => $sale]);
        $i['partialRefund'] = $conversion($partial, '-3.75000', ['reverses_conv_id' => $sale]);
        $undone = $click($lp, $i['c4dear'], 49.0);
        $sale = $conversion($undone, '49.00000');
        $conversion($undone, '-49.00000', ['reverses_conv_id' => $sale, 'deleted' => 1, 'currency' => 'EUR']);
        // The other account's ledger rows naming this account's click.
        $foreign = $conversion($undone, '49.00000', ['currency' => 'EUR'], self::OTHER);
        $conversion($undone, '-49.00000', ['reverses_conv_id' => $foreign, 'currency' => 'EUR'], self::OTHER);
        for ($k = 0; $k < 35; $k++) {
            $click($lp, $i['c4dear'], -1.0, $k < 9 ? $y9 : []);
        }
        // ptOff (weight 0): listed, not compared. A filtered buyer, a click
        // outside the window, and the other account's buyer on this page.
        $click($lp, $i['c4off']);
        $click($lp, $i['c4off']);
        $click($lp, $i['c4cheap'], 29.0, ['click_filtered' => 1]);
        $click($lp, $i['c4cheap'], 29.0, ['click_time' => self::$now - 86400 * 400]);
        $click($lp, $i['c4dear'], 99.0, ['user_id' => self::OTHER]);

        // A redirector rule's two destinations: 19 and 24.
        $i['rot'] = self::insert('INSERT INTO 202_rotators SET public_id = 0, user_id = ' . self::USER . ", name = 'pt rotator'");
        $i['rule'] = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = {$i['rot']}, rule_name = 'pt prices', status = 1");
        foreach (['dLow' => 'Nineteen', 'dHigh' => 'Twenty-four'] as $k => $name) {
            $i[$k] = self::insert("INSERT INTO 202_rotator_rules_redirects SET rule_id = {$i['rule']}, name = "
                . self::str($name) . ", weight = '50', redirect_url = 'https://example.com/" . $k . "'");
        }
        $through = static fn (string $d): array => ['rotator_id' => $i['rot'], 'rule_id' => $i['rule'], 'rule_redirect_id' => $i[$d]];
        for ($k = 0; $k < 20; $k++) {
            $low = $click(0, 0, $k < 4 ? 19.0 : -1.0, $through('dLow'));
            $high = $click(0, 0, $k < 3 ? 24.0 : -1.0, $through('dHigh'));
            if ($k < 4) {
                $conversion($low, '19.00000');
            }
            if ($k < 3) {
                $conversion($high, '24.00000');
            }
        }

        // A test with no sale yet.
        for ($k = 0; $k < 5; $k++) {
            $click($i['quiet'], $i['c4qa']);
            $click($i['quiet'], $i['c4qb']);
        }
    }

    /** @return array<string, string> */
    private static function window(array $more = []): array
    {
        return ['time_from' => (string) (self::$now - 3600), 'time_to' => (string) (self::$now + 3600)] + $more;
    }

    private function controller(int $user = self::USER): PriceTestsController
    {
        return new PriceTestsController(self::$db, $user);
    }

    public function testEachVariantIsCountedWithItsRefundsAndItsAverageSale(): void
    {
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window())['data'];

        $seen = [];
        foreach ($data['versions'] as $v) {
            $seen[$v['name']] = [$v['tested'], $v['visitors'], $v['buyers'], round($v['revenue'], 5),
                $v['refunds'], round($v['refunded'], 5), $v['price'], $v['price_from']];
        }
        self::assertSame([
            'ptCheap' => [true, 40, 8, 203.0, 1, 29.0, 29.0, 'average_sale'],
            'ptDear' => [true, 40, 5, 235.0, 1, 10.0, 49.0, 'average_sale'],
            'ptOff' => [false, 2, 0, 0.0, 0, 0.0, null, null],
        ], $seen);
        self::assertTrue($data['refunds_tracked']);
        self::assertNull($data['analysis']);
        self::assertStringContainsString('Observed average sale values', $data['problems'][0]);
        self::assertSame('USD', $data['currency']);
        self::assertSame([], $data['other_currencies'], 'every row is in the account\'s currency');
        self::assertSame(self::$now, $data['first_click_at']);
        self::assertSame(['kind' => 'landing_page', 'landing_page_id' => self::$ids['lp'], 'name' => 'pt page', 'running' => true], $data['test']);

        $stated = $this->controller()->landingPage(self::$ids['lp'], self::window(['prices' => '29,49']))['data'];
        $a = $stated['analysis'];
        self::assertSame(['ptCheap', 'ptDear'], array_column($a['prices'], 'name'), 'only tested versions are compared');
        self::assertSame([1, 1], array_column($a['prices'], 'refunds'));
        self::assertSame([29.0, 10.0], array_column($a['prices'], 'refund_each'), 'a refund costs what it gave back');
        self::assertSame('open', $a['verdict']['kind'], 'a test that has run under a week makes no call');
        if ($a['verdict']['held'] !== null) {
            self::assertSame(['short_run', 'few_buyers'], $a['verdict']['held_by']);
        }
        self::assertNull($a['settings']['visitors_per_day'], 'under a week of clicks gives no daily traffic');
        // Every sale was 29 or 49 before refunds: the other account's ledger
        // rows on ptDear's click and its deleted refund add nothing back, or
        // the spread they made would blur the averages together.
        self::assertTrue($data['prices_differ']);
        self::assertArrayNotHasKey('segments', $data);
    }

    public function testEachSaleIsSquaredAtWhatItWasBeforeItsRefunds(): void
    {
        $c = $this->controller();
        $t = (new SplitTestVersions(self::$db, self::USER))->landingPage(self::$ids['lp']);
        $scope = (new \ReflectionMethod($c, 'scope'))->invoke($c, $t, self::window());
        $currency = (new \Api\V3\Controllers\ReportsController(self::$db, self::USER))->accountCurrency();
        $figures = (new \ReflectionMethod($c, 'figures'))->invoke($c, $t, $scope[4], $scope[5], null, $currency);
        $squares = [];
        foreach ($t['versions'] as $v) {
            $squares[$v['name']] = $figures[$v['key']]['gross_squares'] ?? null;
        }
        // ptCheap: 8 sales of 29, one refunded in full. ptDear: 5 of 49, one
        // refunded 10, one whose refund was deleted, and the other account's
        // ledger rows on that click, which count for nothing.
        self::assertEqualsWithDelta(8 * 29.0 ** 2, $squares['ptCheap'], 1e-6);
        self::assertEqualsWithDelta(5 * 49.0 ** 2, $squares['ptDear'], 1e-6);
    }

    public function testRevenueInAnotherCurrencyIsSaid(): void
    {
        $id = self::insert('INSERT INTO 202_conversion_logs SET click_id = ' . (self::FIRST_CLICK + 900) . ', user_id = ' . self::USER
            . ", campaign_id = 0, click_payout = '12.5000', click_time = " . self::$now . ', conv_time = ' . self::$now
            . ", time_difference = '', pixel_type = 0, user_agent = '', source = 'postback', dedupe_key = 'pt:eur', payable = 1,"
            . " deleted = 0, currency = 'EUR'");
        try {
            $data = $this->controller()->landingPage(self::$ids['lp'], self::window(['prices' => '29,49']))['data'];
        } finally {
            self::q("DELETE FROM 202_conversion_logs WHERE conv_id = $id");
        }
        self::assertSame([['currency' => 'EUR', 'conversions' => 1, 'amount' => 12.5]], $data['other_currencies']);
        self::assertNull($data['money_note'], 'unrelated conversions do not block this test');
        self::assertNotNull($data['analysis']);
    }

    public function testAfterACurrencyChangeHistoricalRefundsCannotBeUsedAsCurrentMoney(): void
    {
        $user = self::USER;
        $isleSale = self::$ids['isleSaleClick'];
        self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = $user");
        self::q("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE user_id = $user AND click_id = $isleSale");
        try {
            $report = $this->controller()->landingPage(self::$ids['lp'], self::window([
                'prices' => '29,49', 'segment' => 'country',
            ]))['data'];
            $observed = $this->controller()->landingPage(self::$ids['lp'], self::window())['data'];
        } finally {
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = $user");
            self::q("UPDATE 202_conversion_logs SET currency = 'USD' WHERE user_id = $user AND click_id = $isleSale");
        }

        self::assertSame('EUR', $report['currency']);
        self::assertSame([29.0, 49.0, null], array_column($report['versions'], 'price'), 'stated prices came from the request');
        self::assertSame([null, null, null], array_column($observed['versions'], 'price'));
        self::assertSame([null, null, 0.0], array_column($report['versions'], 'revenue'));
        self::assertSame([null, null, 0.0], array_column($report['versions'], 'refunded'));
        self::assertSame([8, 5, 0], array_column($report['versions'], 'buyers'));
        self::assertSame([1, 1, 0], array_column($report['versions'], 'refunds'), 'two partial refunds count as one buyer');
        self::assertTrue($report['refunds_tracked']);
        self::assertNull($report['analysis']);
        self::assertSame([$report['money_note']], $report['problems']);
        self::assertStringContainsString('could not be verified', $report['money_note']);
        foreach ($report['segments']['rows'] as $row) {
            self::assertNull($row['verdict']);
            self::assertSame([], $row['prices']);
            self::assertSame([$report['money_note']], $row['problems']);
        }
        self::assertSame([2, 1], array_column($report['segments']['rows'][1]['versions'], 'buyers'));
    }

    public function testASegmentCanModelWhenOnlyAnotherSegmentsSaleHasUnknownCurrency(): void
    {
        $user = self::USER;
        $isleSale = self::$ids['isleSaleClick'];
        $query = self::window(['prices' => '29,49', 'segment' => 'country']);
        self::q("UPDATE 202_conversion_logs SET currency = '' WHERE user_id = $user AND click_id = $isleSale");
        try {
            $report = $this->controller()->landingPage(self::$ids['lp'], $query)['data'];
            $refund = self::$ids['partialRefund'];
            self::q("UPDATE 202_conversion_logs SET currency = '' WHERE conv_id = $refund");
            $unsafeRefund = $this->controller()->landingPage(self::$ids['lp'], $query)['data'];
        } finally {
            self::q("UPDATE 202_conversion_logs SET currency = 'USD' WHERE user_id = $user AND click_id = $isleSale");
            self::q("UPDATE 202_conversion_logs SET currency = 'USD' WHERE conv_id = " . self::$ids['partialRefund']);
        }

        self::assertNull($report['analysis']);
        self::assertSame([203.0, null, 0.0], array_column($report['versions'], 'revenue'));
        [$land, $isle] = $report['segments']['rows'];
        self::assertSame('pt Land', $land['name']);
        self::assertNotNull($land['verdict']);
        self::assertSame('pt Isle', $isle['name']);
        self::assertNull($isle['verdict']);
        self::assertSame([$report['money_note']], $isle['problems']);
        self::assertNull($unsafeRefund['segments']['rows'][0]['verdict']);
    }

    public function testVersionsAtOnePriceAreSaidNotToDiffer(): void
    {
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window(['prices' => '29,29.004']))['data'];
        self::assertFalse($data['prices_differ'], 'prices equal to the cent');
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window(['prices' => '29,29.01']))['data'];
        self::assertTrue($data['prices_differ']);
    }

    public function testTheDifferenceWorthFindingIsReadAsAPercent(): void
    {
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window(['prices' => '29,49', 'mde' => '5']))['data'];
        self::assertSame(0.05, $data['analysis']['settings']['mde']);
        self::assertSame(0.05, $data['analysis']['plan']['mde']);
        self::assertSame(0.1, $this->controller()->landingPage(self::$ids['lp'], self::window(['prices' => '29,49']))['data']['analysis']['plan']['mde']);
        foreach (['0', '-1', '1000.01', 'abc', '5%'] as $bad) {
            try {
                $this->controller()->landingPage(self::$ids['lp'], self::window(['mde' => $bad]));
                self::fail("took mde $bad");
            } catch (ValidationException $e) {
                self::assertArrayHasKey('mde', $e->getFieldErrors(), $bad);
            }
        }
    }

    public function testStatedPricesAndACostAreUsed(): void
    {
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window(['prices' => '29,49.5', 'cost_per_sale' => '4.25', 'confidence' => '90']))['data'];
        self::assertSame([29.0, 49.5, null], array_column($data['versions'], 'price'));
        self::assertSame(['stated', 'stated', null], array_column($data['versions'], 'price_from'));
        self::assertSame(4.25, $data['analysis']['settings']['cost_per_sale']);
        self::assertSame(0.9, $data['analysis']['settings']['confidence']);
        self::assertEqualsWithDelta(49.5 - 0.2 * 10 - 4.25, $data['analysis']['prices'][1]['per_sale'], 1e-9);
    }

    public function testSegmentsJudgeEachGroupAtTheTestsPrices(): void
    {
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window(['segment' => 'country', 'prices' => '29,49']))['data'];
        $s = $data['segments'];
        self::assertSame('country', $s['by']);
        self::assertSame(0, $s['more']);
        self::assertSame(['pt Land', 'pt Isle'], array_column($s['rows'], 'name'), 'biggest first');
        self::assertSame([60, 20], array_column($s['rows'], 'visitors'));
        self::assertSame([
            ['name' => 'ptCheap', 'visitors' => 10, 'buyers' => 2, 'refunds' => 0],
            ['name' => 'ptDear', 'visitors' => 10, 'buyers' => 1, 'refunds' => 0],
        ], $s['rows'][1]['versions']);
        foreach ($s['rows'] as $row) {
            self::assertSame([], $row['problems']);
            self::assertNotNull($row['verdict']);
            self::assertSame(['ptCheap', 'ptDear'], array_column($row['prices'], 'name'));
        }

        $one = $this->controller()->landingPage(self::$ids['lp'], self::window(['segment' => 'country', 'segment_limit' => '1']))['data']['segments'];
        self::assertCount(1, $one['rows']);
        self::assertSame(1, $one['more']);
    }

    public function testARotatorRuleIsReadByTheDestinationItsClicksRecord(): void
    {
        $i = self::$ids;
        $data = $this->controller()->rotatorRule($i['rot'], $i['rule'], self::window())['data'];
        self::assertSame([$i['dLow'], $i['dHigh']], array_column($data['versions'], 'id'));
        self::assertSame([20, 20], array_column($data['versions'], 'visitors'));
        self::assertSame([4, 3], array_column($data['versions'], 'buyers'));
        self::assertSame([19.0, 24.0], array_column($data['versions'], 'price'));
        self::assertFalse($data['refunds_tracked']);
        $prices = implode(',', array_column(array_filter($data['versions'], static fn (array $v): bool => $v['tested']), 'price'));
        $stated = $this->controller()->rotatorRule($i['rot'], $i['rule'], self::window(['prices' => $prices]))['data'];
        self::assertSame([null, null], array_column($stated['analysis']['prices'], 'refunds'));
        self::assertSame('pt rotator › pt prices', $data['test']['name']);
    }

    public function testRefundsOutsideTheTestedDestinationsDoNotChangeTheModel(): void
    {
        $i = self::$ids;
        $paused = self::insert("INSERT INTO 202_rotator_rules_redirects SET rule_id = {$i['rule']},"
            . " name = 'Paused', weight = '0', redirect_url = 'https://example.com/paused'");
        $query = self::window(['prices' => '19,24', 'segment' => 'country']);
        $read = fn (): array => $this->controller()->rotatorRule($i['rot'], $i['rule'], $query)['data'];
        $before = $read();
        self::assertFalse($before['refunds_tracked']);
        self::assertSame([null, null], array_column($before['analysis']['prices'], 'refunds'));
        self::assertCount(1, $before['segments']['rows']);
        self::assertCount(2, $before['segments']['rows'][0]['prices']);

        $click = self::FIRST_CLICK + 901;
        self::row('202_dataengine', [
            'user_id' => self::USER, 'click_id' => $click, 'click_time' => self::$now, 'ppc_account_id' => 0,
            'landing_page_id' => 0, 'c4_id' => 0, 'country_id' => $i['countryY8'], 'rotator_id' => $i['rot'],
            'rule_id' => $i['rule'], 'rule_redirect_id' => $i['dHigh'] + 1000, 'click_lead' => 1, 'click_filtered' => 0,
            'click_bot' => 0, 'clicks' => 1, 'click_out' => 1, 'leads' => 1, 'payout' => 0, 'income' => 0, 'cost' => 0,
        ]);
        $ledger = static fn (string $amount, string $more, int $seq): int => self::insert(
            "INSERT INTO 202_conversion_logs SET click_id = $click, user_id = " . self::USER . ", campaign_id = 0,"
            . " click_payout = '$amount', click_time = " . self::$now . ', conv_time = ' . self::$now . ", time_difference = '',"
            . " pixel_type = 0, user_agent = '', source = 'postback', dedupe_key = 'pt:gone$seq', payable = 1, deleted = 0,"
            . " currency = 'USD'$more"
        );
        $sale = $ledger('19.00000', '', 1);
        $refund = $ledger('-19.00000', ", reverses_conv_id = $sale", 2);
        try {
            self::assertSame($before, $read(), 'a removed destination is absent from the report');
            self::q("UPDATE 202_dataengine SET rule_redirect_id = $paused WHERE click_id = $click AND user_id = " . self::USER);
            $after = $read();
        } finally {
            self::q("DELETE FROM 202_conversion_logs WHERE conv_id IN ($sale, $refund)");
            self::q("DELETE FROM 202_dataengine WHERE click_id = $click AND user_id = " . self::USER);
            self::q("DELETE FROM 202_rotator_rules_redirects WHERE id = $paused");
        }
        self::assertFalse($after['refunds_tracked']);
        self::assertSame($before['analysis'], $after['analysis']);
        self::assertSame($before['segments'], $after['segments']);
        self::assertSame(array_slice($before['versions'], 0, 2), array_slice($after['versions'], 0, 2));
        self::assertSame([
            'id' => $paused, 'name' => 'Paused', 'weight' => 0, 'tested' => false, 'visitors' => 1, 'buyers' => 1,
            'revenue' => 0.0, 'refunds' => 1, 'refunded' => 19.0, 'price' => 19.0, 'price_from' => 'average_sale',
        ], $after['versions'][2]);
    }

    /**
     * The pace (first click, visitors a day) is the tested versions' own: a
     * version at weight 0, a click on no version and a destination no longer
     * in the rule move neither the start nor the last 7 days' count.
     */
    public function testThePaceCountsOnlyTheTestedVersions(): void
    {
        $i = self::$ids;
        $old = static fn (int $id, int $days, array $more): array => $more + [
            'user_id' => self::USER, 'click_id' => self::FIRST_CLICK + $id, 'click_time' => self::$now - 86400 * $days,
            'ppc_account_id' => 0, 'landing_page_id' => 0, 'c4_id' => 0, 'country_id' => $i['countryY8'],
            'click_lead' => 0, 'click_filtered' => 0, 'click_bot' => 0, 'clicks' => 1, 'click_out' => 1, 'leads' => 0,
            'payout' => 0, 'income' => 0, 'cost' => 0,
        ];
        $page = ['landing_page_id' => $i['lp']];
        $rule = ['rotator_id' => $i['rot'], 'rule_id' => $i['rule']];
        $rows = [
            $old(910, 20, $page + ['c4_id' => $i['c4cheap']]),
            $old(911, 25, $page + ['c4_id' => $i['c4off']]),
            $old(912, 25, $page + ['c4_id' => $i['c4qa']]),
            $old(913, 20, $rule + ['rule_redirect_id' => $i['dLow']]),
            $old(914, 25, $rule + ['rule_redirect_id' => $i['dHigh'] + 1000]),
        ];
        foreach ($rows as $row) {
            self::row('202_dataengine', $row);
        }
        $month = ['time_from' => (string) (self::$now - 86400 * 30), 'time_to' => (string) (self::$now + 3600)];
        try {
            $answers = [
                // ptCheap 40 and ptDear 40 in the last 7 days.
                'landing page' => [$this->controller()->landingPage($i['lp'], ['prices' => '29,49'] + $month)['data'], 80],
                // Nineteen 20 and Twenty-four 20.
                'rotator rule' => [$this->controller()->rotatorRule($i['rot'], $i['rule'], ['prices' => '29,49'] + $month)['data'], 40],
            ];
        } finally {
            self::q('DELETE FROM 202_dataengine WHERE user_id = ' . self::USER . ' AND click_id BETWEEN '
                . (self::FIRST_CLICK + 910) . ' AND ' . (self::FIRST_CLICK + 914));
        }
        foreach ($answers as $what => [$data, $recent]) {
            self::assertSame(self::$now - 86400 * 20, $data['first_click_at'], $what);
            self::assertEqualsWithDelta($recent / 7, $data['analysis']['settings']['visitors_per_day'], 1e-9, $what);
        }
    }

    public function testClicksBeforeTheWeightsWereLastSetAreNotCounted(): void
    {
        $lp = self::$ids['lp'];
        self::assertNull($this->controller()->landingPage($lp, self::window())['data']['counted_from']);

        self::q('UPDATE 202_landing_page_split_tests SET split_updated_at = ' . (self::$now + 1) . " WHERE landing_page_id = $lp");
        try {
            $data = $this->controller()->landingPage($lp, self::window())['data'];
        } finally {
            self::q('UPDATE 202_landing_page_split_tests SET split_updated_at = ' . (time() - 86400 * 500) . " WHERE landing_page_id = $lp");
        }
        self::assertSame(self::$now + 1, $data['counted_from']);
        self::assertSame([0], array_values(array_unique(array_column($data['versions'], 'visitors'))));
        self::assertNull($data['first_click_at']);
    }

    public function testATestWithNoSaleAsksForItsPrices(): void
    {
        $data = $this->controller()->landingPage(self::$ids['quiet'], self::window())['data'];
        self::assertNull($data['analysis']);
        self::assertSame(['ptQuietA, ptQuietB have no sale yet, so its price is unknown: state each version\'s price with prices.'], $data['problems']);
        self::assertFalse($data['refunds_tracked']);

        $stated = $this->controller()->landingPage(self::$ids['quiet'], self::window(['prices' => '10,12']))['data'];
        self::assertSame(['No price has a sale yet, so none can be compared on revenue.'], $stated['problems']);
    }

    public function testAnotherAccountsPageIsNotFound(): void
    {
        foreach ([[self::USER, self::$ids['lpOther']], [self::OTHER, self::$ids['lp']]] as [$user, $page]) {
            try {
                $this->controller($user)->landingPage($page, []);
                self::fail("page $page was answered for $user");
            } catch (NotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testMalformedSettingsAreRefusedByName(): void
    {
        $cases = [
            ['confidence' => '50'], ['confidence' => '95abc'], ['cost_per_sale' => '-1'], ['cost_per_sale' => '4,50'],
            ['prices' => '29'], ['prices' => '29,0'], ['prices' => '29,abc'], ['prices' => '29,39,49'],
            ['segment' => 'keyword'], ['segment_limit' => '3'], ['segment' => 'country', 'segment_limit' => '0'],
            ['segment' => 'country', 'segment_limit' => '26'], ['metric' => 'conversions'],
        ];
        foreach ($cases as $bad) {
            try {
                $this->controller()->landingPage(self::$ids['lp'], self::window($bad));
                self::fail('answered ' . json_encode($bad));
            } catch (ValidationException $e) {
                self::assertArrayHasKey(array_key_last($bad), $e->getFieldErrors(), json_encode($bad));
            }
        }
    }

    /** Each version's figures, the segments and the pace are read from one snapshot. */
    public function testEveryReadOfOneAnswerIsInOneSnapshot(): void
    {
        foreach ([PriceTestsController::class, SplitTestsController::class] as $class) {
            $db = new SnapshotWatch();
            try {
                (new $class($db, self::USER))->landingPage(self::$ids['lp'], []);
            } finally {
                $db->close();
            }
            self::assertSame([], $db->outside, "$class read outside a snapshot");
            self::assertSame(1, $db->snapshots, $class);
            self::assertGreaterThan(1, $db->inside, $class);
        }
    }
}
