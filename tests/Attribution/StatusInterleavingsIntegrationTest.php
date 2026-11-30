<?php

declare(strict_types=1);

namespace Tests\Attribution;

use Api\V3\Controllers\AttributionController;
use Api\V3\HttpException;
use PHPUnit\Framework\TestCase;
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
 * Two actors, each a real operation on its own connection, under every
 * order of their statements (Tests\Support\StatementSchedules). An actor stops
 * before each statement that reads or writes a model, an export or a credit,
 * and before its COMMIT.
 *
 * After every step, in what is committed (documentation/invariants/
 * seq-c-attribution.md): every status is one its enum names and changed by
 * a listed move, the account has exactly one default and it is active or
 * invalid, and a model that is not active has no credits. After every
 * schedule, what the scenario says of its two answers.
 *
 * @group integration
 */
final class StatusInterleavingsIntegrationTest extends TestCase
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

    public function testExactlyOneRunnerTakesADueJobAndEndsIt(): void
    {
        $run = static fn (string $who): callable => static function (array $ids) use ($who): array {
            $store = self::store($who);
            if (!$store->claim($ids['job'], 2000)) {
                return ['claimed' => false];
            }
            $store->recordFile($ids['job'], $who . '.csv', 1);

            return ['claimed' => true, 'completed' => $store->complete($ids['job'], null, 2100)];
        };

        $seen = $this->explore(
            'one runner takes a due export job, and its end is the one recorded',
            $this->world($this->withJob()),
            ['A' => $run('A'), 'B' => $run('B')],
            static function (array $ids, array $ended): void {
                $claims = array_filter($ended, static fn (array $e): bool => $e[0] === 'returned' && $e[1]['claimed']);
                self::assertCount(1, $claims, 'exactly one runner took the job');
                $winner = array_key_first($claims);
                self::assertTrue($claims[$winner][1]['completed']);
                $row = self::all("SELECT status, attempts, file_path FROM 202_attribution_exports WHERE export_id = {$ids['job']}")[0];
                self::assertSame(['completed', '1', $winner . '.csv'], [$row['status'], (string) $row['attempts'], $row['file_path']]);
            }
        );
        self::assertGreaterThanOrEqual(6, $seen['schedules']);
    }

    public function testAJobReclaimedFromARunThatLivesIsEndedOnce(): void
    {
        // A holds the job (claimed at 1500); B's run finds it stale, takes it again and completes it.
        $seen = $this->explore(
            'a job reclaimed from a run that still lives is ended exactly once',
            $this->world($this->withJob('running')),
            [
                'A' => static function (array $ids): array {
                    $store = self::store('A');
                    try {
                        $store->recordFile($ids['job'], 'A.csv', 1);
                    } catch (\RuntimeException) {
                        return ['ended' => false];
                    }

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
                $row = self::all("SELECT status, attempts FROM 202_attribution_exports WHERE export_id = {$ids['job']}")[0];
                self::assertSame($b['reclaimed'] === 1, $b['claimed'], 'B takes the job exactly when it reclaimed it');
                self::assertSame($b['claimed'] ? 2 : 1, (int) $row['attempts']);
                // One end lands. Which run's it is, the status cannot say (SEQC-E08): after B's claim the job is `running` for both.
                self::assertSame(1, (int) $a['ended'] + (int) $b['ended'], 'the job was ended exactly once');
                self::assertSame($a['ended'] ? 'failed' : 'completed', $row['status']);
            }
        );
        self::assertGreaterThanOrEqual(10, $seen['schedules']);
    }

    public function testAModelIsNotDeletedUnderAJobARunnerTook(): void
    {
        $seen = $this->explore(
            'a runner takes a job or its model is deleted, never both',
            $this->world($this->withJob()),
            [
                'runner' => static fn (array $ids): bool => self::store('A')->claim($ids['job'], 2000),
                'delete' => static fn (array $ids) => self::api('B')->deleteModel($ids['X']),
            ],
            static function (array $ids, array $ended): void {
                $claimed = $ended['runner'][0] === 'returned' && $ended['runner'][1];
                $deleted = $ended['delete'][0] === 'returned';
                self::assertNotSame($claimed, $deleted, 'the job was taken, or its model deleted');
                self::assertSame($deleted ? null : 'active', self::status($ids['X']));
                self::assertSame($deleted ? 0 : 1, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_exports'));
            }
        );
        self::assertGreaterThan(0, $seen['waits'], 'some schedule has the claim wait for the delete');
    }

    public function testTwoModelsAskedToBeTheDefaultLeaveExactlyOne(): void
    {
        $seen = $this->explore(
            'two models made the default at once leave one default, a model that was asked',
            $this->world(),
            [
                'A' => static fn (array $ids): array => self::api('A')->updateModel($ids['X'], ['is_default' => true]),
                'B' => static fn (array $ids): array => self::api('B')->updateModel($ids['Y'], ['is_default' => true]),
            ],
            static function (array $ids, array $ended): void {
                $default = self::defaultId();
                $answered = array_keys(array_filter($ended, static fn (array $e): bool => $e[0] === 'returned'));
                self::assertNotSame([], $answered, 'at least one of them was answered');
                self::assertContains($default, array_map(static fn (string $who): int => $ids[$who === 'A' ? 'X' : 'Y'], $answered), 'the default is one whose request was answered');
            }
        );
        self::assertGreaterThan(20, $seen['schedules']);
    }

    public function testAModelMadeTheDefaultWhileItIsDeletedIsOneOrTheOther(): void
    {
        $seen = $this->explore(
            'a model is deleted or becomes the default, and the account keeps a default',
            $this->world(),
            [
                'delete' => static fn (array $ids) => self::api('A')->deleteModel($ids['X']),
                'default' => static fn (array $ids): array => self::api('B')->updateModel($ids['X'], ['is_default' => true]),
            ],
            static function (array $ids, array $ended): void {
                $deleted = $ended['delete'][0] === 'returned';
                $isDefault = $ended['default'][0] === 'returned';
                self::assertNotSame($deleted, $isDefault, 'deleted, or the default');
                self::assertSame($deleted ? null : 'active', self::status($ids['X']));
                self::assertSame($deleted ? $ids['D'] : $ids['X'], self::defaultId());
            }
        );
        self::assertGreaterThan(0, $seen['waits']);
    }

    public function testTheOldDefaultIsDeletedOnlyOnceAnotherModelIsIt(): void
    {
        $seen = $this->explore(
            'the default is deleted only after another model has become the default',
            $this->world(),
            [
                'delete' => static fn (array $ids) => self::api('A')->deleteModel($ids['D']),
                'default' => static fn (array $ids): array => self::api('B')->updateModel($ids['Y'], ['is_default' => true]),
            ],
            static function (array $ids, array $ended): void {
                self::assertSame('returned', $ended['default'][0], 'nothing refuses Y the default');
                self::assertSame($ids['Y'], self::defaultId());
                self::assertSame($ended['delete'][0] === 'returned' ? null : 'active', self::status($ids['D']));
            }
        );
        self::assertGreaterThan(0, $seen['waits']);
    }

    public function testADefinitionRepairedWhileTheEngineMarksItInvalidEndsActive(): void
    {
        $broken = static function (array $ids): array {
            self::fixture("UPDATE 202_attribution_models SET weighting_config = '{\"half_life\": 3}' WHERE model_id = {$ids['X']}");

            return $ids;
        };
        $seen = $this->explore(
            'an edit that stores a definition that reads leaves the model active, whenever the engine read the old one',
            $this->world($broken),
            [
                'engine' => static function (array $ids): array {
                    $conn = new Connection(self::actor('A'));

                    return $conn->transaction(static fn (): array => array_map(static fn ($m): int => $m->id, (new ModelRepository($conn))->activeModels(1)));
                },
                'edit' => static fn (array $ids): array => self::api('B')->updateModel($ids['X'], ['model_type' => 'first_touch']),
            ],
            static function (array $ids, array $ended): void {
                self::assertSame('returned', $ended['edit'][0], 'the edit is answered');
                $row = self::all("SELECT status, model_type, status_reason FROM 202_attribution_models WHERE model_id = {$ids['X']}")[0];
                self::assertSame(['active', 'first_touch', null], [$row['status'], $row['model_type'], $row['status_reason']]);
            }
        );
        self::assertGreaterThan(0, $seen['waits']);
    }

    public function testTwoStatusChangesOfOneModelAreOneAfterTheOther(): void
    {
        $seen = $this->explore(
            'a model switched off and edited at once ends as the later request left it, with credits only if active',
            $this->world(),
            [
                'off' => static fn (array $ids): array => self::api('A')->updateModel($ids['X'], ['status' => 'inactive']),
                'edit' => static fn (array $ids): array => self::api('B')->updateModel($ids['X'], ['model_type' => 'first_touch']),
            ],
            static function (array $ids, array $ended): void {
                self::assertSame(['returned', 'returned'], [$ended['off'][0], $ended['edit'][0]], 'a wait ends when the other commits');
                $row = self::all("SELECT status, model_type FROM 202_attribution_models WHERE model_id = {$ids['X']}")[0];
                // The edit sends no status, so it keeps the one it read: both orders end inactive, retyped.
                self::assertSame(['inactive', 'first_touch'], [$row['status'], $row['model_type']]);
            }
        );
        self::assertGreaterThan(0, $seen['waits']);
    }
}
