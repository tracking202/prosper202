<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\SyncController;
use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\SyncException;
use Api\V3\Exception\ValidationException;
use Api\V3\RequestContext;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncJobState;
use Api\V3\Support\SyncProfileKeys;
use Prosper202\Lifecycle\IllegalTransition;
use Prosper202\Lifecycle\UnknownState;
use Random\Randomizer;
use Tests\Support\Interleavings;
use Tests\Support\OutcomeSyncEngine;
use Tests\Support\Property;
use Tests\Support\SteppedSyncStore;
use Tests\TestCase;

/**
 * Sequences of everything that can be done to a sync job, against the real
 * controller and the real state store in a directory of its own. A reference
 * model says where each job should stand after each operation; the stored
 * record is held to it and to the facts that travel with a state
 * (documentation/invariants/seq-a.md, SEQ-A-01 to SEQ-A-12).
 *
 * Time passing is the one thing done past the controller: a job is made due,
 * or its run is made old, by a changeJob() that sets that field alone; and a
 * run whose process died is the two writes a run starts with, and no more.
 */
final class SyncJobSequencesTest extends TestCase
{
    private const QUEUE_LIMIT = 4;
    private const MISSING = 'ffffffffffffffffffffffffffffffff';
    private const SOURCE_URL = 'https://prod.example.com';
    private const TARGET_URL = 'https://stage.example.com';
    private const ENGINES = ['ok', 'partial', 'allfail', 'cancel-ok', 'throw-retry', 'throw-final', 'cancel-throw', 'busy'];
    private const COUNTERS = [
        'jobs_started', 'jobs_succeeded', 'jobs_partial', 'jobs_failed', 'jobs_cancelled', 'jobs_retried', 'jobs_abandoned',
    ];

    /** @var list<string> */
    private array $dirs = [];
    private ?\mysqli $db = null;
    private string $errorLog = '';

    protected function setUp(): void
    {
        parent::setUp();
        putenv('P202_MAX_QUEUED_PER_PAIR=' . self::QUEUE_LIMIT);
        // A failed run is logged; thousands of them are not this test's output.
        $this->errorLog = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
        putenv('P202_MAX_QUEUED_PER_PAIR');
        RequestContext::reset();
        $this->removeDirs();
        parent::tearDown();
    }

    private function removeDirs(): void
    {
        foreach ($this->dirs as $dir) {
            self::removeTree($dir);
        }
        $this->dirs = [];
    }

