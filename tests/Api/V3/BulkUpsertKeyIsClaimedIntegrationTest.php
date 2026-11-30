<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\PpcNetworksController;
use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\RequestContext;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;

/**
 * One Idempotency-Key and one body store a bulk-upsert batch at most once,
 * also when the retry arrives while the first request is still running
 * (documentation/invariants/api.md, API-19).
 *
 * bulkUpsert() looked the key up at its start and recorded the answer at its
 * end, each under its own lock, with every chunk written between them: a
 * second request with the same key found nothing and stored the batch again.
 * The schedule is forced here on the real controller: the second request
 * runs whole at the point the first is about to write its first row.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); writes
 * user 7105's traffic sources.
 *
 * @group integration
 */
final class BulkUpsertKeyIsClaimedIntegrationTest extends TestCase
{
    use CrudResourceFixtures;

    private const USER = 7105;

    private string $stateDir = '';
    private string|false $savedStateDir = false;

    public static function setUpBeforeClass(): void
    {
        self::connectCrudDatabase();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clearCrudRows();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::clearCrudRows();
        $this->savedStateDir = getenv('P202_SERVER_STATE_DIR');
        $this->stateDir = sys_get_temp_dir() . '/p202-bulk-key-test-' . bin2hex(random_bytes(4));
        mkdir($this->stateDir, 0700, true);
        putenv('P202_SERVER_STATE_DIR=' . $this->stateDir);
    }

    protected function tearDown(): void
    {
        RequestContext::reset();
        putenv($this->savedStateDir === false ? 'P202_SERVER_STATE_DIR' : 'P202_SERVER_STATE_DIR=' . $this->savedStateDir);
        if ($this->stateDir !== '' && is_dir($this->stateDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->stateDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->stateDir);
        }
    }

    private static function stored(string $name): int
    {
        $stmt = self::$db->prepare('SELECT COUNT(*) FROM 202_ppc_networks WHERE user_id = ? AND ppc_network_name = ?');
        $user = self::USER;
        $stmt->bind_param('is', $user, $name);
        $stmt->execute();
        $count = (int) $stmt->get_result()->fetch_row()[0];
        $stmt->close();

        return $count;
    }

    public function testARetryThatRacesTheRequestItRetriesStoresNothing(): void
    {
        RequestContext::setHeaders(['Idempotency-Key' => 'race-1']);
        $body = ['rows' => [['ppc_network_name' => 'once'], ['ppc_network_name' => 'once too']]];
        $retry = null;
        $first = new SourcesWithAStepBeforeTheWrite(self::$db, self::USER);
        $first->beforeWrite = static function () use ($body, &$retry): void {
            try {
                (new PpcNetworksController(self::$db, self::USER))->bulkUpsert($body);
                $retry = 'ran';
            } catch (ConflictException $e) {
                $retry = $e->errorCode();
            }
        };
        $answer = $first->bulkUpsert($body);

        self::assertSame(ErrorCode::IDEMPOTENCY_IN_FLIGHT, $retry, 'the retry is told the first request is still running');
        self::assertSame(2, $answer['summary']['created']);
        self::assertFalse($answer['idempotent_replay']);
        self::assertSame([1, 1], [self::stored('once'), self::stored('once too')], 'each row stored once');

        $replay = (new PpcNetworksController(self::$db, self::USER))->bulkUpsert($body);
        self::assertTrue($replay['idempotent_replay'], 'and once the first has answered, the retry replays it');
        self::assertSame($answer['data'], $replay['data']);
        self::assertSame([1, 1], [self::stored('once'), self::stored('once too')]);
    }

    public function testAnAnswerWithNothingStoredIsStillTheKeysAnswer(): void
    {
        RequestContext::setHeaders(['Idempotency-Key' => 'race-2']);
        $body = ['rows' => [['ppc_network_name' => 'after a lock wait']]];
        $failing = new SourcesWithAStepBeforeTheWrite(self::$db, self::USER);
        $failing->beforeWrite = static function (): void {
            // The transaction's own failure, not the row's: a lock error ends the chunk.
            throw new \mysqli_sql_exception('Lock wait timeout exceeded; try restarting transaction', 1205);
        };
        $answer = $failing->bulkUpsert($body);
        self::assertSame([0, 1], [$answer['summary']['created'], $answer['summary']['retryable']]);
        self::assertSame(0, self::stored('after a lock wait'));

        $again = (new PpcNetworksController(self::$db, self::USER))->bulkUpsert($body);
        self::assertTrue($again['idempotent_replay'], 'the key replays that answer, as its message says');
        self::assertSame(0, self::stored('after a lock wait'));
    }

    public function testARequestThatCouldNotBeginFreesItsKey(): void
    {
        RequestContext::setHeaders(['Idempotency-Key' => 'race-3']);
        $body = ['rows' => [['ppc_network_name' => 'after an outage']]];
        // Its own connection, closed once the key is claimed: the chunk's transaction cannot begin.
        $lost = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $failing = new SourcesWithAStepBeforeTheWrite($lost, self::USER);
        $failing->store = ServerStateStore::forInstall(self::$db);
        $failing->closeWithTheStore = $lost;
        try {
            $failing->bulkUpsert($body);
            self::fail('the batch ran on a closed connection');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(ConflictException::class, $e);
        }
        self::assertSame(0, self::stored('after an outage'));

        $retry = (new PpcNetworksController(self::$db, self::USER))->bulkUpsert($body);
        self::assertFalse($retry['idempotent_replay']);
        self::assertSame(1, $retry['summary']['created'], 'the same key runs the batch once the server can');
        self::assertSame(1, self::stored('after an outage'));
    }
}

/** The traffic-source controller, with a step run once between a write's checks and its row write. */
final class SourcesWithAStepBeforeTheWrite extends PpcNetworksController
{
    public ?\Closure $beforeWrite = null;
    public ?ServerStateStore $store = null;
    public ?\mysqli $closeWithTheStore = null;

    #[\Override]
    protected function stateStore(): ServerStateStore
    {
        if ($this->closeWithTheStore !== null) {
            $this->closeWithTheStore->close();
            $this->closeWithTheStore = null;
        }

        return $this->store ?? parent::stateStore();
    }

    #[\Override]
    protected function writeRow(?array $current, array $clean, callable $write): mixed
    {
        if ($this->beforeWrite !== null) {
            $step = $this->beforeWrite;
            $this->beforeWrite = null;
            $step();
        }

        return parent::writeRow($current, $clean, $write);
    }
}
