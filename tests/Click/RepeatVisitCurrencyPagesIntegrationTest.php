<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Database\DataSeeder;
use Tests\Support\ScratchDir;

require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';
require_once dirname(__DIR__, 2) . '/202-config/ReportBasicForm.class.php';

/**
 * RepeatVisitCurrenciesIntegrationTest's sale on the report pages, their
 * downloads and the chart, each run as the web server runs it
 * (tests/Auth/fixtures/session-user-runner.php). A real click earned 4
 * dollars, its repeat visit 25 euros, another visitor's click 9 dollars.
 *
 * @group integration
 */
final class RepeatVisitCurrencyPagesIntegrationTest extends TestCase
{
    use RepeatVisitFixture;

    private const LICENCE = 'repeat-visit-pages';

    /** The clicks and the income by the Currency cell, by `show`. */
    private const HELD = [
        'real' => ['USD' => [2, 13.0], 'EUR' => [0, 25.0]],
        'filtered' => ['USD' => [1, 0.0]],
        'all' => ['USD' => [3, 13.0], 'EUR' => [0, 25.0]],
    ];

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
        self::$sessions = sys_get_temp_dir() . '/p202-session-rv-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
        self::q("SET SESSION sql_mode=''");
        self::removeAll();
        self::seedAccounts();
        $on = ['campaign' => self::ACCUMULATE_CAMPAIGN];
        self::convert(self::click(1, 0, $on), '4', ['transaction_id' => 'own']);
        $sale = self::convert(self::click(2, 75, ['reason' => ClickFilterVerdict::REPEAT_VISIT] + $on), '25', ['transaction_id' => 'moved']);
        self::convert(self::click(3, 80, ['visitor' => 5, 'ip' => self::SECOND_IP] + $on), '9', ['transaction_id' => 'other']);
        self::q("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE conv_id = $sale");
        $w = self::window();
        self::q("UPDATE 202_users SET user_timezone = 'UTC', p202_customer_api_key = '" . self::LICENCE . "' WHERE user_id = " . self::USER);
        self::q("UPDATE 202_users_pref SET user_pref_time_predefined = '', user_pref_time_from = {$w['from']}, user_pref_time_to = {$w['to']},"
            . " user_cpc_or_cpv = 'cpc' WHERE user_id = " . self::USER);
        self::row('202_user_role', ['user_id' => self::USER, 'role_id' => 2]);
        self::row('202_charts', ['user_id' => self::USER, 'chart_time_range' => 'days', 'data' => serialize([
            ['campaign_id' => '0', 'value_type' => 'income'], ['campaign_id' => '0', 'value_type' => 'net'], ['campaign_id' => '0', 'value_type' => 'clicks'],
        ])]);
        self::q("INSERT INTO 202_licence_answers (key_sha256, valid_yes, valid_at) VALUES (SHA2('" . self::LICENCE . "', 256), 1, UNIX_TIMESTAMP() - 3600)");
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::removeAll();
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

    private static function removeAll(): void
    {
        foreach (['202_user_role', '202_charts'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::cleanUp();
        self::q("DELETE FROM 202_licence_answers WHERE key_sha256 = SHA2('" . self::LICENCE . "', 256)");
    }

    /** @param array<string, string> $env */
    private static function request(string $page, string $show, array $env = []): string
    {
        self::q("UPDATE 202_users_pref SET user_pref_show = '$show' WHERE user_id = " . self::USER);
        $env += ['P202_SU_USER' => (string) self::USER, 'P202_SU_SESSION_DIR' => self::$sessions, 'P202_SU_AJAX' => '1'];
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

    /** @return iterable<string, array{string}> */
    public static function shows(): iterable
    {
        foreach (array_keys(self::HELD) as $show) {
            yield $show => [$show];
        }
    }

    /** @return array<string, array{int, float}> a download's clicks and income by its Currency cell */
    private static function byCurrency(string $tsv, string $page): array
    {
        $head = null;
        $sums = [];
        foreach (array_filter(explode("\n", $tsv)) as $line) {
            $cells = explode("\t", $line);
            if ($head === null) {
                $head = in_array('Income', $cells, true) ? array_flip($cells) : null;
                continue;
            }
            // A file with one currency in it has no Currency column.
            $currency = isset($head['Currency']) ? $cells[$head['Currency']] : 'USD';
            $number = static fn (string $v): float => (float) preg_replace('/[^0-9.\-]/', '', $v);
            $sums[$currency][0] = ($sums[$currency][0] ?? 0) + (int) $number($cells[$head['Clicks']]);
            $sums[$currency][1] = ($sums[$currency][1] ?? 0) + $number($cells[$head['Income']]);
        }
        self::assertNotNull($head, "$page has no heading row: $tsv");

        return $sums;
    }

    /** @return list<string> the income cells of the rows that total the page */
    private static function totals(string $html, int $cell): array
    {
        $text = static fn (string $h): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5)));
        preg_match_all('~<tr[^>]*>(.*?)</tr>~s', $html, $rows);
        $totals = [];
        foreach ($rows[1] as $row) {
            preg_match_all('~<t[dh][^>]*>(.*?)</t[dh]>~s', $row, $cells);
            if (str_starts_with($text($cells[1][0] ?? ''), 'Totals for report')) {
                $totals[] = $text($cells[1][$cell] ?? '');
            }
        }

        return $totals;
    }

