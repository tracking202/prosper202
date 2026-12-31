<?php

declare(strict_types=1);

namespace Tests\DataEngine;

use PHPUnit\Framework\TestCase;
use Prosper202\DataEngine\GroupedReportRegistry;
use Prosper202\DataEngine\MetricsSql;

/**
 * End-to-end coverage for the report pipeline: seeds 202_dataengine and runs
 * every report type through DataEngine::getReportData() against a real MySQL
 * connection, asserting the trailing "Totals for report" row aggregates the
 * seeded clicks correctly. The unit tests pin SQL strings and pure logic;
 * this is the only test that proves each report's generated SQL actually
 * executes and sums correctly.
 *
 * Tagged @group integration, so the unit job excludes it and
 * tests/run-integration-suites.sh (CI's integration job) runs it against a
 * fresh database, installing the schema itself. Run locally with:
 *   vendor/bin/phpunit --group integration tests/DataEngine/ReportIntegrationTest.php
 *
 * @group integration
 */
final class ReportIntegrationTest extends TestCase
{
    /** Sentinel user id, high enough not to collide with real accounts. */
    private const TEST_USER_ID = 990001;

    /** Another, whose clicks name what a report shows, at a time of their own (seedNamedClicks()). */
    private const NAMED_USER_ID = 990002;
    private const NAMED_CLICKS = 84;
    private const NAMED_AT = 1767225600;

    private static ?\mysqli $db = null;
    private static int $from = 0;
    private static int $to = 0;

    /** @var list<array{string, string, int}> the names seeded: table, id column, id */
    private static array $names = [];

    /** The named clicks' traffic source. */
    private static int $source = 0;

