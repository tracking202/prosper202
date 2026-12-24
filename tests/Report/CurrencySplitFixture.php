<?php

declare(strict_types=1);

namespace Tests\Report;

use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;

/**
 * One account in EUR whose clicks earned in EUR, USD, GBP and an unrecorded
 * currency, each sale recorded and rolled up by the app's own writers, and a
 * second account all of whose sales are in its currency. For a class using
 * ScratchReportDatabase.
 *
 * What the window holds, by campaign (every click costs 1.00 and clicks
 * through):
 *
 *  - Alpha: 4 clicks, 4 leads, EUR 15, USD 27 (2), GBP 3 (1), unrecorded 4 (1).
 *    One click of the four earned EUR 5, USD 7 and GBP 3.
 *  - Beta: 2 clicks, 1 lead, a USD sale refunded in full, so USD 0 (1).
 *  - Gamma: 2 clicks, 2 leads, EUR 30 and USD 9 (1): the USD sale's click
 *    was first clicked before the window and again inside it.
 *
 * EUR 45 in all, beside a USD sale before the window and another account's.
 */
trait CurrencySplitFixture
{
    private const int EURO = 9101;
    private const int PLAIN = 9102;
    private const int FIRST = 91010000;

    /** The window's first second, a UTC midnight. */
    private const int FROM = 1772409600;
    private const int TO = 1773014399;

