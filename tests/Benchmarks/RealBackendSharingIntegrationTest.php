<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use PHPUnit\Framework\TestCase;
use Prosper202\Benchmarks\BenchmarkDeletes;
use Prosper202\Benchmarks\BenchmarkReader;
use Prosper202\Benchmarks\BenchmarksClient;
use Prosper202\Benchmarks\BenchmarkStore;
use Prosper202\Benchmarks\ContributionSender;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;
use Prosper202\Benchmarks\InstallRefusal;
use Prosper202\Benchmarks\NextContribution;
use Prosper202\Benchmarks\PayloadBuilder;
use Prosper202\Benchmarks\Period;
use Prosper202\Benchmarks\ReadResult;
use Prosper202\Benchmarks\Registry;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Database\Tables\BenchmarkTables;

final class RealBackendSharingIntegrationTest extends TestCase
{
    private const int OWNER = 9891;
    private const int ADMIN = 9892;
    private const string ORIGINAL_HASH = 'bfc9faee93d20f8e985fc84dc612e31b1ba4a7134f63946318b9cb82d9c34097';
    private const string REPLACEMENT_HASH = '32090610961bed02fe222494021d0155456b02b79832ad12590e8e4c8d479c46';
    private const string ORIGINAL_CANONICAL = '{"group":{"business_type":"ecommerce","price_band":"<50",'
        . '"region":"europe","source_type":"search"},"values":{"churn":{"1":0.12,"2-3":0.08,"4-12":null},'
        . '"revenue_kept_12":0.6}}';
    private const string PUBLISHED = 'Releases already published stay as they are; they are differentially private,'
        . ' and your rows are not in the next one.';
    private const array GROUP = [
        'business_type' => 'ecommerce',
        'region' => 'europe',
        'source_type' => 'search',
        'price_band' => '<50',
    ];

    private static ?\mysqli $db = null;
    private ?RealBackendService $service = null;
    private FixtureContributionSource $source;
    private Registry $registry;
    private string $period;
    private int $now;