    /** @var list<int> and their campaigns: two of the account's, and another account's */
    private static array $campaigns = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);

        // Connection credentials come from env so the test is portable and
        // self-skips where no DB is provisioned (CI excludes @group
        // integration anyway). Set them as GLOBALS *before* the bootstrap
        // runs: connect2.php is required here inside a method, so the
        // $dbname/$dbuser/... assignments in 202-config.php would be
        // function-local and the DB singleton (built at include time from
        // `global $dbname`) would connect with no database selected.
        $dbName = getenv('P202_TEST_DB_NAME') ?: '';
        if ($dbName === '') {
            self::markTestSkipped('Set P202_TEST_DB_NAME (and _HOST/_USER/_PASS) to run the report integration test.');
        }
        $GLOBALS['dbname'] = $dbName;
        $GLOBALS['dbhost'] = getenv('P202_TEST_DB_HOST') ?: '127.0.0.1';
        if (getenv('P202_TEST_DB_PORT')) {
            $GLOBALS['dbhost'] .= ':' . (int) getenv('P202_TEST_DB_PORT');
        }
        $GLOBALS['dbhostro'] = $GLOBALS['dbhost'];
        $GLOBALS['dbuser'] = getenv('P202_TEST_DB_USER') ?: 'root';
        $GLOBALS['dbpass'] = getenv('P202_TEST_DB_PASS') ?: '';
        $GLOBALS['mchost'] = '';

        // Bootstrap the app globals (DB class, _mysqli_query, dollar_format,
        // systemHash, ...). Wrap in output buffering + error suppression so a
        // bootstrap notice cannot trip PHPUnit's strict-output mode.
        // connect.php is the bootstrap the report pages use; it loads the
        // function libraries (dollar_format, systemHash, _mysqli_query, ...)
        // the engine depends on. (connect2.php is a separate static-endpoint
        // bootstrap with its own copies and must not be mixed in.)
        // connect.php answers a missing 202-config.php with a redirect and
        // die(), which ends PHPUnit with exit 0 and no report at all — a
        // green run that ran nothing. Say so before that can happen.
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any test ran. tests/run-integration-suites.sh writes one.');
        }

        $prev = error_reporting(0);
        ob_start();
        require_once $root . '/202-config/connect.php';
        require_once $root . '/202-config/class-dataengine.php';
        ob_get_clean();
        error_reporting($prev);

        // connect.php/202-config.php create $db, $database and other app
        // globals — but running the require inside this method made them
        // method-locals. Promote them to real globals so the engine's
        // `global $db` lookups (e.g. _mysqli_query) resolve.
        foreach (get_defined_vars() as $name => $value) {
            if ($name !== 'name' && $name !== 'value') {
                $GLOBALS[$name] = $value;
            }
        }

        if (!class_exists('DB')) {
            self::markTestSkipped('App bootstrap unavailable (no 202-config.php).');
        }

        try {
            self::$db = \DB::getInstance()->getConnection();
        } catch (\Throwable) {
            self::$db = null;
        }
        if (!self::$db instanceof \mysqli || self::$db->connect_errno) {
            self::markTestSkipped('No database connection available.');
        }

        // A fresh database gets the installer's schema, as every other
        // integration suite does, rather than a skip that runs nothing.
        $check = self::$db->query("SHOW TABLES LIKE '202_dataengine'");
        if (!$check instanceof \mysqli_result) {
            self::fail('Could not probe for 202_dataengine: ' . self::$db->error);
        }
        if ($check->num_rows === 0) {
            $installed = (new \Prosper202\Database\SchemaInstaller(self::$db))->install();
            if ($installed->hasErrors()) {
                self::fail('Could not install the schema: ' . $installed->getSummary());
            }
        }

        self::$to = time() + 3600;
        self::$from = time() - 3600;
        self::seedFixture();
        self::seedNamedClicks();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db instanceof \mysqli) {
            self::removeClicks(self::TEST_USER_ID);
            self::removeClicks(self::NAMED_USER_ID);
            foreach (self::$names as [$table, $column, $id]) {
                self::$db->query("DELETE FROM $table WHERE $column = $id");
            }
        }
        self::$names = [];
        self::$db = null;
    }

    private static function removeClicks(int $user): void
    {
        self::$db->query('DELETE FROM 202_dataengine WHERE user_id = ' . $user);
        self::$db->query('DELETE FROM 202_users_pref WHERE user_id = ' . $user);
    }

    private static function insert(string $table, string $set): int
    {
        if (self::$db->query("INSERT INTO $table SET $set") === false) {
            throw new \RuntimeException(self::$db->error . " in $table SET $set");
        }

        return \Prosper202\Audit\AuditedMysqli::insertIdOf(self::$db);
    }

    /**
     * Clicks that name what each report shows: a name stored under two ids,
     * names stored once, and the ways a click names nothing (0, NULL, an id
     * that is not there; for a text ad or a landing page, another account's).
     * They hold custom variables too: a value alone, with another, under two
     * ids in two sets and in one, one of a variable the source does not have,
     * and the sets that hold none.
     */
    private static function seedNamedClicks(): void
    {
        $name = static function (string $table, string $column, string $set): int {
            $id = self::insert($table, $set);
            self::$names[] = [$table, $column, $id];

            return $id;
        };
        $user = self::NAMED_USER_ID;
        $country = $name('202_locations_country', 'country_id', "country_name = 'ri twice', country_code = 'RI'");
        $ids = [];
        foreach (['ri twice', 'ri twice', 'ri once', 'ri other'] as $text) {
            $plain = [
                'keyword_id' => ['202_keywords', 'keyword'], 'isp_id' => ['202_locations_isp', 'isp_name'],
                'browser_id' => ['202_browsers', 'browser_name'], 'platform_id' => ['202_platforms', 'platform_name'],
                'device_id' => ['202_device_models', 'device_name'],
                'country_id' => ['202_locations_country', "country_code = 'RI', country_name"],
                'region_id' => ['202_locations_region', "main_country_id = $country, region_name"],
                'city_id' => ['202_locations_city', "main_country_id = $country, city_name"],
                'text_ad_id' => ['202_text_ads', "user_id = $user, text_ad_name"],
                'landing_page_id' => ['202_landing_pages', "user_id = $user, landing_page_nickname"],
            ];
            foreach ($plain as $column => [$table, $label]) {
                $ids[$column][] = $name($table, $column, "$label = '$text'");
            }
            $domain = $name('202_site_domains', 'site_domain_id', "site_domain_host = '$text'");
            $url = "site_domain_id = $domain, site_url_address = '$text'";
            $ids['click_referer_site_url_id'][] = $name('202_site_urls', 'site_url_id', $url);
        }
        $v6 = $name('202_ips_v6', 'ip_id', "ip_address = INET6_ATON('2001:db8::2')");
        foreach (['198.51.100.2', '198.51.100.2', '198.51.100.3', $v6] as $address) {
            $ids['ip_id'][] = $name('202_ips', 'ip_id', "ip_address = '$address'");
        }
        $other = self::TEST_USER_ID;
        foreach ($ids as $column => $_) {
            array_push($ids[$column], 0, 16000001);
            if ($column === 'text_ad_id') {
                $ids[$column][] = $name('202_text_ads', $column, "user_id = $other, text_ad_name = 'ri theirs'");
            } elseif ($column === 'landing_page_id') {
                $page = "user_id = $other, landing_page_nickname = 'ri theirs'";
                $ids[$column][] = $name('202_landing_pages', $column, $page);
            } else {
                $ids[$column][] = null;
            }
        }

        $source = static fn (int $user): int => $name('202_ppc_networks', 'ppc_network_id', "user_id = $user,"
            . " ppc_network_name = 'ri source', ppc_network_time = 0");
        self::$source = $source($user);
        $values = [];
        foreach (['ri ad' => ['ri twice', 'ri twice', 'ri once'], 'ri place' => ['ri twice']] as $label => $texts) {
            $variable = $name('202_ppc_network_variables', 'ppc_variable_id', 'ppc_network_id = ' . self::$source
                . ", name = '$label', parameter = 'ri', placeholder = 'ri', deleted = 0");
            foreach ($texts as $text) {
                $set = "ppc_variable_id = $variable, variable = '$text'";
                $values[] = $name('202_custom_variables', 'custom_variable_id', $set);
            }
        }
        $values[] = $name('202_custom_variables', 'custom_variable_id', "ppc_variable_id = 16000001, variable = 'ri'");
        [$twice, $again, $once, $place, $unnamed] = $values;
        $sets = [];
        foreach ([[$twice, $place], [$again], [$once, $place], [$twice, $again], [$unnamed]] as $n => $held) {
            $sets[] = $n === 0
                ? $name('202_variable_sets2', 'variable_set_id', 'variables = ' . array_shift($held))
                : $sets[0] + $n;
            foreach ($held as $value) {
                self::insert('202_variable_sets2', "variable_set_id = $sets[$n], variables = $value");
            }
            self::$names[] = ['202_variable_sets2', 'variable_set_id', $sets[$n]];
        }
        array_push($sets, 0, 16000001);

        self::removeClicks($user);
        self::insert('202_users_pref', "user_id = $user, user_pref_show = 'all', user_pref_limit = 2");
        self::$campaigns = array_map(static fn (int $of, string $label): int => $name(
            '202_aff_campaigns',
            'aff_campaign_id',
            "user_id = $of, aff_network_id = 0, aff_campaign_name = '$label', aff_campaign_url = '',"
                . " aff_campaign_payout = 0, aff_campaign_time = 0"
        ), [$user, $user, $other], ['ri one', 'ri two', 'ri theirs']);
        $sources = [self::$source, self::$source, $source($other), 'NULL'];
        for ($n = 0; $n < self::NAMED_CLICKS; $n++) {
            // The second id of a name is first clicked after every other.
            $at = self::NAMED_AT + $n + ($n % 7 === 1 ? 200 : 0);
            $set = ["user_id = $user", 'click_id = ' . (9900100 + $n), "click_time = $at"];
            // Seven ids a column, taken in turn.
            foreach ($ids as $column => $seven) {
                $set[] = $column . ' = ' . ($seven[$n % 7] ?? 'NULL');
            }
            $set[] = 'variable_set_id = ' . $sets[intdiv($n, 7) % 7];
            $set[] = 'ppc_network_id = ' . $sources[$n % 4];
            $set[] = 'aff_campaign_id = ' . (self::$campaigns[$n % 4] ?? 0);
            $lead = (int) ($n % 5 === 0);
            $set[] = "ppc_account_id = 0, clicks = 1, click_lead = $lead, leads = $lead, payout = 0";
            // The clicks of one name hold no click-through or cost at all.
            $null = $n % 7 === 3;
            $set[] = 'click_out = ' . ($null || $n % 3 === 0 ? 'NULL' : 1);
            $set[] = 'cost = ' . ($null || $n % 4 === 0 ? 'NULL' : 0.12345 + $n / 100);
            $set[] = 'income = ' . $lead * (1.25 + $n);
            self::insert('202_dataengine', implode(', ', $set));
        }
    }

    /**
     * Seed a deterministic fixture: three clicks for the sentinel user.
     * Totals: clicks=3, click_out=2, leads=2, income=30, cost=6.
     *
     * Each click carries a *different* id for every lookup dimension, and none of those
     * ids exist in the lookup tables. The reports LEFT JOIN those tables, so all three
     * rows collapse into a single "[no X]" group — while there are three distinct
     * foreign keys. That gap is deliberate: it is the shape that made the pagination
     * count disagree with the rows returned (see
     * testFoundRowsMatchesTheRowsActuallyReturned), and it is what real data looks like
     * whenever 202_dataengine references a lookup row that was never written.
     */
    private static function seedFixture(): void
    {
        $uid = self::TEST_USER_ID;
        $t = time();
        self::removeClicks($uid);
        self::$db->query(
            "INSERT INTO 202_users_pref SET user_id = $uid, user_pref_show = 'all', user_pref_limit = 50"
        );

        $rows = [
            // click_id, click_out, leads, click_lead, income, cost
            [9900001, 1, 1, 1, '10.00000', '2.00000'],
            [9900002, 1, 1, 1, '20.00000', '2.00000'],
            [9900003, 0, 0, 0, '0.00000',  '2.00000'],
        ];
        // Dimension ids are unique per row and resolve to nothing.
        $dimBase = 970000;
        foreach ($rows as $i => [$clickId, $clickOut, $leads, $clickLead, $income, $cost]) {
            $d = $dimBase + $i;
            $ok = self::$db->query(
                "INSERT INTO 202_dataengine
                   (user_id, click_id, click_time, ppc_account_id, landing_page_id,
                    keyword_id, text_ad_id, ip_id, country_id, region_id, city_id,
                    isp_id, device_id, browser_id, platform_id, click_referer_site_url_id,
                    click_lead, clicks, click_out, leads, payout, income, cost)
                 VALUES
                   ($uid, $clickId, $t, 0, $d,
                    $d, $d, $d, $d, $d, $d,
                    $d, $d, $d, $d, $d,
                    $clickLead, 1, $clickOut, $leads, 0.00, $income, $cost)"
            );
            if (!$ok) {
                self::markTestSkipped('Could not seed 202_dataengine: ' . self::$db->error);
            }
        }
    }

    /**
     * Establish the session state getReportData/getFilters read, scoped to
     * the sentinel user, before each test.
     */
    protected function setUp(): void
    {
        $_SESSION['user_id'] = self::TEST_USER_ID;
        $_SESSION['user_own_id'] = self::TEST_USER_ID;
        $_SESSION['user_timezone'] = 'UTC';
        $_SESSION['publisher'] = false;
        $_POST = [];
    }

    /** Every single-dimension grouped report type. */
    public static function groupedReportProvider(): array
    {
        return array_map(
            static fn(string $t) => [$t],
            ['keyword', 'textad', 'referer', 'ip', 'country', 'region',
             'city', 'isp', 'landingpage', 'device', 'browser', 'platform']
        );
    }

    /**
     * @dataProvider groupedReportProvider
     */
    public function testGroupedReportAggregatesSeededClicks(string $reportType): void
    {
        $de = new \DataEngine();
        $data = $de->getReportData($reportType, self::$from, self::$to, false);

        self::assertIsArray($data, "$reportType must return an array");
        self::assertNotEmpty($data, "$reportType must return at least the totals row");

        $totals = end($data);
        self::assertArrayHasKey('total_clicks', $totals, "$reportType missing totals row");
        self::assertSame('3', $totals['total_clicks'], "$reportType total clicks");
        self::assertSame('2', $totals['total_click_out'], "$reportType total click-throughs");
        self::assertSame('2', $totals['total_leads'], "$reportType total leads");

        // foundRows (pagination count) must be reachable without error.
        self::assertIsInt($de->foundRows());
    }

    /**
     * The pagination count must equal the number of rows the report actually returns.
     *
     * This is the regression guard for the count/rows mismatch. Reports GROUP BY the
     * joined name (region_name, text_ad_name, …), but the count used to run a separate
     * COUNT(DISTINCT <foreign key>) against 202_dataengine with none of the report's
     * joins. The fixture seeds three distinct, unresolvable dimension ids per report, so
     * the old count returned 3 where the report returns a single "[no X]" group — an
     * inflated totalRows that advertised a trailing page rendering zero rows.
     *
     * The limit is well above the group count here, so every group is on page one and
     * foundRows is directly comparable to the rows returned.
     *
     * @dataProvider groupedReportProvider
     */
    public function testFoundRowsMatchesTheRowsActuallyReturned(string $reportType): void
    {
        $de = new \DataEngine();
        $data = $de->getReportData($reportType, self::$from, self::$to, false);

        self::assertIsArray($data);
        self::assertNotEmpty($data);

        // The engine appends a trailing "Totals for report" row that is not a group.
        $dataRows = count($data) - 1;

        self::assertSame(
            $dataRows,
            $de->foundRows(),
            "$reportType: pagination count ({$de->foundRows()}) must equal the $dataRows row(s) returned"
        );
    }

    /**
     * The three seeded clicks share no lookup rows, so each report must collapse them
     * into exactly one group. Pins the fixture's intent, so a future edit that makes the
     * ids resolvable cannot quietly neuter the guard above.
     *
     * @dataProvider groupedReportProvider
     */
    public function testUnresolvableDimensionIdsCollapseIntoASingleGroup(string $reportType): void
    {
        $de = new \DataEngine();
        $data = $de->getReportData($reportType, self::$from, self::$to, false);

        self::assertCount(
            2,
            $data,
            "$reportType must return one group plus the totals row for three unresolvable ids"
        );
        self::assertSame(1, $de->foundRows(), "$reportType must count exactly one group");
    }

    /**
     * The engine sums the clicks by id and reads the names of the sums. What
     * it answers, page by page and past the last, is what the same grouping
     * answers over the clicks with their names joined to each.
     *
     * @dataProvider groupedReportProvider
     */
    public function testEachReportAnswersWhatItsNamedClicksDo(string $reportType): void
    {
        $_SESSION['user_id'] = $_SESSION['user_own_id'] = self::NAMED_USER_ID;
        unset($_SESSION['publisher']);
        $_SESSION['ipv6'] = true;
        $definition = GroupedReportRegistry::definition($reportType, 'inet6_ntoa');
        $perClick = 'SELECT ' . $definition->labelSelect . ',' . MetricsSql::GROUPED_SELECT
            . ' FROM 202_dataengine AS 2st ' . $definition->joins
            . ' WHERE 2st.user_id = ' . self::NAMED_USER_ID . ' AND 2st.click_time < ' . (self::NAMED_AT + 3600)
            . ' GROUP BY ' . $definition->groupBy;
        $engine = new \DataEngine();
        $sorts = ['', 'sort_breakdown_epc asc', 'sort_breakdown_su_ratio desc', 'sort_breakdown_time_order desc'];
        foreach ($sorts as $order) {
            $result = self::$db->query($perClick . $engine->sortOrder($order) . ', ' . $definition->groupBy);
            self::assertNotFalse($result, self::$db->error);
            $expected = array_map(
                static fn (array $row): array => $engine->htmlFormat($row, false),
                $result->fetch_all(MYSQLI_ASSOC)
            );
            self::assertCount(4, $expected, 'the name of two ids, two more, and the clicks that name nothing');
            for ($page = 0; $page < 3; $page++) {
                $_POST = ['offset' => (string) $page, 'order' => $order];
                $rows = $engine->getReportData($reportType, self::NAMED_AT, self::NAMED_AT + 3600, false);
                array_pop($rows);
                self::assertSame(array_slice($expected, $page * 2, 2), $rows, "page $page by '$order'");
                self::assertSame(4, $engine->foundRows(), "the names there are, on page $page by '$order'");
            }
        }
    }

    /**
     * The reports that can have as many rows as clicks.
     *
     * @testWith ["keyword"]
     *           ["referer"]
     *           ["ip"]
     */
    public function testAReportReadsNamesForItsIdsNotForEachClick(string $reportType): void
    {
        $_SESSION['user_id'] = $_SESSION['user_own_id'] = self::NAMED_USER_ID;
        unset($_SESSION['publisher']);
        $lookups = static function (): int {
            $row = self::$db->query("SHOW SESSION STATUS LIKE 'Handler_read_key'")->fetch_assoc();

            return (int) $row['Value'];
        };
        $before = $lookups();
        (new \DataEngine())->getReportData($reportType, self::NAMED_AT, self::NAMED_AT + 3600, false);
        self::assertLessThan(self::NAMED_CLICKS, $lookups() - $before);
    }

    /** The clicks are summed by variable set, and the sets by value: each value answers what its clicks do. */
    public function testAVariablesValueAnswersWhatItsClicksDo(): void
    {
        $_SESSION['user_id'] = $_SESSION['user_own_id'] = self::NAMED_USER_ID;
        unset($_SESSION['publisher']);
        $engine = new \DataEngine();
        $result = self::$db->query('SELECT v.ppc_variable_id, v.variable, ' . MetricsSql::GROUPED_SELECT
            . ' FROM 202_dataengine AS 2st JOIN 202_variable_sets2 AS s ON s.variable_set_id = 2st.variable_set_id'
            . ' JOIN 202_custom_variables AS v ON v.custom_variable_id = s.variables'
            . ' WHERE 2st.user_id = ' . self::NAMED_USER_ID . ' AND 2st.ppc_network_id = ' . self::$source
            . ' GROUP BY v.ppc_variable_id, v.variable ORDER BY v.ppc_variable_id, v.variable');
        self::assertNotFalse($result, self::$db->error);
        $expected = $figures = [];
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            $value = $row['ppc_variable_id'] . ' ' . $row['variable'];
            unset($row['ppc_variable_id'], $row['variable']);
            $expected[$value] = $engine->htmlFormat($row, false);
        }
        self::assertCount(4, $expected, 'two values of one variable, one of another, one of a variable not there');
        foreach (self::variables($engine) as $id => $variable) {
            foreach ($variable['values'] as $row) {
                $value = $id . ' ' . $row['variable_value'];
                $figures[$value] = array_intersect_key($row, $expected[$value] ?? []);
            }
        }
        ksort($expected);
        ksort($figures);
        self::assertSame($expected, $figures);
    }

    /** The report is planned by how many clicks share the variable sets there are: either plan answers the same. */
    public function testWithManyVariableSetsAValueIsReadOnceNotForEachClick(): void
    {
        $_SESSION['user_id'] = $_SESSION['user_own_id'] = self::NAMED_USER_ID;
        unset($_SESSION['publisher']);
        $few = self::variables(new \DataEngine());
        $rows = static fn (int $first, int $last, string $row): string => implode(', ', array_map(
            static fn (int $id): string => sprintf($row, $id),
            range($first, $last)
        ));
        $query = static function (string $sql): void {
            self::assertTrue(self::$db->query($sql), self::$db->error);
        };
        $reads = static fn (): int => (int) self::$db->query("SHOW SESSION STATUS LIKE 'Handler_read_key'")
            ->fetch_row()[1];
        $sets = 'INSERT INTO 202_variable_sets2 (variable_set_id, variables) VALUES ';
        $ours = 'BETWEEN 17000001 AND 17010002';
        $later = self::NAMED_AT + 86400;
        try {
            $query($sets . $rows(17000001, 17010001, '(%d, 0)'));
            self::assertSame($few, self::variables(new \DataEngine()));

            // Three clicks for each of those rows, all with the same twelve values.
            $query('INSERT INTO 202_custom_variables (custom_variable_id, ppc_variable_id, variable) VALUES '
                . $rows(17000001, 17000012, "(%1\$d, 16000001, 'ri %1\$d')"));
            $query('INSERT INTO 202_dataengine (user_id, click_id, click_time, ppc_network_id, ppc_account_id,'
                . ' landing_page_id, variable_set_id, clicks, click_out, leads, payout, income, cost)'
                . ' SELECT ' . self::NAMED_USER_ID . ", variable_set_id * 3 + n, $later, " . self::$source
                . ', 0, 0, 17010002, 1, 1, 0, 0, 0, 0.1 FROM 202_variable_sets2,'
                . " (SELECT 0 AS n UNION SELECT 1 UNION SELECT 2) AS three WHERE variable_set_id $ours");
            $query($sets . $rows(17000001, 17000012, '(17010002, %d)'));
            $before = $reads();
            $values = self::variables(new \DataEngine(), $later)[16000001]['values'];
            self::assertLessThan(2 * 30003, $reads() - $before);
            self::assertSame(array_fill(0, 12, 30003), array_map(
                static fn (array $row): int => (int) str_replace(',', '', $row['clicks']),
                $values
            ));
        } finally {
            self::$db->query('DELETE FROM 202_dataengine WHERE user_id = ' . self::NAMED_USER_ID
                . " AND click_time = $later");
            self::$db->query("DELETE FROM 202_variable_sets2 WHERE variable_set_id $ours");
            self::$db->query("DELETE FROM 202_custom_variables WHERE custom_variable_id $ours");
        }
    }

    /** Each statement of the chart reads the whole window, so its campaigns' lines share one. */
    public function testAChartReadsItsCampaignsTogetherAndDrawsEachAsAlone(): void
    {
        $_SESSION['user_id'] = $_SESSION['user_own_id'] = self::NAMED_USER_ID;
        unset($_SESSION['publisher']);
        $chart = static fn (array $lines): array => (new \DataEngine())->getChart(
            self::NAMED_AT,
            self::NAMED_AT + 3600,
            $lines,
            'hours',
            'M d h:iA',
            [new \DateTime('@' . self::NAMED_AT), new \DateTime('@' . (self::NAMED_AT + 3600))]
        )['series'];
        $lines = $alone = [];
        foreach ([0, ...self::$campaigns, 16000001] as $campaign) {
            foreach (['clicks', 'payout', 'net', 'nosuch'] as $figure) {
                $lines[] = ['campaign_id' => (string) $campaign, 'value_type' => $figure];
            }
        }
        foreach (array_chunk($lines, 4) as $campaign) {
            array_push($alone, ...$chart($campaign));
        }
        $selects = static fn (): int => (int) self::$db->query("SHOW SESSION STATUS LIKE 'Com_select'")
            ->fetch_row()[1];
        $start = $selects();
        $chart([$lines[0], $lines[4]]);
        $one = $selects() - $start;
        $drawn = $chart($lines);
        self::assertSame($start + 2 * $one, $selects(), 'four campaigns take the statements one does');
        self::assertSame($alone, $drawn);
        self::assertSame(['Clicks (all)', ['84', '0']], array_values($drawn[0]));
        self::assertSame(['Clicks (ri two)', ['21', '0']], array_values($drawn[8]));
        self::assertSame(['Nosuch (ri two)', ['0', '0']], array_values($drawn[11]));
        self::assertSame(['Clicks (all)', ['0', '0']], array_values($drawn[16]), 'a campaign with no clicks');
    }

    /** @return array<int, array<int|string, mixed>> the custom variables report's variables, by id */
    private static function variables(\DataEngine $engine, int $from = self::NAMED_AT): array
    {
        $report = $engine->getReportData('variable', $from, $from + 3600, false);
        $sources = array_filter(array_column($report, 'variables'));
        self::assertCount(1, $sources, 'the account\'s own source, and not the other account\'s');

        return $sources[0];
    }

    /** @dataProvider groupedReportProvider */
    public function testADownloadIsEveryPageInOneFile(string $reportType): void
    {
        $_SESSION['user_id'] = $_SESSION['user_own_id'] = self::NAMED_USER_ID;
        unset($_SESSION['publisher']);
        $_SESSION['ipv6'] = true;
        $engine = new \DataEngine();
        $paged = [];
        foreach (['0', '1'] as $page) {
            $_POST = ['offset' => $page];
            $rows = $engine->getReportData($reportType, self::NAMED_AT, self::NAMED_AT + 3600, false);
            array_pop($rows);
            array_push($paged, ...$rows);
        }
        $_POST = [];
        $write = static function (iterable $rows) use ($reportType): string {
            ob_start();
            (new \DisplayData())->downloadReport($reportType, $rows);

            return (string) ob_get_clean();
        };
        $engine->setDownload();
        $file = $write($engine->getReportData($reportType, self::NAMED_AT, self::NAMED_AT + 3600, false));
        self::assertSame($write($paged), $file);
        self::assertSame(5, substr_count($file, "\n"), 'a heading and a line for each name');
    }

    public function testADownloadHoldsOneFormattedRowAtATime(): void
    {
        $_SESSION['user_id'] = $_SESSION['user_own_id'] = self::NAMED_USER_ID;
        unset($_SESSION['publisher']);
        $at = self::NAMED_AT + 86400;
        $many = 3000;
        self::$db->query("DELETE FROM 202_keywords WHERE keyword LIKE 'ri of many %'");
        $names = implode(', ', array_map(static fn (int $n): string => "('ri of many $n')", range(1, $many)));
        self::assertTrue(self::$db->query("INSERT INTO 202_keywords (keyword) VALUES $names"), self::$db->error);
        try {
            self::assertTrue(self::$db->query(
                'INSERT INTO 202_dataengine (user_id, click_id, click_time, ppc_account_id, landing_page_id,'
                . ' keyword_id, clicks, click_out, leads, payout, income, cost)'
                . ' SELECT ' . self::NAMED_USER_ID . ", 9910000 + keyword_id, $at, 0, 0,"
                . " keyword_id, 1, 0, 0, 0, 0, 0 FROM 202_keywords WHERE keyword LIKE 'ri of many %'"
            ), self::$db->error);
            unset($names);

            $lines = 0;
            memory_reset_peak_usage();
            $before = memory_get_usage();
            ob_start(static function (string $written) use (&$lines): string {
                $lines += substr_count($written, "\n");

                return '';
            }, 4096);
            $engine = new \DataEngine();
            $engine->setDownload();
            (new \DisplayData())->downloadReport('keyword', $engine->getReportData('keyword', $at, $at, false));
            ob_end_clean();
            // The server's answer is held, some 150 bytes a row; a formatted row is 3 KB.
            self::assertLessThan(2 * 1024 * 1024, memory_get_peak_usage() - $before);
            self::assertSame($many + 1, $lines);
        } finally {
            self::$db->query("DELETE FROM 202_keywords WHERE keyword LIKE 'ri of many %'");
            self::$db->query('DELETE FROM 202_dataengine WHERE user_id = ' . self::NAMED_USER_ID
                . " AND click_time = $at");
        }
    }

    public function testTimeBreakdownReportsExecute(): void
    {
        foreach (['breakdown', 'hourly', 'weekly'] as $reportType) {
            $de = new \DataEngine();
            $data = $de->getReportData($reportType, self::$from, self::$to, false);
            self::assertNotEmpty($data, "$reportType returned no rows");
            $totals = end($data);
            self::assertSame('3', $totals['total_clicks'], "$reportType total clicks");
        }
    }

    public function testLandingPageOverviewExecutes(): void
    {
        $de = new \DataEngine();
        $data = $de->getReportData('LpOverview', self::$from, self::$to, false);
        $totals = end($data);
        self::assertSame('3', $totals['total_clicks']);
        self::assertSame('2', $totals['total_leads']);
    }

    /**
     * Locks the divide-by-zero-guarded metric math end-to-end: with income 30
     * over 2 leads the totals payout is income/leads = $15.00 (not the legacy
     * order-dependent running average), and cost 6 over 3 clicks is $2.00 CPC.
     */
    public function testTotalsMetricsAreArithmeticallyCorrect(): void
    {
        $de = new \DataEngine();
        $data = $de->getReportData('country', self::$from, self::$to, false);
        $totals = end($data);

        self::assertStringContainsString('30', $totals['total_income'], 'income sum');
        self::assertStringContainsString('6', $totals['total_cost'], 'cost sum');
        self::assertStringContainsString('15', $totals['total_payout'], 'payout = income/leads');
        self::assertStringContainsString('67', $totals['total_ctr'], 'ctr = click_out/clicks');
    }

    public function testPaginationCountsMergedLabelsWithoutRescanningANormalPage(): void
    {
        $uid = self::TEST_USER_ID;
        self::assertTrue(self::$db->query(
            "INSERT INTO 202_browsers(browser_id, browser_name) VALUES"
                . " (970000, 'Shared browser'), (970001, 'Shared browser')"
        ));
        try {
            self::assertTrue(self::$db->query("UPDATE 202_users_pref SET user_pref_limit=1 WHERE user_id=$uid"));
            $engine = new \DataEngine();
            $engine->htmlFormat([], false); // Read the currency before measuring report SELECTs.
            $before = self::$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch_row()[1];
            $first = $engine->getReportData('browser', self::$from, self::$to, false);
            $after = self::$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch_row()[1];
            self::assertSame(2, (int) $after - (int) $before, 'one preferences read and one grouped report read');
            self::assertSame(2, $engine->foundRows(), 'duplicate names merge, missing IDs form their own group');
            self::assertSame('Shared browser', $first[0]['browser_name']);
            self::assertSame('2', $first[0]['clicks']);
            self::assertArrayNotHasKey('report_group_count', $first[0]);
            $_POST['offset'] = 1;
            $second = $engine->getReportData('browser', self::$from, self::$to, false);
            self::assertSame(2, $engine->foundRows());
            self::assertSame('1', $second[0]['clicks']);
            $_POST['offset'] = 2;
            self::assertCount(1, $engine->getReportData('browser', self::$from, self::$to, false));
            self::assertSame(2, $engine->foundRows(), 'an out-of-range page keeps the actual group count');
        } finally {
            self::$db->query('DELETE FROM 202_browsers WHERE browser_id IN (970000,970001)');
            self::$db->query("UPDATE 202_users_pref SET user_pref_limit=50 WHERE user_id=$uid");
            $_POST = [];
        }
    }
}
