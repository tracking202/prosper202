<?php

declare(strict_types=1);

namespace Tests\Spend\OpenAi;

use PHPUnit\Framework\TestCase;
use Prosper202\AdPlatforms\OpenAiAds\AdvertiserApi;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Spend\OpenAi\InsightsClient;
use Prosper202\Spend\OpenAi\SpendConnection;
use Prosper202\Spend\OpenAi\SpendConnections;
use Prosper202\Spend\OpenAi\SpendSync;

/**
 * The ChatGPT Ads spend sync against a real server (CLAUDE.md #9), with
 * OpenAI's answers from tests/fixtures/openai-ads (shaped like its OpenAPI
 * spec; nothing leaves the process): off until turned on, 30 days on the
 * first run and 72 hours after, every page followed, each hour written
 * through the spend ledger, another currency refused by name, a 429 left
 * alone, and an unreadable row left out by name while the rest is kept.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes user 6401's rows.
 *
 * @group integration
 */
final class SpendSyncIntegrationTest extends TestCase
{
    private const USER = 6401;
    private const OTHER = 6402;
    private const CONNECTION = 64001;
    private const KEY = 'sk-adv-sync-test';
    private const NOW = 1794300000;

    private static ?\mysqli $db = null;

    /** @var list<string> */
    private array $urls = [];

    /** @var list<string> the conversion insights requests' bodies */
    private array $bodies = [];

    /** @var list<array<string, mixed>> */
    private array $conversionAnswers = [];

    /** @var list<array<string, mixed>> */
    private array $answers = [];

    /** @var array<int, SpendConnection> */
    private array $live = [];

    /** @var array<string, mixed>|null the page answered once $answers run out, for a pull that never ends */
    private ?array $repeat = null;

    /** @var string|null a key whose every request throws, as a fault below the client would */
    private ?string $throwFor = null;

    /** @var list<array{int, int, string}> the connections marked key_refused: account, connection, why */
    private array $marked = [];

    /** @var list<array{int, int}> the connections marked connected again after a run OpenAI answered: account, connection */
    private array $accepted = [];

    /** @var (\Closure(array{start: int, end: int}): ?string)|null a page's body by its window, before $answers */
    private ?\Closure $pageFor = null;

