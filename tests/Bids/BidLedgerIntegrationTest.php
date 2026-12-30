<?php

declare(strict_types=1);

namespace Tests\Bids;

use Api\V3\Support\BidReport;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\Database\SchemaInstaller;

/**
 * The bids' order value and refund rate read from sales recorded through
 * the ledger, as the reports roll them up: a click's income is the sum of
 * its counted sales net of their reversals, so income per lead already
 * holds the refunds and every repeat order of the click. The bids take the
 * average order before refunds and the refunded share once, and add
 * repeat orders only through the customers' repeat rate.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); it
 * writes user 6403's rows and removes them at both ends.
 *
 * @group integration
 */
final class BidLedgerIntegrationTest extends TestCase
{
    private const USER = 6403;
    private const CLICK_BASE = 64030000;

    private static ?\mysqli $db = null;
    private static int $refunds = 0;
    private static int $repeats = 0;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) '
                . '{ return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        if (!class_exists('DataEngine', false)) {
            eval('class DataEngine { public function setDirtyHour($id) {} '
                . 'public function getSummary($s,$e,$p,$u=1,$up=false,$n=false){ return ""; } }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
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
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
    }

    private static function cleanUp(): void
    {
        $u = self::USER;
        foreach (
            [
                '202_dataengine', '202_aff_campaigns', '202_campaign_economics', '202_clicks', '202_clicks_spy',
                '202_conversion_logs', '202_customers', '202_subscriptions', '202_attribution_pending',
            ] as $table
        ) {
            self::$db->query("DELETE FROM $table WHERE user_id = $u");
        }
    }

    private static function q(string $sql): int
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);

        return (int) self::$db->insert_id;
    }

    private static function campaign(string $name): int
    {
        return self::q('INSERT INTO 202_aff_campaigns SET user_id = ' . self::USER . ', aff_network_id = 0,'
            . " aff_campaign_name = '$name', aff_campaign_url = 'https://bids.example', aff_campaign_payout = 0,"
            . " aff_campaign_foreign_payout = 0, aff_campaign_time = 1, payout_mode = 'accumulate'");
    }

    /** @return list<int> the clicks, each rolled up into the reports */
    private static function clicks(int $campaign, int $from, int $count): array
    {
        $conn = new Connection(self::$db);
        $out = [];
        for ($n = 0; $n < $count; $n++) {
            $id = self::CLICK_BASE + $from + $n;
            foreach (['202_clicks', '202_clicks_spy'] as $t) {
                self::q("INSERT INTO $t SET click_id = $id, user_id = " . self::USER . ", aff_campaign_id = $campaign,"
                    . ' click_payout = 0, click_cpc = 0.5, click_lead = 0, click_time = ' . (time() - 7200));
            }
            ClickRollupSql::rollUpClick($conn, $id);
            $out[] = $id;
        }

        return $out;
    }

    private static function sale(int $click, string $amount, string $tx, bool $reversal = false): void
    {
        $data = ['click_id' => $click, 'source' => 'postback', 'transaction_id' => $tx];
        $data += $reversal ? ['reversal' => true] : ['payout' => $amount];
        (new MysqlConversionRepository(new Connection(self::$db)))->record(self::USER, $data, MatchMethod::CLICK_ID);
    }

    /**
     * The refunds campaign: 40 clicks, 20 sales of 100, 4 of them refunded.
     * The repeats campaign: 40 clicks, 20 sales of 100, and 10 of those
     * customers ordered 100 again on the same click a year later.
     */
    private static function seed(): void
    {
        self::$refunds = self::campaign('bids ledger refunds');
        $clicks = self::clicks(self::$refunds, 1, 40);
        for ($n = 0; $n < 20; $n++) {
            self::sale($clicks[$n], '100', "S-$n");
        }
        for ($n = 0; $n < 4; $n++) {
            self::sale($clicks[$n], '', "S-$n", true);
        }

        self::$repeats = self::campaign('bids ledger repeats');
        $clicks = self::clicks(self::$repeats, 1001, 40);
        $now = time();
        $year = 31557600;
        for ($n = 0; $n < 20; $n++) {
            self::sale($clicks[$n], '100', "P-$n");
            if ($n < 10) {
                self::sale($clicks[$n], '100', "P-$n-again");
            }
            self::q('INSERT INTO 202_customers SET user_id = ' . self::USER . ", primary_ref = 'bids-ledger-$n',"
                . ' first_seen_time = ' . ($now - $year) . ", last_activity_time = $now,"
                . " first_click_id = {$clicks[$n]},"
                . ' order_count = ' . ($n < 10 ? 2 : 1) . ", created_at = $now, updated_at = $now");
        }
    }

    /** @return array<string, mixed> */
    private function bids(int $campaign, array $params = []): array
    {
        return (new BidReport(self::$db, self::USER))->read(
            $params + ['aff_campaign_id' => (string) $campaign, 'period' => 'alltime', 'horizon_months' => '1']
        )['data'];
    }

    public function testRefundsComeOffOnceNotTwice(): void
    {
        $d = $this->bids(self::$refunds);

        // What the reports hold: income net of the 4 refunds, 20 leads.
        self::assertSame(1600.0, $d['measured']['income']);
        self::assertSame(20, $d['measured']['leads']);
        self::assertSame(400.0, $d['measured']['refund_amount']);
        self::assertSame(['value' => 100.0, 'source' => 'measured'], $d['inputs']['order_value'], 'before refunds');
        self::assertSame(['value' => 20.0, 'source' => 'measured'], $d['inputs']['refund_rate_pct']);
        self::assertEqualsWithDelta(
            80.0,
            $d['result']['first_sale_profit'],
            1e-6,
            'the 1,600 kept over 20 customers, at a margin of 100%: refunds counted once'
        );
    }

    public function testRepeatOrdersOnAClickAreNotCountedTwice(): void
    {
        $d = $this->bids(self::$repeats, ['horizon_months' => '13']);

        // 3,000 of income on 20 leads is 150 a lead: the first order and a
        // repeat. The repeat comes in through the customers' rate instead.
        self::assertSame(3000.0, $d['measured']['income']);
        self::assertSame(30, $d['measured']['conversions']);
        self::assertSame(['value' => 100.0, 'source' => 'measured'], $d['inputs']['order_value'], 'an order, not 150');
        self::assertSame('measured', $d['inputs']['repeat_orders_per_year']['source']);
        self::assertEqualsWithDelta(0.5, $d['inputs']['repeat_orders_per_year']['value'], 0.01);
        self::assertSame(100.0, $d['result']['first_sale_revenue']);
        // Months 2 to 13 each add 0.5 / 12 of an order, the rate halving
        // every 12 months and each month discounted at 10% a year.
        $repeats = 0.0;
        for ($m = 1; $m <= 12; $m++) {
            $repeats += 0.5 ** ($m / 12) * 1.1 ** (-$m / 12);
        }
        self::assertEqualsWithDelta(100 * (1 + 0.5 * $repeats / 12), $d['result']['lifetime_revenue'], 1e-4);
        self::assertLessThan(150.0, $d['result']['lifetime_revenue'], 'not the 150 a lead the income gives, again');
        self::assertSame(10.0, $d['result']['discount_rate_pct']);
        self::assertSame(12.0, $d['result']['repeat_half_life_months']);
    }
}
