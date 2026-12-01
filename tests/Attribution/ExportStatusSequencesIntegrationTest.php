<?php

declare(strict_types=1);

namespace Tests\Attribution;

use Api\V3\Controllers\AttributionController;
use Api\V3\Exception\ConflictException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\ExportClaim;
use Prosper202\Attribution\ExportStatus;
use Prosper202\Attribution\ExportStore;
use Prosper202\Attribution\ModelType;
use Prosper202\Database\Connection;
use Random\Randomizer;
use Tests\Attribution\Support\AttributionDatabase;
use Tests\Support\Property;
use Tests\Support\SteppedActors;

/**
 * Sequences of everything ExportStore does to an export job, and the delete
 * of the model a job reads, against a model of the lifecycle kept beside it:
 * ExportStatus::next() and the facts that travel with a status. After every
 * operation the table is the model's (documentation/invariants/
 * seq-c-attribution.md, SEQC-E*):
 *
 * - every stored status is an ExportStatus and a change is a listed move;
 * - a method answers true exactly when its write landed, and a write that
 *   did not land changed nothing;
 * - a run's write lands only while the job is running under the claim it
 *   names (the attempt and the start), so a run that lost its job writes
 *   nothing;
 * - `attempts` rises by one with each claim and falls only to 0, when a
 *   person queues a failed job again;
 * - a completed job is never written again;
 * - a running job has a start and at least one attempt, and a job that ended
 *   says when;
 * - a job names a model that exists, and a model a running job reads is not
 *   deleted.
 *
 * @group integration
 */
final class ExportStatusSequencesIntegrationTest extends TestCase
{
    use AttributionDatabase {
        setUpBeforeClass as private openDatabase;
        tearDownAfterClass as private closeDatabase;
        setUp as private resetDatabase;
    }
    use SteppedActors;

    private const MISSING = 900000;

