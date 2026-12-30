<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use PHPUnit\Framework\TestCase;
use Prosper202\Benchmarks\BenchmarkDeletes;
use Prosper202\Benchmarks\BenchmarkIdentity;
use Prosper202\Benchmarks\BenchmarkReader;
use Prosper202\Benchmarks\BenchmarksClient;
use Prosper202\Benchmarks\BenchmarkStore;
use Prosper202\Benchmarks\ContributionSender;
use Prosper202\Benchmarks\ContributorId;
use Prosper202\Benchmarks\Definitions\FatigueWear;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;
use Prosper202\Benchmarks\Period;
use Prosper202\Benchmarks\PayloadBuilder;
use Prosper202\Benchmarks\Group;
use Prosper202\Benchmarks\InstallRefusal;
use Prosper202\Benchmarks\NextContribution;
use Prosper202\Benchmarks\ReadResult;
use Prosper202\Benchmarks\Registry;
use Prosper202\Benchmarks\ValueRefused;
use Prosper202\Install\HeldFeatures;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Database\SchemaReconciler;
use Prosper202\Database\Tables\BenchmarkTables;
use Prosper202\User\UserDataPurge;
use Prosper202\Benchmarks\SourceKinds;
use Prosper202\Benchmarks\Sources\PaybackLifetimeSource;
use Prosper202\Ltv\Payback\Learning\PaybackBenchmarkRead;
use Prosper202\Ltv\Payback\Learning\PaybackHistory;
use Prosper202\Ltv\Payback\Learning\PaybackLearning;
use Prosper202\Ltv\Payback\Learning\PaybackLearningRefresh;
use Prosper202\Ltv\Payback\Learning\PaybackLifetimeFigures;
use Prosper202\Ltv\Payback\Learning\PaybackLearner;
use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;
use Tests\Ltv\Payback\Simulation\BookSimulator;
use Tests\Ltv\Payback\Simulation\Scenarios;
use Tests\Ltv\Payback\Simulation\SimulationHarness;

/**
 * Shared benchmarks on a real server against the local stand-in service
 * (tests/fixtures/benchmarks-service/router.php on loopback, contract v2):
 * switches off until turned on, the group required first, the preview sent
 * byte for byte, one contribution per period with a replacement only when
 * the group or values change, a transport failure queued and its same bytes
 * sent again, a queued row of a closed period expired, a refusal kept,
 * deletes queued while the service is down and confirmed by the retry,
 * reads and privacy settings kept a day, the budget per tool and year, and
 * each account's rows only its own.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 9801-9803's rows, and
 * SimulationHarness::USER's for the real payback source (that user's
 * book and benchmark rows are replaced).
 *
 * @group integration
 */
final class SharingIntegrationTest extends TestCase
{
    private const int OWNER = 9801;
    private const int OTHER = 9802;
    /** An admin of OWNER's install, active after OWNER is deleted. */
    private const int ADMIN = 9803;
    private const array STANDIN_ENV = ['BENCHMARKS_STANDIN_MIN' => '1', 'BENCHMARKS_STANDIN_GRACE' => '0'];

