<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\FacebookPixelAssistantScript;
use Prosper202\Click\FacebookPixelValues;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\DataEngine\ShowRows;
use Prosper202\User\UserDataPurge;
use Tests\Api\V3\SetupScratchDatabase;

/**
 * What an outbound click from each traffic source is worth to the Facebook
 * Pixel Assistant, as the cron job works it out and the landing page's
 * request reads it: which sources and when, the amount beside a report of
 * the same week, and what the page sends when the row is missing, old, of
 * another currency or of another account.
 *
 * Skips without a scratch database (SetupScratchDatabase); writes users 5343
 * to 5345's rows.
 *
 * @group integration
 */
final class FacebookPixelValuesIntegrationTest extends TestCase
{
    use SetupScratchDatabase;

    private const USER = 5343;
    private const OTHER = 5344;
    private const THIRD = 5345;
    /** 20 minutes into an hour. */
    private const NOW = 1_790_000_400 + 1200 - 1_790_000_400 % 3600;
    private const CLICKS = 5_343_000;
    private const VALUES = '202_bot202_facebook_pixel_values';

    private int $page = 0;
    private int $clicks = self::CLICKS;

    public static function setUpBeforeClass(): void
    {
        self::connectScratchDatabase();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::restoreScratchDatabase();
            self::$db->close();
        }
        self::$db = null;
    }

    private static function cleanUp(): void
    {
        $users = implode(', ', [self::USER, self::OTHER, self::THIRD]);
        self::exec('DROP TRIGGER IF EXISTS p202_test_value_refused');
        self::exec('DELETE fb FROM 202_bot202_facebook_pixel_assistant fb JOIN 202_landing_pages lp'
            . " ON lp.landing_page_id = fb.landing_page_id WHERE lp.user_id IN ($users)");
        self::exec('DELETE p FROM 202_ppc_account_pixels p JOIN 202_ppc_accounts a'
            . " ON a.ppc_account_id = p.ppc_account_id WHERE a.user_id IN ($users)");
        self::exec('DELETE FROM 202_click_latest_visits WHERE click_id BETWEEN ' . self::CLICKS
            . ' AND ' . (self::CLICKS + 999));
        $tables = ['202_dataengine', '202_conversion_logs', '202_landing_pages', '202_ppc_accounts', '202_users_pref',
            '202_users', '202_currency_changes', self::VALUES];
        foreach ($tables as $table) {
            self::exec("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }

    protected function setUp(): void
    {
        self::requireScratchDatabase();
        self::cleanUp();
        foreach ([self::USER, self::OTHER, self::THIRD] as $user) {
            self::exec("INSERT INTO 202_users SET user_id = $user, user_name = 'values$user', user_pass = '',"
                . " user_email = '', user_dash_email = '', install_hash = '', user_timezone = 'UTC',"
                . " user_time_register = 0, user_hash = ''");
            self::exec("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'EUR'");
        }
        $this->page = self::page(self::USER);
    }

    /**
     * A simple landing page whose assistant sends the value, unless told otherwise.
     *
     * @param array<string, int> $settings
     */
    private static function page(int $user, array $settings = [], int $type = 0): int
    {
        $page = self::exec("INSERT INTO 202_landing_pages SET user_id = $user, aff_campaign_id = 0,"
            . " landing_page_nickname = 'p', landing_page_url = 'https://lander.example/', landing_page_time = 0,"
            . " landing_page_type = $type");
        $settings += ['status' => 1, 'dynamic_epv' => 1, 'content_type' => 0, 'outbound_clicks' => 2];
        $set = "landing_page_id = $page";
        foreach ($settings as $name => $value) {
            $set .= ", b202_fbpa_$name = $value";
        }
        self::exec("INSERT INTO 202_bot202_facebook_pixel_assistant SET $set");

        return $page;
    }

    private static function source(int $user, ?string $pixel = '123456789012345', int $type = 6): int
    {
        $source = self::exec("INSERT INTO 202_ppc_accounts SET user_id = $user, ppc_network_id = 0,"
            . " ppc_account_name = 's', ppc_account_time = 0");
        if ($pixel !== null) {
            self::exec("INSERT INTO 202_ppc_account_pixels SET ppc_account_id = $source, pixel_type_id = $type,"
                . " pixel_code = '$pixel'");
        }

        return $source;
    }

    /**
     * A click of the source with what it earned; `sales` are ledger rows, amount by currency.
     *
     * @param array<string, float> $sales
     */
    private function click(
        int $user,
        int $source,
        float $income,
        int $out,
        int $at = self::NOW,
        array $sales = [],
        ?int $made = null
    ): void {
        $click = $this->clicks++;
        self::exec("INSERT INTO 202_dataengine SET user_id = $user, click_id = $click, click_time = $at,"
            . " ppc_account_id = $source, landing_page_id = 0, payout = 0, income = $income, click_out = $out,"
            . ' leads = ' . ($income === 0.0 ? 0 : 1));
        self::exec("INSERT INTO 202_click_latest_visits (click_id, click_time) VALUES ($click, $at)");
        foreach ($sales as $currency => $amount) {
            self::exec("INSERT INTO 202_conversion_logs SET user_id = $user, click_id = $click, campaign_id = 0,"
                . " click_payout = $amount, click_time = " . ($made ?? $at) . ", conv_time = $at, time_difference = '',"
                . " pixel_type = 0, user_agent = '', source = 'postback', payable = 1, currency = '$currency',"
                . " dedupe_key = 'v$click$currency'");
        }
    }

    private static function values(?\mysqli $db = null): FacebookPixelValues
    {
        return new FacebookPixelValues(new Connection($db ?? self::$db));
    }

    /** @return array<int, array{string, string|null, string, int}> user, value, currency and time by source */
    private static function stored(): array
    {
        $rows = [];
        $users = implode(', ', [self::USER, self::OTHER, self::THIRD]);
        $answer = self::$db->query(
            'SELECT * FROM ' . self::VALUES . " WHERE user_id IN ($users) ORDER BY ppc_account_id"
        );
        foreach ($answer->fetch_all(MYSQLI_ASSOC) as $row) {
            $rows[(int) $row['ppc_account_id']]
                = [$row['user_id'], $row['epv'], $row['currency'], (int) $row['worked_out_at']];
        }

        return $rows;
    }

    /** What the landing page's script carries: the value and its currency, or none. */
    private function sent(int $source, int $now, ?int $user = null, ?int $page = null): ?string
    {
        $conn = new Connection(self::$db);
        [$user, $page] = [$user ?? self::USER, $page ?? $this->page];
        $answer = FacebookPixelAssistantScript::forClick($conn, $user, $page, $source, 77, true, $now);
        self::assertSame(1, preg_match('/p202FbPixelAssistant\((\{.*\})\)/', $answer, $m), $answer);
        $settings = json_decode($m[1], true, 4, JSON_THROW_ON_ERROR);
        self::assertSame('AddToCart', $settings['clickEvent'], 'the event goes out either way');
        self::assertSame(array_key_exists('value', $settings), array_key_exists('currency', $settings));

        return array_key_exists('value', $settings) ? $settings['value'] . ' ' . $settings['currency'] : null;
    }

    /**
     * Worked out together, each source has the amount it has alone, and the
     * one a report of it over the same days gives: income over outbound
     * clicks, none where the report names money in another currency.
     *
     * @testWith ["one currency"]
     *           ["two currencies"]
     *           ["the account changed its currency in the week"]
     */
    public function testEachSourcesValueIsWhatAReportOfItGives(string $account): void
    {
        $two = $account === 'two currencies';
        $since = (intdiv(self::NOW, 3600) - 168) * 3600;
        if ($account === 'the account changed its currency in the week') {
            self::exec('INSERT INTO 202_currency_changes SET user_id = ' . self::USER
                . ', changed_at = ' . (self::NOW - 3 * 86400) . ", from_currency = 'USD', to_currency = 'EUR'");
        }
        $s = [];
        $names = ['busy', 'mixed', 'idle', 'no way out', 'earned nothing', 'at the edge', 'came back', 'lost', 'cents',
            'before the ledger'];
        foreach ($names as $name) {
            $s[$name] = self::source(self::USER);
        }
        foreach ([[30.0, 3], [10.55, 4], [0.0, 1]] as $i => [$income, $out]) {
            $sales = $income > 0 ? ['EUR' => $income] : [];
            $this->click(self::USER, $s['busy'], $income, $out, self::NOW - $i * 86400, $sales);
        }
        $sales = $two ? ['EUR' => 7.0, 'USD' => 5.0] : ['EUR' => 12.0];
        $this->click(self::USER, $s['mixed'], 12.0, 2, self::NOW - 60, $sales);
        $this->click(self::USER, $s['mixed'], 3.0, 1, self::NOW - 90, ['EUR' => 3.0]);
        $this->click(self::USER, $s['no way out'], 9.0, 0, self::NOW, ['EUR' => 9.0]);
        $this->click(self::USER, $s['earned nothing'], 0.0, 5);
        $this->click(self::USER, $s['at the edge'], 8.0, 2, $since, ['EUR' => 8.0]);
        $this->click(self::USER, $s['at the edge'], 900.0, 1, $since - 1, ['EUR' => 900.0]);
        // Made weeks ago, its latest visit is today's: the rollup holds the one row, at that visit.
        $this->click(self::USER, $s['came back'], 6.0, 4, self::NOW - 600, ['EUR' => 6.0], self::NOW - 30 * 86400);
        $this->click(self::USER, $s['lost'], -4.0, 2, self::NOW, ['EUR' => -4.0]);
        $this->click(self::USER, $s['cents'], 0.01, 3, self::NOW, ['EUR' => 0.01]);
        $this->click(self::USER, $s['before the ledger'], 5.0, 1, self::NOW - 5 * 86400);
        // Another account's clicks on a source with this account's number are not this account's.
        $this->click(self::OTHER, $s['busy'], 1000.0, 1, self::NOW, ['EUR' => 1000.0]);

        [$currency, $together] = self::values()->values(self::USER, array_values($s), self::NOW);

        self::assertSame('EUR', $currency);
        $conn = new Connection(self::$db);
        foreach ($s as $name => $source) {
            $alone = self::values()->values(self::USER, [$source], self::NOW)[1];
            self::assertSame([$source => $together[$source]], $alone, "$name, alone");
            $others = ClickCurrencies::forReport($conn, self::USER, 'EUR', $since, null, ShowRows::plain());
            $stmt = $conn->prepareRead('SELECT SUM(de.income) AS income, SUM(de.click_out) AS click_out'
                . $others?->columns() . ' FROM 202_dataengine de '
                . ($others->join ?? '') . ' WHERE de.user_id = ? AND de.click_time >= ? AND de.ppc_account_id = ?');
            $binds = [...($others->binds ?? []), self::USER, $since, $source];
            $conn->bind($stmt, ($others->types ?? '') . 'iii', $binds);
            $report = $conn->fetchOne($stmt) ?? [];
            // The report keeps the other currencies' money apart from `income`.
            [$income, $out] = [(float) $report['income'], (float) $report['click_out']];
            $value = $out > 0 ? number_format($income / $out, 2, '.', '') : '0.00';
            $one = !ClickCurrencies::hasMoney(ClickCurrencies::others($report));
            self::assertSame($one && (float) $value > 0 ? $value : null, $together[$source], "$name, in a report");
        }
        $changed = $account === 'the account changed its currency in the week';
        self::assertSame([
            'busy' => '5.07',
            'mixed' => $two ? null : '5.00',
            'idle' => null,
            'no way out' => null,
            'earned nothing' => null,
            'at the edge' => '4.00',
            'came back' => '1.50',
            'lost' => null,
            'cents' => null,
            'before the ledger' => $changed ? null : '5.00',
        ], array_map(static fn (int $source): ?string => $together[$source], $s));
    }

    /** The sources a page may ask about, once an hour each, and at once when something about them is new. */
    public function testASourceIsWorkedOutWhenItIsDue(): void
    {
        $mine = self::source(self::USER);
        $this->click(self::USER, $mine, 30.0, 4);
        // No pixel of the assistant's: another type, or none.
        self::source(self::USER, 'https://pixel.example/', 1);
        self::source(self::USER, null);
        // Accounts with no simple page that sends the value.
        self::page(self::OTHER, ['status' => 0]);
        self::page(self::OTHER, ['dynamic_epv' => 0]);
        self::page(self::OTHER, ['outbound_clicks' => 0]);
        self::page(self::OTHER, [], 1);
        $theirs = self::source(self::OTHER);

        self::assertSame(['sources' => 1, 'failed' => 0], self::values()->workOutDue(self::NOW));
        self::assertSame([$mine => [(string) self::USER, '7.50', 'EUR', self::NOW]], self::stored());

        // The same hour: nothing to do, whatever was earned since.
        $this->click(self::USER, $mine, 10.0, 0);
        self::assertSame(['sources' => 0, 'failed' => 0], self::values()->workOutDue(self::NOW + 2399));
        self::assertSame('7.50', self::stored()[$mine][1]);
        // The next one.
        self::assertSame(['sources' => 1, 'failed' => 0], self::values()->workOutDue(self::NOW + 2400));
        self::assertSame([$mine => [(string) self::USER, '10.00', 'EUR', self::NOW + 2400]], self::stored());

        // A page switched on and a new source: the next minute, not the next hour.
        $page = self::page(self::OTHER);
        $new = self::source(self::USER);
        self::assertSame(['sources' => 2, 'failed' => 0], self::values()->workOutDue(self::NOW + 2460));
        self::assertSame([$mine, $theirs, $new], array_keys(self::stored()));
        // A source with nothing to divide is not asked about again before the next hour.
        self::assertSame([(string) self::USER, null, 'EUR', self::NOW + 2460], self::stored()[$new]);
        self::assertSame(['sources' => 0, 'failed' => 0], self::values()->workOutDue(self::NOW + 2520));

        // The account's currency changed; and a row dated in the future (a clock set back).
        self::exec("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = " . self::OTHER);
        self::assertSame(['sources' => 1, 'failed' => 0], self::values()->workOutDue(self::NOW + 2580));
        self::assertSame('USD', self::stored()[$theirs][2]);
        self::exec('UPDATE ' . self::VALUES . ' SET worked_out_at = ' . (self::NOW + 90000)
            . " WHERE ppc_account_id = $new");
        self::assertSame(['sources' => 1, 'failed' => 0], self::values()->workOutDue(self::NOW + 2640));

        // Switched off: no longer worked out, and its row goes once no page may send it.
        self::exec("DELETE FROM 202_bot202_facebook_pixel_assistant WHERE landing_page_id = $page");
        self::values()->workOutDue(self::NOW + 2580 + 86400);
        self::assertSame(self::NOW + 2580, self::stored()[$theirs][3]);
        self::values()->workOutDue(self::NOW + 2581 + 86400);
        self::assertSame([$mine, $new], array_keys(self::stored()));
    }

    /** Deleting a user takes the rows of its sources, and the job writes them no more. */
    public function testADeletedAccountsRowsGoAndStayGone(): void
    {
        $source = self::source(self::USER);
        self::page(self::OTHER);
        $theirs = self::source(self::OTHER);
        self::values()->workOutDue(self::NOW);
        self::assertSame([$source, $theirs], array_keys(self::stored()));

        (new UserDataPurge(self::$db))->deleteUser(self::USER);
        self::assertSame([$theirs], array_keys(self::stored()));
        self::assertSame(['sources' => 0, 'failed' => 0], self::values()->workOutDue(self::NOW + 60));
        self::assertSame([$theirs], array_keys(self::stored()));
    }

    /** What the page sends: the row's value while it holds, never an old, foreign or made-up one. */
    public function testThePageSendsTheStoredValueWhileItHolds(): void
    {
        $source = self::source(self::USER);
        $this->click(self::USER, $source, 30.0, 4);
        self::assertNull($this->sent($source, self::NOW), 'before the job has run');

        self::values()->workOutDue(self::NOW);
        self::assertSame('7.5 EUR', $this->sent($source, self::NOW));
        // Cron stopped: a day on it is sent, a second later no more.
        self::assertSame('7.5 EUR', $this->sent($source, self::NOW + 86400));
        self::assertNull($this->sent($source, self::NOW + 86401));

        // The account moved to dollars: not 7.5 dollars, nor euros.
        self::exec("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = " . self::USER);
        self::assertNull($this->sent($source, self::NOW));
        self::exec("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::USER);

        // The row is the account's it was worked out for, not whoever has the source now.
        self::exec('UPDATE 202_ppc_accounts SET user_id = ' . self::OTHER . " WHERE ppc_account_id = $source");
        $page = self::page(self::OTHER);
        self::assertNull($this->sent($source, self::NOW, self::OTHER, $page));
        self::values()->workOutDue(self::NOW + 60);
        self::assertSame((string) self::OTHER, self::stored()[$source][0], 'worked out again for its new account');
        self::assertNull($this->sent($source, self::NOW + 60, self::OTHER, $page), 'which earned nothing with it');
    }

    /** Files of 1.9.83 on a database not upgraded yet: the events go out, with no value and no line in the log. */
    public function testBeforeTheUpgradeThePageSendsItsEventsWithoutAValue(): void
    {
        $source = self::source(self::USER);
        $log = (string) tempnam(sys_get_temp_dir(), 'p202-values');
        $previous = ini_set('error_log', $log);
        self::exec('RENAME TABLE ' . self::VALUES . ' TO 202_values_aside');
        try {
            self::assertNull($this->sent($source, self::NOW));
            mysqli_report(MYSQLI_REPORT_STRICT); // as a served page has it
            self::assertNull($this->sent($source, self::NOW));
        } finally {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            self::exec('RENAME TABLE 202_values_aside TO ' . self::VALUES);
            ini_set('error_log', (string) $previous);
            $logged = (string) file_get_contents($log);
            unlink($log);
        }
        self::assertSame('', $logged);
    }

    /** One account's failure is logged, leaves its rows as they were and is tried again; the others are worked out. */
    public function testAnAccountThatFailsKeepsItsValueAndHoldsNobodyUp(): void
    {
        $theirsPage = self::page(self::OTHER);
        $mine = self::source(self::USER);
        $theirs = self::source(self::OTHER);
        $this->click(self::USER, $mine, 30.0, 4);
        $this->click(self::OTHER, $theirs, 8.0, 4);
        self::values()->workOutDue(self::NOW);
        self::exec('UPDATE 202_dataengine SET income = income * 2 WHERE user_id IN ('
            . self::USER . ', ' . self::OTHER . ')');

        self::exec('CREATE TRIGGER p202_test_value_refused BEFORE INSERT ON ' . self::VALUES . ' FOR EACH ROW'
            . ' IF NEW.user_id = ' . self::USER . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted'; END IF");
        $log = (string) tempnam(sys_get_temp_dir(), 'p202-values');
        $previous = ini_set('error_log', $log);
        try {
            self::assertSame(['sources' => 1, 'failed' => 1], self::values()->workOutDue(self::NOW + 3600));
        } finally {
            self::exec('DROP TRIGGER p202_test_value_refused');
            ini_set('error_log', (string) $previous);
            $logged = (string) file_get_contents($log);
            unlink($log);
        }
        self::assertStringContainsString('the values of account ' . self::USER . ' were not worked out', $logged);
        self::assertSame(['7.50', '4.00'], array_column(self::stored(), 1));
        self::assertSame('7.5 EUR', $this->sent($mine, self::NOW + 3600));
        self::assertSame('4 EUR', $this->sent($theirs, self::NOW + 3600, self::OTHER, $theirsPage));

        self::assertSame(['sources' => 1, 'failed' => 0], self::values()->workOutDue(self::NOW + 3660));
        self::assertSame('15 EUR', $this->sent($mine, self::NOW + 3660));
    }

    /** A connection of its own that hands $prepared each statement before it is prepared. */
    private static function connection(\Closure $prepared): \mysqli
    {
        return new class ($prepared) extends \mysqli {
            public function __construct(private readonly \Closure $prepared)
            {
                parent::__construct(
                    (string) getenv('P202_TEST_DB_HOST'),
                    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
                );
            }

            public function prepare(string $query): \mysqli_stmt|false
            {
                ($this->prepared)($query);

                return parent::prepare($query);
            }
        };
    }

    /** Two runs at once (two servers on one database) both write the one row, whichever is first. */
    public function testTwoRunsAtOnceLeaveOneRow(): void
    {
        $source = self::source(self::USER);
        $this->click(self::USER, $source, 30.0, 4);
        $other = [];
        $db = self::connection(static function (string $query) use (&$other): void {
            if (str_starts_with($query, 'INSERT INTO') && $other === []) {
                $other = self::values()->workOutDue(self::NOW + 1);
            }
        });
        try {
            self::assertSame(['sources' => 1, 'failed' => 0], self::values($db)->workOutDue(self::NOW));
        } finally {
            $db->close();
        }

        self::assertSame(['sources' => 1, 'failed' => 0], $other);
        self::assertSame([$source => [(string) self::USER, '7.50', 'EUR', self::NOW]], self::stored());
    }

    /** An account whose currency is not known sends no value, and says so once an hour, not every minute. */
    public function testAnUnknownCurrencyIsNoValue(): void
    {
        $source = self::source(self::USER);
        $this->click(self::USER, $source, 30.0, 4);
        $log = (string) tempnam(sys_get_temp_dir(), 'p202-values');
        $unknown = [
            "UPDATE 202_users_pref SET user_account_currency = 'eu' WHERE user_id = ",
            'DELETE FROM 202_users_pref WHERE user_id = ',
        ];
        foreach ($unknown as $sql) {
            self::exec($sql . self::USER);
            self::exec('DELETE FROM ' . self::VALUES . ' WHERE user_id = ' . self::USER);
            $previous = ini_set('error_log', $log);
            try {
                self::assertSame(['sources' => 1, 'failed' => 0], self::values()->workOutDue(self::NOW));
                self::assertSame(['sources' => 0, 'failed' => 0], self::values()->workOutDue(self::NOW + 60));
            } finally {
                ini_set('error_log', (string) $previous);
            }
            self::assertSame([$source => [(string) self::USER, null, '', self::NOW]], self::stored());
            self::assertNull($this->sent($source, self::NOW));
        }
        $line = 'user ' . self::USER . "'s currency is unknown or not a currency code";
        self::assertSame(2, substr_count((string) file_get_contents($log), $line));
        unlink($log);
    }

    /** The page's read is by the keys: one row of the values and one of the preferences, however many there are. */
    public function testThePageReadsOneRow(): void
    {
        $source = self::source(self::USER);
        self::values()->workOutDue(self::NOW);
        $reads = [];
        $db = self::connection(static function (string $query) use (&$reads): void {
            $reads[] = $query;
        });
        try {
            $conn = new Connection($db);
            FacebookPixelAssistantScript::forClick($conn, self::USER, $this->page, $source, 77, true, self::NOW);
        } finally {
            $db->close();
        }
        self::assertSame([], preg_grep('/202_dataengine|202_conversion_logs/', $reads), 'nothing is summed');
        $read = array_values(preg_grep('/' . self::VALUES . '/', $reads) ?: []);
        self::assertCount(1, $read);
        $stmt = self::$db->prepare('EXPLAIN ' . $read[0]);
        $stmt->execute([$source, self::USER]);
        self::assertSame([['const', 'PRIMARY'], ['const', 'PRIMARY']], array_map(
            static fn (array $row): array => [$row['type'], $row['key']],
            $stmt->get_result()->fetch_all(MYSQLI_ASSOC)
        ));
    }
}