    /** @var (\Closure(array{start: int, end: int}): ?list<array<string, mixed>>)|null the conversion rows of a window (null: refused), before $conversionAnswers */
    private ?\Closure $conversionsFor = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) {'
                . ' return $sql === null ? null : $dbOrSql->query($sql); }');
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
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        $db->query("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'ss$u', user_email = 'ss$u@example.com',"
                . " user_dash_email = '', user_pass = 'x', user_timezone = 'UTC', user_time_register = 0,"
                . " install_hash = '', user_hash = ''");
            self::q("INSERT INTO 202_users_pref SET user_id = $u, user_account_currency = 'USD'");
        }
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY)];
        $this->urls = [];
        $this->answers = [];
        $this->bodies = [];
        $this->conversionAnswers = [];
        $this->repeat = null;
        $this->throwFor = null;
        $this->marked = [];
        $this->accepted = [];
        $this->pageFor = null;
        $this->conversionsFor = null;
    }

    private static function q(string $sql): void
    {
        if (self::$db->query($sql) === false) {
            throw new \RuntimeException(self::$db->error . ' in ' . $sql);
        }
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            foreach (['202_ad_connections', '202_spend_ledger', '202_ad_spend_sync', '202_ad_platform_conversions', '202_dataengine', '202_ppc_networks', '202_users_pref', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $u");
            }
            self::q('DELETE FROM 202_ppc_network_variables WHERE ppc_variable_id IN (64401, 64402)');
            self::q('DELETE FROM 202_custom_variables WHERE custom_variable_id IN (644001, 644002, 644003, 644004)');
            self::q('DELETE FROM 202_variable_sets2 WHERE variable_set_id IN (644001, 644002, 644003, 644004)');
        }
    }

    private function sync(int $now = self::NOW, int $budget = SpendSync::PAGE_BUDGET, ?\Closure $clock = null): SpendSync
    {
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.20'], '203.0.113.0/24');
        $transport = function (array $options): array {
            if ($this->throwFor !== null && in_array('Authorization: Bearer ' . $this->throwFor, $options[CURLOPT_HTTPHEADER], true)) {
                throw new \RuntimeException('the transport broke');
            }
            $this->urls[] = (string) $options[CURLOPT_URL];
            if (str_contains((string) $options[CURLOPT_URL], '/conversions/insights')) {
                $this->bodies[] = (string) ($options[CURLOPT_POSTFIELDS] ?? '');
                if ($this->conversionsFor !== null) {
                    $rows = ($this->conversionsFor)(json_decode(json_decode($this->bodies[array_key_last($this->bodies)], true)['time_ranges'][0], true));
                    if ($rows === null) {
                        return ['status' => 400, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null,
                            'body' => (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/openai-ads/error-invalid-request.json')];
                    }

                    return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null,
                        'body' => (string) json_encode(['object' => 'list', 'data' => $rows, 'count' => count($rows)])];
                }

                return (array_shift($this->conversionAnswers) ?? ['body' => '{"object":"list","data":[],"count":0}'])
                    + ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null, 'body' => ''];
            }

            $body = $this->pageFor === null ? null : ($this->pageFor)(self::window((string) $options[CURLOPT_URL]));
            if ($body !== null) {
                return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null, 'body' => $body];
            }

            return (array_shift($this->answers) ?? $this->repeat ?? ['body' => '{"object":"list","data":[],"count":0,"first_id":null,"last_id":null,"has_more":false}'])
                + ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null, 'body' => ''];
        };
        $connections = $this->connections($this->live);

        return new SpendSync(new Connection(self::$db), $connections, new InsightsClient(new AdvertiserApi(new WebhookSender($guard, $transport))), $clock ?? static fn (): int => $now, $budget);
    }

    /** @param array<int, SpendConnection> $live */
    private function connections(array $live): SpendConnections
    {
        $marked = &$this->marked;
        $accepted = &$this->accepted;

        return new class ($live, $marked, $accepted) implements SpendConnections {
            /**
             * @param array<int, SpendConnection> $live
             * @param list<array{int, int, string}> $marked
             * @param list<array{int, int}> $accepted
             */
            public function __construct(private array $live, private array &$marked, private array &$accepted)
            {
            }

            public function keyRefused(int $userId, int $connectionId, string $why, int $now): void
            {
                $this->marked[] = [$userId, $connectionId, $why];
            }

            public function keyAccepted(int $userId, int $connectionId, int $now): void
            {
                $this->accepted[] = [$userId, $connectionId];
            }

            public function find(int $userId, int $connectionId): ?SpendConnection
            {
                $c = $this->live[$connectionId] ?? null;

                return $c !== null && $c->userId === $userId ? $c : null;
            }

            public function ofAccount(int $userId): array
            {
                $out = [];
                foreach ($this->live as $id => $c) {
                    if ($c->userId === $userId) {
                        $out[$id] = $c->accountRef;
                    }
                }

                return $out;
            }
        };
    }

    /** @return array{start: int, end: int} */
    private static function window(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $range = json_decode($query['time_ranges'][0], true);

        return ['start' => $range['start'], 'end' => $range['end']];
    }

    private function pages(int $hour): void
    {
        $this->answers[] = ['body' => InsightsClientTest::fixture('insights-hourly-page-1.json', $hour)];
        $this->answers[] = ['body' => InsightsClientTest::fixture('insights-hourly-page-2.json', $hour)];
    }

    /** @return array<string, array<string, string>> ad@hour => row */
    private static function ledger(): array
    {
        $out = [];
        $result = self::$db->query('SELECT ad_ref, hour_start, campaign_ref, ad_group_ref, impressions, platform_clicks, spend, currency, account_ref'
            . ' FROM 202_spend_ledger WHERE user_id = ' . self::USER . ' ORDER BY hour_start, ad_ref');
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            $out[$row['ad_ref'] . '@' . $row['hour_start']] = $row;
        }

        return $out;
    }

    public function testNothingIsPulledUntilTheSyncIsTurnedOn(): void
    {
        self::assertSame(['synced' => 0, 'incomplete' => 0, 'failed' => 0, 'rows' => 0], $this->sync()->runDue(self::NOW + 60));
        self::assertSame([], $this->urls);
        self::assertFalse($this->sync()->status(self::USER)[0]['enabled']);

        // Turned on and off again: still nothing.
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->sync()->setEnabled(self::USER, self::CONNECTION, false);
        self::assertSame(['synced' => 0, 'incomplete' => 0, 'failed' => 0, 'rows' => 0], $this->sync()->runDue(self::NOW + 60));
        self::assertSame([], $this->urls);
    }

    public function testTheFirstRunReadsThirtyDaysAndLaterRunsTheTrailingSeventyTwoHours(): void
    {
        $hour = self::NOW - self::NOW % 3600 - 7200;
        self::assertTrue($this->sync()->setEnabled(self::USER, self::CONNECTION, true));
        $this->pages($hour);
        $done = $this->sync()->runDue(self::NOW + 60);

        self::assertSame(1, $done['synced'], (string) json_encode($this->sync()->status(self::USER)));
        $pages = array_values(array_filter($this->urls, static fn (string $u): bool => str_contains($u, '/ad_account/insights')));
        // A day at a time, oldest first, from 30 days back to now; the first
        // day's two pages (the fixtures) followed by its cursor.
        $windows = array_map(self::window(...), $pages);
        self::assertSame(self::NOW - self::NOW % 3600 - 30 * 86400, $windows[0]['start']);
        self::assertSame($windows[0], $windows[1], 'the second page of the same day');
        self::assertStringContainsString('after=' . rawurlencode("start=$hour:end=" . ($hour + 3600) . ':entity_id=ad_502'), $pages[1]);
        $days = array_slice($windows, 1);
        foreach ($days as $i => $w) {
            self::assertLessThanOrEqual(86400, $w['end'] - $w['start']);
            if ($i > 0) {
                self::assertSame($days[$i - 1]['end'], $w['start'], 'contiguous');
            }
        }
        self::assertSame(self::NOW, $days[array_key_last($days)]['end']);

        $ledger = self::ledger();
        self::assertSame(["ad_501@$hour", "ad_502@$hour", 'ad_501@' . ($hour + 3600), 'ad_503@' . ($hour + 3600)], array_keys($ledger));
        self::assertSame(['11.250000', '700', '22', 'cmpn_101', 'adgrp_201', 'adacct_demo', 'USD'], [
            $ledger["ad_501@$hour"]['spend'], $ledger["ad_501@$hour"]['impressions'], $ledger["ad_501@$hour"]['platform_clicks'],
            $ledger["ad_501@$hour"]['campaign_ref'], $ledger["ad_501@$hour"]['ad_group_ref'], $ledger["ad_501@$hour"]['account_ref'],
            $ledger["ad_501@$hour"]['currency'],
        ]);
        // ad_503's 0.1234567 has seven decimals: rounded half up, kept.
        self::assertSame('0.123457', $ledger['ad_503@' . ($hour + 3600)]['spend']);
        $state = $this->sync()->status(self::USER)[0];
        self::assertSame(self::NOW, $state['backfilled_at']);
        self::assertSame(self::NOW, $state['last_success_at']);
        self::assertTrue($state['complete']);
        self::assertSame(4, $state['last_rows']);
        self::assertNull($state['last_error']);
        self::assertNull($state['last_note']);
        self::assertNull($state['left_out']);
        self::assertNull($state['pending_from']);

        // The next hour: 72 hours back, and a settled hour replaces its row.
        $this->urls = [];
        $later = self::NOW + 3600;
        $this->answers[] = ['body' => str_replace('"spend": 11.25', '"spend": 12.5', InsightsClientTest::fixture('insights-hourly-page-1.json', $hour))];
        $this->answers[] = ['body' => InsightsClientTest::fixture('insights-hourly-page-2.json', $hour)];
        $this->sync($later)->runDue($later + 60);
        self::assertSame(['start' => $later - $later % 3600 - 72 * 3600, 'end' => $later - $later % 3600 - 48 * 3600], self::window($this->urls[0]));
        $ledger = self::ledger();
        self::assertCount(4, $ledger, 'replaced, not added');
        self::assertSame('12.500000', $ledger["ad_501@$hour"]['spend']);
    }

    public function testAnAdAccountInAnotherCurrencyIsRefusedByNameAndNothingIsPulled(): void
    {
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'EUR', self::KEY)];
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $done = $this->sync()->runDue(self::NOW + 60);

        self::assertSame(1, $done['failed']);
        self::assertSame([], $this->urls, 'nothing asked of OpenAI');
        self::assertSame([], self::ledger());
        $state = $this->sync()->status(self::USER)[0];
        self::assertStringContainsString('billed in EUR and this Prosper202 account records money in USD', (string) $state['last_error']);
        self::assertNull($state['backfilled_at']);
    }

    public function testA429LeavesTheConnectionAloneForAnHourThenTwo(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->answers[] = ['status' => 429, 'body' => '{}'];
        $this->sync()->runDue(self::NOW + 60);
        $state = $this->sync()->status(self::USER)[0];
        self::assertSame(self::NOW + 3600, $state['retry_after']);
        self::assertStringContainsString('429', (string) $state['last_error']);

        $this->urls = [];
        self::assertSame(0, $this->sync(self::NOW + 1800)->runDue(self::NOW + 1860)['synced'] + count($this->urls), 'left alone');

        $this->answers[] = ['status' => 429, 'body' => '{}'];
        $this->sync(self::NOW + 3600)->runDue(self::NOW + 3660);
        self::assertSame(self::NOW + 3600 + 7200, $this->sync()->status(self::USER)[0]['retry_after']);

        // A run that gets through clears the back-off.
        $this->sync(self::NOW + 3600 + 7200)->runDue(self::NOW + 3600 + 7260);
        $state = $this->sync()->status(self::USER)[0];
        self::assertNull($state['retry_after']);
        self::assertNull($state['last_error']);
    }

    public function testAConnectionThatIsGoneTurnsItsSyncOff(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->live = [];
        // Another account's connection by the same id is not this sync's.
        $this->live[self::CONNECTION] = new SpendConnection(self::CONNECTION, self::OTHER, 'adacct_other', 'USD', 'sk-other');
        self::assertSame(1, $this->sync()->runDue(self::NOW + 60)['failed']);
        self::assertSame([], $this->urls);
        $row = self::$db->query('SELECT enabled, last_error FROM 202_ad_spend_sync WHERE connection_id = ' . self::CONNECTION)->fetch_assoc();
        self::assertSame('0', $row['enabled']);
        self::assertStringContainsString('was removed', (string) $row['last_error']);
        self::assertFalse($this->sync()->setEnabled(self::USER, self::CONNECTION, true), 'not this account\'s to turn on');
    }

    public function testPlatformConversionsAreReadPerAdAndDayBesideProsper202s(): void
    {
        $hour = self::NOW - self::NOW % 3600 - 7200;
        $day = gmdate('Y-m-d', $hour);
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY, 'UTC')];
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->pages($hour);
        $this->conversionAnswers[] = ['status' => 413, 'body' => '{}'];
        $this->conversionAnswers[] = ['body' => str_replace('@D0@', $day, (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/openai-ads/conversions-daily.json'))];
        $this->sync()->runDue(self::NOW + 60);

        // Asked daily, per ad, over whole UTC days; a 413 asks again for fewer ads.
        self::assertCount(4, $this->bodies);
        $first = json_decode($this->bodies[0], true);
        self::assertSame(['ad', 'daily', true], [$first['aggregation_level'], $first['time_granularity'], $first['group_by_entity']]);
        self::assertSame(['ad_501', 'ad_502', 'ad_503'], $first['entity_ids']);
        $range = json_decode($first['time_ranges'][0], true);
        self::assertSame(0, $range['start'] % 86400);
        self::assertSame(['ad_501'], json_decode($this->bodies[1], true)['entity_ids'], 'halved after the 413');

        self::assertSame(['openai_ads'], array_column(self::$db->query('SELECT DISTINCT platform FROM 202_spend_ledger WHERE user_id = ' . self::USER)->fetch_all(MYSQLI_ASSOC), 'platform'));

        // A click of the ChatGPT Ads source and one of another source both
        // carried ad_501 that day and converted: only the first is OpenAI's
        // ad (LedgerCost::SOURCE_PLATFORMS), as for its spend.
        foreach ([[64401, 'chatgpt_ads', 644001, 6440001], [64402, '', 644002, 6440002]] as [$network, $mark, $set, $click]) {
            self::q("INSERT INTO 202_ppc_networks SET ppc_network_id = $network, user_id = " . self::USER . ", ppc_network_name = 'Source $network',"
                . " ppc_network_platform = '$mark', ppc_network_time = 0");
            self::q("INSERT INTO 202_ppc_network_variables SET ppc_variable_id = $network, ppc_network_id = $network, name = 'ad_id', parameter = 'ad_id', placeholder = '{ad_id}'");
            self::q("INSERT INTO 202_custom_variables SET custom_variable_id = $set, ppc_variable_id = $network, variable = 'ad_501'");
            self::q("INSERT INTO 202_variable_sets2 SET variable_set_id = $set, variables = '$set'");
            self::q('INSERT INTO 202_dataengine SET user_id = ' . self::USER . ", click_id = $click, click_time = " . ($hour + 60)
                . ", ppc_network_id = $network, ppc_account_id = 1, aff_campaign_id = 1, landing_page_id = 0, keyword_id = 0,"
                . " variable_set_id = '$set', clicks = 1, click_out = 1, leads = 1, click_lead = 1, click_filtered = 0,"
                . ' click_bot = 0, payout = 10, income = 10, cost = 0.1');
        }
        $read = (new \Prosper202\Spend\PlatformConversions(new Connection(self::$db)))->read(self::USER, $day, $day, null, 50);
        $byAd = array_column($read['rows'], null, 'ad_ref');
        self::assertSame([3, 2, 1, 129.5, 'USD'], [$byAd['ad_501']['platform_conversions'], $byAd['ad_501']['click_through'],
            $byAd['ad_501']['view_through'], $byAd['ad_501']['sales'], $byAd['ad_501']['sales_currency']]);
        self::assertNull($byAd['ad_502']['sales']);
        self::assertSame([1, 0], [$byAd['ad_501']['prosper202_conversions'], $byAd['ad_502']['prosper202_conversions']]);
        self::assertStringContainsString("conversion row(s) OpenAI sent were left out: row 2: ad ad_501: date is not a day", (string) $this->sync()->status(self::USER)[0]['last_note']);
    }

    /**
     * Prosper202's side of a platform row counts the clicks the ledger tie
     * gives that ad (LedgerCost::sets(): case and trailing spaces do not
     * count), whichever spelling the click carried; a click of an unmarked
     * source in an account with a ChatGPT Ads source is not OpenAI's, in
     * any spelling.
     */
    public function testProsper202sCountMatchesTheTieForACaseOrSpaceVariantAd(): void
    {
        $hour = self::NOW - self::NOW % 3600 - 7200;
        $day = gmdate('Y-m-d', $hour);
        foreach (['ad_301', 'ad_302', 'ad_303', 'AD_304'] as $ad) {
            self::q('INSERT INTO 202_ad_platform_conversions SET user_id = ' . self::USER . ", platform = 'openai_ads', account_ref = 'adacct_demo',"
                . " ad_ref = '$ad', day = '$day', timezone = 'UTC', conversions = 5, updated_at = 0");
        }
        // [source, its mark, set, click, the ad as the click carried it]
        $clicks = [[64401, 'chatgpt_ads', 644001, 6440001, 'AD_301'], [64401, 'chatgpt_ads', 644002, 6440002, 'ad_302 '],
            [64402, '', 644003, 6440003, 'AD_303'], [64401, 'chatgpt_ads', 644004, 6440004, 'ad_304']];
        foreach ([64401 => 'chatgpt_ads', 64402 => ''] as $network => $mark) {
            self::q("INSERT INTO 202_ppc_networks SET ppc_network_id = $network, user_id = " . self::USER . ", ppc_network_name = 'Source $network',"
                . " ppc_network_platform = '$mark', ppc_network_time = 0");
            self::q("INSERT INTO 202_ppc_network_variables SET ppc_variable_id = $network, ppc_network_id = $network, name = 'ad_id', parameter = 'ad_id', placeholder = '{ad_id}'");
        }
        foreach ($clicks as [$network, , $set, $click, $ad]) {
            self::q("INSERT INTO 202_custom_variables SET custom_variable_id = $set, ppc_variable_id = $network, variable = '$ad'");
            self::q("INSERT INTO 202_variable_sets2 SET variable_set_id = $set, variables = '$set'");
            self::q('INSERT INTO 202_dataengine SET user_id = ' . self::USER . ", click_id = $click, click_time = " . ($hour + 60)
                . ", ppc_network_id = $network, ppc_account_id = 1, aff_campaign_id = 1, landing_page_id = 0, keyword_id = 0,"
                . " variable_set_id = '$set', clicks = 1, click_out = 1, leads = 1, click_lead = 1, click_filtered = 0,"
                . ' click_bot = 0, payout = 10, income = 10, cost = 0.1');
        }
        $read = (new \Prosper202\Spend\PlatformConversions(new Connection(self::$db)))->read(self::USER, $day, $day, null, 50);
        $ours = array_column($read['rows'], 'prosper202_conversions', 'ad_ref');
        self::assertSame(['AD_304' => 1, 'ad_301' => 1, 'ad_302' => 1, 'ad_303' => 0], $ours);
    }

    public function testSalesWithMoreDecimalsThanTheColumnAreRoundedAndTheRowKept(): void
    {
        $hour = self::NOW - self::NOW % 3600 - 7200;
        $day = gmdate('Y-m-d', $hour);
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->pages($hour);
        $this->conversionAnswers[] = ['body' => (string) json_encode(['object' => 'list', 'data' => [
            ['entity_id' => 'ad_501', 'date' => $day, 'conversions' => 4, 'click_through_conversions' => 3, 'view_through_conversions' => 1,
                'order_created_attributed_sales' => '12.3456789', 'order_created_attributed_sales_currency' => 'USD'],
            ['entity_id' => 'ad_502', 'date' => $day, 'conversions' => 1, 'order_created_attributed_sales' => '0.0000005',
                'order_created_attributed_sales_currency' => 'USD'],
        ]])];
        $this->sync()->runDue(self::NOW + 60);

        $stored = self::$db->query('SELECT ad_ref, conversions, click_through, sales FROM 202_ad_platform_conversions WHERE user_id = ' . self::USER . ' ORDER BY ad_ref')->fetch_all(MYSQLI_ASSOC);
        self::assertSame([['ad_ref' => 'ad_501', 'conversions' => '4', 'click_through' => '3', 'sales' => '12.345679'],
            ['ad_ref' => 'ad_502', 'conversions' => '1', 'click_through' => null, 'sales' => '0.000001']], $stored);
        self::assertStringNotContainsString('conversion row', (string) $this->sync()->status(self::USER)[0]['last_note']);
    }

    public function testTheConversionsWindowEndsAtTheLastMidnightNotInTheFuture(): void
    {
        $zone = 'America/New_York';
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY, $zone)];
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->pages(self::NOW - self::NOW % 3600 - 7200);
        $this->sync()->runDue(self::NOW + 60);

        $range = json_decode(json_decode($this->bodies[0], true)['time_ranges'][0], true);
        $midnight = (new \DateTimeImmutable('@' . self::NOW))->setTimezone(new \DateTimeZone($zone))->setTime(0, 0)->getTimestamp();
        self::assertSame($midnight, $range['end'], 'the last local midnight, a whole day and not after now');
        self::assertLessThanOrEqual(self::NOW, $range['end']);
        self::assertSame('00:00:00', (new \DateTimeImmutable('@' . $range['start']))->setTimezone(new \DateTimeZone($zone))->format('H:i:s'), 'whole days');
    }

    public function testRetryAfterLongerThanTheBackOffIsWaitedOut(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->answers[] = ['status' => 429, 'body' => '{}', 'retry_after' => '10800'];
        $this->sync()->runDue(self::NOW + 60);
        self::assertSame(self::NOW + 10800, $this->sync()->status(self::USER)[0]['retry_after'], 'Retry-After, over the first hour');

        $later = self::NOW + 10800;
        $this->answers[] = ['status' => 429, 'body' => '{}', 'retry_after' => gmdate('D, d M Y H:i:s \\G\\M\\T', $later + 60)];
        $this->sync($later)->runDue($later + 60);
        self::assertSame($later + 7200, $this->sync()->status(self::USER)[0]['retry_after'], 'the back-off, over a shorter Retry-After');
    }

    public function testOneConnectionsFaultIsRecordedOnItAndTheNextStillRuns(): void
    {
        $this->live = [
            self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_broken', 'USD', 'sk-adv-broken-key'),
            self::CONNECTION + 1 => new SpendConnection(self::CONNECTION + 1, self::USER, 'adacct_demo', 'USD', self::KEY),
        ];
        $this->throwFor = 'sk-adv-broken-key';
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->sync()->setEnabled(self::USER, self::CONNECTION + 1, true);
        $this->pages(self::NOW - self::NOW % 3600 - 7200);

        self::assertSame(['synced' => 1, 'incomplete' => 0, 'failed' => 1, 'rows' => 4], $this->sync()->runDue(self::NOW + 60));
        $states = array_column($this->sync()->status(self::USER), null, 'connection_id');
        self::assertSame('the run stopped: RuntimeException: the transport broke', $states[self::CONNECTION]['last_error']);
        self::assertSame(self::NOW, $states[self::CONNECTION]['last_run_at']);
        self::assertNull($states[self::CONNECTION + 1]['last_error']);
        self::assertCount(4, self::ledger());
    }

    public function testACursorOpenAiAlreadyGaveStopsThePull(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->repeat = ['body' => InsightsClientTest::fixture('insights-hourly-page-1.json', self::NOW - self::NOW % 3600 - 7200)];
        self::assertSame(1, $this->sync()->runDue(self::NOW + 60)['failed']);
        self::assertStringContainsString('handed back a cursor it had already given', (string) $this->sync()->status(self::USER)[0]['last_error']);
        self::assertCount(2, array_filter($this->urls, static fn (string $u): bool => str_contains($u, '/ad_account/insights')), 'stopped at the first repeat');
    }

    /** @return iterable<string, array{int, string}> */
    public static function conversionFailuresThatFailTheRun(): iterable
    {
        yield 'rate limited' => [429, 'OpenAI answered 429'];
        yield 'key refused' => [401, 'refused the Advertiser API key'];
    }

    /** @dataProvider conversionFailuresThatFailTheRun */
    public function testAConversions429OrRefusedKeyFailsTheRunAsTheSpendPullWould(int $status, string $said): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->pages(self::NOW - self::NOW % 3600 - 7200);
        $this->conversionAnswers[] = ['status' => $status, 'body' => '{}'];
        self::assertSame(1, $this->sync()->runDue(self::NOW + 60)['failed']);
        $state = $this->sync()->status(self::USER)[0];
        self::assertStringContainsString($said, (string) $state['last_error']);
        self::assertStringNotContainsString('conversions not read', (string) $state['last_note']);
        self::assertSame(self::NOW + 3600, $state['retry_after'], 'both wait an hour');
        self::assertSame($status === 401 ? [[self::USER, self::CONNECTION]] : [], array_map(static fn (array $m): array => [$m[0], $m[1]], $this->marked));
    }

    public function testConversionsOpenAiRefusesAreANoteAndTheSpendStands(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->pages(self::NOW - self::NOW % 3600 - 7200);
        $this->conversionAnswers[] = ['status' => 400, 'body' => (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/openai-ads/error-invalid-request.json')];
        self::assertSame(['synced' => 0, 'incomplete' => 1, 'failed' => 0, 'rows' => 4], $this->sync()->runDue(self::NOW + 60));
        $state = $this->sync()->status(self::USER)[0];
        self::assertNull($state['last_error']);
        self::assertStringContainsString('conversions not read: OpenAI answered 400: time_ranges must not be in the future', (string) $state['last_note']);
        self::assertFalse($state['complete'], 'OpenAI\'s conversions are still to be read');
        self::assertNull($state['last_success_at']);
        self::assertCount(4, self::ledger());

        // The next run reads them, and is complete.
        self::assertSame(1, $this->sync(self::NOW + 3600)->runDue(self::NOW + 3700)['synced']);
        self::assertTrue($this->sync()->status(self::USER)[0]['complete']);
    }

    /** @return iterable<string, array{0: int}> */
    public static function daysASaleTakes(): iterable
    {
        yield 'a sale the day after' => [1];
        yield 'a sale six days after' => [6];
        yield 'a sale twenty days after' => [20];
    }

    /**
     * OpenAI dates a conversion by the ad's click, up to 30 days before the sale: however long the sale took, its
     * count reaches the click's day beside Prosper202's.
     *
     * @dataProvider daysASaleTakes
     */
    public function testASaleDaysAfterItsClickReachesTheClicksDay(int $days): void
    {
        $hour = self::NOW - self::NOW % 86400 - 86400 + 36000;
        $day = gmdate('Y-m-d', $hour);
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY, 'UTC')];
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->pageFor = static fn (array $w): string => self::pageOf($hour, $w['start'] <= $hour && $hour < $w['end'] ? ['1'] : []);
        $count = 1;
        $this->conversionsFor = static fn (array $w): array => $w['start'] <= $hour && $hour < $w['end']
            ? [['entity_id' => 'ad_501', 'date' => $day, 'conversions' => $count]] : [];
        $stored = static fn (): int => (int) self::$db->query('SELECT conversions FROM 202_ad_platform_conversions WHERE user_id = ' . self::USER)->fetch_row()[0];

        for ($now = self::NOW; $now < self::NOW + $days * 86400; $now += 6 * 3600) {
            $this->sync($now)->runDue($now + 60);
        }
        self::assertSame(1, $stored());
        $count = 3;
        $this->conversionsFor = static fn (array $w): array => $w['start'] <= $hour && $hour < $w['end']
            ? [['entity_id' => 'ad_501', 'date' => $day, 'conversions' => $count]] : [];
        for ($end = $now + 86400; $now <= $end; $now += 6 * 3600) {
            self::assertSame(1, $this->sync($now)->runDue($now + 60)['synced']);
        }
        self::assertSame(3, $stored());
    }

    /** Setup › Traffic Sources says what a run has still to read, and nothing once it is read. */
    public function testTheTrafficSourcesCardSaysWhatIsStillToBeRead(): void
    {
        require_once dirname(__DIR__, 3) . '/202-config/functions-ui.php';
        require_once dirname(__DIR__, 3) . '/tracking202/setup/_includes/setup_ui.php';
        require_once dirname(__DIR__, 3) . '/tracking202/setup/_includes/spend_sync_card.php';
        $account = ['ref' => 'adacct_demo', 'name' => 'Northwind Outfitters', 'currency' => 'USD', 'timezone' => 'UTC'];
        $id = (int) (new \Prosper202\AdPlatforms\AdConnectionStore(new Connection(self::$db)))
            ->create(self::USER, SpendSync::PLATFORM, null, $account, ['advertiser_api_key' => self::KEY], self::NOW)['connection_id'];
        $this->live = [$id => new SpendConnection($id, self::USER, 'adacct_demo', 'USD', self::KEY, 'UTC')];
        $this->sync()->setEnabled(self::USER, $id, true);
        $this->pageFor = static fn (array $w): string => self::pageOf($w['start'], ['1']);
        $this->conversionAnswers[] = ['status' => 400, 'body' => (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/openai-ads/error-invalid-request.json')];
        $this->sync()->runDue(self::NOW + 60);
        $card = p202_spend_sync_card(self::$db, self::USER, '/', 'token');
        self::assertStringContainsString('Not complete yet: conversions not read: OpenAI answered 400', $card);

        $this->sync(self::NOW + 3600)->runDue(self::NOW + 3700);
        $card = p202_spend_sync_card(self::$db, self::USER, '/', 'token');
        self::assertStringContainsString('Pulling spend hourly', $card);
        self::assertStringNotContainsString('Not complete yet', $card);
    }

    /** The whole 30 days are asked for once a day; the runs between ask only for the trailing days. */
    public function testTheThirtyDaysOfConversionsAreReadAgainOnceADay(): void
    {
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY, 'UTC')];
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->pageFor = static fn (array $w): string => self::pageOf($w['start'], ['1']);
        $midnight = self::NOW - self::NOW % 86400 + 86400;
        $asked = [];
        foreach ([self::NOW, $midnight + 600, $midnight + 4200, $midnight + 7800, $midnight + 86400 + 600] as $now) {
            $this->bodies = [];
            $this->sync($now)->runDue($now + 60);
            self::assertCount(1, $this->bodies, 'one request a run for a few ads');
            $range = json_decode(json_decode($this->bodies[0], true)['time_ranges'][0], true);
            $asked[] = intdiv($range['end'] - $range['start'], 86400);
        }
        self::assertSame([30, 30, 3, 3, 30], $asked);
    }

    /** A day's first run that breaks off before the conversions leaves the 30 days owed to the next. */
    public function testADaysFirstRunThatFailsLeavesTheThirtyDaysToTheNext(): void
    {
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY, 'UTC')];
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->pageFor = static fn (array $w): string => self::pageOf($w['start'], ['1']);
        $this->sync()->runDue(self::NOW + 60);
        $first = self::NOW - self::NOW % 86400 + 86400 + 600;
        $this->throwFor = self::KEY;
        self::assertSame(1, $this->sync($first)->runDue($first + 60)['failed']);
        $this->throwFor = null;

        $this->bodies = [];
        self::assertSame(1, $this->sync($first + 3600)->runDue($first + 3700)['synced']);
        $range = json_decode(json_decode($this->bodies[0], true)['time_ranges'][0], true);
        self::assertSame(30, intdiv($range['end'] - $range['start'], 86400));
        self::assertNull(self::row()['conversions_from']);
    }

    /** @return iterable<string, array{0: bool, 1: string}> */
    public static function whatStopsARun(): iterable
    {
        yield 'its page budget' => [true, 'stopped after 35 page(s), the most one run reads'];
        yield 'its time limit' => [false, 'stopped at the run\'s time limit'];
    }

    /**
     * An account with many ads reads their conversions in requests of at most 2000 rows and 500 ads, within the run's
     * page budget and time limit: a run stopped among them is not complete, and the next goes on from the last day read.
     *
     * @dataProvider whatStopsARun
     */
    public function testManyAdsConversionsAreReadWithinTheRunsBudgetAndGoOnInTheNext(bool $byPages, string $why): void
    {
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY, 'UTC')];
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $ads = array_fill(0, 600, '1');
        $this->pageFor = static fn (array $w): string => self::pageOf($w['start'], $w['end'] === self::NOW ? $ads : []);
        $clock = self::NOW;
        // 31 pages of spend, a day each, then the conversions.
        $this->conversionsFor = static function (array $w) use (&$clock): array {
            $clock += 20;

            return [];
        };
        $sync = $this->sync(self::NOW, $byPages ? 35 : SpendSync::PAGE_BUDGET, static function () use (&$clock): int {
            return $clock;
        });
        $run = function () use ($sync, $byPages, &$clock): array {
            return $sync->run($this->live[self::CONNECTION], $byPages ? null : $clock + 70);
        };

        $result = $run();
        self::assertFalse($result['complete']);
        self::assertStringContainsString($why, (string) $result['note']);
        self::assertStringContainsString('OpenAI\'s conversions are read through', (string) $result['note']);
        $state = $this->sync()->status(self::USER)[0];
        self::assertSame([false, null], [$state['complete'], $state['pending_from']], 'the spend was read, the conversions are not');
        self::assertCount(4, $this->bodies);
        $read = [];
        for ($runs = 1; !$result['complete'] && $runs < 10; $runs++) {
            $result = $run();
        }
        self::assertTrue($result['complete']);
        self::assertNull(self::row()['conversions_from']);
        foreach ($this->bodies as $body) {
            $body = json_decode($body, true);
            $range = json_decode($body['time_ranges'][0], true);
            $span = intdiv($range['end'] - $range['start'], 86400);
            self::assertLessThanOrEqual(500, count($body['entity_ids']));
            self::assertLessThanOrEqual(2000, $span * count($body['entity_ids']));
            for ($d = $range['start']; $d < $range['end']; $d += 86400) {
                foreach ($body['entity_ids'] as $ad) {
                    $read[$d][$ad] = true;
                }
            }
        }
        self::assertCount(30, $read, 'every whole day of the 30');
        self::assertSame([600], array_values(array_unique(array_map('count', $read))), 'for every ad');
    }

    /**
     * One page of $spends for ad_501.. at $hour, as OpenAI's JSON writes
     * them (a value given as a string is written raw: a JSON number).
     *
     * @param list<string> $spends JSON texts
     */
    private static function pageOf(int $hour, array $spends): string
    {
        $rows = [];
        foreach ($spends as $i => $spend) {
            $ad = 'ad_' . (501 + $i);
            $rows[] = '{"id":"start=' . $hour . ':' . $ad . '","start_time":' . $hour . ',"end_time":' . ($hour + 3600)
                . ',"campaign_id":"cmpn_101","ad_group_id":"adgrp_201","ad_id":"' . $ad . '","impressions":10,"clicks":1,"spend":' . $spend . '}';
        }

        return '{"object":"list","data":[' . implode(',', $rows) . '],"has_more":false,"last_id":null}';
    }

    /** @return iterable<string, array{string, string}> */
    public static function spendTheLedgerStillRefuses(): iterable
    {
        yield 'negative' => ['-1.5', 'spend must be an amount of at least 0'];
        yield 'null' => ['null', 'spend'];
        yield 'boolean' => ['true', 'spend must be an amount'];
        yield 'over ten digits' => ['1e15', 'spend must be an amount'];
        yield 'exponent text' => ['"1e2"', 'spend must be an amount'];
    }

    /**
     * Spend with more than six decimals is rounded half up from its text;
     * a row still refused keeps the run incomplete, is named in left_out,
     * and its hour is read again by later runs until it reads cleanly. The
     * forward read is not held back by it: the backfill is done.
     *
     * @dataProvider spendTheLedgerStillRefuses
     */
    public function testARowLeftOutKeepsTheRunIncompleteUntilItsHourIsReadAgainCleanly(string $bad, string $why): void
    {
        $hour = self::NOW - self::NOW % 3600 - 7200;
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->answers[] = ['body' => self::pageOf($hour, ['5e-7', '1.23456789', '"1.0000005"', $bad])];

        $done = $this->sync()->runDue(self::NOW + 60);
        self::assertSame(['synced' => 0, 'incomplete' => 1, 'failed' => 0, 'rows' => 3], $done);
        $spend = array_column(self::ledger(), 'spend', 'ad_ref');
        self::assertSame(['ad_501' => '0.000001', 'ad_502' => '1.234568', 'ad_503' => '1.000001'], $spend, 'rounded half up from the text');
        $state = $this->sync()->status(self::USER)[0];
        self::assertSame(self::NOW, $state['backfilled_at'], 'the 30 days were read; the hour is read again on its own');
        self::assertFalse($state['complete']);
        self::assertNull($state['last_success_at']);
        self::assertNull($state['last_error']);
        self::assertNull($state['pending_from'], 'the forward read is not held at the left-out hour (CLAUDE.md #37)');
        self::assertSame((string) $hour, self::row()['left_out_hours']);
        self::assertStringContainsString('1 row(s) of hours from ' . gmdate('Y-m-d H:i', $hour) . ' UTC were left out', (string) $state['left_out']);
        self::assertStringContainsString('ad "ad_504"', (string) $state['left_out']);
        self::assertStringContainsString($why, (string) $state['left_out']);

        // A run that does not reach the hour (it fails first) keeps the warning.
        $this->answers[] = ['status' => 503, 'body' => '{}'];
        $this->sync(self::NOW + 600)->run($this->live[self::CONNECTION]);
        self::assertStringContainsString('ad "ad_504"', (string) $this->sync()->status(self::USER)[0]['left_out']);
        self::assertSame((string) $hour, self::row()['left_out_hours']);

        // A later run reads the window it is in, then that hour again: OpenAI now sends it readably.
        $this->urls = [];
        $later = self::NOW + 3600;
        $this->pageFor = static fn (array $w): ?string => $w['start'] === $hour ? self::pageOf($hour, ['1', '2', '3', '4']) : null;
        self::assertSame(1, $this->sync($later)->runDue($later + 60)['synced']);
        $windows = array_map(self::window(...), array_values(array_filter($this->urls, static fn (string $u): bool => str_contains($u, '/ad_account/insights'))));
        self::assertSame(['start' => $hour, 'end' => $later], $windows[array_key_last($windows)], 'read again last, up to now');
        $state = $this->sync()->status(self::USER)[0];
        self::assertNull($state['left_out']);
        self::assertNull($state['pending_from']);
        self::assertNull(self::row()['left_out_hours']);
        self::assertSame($later, $state['last_success_at']);
        self::assertSame(self::NOW, $state['backfilled_at']);
        self::assertSame('4.000000', self::ledger()['ad_504@' . $hour]['spend']);
    }

    /** @return array<string, ?string> the sync row's columns status() does not show */
    private static function row(): array
    {
        return self::$db->query('SELECT left_out_hours, conversions_from, rate_limited, key_refusals, left_out, pending_from, read_to FROM 202_ad_spend_sync WHERE connection_id = '
            . self::CONNECTION)->fetch_assoc();
    }

    /**
     * The blocker of CLAUDE.md #37: a row OpenAI keeps sending unreadably in
     * the first day of the backfill, on an account whose 30 days take more
     * than one run. Every run reads further than the one before until it
     * reaches now; the backfill is then done and the warning stays, the hour
     * read again by each later run.
     */
    public function testAPersistentBadRowDoesNotHoldTheBackfillBack(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $reach = self::NOW - self::NOW % 3600 - 30 * 86400;
        $bad = $reach + 5 * 3600;
        $this->pageFor = static fn (array $w): string => $w['start'] <= $bad && $bad < $w['end'] ? self::pageOf($bad, ['2.5', '-1']) : self::pageOf($bad, []);

        $furthest = 0;
        $caughtUpAt = null;
        for ($run = 1; $run <= 12; $run++) {
            $this->urls = [];
            $result = $this->sync(self::NOW, 5)->run($this->live[self::CONNECTION]);
            $ends = array_map(static fn (string $u): int => self::window($u)['end'], array_filter($this->urls, static fn (string $u): bool => str_contains($u, '/ad_account/insights')));
            $state = $this->sync()->status(self::USER)[0];
            self::assertFalse($result['complete'], 'the row is still left out');
            self::assertNotNull($state['left_out']);
            if ($caughtUpAt === null) {
                self::assertGreaterThan($furthest, max($ends), 'run ' . $run . ' reads further than the one before');
                $furthest = max($ends);
                if ($state['pending_from'] === null) {
                    $caughtUpAt = $run;
                    self::assertSame(self::NOW, $furthest);
                    self::assertSame(self::NOW, $state['backfilled_at']);
                } else {
                    self::assertSame($result['to'], $state['pending_from']);
                    self::assertNull($state['backfilled_at']);
                }
            } else {
                self::assertSame(self::NOW, $state['backfilled_at']);
                self::assertNull($state['pending_from']);
                self::assertContains($bad, array_map(static fn (string $u): int => self::window($u)['start'], $this->urls), 'the bad hour is read again');
            }
            self::assertSame((string) $bad, self::row()['left_out_hours']);
        }
        self::assertSame(7, $caughtUpAt, '31 windows, 5 pages a run');
        self::assertSame('2.500000', self::ledger()['ad_501@' . $bad]['spend']);
    }

    /** Left-out hours are read again oldest first; one still left out goes behind the rest, so none is starved. */
    public function testALeftOutHourStillLeftOutGoesToTheBack(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $base = self::NOW - self::NOW % 3600;
        [$h1, $h2] = [$base - 10 * 86400, $base - 5 * 86400];
        self::q('UPDATE 202_ad_spend_sync SET backfilled_at = 1, read_to = ' . (self::NOW - self::NOW % 3600 - 3600) . ', left_out = \'2 row(s) left out\', left_out_hours = \'' . $h1 . ',' . $h2
            . '\' WHERE connection_id = ' . self::CONNECTION);
        $this->pageFor = static fn (array $w): string => $w['start'] === $h1 ? self::pageOf($h1, ['-1']) : self::pageOf($h2, []);

        // The trailing 72 hours are four pages; the fifth reads h1 again, still bad.
        $this->sync(self::NOW, 5)->run($this->live[self::CONNECTION]);
        self::assertSame($h2 . ',' . $h1, self::row()['left_out_hours']);
        // The next run reads h2 first: clean, so only h1 is left.
        $this->sync(self::NOW, 5)->run($this->live[self::CONNECTION]);
        self::assertSame((string) $h1, self::row()['left_out_hours']);
        self::assertNotNull($this->sync()->status(self::USER)[0]['left_out']);
    }

    /** A run reads at most REREAD_WINDOWS left-out windows again, so a poison hour costs a bounded slice an hour. */
    public function testARunReadsABoundedSliceOfLeftOutHoursAgain(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $base = self::NOW - self::NOW % 3600;
        $hours = array_map(static fn (int $d): int => $base - $d * 86400, [20, 16, 12, 8, 5]);
        self::q('UPDATE 202_ad_spend_sync SET backfilled_at = 1, read_to = ' . (self::NOW - self::NOW % 3600 - 3600) . ', left_out = \'5 row(s) left out\', left_out_hours = \'' . implode(',', $hours)
            . '\' WHERE connection_id = ' . self::CONNECTION);
        $reread = fn (): array => array_values(array_intersect($hours, array_map(static fn (string $u): int => self::window($u)['start'], $this->urls)));

        $this->sync()->run($this->live[self::CONNECTION]);
        self::assertSame(array_slice($hours, 0, SpendSync::REREAD_WINDOWS), $reread(), 'the oldest three');
        self::assertSame(implode(',', array_slice($hours, 3)), self::row()['left_out_hours']);
        self::assertFalse($this->sync()->status(self::USER)[0]['complete']);

        $this->urls = [];
        $this->sync()->run($this->live[self::CONNECTION]);
        self::assertSame(array_slice($hours, 3), $reread());
        self::assertNull(self::row()['left_out_hours']);
        $state = $this->sync()->status(self::USER)[0];
        self::assertNull($state['left_out'], 'every hour read again cleanly');
        self::assertTrue($state['complete']);
    }

    /** Some left-out hours past OpenAI's reach and some still read again: one sentence says both. */
    public function testLeftOutSaysWhichHoursAreStillReadAgain(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $base = self::NOW - self::NOW % 3600;
        [$gone, $kept] = [$base - 31 * 86400, $base - 10 * 86400];
        self::q('UPDATE 202_ad_spend_sync SET backfilled_at = 1, read_to = ' . ($base - 3600) . ", left_out = '2 row(s) left out; those hours are read again every run until OpenAI sends them readably',"
            . " left_out_hours = '$gone,$kept' WHERE connection_id = " . self::CONNECTION);
        $this->pageFor = static fn (array $w): string => $w['start'] === $kept ? self::pageOf($kept, ['-1']) : self::pageOf($kept, []);

        $this->sync()->run($this->live[self::CONNECTION]);
        $text = (string) $this->sync()->status(self::USER)[0]['left_out'];
        self::assertStringContainsString('those hours are read again every run', $text);
        self::assertStringContainsString('some of them are older than the 30 days', $text);
        self::assertSame((string) $kept, self::row()['left_out_hours']);

        // Once the rest reads cleanly, only what cannot be read again is said.
        $this->pageFor = null;
        $this->sync()->run($this->live[self::CONNECTION]);
        $text = (string) $this->sync()->status(self::USER)[0]['left_out'];
        self::assertStringNotContainsString('read again every run', $text);
        self::assertStringNotContainsString('some of them', $text);
        self::assertStringContainsString('those hours are older than the 30 days', $text);
    }

    /** While the backfill is not done, a run that reaches now also reads the trailing 72 hours. */
    public function testARunThatReachesNowReadsTheTrailingSeventyTwoHours(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $hour = self::NOW - self::NOW % 3600;
        self::q('UPDATE 202_ad_spend_sync SET pending_from = ' . ($hour - 7200) . ' WHERE connection_id = ' . self::CONNECTION);
        $result = $this->sync()->run($this->live[self::CONNECTION]);
        $windows = array_map(self::window(...), array_values(array_filter($this->urls, static fn (string $u): bool => str_contains($u, '/ad_account/insights'))));
        self::assertSame(['start' => $hour - 7200, 'end' => self::NOW], $windows[0]);
        self::assertSame($hour - 72 * 3600, $windows[1]['start']);
        self::assertSame($hour - 7200, $windows[array_key_last($windows)]['end']);
        self::assertTrue($result['complete']);
        self::assertSame($hour - 72 * 3600, $result['from']);
    }

    /**
     * Conversions the run could not read stay owed: a backfill whose
     * conversions met a 429 has the next run read them from 30 days back,
     * not from where its spend read stopped.
     */
    public function testConversionsARunCouldNotReadAreReadByTheNext(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $reach = self::NOW - self::NOW % 3600 - 30 * 86400;
        $this->pages(self::NOW - self::NOW % 3600 - 7200);
        $this->conversionAnswers[] = ['status' => 429, 'body' => '{}'];
        $this->sync()->runDue(self::NOW + 60);
        self::assertSame((string) $reach, self::row()['conversions_from']);
        self::assertNull($this->sync()->status(self::USER)[0]['pending_from'], 'the spend was read');

        $this->bodies = [];
        $later = self::NOW + 3700;
        $this->sync($later)->run($this->live[self::CONNECTION]);
        $range = json_decode(json_decode($this->bodies[0], true)['time_ranges'][0], true);
        self::assertSame($reach - $reach % 86400, $range['start'], 'from 30 days back');
        self::assertNull(self::row()['conversions_from']);
    }

    /** A multi-run backfill owes the conversions of every run's days, read by the run that reaches now. */
    public function testABackfillInSeveralRunsReadsTheConversionsOfAllItsDays(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $reach = self::NOW - self::NOW % 3600 - 30 * 86400;
        $this->pageFor = static fn (array $w): string => self::pageOf($w['start'], ['1']);
        for ($run = 0; $run < 10 && $this->bodies === []; $run++) {
            $this->sync(self::NOW, 5)->run($this->live[self::CONNECTION]);
        }
        self::assertSame(7, $run, 'read once, by the run that reaches now');
        self::assertSame($reach - $reach % 86400, json_decode(json_decode($this->bodies[0], true)['time_ranges'][0], true)['start']);
    }

    /** @return iterable<string, array{0: string, 1: int, 2: int}> the ad account's zone, how many ads, the run's time */
    public static function zonesWhoseClocksChange(): iterable
    {
        // Cairo's 2026-04-24 starts at 01:00: midnight is skipped. Havana's 2026-11-01 has two midnights.
        yield 'Cairo, whose change skips midnight' => ['Africa/Cairo', 500, 1778241600];
        yield 'Cairo, eight days a request' => ['Africa/Cairo', 250, 1778241600];
        yield 'Santiago, whose change skips midnight' => ['America/Santiago', 500, 1789560000];
        yield 'Havana, whose change repeats midnight' => ['America/Havana', 500, 1794571200];
        yield 'New York, whose change is at two' => ['America/New_York', 500, 1773921600];
        yield 'UTC' => ['UTC', 500, 1778241600];
    }

    /**
     * Each day of an account with many ads is read whole, in one request, in every time zone: OpenAI counts a day
     * within the range asked for, and the count stored for a day is the last one read.
     *
     * @dataProvider zonesWhoseClocksChange
     */
    public function testEveryDayOfConversionsIsReadWholeWhateverTheZonesClockChange(string $zone, int $ads, int $now): void
    {
        $tz = new \DateTimeZone($zone);
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY, $zone)];
        $this->sync($now)->setEnabled(self::USER, self::CONNECTION, true);
        $spends = array_fill(0, $ads, '1');
        $this->pageFor = static fn (array $w): string => self::pageOf($w['start'], $w['end'] === $now ? $spends : []);
        // Three conversions a day of ad_501, by the clock: in its first half hour, at noon and in its last hour.
        $made = [];
        for ($hour = intdiv($now, 1800) * 1800 - 32 * 86400; $hour <= $now; $hour += 1800) {
            $local = (new \DateTimeImmutable('@' . $hour))->setTimezone($tz);
            $day = $local->format('Y-m-d');
            $made[$day] ??= [$hour + 60];
            if (in_array($local->format('H:i'), ['12:00', '23:00'], true) && count($made[$day]) < 3) {
                $made[$day][] = $hour + 60;
            }
        }
        $this->conversionsFor = static function (array $w) use ($made): array {
            $rows = [];
            foreach ($made as $day => $times) {
                $n = count(array_filter($times, static fn (int $t): bool => $t >= $w['start'] && $t < $w['end']));
                if ($n > 0) {
                    $rows[] = ['entity_id' => 'ad_501', 'date' => $day, 'conversions' => $n];
                }
            }

            return $rows;
        };

        self::assertSame(1, $this->sync($now)->runDue($now + 60)['synced']);

        $stored = array_column(self::$db->query('SELECT day, conversions FROM 202_ad_platform_conversions WHERE user_id = ' . self::USER . ' ORDER BY day')->fetch_all(MYSQLI_ASSOC), 'conversions', 'day');
        self::assertGreaterThanOrEqual(30, count($stored));
        self::assertSame([], array_filter($stored, static fn (string|int $n): bool => (int) $n !== 3), 'the days not counted whole');
        self::assertGreaterThan(1, count($this->bodies), 'in more than one request');
        foreach ($this->bodies as $body) {
            $range = json_decode(json_decode($body, true)['time_ranges'][0], true);
            foreach (['start', 'end'] as $edge) {
                $at = (new \DateTimeImmutable('@' . $range[$edge]))->setTimezone($tz);
                self::assertNotSame($at->format('Y-m-d'), $at->setTimestamp($range[$edge] - 1)->format('Y-m-d'), "$edge is a day's first second");
            }
        }
    }

    /** @return iterable<string, array{0: int, 1: int, 2: string}> how many ads, the requests a run then makes, the days it cannot read */
    public static function refusedStretches(): iterable
    {
        yield 'a few ads, all the days in one request' => [1, 2, '2026-10-11 to 2026-11-06'];
        yield 'many ads, four days a request' => [500, 8, '2026-10-11 to 2026-10-14'];
    }

    /**
     * Days OpenAI goes on refusing do not hold back the newer ones: those are read by every run, the refused stay
     * owed and are said, and are read once OpenAI answers.
     *
     * @dataProvider refusedStretches
     */
    public function testDaysOpenAiRefusesDoNotHoldBackTheNewerOnes(int $ads, int $requests, string $days): void
    {
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY, 'UTC')];
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $spends = array_fill(0, $ads, '1');
        $this->pageFor = static fn (array $w): string => self::pageOf($w['start'], $w['end'] % 3600 === self::NOW % 3600 && $w['end'] % 86400 !== 0 ? $spends : []);
        $yesterday = self::NOW - self::NOW % 86400 - 86400;
        $first = null;
        $refusing = true;
        $count = 1;
        $this->conversionsFor = static function (array $w) use (&$first, &$refusing, &$count, $yesterday): ?array {
            $first ??= $w['start'];
            if ($refusing && $w['start'] === $first) {
                return null;
            }

            return $w['end'] > $yesterday ? [['entity_id' => 'ad_501', 'date' => gmdate('Y-m-d', $yesterday), 'conversions' => $count]] : [];
        };
        $stored = static fn (): array => array_column(self::$db->query('SELECT conversions FROM 202_ad_platform_conversions WHERE user_id = ' . self::USER)->fetch_all(MYSQLI_ASSOC), 'conversions');
        foreach ([1, 2] as $hour) {
            $count = $hour;
            $this->bodies = [];
            $now = self::NOW + $hour * 3600;
            self::assertSame(['synced' => 0, 'incomplete' => 1, 'failed' => 0], array_slice($this->sync($now)->runDue($now + 60), 0, 3));
            self::assertCount($requests, $this->bodies);
            self::assertEquals([$count], $stored(), 'yesterday is read');
            self::assertSame(gmdate('Y-m-d', $first), gmdate('Y-m-d', (int) self::row()['conversions_from']), 'the refused days stay owed');
            $state = $this->sync()->status(self::USER)[0];
            self::assertFalse($state['complete']);
            self::assertStringContainsString('conversions not read: OpenAI answered 400', (string) $state['last_note']);
            self::assertStringContainsString($days, (string) $state['last_note']);
        }

        $refusing = false;
        self::assertSame(1, $this->sync($now + 3600)->runDue($now + 3660)['synced']);
        self::assertNull(self::row()['conversions_from']);
    }

    /** While OpenAI does not answer, the last days are asked for once more and the read ends there. */
    public function testAnOutageAmongTheConversionsEndsTheReadAtTheSecondFailure(): void
    {
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY, 'UTC')];
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $spends = array_fill(0, 500, '1');
        $this->pageFor = static fn (array $w): string => self::pageOf($w['start'], $w['end'] === self::NOW ? $spends : []);
        $this->conversionAnswers = [['body' => '{"object":"list","data":[],"count":0}'], ['status' => 503, 'body' => ''], ['status' => 503, 'body' => '']];
        self::assertSame(1, $this->sync()->runDue(self::NOW + 60)['incomplete']);
        $ends = array_map(static fn (string $b): string => gmdate('Y-m-d', json_decode(json_decode($b, true)['time_ranges'][0], true)['end']), $this->bodies);
        self::assertSame(['2026-10-15', '2026-10-19', '2026-11-10'], $ends);
        self::assertSame((string) gmmktime(0, 0, 0, 10, 15, 2026), self::row()['conversions_from']);
        self::assertStringContainsString('2026-10-15 to 2026-10-18, and 1 more', (string) $this->sync()->status(self::USER)[0]['last_note']);
    }

    /** A run the server ends among the conversions keeps the days it read: the next goes on from there. */
    public function testARunEndedAmongTheConversionsKeepsTheDaysItRead(): void
    {
        $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_demo', 'USD', self::KEY, 'UTC')];
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $spends = array_fill(0, 500, '1');
        $this->pageFor = static fn (array $w): string => self::pageOf($w['start'], $w['end'] === self::NOW ? $spends : []);
        $ended = false;
        $this->conversionsFor = function (array $w) use (&$ended): array {
            if (!$ended && count($this->bodies) === 3) {
                $ended = true;
                throw new \RuntimeException('the server ended the run');
            }

            return [];
        };
        try {
            $this->sync()->run($this->live[self::CONNECTION]);
            self::fail('the run was not ended');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            self::assertSame('the server ended the run', $e->getMessage());
        }
        self::assertFalse($this->sync()->status(self::USER)[0]['complete']);
        $unread = json_decode(json_decode($this->bodies[2], true)['time_ranges'][0], true)['start'];

        $this->bodies = [];
        self::assertTrue($this->sync(self::NOW + 600)->run($this->live[self::CONNECTION])['complete']);
        self::assertSame($unread, json_decode(json_decode($this->bodies[0], true)['time_ranges'][0], true)['start']);
        self::assertCount(6, $this->bodies);
    }

    /** A run PHP or the server ends part-way keeps the days it read: they are recorded as it goes. */
    public function testARunEndedPartWayKeepsTheDaysItRead(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $reach = self::NOW - self::NOW % 3600 - 30 * 86400;
        $sync = $this->sync();
        $calls = 0;
        $this->pageFor = function (array $w) use (&$calls): ?string {
            if (++$calls > 2) {
                throw new \Error('the time limit');
            }

            return null;
        };
        try {
            $sync->run($this->live[self::CONNECTION]);
            self::fail('the run went on');
        } catch (\Error $e) {
            self::assertSame('the time limit', $e->getMessage());
        }
        self::assertSame($reach + 2 * 86400, $this->sync()->status(self::USER)[0]['pending_from']);
        self::assertSame((string) $reach, self::row()['conversions_from']);
    }

    /**
     * A run killed after the day holding a bad hour was recorded keeps that
     * hour on the row (CLAUDE.md #37): an Error from the transport ends the
     * run as PHP's time limit or a kill would, with no recordRun after it,
     * so only what the run wrote as it went is left.
     */
    public function testARunKilledAfterADayKeepsTheHoursItLeftOut(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $reach = self::NOW - self::NOW % 3600 - 30 * 86400;
        $bad = $reach + 5 * 3600;
        $calls = 0;
        $fixed = false;
        $this->pageFor = function (array $w) use (&$calls, &$fixed, $bad): string {
            if (++$calls === 3) {
                throw new \Error('killed');
            }

            return $w['start'] <= $bad && $bad < $w['end'] ? self::pageOf($bad, ['2.5', $fixed ? '3' : '-1']) : self::pageOf($bad, []);
        };
        try {
            $this->sync()->run($this->live[self::CONNECTION]);
            self::fail('the run went on');
        } catch (\Error $e) {
            self::assertSame('killed', $e->getMessage());
        }
        $row = self::row();
        self::assertSame((string) ($reach + 2 * 86400), $row['pending_from'], 'two days recorded');
        self::assertSame((string) $bad, $row['left_out_hours'], 'the bad hour was recorded with its day');
        self::assertStringContainsString('ad "ad_502"', (string) $row['left_out']);

        // Later runs reach now, read the hour again and stay incomplete while it is bad.
        for ($run = 0; $run < 2; $run++) {
            $this->urls = [];
            $result = $this->sync()->run($this->live[self::CONNECTION]);
            $state = $this->sync()->status(self::USER)[0];
            self::assertFalse($result['complete']);
            self::assertNull($state['last_success_at']);
            self::assertStringContainsString('ad "ad_502"', (string) $state['left_out']);
            self::assertSame((string) $bad, self::row()['left_out_hours']);
        }
        self::assertContains($bad, array_map(static fn (string $u): int => self::window($u)['start'], $this->urls), 'read again');

        $fixed = true;
        $result = $this->sync()->run($this->live[self::CONNECTION]);
        self::assertTrue($result['complete']);
        self::assertNull($this->sync()->status(self::USER)[0]['left_out']);
        self::assertSame('3.000000', self::ledger()['ad_502@' . $bad]['spend']);
    }

    /** One row a hour for ad_501 over the window: OpenAI keeping every hour. */
    private static function everyHour(array $w): string
    {
        $rows = [];
        for ($h = $w['start'] - $w['start'] % 3600; $h < $w['end']; $h += 3600) {
            $rows[] = '{"id":"start=' . $h . ':ad_501","start_time":' . $h . ',"end_time":' . ($h + 3600)
                . ',"campaign_id":"cmpn_101","ad_group_id":"adgrp_201","ad_id":"ad_501","impressions":10,"clicks":1,"spend":1}';
        }

        return '{"object":"list","data":[' . implode(',', $rows) . '],"has_more":false,"last_id":null}';
    }

    /** @return list<int> the hours in [$from, $to) the ledger has no row for */
    private static function missingHours(int $from, int $to): array
    {
        $have = array_map(static fn (array $r): int => (int) $r['hour_start'], self::ledger());

        return array_values(array_diff(range($from, $to - 3600, 3600), $have));
    }

    /** @return iterable<string, array{bool}> */
    public static function pauses(): iterable
    {
        yield 'the sync turned off and on' => [true];
        yield 'the cron down' => [false];
    }

    /**
     * A pause longer than 72 hours (the sync off and on, or no run at all)
     * is read when runs resume: from 72 hours before where the last read
     * got to, so no hour goes unread or unsettled (CLAUDE.md #4).
     *
     * @dataProvider pauses
     */
    public function testAPauseLongerThanSeventyTwoHoursIsReadWhenRunsResume(bool $toggled): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->pageFor = static fn (array $w): string => self::everyHour($w);
        $before = self::NOW - self::NOW % 3600;
        self::assertSame(1, $this->sync()->runDue(self::NOW + 60)['synced']);
        self::assertSame([], self::missingHours($before - 30 * 86400, $before));

        $later = self::NOW + 200 * 3600;
        $hour = $later - $later % 3600;
        if ($toggled) {
            $this->sync($later - 3600)->setEnabled(self::USER, self::CONNECTION, false);
            $this->sync($later)->setEnabled(self::USER, self::CONNECTION, true);
        }
        self::assertNotSame([], self::missingHours($hour - 200 * 3600, $hour - 80 * 3600), 'never sent before');
        $this->urls = [];
        self::assertSame(1, $this->sync($later)->runDue($later + 60)['synced']);
        $first = self::window($this->urls[0]);
        self::assertSame($before + 3600 - 72 * 3600, $first['start'], 'from where the last run re-read');
        self::assertSame([], self::missingHours($hour - 30 * 86400, $hour));
        $state = $this->sync()->status(self::USER)[0];
        self::assertTrue($state['complete']);
        self::assertNull($state['left_out']);
        self::assertSame((string) $hour, self::row()['read_to']);

        // The next hourly run is back to the trailing 72 hours.
        $this->urls = [];
        $this->sync($later + 3600)->runDue($later + 3660);
        self::assertSame($hour + 3600 - 72 * 3600, self::window($this->urls[0])['start']);
    }

    /**
     * Hours a pause left unread past the 30 days OpenAI keeps are named, and
     * the run is not complete, until a person turns the sync off and on.
     */
    public function testAPauseLongerThanOpenAiKeepsIsSaidNotClaimedComplete(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->pageFor = static fn (array $w): string => self::everyHour($w);
        $this->sync()->runDue(self::NOW + 60);
        $before = self::NOW - self::NOW % 3600;

        $later = self::NOW + 40 * 86400;
        $hour = $later - $later % 3600;
        $reach = $hour - 30 * 86400;
        foreach ([$later, $later + 3600] as $at) {
            $done = $this->sync($at)->runDue($at + 60);
            self::assertSame(1, $done['incomplete'], (string) json_encode($done));
            $state = $this->sync()->status(self::USER)[0];
            self::assertFalse($state['complete']);
            self::assertSame(self::NOW, $state['last_success_at'], 'not moved');
            self::assertStringStartsWith('the hours from ' . gmdate('Y-m-d H:i', $before) . ' to ' . gmdate('Y-m-d H:i', $reach) . ' UTC were never read', (string) $state['left_out']);
            self::assertSame(1, substr_count((string) $state['left_out'], 'older than the 30 days OpenAI keeps'));
        }
        self::assertSame([], self::missingHours($reach, $hour), 'what OpenAI keeps was read');

        $this->sync()->setEnabled(self::USER, self::CONNECTION, false);
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $at = $later + 7200;
        self::assertSame(1, $this->sync($at)->runDue($at + 60)['synced']);
        self::assertNull($this->sync()->status(self::USER)[0]['left_out']);
    }

    /**
     * A run with less than SHORT_RUN_SECONDS reads an hour at a time and
     * records each hour, so a host whose limit leaves one page a run still
     * moves on; a run that read no whole hour says the next starts there.
     */
    public function testAShortRunRecordsEachHourItReads(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $reach = self::NOW - self::NOW % 3600 - 30 * 86400;
        $tick = self::NOW;
        $answer = fn (): ?string => null;
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.20'], '203.0.113.0/24');
        $sync = new SpendSync(new Connection(self::$db), $this->connections($this->live), new InsightsClient(new AdvertiserApi(new WebhookSender($guard, function (array $options) use (&$tick, &$answer): array {
            $this->urls[] = (string) $options[CURLOPT_URL];
            $tick += 5;

            return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null,
                'body' => $answer(self::window((string) $options[CURLOPT_URL])) ?? self::pageOf(self::NOW - 7200, [])];
        }))), static function () use (&$tick): int {
            return $tick;
        });

        $result = $sync->run($this->live[self::CONNECTION], $tick + 1);
        self::assertCount(1, $this->urls, 'one page');
        self::assertSame(['start' => $reach, 'end' => $reach + 3600], self::window($this->urls[0]), 'an hour');
        self::assertSame($reach + 3600, $sync->status(self::USER)[0]['pending_from']);
        self::assertStringContainsString('read through ' . gmdate('Y-m-d H:i', $reach + 3600) . ' UTC; the next run goes on from there', (string) $result['note']);

        // An hour of more than one page, one page of time: nothing whole was read, and the note says so.
        $this->urls = [];
        $answer = static fn (array $w): string => str_replace('"has_more":false,"last_id":null', '"has_more":true,"last_id":"x"', self::pageOf($w['start'], ['1']));
        $result = $sync->run($this->live[self::CONNECTION], $tick + 1);
        self::assertCount(1, $this->urls);
        self::assertSame($reach + 3600, $sync->status(self::USER)[0]['pending_from']);
        self::assertStringContainsString('before it read a whole hour from ' . gmdate('Y-m-d H:i', $reach + 3600) . ' UTC; the next run starts there again', (string) $result['note']);
        self::assertStringNotContainsString('goes on from there', (string) $result['note']);
    }

    /** A run OpenAI answers with the key marks a key_refused connection connected again; a refused one does not. */
    public function testARunOpenAiAnswersWithTheKeyMarksItAccepted(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->answers[] = ['status' => 401, 'body' => '{}'];
        $this->sync()->run($this->live[self::CONNECTION]);
        self::assertCount(1, $this->marked);
        self::assertSame([], $this->accepted, 'a refused run does not');

        $this->sync(self::NOW + 7200)->run($this->live[self::CONNECTION]);
        self::assertSame([[self::USER, self::CONNECTION]], $this->accepted);
        self::assertCount(1, $this->marked);
    }

    /** A left-out hour OpenAI no longer keeps is said once and stays named until a person acts. */
    public function testALeftOutHourOpenAiNoLongerKeepsStaysNamedUntilAPersonActs(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $old = self::NOW - self::NOW % 3600 - 31 * 86400;
        self::q('UPDATE 202_ad_spend_sync SET backfilled_at = 1, read_to = ' . (self::NOW - self::NOW % 3600 - 3600) . ', left_out_hours = \'' . $old . "', left_out = '1 row(s) of hours from then were left out;"
            . " those hours are read again every run until OpenAI sends them readably' WHERE connection_id = " . self::CONNECTION);

        foreach ([self::NOW, self::NOW + 3600] as $now) {
            $this->sync($now)->runDue($now + 60);
            $state = $this->sync()->status(self::USER)[0];
            self::assertStringStartsWith('1 row(s) of hours from then were left out; those hours are older than the 30 days', (string) $state['left_out']);
            self::assertSame(1, substr_count((string) $state['left_out'], 'older than the 30 days'), 'said once');
            self::assertStringNotContainsString('read again every run', (string) $state['left_out'], 'one sentence: no longer read again');
            self::assertNull(self::row()['left_out_hours'], 'not read again: OpenAI no longer has them');
            self::assertNull($state['pending_from']);
        }

        // Turning it off and on is the person's word that it is dealt with.
        $this->sync()->setEnabled(self::USER, self::CONNECTION, false);
        self::assertNotNull($this->sync()->status(self::USER)[0]['left_out'], 'off alone clears nothing');
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        self::assertNull($this->sync()->status(self::USER)[0]['left_out']);
    }

    /**
     * A run reads a day at a time and stops at its page budget: what it read
     * stands, the run is not complete, and each next run goes on from the
     * first day it did not read until the window is whole; the run that
     * reaches now also reads the trailing 72 hours.
     */
    public function testAPageBudgetStopsTheRunAndTheNextOneGoesOn(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $from = self::NOW - self::NOW % 3600 - 30 * 86400;
        $hour = self::NOW - self::NOW % 3600 - 7200;
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.20'], '203.0.113.0/24');
        $budgeted = new SpendSync(new Connection(self::$db), $this->connections($this->live), new InsightsClient(new AdvertiserApi(new WebhookSender($guard, function (array $options) use ($hour): array {
            $this->urls[] = (string) $options[CURLOPT_URL];
            if (str_contains((string) $options[CURLOPT_URL], '/conversions/insights')) {
                return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null, 'body' => '{"object":"list","data":[]}'];
            }
            $window = self::window((string) $options[CURLOPT_URL]);
            // Spend only in the day that holds $hour.
            $body = $window['start'] <= $hour && $hour < $window['end'] ? self::pageOf($hour, ['2.5']) : self::pageOf($hour, []);

            return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null, 'body' => $body];
        }))), static fn (): int => self::NOW, 5);

        $runs = 0;
        $windows = [];
        do {
            $this->urls = [];
            $result = $budgeted->run($this->live[self::CONNECTION]);
            $runs++;
            $windows = [...$windows, ...array_map(self::window(...), array_filter($this->urls, static fn (string $u): bool => str_contains($u, '/ad_account/insights')))];
            $state = $budgeted->status(self::USER)[0];
            if (!$result['complete']) {
                self::assertLessThanOrEqual(5, count($this->urls) - count(array_filter($this->urls, static fn (string $u): bool => str_contains($u, '/conversions/'))));
                self::assertNull($state['backfilled_at']);
                self::assertSame($result['to'], $state['pending_from']);
                self::assertStringContainsString('stopped after 5 page(s)', (string) $result['note']);
                self::assertStringContainsString('the next run goes on from there', (string) $state['last_note']);
                self::assertNull($state['last_error']);
            }
        } while (!$result['complete'] && $runs < 20);

        self::assertSame(7, $runs, '31 days, 5 a run, the last with the trailing 72 hours');
        self::assertSame($from, $windows[0]['start']);
        $forward = array_slice($windows, 0, 31);
        foreach ($forward as $i => $w) {
            if ($i > 0) {
                self::assertSame($forward[$i - 1]['end'], $w['start'], 'each day read once, in order');
            }
        }
        self::assertSame(self::NOW, $forward[30]['end']);
        $trailing = array_slice($windows, 31);
        self::assertSame([self::NOW - self::NOW % 3600 - 72 * 3600, self::NOW - self::NOW % 3600], [$trailing[0]['start'], $trailing[array_key_last($trailing)]['end']]);
        $state = $budgeted->status(self::USER)[0];
        self::assertSame(self::NOW, $state['backfilled_at']);
        self::assertNull($state['pending_from']);
        self::assertSame('2.500000', self::ledger()['ad_501@' . $hour]['spend']);
    }

    /** The cron's deadline is checked between pages, not only between connections. */
    public function testTheDeadlineStopsARunBetweenPages(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $tick = self::NOW;
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.20'], '203.0.113.0/24');
        $sync = new SpendSync(new Connection(self::$db), $this->connections($this->live), new InsightsClient(new AdvertiserApi(new WebhookSender($guard, function (array $options) use (&$tick): array {
            $this->urls[] = (string) $options[CURLOPT_URL];
            $tick += 100;

            return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null, 'body' => self::pageOf(self::NOW - 7200, [])];
        }))), static function () use (&$tick): int {
            return $tick;
        });

        $done = $sync->runDue(self::NOW + 250);
        self::assertSame(['synced' => 0, 'incomplete' => 1, 'failed' => 0, 'rows' => 0], $done);
        self::assertCount(3, $this->urls, 'three pages, then the deadline');
        $state = $sync->status(self::USER)[0];
        self::assertStringContainsString('stopped at the run\'s time limit', (string) $state['last_note']);
        self::assertSame(self::NOW - self::NOW % 3600 - 30 * 86400 + 3 * 86400, $state['pending_from']);
    }

    public function testARefusedKeyIsLeftAloneForAnHourThenTwo(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->answers[] = ['status' => 401, 'body' => '{}'];
        $result = $this->sync()->run($this->live[self::CONNECTION]);
        self::assertSame(SpendSync::KEY_REFUSED, $result['outcome']);
        self::assertSame(self::NOW + 3600, $this->sync()->status(self::USER)[0]['retry_after']);

        $this->urls = [];
        $this->sync(self::NOW + 1800)->runDue(self::NOW + 1860);
        self::assertSame([], $this->urls, 'not asked again within the hour');

        $this->answers[] = ['status' => 403, 'body' => '{}'];
        $this->sync(self::NOW + 3600)->runDue(self::NOW + 3660);
        self::assertSame(self::NOW + 3600 + 7200, $this->sync()->status(self::USER)[0]['retry_after']);
        // Each refusal marks the connection key_refused, as its check would.
        self::assertSame([self::USER, self::USER], array_column($this->marked, 0));
        self::assertSame([self::CONNECTION, self::CONNECTION], array_column($this->marked, 1));
        self::assertStringContainsString('refused the Advertiser API key', $this->marked[0][2]);
    }

    /** A 429 does not take on the refused key's count of back-offs, nor a refused key the 429's. */
    public function testA429AndARefusedKeyCountTheirBackOffsApart(): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $at = self::NOW;
        foreach ([401, 401, 429] as $status) {
            $this->answers[] = ['status' => $status, 'body' => '{}'];
            $this->sync($at)->run($this->live[self::CONNECTION]);
            $last = $this->sync()->status(self::USER)[0]['retry_after'] - $at;
            $at += 86400;
        }
        self::assertSame(3600, $last, 'the first 429: an hour, not the third back-off\'s four');
        self::assertSame(['1', '0'], [self::row()['rate_limited'], self::row()['key_refusals']]);
        foreach ([429, 401] as $status) {
            $this->answers[] = ['status' => $status, 'body' => '{}'];
            $this->sync($at)->run($this->live[self::CONNECTION]);
            $last = $this->sync()->status(self::USER)[0]['retry_after'] - $at;
            $at += 86400;
        }
        self::assertSame(3600, $last, 'the first refusal after two 429s: an hour');
        self::assertSame(['0', '1'], [self::row()['rate_limited'], self::row()['key_refusals']]);
        $this->sync($at)->run($this->live[self::CONNECTION]);
        self::assertSame(['0', '0'], [self::row()['rate_limited'], self::row()['key_refusals']], 'a run that gets through clears both');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function failuresByKind(): iterable
    {
        yield 'OpenAI 429' => [['status' => 429, 'body' => '{}'], SpendSync::RATE_LIMITED];
        yield 'OpenAI 503' => [['status' => 503, 'body' => '{}'], SpendSync::UNAVAILABLE];
        yield 'no answer' => [['status' => 0, 'error' => 'timed out'], SpendSync::UNAVAILABLE];
        yield 'not JSON' => [['body' => '<html>'], SpendSync::UNREADABLE];
        yield 'cut off' => [['body' => '{"object":"list"', 'error' => 'the answer was longer than allowed'], SpendSync::UNREADABLE];
        yield 'OpenAI 400' => [['status' => 400, 'body' => '{}'], SpendSync::REQUEST_REFUSED];
        yield 'OpenAI 404' => [['status' => 404, 'body' => '{}'], SpendSync::REQUEST_REFUSED];
        yield 'not a page' => [['body' => '{"object":"list"}'], SpendSync::UNREADABLE];
        yield 'key refused' => [['status' => 403, 'body' => '{}'], SpendSync::KEY_REFUSED];
    }

    /**
     * Each failure is the kind its answer is, and keeps the days read before
     * it: the next run starts at the day it failed in.
     *
     * @dataProvider failuresByKind
     * @param array<string, mixed> $answer
     */
    public function testAFailureIsItsKindAndTheNextRunStartsWhereItFailed(array $answer, string $kind): void
    {
        $this->sync()->setEnabled(self::USER, self::CONNECTION, true);
        $this->answers[] = ['body' => self::pageOf(self::NOW - 7200, [])];
        $this->answers[] = $answer;
        $result = $this->sync()->run($this->live[self::CONNECTION]);
        self::assertSame($kind, $result['outcome']);
        self::assertFalse($result['complete']);
        self::assertSame(self::NOW - self::NOW % 3600 - 29 * 86400, $this->sync()->status(self::USER)[0]['pending_from'], 'the first day stands');
    }

    /**
     * The sync the cron runs (SpendSync's own client, its limits in the
     * install's state store) against the stand-in P202_OPENAI_ADS_ENDPOINT
     * names: both of its requests reach the stand-in, which refuses a bound
     * in the future and a part day as OpenAI documents.
     */
    public function testTheCronsSyncReachesTheEndpointTheEnvironmentNames(): void
    {
        $tls = sys_get_temp_dir() . '/p202-fake-openai-sync-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $state = $tls . '-state';
        $process = proc_open(['python3', dirname(__DIR__, 2) . '/fixtures/openai-ads/fake_openai_ads.py', '--port', '0', '--tls-dir', $tls, '--api-key', self::KEY],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process) || preg_match('/^READY (\d+)/', (string) fgets($pipes[1]), $m) !== 1) {
            self::markTestSkipped('The fake Advertiser API did not start (python3 and openssl are needed).');
        }
        $origin = 'https://127.0.0.1:' . $m[1];
        $before = [AdvertiserApi::ENV_ENDPOINT => getenv(AdvertiserApi::ENV_ENDPOINT), AdvertiserApi::ENV_CA_FILE => getenv(AdvertiserApi::ENV_CA_FILE),
            'P202_SERVER_STATE_DIR' => getenv('P202_SERVER_STATE_DIR')];
        putenv(AdvertiserApi::ENV_ENDPOINT . '=' . $origin);
        putenv(AdvertiserApi::ENV_CA_FILE . '=' . $tls . '/cert.pem');
        putenv('P202_SERVER_STATE_DIR=' . $state);
        try {
            $this->live = [self::CONNECTION => new SpendConnection(self::CONNECTION, self::USER, 'adacct_123', 'USD', self::KEY, 'America/New_York')];
            $sync = new SpendSync(new Connection(self::$db), $this->connections($this->live));
            $sync->setEnabled(self::USER, self::CONNECTION, true);
            $done = $sync->runDue(time() + 60);

            $status = $sync->status(self::USER)[0];
            self::assertSame(1, $done['synced'], (string) json_encode($status));
            self::assertNull($status['last_note'], 'the conversions were read: no bound in the future, whole days');
            self::assertSame(12, $done['rows'], 'six hours of two ads');
            $seen = json_decode((string) file_get_contents($origin . '/control/requests', false, stream_context_create(['ssl' => ['cafile' => $tls . '/cert.pem']])), true);
            self::assertSame(['GET /v1/ad_account/insights', 'POST /v1/conversions/insights'],
                array_values(array_unique(array_map(static fn (array $r): string => $r['method'] . ' ' . $r['path'], $seen['requests']))));
            $sales = self::$db->query('SELECT DISTINCT sales FROM 202_ad_platform_conversions WHERE user_id = ' . self::USER)->fetch_all(MYSQLI_ASSOC);
            self::assertSame([['sales' => '12.345679']], $sales);

            // An endpoint off this machine is refused by name and nothing is sent anywhere.
            putenv(AdvertiserApi::ENV_ENDPOINT . '=https://api.ads.openai.com.example');
            $other = new SpendSync(new Connection(self::$db), $this->connections($this->live));
            self::assertSame(1, $other->run($this->live[self::CONNECTION])['error'] === null ? 0 : 1);
            self::assertStringStartsWith('not sent: ' . AdvertiserApi::ENV_ENDPOINT . ' must be', (string) $other->status(self::USER)[0]['last_error']);
        } finally {
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
            proc_terminate($process);
            proc_close($process);
            exec('rm -rf ' . escapeshellarg($tls) . ' ' . escapeshellarg($state));
        }
    }
}
