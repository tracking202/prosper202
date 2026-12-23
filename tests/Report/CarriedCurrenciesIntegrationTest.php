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
        self::assertNull(ClickCurrencies::forReport($conn, self::USER, 'EUR', self::FROM, self::TO));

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
        self::assertNull(ClickCurrencies::forReport(new Connection(self::$db), self::USER, 'EUR', null, null));
        self::assertSame([57.0, 55.0, []], self::summary());
    }
}