    private static function seedCurrencies(): void
    {
        self::clearCurrencies();
        foreach ([self::EURO => 'EUR', self::PLAIN => 'USD'] as $user => $currency) {
            self::user($user);
            self::row('202_users_pref', ['user_id' => $user, 'user_account_currency' => $currency,
                'user_pref_show' => 'all', 'user_pref_limit' => 50, 'user_pref_breakdown' => 'day']);
            self::row('202_ppc_networks', ['ppc_network_id' => $user, 'user_id' => $user, 'ppc_network_name' => "Net $user", 'ppc_network_time' => 0]);
            foreach (['Alpha', 'Beta', 'Gamma'] as $i => $name) {
                self::row('202_aff_campaigns', ['aff_campaign_id' => $user * 10 + $i, 'user_id' => $user, 'aff_network_id' => 0,
                    'aff_campaign_name' => $name, 'aff_campaign_url' => 'https://x.example', 'aff_campaign_payout' => 1,
                    'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 0, 'aff_campaign_currency' => $currency, 'payout_mode' => 'accumulate']);
            }
        }
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $sale = static function (int $user, int $click, string $txid, string $amount, string $currency, bool $refund = false) use ($repo): void {
            $repo->record($user, ['click_id' => $click, 'source' => 'postback', 'transaction_id' => $txid, 'payout' => $amount,
                'currency' => $currency] + ($refund ? ['reversal' => true] : []), MatchMethod::CLICK_ID);
        };
        $e = self::EURO;
        $f = self::FIRST;
        [$a, $b, $c] = [$e * 10, $e * 10 + 1, $e * 10 + 2];
        foreach ([[1, $a, 100], [2, $a, 90000], [3, $a, 90100], [4, $b, 90200], [5, $b, 200000], [6, $c, 200100], [7, $a, 300000]] as [$n, $campaign, $at]) {
            self::visit($e, $f + $n, $campaign, self::FROM + $at);
        }
        $sale($e, $f + 1, 'a1', '10', 'EUR');
        $sale($e, $f + 2, 'a2', '20', 'USD');
        $sale($e, $f + 3, 'a3', '5', 'EUR');
        $sale($e, $f + 3, 'a4', '7', 'USD');
        $sale($e, $f + 3, 'a5', '3', 'GBP');
        $sale($e, $f + 5, 'b1', '8', 'USD');
        $sale($e, $f + 5, 'b1', '8', 'USD', true);
        $sale($e, $f + 6, 'c1', '30', 'EUR');
        $sale($e, $f + 7, 'a6', '4', 'EUR');
        self::q("UPDATE 202_conversion_logs SET currency = '' WHERE click_id = " . ($f + 7));

        // Clicked and sold a day before the window, then clicked again in it.
        self::visit($e, $f + 8, $c, self::FROM - 86400);
        $sale($e, $f + 8, 'c2', '9', 'USD');
        self::revisit($f + 8, self::FROM + 400000);

        // Outside the window, and another account's.
        self::visit($e, $f + 9, $a, self::FROM - 90000);
        $sale($e, $f + 9, 'z1', '1000', 'USD');
        self::visit(self::PLAIN, $f + 20, self::PLAIN * 10, self::FROM + 50);
        self::visit(self::PLAIN, $f + 21, self::PLAIN * 10 + 1, self::FROM + 100000);
        $sale(self::PLAIN, $f + 20, 'p1', '12.5', 'USD');
        self::q('UPDATE 202_dataengine SET ppc_network_id = user_id WHERE user_id IN (' . $e . ', ' . self::PLAIN . ')');
    }

    private static function visit(int $user, int $click, int $campaign, int $at): void
    {
        $row = ['click_id' => $click, 'user_id' => $user, 'aff_campaign_id' => $campaign, 'landing_page_id' => 0, 'ppc_account_id' => 0,
            'click_cpc' => '1.00000', 'click_payout' => '0', 'click_lead' => 0, 'click_filtered' => 0, 'click_bot' => 0,
            'click_alp' => 0, 'click_time' => $at];
        self::row('202_clicks', $row);
        self::row('202_clicks_record', ['click_id' => $click, 'click_id_public' => $click, 'click_cloaking' => 0, 'click_in' => 1, 'click_out' => 1]);
        self::roll($click);
    }

    /** The click's row at a second visit, as a redirector re-click writes one. */
    private static function revisit(int $click, int $at): void
    {
        self::q("CREATE TEMPORARY TABLE rc_visit AS SELECT * FROM 202_clicks WHERE click_id = $click LIMIT 1");
        self::q("UPDATE rc_visit SET click_time = $at");
        self::q('INSERT INTO 202_clicks SELECT * FROM rc_visit');
        self::q('DROP TEMPORARY TABLE rc_visit');
        self::q("INSERT INTO 202_click_latest_visits SET click_id = $click, click_time = $at");
        self::roll($click);
    }

    private static function roll(int $click): void
    {
        foreach (ClickRollupSql::forClick('202_dataengine', $click) as $sql) {
            self::q($sql);
        }
    }

    /**
     * @param \Closure(\mysqli): array<mixed> $read
     * @param int $first the statement the snapshot is taken at: a sale before it is in the answer
     * @param bool $orWhole the reader's own table takes rows as they are: the sale is in none of it or in all of it, as its own currency
     */
    private static function assertASaleMeanwhileIsNoPartOf(int $user, string $currency, \Closure $read, int $first = 1, bool $orWhole = false): void
    {
        $click = self::FIRST + ($currency === 'EUR' ? 21 : 4);
        $before = $read(self::$db);
        $sold = false;
        for ($n = 1; $n === 1 || $sold; $n++) {
            $sold = false;
            $db = new class (function () use ($user, $click, $currency, &$sold): void {
                $sold = true;
                (new MysqlConversionRepository(new Connection(self::$db)))->record($user, ['click_id' => $click, 'source' => 'postback',
                    'transaction_id' => 'mid', 'payout' => '500', 'currency' => $currency], MatchMethod::CLICK_ID);
                self::roll($click);
                self::q("UPDATE 202_dataengine SET ppc_network_id = user_id WHERE click_id = $click"); // re-rolling takes the fixture's
            }, $n) extends \mysqli {
                public function __construct(private \Closure $write, private int $before)
                {
                    parent::__construct((string) getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'), (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                        (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
                }

                public function prepare(string $query): \mysqli_stmt|false
                {
                    $this->reads();

                    return parent::prepare($query);
                }

                public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): \mysqli_result|bool
                {
                    if (preg_match('/^\s*(SELECT|CREATE)\b/i', $query) === 1) {
                        $this->reads();
                    }

                    return parent::query($query, $result_mode);
                }

                private function reads(): void
                {
                    if (--$this->before === 0) {
                        ($this->write)();
                    }
                }
            };
            try {
                $answer = $read($db);
                $after = $orWhole && $sold ? $read(self::$db) : $before;
            } finally {
                $db->close();
                if ($sold) {
                    self::q("DELETE FROM 202_conversion_logs WHERE click_id = $click");
                    self::q("UPDATE 202_clicks SET click_lead = 0, click_payout = 0 WHERE click_id = $click");
                    self::roll($click);
                    self::q("UPDATE 202_dataengine SET ppc_network_id = user_id WHERE click_id = $click");
                }
            }
            if ($n === 1 && $first > 1) {
                self::assertNotSame($before, $answer, 'the answer shows the sale');
            }
            if ($n > $first) {
                self::assertSame($answer === $after ? $after : $before, $answer, "$currency sale before statement $n");
            }
        }
        self::assertGreaterThan(4, $n, 'the report was read in several statements');
        self::assertSame($before, $read(self::$db));
    }

    private static function clearCurrencies(): void
    {
        $clicks = 'click_id BETWEEN ' . self::FIRST . ' AND ' . (self::FIRST + 99);
        foreach (['202_clicks', '202_clicks_record', '202_clicks_spy', '202_dataengine', '202_conversion_logs', '202_click_latest_visits'] as $table) {
            self::q("DELETE FROM $table WHERE $clicks");
        }
        foreach ([self::EURO, self::PLAIN] as $user) {
            foreach (['202_users', '202_users_pref', '202_aff_campaigns', '202_ppc_networks', '202_spend_ledger', '202_currency_changes'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
    }
}
