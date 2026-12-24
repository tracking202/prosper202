<?php

declare(strict_types=1);

namespace Tests\Analyze;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickAgent;
use Prosper202\Click\ClickRecordBuilder;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;
use Tests\Support\ScratchDir;

/**
 * Analyze › Bot Clicks' AI agents table, run as the signed-in account
 * against the scratch database (tests/Setup/fixtures/page-runner.php): the
 * agents and their counts, narrowed as the page's own filters are, and the
 * bot scores still on the page when the agents cannot be read.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class BotClicksAgentsPageIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use \Tests\Ltv\GrantsLtvRole;

    private const OWNER = 990973;
    private const ROLE = 990973;
    private const FIRST_CLICK = 99097301;

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var list<int> */
    private static array $campaigns = [];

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
        self::$versions = $found instanceof \mysqli_result ? array_column($found->fetch_all(MYSQLI_ASSOC), 'version') : [];
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        self::cleanUp();
        self::$db->query("SET SESSION sql_mode=''");
        self::seed();
        self::$db->query(self::$strict);
        self::$sessions = sys_get_temp_dir() . '/p202-agent-page-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::q('DELETE FROM 202_version');
            foreach (self::$versions ?? [] as $version) {
                self::row('202_version', ['version' => $version]);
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

    private static function cleanUp(): void
    {
        self::revokeLtvRole(self::OWNER, self::ROLE);
        foreach (['202_users', '202_users_pref', '202_aff_campaigns', '202_dataengine'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::OWNER);
        }
        $range = 'BETWEEN ' . self::FIRST_CLICK . ' AND ' . (self::FIRST_CLICK + 9);
        foreach (['202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_record',
            '202_clicks_site', '202_click_agents', '202_click_latest_visits', '202_attribution_rollup_dirty_clicks',
            '202_google', '202_clicks_variable'] as $table) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
    }

    private static function seed(): void
    {
        self::user(self::OWNER);
        self::row('202_users_pref', ['user_id' => self::OWNER, 'user_pref_time_predefined' => 'alltime']);
        self::q("UPDATE 202_users SET install_hash = 'agentpage-install', p202_customer_api_key = 'page-runner'"
            . ' WHERE user_id = ' . self::OWNER);
        self::grantLtvRole(self::OWNER, self::ROLE);
        foreach (['Shoes', 'Hats', 'Socks'] as $name) {
            self::$campaigns[] = self::insert('INSERT INTO 202_aff_campaigns SET user_id = ' . self::OWNER
                . ", aff_network_id = 0, aff_campaign_name = '$name', aff_campaign_url = 'https://shop.example/',"
                . ' aff_campaign_payout = 1, aff_campaign_foreign_payout = 0, aff_campaign_time = 0');
        }
        $conn = new Connection(self::$db);
        $repo = new MysqlClickRepository($conn);
        $clicks = [
            [0, new ClickAgent(12, true)], [0, new ClickAgent(12)], [0, new ClickAgent(43)],
            [1, new ClickAgent(1)], [1, null], [2, null],
        ];
        foreach ($clicks as $n => [$campaign, $agent]) {
            $repo->recordClick(ClickRecordBuilder::fromLegacyArray([
                'user_id' => (string) self::OWNER,
                'aff_campaign_id' => (string) self::$campaigns[$campaign],
                'click_time' => (string) (time() - 3600 + $n),
                'click_cpc' => '0.25',
            ], self::FIRST_CLICK + $n, null, null, $agent));
            ClickRollupSql::rollUpClick($conn, self::FIRST_CLICK + $n);
        }
    }

    /** @param array<string, string> $get */
    private static function page(array $get = []): string
    {
        $env = [
            'P202_TEST_REPORT_USER' => (string) self::OWNER,
            'P202_TEST_SESSION_DIR' => self::$sessions,
            'P202_TEST_GET' => (string) json_encode((object) $get),
            'P202_TEST_POST' => '{}',
        ] + getenv();
        $proc = proc_open(
            [
                PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED',
                dirname(__DIR__) . '/Setup/fixtures/page-runner.php', 'tracking202/analyze/bot_clicks.php',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");
        self::assertStringNotContainsString('Fatal error', $out . $err, $err);
        self::assertStringNotContainsString('Warning', $err, 'the page warned: ' . $err);

        return $out;
    }

    /** @return list<list<string>> the agents table's body rows */
    private static function agents(string $html): array
    {
        self::assertSame(1, preg_match('~<table[^>]*id="bot-clicks-agents".*?</table>~s', $html, $table), 'the agents table');
        preg_match_all('~<tr[^>]*>(.*?)</tr>~s', $table[0], $rows);

        return array_map(static function (string $row): array {
            preg_match_all('~<td[^>]*>(.*?)</td>~s', $row, $cells);

            return array_map(static fn (string $cell): string => trim(strip_tags($cell)), $cells[1]);
        }, array_slice($rows[1], 1));
    }

    public function testTheTableListsAgentsWithCrawlersApart(): void
    {
        $html = self::page();

        self::assertSame([
            ['Claude-User', 'Acts for a person', '2', '1', '0'],
            ['Unknown agent', 'Not known', '1', '0', '0'],
            ['ClaudeBot', 'Crawler', '1', '0', '0'],
        ], self::agents($html));
        self::assertStringContainsString(
            '3 agent sessions: 2 from agents acting for a person and 1 from agents Prosper202 does not know.'
            . ' Clicks from crawlers, counted apart: 1.',
            $html
        );
    }

    public function testTheCampaignFilterNarrowsItAndNoAgentSaysSo(): void
    {
        self::assertSame(
            [['Unknown agent', 'Not known', '1', '0', '0']],
            self::agents(self::page(['aff_campaign_id' => (string) self::$campaigns[1]]))
        );
        $none = self::page(['aff_campaign_id' => (string) self::$campaigns[2]]);
        self::assertStringContainsString('No click in this range came from an AI agent.', $none);
        self::assertStringNotContainsString('id="bot-clicks-agents"', $none);
    }

    public function testAnAgentReadThatFailsLeavesTheBotScores(): void
    {
        self::q('RENAME TABLE 202_click_agents TO 202_click_agents_kept');
        try {
            // Not merely gone: a missing table sends the page to the upgrade. This one is there and cannot be read (1242).
            self::q('CREATE VIEW 202_click_agents AS SELECT click_id, (SELECT 1 UNION ALL SELECT 2) AS agent_id, proof'
                . ' FROM 202_click_agents_kept');
            $html = self::page();
        } finally {
            self::q('DROP VIEW IF EXISTS 202_click_agents');
            self::q('RENAME TABLE 202_click_agents_kept TO 202_click_agents');
        }
        self::assertStringContainsString('The AI agents could not be read.', $html);
        self::assertStringContainsString('Likely bots', $html);
        self::assertStringContainsString('Clicks scored', $html);
    }
}