    /** Without a shell: a fork per world was most of this test's time. */
    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);

            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($dir . '/' . $name);
            }
        }
        @rmdir($dir);
    }

    // ─── The world: a store, and the model of what it should hold ────

    private function world(): \stdClass
    {
        // One world at a time: the last one's files are not kept.
        $this->removeDirs();
        $w = new \stdClass();
        // In memory where there is a tmpfs: every schedule writes a world of
        // files, and on a disk most of the time went to waiting for it.
        $base = is_dir('/dev/shm') && is_writable('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $w->dir = $base . '/p202-sync-seq-' . bin2hex(random_bytes(6));
        $this->dirs[] = $w->dir;
        $w->store = new SteppedSyncStore($w->dir);
        /** @var list<array{id: string, status: string, attempts: int, max: int, cancel: bool, due: bool, old: bool, audited: bool}> */
        $w->jobs = [];
        /** @var array<int, array{body: array{int, int}, job: string, state: string}> */
        $w->keys = [];
        $w->counters = array_fill_keys(self::COUNTERS, 0);
        $w->frozen = [];

        return $w;
    }

    private function controller(ServerStateStore $store, ?OutcomeSyncEngine $engine = null): SyncController
    {
        $this->db ??= $this->createMysqliMock();

        return new SyncController(
            $this->db,
            42,
            $store,
            $engine ?? new OutcomeSyncEngine($store, static fn (): array => ['synced' => 1]),
            SyncProfileKeys::withKey(str_repeat('k', 32))
        );
    }

    /** @return array<string, mixed> */
    private static function request(int $body = 0, int $max = 3): array
    {
        return [
            'source' => ['name' => 'prod', 'url' => self::SOURCE_URL, 'api_key' => 'source-key-0123456789'],
            'target' => ['name' => 'stage', 'url' => self::TARGET_URL, 'api_key' => 'target-key-0123456789'],
            'entity' => $body === 0 ? 'campaigns' : 'all',
            'max_attempts' => $max,
        ];
    }

    /** @return array<string, mixed> */
    private static function stored(\stdClass $w, string $id): array
    {
        $raw = file_get_contents($w->dir . '/jobs/' . $id . '.json');
        self::assertIsString($raw, "job $id has no file");
        $job = json_decode($raw, true);
        self::assertIsArray($job, "job $id's file is not a record");

        return $job;
    }

    /** @return list<string> */
    private static function jobIds(\stdClass $w): array
    {
        $ids = [];
        foreach (glob($w->dir . '/jobs/*.json') ?: [] as $path) {
            if (!str_ends_with($path, '.events.json')) {
                $ids[] = basename($path, '.json');
            }
        }
        sort($ids, SORT_STRING);

        return $ids;
    }

    private static function isEnd(string $status): bool
    {
        return SyncJobState::from($status)->isTerminal();
    }

    // ─── The facts that travel with a state (SEQ-A-01, 03 to 06) ─────

    /** @param array<string, mixed> $job a job's record as stored */
    private static function assertRecordHoldsItsStatesFacts(array $job): void
    {
        $id = (string) ($job['job_id'] ?? '?');
        $state = SyncJobState::tryFrom(is_string($job['status'] ?? null) ? $job['status'] : '');
        self::assertNotNull($state, "job $id is stored in a state no case names: " . json_encode($job['status'] ?? null));
        self::assertIsInt($job['attempts'] ?? null, "job $id counts its tries");
        self::assertGreaterThanOrEqual(0, $job['attempts']);
        self::assertLessThanOrEqual($job['max_attempts'], $job['attempts'], "job $id was tried more often than it may be");
        $asked = ($job['cancel_requested'] ?? null) === true;
        $sealed = 0;
        foreach (['source', 'target'] as $side) {
            $profile = $job['request'][$side] ?? null;
            self::assertIsArray($profile);
            self::assertArrayNotHasKey('api_key', $profile, "job $id holds a key as sent");
            $sealed += array_key_exists(SyncProfileKeys::SEALED, $profile) ? 1 : 0;
        }
        if ($state->isTerminal()) {
            self::assertSame(0, $sealed, "job $id ended {$state->value} and still holds a key");
            self::assertNull($job['next_run_at'] ?? null, "job $id ended {$state->value} and is still due a run");
        } else {
            self::assertSame(2, $sealed, "job $id is {$state->value} without the keys its run needs");
        }
        match ($state) {
            SyncJobState::Queued => [
                self::assertIsInt($job['next_run_at'] ?? null, "job $id is queued with no time to run at"),
                self::assertNull($job['results'] ?? null, "job $id is queued with results"),
                self::assertFalse($asked, "job $id is queued again after a cancel was asked"),
            ],
            SyncJobState::Running => [
                self::assertIsInt($job['running_since'] ?? null, "job $id runs with no start"),
                self::assertGreaterThanOrEqual(1, $job['attempts'], "job $id runs without a try counted"),
            ],
            SyncJobState::Succeeded => [
                self::assertIsArray($job['results'] ?? null, "job $id succeeded with no results"),
                self::assertNull($job['error'] ?? null, "job $id succeeded with an error"),
                self::assertFalse($asked, "job $id succeeded after its cancel was accepted"),
            ],
            SyncJobState::Partial => [
                self::assertIsArray($job['results'] ?? null, "job $id ended partial with no results"),
                self::assertFalse($asked, "job $id ended partial after its cancel was accepted"),
            ],
            SyncJobState::Failed => [
                self::assertTrue(
                    is_string($job['error'] ?? null) || is_array($job['results'] ?? null),
                    "job $id failed and says neither why nor what it did"
                ),
                self::assertFalse($asked, "job $id failed after its cancel was accepted"),
            ],
            SyncJobState::Cancelled => self::assertTrue($asked, "job $id is cancelled and nobody asked"),
        };
    }

    /** Every write of a job, in every store handle, was a move the table holds or no move (SEQ-A-02). */
    private static function assertMovesAreInTheTable(SteppedSyncStore ...$stores): void
    {
        foreach ($stores as $store) {
            foreach ($store->moves as $move) {
                if ($move['from'] === $move['to']) {
                    continue;
                }
                $from = SyncJobState::tryFrom(is_string($move['from']) ? $move['from'] : '');
                $to = SyncJobState::tryFrom(is_string($move['to']) ? $move['to'] : '');
                self::assertNotNull($from, 'a job left a state no case names: ' . json_encode($move));
                self::assertNotNull($to, 'a job was written into a state no case names: ' . json_encode($move));
                self::assertTrue($from->canMoveTo($to), "a job went from {$from->value} to {$to->value}");
            }
            $store->moves = [];
        }
    }

    /**
     * A finished job's record less what the audit mark's one later write
     * changes (the mark, and the time of the write).
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function withoutAuditMark(array $job): array
    {
        unset($job['audit_pending'], $job['updated_at']);

        return $job;
    }

    /** @return list<string> the messages of a job's log, oldest first */
    private static function eventsOf(\stdClass $w, string $id): array
    {
        $raw = @file_get_contents($w->dir . '/jobs/' . $id . '.events.json');
        $events = is_string($raw) ? json_decode($raw, true) : null;

        return array_map(static fn (array $e): string => (string) $e['message'], $events['items'] ?? []);
    }

    /** @return list<array<string, mixed>> */
    private static function auditOf(ServerStateStore $store, string $id): array
    {
        return array_values(array_filter(
            $store->listAudit([]),
            static fn (array $record): bool => ($record['job_id'] ?? '') === $id
        ));
    }

    private function assertWorldMatchesItsModel(\stdClass $w): void
    {
        self::assertMovesAreInTheTable($w->store);
        $ids = array_column($w->jobs, 'id');
        sort($ids, SORT_STRING);
        self::assertSame($ids, self::jobIds($w), 'the jobs stored are the jobs queued');
        foreach ($w->jobs as $model) {
            $id = $model['id'];
            $job = self::stored($w, $id);
            self::assertSame($model['status'], $job['status'] ?? null, "job $id is not where the lifecycle puts it");
            self::assertRecordHoldsItsStatesFacts($job);
            self::assertSame($model['attempts'], $job['attempts'], "job $id's tries");
            self::assertSame($model['cancel'], $job['cancel_requested'], "job $id's cancel request");
            if ($model['status'] === 'queued') {
                self::assertSame($model['due'], $job['next_run_at'] <= time(), "job $id's turn");
            }
            $audit = self::auditOf($w->store, $id);
            self::assertCount($model['audited'] ? 1 : 0, $audit, "job $id's audit records");
            if ($audit !== []) {
                self::assertSame($job['status'], $audit[0]['status'], "job $id's audit record names its end");
            }
            if (self::isEnd($model['status'])) {
                // The audit mark is the one field written after the end:
                // owed exactly while the record is missing (SEQ-A-11).
                self::assertSame(!$model['audited'], $job['audit_pending'] ?? null, "job $id's audit mark");
                $events = self::eventsOf($w, $id);
                $w->frozen[$id] ??= ['job' => self::withoutAuditMark($job), 'events' => $events];
                self::assertSame($w->frozen[$id]['job'], self::withoutAuditMark($job), "job $id changed after it ended");
                self::assertSame($w->frozen[$id]['events'], $events, "job $id's log was written after it ended");
            } else {
                self::assertArrayNotHasKey('audit_pending', $job, "job $id owes an audit record before it ended");
            }
        }
        $counters = $w->store->metrics()['counters'] ?? [];
        foreach (self::COUNTERS as $name) {
            self::assertSame($w->counters[$name], (int) ($counters[$name] ?? 0), $name);
        }
    }

    // ─── The model's moves ────────────────────────────────────────────

    /** A job ends: counted once, audited once unless that write is the one made to fail. */
    private static function modelEnd(\stdClass $w, int $n, string $status, bool &$auditFails): void
    {
        $w->jobs[$n]['status'] = $status;
        $w->counters['jobs_' . $status]++;
        $w->jobs[$n]['audited'] = !$auditFails;
        $auditFails = false;
    }

    /**
     * What any read of a job does first: a run started longer ago than a run
     * may take, with nobody holding the job, is ended.
     *
     * @param list<int> $which
     */
    private static function modelSweep(\stdClass $w, array $which, bool &$auditFails): void
    {
        foreach ($which as $n) {
            if ($w->jobs[$n]['status'] === 'running' && $w->jobs[$n]['old']) {
                self::modelEnd($w, $n, $w->jobs[$n]['cancel'] ? 'cancelled' : 'failed', $auditFails);
                $w->counters['jobs_abandoned']++;
            }
        }
    }

    private function engineFor(\stdClass $w, string $kind, string $id): OutcomeSyncEngine
    {
        $cancel = function () use ($w, $id): void {
            $answer = $this->controller($w->store)->cancelJob($id);
            self::assertSame('running', $answer['data']['status'], 'a cancel asked of a running job leaves its end to the run');
        };

        return new OutcomeSyncEngine($w->store, match ($kind) {
            'ok' => static fn (): array => ['synced' => 2],
            'partial' => static fn (): array => ['synced' => 1, 'failed' => 1],
            'allfail' => static fn (): array => ['failed' => 2],
            'cancel-ok' => static function () use ($cancel): array {
                $cancel();

                return ['synced' => 1];
            },
            'cancel-throw' => static function () use ($cancel): never {
                $cancel();
                throw new \RuntimeException('the remote did not answer');
            },
            'throw-retry' => static fn () => throw new \RuntimeException('the remote did not answer'),
            'throw-final' => static fn () => throw SyncException::limit('The sync reached its cap.'),
            'busy' => static fn () => self::fail('a job whose pair is busy was run'),
            'long' => static function () use ($w, $id): array {
                $w->store->changeJob($id, static fn (): array => ['running_since' => time() - SyncController::ABANDONED_AFTER - 5]);

                return ['synced' => 1];
            },
        });
    }

    /** @param array<string, mixed> $op */
    private function apply(\stdClass $w, array $op): void
    {
        $w->store->failBefore = [];
        $w->store->failAfter = [];
        $n = null;
        if (isset($op['job']) && $op['job'] >= 0 && $w->jobs !== []) {
            $n = $op['job'] % count($w->jobs);
        }
        $id = $n === null ? self::MISSING : $w->jobs[$n]['id'];
        $auditFails = ($op['fail'] ?? null) === 'audit';
        if ($auditFails) {
            $w->store->failBefore['appendAudit'] = new \RuntimeException('the audit file could not be written');
        }

        switch ($op['op']) {
            case 'create':
                $this->applyCreate($w, $op);
                break;

            case 'get':
            case 'cancel':
            case 'run':
                $engine = $this->engineFor($w, $op['engine'] ?? 'ok', $id);
                $held = ($op['engine'] ?? '') === 'busy'
                    ? (new ServerStateStore($w->dir))->acquirePairLock(self::SOURCE_URL, self::TARGET_URL)
                    : null;
                try {
                    $answer = match ($op['op']) {
                        'get' => $this->controller($w->store)->getJob($id),
                        'cancel' => $this->controller($w->store)->cancelJob($id),
                        'run' => $this->controller($w->store, $engine)->runJob($id),
                    };
                } catch (NotFoundException $e) {
                    self::assertNull($n, 'a job that is there was not found');
                    break;
                } finally {
                    if ($held !== null) {
                        $held();
                    }
                }
                self::assertNotNull($n, 'a job that is not there was answered');
                self::modelSweep($w, [$n], $auditFails);
                $job = &$w->jobs[$n];
                if ($op['op'] === 'cancel' && $job['status'] === 'queued') {
                    $job['cancel'] = true;
                    self::modelEnd($w, $n, 'cancelled', $auditFails);
                } elseif ($op['op'] === 'cancel' && $job['status'] === 'running') {
                    $job['cancel'] = true;
                } elseif ($op['op'] === 'run' && $job['status'] === 'queued' && $job['due']) {
                    $this->modelRun($w, $n, $op['engine'], $auditFails);
                    self::assertSame($op['engine'] === 'busy' ? 0 : 1, $engine->runs, 'a due job is run once');
                } else {
                    self::assertSame(0, $engine->runs, 'a job that is not queued and due was run');
                }
                unset($job);
                // The answer is the job as it is stored (CLAUDE.md #13).
                self::assertSame($w->jobs[$n]['status'], $answer['data']['status'], $op['op'] . ' answered another state than it left');
                break;

            case 'worker':
                $queued = [];
                foreach (self::jobIds($w) as $stored) {
                    $queued[$stored] = (int) (self::stored($w, $stored)['next_run_at'] ?? 0);
                }
                asort($queued, SORT_NUMERIC);
                $answer = $this->controller($w->store)->runWorker(['limit' => $op['limit']]);
                self::modelSweep($w, array_keys($w->jobs), $auditFails);
                // Every finished job is listed, and one whose audit record is
                // owed has it written (SEQ-A-11).
                foreach ($w->jobs as $k => $job) {
                    if (self::isEnd($job['status'])) {
                        $w->jobs[$k]['audited'] = true;
                    }
                }
                $byId = array_flip(array_column($w->jobs, 'id'));
                $picked = array_slice(array_values(array_filter(
                    array_keys($queued),
                    static fn (string $stored): bool => $w->jobs[$byId[$stored]]['status'] === 'queued'
                )), 0, $op['limit']);
                $ran = 0;
                foreach ($picked as $stored) {
                    if ($w->jobs[$byId[$stored]]['due']) {
                        $ran++;
                        $this->modelRun($w, $byId[$stored], 'ok', $auditFails);
                    }
                }
                self::assertSame(
                    ['processed' => $ran, 'succeeded' => $ran, 'partial' => 0, 'failed' => 0, 'requeued' => 0],
                    $answer['data']
                );
                break;

            case 'due':
                if ($n !== null && $w->jobs[$n]['status'] === 'queued') {
                    $w->store->changeJob($id, static fn (): array => ['next_run_at' => time() - 1]);
                    $w->jobs[$n]['due'] = true;
                }
                break;

            case 'dies':
                if ($n !== null && $w->jobs[$n]['status'] === 'queued' && $w->jobs[$n]['due']) {
                    $since = $op['old'] ? time() - SyncController::ABANDONED_AFTER - 5 : time();
                    $w->store->appendJobEvent($id, 'info', 'Job started');
                    $w->store->changeJob($id, static fn (array $job): array => [
                        'status' => SyncJobState::Running,
                        'attempts' => $job['attempts'] + 1,
                        'running_since' => $since,
                    ]);
                    $w->jobs[$n] = ['status' => 'running', 'attempts' => $w->jobs[$n]['attempts'] + 1, 'old' => $op['old']]
                        + $w->jobs[$n];
                }
                break;

            case 'age':
                if ($n !== null && $w->jobs[$n]['status'] === 'running') {
                    $w->store->changeJob($id, static fn (): array => [
                        'running_since' => time() - SyncController::ABANDONED_AFTER - 5,
                    ]);
                    $w->jobs[$n]['old'] = true;
                }
                break;

            default:
                self::fail('no such operation: ' . json_encode($op));
        }

        $this->assertWorldMatchesItsModel($w);
    }

    private function modelRun(\stdClass $w, int $n, string $engine, bool &$auditFails): void
    {
        $job = &$w->jobs[$n];
        if ($engine === 'busy') {
            // It could not start: it waits its turn, and no try is counted.
            $job['due'] = false;
            $w->counters['jobs_retried']++;

            return;
        }
        $job['attempts']++;
        $job['cancel'] = $job['cancel'] || in_array($engine, ['cancel-ok', 'cancel-throw'], true);
        $end = match (true) {
            $job['cancel'] => 'cancelled',
            $engine === 'ok' => 'succeeded',
            $engine === 'partial' => 'partial',
            $engine === 'allfail', $engine === 'throw-final' => 'failed',
            $engine === 'throw-retry' => $job['attempts'] < $job['max'] ? null : 'failed',
        };
        unset($job);
        if ($end === null) {
            $w->jobs[$n]['due'] = false;
            $w->counters['jobs_retried']++;

            return;
        }
        self::modelEnd($w, $n, $end, $auditFails);
    }

    /** @param array<string, mixed> $op */
    private function applyCreate(\stdClass $w, array $op): void
    {
        $key = $op['key'];
        $body = [$op['body'], $op['max']];
        $fail = $key === null ? null : ($op['fail'] ?? null);
        RequestContext::setHeaders($key === null ? [] : ['Idempotency-Key' => 'seq-key-' . $key]);
        if ($fail === 'put-before') {
            $w->store->failBefore['putIdempotent'] = new \RuntimeException('the key could not be recorded');
        } elseif ($fail === 'put-after') {
            $w->store->failAfter['putIdempotent'] = new \RuntimeException('the key was recorded and the write said otherwise');
        }
        $had = self::jobIds($w);
        $answer = null;
        $threw = null;
        try {
            $answer = $this->controller($w->store)->createJob(self::request(...$body));
        } catch (\Throwable $e) {
            $threw = $e;
        } finally {
            RequestContext::reset();
        }
        $new = array_values(array_diff(self::jobIds($w), $had));

        $known = $key === null ? null : ($w->keys[$key] ?? null);
        if ($known !== null) {
            // A key that was spent answers the same for ever (SEQ-A-08): its
            // job, or that nobody knows, or that it was another request.
            self::assertSame([], $new, 'a spent Idempotency-Key queued another job');
            if ($known['body'] !== $body) {
                self::assertInstanceOf(ValidationException::class, $threw, 'a key reused for another request');
                self::assertSame(ErrorCode::IDEMPOTENCY_KEY_REUSED, $threw->errorCode());
            } elseif ($known['state'] === 'committed') {
                self::assertNull($threw, 'a replay was refused: ' . ($threw?->getMessage() ?? ''));
                self::assertTrue($answer['idempotent_replay'] ?? null);
                self::assertSame($known['job'], $answer['data']['job_id'], 'a replay names the job its key queued');
            } else {
                self::assertInstanceOf(ConflictException::class, $threw);
                self::assertSame(ErrorCode::IDEMPOTENCY_INDETERMINATE, $threw->errorCode());
            }

            return;
        }

        $auditFails = false;
        self::modelSweep($w, array_keys($w->jobs), $auditFails);
        $active = count(array_filter($w->jobs, static fn (array $job): bool => !self::isEnd($job['status'])));
        if ($active >= self::QUEUE_LIMIT) {
            self::assertSame([], $new, 'a job was queued past the pair\'s limit');
            self::assertInstanceOf(ValidationException::class, $threw);
            self::assertStringContainsString('Too many queued jobs', $threw->getMessage());

            return;
        }
        self::assertCount(1, $new, 'one request queues one job' . ($threw !== null ? ': ' . $threw->getMessage() : ''));
        $w->jobs[] = [
            'id' => $new[0], 'status' => 'queued', 'attempts' => 0, 'max' => $op['max'],
            'cancel' => false, 'due' => true, 'old' => false, 'audited' => false,
        ];
        // A job that was queued is answered as queued (CLAUDE.md #13), its
        // key's record failing or not; then the answer says the key may not
        // replay it (SEQ-A-18).
        self::assertNull($threw, 'a job was queued and the request answered as failed: ' . ($threw?->getMessage() ?? ''));
        self::assertSame($new[0], $answer['data']['job_id']);
        self::assertSame('queued', $answer['data']['status']);
        self::assertSame(202, $answer['_status']);
        self::assertArrayNotHasKey('idempotent_replay', $answer);
        self::assertSame($fail !== null ? ['idempotency_key'] : null, $answer['not_recorded'] ?? null);
        $w->counters['jobs_started']++;
        if ($key !== null) {
            $w->keys[$key] = ['body' => $body, 'job' => $new[0], 'state' => $fail === 'put-before' ? 'indeterminate' : 'committed'];
        }
    }

    /** @return array<string, mixed> */
    private static function operation(Randomizer $r, int $i): array
    {
        $job = $r->getInt(-1, 3);
        $create = [
            'op' => 'create',
            'key' => [null, 0, 1][$r->getInt(0, 2)],
            'body' => $r->getInt(0, 1),
            'max' => $r->getInt(1, 3),
            'fail' => [null, null, null, 'put-before', 'put-after'][$r->getInt(0, 4)],
        ];
        if ($i === 0) {
            return $create;
        }
        $fail = $r->getInt(0, 5) === 0 ? 'audit' : null;

        return match ($r->getInt(0, 15)) {
            0, 1, 2 => $create,
            3, 4, 5, 6, 7 => [
                'op' => 'run', 'job' => $job, 'engine' => self::ENGINES[$r->getInt(0, count(self::ENGINES) - 1)], 'fail' => $fail,
            ],
            8, 9 => ['op' => 'cancel', 'job' => $job, 'fail' => $fail],
            10 => ['op' => 'worker', 'limit' => $r->getInt(1, 3)],
            11 => ['op' => 'get', 'job' => $job, 'fail' => $fail],
            12, 13 => ['op' => 'due', 'job' => $job],
            14 => ['op' => 'dies', 'job' => $job, 'old' => $r->getInt(0, 1) === 1],
            15 => ['op' => 'age', 'job' => $job],
        };
    }

    public function testEverySequenceOfOperationsLeavesEachJobWhereTheLifecyclePutsIt(): void
    {
        Property::forAllSequences(
            'after every operation each sync job is in the state the lifecycle gives it, with that state\'s facts',
            fn (): \stdClass => $this->world(),
            self::operation(...),
            fn (\stdClass $w, array $op) => $this->apply($w, $op),
            150,
            14
        );
        $this->addToAssertionCount(1);
    }

    // ─── Exhaustion: every state, every operation (SEQ-A-09) ──────────

    /**
     * The operations that leave one job in each state a job can be found in.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function waysIntoEachState(): array
    {
        $create = ['op' => 'create', 'key' => null, 'body' => 0, 'max' => 2];
        $run = static fn (string $engine): array => ['op' => 'run', 'job' => 0, 'engine' => $engine];

        return [
            'queued, due' => [$create],
            'queued, waiting after a failed try' => [$create, $run('throw-retry')],
            'queued, due for its last try' => [$create, $run('throw-retry'), ['op' => 'due', 'job' => 0]],
            'running' => [$create, ['op' => 'dies', 'job' => 0, 'old' => false]],
            'running, cancel asked' => [$create, ['op' => 'dies', 'job' => 0, 'old' => false], ['op' => 'cancel', 'job' => 0]],
            'running, its run lost' => [$create, ['op' => 'dies', 'job' => 0, 'old' => true]],
            'running, its run lost, cancel asked' => [
                $create, ['op' => 'dies', 'job' => 0, 'old' => false], ['op' => 'cancel', 'job' => 0], ['op' => 'age', 'job' => 0],
            ],
            'succeeded' => [$create, $run('ok')],
            'partial' => [$create, $run('partial')],
            'failed' => [$create, $run('throw-final')],
            'cancelled' => [$create, ['op' => 'cancel', 'job' => 0]],
            // Ended, and the end's audit record not written (SEQ-A-11).
            'succeeded, its audit record not written' => [$create, $run('ok') + ['fail' => 'audit']],
            'cancelled, its audit record not written' => [$create, ['op' => 'cancel', 'job' => 0, 'fail' => 'audit']],
            'failed as lost, its audit record not written' => [
                $create, ['op' => 'dies', 'job' => 0, 'old' => true], ['op' => 'get', 'job' => 0, 'fail' => 'audit'],
            ],
        ];
    }

    /** @return list<array<string, mixed>> every operation on the first job, and those on none */
    private static function everyOperation(): array
    {
        $ops = [
            ['op' => 'get', 'job' => 0],
            ['op' => 'get', 'job' => 0, 'fail' => 'audit'],
            ['op' => 'cancel', 'job' => 0],
            ['op' => 'cancel', 'job' => 0, 'fail' => 'audit'],
            ['op' => 'worker', 'limit' => 1],
            ['op' => 'worker', 'limit' => 3],
            ['op' => 'due', 'job' => 0],
            ['op' => 'dies', 'job' => 0, 'old' => false],
            ['op' => 'dies', 'job' => 0, 'old' => true],
            ['op' => 'age', 'job' => 0],
            ['op' => 'create', 'key' => null, 'body' => 0, 'max' => 1],
            ['op' => 'create', 'key' => 0, 'body' => 0, 'max' => 1],
        ];
        foreach (self::ENGINES as $engine) {
            $ops[] = ['op' => 'run', 'job' => 0, 'engine' => $engine];
            $ops[] = ['op' => 'run', 'job' => 0, 'engine' => $engine, 'fail' => 'audit'];
        }

        return $ops;
    }

    public function testEveryOperationOnAJobInEveryStateLeavesItWhereTheLifecyclePutsIt(): void
    {
        $pairs = [];
        foreach (self::waysIntoEachState() as $state => $into) {
            foreach (self::everyOperation() as $op) {
                $pairs[] = ['state' => $state, 'into' => $into, 'op' => $op];
            }
        }
        $checked = Property::exhaust(
            'each operation, on a job in each state, moves it as the model says and leaves its state\'s facts',
            $pairs,
            function (array $pair): void {
                $w = $this->world();
                foreach ([...$pair['into'], $pair['op']] as $op) {
                    $this->apply($w, $op);
                }
            }
        );
        self::assertSame(14 * (12 + 2 * count(self::ENGINES)), $checked);
    }

    /** One job, left in the state named: the job's id. */
    private function jobIn(\stdClass $w, string $state): string
    {
        foreach (self::waysIntoEachState()[$state] as $op) {
            $this->apply($w, $op);
        }

        return $w->jobs[0]['id'];
    }

    public function testAStoredMoveIsMadeExactlyWhenTheTableHoldsIt(): void
    {
        $states = [
            'queued, due' => SyncJobState::Queued, 'running' => SyncJobState::Running,
            'succeeded' => SyncJobState::Succeeded, 'partial' => SyncJobState::Partial,
            'failed' => SyncJobState::Failed, 'cancelled' => SyncJobState::Cancelled,
        ];
        $pairs = [];
        foreach ($states as $way => $from) {
            foreach (SyncJobState::cases() as $to) {
                $pairs[] = [$way, $from, $to];
            }
        }
        $checked = Property::exhaust(
            'changeJob() writes a status exactly when the lifecycle holds the move, and nothing otherwise',
            $pairs,
            function (array $pair): void {
                [$way, $from, $to] = $pair;
                $w = $this->world();
                $id = $this->jobIn($w, $way);
                $before = file_get_contents($w->dir . '/jobs/' . $id . '.json');
                try {
                    $result = $w->store->changeJob($id, static fn (): array => ['status' => $to]);
                } catch (IllegalTransition) {
                    self::assertFalse($from->canMoveTo($to), "{$from->value} to {$to->value} is in the table and was refused");
                    self::assertSame($before, file_get_contents($w->dir . '/jobs/' . $id . '.json'), 'a refused move wrote');

                    return;
                }
                self::assertTrue($from === $to || $from->canMoveTo($to), "{$from->value} became {$to->value}");
                self::assertSame($to->value, $w->store->storedStatus($id));
                self::assertSame($to->value, $result['job']['status'] ?? null, 'the answer is what was stored');
            }
        );
        self::assertSame(36, $checked);
    }

    public function testAStoredStatusNoCaseNamesIsNeverMovedAndNeverRead(): void
    {
        $values = ['', 'done', 'RUNNING', ' queued', 7, null, true, ['queued']];
        $ops = ['get', 'cancel', 'run', 'worker', 'create', 'touch', ...array_map(
            static fn (SyncJobState $to): string => 'move:' . $to->value,
            SyncJobState::cases()
        )];
        $pairs = [];
        foreach ($values as $value) {
            foreach ($ops as $op) {
                $pairs[] = [$value, $op];
            }
        }
        $checked = Property::exhaust(
            'a job whose stored status no case names is left byte for byte as it is, and a write of it is refused',
            $pairs,
            function (array $pair): void {
                [$value, $op] = $pair;
                $w = $this->world();
                $id = $this->jobIn($w, 'queued, due');
                $path = $w->dir . '/jobs/' . $id . '.json';
                $job = self::stored($w, $id);
                $job['status'] = $value;
                $before = (string) json_encode($job);
                file_put_contents($path, $before);
                $engine = new OutcomeSyncEngine($w->store, static fn () => self::fail('a job in no known state was run'));
                $c = $this->controller($w->store, $engine);

                $refused = false;
                try {
                    $answer = match (true) {
                        $op === 'get' => $c->getJob($id)['data']['status'],
                        $op === 'cancel' => $c->cancelJob($id),
                        $op === 'run' => $c->runJob($id)['data']['status'],
                        $op === 'worker' => $c->runWorker(['limit' => 5])['data']['processed'],
                        $op === 'create' => $c->createJob(self::request())['data']['status'],
                        $op === 'touch' => $w->store->changeJob($id, static fn (): array => ['next_run_at' => 1]),
                        default => $w->store->changeJob(
                            $id,
                            static fn (): array => ['status' => SyncJobState::from(substr($op, 5))]
                        ),
                    };
                } catch (UnknownState $e) {
                    $refused = true;
                    self::assertNotSame('cancel', $op, 'a cancel answered 500 for a job in no known state');
                    self::assertStringContainsString('Sync job ' . $id, $e->getMessage(), 'the refusal names the record');
                } catch (ConflictException $e) {
                    // The request's answer: a 409 with a stable code, naming the record and what it holds.
                    $refused = true;
                    self::assertSame('cancel', $op);
                    self::assertSame(ErrorCode::UNKNOWN_STATE, $e->errorCode());
                    self::assertSame(409, $e->getHttpStatus());
                    self::assertStringContainsString('Sync job ' . $id, $e->getMessage());
                    self::assertSame(
                        ['stored_status' => is_array($value) ? 'array' : $value],
                        $e->getDetails(),
                        'the refusal names the status as stored'
                    );
                }
                self::assertSame($before, file_get_contents($path), "$op changed a job in no known state");
                // A read answers it as it is; anything that would write refuses.
                $reads = ['get' => $value, 'run' => $value, 'worker' => 0, 'create' => 'queued'];
                if (array_key_exists($op, $reads)) {
                    self::assertFalse($refused, "$op refused to read past a job in no known state");
                    self::assertSame($reads[$op], $answer);
                } else {
                    self::assertTrue($refused, "$op answered for a job in no known state");
                }
            }
        );
        self::assertSame(8 * 12, $checked);
    }

    // ─── What follows a saved state never hides it (SEQ-A-10) ─────────

    public function testAFailureInWhatFollowsASavedStateIsNotAnsweredAsAFailedOperation(): void
    {
        $situations = [
            'a cancel of a queued job' => ['queued, due', ['op' => 'cancel']],
            'a cancel of a running job' => ['running', ['op' => 'cancel']],
            'a read that finds the run lost' => ['running, its run lost', ['op' => 'get']],
            'a cancel that finds the run lost' => ['running, its run lost', ['op' => 'cancel']],
            'a run that finds the run lost' => ['running, its run lost', ['op' => 'run', 'engine' => 'ok']],
            'a worker pass that finds the run lost' => ['running, its run lost', ['op' => 'worker']],
            'a request to queue that finds the run lost' => ['running, its run lost', ['op' => 'create']],
            'a run that succeeds' => ['queued, due', ['op' => 'run', 'engine' => 'ok']],
            'a run that fails for good' => ['queued, due', ['op' => 'run', 'engine' => 'throw-final']],
            'a run to be tried again' => ['queued, due', ['op' => 'run', 'engine' => 'throw-retry']],
            'a run cancelled as it fails' => ['queued, due', ['op' => 'run', 'engine' => 'cancel-throw']],
            'a worker pass that runs it' => ['queued, due', ['op' => 'worker']],
            'a request that queues a job' => ['succeeded', ['op' => 'create']],
        ];
        $cases = [];
        foreach ($situations as $name => [$state, $op]) {
            foreach (['appendAudit', 'incrementMetric', 'appendJobEvent'] as $method) {
                foreach (['failBefore', 'failAfter'] as $when) {
                    $cases[] = [$name, $state, $op, $method, $when];
                }
            }
        }
        $checked = Property::exhaust(
            'an operation whose audit record, counter or event cannot be written answers with the job as it stored it',
            $cases,
            function (array $case): void {
                [, $state, $op, $method, $when] = $case;
                $w = $this->world();
                $id = $this->jobIn($w, $state);
                $before = self::stored($w, $id);
                $had = self::jobIds($w);
                $w->store->failBefore = [];
                $w->store->failAfter = [];
                $w->store->{$when}[$method] = new \RuntimeException('the disk is full');
                $c = $this->controller($w->store, $this->engineFor($w, $op['engine'] ?? 'ok', $id));

                try {
                    $answer = match ($op['op']) {
                        'get' => $c->getJob($id),
                        'cancel' => $c->cancelJob($id),
                        'run' => $c->runJob($id),
                        'worker' => $c->runWorker(['limit' => 5]),
                        'create' => $c->createJob(self::request()),
                    };
                } catch (\Throwable $e) {
                    // Answered as failed: then nothing may have been stored.
                    self::assertSame($before, self::stored($w, $id), 'a state was saved and the operation answered as failed: ' . $e->getMessage());
                    self::assertSame($had, self::jobIds($w), 'a job was queued and the request answered as failed: ' . $e->getMessage());

                    return;
                }
                $w->store->failBefore = [];
                $w->store->failAfter = [];
                $job = self::stored($w, $id);
                self::assertRecordHoldsItsStatesFacts($job);
                self::assertMovesAreInTheTable($w->store);
                if (in_array($op['op'], ['get', 'cancel', 'run'], true)) {
                    self::assertSame($job['status'], $answer['data']['status']);
                }
                if ($op['op'] === 'create') {
                    self::assertSame('queued', self::stored($w, $answer['data']['job_id'])['status']);
                }
            }
        );
        self::assertSame(13 * 3 * 2, $checked);
    }

    // ─── A spent key answers the same for ever (SEQ-A-08) ─────────────

    public function testAReplayIsAnsweredHoweverFullThePairsQueueIs(): void
    {
        $w = $this->world();
        RequestContext::setHeaders(['Idempotency-Key' => 'first-of-the-queue']);
        $first = $this->controller($w->store)->createJob(self::request());
        RequestContext::reset();
        for ($i = 1; $i < self::QUEUE_LIMIT; $i++) {
            $this->controller($w->store)->createJob(self::request());
        }

        // The answer to the first request was lost, and it is sent again.
        RequestContext::setHeaders(['Idempotency-Key' => 'first-of-the-queue']);
        $again = $this->controller($w->store)->createJob(self::request());
        self::assertTrue($again['idempotent_replay']);
        self::assertSame($first['data']['job_id'], $again['data']['job_id']);
        self::assertCount(self::QUEUE_LIMIT, self::jobIds($w));

        // A new request is still refused, and its key is free once there is room.
        RequestContext::setHeaders(['Idempotency-Key' => 'one-too-many']);
        try {
            $this->controller($w->store)->createJob(self::request());
            self::fail('a job was queued past the limit');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Too many queued jobs', $e->getMessage());
        }
        $this->controller($w->store)->cancelJob($first['data']['job_id']);
        $later = $this->controller($w->store)->createJob(self::request());
        self::assertArrayNotHasKey('idempotent_replay', $later, 'a key refused for the full queue was spent');
    }

    public function testAReplayOfAPruneJobDoesNotSpendItsTokenASecondTime(): void
    {
        $w = $this->world();
        $pair = \Api\V3\Support\SyncEngine::pairKeyFor(['url' => self::SOURCE_URL], ['url' => self::TARGET_URL]);
        $request = self::request() + ['prune' => true, 'confirmation_token' => $w->store->issuePruneToken($pair)];
        RequestContext::setHeaders(['Idempotency-Key' => 'prune-once']);
        $first = $this->controller($w->store)->createJob($request);
        $again = $this->controller($w->store)->createJob($request);

        self::assertTrue($again['idempotent_replay'], 'the retry of a prune job was refused for the token its first request spent');
        self::assertSame($first['data']['job_id'], $again['data']['job_id']);
        self::assertCount(1, self::jobIds($w));
    }

    // ─── Two actors: every schedule of their steps (SEQ-A-11, 12) ─────

    /**
     * Two requests, each with a store handle of its own on one directory,
     * in every order their reads and writes of the job can be taken.
     *
     * @param list<array<string, mixed>> $into what is done before the two meet
     * @param array{string, string} $kinds what each actor does: get, cancel, run:<engine>, worker, create:<body>
     * @param \Closure(\stdClass, array<string, array<string, mixed>>): void $check
     */
    private function exploreTwo(string $rule, array $into, array $kinds, \Closure $check, bool $locksUnseen = false): int
    {
        // The world the two meet in is made once, through the controller and
        // held to the model, and copied for each schedule: making it again
        // for each was most of this test's time.
        $made = null;
        try {
            return Interleavings::explore(
                $rule,
                function () use ($into, $locksUnseen, &$made): \stdClass {
                    if ($made === null) {
                        $made = $this->world();
                        foreach ($into as $op) {
                            $this->apply($made, $op);
                        }
                        // Kept past the next world(), until the last schedule.
                        $this->dirs = array_values(array_diff($this->dirs, [$made->dir]));
                    }
                    $w = $this->world();
                    self::copyTree($made->dir, $w->dir);
                    foreach (['jobs', 'keys', 'counters', 'frozen'] as $field) {
                        $w->{$field} = $made->{$field};
                    }
                    $w->id = $w->jobs[0]['id'] ?? self::MISSING;
                    $w->stores = ['a' => new SteppedSyncStore($w->dir), 'b' => new SteppedSyncStore($w->dir)];
                    foreach ($w->stores as $store) {
                        $store->locksUnseen = $locksUnseen;
                    }
                    $w->engines = [];

                    return $w;
                },
                function (\stdClass $w) use ($kinds): array {
                    $actors = [];
                    foreach (['a', 'b'] as $i => $name) {
                        [$what, $how] = explode(':', $kinds[$i] . ':ok');
                        $store = $w->stores[$name];
                        $w->engines[$name] = $this->engineFor($w, $what === 'create' ? 'ok' : $how, $w->id);
                        $c = $this->controller($store, $w->engines[$name]);
                        $actors[$name] = match ($what) {
                            'get' => static fn (): array => $c->getJob($w->id),
                            'cancel' => static fn (): array => $c->cancelJob($w->id),
                            'run' => static fn (): array => $c->runJob($w->id),
                            'worker' => static fn (): array => $c->runWorker(['limit' => 5]),
                            'create' => static fn (): array => $c->createJob(self::request((int) $how)),
                        };
                    }

                    return $actors;
                },
                function (\stdClass $w, array $outcomes) use ($check): void {
                    self::assertMovesAreInTheTable($w->store, ...array_values($w->stores));
                    $ends = 0;
                    foreach (self::jobIds($w) as $id) {
                        $job = self::stored($w, $id);
                        self::assertRecordHoldsItsStatesFacts($job);
                        $end = SyncJobState::from($job['status'])->isTerminal();
                        $ends += $end ? 1 : 0;
                        $audit = self::auditOf($w->store, $id);
                        self::assertCount($end ? 1 : 0, $audit, "job $id's audit records");
                        self::assertSame($end ? $job['status'] : null, $audit[0]['status'] ?? null);
                    }
                    $counters = $w->store->metrics()['counters'] ?? [];
                    $counted = 0;
                    foreach (['jobs_succeeded', 'jobs_partial', 'jobs_failed', 'jobs_cancelled'] as $name) {
                        $counted += (int) ($counters[$name] ?? 0);
                    }
                    self::assertSame($ends, $counted, 'each end is counted once');
                    $check($w, $outcomes);
                }
            );
        } finally {
            if ($made !== null) {
                self::removeTree($made->dir);
            }
        }
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to) && !mkdir($to, 0700, true) && !is_dir($to)) {
            self::fail("$to could not be made");
        }
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $from . '/' . $name;
            if (is_dir($path)) {
                self::copyTree($path, $to . '/' . $name);
            } elseif (!copy($path, $to . '/' . $name)) {
                self::fail("$path could not be copied");
            }
        }
    }

    /** @param array<string, mixed> $outcome */
    private static function answered(array $outcome): array
    {
        if (isset($outcome['threw'])) {
            throw $outcome['threw'];
        }

        return $outcome['returned'];
    }

    public function testTwoRunsOfOneJobRunItOnce(): void
    {
        $count = $this->exploreTwo(
            'two requests to run one queued job run it once, and it ends once',
            [['op' => 'create', 'key' => null, 'body' => 0, 'max' => 2]],
            ['run:ok', 'run:ok'],
            static function (\stdClass $w, array $outcomes): void {
                $job = self::stored($w, $w->id);
                self::assertSame('succeeded', $job['status']);
                self::assertSame(1, $job['attempts']);
                self::assertSame(1, $w->engines['a']->runs + $w->engines['b']->runs, 'exactly one request ran the job');
                foreach ($outcomes as $outcome) {
                    self::assertContains(self::answered($outcome)['data']['status'], ['queued', 'running', 'succeeded']);
                }
            }
        );
        self::assertGreaterThan(100, $count);
    }

    public function testARunAndAWorkerPassRunOneJobOnce(): void
    {
        $this->exploreTwo(
            'a request to run a job and a worker pass run it once',
            [['op' => 'create', 'key' => null, 'body' => 0, 'max' => 2]],
            ['run:ok', 'worker'],
            static function (\stdClass $w, array $outcomes): void {
                $job = self::stored($w, $w->id);
                self::assertSame('succeeded', $job['status']);
                self::assertSame(1, $job['attempts']);
                self::assertSame(1, $w->engines['a']->runs + $w->engines['b']->runs);
                self::answered($outcomes['a']);
                self::answered($outcomes['b']);
            }
        );
    }

    public function testTwoRunsOfAJobThatFailsCountEachTryOnce(): void
    {
        $this->exploreTwo(
            'every try of a job is counted, and a try that failed is not run again before its turn',
            [['op' => 'create', 'key' => null, 'body' => 0, 'max' => 2]],
            ['run:throw-retry', 'run:throw-retry'],
            static function (\stdClass $w, array $outcomes): void {
                $job = self::stored($w, $w->id);
                self::assertSame('queued', $job['status']);
                self::assertSame(1, $job['attempts']);
                self::assertSame(1, $w->engines['a']->runs + $w->engines['b']->runs);
                self::assertGreaterThan(time(), $job['next_run_at']);
                self::answered($outcomes['a']);
                self::answered($outcomes['b']);
            }
        );
    }

    /** @return array<string, array{string}> */
    public static function runsACancelMeets(): array
    {
        return ['a run that succeeds' => ['run:ok'], 'a run that fails' => ['run:throw-final'], 'a run to try again' => ['run:throw-retry']];
    }

    /** @dataProvider runsACancelMeets */
    public function testACancelAndARunEndTheJobOnceAndACancelThatWasAcceptedIsKept(string $run): void
    {
        $this->exploreTwo(
            'a cancel that was accepted ends the job cancelled; one that came after its end changes nothing',
            [['op' => 'create', 'key' => null, 'body' => 0, 'max' => 2]],
            ['cancel', $run],
            static function (\stdClass $w, array $outcomes) use ($run): void {
                $job = self::stored($w, $w->id);
                $cancel = self::answered($outcomes['a'])['data'];
                self::answered($outcomes['b']);
                $ran = $w->engines['b']->runs;
                self::assertLessThanOrEqual(1, $ran);
                self::assertSame($ran, $job['attempts'], 'a try is counted exactly when the job was run');
                if ($job['cancel_requested']) {
                    self::assertSame('cancelled', $job['status']);
                    self::assertContains($cancel['status'], ['cancelled', 'running'], 'the cancel was accepted and answered otherwise');
                } else {
                    // The run had ended, or stood down, before the cancel read the job.
                    self::assertSame(['run:ok' => 'succeeded', 'run:throw-final' => 'failed', 'run:throw-retry' => 'queued'][$run], $job['status']);
                    self::assertSame($job['status'], $cancel['status']);
                }
                if ($run === 'run:throw-retry' && $job['status'] === 'queued') {
                    self::fail('a cancel read a job waiting for its next try and left it queued');
                }
            }
        );
    }

    public function testTwoCancelsOfAQueuedJobEndItOnce(): void
    {
        $this->exploreTwo(
            'two cancels of a queued job cancel it once',
            [['op' => 'create', 'key' => null, 'body' => 0, 'max' => 2]],
            ['cancel', 'cancel'],
            static function (\stdClass $w, array $outcomes): void {
                self::assertSame('cancelled', self::stored($w, $w->id)['status']);
                self::assertSame('cancelled', self::answered($outcomes['a'])['data']['status']);
                self::assertSame('cancelled', self::answered($outcomes['b'])['data']['status']);
                self::assertSame(1, (int) $w->store->metrics()['counters']['jobs_cancelled']);
            }
        );
    }

    /** @return array<string, array{string, string, string}> */
    public static function readersOfALostRun(): array
    {
        return [
            'two reads' => ['running, its run lost', 'get', 'get'],
            'a read and a cancel' => ['running, its run lost', 'get', 'cancel'],
            'a run and a worker pass' => ['running, its run lost', 'run:ok', 'worker'],
            'two cancels, the cancel asked before' => ['running, its run lost, cancel asked', 'cancel', 'cancel'],
            'a request to queue and a read' => ['running, its run lost', 'create:0', 'get'],
        ];
    }

    /** @dataProvider readersOfALostRun */
    public function testALostRunIsEndedOnceWhoeverFindsIt(string $state, string $a, string $b): void
    {
        $this->exploreTwo(
            'a job whose run is lost is ended once, by whichever request finds it first',
            self::waysIntoEachState()[$state],
            [$a, $b],
            static function (\stdClass $w, array $outcomes) use ($state): void {
                $job = self::stored($w, $w->id);
                // Cancelled when a cancel was accepted before the run was found lost, in
                // this schedule or before it; assertRecordHoldsItsStatesFacts() ties the two.
                self::assertContains($job['status'], ['failed', 'cancelled']);
                if (str_contains($state, 'cancel asked')) {
                    self::assertSame('cancelled', $job['status']);
                }
                self::assertSame('sync_worker_lost', $job['error_code'] ?? null);
                self::assertSame(1, (int) $w->store->metrics()['counters']['jobs_abandoned']);
                self::assertSame(0, $w->engines['a']->runs + $w->engines['b']->runs, 'a lost run is not run again by itself');
                self::answered($outcomes['a']);
                self::answered($outcomes['b']);
            }
        );
    }

    public function testTwoRequestsUnderOneKeyQueueOneJobInEverySchedule(): void
    {
        RequestContext::setHeaders(['Idempotency-Key' => 'one-key-two-requests']);
        $this->exploreTwo(
            'two requests with one Idempotency-Key and one body queue one job, and exactly one of them holds the key',
            [],
            ['create:0', 'create:0'],
            static function (\stdClass $w, array $outcomes): void {
                $ids = self::jobIds($w);
                self::assertCount(1, $ids, 'one key queued ' . count($ids) . ' jobs');
                $made = 0;
                foreach ($outcomes as $outcome) {
                    if (isset($outcome['threw'])) {
                        self::assertInstanceOf(ConflictException::class, $outcome['threw']);
                        self::assertSame(ErrorCode::IDEMPOTENCY_IN_FLIGHT, $outcome['threw']->errorCode());
                        continue;
                    }
                    self::assertSame($ids[0], $outcome['returned']['data']['job_id']);
                    $made += isset($outcome['returned']['idempotent_replay']) ? 0 : 1;
                }
                self::assertSame(1, $made, 'exactly one request won the key');
                self::assertSame(1, (int) $w->store->metrics()['counters']['jobs_started']);
            }
        );
    }

    public function testTwoDifferentRequestsUnderOneKeyQueueOneJobAndRefuseTheOther(): void
    {
        RequestContext::setHeaders(['Idempotency-Key' => 'one-key-two-bodies']);
        $this->exploreTwo(
            'two different requests with one Idempotency-Key: one is queued, the other is told the key is another request\'s',
            [],
            ['create:0', 'create:1'],
            static function (\stdClass $w, array $outcomes): void {
                self::assertCount(1, self::jobIds($w));
                $refused = array_values(array_filter($outcomes, static fn (array $o): bool => isset($o['threw'])));
                self::assertCount(1, $refused);
                self::assertInstanceOf(ValidationException::class, $refused[0]['threw']);
                self::assertSame(ErrorCode::IDEMPOTENCY_KEY_REUSED, $refused[0]['threw']->errorCode());
            }
        );
    }

    /** @return array<string, array{string, string}> */
    public static function findersOfAMissingAuditRecord(): array
    {
        return [
            'two worker passes' => ['worker', 'worker'],
            'a worker pass and a cancel' => ['worker', 'cancel'],
            'a worker pass and a run' => ['worker', 'run:ok'],
        ];
    }

    /** @dataProvider findersOfAMissingAuditRecord */
    public function testAMissingAuditRecordIsWrittenOnceWhoeverFindsIt(string $a, string $b): void
    {
        foreach (['succeeded', 'cancelled', 'failed as lost'] as $end) {
            $this->exploreTwo(
                'a finished job whose audit record was not written gets exactly one, from the worker pass',
                self::waysIntoEachState()[$end . ', its audit record not written'],
                [$a, $b],
                static function (\stdClass $w): void {
                    // exploreTwo() holds the count at one; and nothing is owed after.
                    self::assertFalse(self::stored($w, $w->id)['audit_pending']);
                    self::assertSame(0, $w->engines['a']->runs + $w->engines['b']->runs);
                }
            );
        }
    }

    /** @return array<string, array{string}> */
    public static function readersOfALongRun(): array
    {
        // Each finder asks failIfAbandoned(), which a read and a cancel hold
        // to the lock; the other two are 3600 schedules more.
        return Property::deep(
            ['a read' => ['get'], 'a cancel' => ['cancel']],
            ['a worker pass' => ['worker'], 'another run' => ['run:ok']]
        );
    }

    /**
     * A run that outlasts ABANDONED_AFTER is still held by its job lock, and
     * a request that finds it then leaves it to its run (the job lock's own
     * case, SEQ-A-14).
     *
     * @dataProvider readersOfALongRun
     */
    public function testARunThatOutlastsTheLostRunTimeIsNotTakenAsLostWhileItHoldsItsLock(string $other): void
    {
        $this->exploreTwo(
            'a run still holding its job lock is not ended as lost, however long it has run',
            [['op' => 'create', 'key' => null, 'body' => 0, 'max' => 1]],
            ['run:long', $other],
            static function (\stdClass $w, array $outcomes) use ($other): void {
                $job = self::stored($w, $w->id);
                self::assertSame(0, (int) ($w->store->metrics()['counters']['jobs_abandoned'] ?? 0), 'a live run was taken as lost');
                self::assertNotSame('sync_worker_lost', $job['error_code'] ?? null);
                // Run once, by either (the long run is a's), or not at all when a cancel came first.
                self::assertSame($job['attempts'], $w->engines['a']->runs + $w->engines['b']->runs);
                self::assertSame($other === 'cancel' ? $job['attempts'] : 1, $job['attempts']);
                self::assertContains($job['status'], $other === 'cancel' ? ['succeeded', 'cancelled'] : ['succeeded']);
                self::answered($outcomes['a']);
                self::answered($outcomes['b']);
            }
        );
    }

    /** @return array<string, array{string, string}> */
    public static function runsOnHostsThatCannotSeeEachOther(): array
    {
        // The runs that fail hold the claim to both its questions (a try that
        // starts beside a running one, and one that does not wait its turn);
        // the runs that succeed are 3600 schedules more.
        return Property::deep(
            ['two runs that fail and are tried again' => ['run:throw-retry', 'queued']],
            ['two runs that succeed' => ['run:ok', 'succeeded']]
        );
    }

    /**
     * Two hosts sharing the state directory, neither seeing the other's
     * locks: the claim that starts a run is then the only guard, and it asks
     * whether the job is queued and due (the start's own case, and DD-14).
     *
     * @dataProvider runsOnHostsThatCannotSeeEachOther
     */
    public function testTwoRunsThatCannotSeeEachOthersLocksStartTheJobOnce(string $run, string $ends): void
    {
        $this->exploreTwo(
            'without the locks, of two runs of one job one starts it, and a try told to wait is not overtaken',
            [['op' => 'create', 'key' => null, 'body' => 0, 'max' => 2]],
            [$run, $run],
            static function (\stdClass $w, array $outcomes) use ($ends): void {
                $job = self::stored($w, $w->id);
                self::assertSame(1, $w->engines['a']->runs + $w->engines['b']->runs, 'the job was run by both');
                self::assertSame(1, $job['attempts']);
                self::assertSame($ends, $job['status']);
                if ($ends === 'queued') {
                    self::assertGreaterThan(time(), $job['next_run_at'], 'the try that failed was followed at once');
                }
                self::answered($outcomes['a']);
                self::answered($outcomes['b']);
            },
            true
        );
    }

    public function testTwoRequestsAtTheQueuesLastPlaceQueueOneAndRefuseTheOther(): void
    {
        $create = ['op' => 'create', 'key' => null, 'body' => 0, 'max' => 1];
        $count = $this->exploreTwo(
            'the pair\'s queue limit holds between requests: of two at its last place, one is queued and one refused',
            array_fill(0, self::QUEUE_LIMIT - 1, $create),
            ['create:0', 'create:0'],
            static function (\stdClass $w, array $outcomes): void {
                self::assertCount(self::QUEUE_LIMIT, self::jobIds($w), 'the pair\'s queue holds its limit');
                $refused = array_values(array_filter($outcomes, static fn (array $o): bool => isset($o['threw'])));
                self::assertCount(1, $refused, 'a request is queued or refused');
                self::assertInstanceOf(ValidationException::class, $refused[0]['threw']);
                self::assertStringContainsString('Too many queued jobs', $refused[0]['threw']->getMessage());
            }
        );
        // The second waits for the first's count and write (Interleavings::waitUntil()).
        self::assertGreaterThan(1, $count);
    }

    public function testTwoRequestsUnderTheLimitAreBothQueued(): void
    {
        $this->exploreTwo(
            'the queue lock refuses nothing that fits: two requests with two places left are both queued',
            array_fill(0, self::QUEUE_LIMIT - 2, ['op' => 'create', 'key' => null, 'body' => 0, 'max' => 1]),
            ['create:0', 'create:1'],
            static function (\stdClass $w, array $outcomes): void {
                self::assertCount(self::QUEUE_LIMIT, self::jobIds($w));
                self::answered($outcomes['a']);
                self::answered($outcomes['b']);
            }
        );
    }
}
