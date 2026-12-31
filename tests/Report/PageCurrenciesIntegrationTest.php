<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Tests\Support\ScratchDir;

/**
 * The report pages, their downloads and the chart never add amounts of two
 * currencies: each run as the web server runs it
 * (tests/Auth/fixtures/session-user-runner.php) for CurrencySplitFixture's
 * two accounts. Every figure below is that fixture's, worked by hand there.
 *
 * @group integration
 */
final class PageCurrenciesIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use CurrencySplitFixture;

    /** Every grouped Analyze download, one line a value and currency. */
    private const array DOWNLOADS = ['keywords', 'text_ads', 'referers', 'ips', 'countries', 'regions', 'cities', 'isps',
        'landing_pages', 'device', 'browser', 'platform'];

    /** What the EUR account's window holds: clicks and income by the Currency cell. */
    private const array WHOLE = ['EUR' => [8, 45.0], 'USD' => [0, 36.0], 'GBP' => [0, 3.0], 'not recorded' => [0, 4.0]];

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any page ran.'
                . ' tests/run-integration-suites.sh writes one.');
        }
        if (!self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = array_column($found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [], 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        (new DataSeeder(self::$db))->seed();
        self::$sessions = sys_get_temp_dir() . '/p202-session-split-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
        self::q("SET SESSION sql_mode=''");
        self::cleanUp();
        self::seedCurrencies();
        self::seedPages();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            if (self::$versions !== null) {
                self::q('DELETE FROM 202_version');
                foreach (self::$versions as $version) {
                    self::row('202_version', ['version' => $version]);
                }
            }
            self::$db->close();
            self::$db = null;
        }
        ScratchDir::remove(self::$sessions);
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    /** What the pages need beside the clicks: a role, a licence answer, the window, a rotator and a custom variable. */
    private static function seedPages(): void
    {
        foreach ([self::EURO, self::PLAIN] as $user) {
            self::q("UPDATE 202_users SET user_timezone = 'UTC', p202_customer_api_key = 'split-pages-runner' WHERE user_id = $user");
            self::q("UPDATE 202_users_pref SET user_pref_time_predefined = '', user_pref_time_from = " . self::FROM
                . ', user_pref_time_to = ' . self::TO . ", user_cpc_or_cpv = 'cpc' WHERE user_id = $user");
            self::row('202_user_role', ['user_id' => $user, 'role_id' => 2]);
            self::row('202_charts', ['user_id' => $user, 'chart_time_range' => 'days', 'data' => serialize([
                ['campaign_id' => '0', 'value_type' => 'income'], ['campaign_id' => '0', 'value_type' => 'net'],
                ['campaign_id' => '0', 'value_type' => 'clicks'],
            ])]);
            self::row('202_rotators', ['id' => $user, 'user_id' => $user, 'name' => "Rotator $user", 'public_id' => $user, 'default_url' => 'https://x.example']);
        }
        self::q("INSERT INTO 202_licence_answers (key_sha256, valid_yes, valid_at) VALUES (SHA2('split-pages-runner', 256), 1, UNIX_TIMESTAMP() - 3600)");
        // Alpha's four clicks went through the rotator's default and carried a variable.
        foreach ([1, 2, 3, 7] as $n) {
            self::row('202_clicks_rotator', ['click_id' => self::FIRST + $n, 'rotator_id' => self::EURO, 'rule_id' => 0, 'rule_redirect_id' => 0]);
        }
        self::row('202_ppc_network_variables', ['ppc_variable_id' => self::EURO, 'ppc_network_id' => self::EURO, 'name' => 'ad', 'parameter' => 'ad', 'placeholder' => '{ad}']);
        self::row('202_custom_variables', ['custom_variable_id' => self::EURO, 'ppc_variable_id' => self::EURO, 'variable' => 'blue']);
        self::row('202_variable_sets2', ['variable_set_id' => self::EURO, 'variables' => (string) self::EURO]);
        self::q('UPDATE 202_dataengine SET variable_set_id = ' . self::EURO . ' WHERE click_id IN (' . (self::FIRST + 1) . ', '
            . (self::FIRST + 2) . ', ' . (self::FIRST + 3) . ', ' . (self::FIRST + 7) . ')');
    }

    private static function cleanUp(): void
    {
        foreach (['202_user_role', '202_charts', '202_rotators'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::EURO . ', ' . self::PLAIN . ')');
        }
        self::clearCurrencies();
        self::q('DELETE FROM 202_clicks_rotator WHERE rotator_id = ' . self::EURO);
        self::q('DELETE FROM 202_ppc_network_variables WHERE ppc_variable_id = ' . self::EURO);
        self::q('DELETE FROM 202_custom_variables WHERE custom_variable_id = ' . self::EURO);
        self::q('DELETE FROM 202_variable_sets2 WHERE variable_set_id = ' . self::EURO);
        self::q("DELETE FROM 202_licence_answers WHERE key_sha256 = SHA2('split-pages-runner', 256)");
    }

    /** @param array<string, string> $env */
    private static function request(int $user, string $page, array $env = []): string
    {
        $env += ['P202_SU_USER' => (string) $user, 'P202_SU_SESSION_DIR' => self::$sessions, 'P202_SU_AJAX' => '1'];
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__) . '/Auth/fixtures/session-user-runner.php', $page],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env + getenv()
        );
        self::assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not start the request:\n$stdout$stderr");
        $at = strrpos($stdout, "\n@@RESULT ");
        self::assertNotFalse($at, "the request left no result line:\n$stdout$stderr");
        $result = json_decode(substr($stdout, $at + strlen("\n@@RESULT ")), true, 8, JSON_THROW_ON_ERROR);
        self::assertNull($result['uncaught'] ?? null, "$page: $stdout$stderr");
        self::assertStringNotContainsString('Warning', $stderr, $page);

        return substr($stdout, 0, $at);
    }

    private static function text(string $html): string
    {
        $html = preg_replace('~</?(?:td|th|div|p|tr)\b[^>]*>~', ' ', $html);

        return (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5));
    }

    /** A table's rows as cell texts, under their headings, from the table whose heading row holds $needs. @return list<list<string>> */
    private static function rows(string $html): array
    {
        preg_match_all('~<tr[^>]*>(.*?)</tr>~s', $html, $trs);

        return array_map(static function (string $tr): array {
            preg_match_all('~<t[dh][^>]*>(.*?)</t[dh]>~s', $tr, $cells);

            return array_map(static fn (string $c): string => trim(self::text($c)), $cells[1]);
        }, $trs[1]);
    }

    /** @param list<list<string>> $rows @return list<list<string>> the rows whose first cell holds $label */
    private static function named(array $rows, string $label): array
    {
        return array_values(array_filter($rows, static fn (array $r): bool => str_contains($r[0] ?? '', $label)));
    }

    /**
     * A download's clicks and income by its Currency cell, and that no line
     * names a profit where the value earned in two currencies.
     *
     * @return array<string, array{int, float}>
     */
    private static function byCurrency(string $tsv, string $page, string $own = 'EUR'): array
    {
        $lines = array_map(static fn (string $l): array => explode("\t", $l), array_values(array_filter(explode("\n", $tsv))));
        $head = null;
        $sums = [];
        foreach ($lines as $cells) {
            if ($head === null) {
                $head = in_array('Income', $cells, true) ? array_flip($cells) : null;
                continue;
            }
            $currency = $cells[$head['Currency']] ?? '';
            self::assertNotSame('', $currency, "$page: every line names its currency: " . implode('|', $cells));
            $number = static fn (string $v): float => (float) preg_replace('/[^0-9.\-]/', '', $v);
            $sums[$currency][0] = ($sums[$currency][0] ?? 0) + (int) $number($cells[$head['Clicks']]);
            $sums[$currency][1] = ($sums[$currency][1] ?? 0) + $number($cells[$head['Income']]);
            if ($currency !== $own) {
                self::assertSame('', $cells[$head['Net']], "$page: income in another currency is no profit");
            }
        }
        self::assertNotNull($head, "$page has no heading row: $tsv");

        return $sums;
    }

    /** @param array<string, array{int, float}> $expected @param array<string, array{int, float}> $actual */
    private static function assertSums(array $expected, array $actual, string $page): void
    {
        ksort($expected);
        ksort($actual);
        self::assertEqualsWithDelta($expected, $actual, 1e-9, $page);
    }

    public function testEveryAnalyzeDownloadHasALineForEachCurrencyAndCountsAClickOnce(): void
    {
        foreach (self::DOWNLOADS as $name) {
            $page = "tracking202/analyze/{$name}_download.php";
            self::assertSums(self::WHOLE, self::byCurrency(self::request(self::EURO, $page), $page), $page);
            self::assertSums(['USD' => [2, 12.5]], self::byCurrency(self::request(self::PLAIN, $page), $page, 'USD'), "$page of the account with one currency");
        }
        $page = 'tracking202/analyze/publishers_download.php';
        self::assertSums(self::WHOLE, self::byCurrency(self::request(self::EURO, $page), $page), $page);
        $page = 'tracking202/analyze/variables_download.php';
        // Alpha's clicks on three lines: the source's, its variable's and the value's.
        $alpha = ['EUR' => [12, 45.0], 'USD' => [0, 81.0], 'GBP' => [0, 9.0], 'not recorded' => [0, 12.0]];
        self::assertSums($alpha, self::byCurrency(self::request(self::EURO, $page), $page), $page);
    }

    public function testTheOverviewsTablesTotalEachCurrencyOnARowOfItsOwn(): void
    {
        $rows = self::rows(self::request(self::EURO, 'tracking202/ajax/account_overview.php'));
        [$alpha, $beta, $gamma] = [self::named($rows, 'Alpha'), self::named($rows, 'Beta'), self::named($rows, 'Gamma')];
        // Clicks, click throughs, CTR, leads, S/U, payout, EPC, CPC, income, cost, net, ROI.
        self::assertSame(['4', '4', '100%', '4', '100%', '–', '–', '€1.00'], array_slice($alpha[0], 1, 8));
        self::assertSame(['€15.00 GBP 3.00 USD 27.00 4.00 (no currency recorded)', '(€4.00)', '–', '–'], array_slice($alpha[0], 9));
        self::assertSame(['€0.00 USD 0.00', '(€2.00)', '(€2.00)', '-100%'], array_slice($beta[0], 9), 'a refunded sale leaves nothing unconverted');
        self::assertSame(['€30.00 USD 9.00', '(€2.00)', '–', '–'], array_slice($gamma[0], 9));

        $totals = array_values(array_filter(self::named($rows, 'Totals for report'), static fn (array $r): bool => count($r) === 13));
        $labels = array_values(array_unique(array_column($totals, 0)));
        self::assertSame(['Totals for report', 'Totals for report in GBP', 'Totals for report in USD', 'Totals for report, no currency recorded'], $labels);
        self::assertSame(['8', '€45.00', '(€8.00)', '–'], [$totals[0][1], $totals[0][9], $totals[0][10], $totals[0][11]]);
        self::assertSame(['', 'GBP 3.00', '', ''], [$totals[1][1], $totals[1][9], $totals[1][10], $totals[1][11]]);
        self::assertSame('USD 36.00', $totals[2][9]);

        $plain = self::request(self::PLAIN, 'tracking202/ajax/account_overview.php');
        self::assertStringNotContainsString('Totals for report in', $plain);
        self::assertStringNotContainsString('Not all revenue', $plain);
        self::assertStringContainsString('$10.50', $plain, 'net, as ever: 12.50 less 2 clicks at 1.00');
    }

    /** @return iterable<string, array{string}> */
    public static function timedPages(): iterable
    {
        foreach (['sort_breakdown', 'sort_hourly', 'sort_weekly'] as $page) {
            yield $page => ["tracking202/ajax/$page.php"];
        }
    }

    /** @dataProvider timedPages */
    public function testTheTimedReportsAddNoCurrencyToAnother(string $page): void
    {
        $rows = self::rows(self::request(self::EURO, $page));
        $totals = self::named($rows, 'Totals for report');
        self::assertSame(['€45.00', 'GBP 3.00', 'USD 36.00', '4.00 (no currency recorded)'], array_column($totals, 9), $page);
        self::assertSame(['–', '–'], array_slice($totals[0], 11));
        foreach ($rows as $row) {
            if (count($row) === 13 && $row[1] !== '' && str_contains($row[9], 'USD') && !str_contains($row[9], 'USD 0.00')) {
                self::assertSame(['–', '–'], array_slice($row, 11), "$page: no profit beside income in another currency: $row[0]");
            }
        }
    }

    public function testTheChartDrawsEachCurrencyAsALineOfItsOwn(): void
    {
        $answer = json_decode(self::request(self::EURO, 'tracking202/ajax/charts.php', [
            'P202_SU_POST' => '{"chart_time_range":"days","token":"SESSION"}',
        ]), true, 32, JSON_THROW_ON_ERROR);
        $series = array_column($answer['json']['series'], 'data', 'name');
        self::assertSame(['Income (all)', 'Income in GBP (all)', 'Income in USD (all)', 'Income with no currency recorded (all)', 'Net (all)', 'Clicks (all)'], array_keys($series));
        self::assertEqualsWithDelta([45.0, 3.0, 36.0, 4.0], [array_sum($series['Income (all)']), array_sum($series['Income in GBP (all)']),
            array_sum($series['Income in USD (all)']), array_sum($series['Income with no currency recorded (all)'])], 1e-9);
        self::assertEqualsWithDelta(8, array_sum($series['Clicks (all)']), 1e-9);
        // Day 1 earned EUR 10 at a cost of 1; day 2 earned in three currencies, so its net is a gap.
        self::assertEqualsWithDelta(9.0, $series['Net (all)'][0], 1e-9);
        self::assertNull($series['Net (all)'][1]);
        self::assertStringStartsWith('Money lines are in EUR. Not in them, and unconverted: GBP 3.00; USD ', $answer['subtitle']);

        $plain = json_decode(self::request(self::PLAIN, 'tracking202/ajax/charts.php', [
            'P202_SU_POST' => '{"chart_time_range":"days","token":"SESSION"}',
        ]), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['Income (all)', 'Net (all)', 'Clicks (all)'], array_column($plain['json']['series'], 'name'));
        self::assertSame('', $plain['subtitle']);
    }

    /** @return iterable<string, array{int}> */
    public static function groupings(): iterable
    {
        require_once dirname(__DIR__, 2) . '/202-config/ReportBasicForm.class.php';
        yield 'campaign, summed first' => [\ReportBasicForm::DETAIL_LEVEL_CAMPAIGN];
        yield 'keyword, over the clicks' => [\ReportBasicForm::DETAIL_LEVEL_KEYWORD];
        yield 'transaction, over the ledger' => [\ReportBasicForm::DETAIL_LEVEL_TRANSACTIONS];
        yield 'goal and source, over the ledger' => [\ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE];
        yield 'match method, over the ledger' => [\ReportBasicForm::DETAIL_LEVEL_MATCH_METHOD];
    }

    /** @dataProvider groupings */
    public function testGroupOverviewAndItsDownloadSplitTheSameWay(int $level): void
    {
        self::q("UPDATE 202_users_pref SET user_pref_group_1 = $level, user_pref_group_2 = 0, user_pref_group_3 = 0, user_pref_group_4 = 0"
            . ' WHERE user_id IN (' . self::EURO . ', ' . self::PLAIN . ')');
        $rows = self::rows(self::request(self::EURO, 'tracking202/ajax/group_overview.php'));
        $totals = self::named($rows, 'Totals for report');
        self::assertSame(['€45.00', 'GBP 3.00', 'USD 36.00', '4.00 (no currency recorded)'], array_column($totals, 9));
        self::assertSame(['8', '7', '–', '–', '€8.00', '–', '–'], [$totals[0][1], $totals[0][4], $totals[0][6], $totals[0][7],
            $totals[0][10], $totals[0][11], $totals[0][12]]);

        $page = 'tracking202/overview/group_overview_download.php';
        self::assertSums(self::WHOLE, self::byCurrency(self::request(self::EURO, $page), $page), $page);

        $plain = self::request(self::PLAIN, $page);
        self::assertStringNotContainsString("\tCurrency\t", $plain, 'an account with one currency keeps the file it had');
        self::assertStringContainsString("\t\$12.50\t", $plain);
    }

    public function testTheRotatorBreakdownSplitsItsIncome(): void
    {
        $rows = self::rows(self::request(self::EURO, 'tracking202/ajax/sort_rotator.php'));
        $rotator = self::named($rows, 'Rotator ' . self::EURO)[0];
        // Clicks, leads, S/U, payout, EPC, CPC, income, cost, net, ROI.
        self::assertSame(['4', '4', '100%', '–', '–', '€1.00', '€15.00 GBP 3.00 USD 27.00 4.00 (no currency recorded)', '(€4.00)', '–', '–'], array_slice($rotator, 1));
        self::assertSame(['€15.00', 'GBP 3.00', 'USD 27.00', '4.00 (no currency recorded)'], array_column(self::named($rows, 'Totals for report'), 7));
    }

    /**
     * An account that counts in euros and nothing else sees them as euros:
     * these two pages wrote every account's money as dollars.
     */
    public function testAnAccountWithOneCurrencySeesItsOwnSymbol(): void
    {
        $user = self::PLAIN;
        self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR', user_pref_group_1 = 4, user_pref_group_2 = 0, user_pref_group_3 = 0, user_pref_group_4 = 0 WHERE user_id = $user");
        self::q("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE user_id = $user");
        self::row('202_clicks_rotator', ['click_id' => self::FIRST + 20, 'rotator_id' => $user, 'rule_id' => 0, 'rule_redirect_id' => 0]);
        try {
            foreach (['cpc' => ['€1.00', '€12.50', '(€1.00)', '€11.50'], 'cpv' => ['€1.00000', '€12.50000', '(€1.00000)', '€11.50000']] as $pays => $money) {
                self::q("UPDATE 202_users_pref SET user_cpc_or_cpv = '$pays' WHERE user_id = $user");
                $rows = self::rows(self::request($user, 'tracking202/ajax/sort_rotator.php'));
                self::assertSame(['€12.50', '€12.50', ...$money], array_slice(self::named($rows, "Rotator $user")[0], 4, 6), $pays);
            }
            $rows = self::rows(self::request($user, 'tracking202/ajax/group_overview.php'));
            self::assertSame(['€6.25', '€1.00', '€12.50', '€2.00', '€10.50'], array_slice(self::named($rows, 'Totals for report')[0], 7, 5));
            $file = self::request($user, 'tracking202/overview/group_overview_download.php');
            self::assertStringContainsString("\t€12.50\t", $file);
            self::assertStringNotContainsString('$', $file);
            self::assertStringNotContainsString("\tCurrency\t", $file);
        } finally {
            self::q('DELETE FROM 202_clicks_rotator WHERE rotator_id = ' . $user);
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD', user_cpc_or_cpv = 'cpc' WHERE user_id = $user");
            self::q("UPDATE 202_conversion_logs SET currency = 'USD' WHERE user_id = $user");
        }
    }

    /** A page of the attribution report is its first groups by revenue in one currency, and says which. */
    public function testACutAttributionPageNamesTheCurrencyItsGroupsAreOrderedBy(): void
    {
        [$user, $first] = [self::PLAIN, self::FIRST + 60];
        $more = range(0, 26);
        try {
            self::row('202_attribution_models', ['user_id' => $user, 'model_name' => 'Last touch', 'model_slug' => 'last-touch', 'model_type' => 'last_touch',
                'weighting_config' => '{}', 'status' => 'active', 'is_default' => 1, 'created_at' => 1, 'updated_at' => 1]);
            foreach ($more as $i) {
                self::row('202_aff_campaigns', ['aff_campaign_id' => $user * 100 + $i, 'user_id' => $user, 'aff_network_id' => 0, 'aff_campaign_name' => "More $i",
                    'aff_campaign_url' => 'https://x.example', 'aff_campaign_payout' => 1, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 0]);
                self::visit($user, $first + $i, $user * 100 + $i, self::FROM + 100);
            }
            $page = self::text(self::request($user, '202-account/attribution.php', ['P202_SU_AJAX' => '', 'P202_SU_GET' => (string) json_encode(
                ['view' => 'report', 'limit' => '25', 'range' => 'custom', 'from' => gmdate('Y-m-d', self::FROM), 'to' => gmdate('Y-m-d', self::TO)])]));
            self::assertStringContainsString('The 25 groups with the most attributed revenue in USD, of 29.', $page);
        } finally {
            foreach (['202_clicks', '202_clicks_record', '202_clicks_spy', '202_dataengine'] as $table) {
                self::q("DELETE FROM $table WHERE click_id BETWEEN $first AND " . ($first + 26));
            }
            self::q("DELETE FROM 202_attribution_models WHERE user_id = $user");
            self::q('DELETE FROM 202_aff_campaigns WHERE aff_campaign_id BETWEEN ' . $user * 100 . ' AND ' . ($user * 100 + 26));
        }
    }

    /** The pages that judge spend name the revenue their figures leave out, beside the row and over the report. */
    public function testThePagesThatJudgeSpendNameTheRevenueTheyLeaveOut(): void
    {
        $get = static fn (string $page, array $query): string => self::text(self::request(self::EURO, $page, ['P202_SU_AJAX' => '', 'P202_SU_GET' => (string) json_encode($query)]));
        $waste = $get('tracking202/analyze/wasted_spend.php', ['breakdown' => 'campaign', 'target_cpa' => '1', 'range' => 'custom',
            'from' => gmdate('Y-m-d', self::FROM), 'to' => gmdate('Y-m-d', self::TO)]);
        self::assertStringContainsString('USD 27.00', $waste);

        // These two read the days up to today.
        $shift = (intdiv(time(), 86400) - 1) * 86400 - self::FROM - 5 * 86400;
        $move = static function (int $by): void {
            foreach (['202_dataengine', '202_conversion_logs', '202_clicks', '202_click_latest_visits'] as $table) {
                $where = $table === '202_click_latest_visits' ? 'click_id BETWEEN ' . self::FIRST . ' AND ' . (self::FIRST + 99) : 'user_id = ' . self::EURO;
                self::q("UPDATE $table SET click_time = click_time + $by WHERE $where");
            }
        };
        $move($shift);
        try {
            $late = $get('tracking202/overview/late-sales.php', []);
            self::assertStringContainsString('Not all revenue in this period is in EUR. Your account also recorded', $late);
            $budget = $get('tracking202/analyze/budget_curves.php', ['group_by' => 'campaign']);
            self::assertStringNotContainsString('Nothing had revenue', $budget);
            self::assertStringContainsString('Revenue is in more than one currency', $budget);
        } finally {
            $move(-$shift);
        }
    }

    /** A dollar sale from before the ledger, on an account that has since moved to euros, on every grouping and its download. */
    public function testAnOldSaleIsSplitOnThePagesToo(): void
    {
        $user = self::PLAIN;
        self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = $user");
        self::q("UPDATE 202_conversion_logs SET superseded_reason = 'pre_ledger' WHERE user_id = $user");
        try {
            foreach (self::groupings() as $name => [$level]) {
                self::q("UPDATE 202_users_pref SET user_pref_group_1 = $level, user_pref_group_2 = 0, user_pref_group_3 = 0, user_pref_group_4 = 0 WHERE user_id = $user");
                $totals = self::named(self::rows(self::request($user, 'tracking202/ajax/group_overview.php')), 'Totals for report');
                self::assertSame(['€0.00', 'USD 12.50'], array_column($totals, 9), $name);
                self::assertSame(['2', '1', '–', '–'], [$totals[0][1], $totals[0][4], $totals[0][6], $totals[0][7]], $name);
                $page = 'tracking202/overview/group_overview_download.php';
                self::assertSums(['EUR' => [2, 0.0], 'USD' => [0, 12.5]], self::byCurrency(self::request($user, $page), $page), $name);
            }
            $page = 'tracking202/analyze/landing_pages_download.php';
            self::assertSums(['EUR' => [2, 0.0], 'USD' => [0, 12.5]], self::byCurrency(self::request($user, $page), $page), $page);
            self::assertStringContainsString('USD 12.50', self::text(self::request($user, 'tracking202/ajax/account_overview.php')));
        } finally {
            self::q("UPDATE 202_users_pref SET user_account_currency = 'USD' WHERE user_id = $user");
            self::q("UPDATE 202_conversion_logs SET superseded_reason = NULL WHERE user_id = $user");
        }
    }

    public function testTheAnalyzePageAndTheReportJsonNameEachCurrency(): void
    {
        $rows = self::rows(self::request(self::EURO, 'tracking202/analyze/landing_pages.php', ['P202_SU_AJAX' => '0']));
        $totals = self::named($rows, 'Totals for report');
        self::assertSame(['€45.00', 'GBP 3.00', 'USD 36.00', '4.00 (no currency recorded)'], array_column($totals, 9));

        $rows = self::rows(self::request(self::EURO, 'tracking202/analyze/variables.php', ['P202_SU_AJAX' => '0']));
        self::assertSame('€15.00 GBP 3.00 USD 27.00 4.00 (no currency recorded)', self::named($rows, 'blue')[0][9]);
        self::assertSame(['€15.00', 'GBP 3.00', 'USD 27.00', '4.00 (no currency recorded)'], array_column(self::named($rows, 'Totals for report'), 9));
    }
}
