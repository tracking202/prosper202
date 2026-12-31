<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AssistantClaim;
use Prosper202\Click\AssistantRangeRefresh;
use Prosper202\Click\AssistantRangeStore;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\SchemaInstaller;

/**
 * The cron job's refresh of the operators' address lists into
 * 202_assistant_ranges (AssistantRangeRefresh::runIfDue(), which
 * 202-cronjobs/index.php calls), with the real requests sent to a loopback
 * stand-in for the operators' hosts (AssistantListStub), and the click's
 * check (AssistantClaim::forClick()) reading what it kept: what is asked
 * for and when, what a failure or a list that does not read leaves behind,
 * and that a click is judged only by a list fresh enough.
 *
 * @group integration
 */
final class AssistantRangeRefreshIntegrationTest extends TestCase
{
    private const OPENAI = '{"creationTime":"2026-11-25T00:00:00.000000","prefixes":[{"ipv4Prefix":"192.0.2.0/24"}]}';
    private const OPENAI_LATER = '{"prefixes":[{"ipv4Prefix":"198.51.100.0/24"}]}';
    private const ANTHROPIC = '{"creationTime":"2026-12-08T00:00:00Z","prefixes":[{"ipv4Prefix":"203.0.113.8/32"},'
        . '{"ipv6Prefix":"2001:db8:a::/48"}]}';
    private const PERPLEXITY = '{"creationTime":"2026-10-28T16:48:51.000000",'
        . '"prefixes":[{"ipv4Prefix":"198.18.0.80/32"}]}';
    private const CHATGPT_USER = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0;'
        . ' +https://openai.com/bot';

    /** Amazon's lists name single addresses. */
    private const BARE = '{"creationTime":"2026-12-14T00:00:00Z","prefixes":[{"ipv4Prefix":"198.18.1.7"},'
        . '{"ipv4Prefix":"198.18.1.9"}]}';
    private const OTHER = '{"prefixes":[{"ipv4Prefix":"198.18.2.0/24"}]}';
    /** AssistantSources::AGENT_LISTS, in its order. */
    private const AGENT_LISTS = [
        'openai-gptbot' => '/gptbot.json',
        'openai-searchbot' => '/searchbot.json',
        'openai-adsbot' => '/adsbot.json',
        'perplexity-bot' => '/perplexitybot.json',
        'google-agent' => '/static/crawling/ipranges/user-triggered-agents.json',
        'mistral-user' => '/mistralai-user-ips.json',
        'mistral-index' => '/mistralai-index-ips.json',
        'amazon-user' => '/amazonbot/amznuser-ip-addresses.json',
        'amazon-bot' => '/amazonbot/amazonbot-ip-addresses.json',
        'amazon-searchbot' => '/amazonbot/searchbot-ip-addresses.json',
    ];

