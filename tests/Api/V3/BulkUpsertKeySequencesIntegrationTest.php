<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\AffNetworksController;
use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use Api\V3\RequestContext;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Random\Randomizer;
use Tests\Support\Interleavings;
use Tests\Support\Property;
use Tests\Support\SteppedLedgerStore;

/**
 * The Idempotency-Key claim of a bulk-upsert, under sequences of batches and
 * under two requests with one key in every order their steps can be taken:
 * the real controller, the real state store, and a real database with one
 * connection per request (documentation/invariants/seq-a-staged-idempotency.md,
 * SEQ-A-39, SEQ-A-40).
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); it installs
 * the schema there and writes user 990803's 202_aff_networks rows.
 *
 * @group integration
 */
final class BulkUpsertKeySequencesIntegrationTest extends TestCase
{
    private const USER = 990803;

    /** @var array<string, \mysqli> one connection per actor */
    private static array $db = [];

    /** @var list<string> */
    private array $dirs = [];
    private string $errorLog = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) '
                . '{ return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        foreach (['a', 'b'] as $name) {
            $db = mysqli_connect(
                (string) $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
            self::assertInstanceOf(\mysqli::class, $db);
            if ($name === 'a') {
                $db->query("SET SESSION sql_mode=''");
                (new SchemaInstaller($db))->install();
            }
            $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
            self::$db[$name] = $db;
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$db as $db) {
            $db->query('DELETE FROM 202_aff_networks WHERE user_id = ' . self::USER);
            $db->close();
        }
        self::$db = [];
    }

    protected function setUp(): void
    {
        if (self::$db === []) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        $this->errorLog = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
        RequestContext::reset();
        $this->removeDirs();
    }

    private function removeDirs(): void
    {
        foreach ($this->dirs as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $this->dirs = [];
    }

    private function world(): \stdClass
    {
        $this->removeDirs();
        self::$db['a']->query('DELETE FROM 202_aff_networks WHERE user_id = ' . self::USER);
        $w = new \stdClass();
        $w->dir = sys_get_temp_dir() . '/p202-bulk-seq-' . bin2hex(random_bytes(6));
        $this->dirs[] = $w->dir;
        mkdir($w->dir, 0700, true);
        $w->stores = ['a' => new SteppedLedgerStore($w->dir), 'b' => new SteppedLedgerStore($w->dir)];
        /** @var array<string, array{s: string, batch?: int, answer?: array<mixed>}> */
        $w->keys = [];
        /** @var array<string, int> */
        $w->rows = [];
        $w->writing = 0;

        return $w;
    }

    /** A request's controller: its own connection, its own handle on the one state directory. */
    private static function controller(\stdClass $w, string $actor): AffNetworksController
    {
        $controller = new class (self::$db[$actor], self::USER) extends AffNetworksController {
            public ?ServerStateStore $held = null;
            public ?\Closure $whileWriting = null;

            #[\Override]
            protected function stateStore(): ServerStateStore
            {
                return $this->held ?? parent::stateStore();
            }

            #[\Override]
            protected function beforeCreate(array $payload): array
            {
                ($this->whileWriting)();

                return parent::beforeCreate($payload);
            }
        };
        $controller->held = $w->stores[$actor];
        $controller->whileWriting = static function () use ($w): void {
            $w->writing++;
            self::assertSame(1, $w->writing, 'two requests wrote the rows of one key at once');
            Interleavings::step('row');
            $w->writing--;
        };

        return $controller;
    }

    /** @return array{rows: list<array{aff_network_name: string}>} */
    private static function batch(string $key, int $batch): array
    {
        return ['rows' => [['aff_network_name' => "$key-$batch-0"], ['aff_network_name' => "$key-$batch-1"]]];
    }

    /** @return array<string, int> how many rows hold each name */
    private static function names(): array
    {
        $result = self::$db['a']->query(
            'SELECT aff_network_name, COUNT(*) FROM 202_aff_networks WHERE user_id = ' . self::USER
            . ' GROUP BY aff_network_name'
        );
        self::assertInstanceOf(\mysqli_result::class, $result);
        $names = [];
        foreach ($result->fetch_all(MYSQLI_NUM) as [$name, $count]) {
            $names[(string) $name] = (int) $count;
        }
        ksort($names, SORT_STRING);

        return $names;
    }

    /** @param array<string, mixed> $op */
    private function apply(\stdClass $w, array $op): void
    {
        $key = $op['key'];
        $m = $w->keys[$key] ?? ['s' => 'free'];
        $store = $w->stores['a'];
        $store->failBefore = [];
        $store->failAfter = [];
        if ($op['fail'] === 'after the rows') {
            $store->failBefore['incrementMetric'] = new \RuntimeException('the counters could not be written');
        } elseif ($op['fail'] === 'recording the answer') {
            $store->failBefore['putIdempotent'] = new \RuntimeException('the key could not be recorded');
        }
        RequestContext::setHeaders(['Idempotency-Key' => $key]);
        $answer = null;
        $threw = null;
        try {
            $answer = self::controller($w, 'a')->bulkUpsert(self::batch($key, $op['batch']));
        } catch (\Throwable $e) {
            $threw = $e;
        }
        RequestContext::reset();
        $w->writing = 0;
        $store->failBefore = [];
        $store->failAfter = [];

        if ($m['s'] !== 'free' && $m['batch'] !== $op['batch']) {
            self::assertInstanceOf(ValidationException::class, $threw, 'a key reused for other rows');
            self::assertSame(ErrorCode::IDEMPOTENCY_KEY_REUSED, $threw->errorCode());
        } elseif ($m['s'] === 'committed') {
            // The same answer for ever, and nothing stored again.
            self::assertNull($threw, $threw?->getMessage() ?? '');
            self::assertSame(array_replace($m['answer'], ['idempotent_replay' => true]), $answer);
        } elseif ($m['s'] === 'indeterminate') {
            self::assertInstanceOf(ConflictException::class, $threw);
            self::assertSame(ErrorCode::IDEMPOTENCY_INDETERMINATE, $threw->errorCode());
        } else {
            foreach (self::batch($key, $op['batch'])['rows'] as $row) {
                $w->rows[$row['aff_network_name']] = 1;
            }
            // The rows are stored, so the batch is answered as stored,
            // whatever fails after it (CLAUDE.md #13).
            self::assertNull($threw, $threw?->getMessage() ?? '');
            self::assertSame(2, $answer['summary']['created']);
            self::assertFalse($answer['idempotent_replay']);
            if ($op['fail'] === 'recording the answer') {
                // Its key is spent as unknown, never free for the same rows, and the answer says so.
                self::assertSame(['idempotency_key'], $answer['not_recorded'] ?? null);
                $w->keys[$key] = ['s' => 'indeterminate', 'batch' => $op['batch']];
            } else {
                // A counter is telemetry: the answer is recorded under the key.
                self::assertArrayNotHasKey('not_recorded', $answer);
                $w->keys[$key] = ['s' => 'committed', 'batch' => $op['batch'], 'answer' => $answer];
            }
        }
        ksort($w->rows, SORT_STRING);
        self::assertSame($w->rows, self::names(), 'each row of each batch is stored once');
    }

    public function testEverySequenceOfBatchesStoresEachBatchOnce(): void
    {
        Property::forAllSequences(
            'under one Idempotency-Key a batch is stored once, and the key answers the same for ever after',
            fn (): \stdClass => $this->world(),
            static fn (Randomizer $r): array => [
                'key' => ['key-a', 'key-b'][$r->getInt(0, 1)],
                'batch' => $r->getInt(0, 1),
                'fail' => [null, null, null, 'after the rows', 'recording the answer'][$r->getInt(0, 4)],
            ],
            fn (\stdClass $w, array $op) => $this->apply($w, $op),
            40,
            8
        );
        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{int, int, ?string}> each request's batch, and what fails in the first */
    public static function twoRequests(): array
    {
        return [
            'the same rows' => [0, 0, null],
            'the same rows, the first failing after its rows' => [0, 0, 'incrementMetric'],
            'the same rows, the first failing to record its answer' => [0, 0, 'putIdempotent'],
            'other rows' => [0, 1, null],
        ];
    }

    /** @dataProvider twoRequests */
    public function testTwoRequestsUnderOneKeyStoreOneBatchInEverySchedule(int $batchA, int $batchB, ?string $failing): void
    {
        RequestContext::setHeaders(['Idempotency-Key' => 'key-a']);
        $batches = ['a' => $batchA, 'b' => $batchB];
        $count = Interleavings::explore(
            'of two bulk-upserts under one Idempotency-Key one holds the key at a time, and one batch is stored once',
            function () use ($failing): \stdClass {
                $w = $this->world();
                if ($failing !== null) {
                    $w->stores['a']->failBefore[$failing] = new \RuntimeException('the state could not be written');
                }

                return $w;
            },
            static function (\stdClass $w) use ($batches): array {
                $actors = [];
                foreach ($batches as $name => $batch) {
                    $controller = self::controller($w, $name);
                    $actors[$name] = static fn (): array => $controller->bulkUpsert(self::batch('key-a', $batch));
                }

                return $actors;
            },
            static function (\stdClass $w, array $outcomes) use ($batches, $failing): void {
                $names = self::names();
                self::assertSame([], array_filter($names, static fn (int $n): bool => $n !== 1), 'a row was stored twice: ' . json_encode($names));
                self::assertLessThanOrEqual(2, count($names), 'both requests stored their rows under one key: ' . json_encode($names));
                $stored = 0;
                foreach ($outcomes as $name => $outcome) {
                    if (isset($outcome['returned'])) {
                        $answer = $outcome['returned'];
                        $stored += $answer['idempotent_replay'] ? 0 : 1;
                        self::assertSame(2, $answer['summary']['created']);
                        if (isset($answer['not_recorded'])) {
                            // Answered, its answer not kept: the key is spent, not free.
                            self::assertSame(['a', 'putIdempotent'], [$name, $failing]);
                            $again = $w->stores['b']->claimIdempotent(ServerStateStore::idempotencyScopeForUser(self::USER), 'key-a');
                            self::assertSame('indeterminate', $again->answer->value);
                        }
                        self::assertArrayHasKey('key-a-' . $batches[$name] . '-0', $names, 'a request was answered with rows that are not stored');
                        continue;
                    }
                    $e = $outcome['threw'];
                    if ($e instanceof ConflictException) {
                        self::assertContains($e->errorCode(), [ErrorCode::IDEMPOTENCY_IN_FLIGHT, ErrorCode::IDEMPOTENCY_INDETERMINATE]);
                    } elseif ($e instanceof ValidationException) {
                        self::assertSame(ErrorCode::IDEMPOTENCY_KEY_REUSED, $e->errorCode());
                        self::assertNotSame($batches['a'], $batches['b']);
                    } else {
                        throw $e;
                    }
                }
                self::assertLessThanOrEqual(1, $stored, 'both requests were answered as having stored the batch');
            }
        );
        self::assertGreaterThanOrEqual(6, $count);
    }
}