    /** @dataProvider shows */
    public function testADownloadHasTheEurosOnALineOfTheirOwn(string $show): void
    {
        foreach (['keywords', 'ips', 'countries'] as $name) {
            $page = "tracking202/analyze/{$name}_download.php";
            self::assertEquals(self::HELD[$show], self::byCurrency(self::request($page, $show), $page), "$page, show=$show");
        }
    }

    /** @dataProvider shows */
    public function testTheTablesTotalTheEurosOnARowOfTheirOwn(string $show): void
    {
        $expected = ['real' => ['$13.00', 'EUR 25.00'], 'filtered' => ['$0.00'], 'all' => ['$13.00', 'EUR 25.00']][$show];
        foreach (['account_overview' => 9, 'sort_breakdown' => 9, 'sort_hourly' => 9, 'sort_weekly' => 9, 'sort_rotator' => 7] as $name => $cell) {
            $found = self::totals(self::request("tracking202/ajax/$name.php", $show), $cell);
            if ($name === 'account_overview') {
                // Its tables by traffic source, below the campaigns', take no `show`.
                $found = array_slice($found, 0, 2 * count($expected));
            }
            self::assertSame($expected, array_values(array_filter(array_unique($found), static fn (string $t): bool => $t !== '')), "$name, show=$show");
        }
    }

    /** @dataProvider shows */
    public function testTheChartDrawsTheEurosApart(string $show): void
    {
        $answer = json_decode(self::request('tracking202/ajax/charts.php', $show, [
            'P202_SU_POST' => '{"chart_time_range":"days","token":"SESSION"}',
        ]), true, 32, JSON_THROW_ON_ERROR);
        $sums = array_map(array_sum(...), array_column($answer['json']['series'], 'data', 'name'));
        [$clicks, $income] = self::HELD[$show]['USD'];
        $expected = ['Income (all)' => $income, 'Income in EUR (all)' => 25.0, 'Net (all)' => $show === 'filtered' ? -0.5 : 0.0, 'Clicks (all)' => (float) $clicks];
        if ($show === 'filtered') {
            unset($expected['Income in EUR (all)']);
        }
        self::assertEqualsWithDelta($expected, $sums, 1e-9, 'net is a gap on a day that earned in euros too');
    }

    /** @return iterable<string, array{int, string}> */
    public static function groupings(): iterable
    {
        foreach (['CAMPAIGN', 'KEYWORD', 'TRANSACTIONS', 'GOAL_SOURCE', 'MATCH_METHOD'] as $level) {
            foreach (array_keys(self::HELD) as $show) {
                yield strtolower($level) . ", $show" => [constant('ReportBasicForm::DETAIL_LEVEL_' . $level), $show];
            }
        }
    }

    /** @dataProvider groupings */
    public function testGroupOverviewAndItsDownloadHaveTheEurosApart(int $level, string $show): void
    {
        self::q("UPDATE 202_users_pref SET user_pref_group_1 = $level, user_pref_group_2 = 0, user_pref_group_3 = 0, user_pref_group_4 = 0"
            . ' WHERE user_id = ' . self::USER);
        $page = 'tracking202/overview/group_overview_download.php';
        self::assertEquals(self::HELD[$show], self::byCurrency(self::request($page, $show), $page));
        $found = self::totals(self::request('tracking202/ajax/group_overview.php', $show), 9);
        self::assertSame($show === 'filtered' ? ['$0.00'] : ['$13.00', 'EUR 25.00'], $found);
    }
}