    private static ?\mysqli $db = null;
    private static ?AssistantListStub $stub = null;
    private AssistantRangeStore $store;
    private string $log = '';
    private string $logWas = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval(
                'function _mysqli_query($dbOrSql, $sql = null) {'
                . ' return $sql === null ? null : $dbOrSql->query($sql); }'
            );
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        (new SchemaInstaller($db))->install();
        self::$db = $db;
        self::$stub = new AssistantListStub();
        putenv(AssistantRangeRefresh::ORIGIN_ENV . '=' . self::$stub->origin);
    }

    public static function tearDownAfterClass(): void
    {
        putenv(AssistantRangeRefresh::ORIGIN_ENV);
        self::$stub?->stop();
        self::$stub = null;
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (!self::$db || !self::$stub) {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        self::$db->query('TRUNCATE TABLE 202_assistant_ranges');
        self::$stub->answers(self::allGood());
        $this->store = new AssistantRangeStore(new Connection(self::$db));
        $this->logWas = (string) ini_get('error_log');
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-assistant-refresh');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        if ($this->log !== '') {
            ini_set('error_log', $this->logWas);
            @unlink($this->log);
        }
    }

    /** @return array<string, string> */
    private static function allGood(): array
    {
        return [
            '/chatgpt-user.json' => self::OPENAI,
            '/crawling/bots.json' => self::ANTHROPIC,
            '/perplexity-user.json' => self::PERPLEXITY,
        ] + array_map(
            static fn (string $path): string => str_starts_with($path, '/amazonbot/') ? self::BARE : self::OTHER,
            array_combine(self::AGENT_LISTS, self::AGENT_LISTS)
        );
    }

    private function refresh(int $now): array
    {
        return (new AssistantRangeRefresh($this->store))->runIfDue($now);
    }

    /** @return list<string> */
    private function prefixes(string $operator): array
    {
        $row = $this->store->read($operator);
        self::assertNotNull($row);
        self::assertNotNull($row['list']);

        return $row['list']->prefixes();
    }

    public function testEachOperatorsListIsFetchedOnceADayAndKept(): void
    {
        $now = 1_800_000_000;
        $result = $this->refresh($now);

        self::assertSame(['openai', 'anthropic', 'perplexity', ...array_keys(self::AGENT_LISTS)], $result['fetched']);
        self::assertSame([], $result['failed']);
        self::assertSame(['192.0.2.0/24'], $this->prefixes('openai'));
        self::assertSame(['203.0.113.8/32', '2001:db8:a::/48'], $this->prefixes('anthropic'));
        self::assertSame(['198.18.0.80/32'], $this->prefixes('perplexity'));
        self::assertSame(['198.18.2.0/24'], $this->prefixes('google-agent'));
        self::assertSame(['198.18.1.7/32', '198.18.1.9/32'], $this->prefixes('amazon-user'), 'one address each');
        $row = $this->store->read('anthropic');
        self::assertSame($now, $row['fetched_at']);
        self::assertSame('2026-12-08T00:00:00Z', $row['list']->creationTime);

        $requests = self::$stub->requests();
        self::assertSame(
            ['/chatgpt-user.json', '/crawling/bots.json', '/perplexity-user.json', ...array_values(self::AGENT_LISTS)],
            array_column($requests, 'path')
        );
        foreach ($requests as $request) {
            self::assertSame('GET', $request['method']);
            self::assertSame('application/json', $request['headers']['accept'] ?? null);
            self::assertSame('Prosper202', $request['headers']['user-agent'] ?? null);
            self::assertArrayNotHasKey('cookie', $request['headers']);
        }

        self::$stub->answers(self::allGood());
        $justBefore = $now + AssistantRangeRefresh::REFRESH_SECONDS - 1;
        self::assertSame(['fetched' => [], 'failed' => []], $this->refresh($justBefore));
        self::assertSame([], self::$stub->requests(), 'asked again within the day');

        self::$stub->answers(['/chatgpt-user.json' => self::OPENAI_LATER] + self::allGood());
        $later = $this->refresh($now + AssistantRangeRefresh::REFRESH_SECONDS);
        self::assertSame($result['fetched'], $later['fetched']);
        self::assertSame(['198.51.100.0/24'], $this->prefixes('openai'), 'the new list replaces the old one whole');
    }

    public function testAFailedFetchKeepsTheListAndIsTriedAgainInAnHour(): void
    {
        $now = 1_800_000_000;
        $this->refresh($now);

        self::$stub->answers(['/chatgpt-user.json' => 'status:503'] + self::allGood());
        $failed = $this->refresh($now + AssistantRangeRefresh::REFRESH_SECONDS);
        self::assertSame(['openai' => 'HTTP 503'], $failed['failed']);
        self::assertSame(['192.0.2.0/24'], $this->prefixes('openai'), 'the list fetched before is kept');
        $row = $this->store->read('openai');
        self::assertSame($now, $row['fetched_at']);
        self::assertSame('HTTP 503', $row['failure']);
        self::assertStringContainsString(
            'openai (https://openai.com/chatgpt-user.json) not refreshed: HTTP 503; the list fetched before is kept',
            (string) file_get_contents($this->log)
        );

        self::$stub->answers(self::allGood());
        $soon = $now + AssistantRangeRefresh::REFRESH_SECONDS + AssistantRangeRefresh::RETRY_SECONDS - 1;
        self::assertSame([], $this->refresh($soon)['fetched']);
        $retry = $this->refresh($now + AssistantRangeRefresh::REFRESH_SECONDS + AssistantRangeRefresh::RETRY_SECONDS);
        self::assertSame(['openai'], $retry['fetched']);
        self::assertNull($this->store->read('openai')['failure']);
    }

    /** Only the operator that publishes single addresses may list one without its length. */
    public function testABareAddressIsRefusedInAnyOtherOperatorsList(): void
    {
        self::$stub->answers([self::AGENT_LISTS['google-agent'] => self::BARE] + self::allGood());
        self::assertSame(['google-agent'], array_keys($this->refresh(1_800_000_000)['failed']));
        self::assertNull($this->store->read('google-agent')['list']);
    }

    /** Hosts that do not answer must not hold up the cron run, nor the lists after them for good. */
    public function testARunStopsStartingFetchesAfterItsTimeAndTheNextOneTakesTheRest(): void
    {
        $clock = 0.0;
        $asked = [];
        $slow = static function (string $url) use (&$clock, &$asked): string {
            $asked[] = $url;
            $clock += 25.0;
            throw new \RuntimeException('timed out');
        };
        $refresh = new AssistantRangeRefresh($this->store, $slow, static function () use (&$clock): float {
            return $clock;
        });
        $now = 1_800_000_000;
        $first = $refresh->runIfDue($now);
        self::assertSame(['openai', 'anthropic', 'perplexity'], array_keys($first['failed']), 'started at 0, 25 and 50 s');

        $second = $refresh->runIfDue($now + AssistantRangeRefresh::RETRY_SECONDS);
        self::assertSame(
            ['openai-gptbot', 'openai-searchbot', 'openai-adsbot'],
            array_keys($second['failed']),
            'the lists not asked for yet go before the ones that failed'
        );
        self::assertCount(6, array_unique($asked));
    }

    /** The click path's quick look answers as the list itself does, at and beside every network's edges. */
    public function testTheQuickLookAnswersAsTheListDoes(): void
    {
        $list = \Prosper202\Click\AssistantRangeList::parse((string) json_encode(['prefixes' => [
            ['ipv4Prefix' => '192.0.2.0/24'], ['ipv4Prefix' => '198.51.100.77/30'], ['ipv4Prefix' => '203.0.113.8/32'],
            ['ipv4Prefix' => '10.0.0.0/8'], ['ipv6Prefix' => '2001:db8:0:0:0:0:0:8/126'], ['ipv6Prefix' => '2001:DB8:a::/48'],
            ['ipv6Prefix' => '2002::/16'],
        ]]));
        $this->store->recordSuccess('google-agent', $list, 1_800_000_000);
        $held = 0;
        $addresses = [
            '192.0.1.255', '192.0.2.0', '192.0.2.255', '192.0.3.0', '198.51.100.75', '198.51.100.76', '198.51.100.79',
            '198.51.100.80', '203.0.113.7', '203.0.113.8', '203.0.113.9', '9.255.255.255', '10.255.255.255', '11.0.0.0',
            '2001:db8::7', '2001:db8::8', '2001:db8::b', '2001:db8::c', '2001:db8:a:ffff::1', '2001:db8:b::',
            '2002:ffff::1', '2003::', '::ffff:192.0.2.9', '::ffff:192.0.3.9', '', 'unknown', '192.0.2.1/24', '192.0.2',
        ];
        foreach ($addresses as $address) {
            $kept = $this->store->holds('google-agent', $address);
            self::assertSame(['holds' => $list->contains($address), 'fetched_at' => 1_800_000_000], $kept, $address);
            $held += (int) $kept['holds'];
        }
        self::assertSame(11, $held);
        self::assertNull($this->store->holds('mistral-user', '192.0.2.1'), 'a list never fetched');
        $this->store->recordFailure('mistral-user', 1_800_000_000, 'HTTP 503');
        self::assertNull($this->store->holds('mistral-user', '192.0.2.1'), 'a list whose fetches all failed');
        self::$db->query("UPDATE 202_assistant_ranges SET prefixes = '{broken' WHERE operator = 'google-agent'");
        $this->expectException(\UnexpectedValueException::class);
        $this->store->holds('google-agent', '192.0.2.1');
    }

    public function testAListThatDoesNotReadIsRefusedAndTheOneBeforeKept(): void
    {
        $now = 1_800_000_000;
        $this->refresh($now);
        $bad = [
            '<html>Just a moment...</html>' => 'the list is not JSON',
            '{"prefixes":[{"ipv4Prefix":"0.0.0.0/0"}]}' => 'outside /8 to /32',
            '{"prefixes":[{"ipv4Prefix":"192.0.2.0/24"},{"prefix":"198.51.100.0/24"}]}' => 'prefixes.1 names neither',
        ];
        foreach ($bad as $body => $why) {
            self::$stub->answers(['/chatgpt-user.json' => $body] + self::allGood());
            $now += AssistantRangeRefresh::REFRESH_SECONDS;
            $result = $this->refresh($now);
            self::assertStringContainsString($why, $result['failed']['openai'] ?? '', $body);
            self::assertSame(['192.0.2.0/24'], $this->prefixes('openai'), $body);
        }
    }

    public function testARedirectIsFollowedOnlyWithinTheOperatorsOwnHost(): void
    {
        self::$stub->answers([
            '/chatgpt-user.json' => 'redirect:' . self::$stub->origin . '/moved.json',
            '/moved.json' => self::OPENAI,
            '/crawling/bots.json' => 'redirect:http://203.0.113.1/bots.json',
            '/perplexity-user.json' => 'redirect:' . self::$stub->origin . '/perplexity-user.json',
        ] + self::allGood());

        $result = $this->refresh(1_800_000_000);

        self::assertSame(['openai', ...array_keys(self::AGENT_LISTS)], $result['fetched']);
        self::assertSame(['192.0.2.0/24'], $this->prefixes('openai'));
        self::assertStringContainsString('redirect off https://claude.com', $result['failed']['anthropic'] ?? '');
        self::assertStringContainsString(
            'more than ' . AssistantRangeRefresh::MAX_REDIRECTS . ' redirects',
            $result['failed']['perplexity'] ?? ''
        );
        self::assertNull($this->store->read('anthropic')['list']);
    }

    public function testARowThatDoesNotReadIsFetchedAgainAndWrittenOver(): void
    {
        self::$db->query("INSERT INTO 202_assistant_ranges (operator, prefixes, fetched_at, attempted_at)"
            . " VALUES ('openai', '[\"192.0.2.0\"]', 1, 1)");
        try {
            $this->store->read('openai');
            self::fail('a stored prefix with no length read');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('202_assistant_ranges row "openai": prefix 0', $e->getMessage());
        }

        $result = $this->refresh(1_800_000_000);

        self::assertContains('openai', $result['fetched']);
        self::assertSame(['192.0.2.0/24'], $this->prefixes('openai'));
    }

    public function testAClickIsJudgedByTheKeptListAndOnlyWhileItIsFresh(): void
    {
        $now = time();
        $this->refresh($now);

        $db = self::$db;
        $agent = self::CHATGPT_USER;
        self::assertSame(AssistantClaim::VERIFIED, AssistantClaim::forClick($db, $agent, '192.0.2.44', $now));
        self::assertSame(AssistantClaim::REFUTED, AssistantClaim::forClick($db, $agent, '203.0.113.8', $now));
        self::assertSame(
            AssistantClaim::VERIFIED,
            AssistantClaim::forClick($db, 'Mozilla/5.0 (compatible; Claude-User/1.0)', '2001:db8:a:5::1', $now)
        );
        self::assertSame(
            AssistantClaim::UNKNOWN,
            AssistantClaim::forClick($db, $agent, '192.0.2.44', $now + AssistantRangeRefresh::STALE_SECONDS),
            'a week without a good fetch'
        );
        self::assertNull(AssistantClaim::forClick(self::$db, 'Mozilla/5.0 Chrome/129.0.0.0', '192.0.2.44', $now));
    }

    /** Before the upgrade makes the table, a click is not trusted, and the cron job's refresh fails loudly. */
    public function testWithoutTheTableAClickIsUnknownAndTheRefreshThrows(): void
    {
        self::$db->query('DROP TABLE 202_assistant_ranges');
        try {
            self::assertSame(
                AssistantClaim::UNKNOWN,
                AssistantClaim::forClick(self::$db, self::CHATGPT_USER, '192.0.2.44', time())
            );
            self::assertStringContainsString('openai could not be read', (string) file_get_contents($this->log));

            $this->expectException(QueryException::class);
            $this->refresh(time());
        } finally {
            (new SchemaInstaller(self::$db))->install();
        }
    }
}