    public static function setUpBeforeClass(): void
    {
        if (!self::configured()) {
            return;
        }
        $name = (string) getenv('P202_TEST_DB_NAME');
        if (!str_contains($name, 'scratch')) {
            throw new \RuntimeException(
                'P202_TEST_DB_NAME must contain scratch: this test replaces benchmark tables and fixture users.'
            );
        }
        if (!function_exists('_mysqli_query')) {
            eval(
                'function _mysqli_query($dbOrSql, $sql = null) {'
                    . ' return $sql === null ? null : $dbOrSql->query($sql); }'
            );
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $database = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            $name,
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $database->query("SET SESSION sql_mode=''");
        foreach (array_reverse(BenchmarkTables::getDefinitions()) as $definition) {
            $database->query('DROP TABLE IF EXISTS `' . $definition->tableName . '`');
        }
        $installed = (new SchemaInstaller($database))->install();
        if (!$installed->success) {
            $database->close();
            throw new \RuntimeException('Could not install the scratch schema: ' . implode('; ', $installed->errors));
        }
        self::$db = $database;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (!self::configured()) {
            $this->markTestSkipped(
                'Set P202_TEST_DB_HOST/NAME and P202_BENCHMARKS_BACKEND_ROOT/PHP for the real backend regression.'
            );
        }
        $this->assertNotNull(self::$db);
        $tables = [
            '202_benchmark_reads', '202_benchmark_sends', '202_benchmark_tools', '202_benchmark_settings', '202_users',
        ];
        foreach ($tables as $table) {
            self::$db->query('DELETE FROM ' . $table . ' WHERE user_id IN (' . self::OWNER . ', ' . self::ADMIN . ')');
        }
        self::$db->query(
            "INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email,
            user_time_register,
            install_hash, user_hash, user_active, user_deleted, p202_customer_api_key, user_timezone)
            VALUES (" . self::OWNER . ", 'real-benchmark', 'x', 'real-benchmark@example.com', '', 1700000000,
            'install-hash-one', 'uh', 1, 0, 'live-key-42', 'UTC')"
        );
        $this->source = new FixtureContributionSource([self::OWNER => Figures::payback()]);
        $this->registry = new Registry([[new PaybackLifetime(), $this->source]]);
        $this->service = RealBackendService::start();
        try {
            $accepted = $this->client()->accepted(PayloadBuilder::body($this->identity(), '{}'));
            $this->assertSame(200, $accepted->status, $this->service->serverLog());
            $this->assertTrue($accepted->ok());
            $this->assertTrue(Period::isPeriod($accepted->json['current_period'] ?? null));
            $this->period = $accepted->json['current_period'];
            $this->now = Period::startsAt($this->period) + 86400;
            $this->store()->save(self::OWNER, 'ecommerce', 'europe', [PaybackLifetime::TOOL => true], $this->now);
        } catch (\Throwable $error) {
            $this->service->stop();
            $this->service = null;
            throw $error;
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->service !== null && isset($this->period)) {
                $accepted = $this->client()->accepted(PayloadBuilder::body($this->identity(), '{}'));
                $this->assertSame(
                    $this->period,
                    $accepted->json['current_period'] ?? null,
                    'The backend period changed during the test; rerun at the new period.'
                );
            }
        } finally {
            $this->service?->stop();
            $this->service = null;
        }
    }

    public function testNativeAcknowledgmentsReplacementReadsAndScopedDeletion(): void
    {
        $reader = $this->reader();
        $firstRead = $reader->read(self::OWNER, PaybackLifetime::TOOL, $this->now);
        $this->assertSame(ReadResult::CONTRIBUTE_TO_READ, $firstRead->reason);
        $this->assertSame(
            ['ok' => false, 'error' => 'contribute to read', 'field' => null],
            $this->native('read', 0, 403)
        );
        $this->assertTrue($reader->read(self::OWNER, PaybackLifetime::TOOL, $this->now)->fromKept);
        $preview = $this->next();
        $this->assertSame(NextContribution::READY, $preview->state);
        $this->assertSame(1, $this->sender()->run($this->now, time() + 60)['sent']);
        $wireBody = $this->service->requests('contribute')[0]['body'];
        $this->assertSame(PayloadBuilder::body($this->identity(), (string) $preview->json), $wireBody);
        $this->assertContributionAnswer($this->native('contribute', 0), 'stored', self::ORIGINAL_HASH);
        $stored = $this->latest();
        $this->assertSame($preview->json, $stored['payload']);
        $this->assertSame('stored', $stored['status']);
        $this->assertNull($stored['receipt_id']);
        $this->assertNull($stored['answer']);
        $this->assertNull($stored['error']);
        $this->assertSame(0, (int) $stored['revision']);
        $remote = $this->backendRows('benchmark_contributions');
        $this->assertCount(1, $remote);
        $this->assertSame(self::ORIGINAL_CANONICAL, $remote[0]['body']);
        $this->assertSame(self::ORIGINAL_HASH, $remote[0]['sha256']);
        $this->assertStringNotContainsString('live-key-42', json_encode($remote, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('install-hash-one', json_encode($remote, JSON_THROW_ON_ERROR));
        $this->assertCount(1, $this->backendRows('benchmark_read_markers'));
        $this->assertSame(NextContribution::SENT, $this->next()->state);

        $this->assertSame(0, $this->sender()->run($this->now, time() + 60)['sent']);
        $this->assertCount(1, $this->service->requests('contribute'));
        $duplicate = $this->client()->contribute($wireBody);
        $this->assertSame(200, $duplicate->status);
        $this->assertContributionAnswer($duplicate->json, 'already_stored', self::ORIGINAL_HASH);
        $this->assertCount(1, $this->backendRows('benchmark_contributions'));

        $conflicting = json_decode($wireBody, true, 512, JSON_THROW_ON_ERROR);
        $conflicting['contribution']['values']['churn']['1'] = 0.14;
        $conflict = $this->client()->contribute(json_encode($conflicting, JSON_THROW_ON_ERROR));
        $this->assertSame(409, $conflict->status);
        $this->assertFalse($conflict->json['ok']);
        $this->assertSame('contribution.replaces', $conflict->json['field']);
        $this->assertSame(self::ORIGINAL_HASH, $this->backendRows('benchmark_contributions')[0]['sha256']);

        $this->source->figures[self::OWNER]['churn']['1'] = 0.14;
        $this->assertSame(NextContribution::READY, $this->next()->state);
        $this->assertSame(1, $this->sender()->run($this->now, time() + 60)['sent']);
        $replacement = $this->native('contribute', 3);
        $this->assertContributionAnswer($replacement, 'replaced', self::REPLACEMENT_HASH);
        $lastWire = json_decode($this->service->requests('contribute')[3]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($lastWire['contribution']['replaces']);
        $this->assertSame('replaced', $this->latest()['status']);
        $this->assertSame(1, (int) $this->latest()['revision']);
        $this->assertNull($this->latest()['receipt_id']);
        $this->assertNull($this->latest()['answer']);
        $this->assertCount(1, $this->backendRows('benchmark_contributions'));
        $this->assertSame(self::REPLACEMENT_HASH, $this->backendRows('benchmark_contributions')[0]['sha256']);

        $missing = $reader->read(self::OWNER, PaybackLifetime::TOOL, $this->now);
        $this->assertSame(ReadResult::NOT_ENOUGH_DATA, $missing->reason);
        $this->assertFalse($missing->fromKept);
        $this->assertSame(
            ['ok' => false, 'error' => 'nothing published for this group yet', 'field' => null],
            $this->native('read', 1, 404)
        );
        $release = $this->service->publish($wireBody);
        $this->assertSame(['built' => true, 'period' => Period::previous($this->period)], $release);
        $readAt = $this->now + 86401;
        $published = $reader->read(self::OWNER, PaybackLifetime::TOOL, $readAt);
        $this->assertNull($published->reason, $published->words);
        $this->assertFalse($published->fromKept);
        $benchmark = $published->benchmark;
        $this->assertSame(
            ['tool', 'version', 'period', 'group_level', 'group', 'owners_band', 'built_at', 'privacy', 'stats'],
            array_keys($benchmark)
        );
        $this->assertSame(PaybackLifetime::TOOL, $benchmark['tool']);
        $this->assertSame(1, $benchmark['version']);
        $this->assertSame(Period::previous($this->period), $benchmark['period']);
        $this->assertSame('cell', $benchmark['group_level']);
        $this->assertSame(self::GROUP, $benchmark['group']);
        $this->assertSame('150-299', $benchmark['owners_band']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $benchmark['built_at']);
        $this->assertSame(['mechanism' => 'laplace', 'epsilon' => 1, 'releases_per_year' => 2], $benchmark['privacy']);
        $this->assertSame(
            [
                'churn.1' => ['p25' => 0.125, 'p50' => 0.135, 'p75' => 0.145],
                'churn.2-3' => ['p25' => 0.085, 'p50' => 0.095, 'p75' => 0.105],
                'churn.4-12' => null,
                'revenue_kept_12' => ['p25' => 0.6, 'p50' => 0.625, 'p75' => 0.65],
            ],
            $benchmark['stats']
        );
        $this->assertTrue($reader->read(self::OWNER, PaybackLifetime::TOOL, $readAt)->fromKept);
        $readWire = $this->service->requests('read')[2]['body'];
        $this->assertTrue($this->client()->read($readWire)->ok());
        $this->assertSame(
            $this->service->requests('read')[2]['response'],
            $this->service->requests('read')[3]['response']
        );

        $survivor = json_decode($wireBody, true, 512, JSON_THROW_ON_ERROR);
        $survivor['identity']['install_hash'] = 'install-hash-two';
        $this->assertTrue($this->client()->contribute(json_encode($survivor, JSON_THROW_ON_ERROR))->ok());
        $this->assertCount(2, $this->backendRows('benchmark_contributions'));
        $survivingContribution = $this->backendRows('benchmark_contributions')[1];
        $survivingMarkers = array_values(
            array_filter(
                $this->backendRows('benchmark_read_markers'),
                static fn (array $row): bool => $row['install_key'] === $survivingContribution['install_key']
            )
        );
        $this->assertCount(1, $survivingMarkers);
        $releasesBeforeDelete = $this->backendRows('benchmark_releases');
        $groupsBeforeDelete = $this->backendRows('benchmark_release_groups');
        $deleted = $this->deletes()->request(self::OWNER, PaybackLifetime::TOOL, $readAt);
        $this->assertSame('deleted', $deleted['state'], $deleted['error']);
        $this->assertSame([PaybackLifetime::TOOL => 1], $deleted['deleted']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $deleted['receipt_id']);
        $nativeDelete = $this->native('delete', 0);
        $this->assertSame(['ok', 'receipt_id', 'deleted', 'published'], array_keys($nativeDelete));
        $this->assertSame($deleted['receipt_id'], $nativeDelete['receipt_id']);
        $this->assertSame([PaybackLifetime::TOOL => 1], $nativeDelete['deleted']);
        $this->assertSame(self::PUBLISHED, $nativeDelete['published']);
        $this->assertFalse($this->store()->switches(self::OWNER)[PaybackLifetime::TOOL]);
        $this->assertSame([$survivingContribution], $this->backendRows('benchmark_contributions'));
        $this->assertSame($survivingMarkers, $this->backendRows('benchmark_read_markers'));
        $this->assertSame($releasesBeforeDelete, $this->backendRows('benchmark_releases'));
        $this->assertSame($groupsBeforeDelete, $this->backendRows('benchmark_release_groups'));
        $local = $this->store()->sends(self::OWNER);
        $this->assertCount(1, $local);
        $this->assertSame(BenchmarkStore::DELETED, $local[0]['status']);
        $this->assertSame($deleted['receipt_id'], $local[0]['receipt_id']);
        $this->assertSame(
            ['deleted' => [PaybackLifetime::TOOL => 1], 'published' => self::PUBLISHED],
            json_decode($local[0]['answer'], true, 512, JSON_THROW_ON_ERROR)
        );
        $this->assertSame(
            ReadResult::CONTRIBUTE_TO_READ,
            $reader->read(self::OWNER, PaybackLifetime::TOOL, $readAt)->reason
        );
        $deleteWire = $this->service->requests('delete')[0]['body'];
        $again = $this->client()->delete($deleteWire);
        $this->assertSame(200, $again->status);
        $this->assertSame([PaybackLifetime::TOOL => 0], $again->json['deleted']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $again->json['receipt_id']);
        $this->assertNotSame($deleted['receipt_id'], $again->json['receipt_id']);
        $this->assertSame($groupsBeforeDelete, $this->backendRows('benchmark_release_groups'));
    }

    public function testLostAcknowledgmentsReplayCommittedContributionsAndDeletes(): void
    {
        $this->service->discardReplies('contribute', 2);
        $first = $this->sender()->run($this->now, time() + 60);
        $this->assertSame(1, $first['queued']);
        $this->assertSame(0, $first['sent']);
        $queued = $this->latest();
        $this->assertSame(BenchmarkStore::QUEUED, $queued['status']);
        $this->assertSame(1, (int) $queued['attempts']);
        $this->assertCount(1, $this->backendRows('benchmark_contributions'));
        $this->assertContributionAnswer($this->native('contribute', 0), 'stored', self::ORIGINAL_HASH);
        $this->assertContributionAnswer($this->native('contribute', 1), 'already_stored', self::ORIGINAL_HASH);

        $retry = $this->sender()->run($this->now, time() + 60);
        $this->assertSame(1, $retry['sent']);
        $this->assertSame(0, $retry['queued']);
        $acknowledged = $this->latest();
        $this->assertSame($queued['send_id'], $acknowledged['send_id']);
        $this->assertSame('already_stored', $acknowledged['status']);
        $this->assertSame(2, (int) $acknowledged['attempts']);
        $this->assertNull($acknowledged['receipt_id']);
        $this->assertNull($acknowledged['answer']);
        $this->assertContributionAnswer($this->native('contribute', 2), 'already_stored', self::ORIGINAL_HASH);
        $contributions = $this->service->requests('contribute');
        $this->assertCount(3, $contributions);
        $this->assertSame(
            [$contributions[0]['body']],
            array_values(array_unique(array_column($contributions, 'body')))
        );
        $this->assertCount(1, $this->backendRows('benchmark_contributions'));
        $this->assertCount(1, $this->backendRows('benchmark_read_markers'));
        $this->assertSame(0, $this->sender()->run($this->now, time() + 60)['sent']);
        $this->assertCount(3, $this->service->requests('contribute'));

        $this->service->discardReplies('delete', 2);
        $pending = $this->deletes()->request(self::OWNER, PaybackLifetime::TOOL, $this->now);
        $this->assertSame('pending', $pending['state']);
        $this->assertNull($pending['receipt_id']);
        $this->assertSame([], $this->backendRows('benchmark_contributions'));
        $this->assertSame([], $this->backendRows('benchmark_read_markers'));
        $this->assertSame([PaybackLifetime::TOOL => 1], $this->native('delete', 0)['deleted']);
        $this->assertSame([PaybackLifetime::TOOL => 0], $this->native('delete', 1)['deleted']);
        $this->store()->save(self::OWNER, 'ecommerce', 'europe', [PaybackLifetime::TOOL => true], $this->now);
        $this->assertSame(0, $this->sender()->run($this->now, time() + 60)['sent']);
        $this->assertCount(3, $this->service->requests('contribute'));
        $retried = $this->deletes()->retryQueued($this->now, time() + 60);
        $this->assertSame(['deleted' => 1, 'pending' => 0, 'refused' => 0], $retried);
        $receipts = $this->store()->sends(self::OWNER);
        $this->assertCount(1, $receipts);
        $this->assertSame($pending['send_id'], (int) $receipts[0]['send_id']);
        $this->assertSame(BenchmarkStore::DELETED, $receipts[0]['status']);
        $this->assertSame(2, (int) $receipts[0]['attempts']);
        $this->assertSame($this->native('delete', 2)['receipt_id'], $receipts[0]['receipt_id']);
        $this->assertSame(
            [PaybackLifetime::TOOL => 0],
            json_decode($receipts[0]['answer'], true, 512, JSON_THROW_ON_ERROR)['deleted']
        );
        $deletes = $this->service->requests('delete');
        $this->assertCount(3, $deletes);
        $this->assertSame([$deletes[0]['body']], array_values(array_unique(array_column($deletes, 'body'))));
        $this->assertSame(
            ['deleted' => 0, 'pending' => 0, 'refused' => 0],
            $this->deletes()->retryQueued($this->now, time() + 60)
        );
        $this->assertCount(3, $this->service->requests('delete'));
    }

    public function testOnlyReadsAndDeletesFallBackToAnotherAcceptedInstallKey(): void
    {
        $this->assertSame(1, $this->sender()->run($this->now, time() + 60)['sent']);
        self::$db->query(
            "UPDATE 202_users SET p202_customer_api_key = 'invalid-owner-key' WHERE user_id = " . self::OWNER
        );
        self::$db->query(
            "INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email,
            user_time_register,
            install_hash, user_hash, user_active, user_deleted, p202_customer_api_key, user_timezone)
            VALUES (" . self::ADMIN . ", 'real-benchmark-admin', 'x', 'real-benchmark-admin@example.com', '',
            1700000000,
            'install-hash-one', 'admin', 1, 0, 'live-key-42', 'UTC')"
        );
        $this->source->figures[self::OWNER]['churn']['1'] = 0.14;
        $this->assertSame(1, $this->sender()->run($this->now, time() + 60)['queued']);
        $this->assertSame(InstallRefusal::NEEDS_OWN_KEY, $this->latest()['error']);
        $this->assertSame(
            ['ok' => false, 'error' => 'invalid api key', 'field' => null, 'code' => 'key_invalid'],
            $this->native('contribute', 1, 401)
        );
        $this->assertSame(['live-key-42', 'invalid-owner-key'], $this->requestKeys('contribute'));
        $this->assertSame(self::ORIGINAL_HASH, $this->backendRows('benchmark_contributions')[0]['sha256']);
        $read = $this->reader()->read(self::OWNER, PaybackLifetime::TOOL, $this->now);
        $this->assertSame(ReadResult::NOT_ENOUGH_DATA, $read->reason, $read->words);
        $this->assertSame(['invalid-owner-key', 'live-key-42'], $this->requestKeys('read'));
        $deleted = $this->deletes()->request(self::OWNER, PaybackLifetime::TOOL, $this->now);
        $this->assertSame('deleted', $deleted['state'], $deleted['error']);
        $this->assertSame([PaybackLifetime::TOOL => 1], $deleted['deleted']);
        $this->assertSame(['invalid-owner-key', 'live-key-42'], $this->requestKeys('delete'));
        $this->assertSame([], $this->backendRows('benchmark_contributions'));
    }

    private static function configured(): bool
    {
        foreach (['P202_TEST_DB_HOST', 'P202_BENCHMARKS_BACKEND_ROOT', 'P202_BENCHMARKS_BACKEND_PHP'] as $name) {
            $value = getenv($name);
            if ($value === false || $value === '') {
                return false;
            }
        }

        return true;
    }

    private function conn(): Connection
    {
        return new Connection(self::$db);
    }

    private function store(): BenchmarkStore
    {
        return new BenchmarkStore($this->conn(), $this->registry);
    }

    private function client(): BenchmarksClient
    {
        return new BenchmarksClient($this->service->url(), 5);
    }

    private function sender(): ContributionSender
    {
        return new ContributionSender(
            $this->conn(),
            self::$db,
            $this->registry,
            fn (): BenchmarksClient => $this->client()
        );
    }

    private function reader(): BenchmarkReader
    {
        return new BenchmarkReader(
            $this->conn(),
            self::$db,
            $this->registry,
            fn (): BenchmarksClient => $this->client()
        );
    }

    private function deletes(): BenchmarkDeletes
    {
        return new BenchmarkDeletes(
            $this->conn(),
            self::$db,
            $this->registry,
            fn (): BenchmarksClient => $this->client()
        );
    }

    private function next(): NextContribution
    {
        return NextContribution::of($this->store(), $this->registry, self::OWNER, PaybackLifetime::TOOL, $this->now);
    }

    private function latest(): array
    {
        $row = $this->store()->latestInPeriod(self::OWNER, PaybackLifetime::TOOL, 1, $this->period);
        $this->assertNotNull($row);

        return $row;
    }

    private function identity(): array
    {
        return [
            'api_key' => 'live-key-42',
            'install_hash' => 'install-hash-one',
            'p202_version' => defined('PROSPER202_VERSION') ? (string) constant('PROSPER202_VERSION') : '',
        ];
    }

    private function backendRows(string $table): array
    {
        return $this->service->database()
            ->query('SELECT * FROM ' . $table . ' ORDER BY id')
            ->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function native(string $endpoint, int $index, int $status = 200): array
    {
        $requests = $this->service->requests($endpoint);
        $this->assertArrayHasKey($index, $requests, $this->service->serverLog());
        $this->assertSame($status, $requests[$index]['status'], $requests[$index]['response']);

        return json_decode($requests[$index]['response'], true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertContributionAnswer(array $body, string $status, string $hash): void
    {
        $this->assertSame(
            [
                'ok' => true, 'status' => $status, 'tool' => PaybackLifetime::TOOL,
                'version' => 1, 'period' => $this->period, 'sha256' => $hash,
            ],
            $body
        );
        $this->assertArrayNotHasKey('receipt_id', $body);
    }

    private function requestKeys(string $endpoint): array
    {
        return array_map(
            static function (array $request): string {
                return json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR)['identity']['api_key'];
            },
            $this->service->requests($endpoint)
        );
    }
}