    public static function setUpBeforeClass(): void
    {
        self::openDatabase();
        if (self::$db !== null) {
            self::openActors('A');
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::closeActors();
        self::closeDatabase();
    }

    protected function setUp(): void
    {
        // A test that failed part way left its actors in their transactions, which the reset would wait for.
        self::restActors();
        $this->resetDatabase();
    }

    /** @return \ArrayObject<string, mixed> the model: jobs by id as the lifecycle says they are, and the two models they read */
    private function freshWorld(): \ArrayObject
    {
        self::restActors();
        foreach (['202_attribution_exports', '202_attribution_audit', '202_attribution_models'] as $table) {
            self::fixture('DELETE FROM ' . $table);
        }
        \Prosper202\Attribution\DefaultModel::ensureFor($this->conn, 1);

        return new \ArrayObject(['jobs' => [], 'models' => [$this->defaultModelId(), $this->addModel('Other', ModelType::LINEAR)]]);
    }

    /** @return array<int, array{status: string, attempts: int, model: int, queued: int, started: ?int, completed: ?int, file: ?string, error: bool}> */
    private static function stored(): array
    {
        $out = [];
        foreach (self::all('SELECT * FROM 202_attribution_exports ORDER BY export_id') as $row) {
            $out[(int) $row['export_id']] = [
                'status' => (string) $row['status'],
                'attempts' => (int) $row['attempts'],
                'model' => (int) $row['model_id'],
                'queued' => (int) $row['queued_at'],
                'started' => $row['started_at'] !== null ? (int) $row['started_at'] : null,
                'completed' => $row['completed_at'] !== null ? (int) $row['completed_at'] : null,
                'file' => $row['file_path'],
                'error' => $row['last_error'] !== null,
            ];
        }

        return $out;
    }

    /** @return array<int|string, mixed> */
    private static function operation(Randomizer $r, int $i): array
    {
        $ref = $r->getInt(0, 5);
        // The clock only goes forward; some steps jump past the stale limit.
        $now = 1000 + $i * 100 + ($r->getInt(0, 4) === 0 ? 5000 : 0);
        $op = match ($r->getInt(0, 15)) {
            0, 1 => ['insert', $r->getInt(0, 1), $now + [-150, 0, 150][$r->getInt(0, 2)]],
            2, 3, 4 => ['claim', $ref, $now],
            5 => ['recordFile', $ref],
            6, 7 => ['complete', $ref, $now],
            8 => ['deferRetry', $ref, $now, $now + 60],
            9, 10 => ['fail', $ref, $now],
            11 => ['retry', $ref, $r->getInt(0, 4) === 0 ? 2 : 1],
            12 => ['delete', $ref, $r->getInt(0, 4) === 0 ? 2 : 1],
            13, 14 => ['reclaimStale', $now, [0, 600, 600][$r->getInt(0, 2)], $r->getInt(1, 3)],
            15 => ['deleteModel', $r->getInt(0, 1)],
        };
        if (in_array($op[0], ['recordFile', 'complete', 'deferRetry', 'fail'], true)) {
            // Whose run writes: the claim the job is held under, or one a reclaim took from (an earlier attempt, another start).
            $op['as'] = [0, 0, 0, 1, 2][$r->getInt(0, 4)];
        }
        if ($r->getInt(0, 5) === 0) {
            $op['fail'] = [$r->getInt(1, 3), ['refused', 'gone'][$r->getInt(0, 1)]];
        }

        return $op;
    }

    public function testTheTableIsTheLifecyclesAfterEveryOperationOfASequence(): void
    {
        Property::forAllSequences(
            'an export job moves only as ExportStatus says, each method answering whether its write landed',
            fn (): \ArrayObject => $this->freshWorld(),
            static fn (Randomizer $r, int $i): array => self::operation($r, $i),
            function (\ArrayObject $world, array $op): void {
                $this->apply($world, $op);
            },
            150,
            16
        );
    }

    /**
     * @param \ArrayObject<string, mixed> $world
     * @param array<int|string, mixed> $op
     */
    private function apply(\ArrayObject $world, array $op): void
    {
        /** @var array<int, array<string, mixed>> $jobs */
        $jobs = $world['jobs'];
        $before = self::stored();
        self::assertSame($jobs, $before, 'the model and the table agree before the operation');
        $ids = array_keys($jobs);
        // A reference is a job that exists, in turn; 5 is one that does not.
        $id = in_array($op[0], ['insert', 'reclaimStale', 'deleteModel'], true) ? 0 : ($op[1] === 5 || $ids === [] ? self::MISSING : $ids[$op[1] % count($ids)]);
        $job = $jobs[$id] ?? null;
        $is = static fn (ExportStatus $s): bool => $job !== null && $job['status'] === $s->value;
        $as = $op['as'] ?? 0;
        $claim = new ExportClaim($id, (int) ($job['attempts'] ?? 1) - ($as === 1 ? 1 : 0), (int) ($job['started'] ?? 0) - ($as === 2 ? 1 : 0));
        $holds = $is(ExportStatus::Running) && $as === 0;

        // What the lifecycle says the operation does: its answer, and the jobs after it.
        $expected = $jobs;
        $answer = null;
        $refused = null;
        switch ($op[0]) {
            case 'insert':
                $answer = 'an id';
                break;
            case 'claim':
                $answer = $is(ExportStatus::Pending) && $job['queued'] <= $op[2];
                if ($answer) {
                    $expected[$id] = array_replace($job, ['status' => 'running', 'attempts' => $job['attempts'] + 1, 'started' => $op[2]]);
                }
                break;
            case 'recordFile':
                if ($holds) {
                    $expected[$id] = array_replace($job, ['file' => 'export.csv']);
                } else {
                    $refused = \RuntimeException::class;
                }
                break;
            case 'complete':
                $answer = $holds;
                if ($answer) {
                    $expected[$id] = array_replace($job, ['status' => 'completed', 'completed' => $op[2], 'error' => false]);
                }
                break;
            case 'deferRetry':
                $answer = $holds;
                if ($answer) {
                    $expected[$id] = array_replace($job, ['status' => 'pending', 'queued' => $op[3], 'error' => true]);
                }
                break;
            case 'fail':
                $answer = $holds;
                if ($answer) {
                    $expected[$id] = array_replace($job, ['status' => 'failed', 'completed' => $op[2], 'error' => true]);
                }
                break;
            case 'retry':
                $answer = $is(ExportStatus::Failed) && $op[2] === 1;
                if ($answer) {
                    // Queued from the real clock, read back below.
                    $expected[$id] = array_replace($job, ['status' => 'pending', 'attempts' => 0, 'started' => null, 'completed' => null, 'error' => false]);
                }
                break;
            case 'delete':
                $answer = $job !== null && !$is(ExportStatus::Running) && $op[2] === 1;
                if ($answer) {
                    unset($expected[$id]);
                }
                break;
            case 'reclaimStale':
                $answer = 0;
                foreach ($jobs as $j => $row) {
                    if ($row['status'] === 'running' && $row['started'] < $op[1] - $op[2]) {
                        $answer++;
                        $out = $row['attempts'] >= $op[3];
                        $expected[$j] = array_replace($row, ['status' => $out ? 'failed' : 'pending', 'queued' => $op[1], 'completed' => $out ? $op[1] : $row['completed'], 'error' => true]);
                    }
                }
                break;
            case 'deleteModel':
                $model = $world['models'][$op[1]];
                $mine = array_filter($jobs, static fn (array $row): bool => $row['model'] === $model);
                if ($op[1] === 0 || !self::modelExists($model) || array_filter($mine, static fn (array $row): bool => $row['status'] === 'running') !== []) {
                    $refused = \Api\V3\HttpException::class;
                } else {
                    $expected = array_diff_key($jobs, $mine);
                }
                break;
        }

        $a = self::actor('A');
        $conn = new Connection($a);
        $store = new ExportStore($conn);
        if (isset($op['fail'])) {
            $a->failAt($op['fail'][0], $op['fail'][1], self::$killer);
        }
        // The store takes any model id (the controller asks first): the sequence queues for a model that exists.
        $queuedFor = $op[0] === 'insert' && self::modelExists($world['models'][$op[1]]) ? $world['models'][$op[1]] : $world['models'][0];
        $threw = null;
        $got = null;
        $clock = [time(), 0];
        try {
            $got = match ($op[0]) {
                'insert' => $store->insert(1, $queuedFor, null, 'campaign', 0, 10, null, null, $op[2]),
                'claim' => self::claimed($store->claim($id, $op[2]), $id, (int) ($job['attempts'] ?? 0) + 1, $op[2]),
                'recordFile' => $store->recordFile($claim, 'export.csv', 3),
                'complete' => $store->complete($claim, null, $op[2]),
                'deferRetry' => $store->deferRetry($claim, 'the webhook said 503', 503, $op[3], $op[2]),
                'fail' => $store->fail($claim, 'the webhook said 400', 400, $op[2]),
                'retry' => $store->retry($op[2], $id),
                'delete' => $store->delete($op[2], $id),
                'reclaimStale' => $store->reclaimStale($op[1], $op[2], $op[3]),
                'deleteModel' => (new AttributionController($a, 1))->deleteModel($world['models'][$op[1]]),
            };
        } catch (\Throwable $e) {
            $threw = $e;
        } finally {
            $sent = $a->sent;
            self::restActors();
        }
        $clock[1] = time();
        $after = self::stored();
        $said = $threw === null ? 'answered ' . var_export($got, true) : 'threw ' . $threw::class . ': ' . $threw->getMessage();
        $made = isset($op['fail']) && $threw !== null && !$threw instanceof \Api\V3\HttpException && !($refused !== null && $threw instanceof $refused);

        if ($made) {
            // Each method is one statement, and the model's delete one transaction: a statement that failed left nothing.
            self::assertSame($before, $after, "a statement was made to fail (after $sent sent), it $said, and the table changed");

            return;
        }
        if ($refused !== null) {
            self::assertInstanceOf($refused, $threw, "the lifecycle refuses it, and it $said");
            self::assertSame($before, $after, "it was refused, and the table changed");

            return;
        }
        self::assertNull($threw, "the lifecycle allows it, and it $said");
        if ($op[0] === 'insert') {
            self::assertIsInt($got);
            $expected[$got] = ['status' => 'pending', 'attempts' => 0, 'model' => $queuedFor, 'queued' => $op[2], 'started' => null, 'completed' => null, 'file' => null, 'error' => false];
        } elseif ($op[0] !== 'deleteModel') {
            self::assertSame($answer, $got, 'the answer says whether the write landed');
        }
        if ($op[0] === 'retry' && $answer) {
            self::assertGreaterThanOrEqual($clock[0], $after[$id]['queued']);
            self::assertLessThanOrEqual($clock[1], $after[$id]['queued']);
            $expected[$id]['queued'] = $after[$id]['queued'];
        }
        ksort($expected);
        self::assertSame($expected, $after, 'the table after the operation is what the lifecycle says');

        foreach ($after as $j => $row) {
            $status = ExportStatus::tryFrom($row['status']);
            self::assertNotNull($status, "export $j holds a status that is not one");
            $was = isset($before[$j]) ? ExportStatus::from($before[$j]['status']) : null;
            if ($was !== null && $was !== $status) {
                self::assertTrue($was->canMoveTo($status), "export $j went {$was->value} -> {$status->value}, which ExportStatus::next() does not list");
            }
            if ($was === ExportStatus::Completed) {
                self::assertSame($before[$j], $row, "export $j was completed and was written again");
            }
            if ($was !== null && $row['attempts'] !== $before[$j]['attempts']) {
                $claimed = $was === ExportStatus::Pending && $status === ExportStatus::Running;
                $requeued = $was === ExportStatus::Failed && $status === ExportStatus::Pending;
                self::assertTrue(
                    ($claimed && $row['attempts'] === $before[$j]['attempts'] + 1) || ($requeued && $row['attempts'] === 0),
                    "export $j's attempts went {$before[$j]['attempts']} -> {$row['attempts']} on {$was->value} -> {$status->value}"
                );
            }
            if ($status === ExportStatus::Running) {
                self::assertTrue($row['started'] !== null && $row['attempts'] >= 1, "export $j runs with no start or no attempt");
            }
            if ($status === ExportStatus::Completed || $status === ExportStatus::Failed) {
                self::assertNotNull($row['completed'], "export $j ended and does not say when");
            }
            self::assertTrue(self::modelExists($row['model']), "export $j names model {$row['model']}, which is gone");
        }
        $world['jobs'] = $after;
    }

    /** A claim's answer as whether it took the job, once it is seen to name the attempt it counted and the start it stamped. */
    private static function claimed(?ExportClaim $claim, int $id, int $attempt, int $now): bool
    {
        if ($claim !== null) {
            self::assertEquals(new ExportClaim($id, $attempt, $now), $claim, 'the claim names the attempt it counted and the start it stamped');
        }

        return $claim !== null;
    }

    private static function modelExists(int $model): bool
    {
        return (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_models WHERE model_id = $model") === 1;
    }

    /** Every method on a job forced into every status, '' included: the one stored value the ENUM column can hold that no case names. */
    public function testEveryOperationFromEveryStatusAJobCanHold(): void
    {
        $ops = [
            ['claim', 0, 5000], ['claim', 0, 10], ['recordFile', 0], ['complete', 0, 5000], ['deferRetry', 0, 5000, 5060], ['fail', 0, 5000],
            ['recordFile', 0, 'as' => 1], ['complete', 0, 5000, 'as' => 2], ['deferRetry', 0, 5000, 5060, 'as' => 1], ['fail', 0, 5000, 'as' => 2],
            ['retry', 0, 1], ['retry', 0, 2], ['delete', 0, 1], ['delete', 0, 2],
            ['reclaimStale', 5000, 600, 1], ['reclaimStale', 5000, 600, 3], ['reclaimStale', 5000, 4500, 3], ['deleteModel', 1],
        ];
        $pairs = [];
        foreach (['pending', 'running', 'completed', 'failed'] as $status) {
            foreach ($ops as $op) {
                $pairs[] = [$status, $op];
            }
        }

        $checked = Property::exhaust('every method of ExportStore on a job in every status', $pairs, function (array $pair): void {
            [$status, $op] = $pair;
            $world = $this->freshWorld();
            $this->jobIn($world, $status);
            $this->apply($world, $op);
        });
        self::assertSame(4 * 18, $checked);

        // A status no case names: nothing moves it, nothing claims it, and a person can still delete it.
        foreach ($ops as $op) {
            $world = $this->freshWorld();
            $id = $this->jobIn($world, '');
            $before = self::stored();
            $store = new ExportStore($this->conn);
            // The facts jobIn gives a job stored '': the claim a run of it would name.
            $claim = new ExportClaim($id, 2, 2000);
            try {
                $got = match ($op[0]) {
                    'claim' => $store->claim($id, $op[2]) !== null,
                    'recordFile' => $store->recordFile($claim, 'export.csv', 3),
                    'complete' => $store->complete($claim, null, $op[2]),
                    'deferRetry' => $store->deferRetry($claim, 'x', 503, $op[3], $op[2]),
                    'fail' => $store->fail($claim, 'x', 400, $op[2]),
                    'retry' => $store->retry($op[2], $id),
                    'delete' => $store->delete($op[2], $id),
                    'reclaimStale' => $store->reclaimStale($op[1], $op[2], $op[3]),
                    'deleteModel' => (new AttributionController(self::$db, 1))->deleteModel($world['models'][1]),
                };
            } catch (\RuntimeException $e) {
                self::assertSame('recordFile', $op[0], $e->getMessage());
                $got = false;
            }
            if (($op[0] === 'delete' && $op[2] === 1) || $op[0] === 'deleteModel') {
                self::assertSame([], self::stored(), $op[0] . ' removes a job whose status is not one');
            } else {
                self::assertContains($got, [false, 0], $op[0] . ' answered that it wrote a job whose status is not one');
                self::assertSame($before, self::stored(), $op[0] . ' wrote a job whose status is not one');
            }
        }
        $this->jobIn($this->freshWorld(), '');
        self::assertSame([], (new ExportStore($this->conn))->due(4_000_000_000, 10), 'no runner is handed a job whose status is not one');
    }

    /**
     * One job of the second model, forced into $status with the facts a job in it has.
     *
     * @param \ArrayObject<string, mixed> $world
     */
    private function jobIn(\ArrayObject $world, string $status): int
    {
        $id = (new ExportStore($this->conn))->insert(1, $world['models'][1], null, 'campaign', 0, 10, null, null, 1000);
        $facts = match ($status) {
            'pending' => 'attempts = 0',
            'running', '' => 'attempts = 2, started_at = 2000',
            'completed' => 'attempts = 1, started_at = 2000, completed_at = 2100',
            'failed' => "attempts = 3, started_at = 2000, completed_at = 2100, last_error = 'x'",
        };
        self::fixture("UPDATE 202_attribution_exports SET status = '$status', $facts WHERE export_id = $id");
        $world['jobs'] = self::stored();

        return $id;
    }

    /**
     * POST /attribution/exports/{id}/retry with each of its statements made
     * to fail: answered as failed only while the job is still failed, and as
     * "committed, then failed" once it is queued again (CLAUDE.md #13).
     */
    public function testARetryThatFailsAtAnyStatementSaysWhetherTheJobWasQueuedAgain(): void
    {
        $committedThenFailed = 0;
        $cases = [];
        foreach (['refused', 'gone'] as $how) {
            for ($nth = 1; $nth <= 6; $nth++) {
                $cases[] = [$nth, $how];
            }
        }

        $checked = Property::exhaust('a retry answered as failed left the job failed', $cases, function (array $case) use (&$committedThenFailed): void {
            $world = $this->freshWorld();
            $id = $this->jobIn($world, 'failed');
            $a = self::actor('A');
            $a->failAt($case[0], $case[1], self::$killer);
            $threw = null;
            try {
                (new AttributionController($a, 1))->retryExport($id);
            } catch (\Throwable $e) {
                $threw = $e;
            } finally {
                self::restActors();
            }
            $status = self::stored()[$id]['status'];
            if ($threw instanceof \Api\V3\Exception\WriteCommittedException) {
                $committedThenFailed++;
                self::assertSame('pending', $status, 'said to be committed, and it is not');
            } elseif ($threw !== null) {
                self::assertSame('failed', $status, 'it threw ' . $threw::class . ' for a job that was queued again');
            } else {
                self::assertSame('pending', $status);
            }
        });

        self::assertSame(12, $checked);
        self::assertGreaterThanOrEqual(2, $committedThenFailed, 'no position reached the read after the write');
    }

    public function testTheDeleteOfARunningJobsModelIsRefusedByTheController(): void
    {
        $world = $this->freshWorld();
        $this->jobIn($world, 'running');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('has an export running');
        (new AttributionController(self::$db, 1))->deleteModel($world['models'][1]);
    }
}
