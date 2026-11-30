<?php

declare(strict_types=1);

namespace Tests\Proofs\SeqC;

use Api\V3\Controllers\AttributionController;
use Api\V3\HttpException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionWorker;
use Prosper202\Attribution\DefaultModel;
use Prosper202\Attribution\ExportStatus;
use Prosper202\Attribution\ExportStore;
use Prosper202\Attribution\ModelRepository;
use Prosper202\Attribution\ModelStatus;
use Prosper202\Attribution\ModelType;
use Prosper202\Database\Connection;
use Tests\Attribution\Support\AttributionDatabase;
use Tests\Support\StatementSchedules;
use Tests\Support\SteppedActors;

/**
 * Reproductions of the counterexamples in documentation/invariants/
 * seq-c-attribution.md that are not fixed: each test asserts the invariant
 * and FAILS on the current code, printing the schedule that breaks it. CI
 * does not run this file (it is not named *Test.php). Run it by name, as
 * the unprivileged user, against a scratch database:
 *
 *   P202_TEST_DB_HOST=127.0.0.1 P202_TEST_DB_USER=… P202_TEST_DB_PASS=… P202_TEST_DB_NAME=<scratch> \
 *   php phpunit-9.phar --no-logging --no-coverage --group integration --bootstrap vendor/autoload.php \
 *       tests/proofs/seq-c/AttributionCounterexamples.php
 *
 * When one of these passes, the invariant holds under every schedule the
 * explorer runs (statement boundaries of two actors): move it into
 * tests/Attribution/StatusInterleavingsIntegrationTest.php.
 *
 * @group integration
 */
final class AttributionCounterexamples extends TestCase
{
    use AttributionDatabase {
        setUpBeforeClass as private openDatabase;
        tearDownAfterClass as private closeDatabase;
        setUp as private resetDatabase;
    }
    use SteppedActors;

    /** @var array<string, array<int, string>> the statuses last seen committed, per table */
    private array $seen = [];

