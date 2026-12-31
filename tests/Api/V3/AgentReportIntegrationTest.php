<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ClicksController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\AgentCatalog;
use Prosper202\Click\ClickAgent;
use Prosper202\Click\ClickRecordBuilder;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;
use Tracking202\Analyze\AgentSessions;

require_once dirname(__DIR__, 3) . '/tracking202/analyze/AgentSessions.php';

/**
 * Reports by AI agent, on a real server: the agent a click came from
 * (202_click_agents) as breakdowns, group levels and filters, and on a served
 * click, over rows the click writer and the rollup wrote.
 *
 * The account has two Google-Agent clicks (one from a published address, a
 * sale), one of ChatGPT agent, one of an unknown agent, two of GPTBot and one
 * from a browser. Another account has a GPTBot click of its own.
 *
 * @group integration
 */
final class AgentReportIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 990974;
    private const OTHER = 990972;
    private const FIRST_CLICK = 99097401;

    private static int $now = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::$db->query("SET SESSION sql_mode=''");
        self::seed();
        self::$db->query(self::$strict);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function cleanUp(): void
    {
        $users = self::OWNER . ', ' . self::OTHER;
        foreach (['202_users', '202_aff_campaigns', '202_dataengine'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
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
        $campaigns = [];
        foreach ([self::OWNER, self::OTHER] as $user) {
            self::user($user);
            $campaigns[$user] = self::insert("INSERT INTO 202_aff_campaigns SET user_id = $user, aff_network_id = 0,"
                . " aff_campaign_name = 'Agents', aff_campaign_url = 'https://shop.example/', aff_campaign_payout = 1,"
                . ' aff_campaign_foreign_payout = 0, aff_campaign_time = 0');
        }
        self::$now = time() - 7200;
        $conn = new Connection(self::$db);
        $repo = new MysqlClickRepository($conn);
        $clicks = [
            [self::OWNER, new ClickAgent(15, true)], [self::OWNER, new ClickAgent(15)], [self::OWNER, new ClickAgent(11)],
            [self::OWNER, new ClickAgent(1)], [self::OWNER, new ClickAgent(40)], [self::OWNER, new ClickAgent(40, true)],
            [self::OWNER, null], [self::OTHER, new ClickAgent(40)],
        ];
        foreach ($clicks as $n => [$user, $agent]) {
            $clickId = self::FIRST_CLICK + $n;
            $repo->recordClick(ClickRecordBuilder::fromLegacyArray([
                'user_id' => (string) $user,
                'aff_campaign_id' => (string) $campaigns[$user],
                'click_time' => (string) (self::$now + $n),
                'click_cpc' => '0.25',
            ], $clickId, null, null, $agent));
            if ($n === 0) {
                self::q("UPDATE 202_clicks SET click_lead = 1, click_payout = 12.5 WHERE click_id = $clickId");
            }
            ClickRollupSql::rollUpClick($conn, $clickId);
        }
    }

    private static function reports(int $user = self::OWNER): ReportsController
    {
        return new ReportsController(self::requireScratch(), $user);
    }

    /** @return array<string, string> */
    private static function window(): array
    {
        return ['time_from' => (string) (self::$now - 60), 'time_to' => (string) (self::$now + 3600)];
    }

    /** @return list<array{int, string, int, int}> id, name, clicks and leads */
    private static function rows(string $breakdown, int $user = self::OWNER): array
    {
        $rows = array_map(
            static fn (array $r): array => [(int) $r['id'], $r['name'], $r['total_clicks'], $r['total_leads']],
            self::reports($user)->breakdown(['breakdown' => $breakdown] + self::window())['data']
        );
        sort($rows);

        return $rows;
    }

    public function testEachDimensionHasARowPerValueAndNoneForABrowsersClick(): void
    {
        self::assertSame(
            [[1, 'Unknown agent', 1, 0], [11, 'ChatGPT agent', 1, 0], [15, 'Google-Agent', 2, 1], [40, 'GPTBot', 2, 0]],
            self::rows('agent')
        );
        self::assertSame([[1, 'person', 3, 1], [2, 'crawler', 2, 0], [3, 'unknown', 1, 0]], self::rows('agent_kind'));
        self::assertSame([[1, 'declared', 4, 0], [2, 'verified', 2, 1]], self::rows('agent_proof'));
        self::assertSame([[40, 'GPTBot', 1, 0]], self::rows('agent', self::OTHER), "each account's own clicks");
    }

    /** The reports' SQL and the catalogue name every agent the same. */
    public function testTheServerGivesEveryAgentTheCataloguesNameAndKind(): void
    {
        $sql = implode(' UNION ALL ', array_map(
            static fn (int $id): string => "SELECT $id AS agent_id",
            array_keys(AgentCatalog::AGENTS)
        ));
        $result = self::requireScratch()->query('SELECT ref.agent_id, ' . AgentCatalog::NAME_SQL . ' AS name, '
            . AgentCatalog::KIND_SQL . " AS kind_id FROM ($sql) ref");
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        self::assertCount(count(AgentCatalog::AGENTS), $rows);
        foreach ($rows as $row) {
            $id = (int) $row['agent_id'];
            self::assertSame(AgentCatalog::name($id), $row['name']);
            self::assertSame(AgentCatalog::kind($id), AgentCatalog::KINDS[(int) $row['kind_id']], (string) $row['name']);
        }
    }

    public function testTheGroupsNestAndCountAgentSessionsApartFromCrawlers(): void
    {
        $r = AgentSessions::read(self::reports(), self::window());

        self::assertSame(
            ['sessions' => 4, 'person' => 3, 'unknown' => 1, 'crawler' => 2],
            array_slice($r, 0, 4, true)
        );
        self::assertSame([
            ['Google-Agent', 'person', 2, 1, 1], ['ChatGPT agent', 'person', 1, 0, 0],
            ['Unknown agent', 'unknown', 1, 0, 0], ['GPTBot', 'crawler', 2, 1, 0],
        ], array_map(array_values(...), $r['agents']));
        $all = self::reports()->groups(['by' => 'agent_kind,agent,agent_proof'] + self::window());
        self::assertSame(7, $all['totals']['total_clicks'], 'the click from no agent stays in the total');
    }

    public function testTheFiltersNarrowEveryReport(): void
    {
        $clicks = static fn (array $filter): int =>
            self::reports()->summary($filter + self::window())['data']['total_clicks'];

        self::assertSame(2, $clicks(['agent_id' => '15']));
        self::assertSame(3, $clicks(['agent_id' => '11,15']));
        self::assertSame(1, $clicks(['agent_id' => 'none']));
        self::assertSame(3, $clicks(['agent_id' => 'none,40']));
        self::assertSame(3, $clicks(['agent_kind' => 'person']));
        self::assertSame(4, $clicks(['agent_kind' => 'person,unknown']));
        self::assertSame(2, $clicks(['agent_kind' => 'crawler']));
        self::assertSame(0, $clicks(['agent_kind' => 'crawler', 'agent_id' => '15']));
        self::assertSame(7, $clicks(['agent_id' => '0', 'agent_kind' => '']));
        foreach ([['agent_id' => '12abc'], ['agent_kind' => 'robot'], ['agent_kind' => 'person,robot']] as $bad) {
            try {
                $clicks($bad);
                self::fail(json_encode($bad) . ' was accepted');
            } catch (ValidationException $e) {
                self::assertSame(array_keys($bad), array_keys($e->getFieldErrors()));
            }
        }
    }

    public function testAServedClickNamesItsAgent(): void
    {
        $controller = new ClicksController(self::requireScratch(), self::OWNER);
        $agent = static fn (array $click): array => [
            $click['agent_id'], $click['agent'], $click['agent_kind'], $click['agent_proof'],
        ];
        $served = [];
        foreach ($controller->list(self::window())['data'] as $click) {
            $served[(int) $click['click_id'] - self::FIRST_CLICK] = $agent($click);
        }
        ksort($served);

        self::assertSame([15, 'Google-Agent', 'person', 'verified'], $served[0]);
        self::assertSame([1, 'Unknown agent', 'unknown', 'declared'], $served[3]);
        self::assertSame([null, null, null, null], $served[6]);
        self::assertSame([40, 'GPTBot', 'crawler', 'verified'], $agent($controller->get(self::FIRST_CLICK + 5)['data']));
        self::assertCount(3, $controller->list(['agent_kind' => 'person'] + self::window())['data']);
    }
}
