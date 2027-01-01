<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\SyncController;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncProfileKeys;
use Tests\Support\KeyCapturingSyncEngine;
use Tests\Support\ScratchDir;
use Tests\TestCase;

/**
 * The sync worker runs every minute, and it globbed and parsed every job file
 * the store had ever kept to find the queued ones, with nothing ever removed.
 * A job that has ended is settled by the worker run that finds it, once its
 * keys are gone; later runs skip it unopened, and it is removed with its
 * event log 30 days after (ServerStateStore::SETTLED_JOB_KEPT_SECONDS).
 */
final class SyncJobRetentionTest extends TestCase
{
    private string $dir;
    private ServerStateStore $store;
    private string|false $previousLog = false;
    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/p202-sync-retention-' . bin2hex(random_bytes(4));
        $this->store = new ServerStateStore($this->dir);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-sync-log-');
        $this->previousLog = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->previousLog);
        @unlink($this->log);
        ScratchDir::remove($this->dir);
        parent::tearDown();
    }

    private function controller(): SyncController
    {
        return new SyncController(
            $this->createMysqliMock(),
            42,
            $this->store,
            new KeyCapturingSyncEngine($this->store),
            SyncProfileKeys::withKey(str_repeat('k', 32))
        );
    }

    /** @return array<string, mixed> */
    private static function request(): array
    {
        return [
            'source' => ['name' => 'prod', 'url' => 'https://prod.example.com', 'api_key' => 'source-key'],
            'target' => ['name' => 'stage', 'url' => 'https://stage.example.com', 'api_key' => 'target-key'],
            'entity' => 'campaigns',
        ];
    }

    /** A job that ran and ended, with a line in its event log and its run's lock file: its id. */
    private function finishedJob(): string
    {
        $job = $this->store->createJob(['entity' => 'campaigns'], 42);
        $id = (string) $job['job_id'];
        $this->store->appendJobEvent($id, 'info', 'Job succeeded');
        ($this->store->acquireJobLock($id))();
        $job['status'] = 'succeeded';
        $this->store->saveJob($job);

        return $id;
    }

    private function jobFile(string $id): string
    {
        return $this->dir . '/jobs/' . $id . '.json';
    }

    public function testAWorkerRunReadsOnlyTheJobsThatHaveNotEnded(): void
    {
        $finished = [];
        for ($i = 0; $i < 60; $i++) {
            $finished[] = $this->finishedJob();
        }
        $controller = $this->controller();
        self::assertSame(0, $controller->runWorker(['limit' => 100])['data']['processed'], 'nothing queued');

        $queued = [
            (string) $controller->createJob(self::request())['data']['job_id'],
            (string) $controller->createJob(self::request())['data']['job_id'],
        ];

        // A settled job's file is never opened again: had a run read these,
        // it would run each as the queued job it now claims to be.
        foreach ($finished as $id) {
            $job = (array) json_decode((string) file_get_contents($this->jobFile($id)), true);
            $job['status'] = 'queued';
            $job['request'] = self::request();
            self::assertNotFalse(file_put_contents($this->jobFile($id), json_encode($job)));
        }

        $run = $controller->runWorker(['limit' => 100])['data'];
        self::assertSame(2, $run['processed'], 'the two queued jobs, and none of the 60 that ended');
        self::assertSame(2, $run['succeeded']);
        self::assertSame('queued', $this->store->getJob($finished[0])['status'] ?? null, 'nor was any rewritten');
        self::assertSame([], $this->store->listJobs(['queued', 'running'], 5000), 'the queued lookup skips them too');
        self::assertEqualsCanonicalizing($queued, array_column($this->store->listUnsettledJobs(), 'job_id'), 'the two, until the next run settles them');
    }

    public function testASettledJobAndItsEventsAreRemovedAfterTheRetentionPeriod(): void
    {
        $old = [$this->finishedJob(), $this->finishedJob()];
        $recent = [$this->finishedJob(), $this->finishedJob()];
        $controller = $this->controller();
        $controller->runWorker(['limit' => 10]);
        foreach ([...$old, ...$recent] as $id) {
            self::assertFileExists($this->dir . '/jobs/settled/' . $id, 'settled by the run that found it ended');
        }

        $longAgo = time() - ServerStateStore::SETTLED_JOB_KEPT_SECONDS - 60;
        foreach ($old as $id) {
            self::assertTrue(touch($this->dir . '/jobs/settled/' . $id, $longAgo));
        }
        $controller->runWorker(['limit' => 10]);

        foreach ($old as $id) {
            self::assertNull($this->store->getJob($id), 'past the retention period');
            $left = array_values(array_filter(
                [$this->jobFile($id), $this->jobFile($id) . '.lock', $this->dir . '/jobs/' . $id . '.events.json',
                    $this->dir . '/jobs/' . $id . '.events.json.lock', $this->dir . '/locks/job-' . $id . '.lock',
                    $this->dir . '/jobs/settled/' . $id],
                'file_exists'
            ));
            self::assertSame([], $left, 'its record, event log, locks and mark all go');
        }
        foreach ($recent as $id) {
            self::assertSame('succeeded', $this->store->getJob($id)['status'] ?? null, 'kept within it');
            self::assertSame(1, $controller->events($id, [])['pagination']['total'], 'with its events');
        }
    }

    /**
     * A run saves its end before its audit, still holding the job's lock, and
     * a failed audit write requeues the job. A second worker run in between
     * leaves the job alone: settled, it would hide the retry and prune it.
     */
    public function testAJobARunStillHoldsIsNotSettledUnderIt(): void
    {
        $second = $this->controller();
        $failOnce = true;
        $settledUnderIt = null;
        $store = new class ($this->dir, $second, $failOnce, $settledUnderIt) extends ServerStateStore {
            public function __construct(
                private string $at,
                private SyncController $second,
                private bool &$failOnce,
                private ?bool &$settledUnderIt
            ) {
                parent::__construct($at);
            }

            public function appendAudit(array $record): void
            {
                if ($this->failOnce) {
                    $this->failOnce = false;
                    $this->second->runWorker(['limit' => 10]);
                    $this->settledUnderIt = (@scandir($this->at . '/jobs/settled') ?: ['.', '..']) !== ['.', '..'];
                    throw new \Api\V3\Exception\DatabaseException('audit write failed');
                }
                parent::appendAudit($record);
            }
        };
        $first = new SyncController(
            $this->createMysqliMock(),
            42,
            $store,
            new KeyCapturingSyncEngine($store),
            SyncProfileKeys::withKey(str_repeat('k', 32))
        );
        $id = (string) $first->createJob(self::request())['data']['job_id'];

        self::assertSame(1, $first->runWorker(['limit' => 10])['data']['requeued'], 'the failed audit requeued it');
        self::assertFalse($failOnce, 'the second run ran inside the first');
        self::assertFalse($settledUnderIt, 'the second run left the job the first still held');
        self::assertSame('queued', $this->store->getJob($id)['status'] ?? null);
        self::assertFileDoesNotExist($this->dir . '/jobs/settled/' . $id, 'not settled while the run held it');

        $job = (array) $this->store->getJob($id);
        $job['next_run_at'] = time() - 1;
        $this->store->saveJob($job);
        self::assertSame(1, $this->controller()->runWorker(['limit' => 10])['data']['processed'], 'the retry runs');
    }

    public function testAMarkerOnAJobThatIsNotEndedDoesNotPruneIt(): void
    {
        $id = (string) $this->controller()->createJob(self::request())['data']['job_id'];
        $finished = $this->finishedJob();
        $this->controller()->runWorker(['limit' => 1]);
        self::assertFileExists($this->dir . '/jobs/settled/' . $finished, 'the control is settled');
        // A marker no writer would leave now: planted beside a queued record.
        self::assertNotFalse(file_put_contents($this->dir . '/jobs/settled/' . $id, ''));
        $job = (array) json_decode((string) file_get_contents($this->jobFile($id)), true);
        $job['status'] = 'queued';
        self::assertNotFalse(file_put_contents($this->jobFile($id), json_encode($job)));
        $longAgo = time() - ServerStateStore::SETTLED_JOB_KEPT_SECONDS - 60;
        self::assertTrue(touch($this->dir . '/jobs/settled/' . $id, $longAgo));
        self::assertTrue(touch($this->dir . '/jobs/settled/' . $finished, $longAgo));

        self::assertSame(1, $this->store->pruneSettledJobs(), 'only the job that ended');
        self::assertNull($this->store->getJob($finished), 'the control is removed');
        self::assertSame('queued', $this->store->getJob($id)['status'] ?? null, 'the queued job is kept');
        self::assertFileDoesNotExist($this->dir . '/jobs/settled/' . $id, 'and is visible again');
        self::assertContains($id, array_column($this->store->listUnsettledJobs(), 'job_id'));
    }

    public function testAJobSavedBackBeforeItsEndIsNoLongerSettled(): void
    {
        $id = $this->finishedJob();
        $this->store->settleJob($id);
        $job = (array) $this->store->getJob($id);
        $job['status'] = 'queued';
        $this->store->saveJob($job);

        self::assertFileDoesNotExist($this->dir . '/jobs/settled/' . $id);
        self::assertContains($id, array_column($this->store->listJobs(['queued'], 10), 'job_id'));
    }

    public function testOnlyAJobThatHasEndedIsSettled(): void
    {
        $id = (string) $this->controller()->createJob(self::request())['data']['job_id'];

        $this->expectException(\LogicException::class);
        $this->store->settleJob($id);
    }
}
