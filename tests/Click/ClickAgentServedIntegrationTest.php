<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AssistantRangeList;
use Prosper202\Click\AssistantRangeStore;
use Prosper202\Click\ClickAgent;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Prosper202\Database\Tables\ClickTables;

/**
 * The AI agent a click came from (202_click_agents), through the four files
 * that record a click, served by `php -S` on the scratch database: each marks
 * its click, an address on the agent's list verifies it, the click's bot and
 * filter flags stay what they are without the mark, and a mark that cannot be
 * written costs neither the redirect nor the click.
 *
 * @group integration
 */
final class ClickAgentServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 4301;
    private const CAMPAIGN = 4311;
    private const SIMPLE_LP = 4321;
    private const ADVANCED_LP = 4322;
    private const DIRECT = 4331;
    private const CLOAKED = 4332;
    private const ROTATED = 4333;
    private const ROTATOR = 4341;
    private const PUBLIC = 100000;
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko)'
        . ' Chrome/141.0.0.0 Safari/537.36';
    private const GOOGLE_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko; compatible;'
        . ' Google-Agent; +https://developers.google.com/crawling/docs/crawlers-fetchers/google-agent)'
        . ' Chrome/141.0.0.0 Safari/537.36';

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null; // no config for the served tree: skipped, as without a database

            return;
        }
        self::seed();

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::$base = "http://127.0.0.1:$port";
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        if (self::$log !== '') {
            @unlink(self::$log);
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE a FROM 202_click_agents AS a JOIN 202_clicks AS c ON c.click_id = a.click_id WHERE c.user_id = '
            . self::OWNER);
        self::q('DELETE FROM 202_clicks WHERE user_id = ' . self::OWNER);
        self::q('DELETE FROM 202_assistant_ranges');
        file_put_contents(self::$log, '');
    }

    private static function cleanUp(): void
    {
        self::q('DELETE FROM 202_trackers WHERE tracker_id BETWEEN 4300 AND 4399');
        self::q('DELETE FROM 202_rotators WHERE id BETWEEN 4300 AND 4399');
        self::q('DELETE FROM 202_landing_pages WHERE landing_page_id BETWEEN 4300 AND 4399');
        self::q('DELETE FROM 202_aff_campaigns WHERE aff_campaign_id BETWEEN 4300 AND 4399');
        self::q('DELETE a FROM 202_click_agents AS a JOIN 202_clicks AS c ON c.click_id = a.click_id WHERE c.user_id = '
            . self::OWNER);
        self::q('DELETE FROM 202_clicks WHERE user_id = ' . self::OWNER);
        self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::OWNER);
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::OWNER);
        self::q('DELETE FROM 202_assistant_ranges');
    }

    private static function seed(): void
    {
        self::cleanUp();
        self::user(self::OWNER);
        self::row('202_users_pref', ['user_id' => self::OWNER, 'user_pref_privacy' => 'disabled']);
        self::row('202_aff_campaigns', [
            'aff_campaign_id' => self::CAMPAIGN, 'aff_campaign_id_public' => self::CAMPAIGN + self::PUBLIC,
            'user_id' => self::OWNER, 'aff_network_id' => 0, 'aff_campaign_name' => 'agents',
            'aff_campaign_url' => 'https://offer.example/?s=[[subid]]', 'aff_campaign_payout' => 1,
            'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(),
        ]);
        foreach ([[self::SIMPLE_LP, self::CAMPAIGN, 0], [self::ADVANCED_LP, 0, 1]] as [$id, $campaign, $type]) {
            self::row('202_landing_pages', [
                'landing_page_id' => $id, 'user_id' => self::OWNER, 'landing_page_id_public' => $id + self::PUBLIC,
                'aff_campaign_id' => $campaign, 'landing_page_nickname' => "page $id",
                'landing_page_url' => 'https://own.example/lp', 'landing_page_type' => $type, 'landing_page_time' => time(),
            ]);
        }
        self::row('202_rotators', [
            'id' => self::ROTATOR, 'public_id' => self::ROTATOR + self::PUBLIC, 'user_id' => self::OWNER,
            'name' => 'agents', 'default_url' => 'https://offer.example/rotated', 'default_campaign' => null, 'default_lp' => null,
        ]);
        foreach ([[self::DIRECT, 0, 0], [self::CLOAKED, 0, 1], [self::ROTATED, self::ROTATOR, 0]] as [$id, $rotator, $cloak]) {
            self::row('202_trackers', [
                'tracker_id' => $id, 'user_id' => self::OWNER, 'tracker_id_public' => $id + self::PUBLIC,
                'aff_campaign_id' => $rotator === 0 ? self::CAMPAIGN : 0, 'text_ad_id' => 0, 'ppc_account_id' => 0,
                'landing_page_id' => 0, 'rotator_id' => $rotator, 'click_cloaking' => $cloak, 'tracker_time' => time(),
            ]);
        }
    }

    /**
     * @param list<string> $headers
     * @return array{int, string} status and headers
     */
    private static function get(string $path, string $userAgent, array $headers = []): array
    {
        $ch = curl_init(self::$base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_REFERER => 'https://own.example/lp', CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => $userAgent]);
        $out = (string) curl_exec($ch);

        return [
            (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            substr($out, 0, (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE)),
        ];
    }

    /**
     * The owner's clicks as [agent, proof, click_bot, click_filtered], oldest first.
     *
     * @return list<array{?int, ?int, int, int}>
     */
    private static function clicks(): array
    {
        $result = self::requireScratch()->query(
            'SELECT a.agent_id, a.proof, c.click_bot, c.click_filtered FROM 202_clicks AS c'
            . ' LEFT JOIN 202_click_agents AS a ON a.click_id = c.click_id WHERE c.user_id = ' . self::OWNER
            . ' ORDER BY c.click_id'
        );
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);

        return array_map(
            static fn (array $r): array => array_map(static fn (?string $v): ?int => $v === null ? null : (int) $v, $r),
            $result->fetch_all(MYSQLI_NUM)
        );
    }

    private static function publish(string $list, string $cidr): void
    {
        (new AssistantRangeStore(new Connection(self::requireScratch())))
            ->recordSuccess($list, AssistantRangeList::parse('{"prefixes":[{"ipv4Prefix":"' . $cidr . '"}]}'), time());
    }

    /** @return array<string, array{string, int}> path, and the status its visitor gets */
    public static function recorders(): array
    {
        return [
            'dl.php' => ['/tracking202/redirect/dl.php?t202id=' . (self::DIRECT + self::PUBLIC), 302],
            'dl.php, cloaked' => ['/tracking202/redirect/dl.php?t202id=' . (self::CLOAKED + self::PUBLIC), 302],
            'rtr.php' => ['/tracking202/redirect/rtr.php?t202id=' . (self::ROTATED + self::PUBLIC), 302],
            'record_simple.php' => ['/tracking202/static/record_simple.php?lpip=' . (self::SIMPLE_LP + self::PUBLIC), 200],
            'record_adv.php' => ['/tracking202/static/record_adv.php?lpip=' . (self::ADVANCED_LP + self::PUBLIC), 200],
        ];
    }

    /** @dataProvider recorders */
    public function testEachRecorderMarksItsClickWithTheAgentAndWhatProvesIt(string $path, int $status): void
    {
        self::assertSame($status, self::get($path, self::CHROME)[0]);
        self::assertSame($status, self::get($path, self::GOOGLE_AGENT)[0]);
        self::publish('google-agent', '127.0.0.0/8');
        self::assertSame($status, self::get($path, self::GOOGLE_AGENT)[0]);

        $clicks = self::clicks();
        self::assertSame(
            [[null, null], [15, 1], [15, 2]],
            array_map(static fn (array $c): array => array_slice($c, 0, 2), $clicks),
            (string) file_get_contents(self::$log)
        );
        self::assertSame([0, 0, 0], array_column($clicks, 2), 'an agent is not a bot for being one');
        self::assertStringNotContainsString('Prosper202 agents', (string) file_get_contents(self::$log));
    }

    /** @dataProvider recorders */
    public function testAMarkThatCannotBeWrittenCostsNothing(string $path, int $status): void
    {
        self::q('RENAME TABLE 202_click_agents TO 202_click_agents_kept');
        try {
            self::assertSame($status, self::get($path, self::GOOGLE_AGENT)[0]);
            $before = (string) file_get_contents(self::$log);
            self::q('CREATE TABLE 202_click_agents (click_id bigint unsigned NOT NULL, agent_id tinyint unsigned NOT NULL)');
            self::assertSame($status, self::get($path, self::GOOGLE_AGENT)[0]);
            $after = (string) file_get_contents(self::$log);
        } finally {
            self::q('DROP TABLE IF EXISTS 202_click_agents');
            self::q('RENAME TABLE 202_click_agents_kept TO 202_click_agents');
        }

        self::assertCount(2, self::clicks(), 'both clicks are recorded');
        self::assertStringNotContainsString('Prosper202 agents', $before, 'before the upgrade nothing is logged');
        self::assertStringContainsString("'s agent was not recorded: ", $after, 'any other failure is');
    }

    public function testACrawlerKeepsItsBotFlagsAndTheOffersAddress(): void
    {
        [$status, $headers] = self::get(
            '/tracking202/redirect/dl.php?t202id=' . (self::DIRECT + self::PUBLIC),
            'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.3; +https://openai.com/gptbot'
        );
        self::assertSame(302, $status);
        self::assertStringContainsString('https://offer.example/', $headers);
        self::assertSame([[40, 1, 1, 1]], self::clicks());
    }

    public function testASignatureAgentHeaderReachesTheMark(): void
    {
        $path = '/tracking202/redirect/dl.php?t202id=' . (self::DIRECT + self::PUBLIC);
        self::get($path, self::CHROME, ['Signature-Agent: "https://chatgpt.com"']);
        self::get($path, self::CHROME, ['Signature-Agent: "https://agents.example"']);

        self::assertSame([[11, 1], [1, 1]], array_map(static fn (array $c): array => array_slice($c, 0, 2), self::clicks()));
    }

    public function testTheTableIsTheInstallersAndHoldsEveryAgent(): void
    {
        self::assertStringContainsString('202_click_agents', ClickTables::clickAgents()->createStatement);
        $repo = new MysqlClickRepository(new Connection(self::requireScratch()));
        foreach (array_keys(\Prosper202\Click\AgentCatalog::AGENTS) as $n => $agentId) {
            $repo->recordClick(new ClickRecord(
                clickId: 99430100 + $n,
                userId: self::OWNER,
                clickTime: 1_700_000_000,
                affCampaignId: self::CAMPAIGN,
                ppcAccountId: 0,
                clickCpc: '0',
                clickPayout: '1',
                keywordId: 0,
                ipId: 0,
                clickIdPublic: (string) (99430100 + $n),
                clickLandingSiteUrlId: 0,
                agent: new ClickAgent($agentId),
            ));
        }
        self::assertSame(array_keys(\Prosper202\Click\AgentCatalog::AGENTS), array_column(self::clicks(), 0));
        $range = 'BETWEEN 99430100 AND 99430199';
        foreach (['202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_variable', '202_google',
            '202_clicks_record', '202_clicks_site', '202_click_latest_visits', '202_attribution_rollup_dirty_clicks'] as $table) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
    }
}
