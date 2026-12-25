<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\RevenueCurrencies;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\DataEngine\ShowRows;
use Prosper202\DataEngine\ClickRollupSql;
use Tracking202\Report\RotatorBreakdown;

/**
 * Income from before the ledger is in the currency its click's next
 * conversion would carry it in with, on a real server: a report says the
 * same of it before that conversion and after.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*).
 *
 * @group integration
 */
final class CarriedCurrenciesIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const int USER = 9103;
    private const int FIRST = 91030000;
    private const int FROM = 1772409600;
    private const int TO = 1773014399;
    private const array WINDOW = ['time_from' => '1772409600', 'time_to' => '1773014399'];

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clear();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clear();
        self::user(self::USER);
        self::row('202_users_pref', ['user_id' => self::USER, 'user_account_currency' => 'EUR', 'user_pref_show' => 'all',
            'user_pref_limit' => 50, 'user_pref_breakdown' => 'day']);
        self::row('202_aff_campaigns', ['aff_campaign_id' => self::USER, 'user_id' => self::USER, 'aff_network_id' => 0,
            'aff_campaign_name' => 'Old', 'aff_campaign_url' => 'https://x.example', 'aff_campaign_payout' => 1,
            'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 0, 'aff_campaign_currency' => 'EUR', 'payout_mode' => 'accumulate']);
    }

    private static function clear(): void
    {
        foreach (['202_clicks', '202_clicks_record', '202_clicks_rotator', '202_clicks_spy', '202_dataengine', '202_conversion_logs', '202_click_latest_visits'] as $table) {
            self::q("DELETE FROM $table WHERE click_id BETWEEN " . self::FIRST . ' AND ' . (self::FIRST + 99));
        }
        foreach (['202_users', '202_users_pref', '202_aff_campaigns', '202_currency_changes', '202_rotators'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    /** A click that converted before the ledger, with $value on it. */
    private static function oldClick(int $n, string $value, int $at = self::FROM + 100, int $lead = 1): int
    {
        $click = self::FIRST + $n;
        self::row('202_clicks', ['click_id' => $click, 'user_id' => self::USER, 'aff_campaign_id' => self::USER, 'landing_page_id' => 0,
            'ppc_account_id' => 0, 'click_cpc' => '1.00000', 'click_payout' => $value, 'click_lead' => $lead, 'click_filtered' => 0,
            'click_bot' => 0, 'click_alp' => 0, 'click_time' => $at]);
        self::row('202_clicks_record', ['click_id' => $click, 'click_id_public' => $click, 'click_cloaking' => 0, 'click_in' => 1, 'click_out' => 1]);
        self::roll($click);

        return $click;
    }

    /** Its conversion's row, as the 1.9.80 upgrade or the owner left it. */
    private static function oldRow(int $click, string $txid, string $amount, string $currency, int $at = self::FROM + 100): void
    {
        self::row('202_conversion_logs', ['click_id' => $click, 'transaction_id' => $txid, 'campaign_id' => self::USER, 'click_payout' => $amount,
            'user_id' => self::USER, 'click_time' => $at, 'conv_time' => $at + 60, 'time_difference' => '', 'pixel_type' => 0, 'user_agent' => '',
            'source' => 'postback', 'payable' => 1, 'superseded_reason' => 'pre_ledger', 'dedupe_key' => "tx:$txid",
            'currency' => $currency, 'currency_basis' => RowCurrency::BASIS_UPGRADE]);
    }

    private static function sale(int $click, string $txid, string $amount): void
    {
        (new MysqlConversionRepository(new Connection(self::$db)))->record(self::USER, ['click_id' => $click, 'source' => 'postback',
            'transaction_id' => $txid, 'payout' => $amount, 'currency' => 'EUR'], MatchMethod::CLICK_ID);
        self::roll($click);
    }

    private static function roll(int $click): void
    {
        foreach (ClickRollupSql::forClick('202_dataengine', $click) as $sql) {
            self::q($sql);
        }
    }

    /** @return array{0: float, 1: ?float, 2: array<string, array{0: int, 1: float}>} income, net and the other currencies */
    private static function summary(): array
    {
        $answer = (new ReportsController(self::$db, self::USER))->summary(self::WINDOW);
        $rows = (new ReportsController(self::$db, self::USER))->breakdown(self::WINDOW + ['breakdown' => 'campaign'])['data'];
        self::assertCount(1, $rows);
        self::assertSame(
            [$answer['data']['total_income'], $answer['data']['total_net'], $answer['other_currencies']],
            [$rows[0]['total_income'], $rows[0]['total_net'], $rows[0]['other_currencies'] ?? []],
            'the row is the summary'
        );
        // The levels that split a click by its conversions: a value from before the ledger is in no conversion's row.
        $groups = (new ReportsController(self::$db, self::USER))->groups(self::WINDOW + ['by' => 'campaign,match_method']);
        foreach ([$groups['totals'], $groups['data'][0]] as $level) {
            self::assertSame(
                [$answer['data']['total_income'], $answer['data']['total_net'], $answer['other_currencies']],
                [$level['total_income'], $level['total_net'], $level['other_currencies'] ?? []],
                'the levels add up to the summary'
            );
        }
        $conn = new Connection(self::$db);
        self::assertSame(
            $answer['other_currencies'],
            RevenueCurrencies::forAnswer(RevenueCurrencies::others($conn, self::USER, 'EUR', self::FROM, self::TO)),
            'the notice is the summary'
        );
        self::assertSame(
            $answer['other_currencies'],
            RevenueCurrencies::forAnswer(RevenueCurrencies::othersOfReportRows(
                $conn,
                self::USER,
                'EUR',
                ['de.user_id = ?', 'de.click_time >= ?', 'de.click_time <= ?'],
                [self::USER, self::FROM, self::TO],
                'iii'
            ))
        );

        return [$answer['data']['total_income'], $answer['data']['total_net'], self::byCode($answer['other_currencies'])];
    }

    /** @param list<array{currency: ?string, conversions: int, amount: float}> $others */
    private static function byCode(array $others): array
    {
        $out = [];
        foreach ($others as $o) {
            $out[$o['currency'] ?? 'none'] = [$o['conversions'], $o['amount']];
        }

        return $out;
    }

    /** The account sold in dollars, then moved to euros and sold in those. */
    public function testAnOldSaleIsInItsRowsCurrencyBeforeAndAfterTheLedgerHoldsIt(): void
    {
        $old = self::oldClick(1, '50');
        self::oldRow($old, 'old', '50', 'USD');
        $new = self::oldClick(2, '0', self::FROM + 200, 0);
        self::sale($new, 'n1', '10');

        self::assertSame([10.0, null, ['USD' => [1, 50.0]]], self::summary());
        self::sale($old, 'n2', '1');
        self::assertSame([11.0, null, ['USD' => [1, 50.0]]], self::summary(), 'the euro is added; the dollars stay');
    }

    /**
     * The installer splits 202_dataengine by week (PartitionInstaller), and a
     * click looked up there by its id alone is looked up in every week of the
     * window: over all time, 10,000 clicks in 158 of them.
     */
    public function testAReportsRowsAreNotLookedUpByTheClicksIdAlone(): void
    {
        self::oldRow(self::oldClick(1, '50'), 'old', '50', 'USD');
        self::sale(self::oldClick(2, '0', self::FROM + 200, 0), 'n1', '10');
        self::q("UPDATE 202_conversion_logs SET currency = 'GBP' WHERE user_id = " . self::USER . " AND transaction_id = 'n1'");
        $db = new class ((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'), (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306)) extends \mysqli {
            /** @var list<string> */
            public array $log = [];

            public function prepare(string $query): \mysqli_stmt|false
            {
                $this->log[] = (string) preg_replace('/\s+/', ' ', $query);

                return parent::prepare($query);
            }
        };
        $own = self::$db;
        self::$db = $db;
        try {
            self::assertSame([0.0, null, ['GBP' => [1, 10.0], 'USD' => [1, 50.0]]], self::summary());
        } finally {
            self::$db = $own;
        }
        $joined = array_values(array_filter($db->log, static fn (string $sql): bool => str_contains($sql, '202_dataengine de')
            && preg_match('/\) (?:oc|cv)\b/', $sql) === 1));
        self::assertGreaterThanOrEqual(5, count($joined));
        foreach ($joined as $sql) {
            preg_match_all('/JOIN 202_dataengine de ON (.*?) (?:WHERE|(?:LEFT |INNER |STRAIGHT_)JOIN) /', $sql . ' WHERE ', $m);
            self::assertCount(substr_count($sql, 'JOIN 202_dataengine de '), $m[1], $sql);
            foreach ($m[1] as $on) {
                self::assertStringContainsString('de.click_time = w.click_time', $on, $sql);
            }
        }
        $db->close();
    }

    /**
     * MariaDB may fill a derived table with a GROUP BY again for each row it
     * is joined to by its key, unless it is a UNION: a report grouped by
     * campaign and country over two years took minutes. Every one the split
     * is made of is a UNION, for each kind of money it can hold.
     */
    public function testNoTableOfTheSplitIsFilledForEveryClick(): void
    {
        $conn = new Connection(self::$db);
        foreach (['counted', 'carried', 'both'] as $holds) {
            self::clear();
            $this->setUp();
            if ($holds !== 'counted') {
                self::oldRow(self::oldClick(1, '50'), 'old', '50', 'USD');
            }
            if ($holds !== 'carried') {
                self::sale(self::oldClick(2, '0', self::FROM + 200, 0), 'n1', '10');
                self::q("UPDATE 202_conversion_logs SET currency = 'GBP' WHERE user_id = " . self::USER . " AND transaction_id = 'n1'");
            }
            foreach ([[null, null], [self::FROM, self::TO]] as [$from, $to]) {
                $split = ClickCurrencies::forReport($conn, self::USER, 'EUR', $from, $to, ShowRows::plain());
                self::assertNotNull($split);
                self::assertSame($holds === 'both' ? ['GBP', 'USD'] : ($holds === 'counted' ? ['GBP'] : ['USD']), $split->currencies);
                preg_match_all('/(?:FROM|JOIN) (\((?:[^()]++|(?1))*\))/', $split->join, $m);
                $tables = $m[1];
                for ($i = 0; $i < count($tables); $i++) {
                    preg_match_all('/(?:FROM|JOIN) (\((?:[^()]++|(?1))*\))/', substr($tables[$i], 1, -1), $inner);
                    array_push($tables, ...$inner[1]);
                }
                self::assertGreaterThanOrEqual(2, count($tables));
                foreach ($tables as $table) {
                    $own = (string) preg_replace('/(\((?:[^()]++|(?1))*\))/', '', substr($table, 1, -1));
                    self::assertMatchesRegularExpression('/ UNION /', $own, "$holds: $table");
                }
            }
        }
    }

    /** The plan, for a few clicks among many sales, which is where MariaDB fills the table for each click. */
    public function testTheServerBuildsTheSplitOnce(): void
    {
        $rows = [];
        for ($i = 0; $i < 3000; $i++) {
            $rows[] = '(' . (self::FIRST + 10 + $i % 80) . ", 'p$i', " . self::USER . ', 1, ' . self::USER . ', ' . (self::FROM + 100) . ', ' . (self::FROM + 160)
                . ", '', 0, '', 'postback', 1, 'p$i', 'USD', 0)";
        }
        self::q('INSERT INTO 202_conversion_logs (click_id, transaction_id, campaign_id, click_payout, user_id, click_time, conv_time, time_difference,'
            . ' pixel_type, user_agent, source, payable, dedupe_key, currency, deleted) VALUES ' . implode(', ', $rows));
        self::oldClick(11, '50');
        self::q('ANALYZE TABLE 202_conversion_logs, 202_dataengine');
        $conn = new Connection(self::$db);
        $split = ClickCurrencies::forReport($conn, self::USER, 'EUR', null, null, ShowRows::plain());
        self::assertNotNull($split);
        $explain = static function (string $join) use ($conn, $split): array {
            $stmt = $conn->prepareRead("EXPLAIN SELECT SUM(oc.other_amount_USD) FROM 202_dataengine de $join WHERE de.user_id = ?");
            $conn->bind($stmt, $split->types . 'i', [...$split->binds, self::USER]);

            return array_column($conn->fetchAll($stmt), 'select_type');
        };
        self::assertNotContains('LATERAL DERIVED', $explain($split->join));
        $ids = $conn->prepareRead('SELECT oc.click_id FROM 202_dataengine de ' . $split->join);
        $meta = $ids->result_metadata();
        self::assertNotFalse($meta);
        self::assertSame(MYSQLI_TYPE_LONGLONG, $meta->fetch_field()->type, 'the click ids are still integers');
        // What the empty SELECT is for: without it the same question is answered the other way.
        $bare = (string) preg_replace('/ UNION ALL SELECT CAST\(NULL AS UNSIGNED\)(?:, NULL)* FROM DUAL WHERE 1 = 0/', '', $split->join, -1, $removed);
        self::assertSame(2, $removed);
        if (str_contains(self::$db->server_info, 'MariaDB')) {
            self::assertContains('LATERAL DERIVED', $explain($bare));
        } else {
            self::assertNotContains('LATERAL DERIVED', $explain($bare));
        }
    }

    /**
     * A click's ledger rows and its report row can carry different times: it
     * was clicked again, or not rolled since. A report counts the row it
     * holds, and says the same in its totals and its rows.
     */
    public function testTheTotalsAreTheRowsWhereAClicksTimesDisagree(): void
    {
        $day = 86400;
        // Report rows at, ledger row at, the latest visit where there was another.
        $clicks = [
            [[self::FROM], self::FROM, null], [[self::TO], self::TO, null], [[self::FROM - 1], self::FROM - 1, null], [[self::TO + 1], self::TO + 1, null],
            [[self::FROM + 3 * 3600], self::FROM, self::FROM + 3 * 3600],
            [[self::FROM + 10], self::FROM - $day, self::FROM + 10],
            [[self::TO + 5], self::TO - $day, self::TO + 5],
            [[self::FROM + $day, self::FROM + 3 * $day], self::FROM + $day, self::FROM + 3 * $day],
            [[self::FROM - $day, self::FROM + $day], self::FROM - $day, self::FROM + $day],
        ];
        foreach ($clicks as $i => [$rolled, $sold, $again]) {
            $id = self::FIRST + 1 + $i;
            foreach ($rolled as $at) {
                self::row('202_dataengine', ['user_id' => self::USER, 'click_id' => $id, 'click_time' => $at, 'aff_campaign_id' => self::USER,
                    'ppc_account_id' => 0, 'landing_page_id' => 0,
                    'payout' => 0, 'clicks' => 1, 'leads' => 1, 'click_lead' => 1, 'income' => 2 ** $i, 'cost' => 0]);
            }
            if ($again !== null) {
                self::row('202_click_latest_visits', ['click_id' => $id, 'click_time' => $again]);
            }
            self::row('202_conversion_logs', ['click_id' => $id, 'transaction_id' => "s$i", 'campaign_id' => self::USER, 'click_payout' => 2 ** $i,
                'user_id' => self::USER, 'click_time' => $sold, 'conv_time' => $sold + 60, 'time_difference' => '', 'pixel_type' => 0, 'user_agent' => '',
                'source' => 'postback', 'payable' => 1, 'dedupe_key' => "s$i", 'currency' => 'USD']);
        }
        // Each click's amount is its own power of two, so a sum names its clicks.
        // The eighth has a report row for each visit until it is rolled again.
        foreach ([[self::FROM, self::TO, 1 + 2 + 16 + 32 + 128 * 2 + 256], [self::FROM + 1, self::TO - 1, 16 + 32 + 128 * 2 + 256], [self::TO + 1, self::TO + 5, 8 + 64]] as [$from, $to, $expected]) {
            $window = ['time_from' => (string) $from, 'time_to' => (string) $to];
            $reports = new ReportsController(self::$db, self::USER);
            $campaigns = $reports->breakdown($window + ['breakdown' => 'campaign']);
            $days = $reports->timeseries($window + ['interval' => 'day']);
            foreach ([$campaigns, $days] as $report) {
                $held = 0.0;
                foreach ($report['data'] as $row) {
                    self::assertSame(0.0, (float) $row['total_income']);
                    $held += array_sum(array_column($row['other_currencies'] ?? [], 'amount'));
                }
                self::assertSame((float) $expected, $held);
                self::assertSame([(float) $expected], array_column($report['other_currencies'], 'amount'));
            }
        }
    }

    /** With no row in the ledger that counts at all, a report has only the carried part. */
    public function testAnAccountOfOldSalesAloneIsSplit(): void
    {
        $old = self::oldClick(1, '50');
        self::oldRow($old, 'old', '50', 'USD');
        self::oldClick(2, '7');
        // Its other click, with no row, is from when the account was in euros: it has no history.
        self::assertSame([7.0, null, ['USD' => [1, 50.0]]], self::summary());
    }

    /** The newest of the click's old rows names the currency, and one with none recorded names none. */
    public function testTheNewestOldRowIsTheOneRead(): void
    {
        foreach ([[1, ['USD', 'EUR'], []], [2, ['EUR', 'USD'], ['USD' => [1, 5.0]]], [3, ['USD', ''], ['none' => [1, 5.0]]]] as [$n, $rows, $others]) {
            self::clear();
            $this->setUp();
            $old = self::oldClick($n, '5');
            foreach ($rows as $i => $currency) {
                self::oldRow($old, "t$i", '5', $currency);
            }
            $before = self::summary();
            self::assertSame([$others === [] ? 5.0 : 0.0, $others === [] ? 4.0 : null, $others], $before, implode(' then ', $rows));
            self::sale($old, 'n', '1');
            $after = self::summary();
            self::assertSame([$before[0] + 1.0, $before[2]], [$after[0], $after[2]], implode(' then ', $rows));
        }
    }

    /** A value whose writes left no row is in the currency the account counted in at the click. */
    public function testAValueWithNoRowIsInTheCurrencyInForceAtItsClick(): void
    {
        $change = self::FROM + 86400;
        foreach ([[$change, 'USD', 'GBP', 'change'], [$change + 86400, 'GBP', 'EUR', 'change'], [$change, 'JPY', 'JPY', 'upgrade']] as [$at, $was, $is, $kind]) {
            self::row('202_currency_changes', ['user_id' => self::USER, 'changed_at' => $at, 'from_currency' => $was, 'to_currency' => $is, 'kind' => $kind]);
        }
        $clicks = [
            self::oldClick(1, '50', $change - 1),
            self::oldClick(2, '20', $change),
            self::oldClick(3, '7', $change + 86400),
            self::oldClick(4, '0', $change - 2, 0),
        ];
        $others = ['GBP' => [1, 20.0], 'USD' => [1, 50.0]];
        self::assertSame([7.0, null, $others], self::summary());
        foreach ($clicks as $i => $click) {
            self::sale($click, "n$i", '1');
        }
        self::assertSame([11.0, null, $others], self::summary(), 'each in the currency its baseline row was given');
        self::assertSame(
            [['GBP', '20.00000'], ['USD', '50.00000']],
            self::$db->query('SELECT currency, click_payout FROM 202_conversion_logs WHERE user_id = ' . self::USER
                . " AND source = 'legacy_baseline' AND currency <> 'EUR' ORDER BY currency")->fetch_all()
        );
    }

    /** While the account holds a row with no currency recorded, a value with no row is not known either. */
    public function testAValueWithNoRowIsUnrecordedWhileTheAccountHoldsUnrecordedRows(): void
    {
        $unrecorded = self::oldClick(1, '5', self::FROM - 9000);
        self::oldRow($unrecorded, 'u', '5', '', self::FROM - 9000);
        $old = self::oldClick(2, '30');
        self::assertSame([0.0, null, ['none' => [1, 30.0]]], self::summary());
        self::sale($old, 'n', '1');
        self::assertSame([1.0, null, ['none' => [1, 30.0]]], self::summary());
    }

    /** Clicked before the window and again inside it: the report holds it, and its currency, at the later visit. */
    public function testAnOldSaleClickedAgainIsSplitWhereTheReportHoldsIt(): void
    {
        $old = self::oldClick(1, '50', self::FROM - 5000);
        self::oldRow($old, 'old', '50', 'USD', self::FROM - 5000);
        $conn = new Connection(self::$db);
        self::assertNull(ClickCurrencies::forReport($conn, self::USER, 'EUR', self::FROM, self::TO, ShowRows::plain()));

        self::q('UPDATE 202_clicks SET click_time = ' . (self::FROM + 50) . " WHERE click_id = $old");
        self::q("INSERT INTO 202_click_latest_visits SET click_id = $old, click_time = " . (self::FROM + 50));
        self::q("DELETE FROM 202_dataengine WHERE click_id = $old");
        self::roll($old);
        self::assertSame([0.0, null, ['USD' => [1, 50.0]]], self::summary());
    }

    /** The reports that read other tables, or a click's ledger rows, for its income. */
    public function testTheOtherReportsSplitItToo(): void
    {
        $old = self::oldClick(1, '50');
        self::oldRow($old, 'old', '50', 'USD');
        self::row('202_rotators', ['id' => self::USER, 'user_id' => self::USER, 'public_id' => self::USER, 'name' => 'R', 'default_url' => 'https://x.example']);
        self::row('202_clicks_rotator', ['click_id' => $old, 'rotator_id' => self::USER, 'rule_id' => 0, 'rule_redirect_id' => 0]);
        $totals = (new RotatorBreakdown(self::$db))->rotators(self::USER, self::FROM, self::TO, 'all')[0]['totals'];
        self::assertSame([1, 1, 0.0], [$totals['clicks'], $totals['leads'], $totals['income']]);
        self::assertSame([['currency' => 'USD', 'conversions' => 1, 'amount' => '50.00000']], ClickCurrencies::others($totals['others']));

        $command = implode(' ', array_map('escapeshellarg', [PHP_BINARY, __DIR__ . '/fixtures/legacy-report-runner.php', 'landing_pages',
            'landing_page_id', 'landing_page_nickname', (string) self::USER, (string) (self::FROM - 1), (string) (self::TO + 1)]));
        exec($command . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        $legacy = json_decode(implode("\n", $out), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('$0.00', $legacy['totals']['income']);
        self::assertSame([['currency' => 'USD', 'conversions' => 1, 'amount' => '50.00000']], $legacy['totals']['other_currencies']);
    }

    /** An account that never changed its currency reads no more than its own history says. */
    public function testAnAccountWithOneCurrencyHasNothingCarried(): void
    {
        self::row('202_currency_changes', ['user_id' => self::USER, 'changed_at' => self::FROM + 86400, 'from_currency' => 'EUR', 'to_currency' => 'EUR', 'kind' => 'upgrade']);
        $old = self::oldClick(1, '50');
        self::oldRow($old, 'old', '50', 'EUR');
        self::oldClick(2, '7');
        self::assertNull(ClickCurrencies::forReport(new Connection(self::$db), self::USER, 'EUR', null, null, ShowRows::plain()));
        self::assertSame([57.0, 55.0, []], self::summary());
    }
}