    private static ?\mysqli $db = null;
    private ?StandInService $service = null;
    private FixtureContributionSource $fatigue;
    private FixtureContributionSource $payback;
    private string $period;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        $db = mysqli_connect(
            $host,
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $db->query("SET SESSION sql_mode=''");
        foreach (array_reverse(BenchmarkTables::getDefinitions()) as $definition) {
            $db->query('DROP TABLE IF EXISTS `' . $definition->tableName . '`');
        }
        (new SchemaInstaller($db))->install();
        self::$db = $db;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('No scratch database (P202_TEST_DB_HOST).');
        }
        putenv('P202_OPEN_FEATURES=' . HeldFeatures::SHARED_BENCHMARKS);
        foreach (['202_benchmark_reads', '202_benchmark_sends', '202_benchmark_tools', '202_benchmark_settings'] as $table) {
            self::$db->query('DELETE FROM ' . $table . ' WHERE user_id IN (' . self::OWNER . ', ' . self::OTHER . ', ' . self::ADMIN . ')');
        }
        self::$db->query('DELETE FROM 202_users WHERE user_id IN (' . self::OWNER . ', ' . self::OTHER . ', ' . self::ADMIN . ')');
        foreach ([self::OWNER, self::OTHER] as $id) {
            self::$db->query("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email, user_time_register,
                install_hash, user_hash, user_active, user_deleted, p202_customer_api_key, user_timezone)
                VALUES ($id, 'bm$id', 'x', 'bm$id@example.com', '', 1700000000, 'install-$id', 'uh', 1, 0, 'key-$id', 'UTC')");
        }
        $this->period = Period::current(time());
        $this->fatigue = new FixtureContributionSource([
            self::OWNER => Figures::fatigue(),
            self::OTHER => ['ads_with_spend' => 6, 'wear_by_age' => ['0-13' => -0.05, '14-41' => null, '42+' => null]] + Figures::fatigue(),
        ]);
        $this->payback = new FixtureContributionSource([self::OWNER => Figures::payback()]);
    }

    protected function tearDown(): void
    {
        putenv('P202_OPEN_FEATURES');
        $this->service?->stop();
        $this->service = null;
    }

    private function registry(): Registry
    {
        return new Registry([[new FatigueWear(), $this->fatigue], [new PaybackLifetime(), $this->payback]]);
    }

    private function conn(): Connection
    {
        return new Connection(self::$db);
    }

    private function store(): BenchmarkStore
    {
        return new BenchmarkStore($this->conn(), $this->registry());
    }

    /** @return callable(): BenchmarksClient */
    private function client(?string $url = null): callable
    {
        $url ??= ($this->service ??= StandInService::start(self::STANDIN_ENV))->url();

        return static fn (): BenchmarksClient => new BenchmarksClient($url, 5);
    }

    private function deadUrl(): string
    {
        return 'http://127.0.0.1:' . StandInService::freePort() . '/api/v3/benchmarks';
    }

    private function optIn(int $userId, array $tools = [FatigueWear::TOOL => true]): void
    {
        $this->store()->save($userId, 'ecommerce', 'europe', $tools, time());
    }

    private function sender(callable $client): ContributionSender
    {
        return new ContributionSender($this->conn(), self::$db, $this->registry(), $client);
    }

    private function next(int $userId, string $tool = FatigueWear::TOOL): NextContribution
    {
        return NextContribution::of($this->store(), $this->registry(), $userId, $tool, time());
    }

    /** @return array<string, mixed>|null */
    private function latest(int $userId, string $tool = FatigueWear::TOOL): ?array
    {
        return $this->store()->latestInPeriod($userId, $tool, 1, $this->period);
    }

    /** @return array<string, mixed> the decoded contribution of a posted body */
    private static function contribution(string $body): array
    {
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR)['contribution'];
    }

    /** An acknowledged contribution of the period before this one, as an earlier run would have left it. */
    private function lastPeriodsRow(int $userId): int
    {
        $previous = Period::previous($this->period);
        $payload = PayloadBuilder::contribution(new FatigueWear(), Figures::fatigue(), $previous, Group::of('ecommerce', 'europe'),
            (string) $this->store()->settings($userId)['contributor_id']);
        $sendId = $this->store()->queueContribution($userId, $payload, 0, Period::startsAt($previous) + 86400);
        $this->store()->recordAttempt($userId, $sendId, 'stored', null, null, null, Period::startsAt($previous) + 86400);

        return $sendId;
    }

    /** @return list<array{path: string, body: string}> */
    private function posted(string $endpoint): array
    {
        return array_values(array_filter($this->service?->requests() ?? [], static fn (array $r): bool => str_ends_with($r['path'], '/' . $endpoint)));
    }

    public function testEveryToolIsOffForANewAccountAndNothingIsSent(): void
    {
        $this->assertSame([FatigueWear::TOOL => false, PaybackLifetime::TOOL => false], $this->store()->switches(self::OWNER));
        $this->assertNull($this->store()->settings(self::OWNER)['contributor_id']);
        $tally = $this->sender($this->client())->run(time(), time() + 60);
        $this->assertSame(['sent' => 0, 'queued' => 0, 'refused' => 0, 'nothing' => 0, 'expired' => 0], $tally);
        $this->assertSame([], $this->posted('contribute'));
        $this->assertSame([], $this->fatigue->asked, 'A source is not even asked for an account that has not switched on.');
    }

    public function testTheUpgradeLeavesEveryToolOffForAccountsAlreadyThere(): void
    {
        foreach (array_reverse(BenchmarkTables::getDefinitions()) as $definition) {
            self::$db->query('DROP TABLE IF EXISTS `' . $definition->tableName . '`');
        }
        // As the 1.9.80 rung does (_upgrade_measurement_tables()): each
        // definition's CREATE, then the reconcile.
        $reconciler = new SchemaReconciler(static function (string $sql) {
            try {
                return self::$db->query($sql);
            } catch (\mysqli_sql_exception) {
                return false;
            }
        });
        foreach (BenchmarkTables::getDefinitions() as $definition) {
            $this->assertTrue(self::$db->query($definition->createStatement), $definition->tableName);
            $this->assertTrue($reconciler->reconcile($definition), $definition->tableName . ' ' . implode('; ', $reconciler->getErrors()));
        }
        $this->assertSame([], $reconciler->getApplied(), 'The definitions reconcile with the tables they create.');
        $this->assertSame([FatigueWear::TOOL => false, PaybackLifetime::TOOL => false], $this->store()->switches(self::OWNER));
        $this->assertSame([], $this->store()->switchedOn());
    }

    public function testASwitchNeedsBothPartsOfTheGroupFirst(): void
    {
        foreach ([[null, 'europe', 'business_type'], ['ecommerce', null, 'region'], [null, null, 'business_type']] as [$type, $region, $field]) {
            try {
                $this->store()->save(self::OWNER, $type, $region, [FatigueWear::TOOL => true], time());
                $this->fail('A switch went on without a group.');
            } catch (ValueRefused $refused) {
                $this->assertSame($field, $refused->field);
            }
        }
        $this->assertFalse($this->store()->switches(self::OWNER)[FatigueWear::TOOL]);
        $this->assertNull($this->store()->settings(self::OWNER)['contributor_id']);

        // The group alone can be saved, with every switch off.
        $this->store()->save(self::OWNER, 'agency', null, [FatigueWear::TOOL => false], time());
        $this->assertNull($this->store()->settings(self::OWNER)['contributor_id']);
        // A switch already on cannot outlive the group either.
        $this->optIn(self::OWNER);
        try {
            $this->store()->save(self::OWNER, null, 'europe', [], time());
            $this->fail('The group was cleared under a switch that is on.');
        } catch (ValueRefused $refused) {
            $this->assertSame('business_type', $refused->field);
        }
        $this->expectException(ValueRefused::class);
        $this->store()->save(self::OWNER, 'agency', 'europe', ['made.up' => true], time());
    }

    public function testTheFirstSwitchOnMakesARandomContributorIdThatStays(): void
    {
        $this->optIn(self::OWNER);
        $this->optIn(self::OTHER);
        $id = $this->store()->settings(self::OWNER)['contributor_id'];
        $this->assertTrue(ContributorId::isId($id));
        $this->assertNotSame($id, $this->store()->settings(self::OTHER)['contributor_id']);
        $this->store()->save(self::OWNER, 'ecommerce', 'europe', [FatigueWear::TOOL => false], time());
        $this->optIn(self::OWNER, [PaybackLifetime::TOOL => true]);
        $this->assertSame($id, $this->store()->settings(self::OWNER)['contributor_id']);
    }

    public function testThePreviewIsWhatTheSenderSendsByteForByte(): void
    {
        $this->optIn(self::OWNER, [FatigueWear::TOOL => true, PaybackLifetime::TOOL => true]);
        $previews = [];
        foreach ([FatigueWear::TOOL, PaybackLifetime::TOOL] as $tool) {
            $next = $this->next(self::OWNER, $tool);
            $this->assertSame(NextContribution::READY, $next->state, $next->reason);
            $previews[$tool] = (string) $next->json;
        }

        $tally = $this->sender($this->client())->run(time(), time() + 60);
        $this->assertSame(2, $tally['sent'], json_encode($tally));

        $posted = $this->posted('contribute');
        $this->assertCount(2, $posted);
        foreach ($posted as $request) {
            $tool = self::contribution($request['body'])['tool'];
            $this->assertStringContainsString(substr($previews[$tool], 1, -1), $request['body'], 'The body carries the preview\'s bytes.');
            $row = $this->latest(self::OWNER, $tool);
            $this->assertSame($previews[$tool], $row['payload'], 'The log holds the preview\'s bytes.');
            $this->assertSame('stored', $row['status']);
            $this->assertSame($this->period, $row['period']);
            $this->assertSame(0, (int) $row['revision']);
            $this->assertNull($row['receipt_id']);
            $this->assertNull($row['answer']);
            $identity = json_decode($request['body'], true)['identity'];
            $this->assertSame(['api_key' => 'key-9801', 'install_hash' => 'install-9801', 'p202_version' => defined('PROSPER202_VERSION') ? (string) constant('PROSPER202_VERSION') : ''], $identity);
        }
    }

    public function testAPeriodIsSentOnceAndAgainOnlyWhenTheGroupOrValuesChange(): void
    {
        $this->optIn(self::OWNER);
        $client = $this->client();
        $this->assertSame(1, $this->sender($client)->run(time(), time() + 60)['sent']);
        $this->assertSame(0, $this->sender($client)->run(time(), time() + 60)['sent']);
        $this->assertCount(1, $this->posted('contribute'));
        $next = $this->next(self::OWNER);
        $this->assertSame(NextContribution::SENT, $next->state);
        $this->assertStringContainsString(gmdate('j F Y', Period::startsAt(Period::next($this->period))), $next->reason);

        // A recomputation that buckets to the same values sends nothing.
        $this->fatigue->figures[self::OWNER]['wear_by_age']['0-13'] = 0.0261;
        $this->assertSame(0, $this->sender($client)->run(time(), time() + 60)['sent']);

        // Values that change are sent again, replacing the period's.
        $this->fatigue->figures[self::OWNER]['wear_by_age']['0-13'] = 0.1;
        $this->assertSame(NextContribution::READY, $this->next(self::OWNER)->state);
        $this->assertSame(1, $this->sender($client)->run(time(), time() + 60)['sent']);
        // So is a change of group.
        $this->store()->save(self::OWNER, 'agency', 'europe', [], time());
        $this->assertSame(1, $this->sender($client)->run(time(), time() + 60)['sent']);
        $this->assertSame(0, $this->sender($client)->run(time(), time() + 60)['sent']);

        $posted = array_map(static fn (array $r): array => self::contribution($r['body']), $this->posted('contribute'));
        $this->assertSame([false, true, true], array_column($posted, 'replaces'));
        $this->assertSame([0.02, 0.1, 0.1], array_map(static fn (array $c) => $c['values']['wear_by_age']['0-13'], $posted));
        $this->assertSame(['ecommerce', 'ecommerce', 'agency'], array_map(static fn (array $c) => $c['group']['business_type'], $posted));
        $this->assertSame('replaced', $this->latest(self::OWNER)['status']);
        $this->assertSame(2, (int) $this->latest(self::OWNER)['revision']);
        $this->assertCount(3, $this->store()->sends(self::OWNER), 'Each send is in the log.');
        $this->assertSame(1, (int) $this->service?->sqlite()->query("SELECT COUNT(*) FROM rows WHERE tool = 'fatigue.wear'")->fetchColumn(),
            'The service keeps one row for the period.');
    }

    public function testAFailedTransportStaysQueuedAndTheSameBytesGoNext(): void
    {
        $this->optIn(self::OWNER);
        $tally = $this->sender($this->client($this->deadUrl()))->run(time(), time() + 60);
        $this->assertSame(1, $tally['queued']);
        $row = $this->latest(self::OWNER);
        $this->assertSame(BenchmarkStore::QUEUED, $row['status']);
        $this->assertStringContainsString('could not be reached', (string) $row['error']);
        $this->assertSame(NextContribution::QUEUED, $this->next(self::OWNER)->state);
        $this->assertSame(1, $this->sender($this->client($this->deadUrl()))->run(time(), time() + 60)['queued'],
            'A second failed run retries the same row and queues nothing new.');
        $this->assertCount(1, $this->store()->sends(self::OWNER));

        // The figures change before the retry: the queued bytes go first, then
        // the change, as a replacement.
        $this->fatigue->figures[self::OWNER]['wear_by_age']['0-13'] = 0.1;
        $tally = $this->sender($this->client())->run(time(), time() + 60);
        $this->assertSame(2, $tally['sent'], json_encode($tally));
        $posted = $this->posted('contribute');
        $this->assertCount(2, $posted);
        $this->assertStringContainsString(substr((string) $row['payload'], 1, -1), $posted[0]['body']);
        $this->assertTrue(self::contribution($posted[1]['body'])['replaces']);
        $first = $this->store()->sends(self::OWNER)[1];
        $this->assertSame($row['send_id'], $first['send_id']);
        $this->assertSame('stored', $first['status']);
        $this->assertSame(3, (int) $first['attempts']);
    }

    public function testAQueuedRowWhosePeriodClosedExpiresUnsent(): void
    {
        $this->optIn(self::OWNER);
        $previous = Period::previous($this->period);
        $old = NextContribution::of($this->store(), $this->registry(), self::OWNER, FatigueWear::TOOL, Period::startsAt($previous) + 86400);
        $this->assertSame($previous, $old->period);
        $sendId = $this->store()->queueContribution(self::OWNER, $old->payload, 0, Period::startsAt($previous) + 86400);

        $tally = $this->sender($this->client())->run(time(), time() + 60);
        $this->assertSame(1, $tally['expired']);
        $this->assertSame(1, $tally['sent'], 'The open period is sent.');
        $posted = $this->posted('contribute');
        $this->assertCount(1, $posted);
        $this->assertSame($this->period, self::contribution($posted[0]['body'])['period']);
        $expired = array_values(array_filter($this->store()->sends(self::OWNER), static fn (array $r): bool => (int) $r['send_id'] === $sendId));
        $this->assertSame(BenchmarkStore::EXPIRED, $expired[0]['status']);
        $this->assertSame([FatigueWear::TOOL => [Period::year($this->period) => [$this->period]]], $this->store()->budget(self::OWNER),
            'An expired row spent nothing.');
    }

    public function testARefusalIsKeptAndNotSentAgain(): void
    {
        $this->optIn(self::OWNER);
        $client = $this->client();
        // The service already holds another body for this account's period.
        $contributor = (string) $this->store()->settings(self::OWNER)['contributor_id'];
        $this->service?->sqlite()->exec("CREATE TABLE IF NOT EXISTS rows (install TEXT, owner TEXT, contributor TEXT, tool TEXT, version INTEGER, period TEXT,
            body TEXT, group_json TEXT, values_json TEXT, receipt TEXT, PRIMARY KEY (install, contributor, tool, version, period))");
        $this->service?->sqlite()->exec("INSERT INTO rows VALUES ('install-9801', 'key-9801', '$contributor', 'fatigue.wear', 1, '{$this->period}', '{}', '{}', '{}', 'r0')");
        $this->assertSame(1, $this->sender($client)->run(time(), time() + 60)['refused']);
        $row = $this->latest(self::OWNER);
        $this->assertSame(BenchmarkStore::REFUSED, $row['status']);
        $this->assertStringContainsString('HTTP 409', (string) $row['error']);
        $this->assertSame(0, $this->sender($client)->run(time(), time() + 60)['refused']);
        $this->assertCount(1, $this->posted('contribute'));
        $this->assertSame(NextContribution::REFUSED, $this->next(self::OWNER)->state);
        $this->assertSame([], $this->store()->budget(self::OWNER), 'A refusal spent nothing.');
    }

    public function testNothingToSendSaysWhy(): void
    {
        $this->optIn(self::OWNER);
        $this->fatigue->figures[self::OWNER]['ads_with_spend'] = 4;
        $next = $this->next(self::OWNER);
        $this->assertSame(NextContribution::NOTHING, $next->state);
        $this->assertStringContainsString('needs at least 5 ads with spend in the last 12 months', $next->reason);
        $this->fatigue->figures[self::OWNER] = Figures::fatigue();
        $this->fatigue->figures[self::OWNER]['days_of_data'] = 89;
        $this->assertSame(NextContribution::NOTHING, $this->next(self::OWNER)->state);
        $this->assertSame(NextContribution::NEEDS_GROUP, $this->next(self::OTHER, PaybackLifetime::TOOL)->state);
        $this->fatigue->figures[self::OWNER] = ['wear_by_age' => ['0-13' => 0.9, '14-41' => null, '42+' => null]] + Figures::fatigue();
        $next = $this->next(self::OWNER);
        $this->assertSame(NextContribution::CANNOT_BUILD, $next->state);
        $this->assertStringContainsString('wear_by_age.0-13', $next->reason);
        $this->assertSame(1, $this->sender($this->client())->run(time(), time() + 60)['nothing']);
        $this->assertSame([], $this->posted('contribute'));
    }

    public function testADeleteWhileTheServiceIsDownIsPendingUntilTheRetryConfirmsIt(): void
    {
        $this->optIn(self::OWNER, [FatigueWear::TOOL => true, PaybackLifetime::TOOL => true]);
        $live = $this->client();
        $this->sender($live)->run(time(), time() + 60);

        $result = (new BenchmarkDeletes($this->conn(), self::$db, $this->registry(), $this->client($this->deadUrl())))
            ->request(self::OWNER, FatigueWear::TOOL, time());
        $this->assertSame('pending', $result['state']);
        $this->assertFalse($this->store()->switches(self::OWNER)[FatigueWear::TOOL], 'A delete switches the tool off.');
        $this->assertTrue($this->store()->switches(self::OWNER)[PaybackLifetime::TOOL]);
        $queued = $this->store()->queuedDeletes(self::OWNER);
        $this->assertCount(1, $queued);
        $this->assertNotNull($this->latest(self::OWNER), 'Nothing is cleared before the service confirms.');
        $this->assertSame([], $this->posted('delete'));
        // Switching the tool back on while the delete waits sends nothing.
        $this->optIn(self::OWNER, [FatigueWear::TOOL => true]);
        $this->fatigue->figures[self::OWNER]['wear_by_age']['0-13'] = 0.1;
        $this->assertSame(0, $this->sender($live)->run(time(), time() + 60)['sent']);

        $tally = (new BenchmarkDeletes($this->conn(), self::$db, $this->registry(), $live))->retryQueued(time(), time() + 60);
        $this->assertSame(['deleted' => 1, 'pending' => 0, 'refused' => 0], $tally);
        $this->assertSame([], $this->store()->queuedDeletes(self::OWNER));
        $this->assertNull($this->latest(self::OWNER), 'The tool\'s log is cleared.');
        $this->assertNotNull($this->latest(self::OWNER, PaybackLifetime::TOOL), 'Another tool\'s is not.');
        $receipt = $this->store()->sends(self::OWNER)[0];
        $this->assertSame('delete', $receipt['kind']);
        $this->assertSame(BenchmarkStore::DELETED, $receipt['status']);
        $answer = json_decode((string) $receipt['answer'], true);
        $this->assertSame(['fatigue.wear' => 1], $answer['deleted']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $receipt['receipt_id']);
        $this->assertStringContainsString('stay as they are', $answer['published']);
        $this->assertSame(0, (int) $this->service?->sqlite()->query("SELECT COUNT(*) FROM rows WHERE tool = 'fatigue.wear'")->fetchColumn());
        $this->assertSame(1, (int) $this->service?->sqlite()->query("SELECT COUNT(*) FROM rows WHERE tool = 'payback.lifetime'")->fetchColumn());
    }

    /** Another session's connection, as the owner's page request has one: it commits on its own. */
    private static function otherSession(): \mysqli
    {
        $db = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $db->query("SET SESSION sql_mode=''");

        return $db;
    }

    /** A registry whose fatigue figures run $during, once, while the sender reads them. */
    private function registryReading(\Closure $during): Registry
    {
        $figures = $this->fatigue;
        $source = new class ($figures, $during) implements \Prosper202\Benchmarks\ContributionSource {
            public function __construct(private FixtureContributionSource $figures, private ?\Closure $during)
            {
            }

            public function windowStats(int $userId, int $asOf): ?array
            {
                $during = $this->during;
                $this->during = null;
                $during?->__invoke();

                return $this->figures->windowStats($userId, $asOf);
            }
        };

        return new Registry([[new FatigueWear(), $source], [new PaybackLifetime(), $this->payback]]);
    }

    /** @return array<string, array{0: string}> */
    public static function whatTheOwnerDoesDuringTheRun(): array
    {
        return ['switches the tool off' => ['off'], 'deletes everything' => ['delete']];
    }

    /** @dataProvider whatTheOwnerDoesDuringTheRun */
    public function testASwitchOffOrADeleteDuringTheRunSendsNothing(string $act): void
    {
        $this->optIn(self::OWNER);
        $live = $this->client();
        $other = self::otherSession();
        $deleted = null;
        $registry = $this->registryReading(function () use ($other, $act, $live, &$deleted): void {
            $registry = $this->registry();
            if ($act === 'off') {
                (new BenchmarkStore(new Connection($other), $registry))->save(self::OWNER, 'ecommerce', 'europe', [FatigueWear::TOOL => false], time());
            } else {
                $deleted = (new BenchmarkDeletes(new Connection($other), $other, $registry, $live))->request(self::OWNER, BenchmarkStore::EVERY_TOOL, time());
            }
        });
        $tally = (new ContributionSender($this->conn(), self::$db, $registry, $live))->run(time(), time() + 60);
        $other->close();

        $this->assertSame([], $this->posted('contribute'), 'A contribution was posted after the owner ' . ($act === 'off' ? 'switched the tool off.' : 'deleted it.'));
        $this->assertSame(0, $tally['sent']);
        $this->assertSame([], array_values(array_filter($this->store()->sends(self::OWNER), static fn (array $r): bool => $r['kind'] === 'contribute')),
            'Nothing is queued to be sent later.');
        if ($act === 'delete') {
            $this->assertSame('deleted', $deleted['state'] ?? null);
            $this->assertSame(0, (int) $this->service?->sqlite()->query("SELECT COUNT(*) FROM rows WHERE install = 'install-9801'")->fetchColumn(),
                'The service holds nothing of the account after the delete it confirmed.');
        }
    }

    public function testADeleteAskedWhileAContributionIsPostedWaitsForItAndThenRemovesIt(): void
    {
        $this->optIn(self::OWNER);
        $url = ($this->service ??= StandInService::start(self::STANDIN_ENV))->url();
        $other = self::otherSession();
        $other->query('SET SESSION innodb_lock_wait_timeout = 1');
        $waited = null;
        $client = function () use ($url, $other, &$waited): BenchmarksClient {
            // The owner's delete, asked as the contribution goes out.
            try {
                (new BenchmarkDeletes(new Connection($other), $other, $this->registry(), static fn (): BenchmarksClient => new BenchmarksClient($url, 5)))
                    ->request(self::OWNER, FatigueWear::TOOL, time());
                $waited = false;
            } catch (\Throwable $e) {
                $waited = str_contains($e->getMessage(), 'Lock wait timeout');
            }

            return new BenchmarksClient($url, 5);
        };
        $this->assertSame(1, $this->sender($client)->run(time(), time() + 60)['sent']);
        $this->assertTrue($waited, 'The delete waited for the post instead of going first.');
        $this->assertTrue($this->store()->switches(self::OWNER)[FatigueWear::TOOL], 'The delete that waited changed nothing.');

        $result = (new BenchmarkDeletes(new Connection($other), $other, $this->registry(), $this->client()))->request(self::OWNER, FatigueWear::TOOL, time());
        $other->close();
        $this->assertSame('deleted', $result['state'], $result['error']);
        $this->assertSame(['fatigue.wear' => 1], $result['deleted'], 'The contribution posted first is the one deleted.');
        $this->assertSame(0, (int) $this->service?->sqlite()->query("SELECT COUNT(*) FROM rows WHERE tool = 'fatigue.wear'")->fetchColumn());
    }

    /**
     * The run reads who has a tool switched on once, at its start, and posts
     * each queued row later: the owner who switches off in between is refused
     * only by the re-read under the account's lock before the post. The
     * switch-off is the owner's save on another session, made while the run
     * posts another account's row (and holds that account's lock, not this
     * one's), and it leaves this account's row queued, so nothing but the
     * re-read stands between it and the service. A delete drops the queued
     * rows as well, so it is not this test's case.
     */
    public function testASwitchOffWhileEarlierQueuedRowsArePostedSendsNothingOfThatTool(): void
    {
        $this->fatigue->figures[self::OTHER] = Figures::fatigue();
        $this->optIn(self::OWNER);
        $this->optIn(self::OTHER);
        $this->assertSame(2, $this->sender($this->client($this->deadUrl()))->run(time(), time() + 60)['queued']);
        $queued = $this->store()->queued(BenchmarkStore::KIND_CONTRIBUTE);
        $this->assertCount(2, $queued);
        [$first, $victim] = [$queued[0], $queued[1]];
        $victimId = (int) $victim['user_id'];
        $this->assertNotSame((int) $first['user_id'], $victimId);

        $url = ($this->service ??= StandInService::start(self::STANDIN_ENV))->url();
        $other = self::otherSession();
        $other->query('SET SESSION innodb_lock_wait_timeout = 2');
        $switchedOff = false;
        $client = function () use ($url, $other, $victimId, &$switchedOff): BenchmarksClient {
            if (!$switchedOff) {
                (new BenchmarkStore(new Connection($other), $this->registry()))
                    ->save($victimId, 'ecommerce', 'europe', [FatigueWear::TOOL => false], time());
                $switchedOff = true;
            }

            return new BenchmarksClient($url, 5);
        };
        $tally = $this->sender($client)->run(time(), time() + 60);
        $other->close();

        $this->assertTrue($switchedOff, 'The owner\'s switch-off ran during the run.');
        $this->assertFalse($this->store()->switches($victimId)[FatigueWear::TOOL]);
        $posted = $this->posted('contribute');
        $this->assertCount(1, $posted, 'A contribution was posted after its owner switched the tool off.');
        $this->assertStringContainsString(substr((string) $first['payload'], 1, -1), $posted[0]['body'], 'The one posted is the other account\'s.');
        $this->assertSame(1, $tally['sent'], (string) json_encode($tally));
        $this->assertSame(BenchmarkStore::QUEUED, $this->latest($victimId)['status'], 'The switched-off row stays unsent.');
    }

    public function testADeleteDropsTheToolsContributionsStillWaitingToBePosted(): void
    {
        $this->optIn(self::OWNER, [FatigueWear::TOOL => true, PaybackLifetime::TOOL => true]);
        $this->assertSame(2, $this->sender($this->client($this->deadUrl()))->run(time(), time() + 60)['queued']);

        $result = (new BenchmarkDeletes($this->conn(), self::$db, $this->registry(), $this->client($this->deadUrl())))
            ->request(self::OWNER, FatigueWear::TOOL, time());
        $this->assertSame('pending', $result['state']);
        $kinds = array_map(static fn (array $r): string => $r['kind'] . ':' . $r['tool'] . ':' . $r['status'], $this->store()->sends(self::OWNER));
        $this->assertSame(['delete:fatigue.wear:queued', 'contribute:payback.lifetime:queued'], $kinds,
            'The deleted tool\'s waiting contribution is gone; the other tool\'s stays.');

        $live = $this->client();
        $this->sender($live)->run(time(), time() + 60);
        $this->assertSame([PaybackLifetime::TOOL], array_map(static fn (array $r): string => self::contribution($r['body'])['tool'], $this->posted('contribute')));
    }

    public function testDeleteAllClearsEveryToolButKeepsTheReceiptAndTheClosedPeriodsRecord(): void
    {
        $this->optIn(self::OWNER, [FatigueWear::TOOL => true, PaybackLifetime::TOOL => true]);
        $this->optIn(self::OTHER);
        $oldId = $this->lastPeriodsRow(self::OWNER);
        $live = $this->client();
        $this->sender($live)->run(time(), time() + 60);
        $previous = Period::previous($this->period);
        $this->assertSame([$previous, $this->period], array_merge(...array_values($this->store()->budget(self::OWNER)[FatigueWear::TOOL])));

        $result = (new BenchmarkDeletes($this->conn(), self::$db, $this->registry(), $live))->request(self::OWNER, BenchmarkStore::EVERY_TOOL, time());
        $this->assertSame('deleted', $result['state']);
        $this->assertSame(['fatigue.wear' => 1, 'payback.lifetime' => 1], $result['deleted']);
        $sends = $this->store()->sends(self::OWNER);
        $this->assertSame(['delete', 'contribute'], array_column($sends, 'kind'), 'The receipt and the closed period\'s record stay.');
        $this->assertSame('*', $sends[0]['tool']);
        $this->assertSame($oldId, (int) $sends[1]['send_id']);
        $this->assertSame(BenchmarkStore::WITHDRAWN, $sends[1]['status']);
        $this->assertSame('', $sends[1]['payload'], 'Its payload is cleared.');
        $this->assertSame([FatigueWear::TOOL => [Period::year($previous) => [$previous]]], $this->store()->budget(self::OWNER),
            'The closed period may have been in a release; the open one is not any more.');
        $this->assertSame([FatigueWear::TOOL => false, PaybackLifetime::TOOL => false], $this->store()->switches(self::OWNER));
        $this->assertCount(1, $this->store()->sends(self::OTHER), 'Another account\'s log is untouched.');
        $this->assertSame(1, (int) $this->service?->sqlite()->query("SELECT COUNT(*) FROM rows WHERE install = 'install-9802'")->fetchColumn());
        // Nothing is sent for the deleted tools afterwards.
        $this->assertSame(0, $this->sender($live)->run(time(), time() + 60)['sent']);
    }

    public function testDeletingAUserQueuesADeleteOfWhatItSharedThatOutlivesTheUser(): void
    {
        $this->addAdmin();
        $this->optIn(self::OWNER, [FatigueWear::TOOL => true, PaybackLifetime::TOOL => true]);
        $this->optIn(self::OTHER);
        $live = $this->client();
        $this->sender($live)->run(time(), time() + 60);
        $contributor = (string) $this->store()->settings(self::OWNER)['contributor_id'];
        $held = static fn (?StandInService $service, string $id): int => (int) $service?->sqlite()
            ->query('SELECT COUNT(*) FROM rows WHERE contributor = ' . $service->sqlite()->quote($id))->fetchColumn();
        $this->assertSame(2, $held($this->service, $contributor));

        (new UserDataPurge(self::$db))->deleteUser(self::OWNER);
        $this->assertSame([], $this->posted('delete'), 'The user\'s delete does not wait on the service.');
        $rows = $this->conn();
        $stmt = $rows->prepareRead('SELECT * FROM 202_benchmark_sends WHERE contributor_id = ? ORDER BY send_id');
        $rows->bind($stmt, 's', [$contributor]);
        $queued = $rows->fetchAll($stmt);
        $this->assertCount(1, $queued, 'One delete queued, the contributions purged.');
        $this->assertSame(['delete', '*', 'queued', 'install-' . self::OWNER],
            [$queued[0]['kind'], $queued[0]['tool'], $queued[0]['status'], $queued[0]['install_hash']]);
        $this->assertNull($this->store()->settings(self::OWNER)['contributor_id'], 'The account\'s settings are purged.');

        $deletes = fn (callable $client): BenchmarkDeletes => new BenchmarkDeletes($this->conn(), self::$db, $this->registry(), $client);
        $this->assertSame(['deleted' => 0, 'pending' => 1, 'refused' => 0], $deletes($this->client($this->deadUrl()))->retryQueued(time(), time() + 60));
        $this->assertSame(2, $held($this->service, $contributor));
        $this->assertSame([], $this->store()->waitingOnTheInstall(), 'A delete the service has not answered is not waiting for a key.');

        $this->assertSame(['deleted' => 1, 'pending' => 0, 'refused' => 0], $deletes($live)->retryQueued(time(), time() + 60));
        $this->assertSame(0, $held($this->service, $contributor), 'The service holds nothing of the deleted user.');
        $this->assertSame(1, $held($this->service, (string) $this->store()->settings(self::OTHER)['contributor_id']), 'Another account\'s rows stay.');
        $sent = json_decode($this->posted('delete')[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['api_key' => 'key-admin', 'install_hash' => 'install-' . self::OWNER],
            array_intersect_key($sent['identity'], ['api_key' => 1, 'install_hash' => 1]), 'Sent with the install\'s identity.');
        $this->assertSame($contributor, $sent['contributor_id']);
        $stmt = $rows->prepareRead('SELECT * FROM 202_benchmark_sends WHERE contributor_id = ?');
        $rows->bind($stmt, 's', [$contributor]);
        $receipt = $rows->fetchAll($stmt);
        $this->assertCount(1, $receipt);
        $this->assertSame(BenchmarkStore::DELETED, $receipt[0]['status']);
        $this->assertNotNull($receipt[0]['receipt_id'], 'The receipt is kept after the user is gone.');
        $this->assertSame(['fatigue.wear' => 1, 'payback.lifetime' => 1], json_decode((string) $receipt[0]['answer'], true)['deleted']);
    }

    private function addAdmin(): void
    {
        self::$db->query("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email, user_time_register,
            install_hash, user_hash, user_active, user_deleted, p202_customer_api_key, user_timezone)
            VALUES (" . self::ADMIN . ", 'bmadmin', 'x', 'bmadmin@example.com', '', 1700000000, 'install-" . self::OWNER . "', 'uh', 1, 0, 'key-admin', 'UTC')");
    }

    /**
     * OWNER's two tools contributed under its own key, then OWNER's key moved
     * to key-elsewhere, beside ADMIN (key-admin) on the same install, and
     * OWNER's fatigue figures changed so a replacing contribution is queued
     * by the next run.
     *
     * @return array{callable(): BenchmarksClient, string} the client and OWNER's contributor id
     */
    private function sharedThenKeyMoved(): array
    {
        $this->addAdmin();
        $this->optIn(self::OWNER, [FatigueWear::TOOL => true, PaybackLifetime::TOOL => true]);
        $live = $this->client();
        $this->assertSame(2, $this->sender($live)->run(time(), time() + 60)['sent']);
        self::$db->query("UPDATE 202_users SET p202_customer_api_key = 'key-elsewhere' WHERE user_id = " . self::OWNER);
        $this->fatigue->figures[self::OWNER]['wear_by_age']['0-13'] = 0.1;

        return [$live, (string) $this->store()->settings(self::OWNER)['contributor_id']];
    }

    /** The stand-in started again on the rows it holds, its authentication answering as $env says. */
    private function refusing(array $env): void
    {
        $this->service?->restart(self::STANDIN_ENV + $env);
    }

    private function heldOf(string $contributor, ?string $tool = null): int
    {
        $sqlite = $this->service?->sqlite();
        $sql = 'SELECT COUNT(*) FROM rows WHERE contributor = ' . $sqlite->quote($contributor) . ($tool === null ? '' : ' AND tool = ' . $sqlite->quote($tool));

        return (int) $sqlite->query($sql)->fetchColumn();
    }

    /** @return list<string> the api_key of every request posted to $endpoint, in order */
    private function keysTo(string $endpoint): array
    {
        return array_map(static fn (array $r): string => json_decode($r['body'], true, 512, JSON_THROW_ON_ERROR)['identity']['api_key'], $this->posted($endpoint));
    }

    /** @return list<string> the kind of each row waiting on the install, by send id */
    private function waitingKinds(string $error): array
    {
        return array_column(array_values(array_filter($this->store()->waitingOnTheInstall(), static fn (array $r): bool => $r['error'] === $error)), 'kind');
    }

    private function deletes(callable $client): BenchmarkDeletes
    {
        return new BenchmarkDeletes($this->conn(), self::$db, $this->registry(), $client);
    }

    public function testADeleteRefusedAsBoundElsewhereIsSentWithTheInstallsNextKey(): void
    {
        [$live, $contributor] = $this->sharedThenKeyMoved();
        $this->refusing(['BENCHMARKS_STANDIN_UNBOUND_KEYS' => 'key-elsewhere']);

        $result = $this->deletes($live)->request(self::OWNER, PaybackLifetime::TOOL, time());
        $this->assertSame('deleted', $result['state'], $result['error']);
        $this->assertSame(['key-elsewhere', 'key-admin'], $this->keysTo('delete'), 'The account\'s own key first, then the install\'s next, once each.');
        $this->assertSame(0, $this->heldOf($contributor, PaybackLifetime::TOOL));
        $this->assertSame([], $this->store()->waitingOnTheInstall());
    }

    public function testASendRefusedForItsOwnKeyIsNeverPostedUnderAnotherKey(): void
    {
        [$live, $contributor] = $this->sharedThenKeyMoved();
        $this->refusing(['BENCHMARKS_STANDIN_UNBOUND_KEYS' => 'key-elsewhere']);

        $this->assertSame(['sent' => 0, 'queued' => 1, 'refused' => 0], array_intersect_key($this->sender($live)->run(time(), time() + 60), ['sent' => 1, 'queued' => 1, 'refused' => 1]));
        $this->assertSame(['key-elsewhere'], array_slice($this->keysTo('contribute'), 2), 'One call, under the account\'s own key; key-admin is accepted and never used.');
        $latest = $this->latest(self::OWNER);
        $this->assertSame(BenchmarkStore::QUEUED, $latest['status'], 'Neither sent nor refused for good.');
        $this->assertSame(InstallRefusal::NEEDS_OWN_KEY, $latest['error']);
        $this->assertSame(['contribute'], $this->waitingKinds(InstallRefusal::NEEDS_OWN_KEY));
        $this->assertCount(1, $this->store()->waitingContributions(self::OWNER));
        $this->sender($live)->run(time(), time() + 60);
        $this->assertSame(['key-elsewhere', 'key-elsewhere'], array_slice($this->keysTo('contribute'), 2), 'One call per attempt.');

        // A delete for the same account still moves on to the install's next key.
        $result = $this->deletes($live)->request(self::OWNER, PaybackLifetime::TOOL, time());
        $this->assertSame('deleted', $result['state'], $result['error']);
        $this->assertSame(['key-elsewhere', 'key-admin'], $this->keysTo('delete'));
        $this->assertSame(0, $this->heldOf($contributor, PaybackLifetime::TOOL));

        // Once the account's own key is accepted, the same contribution goes under it.
        $this->refusing([]);
        $this->assertSame(1, $this->sender($live)->run(time(), time() + 60)['sent']);
        $this->assertSame(['key-elsewhere', 'key-elsewhere', 'key-elsewhere'], array_slice($this->keysTo('contribute'), 2));
        $this->assertSame('replaced', $this->latest(self::OWNER)['status']);
        $this->assertSame([], $this->store()->waitingOnTheInstall());
    }

    public function testAKeylessAccountDoesNotContributeUnderAnInstallKey(): void
    {
        [$live] = $this->sharedThenKeyMoved();
        $owner = self::OWNER;
        self::$db->query("UPDATE 202_users SET p202_customer_api_key = '' WHERE user_id = $owner");
        $before = $this->keysTo('contribute');

        $this->assertSame(1, $this->sender($live)->run(time(), time() + 60)['queued']);
        $this->assertSame($before, $this->keysTo('contribute'));
        $this->assertSame(InstallRefusal::NEEDS_OWN_KEY, $this->latest(self::OWNER)['error']);
    }

    public function testAKeyTheServiceDoesNotKnowIsFollowedByTheInstallsNextKeyForADeleteOnly(): void
    {
        [$live, $contributor] = $this->sharedThenKeyMoved();
        $this->refusing(['BENCHMARKS_STANDIN_INVALID_KEYS' => 'key-elsewhere']);

        $this->assertSame(1, $this->sender($live)->run(time(), time() + 60)['queued']);
        $this->assertSame(['key-elsewhere'], array_slice($this->keysTo('contribute'), 2));
        $this->assertSame(InstallRefusal::NEEDS_OWN_KEY, $this->latest(self::OWNER)['error']);
        $result = $this->deletes($live)->request(self::OWNER, BenchmarkStore::EVERY_TOOL, time());
        $this->assertSame('deleted', $result['state'], $result['error']);
        $this->assertSame(['key-elsewhere', 'key-admin'], $this->keysTo('delete'));
        $this->assertSame(0, $this->heldOf($contributor));
    }

    public function testADeleteEveryKeyIsRefusedForStaysQueuedAndIsShownToTheAdmin(): void
    {
        [$live, $contributor] = $this->sharedThenKeyMoved();
        $this->refusing(['BENCHMARKS_STANDIN_UNBOUND_KEYS' => 'key-elsewhere,key-admin']);

        $result = $this->deletes($live)->request(self::OWNER, BenchmarkStore::EVERY_TOOL, time());
        $this->assertSame('pending', $result['state']);
        $this->assertSame(InstallRefusal::NEEDS_INSTALL_KEY, $result['error']);
        $this->assertSame(['key-elsewhere', 'key-admin'], $this->keysTo('delete'));
        $queued = $this->store()->queuedDeletes(self::OWNER);
        $this->assertCount(1, $queued, 'Kept queued, never refused.');
        $this->assertSame(InstallRefusal::NEEDS_INSTALL_KEY, $queued[0]['error']);
        $waiting = $this->store()->waitingOnTheInstall();
        $this->assertSame([(int) $queued[0]['send_id']], array_map(static fn (array $r): int => (int) $r['send_id'], $waiting));
        $this->assertSame(self::OWNER, (int) $waiting[0]['user_id']);
        $this->assertSame(2, $this->heldOf($contributor));

        $this->assertSame(['deleted' => 0, 'pending' => 1, 'refused' => 0], $this->deletes($live)->retryQueued(time(), time() + 60));
        $this->assertCount(4, $this->keysTo('delete'), 'The hourly retry tries every key again.');
        $this->assertCount(1, $this->store()->waitingOnTheInstall());

        // An active account given the install's key lets it go.
        self::$db->query("UPDATE 202_users SET p202_customer_api_key = 'key-" . self::OWNER . "' WHERE user_id = " . self::ADMIN);
        $this->assertSame(['deleted' => 1, 'pending' => 0, 'refused' => 0], $this->deletes($live)->retryQueued(time(), time() + 60));
        $this->assertSame(0, $this->heldOf($contributor));
        $this->assertSame([], $this->store()->waitingOnTheInstall());
    }

    public function testABlockedInstallKeepsDeletesAndSendsQueuedAndTellsTheAdmin(): void
    {
        [$live, $contributor] = $this->sharedThenKeyMoved();
        $this->refusing(['BENCHMARKS_STANDIN_BLOCKED_INSTALLS' => 'install-' . self::OWNER]);

        $this->assertSame(1, $this->sender($live)->run(time(), time() + 60)['queued']);
        $this->assertSame(['key-elsewhere'], array_slice($this->keysTo('contribute'), 2), 'One call: another key is no use.');
        $this->assertSame(BenchmarkStore::QUEUED, $this->latest(self::OWNER)['status']);
        $result = $this->deletes($live)->request(self::OWNER, PaybackLifetime::TOOL, time());
        $this->assertSame(['pending', InstallRefusal::BLOCKED], [$result['state'], $result['error']]);
        $this->assertSame(['key-elsewhere'], $this->keysTo('delete'));
        $this->assertSame(['contribute', 'delete'], $this->waitingKinds(InstallRefusal::BLOCKED));
        $this->assertStringContainsString('Prosper202 support', InstallRefusal::WAITING[InstallRefusal::BLOCKED]);
        $this->assertSame(['deleted' => 0, 'pending' => 1, 'refused' => 0], $this->deletes($live)->retryQueued(time(), time() + 60));

        $this->refusing([]);
        $this->assertSame(['deleted' => 1, 'pending' => 0, 'refused' => 0], $this->deletes($live)->retryQueued(time(), time() + 60));
        $this->assertSame(1, $this->sender($live)->run(time(), time() + 60)['sent']);
        $this->assertSame(0, $this->heldOf($contributor, PaybackLifetime::TOOL));
        $this->assertSame([], $this->store()->waitingOnTheInstall());
    }

    public function testAnInstallHashTheServiceRefusesKeepsItQueuedAndTellsTheAdmin(): void
    {
        [$live] = $this->sharedThenKeyMoved();
        self::$db->query("UPDATE 202_users SET install_hash = '" . str_repeat('h', 71) . "' WHERE user_id IN (" . self::OWNER . ', ' . self::ADMIN . ')');

        $this->assertSame(1, $this->sender($live)->run(time(), time() + 60)['queued']);
        $this->assertSame(['key-elsewhere'], array_slice($this->keysTo('contribute'), 2), 'One call: the hash is the same under every key.');
        $result = $this->deletes($live)->request(self::OWNER, PaybackLifetime::TOOL, time());
        $this->assertSame(['pending', InstallRefusal::HASH_INVALID], [$result['state'], $result['error']]);
        $this->assertSame(['key-elsewhere'], $this->keysTo('delete'));
        $this->assertSame(['contribute', 'delete'], $this->waitingKinds(InstallRefusal::HASH_INVALID));
    }

    public function testAnUnavailableAuthenticationIsRetriedLikeAnUnreachableService(): void
    {
        [$live, $contributor] = $this->sharedThenKeyMoved();
        $this->refusing(['BENCHMARKS_STANDIN_AUTH_DOWN' => '1']);

        $this->assertSame(1, $this->sender($live)->run(time(), time() + 60)['queued']);
        $this->assertStringContainsString('[auth_unavailable]', (string) $this->latest(self::OWNER)['error']);
        $result = $this->deletes($live)->request(self::OWNER, PaybackLifetime::TOOL, time());
        $this->assertSame('pending', $result['state']);
        $this->assertSame(['key-elsewhere'], array_slice($this->keysTo('contribute'), 2), 'No other key is tried.');
        $this->assertSame(['key-elsewhere'], $this->keysTo('delete'));
        $this->assertSame([], $this->store()->waitingOnTheInstall(), 'Not the admin\'s to fix.');

        $this->refusing([]);
        $this->assertSame(['deleted' => 1, 'pending' => 0, 'refused' => 0], $this->deletes($live)->retryQueued(time(), time() + 60));
        $this->assertSame(1, $this->sender($live)->run(time(), time() + 60)['sent']);
        $this->assertSame(0, $this->heldOf($contributor, PaybackLifetime::TOOL));
    }

    public function testAServiceBeforeTheCodesStillMovesOnFromA403WithNoField(): void
    {
        [$live, $contributor] = $this->sharedThenKeyMoved();
        $this->refusing(['BENCHMARKS_STANDIN_NO_CODES' => '1', 'BENCHMARKS_STANDIN_UNBOUND_KEYS' => 'key-elsewhere']);

        $this->assertSame(1, $this->sender($live)->run(time(), time() + 60)['queued']);
        $this->assertSame(['key-elsewhere'], array_slice($this->keysTo('contribute'), 2), 'A contribution never moves on.');
        $this->assertSame(InstallRefusal::NEEDS_OWN_KEY, $this->latest(self::OWNER)['error']);
        $result = $this->deletes($live)->request(self::OWNER, BenchmarkStore::EVERY_TOOL, time());
        $this->assertSame('deleted', $result['state'], $result['error']);
        $this->assertSame(['key-elsewhere', 'key-admin'], $this->keysTo('delete'));
        $this->assertSame(0, $this->heldOf($contributor));
    }

    public function testAnotherRefusalOfADeleteIsKeptAfterOneCall(): void
    {
        [$live, $contributor] = $this->sharedThenKeyMoved();
        $store = $this->store();
        $payload = json_encode(['contributor_id' => $contributor, 'tool' => 'no.such.tool'], JSON_THROW_ON_ERROR);
        $sendId = $store->queueDelete(self::OWNER, 'no.such.tool', $contributor, 'install-' . self::OWNER, $payload, time());

        $tally = $this->deletes($live)->retryQueued(time(), time() + 60);
        $this->assertSame(['deleted' => 0, 'pending' => 0, 'refused' => 1], $tally);
        $this->assertSame(['key-elsewhere'], $this->keysTo('delete'), 'One call: no other key is tried.');
        $row = array_values(array_filter($store->sends(self::OWNER), static fn (array $r): bool => (int) $r['send_id'] === $sendId))[0];
        $this->assertSame(BenchmarkStore::REFUSED, $row['status']);
        $this->assertStringContainsString('(tool)', (string) $row['error']);
        $this->assertSame([], $this->store()->waitingOnTheInstall());
        $this->assertSame(2, $this->heldOf($contributor));
    }

    public function testAnAcknowledgedDeleteCannotBeRetriedAfterASubsequentContribution(): void
    {
        $now = time();
        $tool = FatigueWear::TOOL;
        $live = $this->client();
        $this->optIn(self::OTHER);
        $this->optIn(self::OWNER);
        $this->assertSame(2, $this->sender($live)->run($now, $now + 60)['sent']);
        $contributor = $this->store()->settings(self::OWNER)['contributor_id'];
        $down = $this->deletes($this->client($this->deadUrl()));
        $this->assertSame('pending', $down->request(self::OTHER, $tool, $now)['state']);
        $ownerDelete = $down->request(self::OWNER, $tool, $now);
        $this->assertSame('pending', $ownerDelete['state']);
        $otherDb = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $otherConn = new Connection($otherDb);
        $registry = $this->registry();
        $otherStore = new BenchmarkStore($otherConn, $registry);
        $pauseFirstAttempt = true;
        try {
            $worker = $this->deletes(function () use (
                &$pauseFirstAttempt, $live, $otherDb, $otherConn, $otherStore, $registry, $contributor, $ownerDelete, $tool, $now
            ): BenchmarksClient {
                if ($pauseFirstAttempt) {
                    $pauseFirstAttempt = false;
                    // This worker has already read the queue. A second worker
                    // acknowledges OWNER's deletion while the first is busy with OTHER.
                    $otherConn->transaction(function () use ($live, $otherDb, $otherStore, $contributor, $ownerDelete, $tool, $now): void {
                        $otherStore->settingsForUpdate(self::OWNER);
                        $identity = BenchmarkIdentity::forUser($otherDb, self::OWNER);
                        $answer = $live()->delete(PayloadBuilder::body($identity, PayloadBuilder::deletion($contributor, $tool)));
                        $this->assertTrue($answer->ok());
                        $otherStore->recordAttempt(self::OWNER, $ownerDelete['send_id'], BenchmarkStore::DELETED,
                            $answer->json['receipt_id'], json_encode($answer->json, JSON_THROW_ON_ERROR), null, $now);
                        $otherStore->clearAfterDelete(self::OWNER, $tool, $now);
                    });
                    $otherStore->save(self::OWNER, 'ecommerce', 'europe', [$tool => true], $now);
                    $this->assertSame(1, (new ContributionSender($otherConn, $otherDb, $registry, $live))->run($now, $now + 60)['sent']);
                }

                return $live();
            });
            $tally = $worker->retryQueued($now, time() + 60);
        } finally {
            $otherDb->close();
        }

        $this->assertSame(['deleted' => 1, 'pending' => 0, 'refused' => 0], $tally);
        $this->assertSame(['key-' . self::OWNER, 'key-' . self::OTHER], $this->keysTo('delete'));
        $this->assertSame(1, $this->heldOf($contributor, $tool));
        $this->assertNotNull($this->latest(self::OWNER, $tool));
    }

    public function testAReadRefusedForTheKeyMovesOnAndARefusalOfTheInstallIsNeverKept(): void
    {
        [$live] = $this->sharedThenKeyMoved();
        $this->refusing(['BENCHMARKS_STANDIN_UNBOUND_KEYS' => 'key-elsewhere']);
        $reader = new BenchmarkReader($this->conn(), self::$db, $this->registry(), $live);
        $read = $reader->read(self::OWNER, PaybackLifetime::TOOL, time());
        $this->assertNull($read->reason, $read->words);
        $this->assertSame(['key-elsewhere', 'key-admin'], $this->keysTo('read'));

        $this->refusing(['BENCHMARKS_STANDIN_BLOCKED_INSTALLS' => 'install-' . self::OWNER]);
        $kept = static fn (): int => (int) self::$db->query('SELECT COUNT(*) AS n FROM 202_benchmark_reads WHERE user_id = ' . self::OWNER)->fetch_assoc()['n'];
        $before = $kept();
        $blocked = $reader->read(self::OWNER, PaybackLifetime::TOOL, time() + 86401);
        $this->assertSame([ReadResult::REFUSED, InstallRefusal::BLOCKED], [$blocked->reason, $blocked->words]);
        $this->assertSame(['privacy' => null, 'words' => InstallRefusal::BLOCKED], $reader->privacy(self::OWNER, time() + 86401));
        $this->assertSame($before, $kept(), 'A refusal of the install is never kept.');
        $this->refusing([]);
        $this->assertNull($reader->read(self::OWNER, PaybackLifetime::TOOL, time() + 86401)->reason, 'Asked again at once.');
    }

    public function testDeletingAUserThatNeverSharedQueuesNothing(): void
    {
        (new UserDataPurge(self::$db))->deleteUser(self::OTHER);
        $this->assertSame([], $this->store()->sends(self::OTHER));
    }

    public function testADeleteForAnAccountThatNeverSharedSendsNothing(): void
    {
        $result = (new BenchmarkDeletes($this->conn(), self::$db, $this->registry(), $this->client()))->request(self::OWNER, BenchmarkStore::EVERY_TOOL, time());
        $this->assertSame('nothing_sent', $result['state']);
        $this->assertSame([], $this->posted('delete'));
    }

    public function testEachAccountReadsAndWritesOnlyItsOwnRows(): void
    {
        $this->optIn(self::OWNER);
        $this->optIn(self::OTHER);
        $this->sender($this->client())->run(time(), time() + 60);
        $owners = array_unique(array_map(static fn (array $r): int => (int) $r['user_id'], $this->store()->sends(self::OTHER)));
        $this->assertSame([self::OTHER], array_values($owners));
        $mine = $this->latest(self::OWNER);
        $refused = false;
        try {
            $this->store()->recordAttempt(self::OTHER, (int) $mine['send_id'], BenchmarkStore::REFUSED, null, null, 'x', time());
        } catch (\RuntimeException) {
            $refused = true;
        }
        $this->assertTrue($refused, 'An account wrote another account\'s row.');
        $this->assertSame('stored', $this->latest(self::OWNER)['status']);
        $this->store()->clearAfterDelete(self::OTHER, BenchmarkStore::EVERY_TOOL, time());
        $this->assertNotNull($this->latest(self::OWNER));
        $this->assertNull($this->latest(self::OTHER));
        $everyone = array_unique(array_map(static fn (array $r): int => (int) $r['user_id'], $this->store()->sends(null)));
        $this->assertSame([self::OWNER], array_values(array_intersect($everyone, [self::OWNER, self::OTHER])));
        $this->assertSame([], $this->store()->budget(self::OTHER));
        $this->assertNotEquals($this->store()->settings(self::OWNER)['contributor_id'], $this->store()->settings(self::OTHER)['contributor_id']);
    }

    public function testAReadIsKeptADayAndAskedAgainOnceTheAccountContributed(): void
    {
        $this->addAdmin();
        $this->optIn(self::OWNER);
        $client = $this->client();
        $reader = new BenchmarkReader($this->conn(), self::$db, $this->registry(), $client);
        $first = $reader->read(self::OWNER, FatigueWear::TOOL, time());
        $this->assertSame(ReadResult::CONTRIBUTE_TO_READ, $first->reason);
        $again = $reader->read(self::OWNER, FatigueWear::TOOL, time());
        $this->assertTrue($again->fromKept);
        $this->assertCount(1, $this->posted('read'));
        $this->assertSame(['business_type' => 'ecommerce', 'region' => 'europe', 'source_type' => 'social'],
            json_decode($this->posted('read')[0]['body'], true)['group'], 'The read names the whole cell.');
        // A day later it is asked again.
        $this->assertFalse($reader->read(self::OWNER, FatigueWear::TOOL, time() + 86401)->fromKept);
        $this->assertCount(2, $this->posted('read'));

        $this->sender($client)->run(time(), time() + 60);
        $read = $reader->read(self::OWNER, FatigueWear::TOOL, time());
        $this->assertNull($read->reason, $read->words);
        $this->assertFalse($read->fromKept);
        $this->assertSame('cell', $read->benchmark['group_level']);
        $this->assertSame($this->period, $read->benchmark['period']);
        $this->assertSame(['wear_by_age.0-13', 'wear_by_age.14-41', 'wear_by_age.42+'], array_keys($read->benchmark['stats']));
        $this->assertSame(0.02, $read->benchmark['stats']['wear_by_age.0-13']['p50']);
        $this->assertNull($read->benchmark['stats']['wear_by_age.42+']);
        // A change of group is another key.
        $this->store()->save(self::OWNER, 'agency', 'europe', [], time());
        $this->assertFalse($reader->read(self::OWNER, FatigueWear::TOOL, time())->fromKept);
    }

    public function testThePrivacySettingsAreReadFromTheServiceAndKeptADay(): void
    {
        $this->optIn(self::OWNER);
        $reader = new BenchmarkReader($this->conn(), self::$db, $this->registry(), $this->client());
        $this->assertSame(['privacy' => ['epsilon_release' => 1.0, 'releases_per_year' => 2], 'words' => ''], $reader->privacy(self::OWNER, time()));
        $reader->privacy(self::OWNER, time());
        $this->assertCount(1, $this->posted('accepted'));
        $dead = new BenchmarkReader($this->conn(), self::$db, $this->registry(), $this->client($this->deadUrl()));
        $this->assertNotNull($dead->privacy(self::OWNER, time())['privacy'], 'A kept answer is used while the service is down.');
        $answer = $dead->privacy(self::OWNER, time() + 86401);
        $this->assertNull($answer['privacy']);
        $this->assertStringContainsString('could not be reached', $answer['words']);
    }

    public function testAnUnreachableReadIsNeverKept(): void
    {
        $this->optIn(self::OWNER);
        $reader = new BenchmarkReader($this->conn(), self::$db, $this->registry(), $this->client($this->deadUrl()));
        $this->assertSame(ReadResult::UNREACHABLE, $reader->read(self::OWNER, FatigueWear::TOOL, time())->reason);
        $this->assertNull($reader->privacy(self::OWNER, time())['privacy']);
        $kept = self::$db->query('SELECT COUNT(*) AS n FROM 202_benchmark_reads WHERE user_id = ' . self::OWNER)->fetch_assoc();
        $this->assertSame(0, (int) $kept['n']);
    }

    public function testMalformedBenchmarksAreNotKeptAndRecoverImmediately(): void
    {
        $this->optIn(self::OWNER);
        $this->withResponseFile(function (string $responseFile): void {
            $client = $this->client();
            $this->assertSame(1, $this->sender($client)->run(time(), time() + 60)['sent']);
            $reader = new BenchmarkReader($this->conn(), self::$db, $this->registry(), $client);
            $now = time();
            $valid = $reader->read(self::OWNER, FatigueWear::TOOL, $now);
            $this->assertNull($valid->reason, $valid->words);
            $this->assertNotNull($valid->benchmark);
            $malformed = $valid->benchmark;
            $malformed['stats'] = [];
            $store = $this->store();
            $store->clearReads(self::OWNER, FatigueWear::TOOL);
            $key = $this->benchmarkReadKey(self::OWNER, FatigueWear::TOOL);
            $requests = count($this->posted('read'));

            foreach ([['ok' => true], ['ok' => true, 'benchmark' => $malformed]] as $body) {
                $this->assertNotFalse(
                    file_put_contents($responseFile, json_encode(['read' => $body], JSON_THROW_ON_ERROR))
                );
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    $read = $reader->read(self::OWNER, FatigueWear::TOOL, $now);
                    $this->assertSame(ReadResult::UNREACHABLE, $read->reason);
                    $this->assertNull($read->benchmark);
                    $this->assertFalse($read->fromKept);
                    $this->assertNull($store->keptRead(self::OWNER, $key));
                    $this->assertCount(++$requests, $this->posted('read'));
                }
            }

            $this->assertNotFalse(file_put_contents($responseFile, '{}'));
            $recovered = $reader->read(self::OWNER, FatigueWear::TOOL, $now);
            $this->assertNull($recovered->reason, $recovered->words);
            $this->assertFalse($recovered->fromKept);
            $this->assertCount(++$requests, $this->posted('read'));
            $this->assertNotNull($store->keptRead(self::OWNER, $key));
            $this->assertTrue($reader->read(self::OWNER, FatigueWear::TOOL, $now)->fromKept);
            $this->assertCount($requests, $this->posted('read'));
        });
    }

    public function testMalformedKeptBenchmarksAreFetchedAgain(): void
    {
        $this->optIn(self::OWNER);
        $client = $this->client();
        $this->assertSame(1, $this->sender($client)->run(time(), time() + 60)['sent']);
        $reader = new BenchmarkReader($this->conn(), self::$db, $this->registry(), $client);
        $now = time();
        $valid = $reader->read(self::OWNER, FatigueWear::TOOL, $now);
        $this->assertNull($valid->reason, $valid->words);
        $this->assertNotNull($valid->benchmark);
        $malformed = $valid->benchmark;
        $malformed['version'] = 2;
        $store = $this->store();
        $key = $this->benchmarkReadKey(self::OWNER, FatigueWear::TOOL);
        $requests = count($this->posted('read'));
        $answers = [
            ['status' => 200, 'json' => ['ok' => true]],
            ['status' => 200, 'json' => ['ok' => true, 'benchmark' => $malformed]],
            ['status' => 200, 'json' => ['ok' => false, 'benchmark' => $valid->benchmark]],
            ['status' => 403, 'json' => ['ok' => false, 'error' => 'blocked', 'code' => 'install_blocked']],
        ];
        foreach ($answers as $answer) {
            $store->keepRead(self::OWNER, $key, FatigueWear::TOOL, json_encode($answer, JSON_THROW_ON_ERROR), $now);
            $read = $reader->read(self::OWNER, FatigueWear::TOOL, $now);
            $this->assertNull($read->reason, $read->words);
            $this->assertFalse($read->fromKept);
            $this->assertCount(++$requests, $this->posted('read'));
            $this->assertTrue($reader->read(self::OWNER, FatigueWear::TOOL, $now)->fromKept);
            $this->assertCount($requests, $this->posted('read'));
        }
    }

    public function testMalformedPrivacyIsNotKeptAndOldMalformedAnswersAreFetchedAgain(): void
    {
        $this->optIn(self::OWNER);
        $this->withResponseFile(function (string $responseFile): void {
            $reader = new BenchmarkReader($this->conn(), self::$db, $this->registry(), $this->client());
            $store = $this->store();
            $key = hash('sha256', "accepted\n{}");
            $now = time();
            $requests = 0;
            $bodies = [
                ['ok' => true],
                ['ok' => true, 'privacy' => ['epsilon_release' => -1, 'releases_per_year' => 2]],
                ['ok' => true, 'privacy' => ['epsilon_release' => 1, 'releases_per_year' => '2']],
            ];
            foreach ($bodies as $body) {
                $this->assertNotFalse(
                    file_put_contents($responseFile, json_encode(['accepted' => $body], JSON_THROW_ON_ERROR))
                );
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    $privacy = $reader->privacy(self::OWNER, $now);
                    $this->assertNull($privacy['privacy']);
                    $this->assertStringContainsString('did not say how releases are built', $privacy['words']);
                    $this->assertNull($store->keptRead(self::OWNER, $key));
                    $this->assertCount(++$requests, $this->posted('accepted'));
                }
            }

            $this->assertNotFalse(file_put_contents($responseFile, '{}'));
            $expected = ['privacy' => ['epsilon_release' => 1.0, 'releases_per_year' => 2], 'words' => ''];
            $this->assertSame($expected, $reader->privacy(self::OWNER, $now));
            $this->assertCount(++$requests, $this->posted('accepted'));
            $this->assertSame($expected, $reader->privacy(self::OWNER, $now));
            $this->assertCount($requests, $this->posted('accepted'));

            foreach ($bodies as $body) {
                $store->keepRead(
                    self::OWNER,
                    $key,
                    '',
                    json_encode(['status' => 200, 'json' => $body], JSON_THROW_ON_ERROR),
                    $now
                );
                $this->assertSame($expected, $reader->privacy(self::OWNER, $now));
                $this->assertCount(++$requests, $this->posted('accepted'));
                $this->assertSame($expected, $reader->privacy(self::OWNER, $now));
                $this->assertCount($requests, $this->posted('accepted'));
            }
        });
    }

    public function testANotEnoughDataReadIsStillKept(): void
    {
        $this->optIn(self::OWNER);
        $client = $this->client();
        $this->assertSame(1, $this->sender($client)->run(time(), time() + 60)['sent']);
        $this->assertNotNull($this->service);
        $this->service->restart(['BENCHMARKS_STANDIN_MIN' => '2'] + self::STANDIN_ENV);
        $reader = new BenchmarkReader($this->conn(), self::$db, $this->registry(), $client);
        $now = time();
        $first = $reader->read(self::OWNER, FatigueWear::TOOL, $now);
        $this->assertSame(ReadResult::NOT_ENOUGH_DATA, $first->reason);
        $this->assertFalse($first->fromKept);
        $again = $reader->read(self::OWNER, FatigueWear::TOOL, $now);
        $this->assertSame(ReadResult::NOT_ENOUGH_DATA, $again->reason);
        $this->assertTrue($again->fromKept);
        $this->assertCount(1, $this->posted('read'));
    }

    private function benchmarkReadKey(int $userId, string $tool): string
    {
        $contributorId = $this->store()->settings($userId)['contributor_id'];
        $next = $this->next($userId, $tool);
        $this->assertNotNull($contributorId);
        $this->assertNotNull($next->json);
        $payload = json_decode($next->json, true, 512, JSON_THROW_ON_ERROR);
        $request = PayloadBuilder::readRequest(
            $this->registry()->definition($tool),
            $contributorId,
            $payload['contribution']['group']
        );

        return hash('sha256', "read\n" . $request);
    }

    private function withResponseFile(callable $test): void
    {
        $dir = dirname(__DIR__, 2) . '/build/benchmarks-response-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700, true)) {
            throw new \RuntimeException('Could not create the benchmark response directory.');
        }
        $responseFile = $dir . '/responses.json';
        try {
            $this->assertNotFalse(file_put_contents($responseFile, '{}'));
            $this->service = StandInService::start(
                self::STANDIN_ENV + ['BENCHMARKS_STANDIN_RESPONSE_FILE' => $responseFile]
            );
            $test($responseFile);
        } finally {
            $this->service?->stop();
            $this->service = null;
            if (is_file($responseFile)) {
                $this->assertTrue(unlink($responseFile));
            }
            $this->assertTrue(rmdir($dir));
        }
    }

    /**
     * A real Customer LTV book (a simulated one, loaded as the payback
     * simulation loads it) for SimulationHarness::USER, with its traffic
     * sources' kinds picked and payback sharing on, read only through the
     * real sources (Registry::forDatabase(), as the cron and the page build
     * it).
     */
    private function realPaybackAccount(int $days = 150): Registry
    {
        $u = SimulationHarness::USER;
        foreach (['202_benchmark_reads', '202_benchmark_sends', '202_benchmark_tools', '202_benchmark_settings', '202_benchmark_source_kinds',
            '202_payback_learning', '202_users_pref'] as $table) {
            self::$db->query('DELETE FROM ' . $table . ' WHERE user_id = ' . $u);
        }
        self::$db->query('DELETE FROM 202_users WHERE user_id = ' . $u);
        self::$db->query("INSERT INTO 202_users (user_id, user_name, user_pass, user_email, user_dash_email, user_time_register,
            install_hash, user_hash, user_active, user_deleted, p202_customer_api_key, user_timezone)
            VALUES ($u, 'bmreal', 'x', 'bmreal@example.com', '', 1700000000, 'install-real', 'uh', 1, 0, 'key-real', 'UTC')");
        self::$db->query("INSERT INTO 202_users_pref (user_id, user_account_currency) VALUES ($u, 'USD')");
        $config = Scenarios::make('falling', 424242, ['months' => $days / (365.25 / 12), 'now' => time() - 3600]);
        SimulationHarness::load(self::$db, BookSimulator::simulate($config));
        (new SourceKinds($this->conn()))->save($u, [1 => 'search', 2 => 'social'], time());
        $registry = Registry::forDatabase(self::$db);
        $this->assertInstanceOf(PaybackLifetimeSource::class, $registry->source(PaybackLifetime::TOOL), 'The cron and the page read the real source.');
        $this->assertSame([PaybackLifetime::TOOL], $registry->tools(), 'A tool with no source of its own is not offered.');
        (new BenchmarkStore($this->conn(), $registry))->save($u, 'subscription_software', 'north_america', [PaybackLifetime::TOOL => true], time());

        return $registry;
    }

    public function testTheRealPaybackSourceIsWhatThePreviewShowsAndTheCronSends(): void
    {
        $u = SimulationHarness::USER;
        $registry = $this->realPaybackAccount();
        $now = time();
        $next = NextContribution::of(new BenchmarkStore($this->conn(), $registry), $registry, $u, PaybackLifetime::TOOL, $now);
        $this->assertSame(NextContribution::READY, $next->state, $next->reason);

        $history = (new PaybackHistory($this->conn()))->read($u, 'USD', 'UTC', $now);
        $figures = PaybackLifetimeFigures::of($history, (new SourceKinds($this->conn()))->of($u))['figures'];
        $expected = PayloadBuilder::bucket(new PaybackLifetime(), $figures);
        $sent = self::contribution((string) $next->json);
        $this->assertSame(['business_type' => 'subscription_software', 'region' => 'north_america'] + $expected['group'], $sent['group']);
        $this->assertEquals($expected['values'], $sent['values'], 'The preview carries the tool\'s own figures, bucketed.');
        $this->assertNotNull($sent['values']['churn']['1']);

        $tally = (new ContributionSender($this->conn(), self::$db, $registry, $this->client()))->run($now, $now + 60);
        $this->assertSame(1, $tally['sent'], json_encode($tally));
        $posted = $this->posted('contribute');
        $this->assertCount(1, $posted);
        $this->assertStringContainsString(substr((string) $next->json, 1, -1), $posted[0]['body']);
        $this->assertSame('stored', (new BenchmarkStore($this->conn(), $registry))->latestInPeriod($u, PaybackLifetime::TOOL, 1, $this->period)['status']);
    }

    public function testADeleteClearsTheRealPaybackContribution(): void
    {
        $u = SimulationHarness::USER;
        $registry = $this->realPaybackAccount();
        $client = $this->client();
        $this->assertSame(1, (new ContributionSender($this->conn(), self::$db, $registry, $client))->run(time(), time() + 60)['sent']);
        $result = (new BenchmarkDeletes($this->conn(), self::$db, $registry, $client))->request($u, PaybackLifetime::TOOL, time());
        $this->assertSame('deleted', $result['state'], $result['error']);
        $this->assertSame(1, $result['deleted'][PaybackLifetime::TOOL]);
        $left = self::$db->query('SELECT COUNT(*) AS n FROM 202_benchmark_sends WHERE user_id = ' . $u . " AND tool = 'payback.lifetime' AND status = 'stored'");
        $this->assertNotFalse($left);
        $this->assertSame(0, (int) $left->fetch_assoc()['n']);
        $this->assertFalse((new BenchmarkStore($this->conn(), $registry))->switches($u)[PaybackLifetime::TOOL]);
    }

    public function testAServedBenchmarkReachesThePaybackFitShownByDefaultAndAsItsPriorWhenBlended(): void
    {
        $u = SimulationHarness::USER;
        $registry = $this->realPaybackAccount();
        $client = $this->client();
        $read = new PaybackBenchmarkRead($this->conn(), $client);
        $refresh = new PaybackLearningRefresh($this->conn(), null, $read);

        // Before it contributes, the service refuses the read (no grace here): the fit says so and blends nothing.
        $model = $refresh->refresh($u, time())['model'];
        $this->assertNull($model['prior']['benchmark']);
        $this->assertSame(ReadResult::CONTRIBUTE_TO_READ, $model['prior']['benchmark_read']['reason']);
        $this->assertSame('none', PaybackLearning::described($model)['shared_benchmark']['state']);

        $this->assertSame(1, (new ContributionSender($this->conn(), self::$db, $registry, $client))->run(time(), time() + 60)['sent']);
        $sent = self::contribution($this->posted('contribute')[0]['body']);

        // By default (BLEND_BY_DEFAULT off) the served benchmark is shown beside the fit and not blended.
        $plain = PaybackLearner::fit((new PaybackHistory($this->conn()))->read($u, 'USD', 'UTC', time() + 1), PriorChain::standard(), time() + 1);
        $model = $refresh->refresh($u, time() + 1)['model'];
        $this->assertNull($model['prior']['benchmark']);
        $shown = $model['prior']['benchmark_read']['shown'];
        $this->assertSame($this->period, $shown['period']);
        $this->assertSame('cell', $shown['group_level']);
        $this->assertArrayHasKey('1', $shown['churn']);
        $this->assertSame($plain['subscriptions']['curve'], $model['subscriptions']['curve'], 'Not blended: the curve is the account\'s own.');
        $said = PaybackLearning::described($model)['shared_benchmark'];
        $this->assertSame('shown', $said['state']);
        $this->assertStringContainsString($this->period, $said['sentence']);
        $reads = $this->posted('read');
        $this->assertSame($sent['group'], json_decode(end($reads)['body'], true)['group'], 'The fit reads the cell it contributed to.');

        // Blended, the same benchmark is the young account's prior.
        $model = (new PaybackLearningRefresh($this->conn(), null, $read, true))->refresh($u, time() + 2)['model'];
        $use = $model['prior']['benchmark'];
        $this->assertNotNull($use, json_encode($model['prior']));
        $this->assertSame($this->period, $use['period']);
        $this->assertTrue($use['in_chosen_curve']);
        $this->assertSame('sbg', $model['subscriptions']['curve']['chosen']);
        $this->assertStringContainsString('shared benchmark', (string) $model['subscriptions']['curve']['reason']);
        $this->assertSame('used', PaybackLearning::described($model)['shared_benchmark']['state']);
        $stored = self::$db->query('SELECT COUNT(*) AS n FROM 202_payback_learning WHERE user_id = ' . $u . " AND status = 'fitted'");
        $this->assertNotFalse($stored);
        $this->assertSame(1, (int) $stored->fetch_assoc()['n']);
    }

    public function testWithPaybackSharingOffTheFitAsksTheServiceNothing(): void
    {
        $u = SimulationHarness::USER;
        $registry = $this->realPaybackAccount();
        (new BenchmarkStore($this->conn(), $registry))->save($u, 'subscription_software', 'north_america', [PaybackLifetime::TOOL => false], time());
        $model = (new PaybackLearningRefresh($this->conn(), null, new PaybackBenchmarkRead($this->conn(), $this->client())))->refresh($u, time())['model'];
        $this->assertNull($model['prior']['benchmark']);
        $this->assertNull($model['prior']['benchmark_read']);
        $this->assertNull(PaybackLearning::described($model)['shared_benchmark']);
        $this->assertSame([], $this->posted('read'));
    }

    public function testAFitAsksTheServiceNothingWhileTheBenchmarksAreHeldThoughSharingIsOn(): void
    {
        $u = SimulationHarness::USER;
        $registry = $this->realPaybackAccount();
        $this->assertTrue((new BenchmarkStore($this->conn(), $registry))->switches($u)[PaybackLifetime::TOOL]);
        putenv('P202_OPEN_FEATURES');
        $model = (new PaybackLearningRefresh($this->conn(), null, new PaybackBenchmarkRead($this->conn(), $this->client())))->refresh($u, time())['model'];
        $this->assertNull($model['prior']['benchmark_read']);
        $this->assertNull(PaybackLearning::described($model)['shared_benchmark']);
        $this->assertSame([], $this->posted('read'));
    }

    public function testKindsAreSavedOnlyForTheAccountsOwnSourcesAndReadOnlyFromItsOwnRows(): void
    {
        $u = SimulationHarness::USER;
        $this->realPaybackAccount(60);
        $kinds = new SourceKinds($this->conn());
        self::$db->query('DELETE FROM 202_ppc_networks WHERE ppc_network_id = 3');
        self::$db->query('INSERT INTO 202_ppc_networks (ppc_network_id, user_id, ppc_network_name, ppc_network_time) VALUES (3, ' . self::OTHER . ", 'Elsewhere', 1700000000)");
        try {
            $this->kindsOfOwnSources($u, $kinds);
        } finally {
            self::$db->query('DELETE FROM 202_benchmark_source_kinds WHERE user_id IN (' . $u . ', ' . self::OTHER . ')');
            self::$db->query('DELETE FROM 202_ppc_networks WHERE ppc_network_id = 3');
        }
    }

    private function kindsOfOwnSources(int $u, SourceKinds $kinds): void
    {
        try {
            $kinds->save($u, [1 => 'video', 3 => 'search'], time());
            $this->fail('Saved a kind for another account\'s source.');
        } catch (ValueRefused $e) {
            $this->assertSame('kinds.3', $e->field);
        }
        $this->assertSame('search', $kinds->of($u)[1]['kind'], 'A refused save changes nothing.');
        // Another account's row for this account's source id is not read as this account's kind.
        self::$db->query('INSERT INTO 202_benchmark_source_kinds (user_id, ppc_network_id, kind, updated_at) VALUES (' . self::OTHER . ", 2, 'native', 1)");
        $mine = $kinds->of($u);
        $this->assertSame([1, 2], array_keys($mine));
        $this->assertSame('social', $mine[2]['kind']);
        $kinds->save($u, [2 => ''], time());
        $this->assertNull($kinds->of($u)[2]['kind']);
        $this->assertSame(['other' => 'native'], ['other' => self::$db->query('SELECT kind FROM 202_benchmark_source_kinds WHERE user_id = ' . self::OTHER . ' AND ppc_network_id = 2')->fetch_assoc()['kind']]);
    }
}