    public static function setUpBeforeClass(): void
    {
        self::openDatabase();
        if (self::$db !== null) {
            self::openActors('A', 'B');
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
        $this->campaign(1);
        $now = time();
        $this->click(10, 1, $now - 3600);
        $this->click(11, 1, $now - 600);
        $this->convert(11, '5.00', 'sale');
        $this->work();
    }

    /**
     * The statements an actor stops before: every write and locking read of
     * a model, an export or a credit, the engine's read of the models it
     * computes (a plain read, which is where it decides), and COMMIT.
     */
    private static function stops(string $statement): bool
    {
        if ($statement === 'COMMIT') {
            return true;
        }
        if (preg_match('/202_attribution_(models|exports|credits)\b/', $statement) !== 1) {
            return false;
        }

        return !Connection::isPlainRead($statement) || str_contains($statement, 'AND status = ? ORDER BY model_id');
    }

    private const WORLD = ['202_attribution_models', '202_attribution_credits', '202_attribution_exports', '202_attribution_rollup'];

    /**
     * The default D and two more active models X and Y, all computed, and
     * what $more adds: built once, kept beside the tables, and put back
     * before every schedule.
     *
     * @param null|callable(array<string, int>): array<string, int> $more
     * @return callable(): array<string, int>
     */
    private function world(?callable $more = null): callable
    {
        // A schedule that broke a rule left its actors where they stood, transactions open.
        self::restActors();
        foreach ([...self::WORLD, '202_attribution_audit'] as $table) {
            self::fixture('DELETE FROM ' . $table);
        }
        DefaultModel::ensureFor($this->conn, 1);
        $ids = ['D' => $this->defaultModelId(), 'X' => $this->addModel('X', ModelType::LINEAR), 'Y' => $this->addModel('Y', ModelType::FIRST_TOUCH)];
        self::fixture('UPDATE 202_attribution_models SET recompute_requested_at = ' . time() . ', recompute_cursor = 0');
        $this->work();
        if ($more !== null) {
            $ids = $more($ids);
        }
        foreach (self::WORLD as $table) {
            self::fixture('DROP TABLE IF EXISTS seqc_kept_' . $table);
            self::fixture('CREATE TABLE seqc_kept_' . $table . ' AS SELECT * FROM ' . $table);
        }

        return function () use ($ids): array {
            self::restActors();
            foreach (self::WORLD as $table) {
                self::fixture('DELETE FROM ' . $table);
                self::fixture('INSERT INTO ' . $table . ' SELECT * FROM seqc_kept_' . $table);
            }
            $this->seen = [];
            $this->committedHolds([]);

            return $ids;
        };
    }

    protected function tearDown(): void
    {
        foreach (self::WORLD as $table) {
            self::$db?->query('DROP TABLE IF EXISTS seqc_kept_' . $table);
        }
    }

    /** @param list<string> $trace */
    private function committedHolds(array $trace): void
    {
        $defaults = 0;
        $models = [];
        $rows = self::all('SELECT m.model_id, m.status, m.is_default,
                (SELECT COUNT(*) FROM 202_attribution_credits c WHERE c.model_id = m.model_id) AS credits
            FROM 202_attribution_models m WHERE m.user_id = 1');
        foreach ($rows as $row) {
            $id = (int) $row['model_id'];
            $status = ModelStatus::tryFrom((string) $row['status']);
            self::assertNotNull($status, "model $id holds a status that is not one");
            $was = isset($this->seen['model'][$id]) ? ModelStatus::from($this->seen['model'][$id]) : $status;
            self::assertTrue($was === $status || $was->canMoveTo($status), "model $id went {$was->value} -> {$status->value}");
            $models[$id] = $status->value;
            if ((int) $row['is_default'] === 1) {
                $defaults++;
                self::assertContains($status, [ModelStatus::Active, ModelStatus::Invalid], "the default model $id is {$status->value}");
            }
            if (!$status->computes()) {
                self::assertSame(0, (int) $row['credits'], "model $id is {$status->value} and has credits");
            }
        }
        self::assertSame(1, $defaults, 'the account has exactly one default model');
        $this->seen['model'] = $models;

        $exports = [];
        foreach (self::all('SELECT export_id, status FROM 202_attribution_exports') as $row) {
            $id = (int) $row['export_id'];
            $status = ExportStatus::tryFrom((string) $row['status']);
            self::assertNotNull($status, "export $id holds a status that is not one");
            $was = isset($this->seen['export'][$id]) ? ExportStatus::from($this->seen['export'][$id]) : $status;
            self::assertTrue($was === $status || $was->canMoveTo($status), "export $id went {$was->value} -> {$status->value}");
            $exports[$id] = $status->value;
        }
        $this->seen['export'] = $exports;
    }

    private static function api(string $actor): AttributionController
    {
        return new AttributionController(self::actor($actor), 1);
    }

    private static function store(string $actor): ExportStore
    {
        return new ExportStore(new Connection(self::actor($actor)));
    }

    /**
     * @param array<string, callable(array<string, int>): mixed> $actors
     * @param callable(array<string, int>, array<string, array{0: string, 1: mixed}>): void $check
     * @return array{schedules: int, waits: int, standoffs: int, longest: int}
     */
    private function explore(string $rule, callable $fresh, array $actors, callable $check): array
    {
        $seen = StatementSchedules::explore(
            $rule,
            $fresh,
            $actors,
            function (array $ids, array $ended, array $trace) use ($check): void {
                $this->committedHolds($trace);
                foreach ($ended as $who => [$how, $what]) {
                    // A request is answered, refused by name, or refused its lock: never anything else.
                    if ($how === 'threw' && !$what instanceof HttpException && !Connection::isRetryableLockError($what)) {
                        self::fail("$who threw " . $what::class . ': ' . $what->getMessage());
                    }
                }
                $check($ids, $ended);
            },
            function (array $ids, array $trace): void {
                $this->committedHolds($trace);
            },
            self::stops(...),
            6000
        );

        return $seen;
    }

    private static function status(int $model): ?string
    {
        $status = self::scalar("SELECT status FROM 202_attribution_models WHERE model_id = $model");

        return $status === null ? null : (string) $status;
    }

    private static function defaultId(): int
    {
        return (int) self::scalar('SELECT model_id FROM 202_attribution_models WHERE user_id = 1 AND is_default = 1');
    }

    /** @return callable(array<string, int>): array<string, int> a job of model X, due at 1000, in $status */
    private function withJob(string $status = 'pending'): callable
    {
        return function (array $ids) use ($status): array {
            $ids['job'] = (new ExportStore($this->conn))->insert(1, $ids['X'], null, 'campaign', 0, 10, null, null, 1000);
            if ($status === 'running') {
                self::fixture("UPDATE 202_attribution_exports SET status = 'running', attempts = 1, started_at = 1500 WHERE export_id = {$ids['job']}");
            }

            return $ids;
        };
    }

    /** SEQC-M04: only an active model has credits. */
    public function testAModelSwitchedOffWhileTheWorkerCreditsAConversionKeepsNoCredits(): void
    {
        $recompute = static function (array $ids): array {
            // X was edited: the worker's next run computes its credits again.
            self::fixture('UPDATE 202_attribution_models SET recompute_requested_at = ' . time() . ", recompute_cursor = 0 WHERE model_id = {$ids['X']}");

            return $ids;
        };
        $this->explore(
            'a model switched off while the worker credits a conversion has no credits',
            $this->world($recompute),
            [
                'worker' => static fn (array $ids) => (new AttributionWorker(new Connection(self::actor('A'))))->run(30, 200),
                'off' => static fn (array $ids): array => self::api('B')->updateModel($ids['X'], ['status' => 'inactive']),
            ],
            static function (array $ids, array $ended): void {
                self::assertSame('returned', $ended['off'][0]);
                self::assertSame('inactive', self::status($ids['X']));
            }
        );
    }

    /** SEQC-M04 again, for a deleted model: its credits go with it. */
    public function testAModelDeletedWhileTheWorkerCreditsAConversionLeavesNoCredits(): void
    {
        $recompute = static function (array $ids): array {
            self::fixture('UPDATE 202_attribution_models SET recompute_requested_at = ' . time() . ", recompute_cursor = 0 WHERE model_id = {$ids['Y']}");

            return $ids;
        };
        $this->explore(
            'a model deleted while the worker credits a conversion leaves no credits behind',
            $this->world($recompute),
            [
                'worker' => static fn (array $ids) => (new AttributionWorker(new Connection(self::actor('A'))))->run(30, 200),
                'delete' => static fn (array $ids) => self::api('B')->deleteModel($ids['X']),
            ],
            static function (array $ids, array $ended): void {
                self::assertSame('returned', $ended['delete'][0]);
                self::assertSame(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_credits WHERE model_id = {$ids['X']}"), 'credits name a model that was deleted');
            }
        );
    }

    /** SEQC-E07: an export names a model that exists. */
    public function testAnExportQueuedWhileItsModelIsDeletedIsNotLeftNamingIt(): void
    {
        $this->explore(
            'an export queued while its model is deleted is refused or deleted with it',
            $this->world(),
            [
                'queue' => static fn (array $ids): array => self::api('A')->createExport(['model_id' => $ids['X'], 'period' => 'today']),
                'delete' => static fn (array $ids) => self::api('B')->deleteModel($ids['X']),
            ],
            static function (array $ids, array $ended): void {
                $left = (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_exports e LEFT JOIN 202_attribution_models m ON m.model_id = e.model_id WHERE m.model_id IS NULL');
                self::assertSame(0, $left, 'an export names a model that is gone');
            }
        );
    }

    /** SEQC-M11: a name taken is answered as a conflict, never as a server failure. */
    public function testTwoModelsCreatedWithOneNameAreOneModelAndOneConflict(): void
    {
        $create = static fn (string $who): callable => static fn (array $ids): array => self::api($who)->createModel(['model_name' => 'Same name', 'model_type' => 'linear']);
        $this->explore(
            'two models created with one name are one model and one conflict',
            $this->world(),
            ['A' => $create('A'), 'B' => $create('B')],
            static function (array $ids, array $ended): void {
                self::assertSame(1, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_models WHERE model_slug = 'same-name'"));
            }
        );
    }

    /** SEQC-E08: a run that lost its job to a reclaim does not end the run that took it. */
    public function testARunThatLostItsJobDoesNotEndTheRunThatTookIt(): void
    {
        $this->explore(
            'a run that lost its job to a reclaim is told so, and the run that took it ends it',
            $this->world($this->withJob('running')),
            [
                'A' => static function (array $ids): array {
                    $store = self::store('A');

                    return ['ended' => $store->fail($ids['job'], 'the webhook said 400', 400, 9000)];
                },
                'B' => static function (array $ids): array {
                    $store = self::store('B');
                    $reclaimed = $store->reclaimStale(9000, 600, 3);
                    $claimed = $store->claim($ids['job'], 9000);

                    return ['reclaimed' => $reclaimed, 'claimed' => $claimed, 'ended' => $claimed && $store->complete($ids['job'], null, 9100)];
                },
            ],
            static function (array $ids, array $ended): void {
                [$a, $b] = [$ended['A'][1], $ended['B'][1]];
                self::assertSame($b['claimed'], $b['ended'], 'B took the job and its end did not land');
                self::assertSame(!$b['claimed'], $a['ended'], 'A ended a job it no longer held');
            }
        );
    }
}
