<?php

declare(strict_types=1);

namespace Tests\Attribution;

use Api\V3\Controllers\AttributionController;
use Api\V3\HttpException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionWorker;
use Prosper202\Attribution\DefaultModel;
use Prosper202\Attribution\ExportClaim;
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
     * @param null|callable(string): bool $stops the statements an actor stops before; null is stops()
     * @return array{schedules: int, waits: int, standoffs: int, longest: int}
     */
    private function explore(string $rule, callable $fresh, array $actors, callable $check, ?callable $stops = null): array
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
            $stops ?? self::stops(...),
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
            $claim = $store->claim($ids['job'], 2000);
            if ($claim === null) {
                return ['claimed' => false];
            }
            $store->recordFile($claim, $who . '.csv', 1);

            return ['claimed' => true, 'completed' => $store->complete($claim, null, 2100)];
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

    /** SEQC-E05: a run that lost its job writes nothing, and the run that took it ends it. */
    public function testAJobReclaimedFromARunThatLivesIsEndedOnceByTheRunThatHoldsIt(): void
    {
        // A holds the job (claimed at 1500, its first attempt); B's run finds it stale, takes it again and completes it.
        $seen = $this->explore(
            'a job reclaimed from a run that still lives is ended exactly once, by the run that holds it',
            $this->world($this->withJob('running')),
            [
                'A' => static function (array $ids): array {
                    $store = self::store('A');
                    $claim = new ExportClaim($ids['job'], 1, 1500);
                    try {
                        $store->recordFile($claim, 'A.csv', 1);
                    } catch (\RuntimeException) {
                        return ['ended' => false];
                    }

                    return ['ended' => $store->fail($claim, 'the webhook said 400', 400, 9000)];
                },
                'B' => static function (array $ids): array {
                    $store = self::store('B');
                    $reclaimed = $store->reclaimStale(9000, 600, 3);
                    $claim = $store->claim($ids['job'], 9000);

                    return ['reclaimed' => $reclaimed, 'claimed' => $claim !== null, 'attempt' => $claim?->attempt, 'ended' => $claim !== null && $store->complete($claim, null, 9100)];
                },
            ],
            static function (array $ids, array $ended): void {
                [$a, $b] = [$ended['A'][1], $ended['B'][1]];
                $row = self::all("SELECT status, attempts, file_path FROM 202_attribution_exports WHERE export_id = {$ids['job']}")[0];
                self::assertSame($b['reclaimed'] === 1, $b['claimed'], 'B takes the job exactly when it reclaimed it');
                self::assertSame($b['claimed'] ? 2 : 1, (int) $row['attempts']);
                self::assertSame($b['claimed'] ? 2 : null, $b['attempt'], 'the claim names the attempt it counted');
                self::assertSame(1, (int) $a['ended'] + (int) $b['ended'], 'the job was ended exactly once');
                self::assertSame($b['claimed'], $b['ended'], 'B took the job and its end did not land');
                self::assertSame(!$b['claimed'], $a['ended'], 'A ended a job it no longer held');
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
                'runner' => static fn (array $ids): bool => self::store('A')->claim($ids['job'], 2000) !== null,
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

    /** The worker's next run credits model $model's conversions again, as an edit of it asks. */
    private static function recompute(string $model): callable
    {
        return static function (array $ids) use ($model): array {
            self::fixture('UPDATE 202_attribution_models SET recompute_requested_at = ' . time() . ", recompute_cursor = 0 WHERE model_id = {$ids[$model]}");

            return $ids;
        };
    }

    private static function worker(): callable
    {
        return static fn (array $ids) => (new AttributionWorker(new Connection(self::actor('A'))))->run(30, 200);
    }

    /** SEQC-M04: a model switched off while the worker credits a conversion keeps no credits. */
    public function testAModelSwitchedOffWhileTheWorkerCreditsAConversionKeepsNoCredits(): void
    {
        $seen = $this->explore(
            'a model switched off while the worker credits a conversion has no credits',
            $this->world(self::recompute('X')),
            [
                'worker' => self::worker(),
                'off' => static fn (array $ids): array => self::api('B')->updateModel($ids['X'], ['status' => 'inactive']),
            ],
            static function (array $ids, array $ended): void {
                self::assertSame(['returned', 'returned'], [$ended['worker'][0], $ended['off'][0]], 'neither is refused its lock');
                self::assertSame('inactive', self::status($ids['X']));
            }
        );
        self::assertGreaterThan(0, $seen['waits'], 'some schedule has the edit wait for the credits');
    }

    /** SEQC-M04, for a deleted model: its credits go with it. */
    public function testAModelDeletedWhileTheWorkerCreditsAConversionLeavesNoCredits(): void
    {
        $seen = $this->explore(
            'a model deleted while the worker credits a conversion leaves no credits behind',
            $this->world(self::recompute('Y')),
            [
                'worker' => self::worker(),
                'delete' => static fn (array $ids) => self::api('B')->deleteModel($ids['X']),
            ],
            static function (array $ids, array $ended): void {
                self::assertSame(['returned', 'returned'], [$ended['worker'][0], $ended['delete'][0]], 'neither is refused its lock');
                self::assertSame(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_credits WHERE model_id = {$ids['X']}"), 'credits name a model that was deleted');
            }
        );
        self::assertGreaterThan(0, $seen['waits']);
    }

    /**
     * The worker's locks and an update that makes another model the default
     * (it locks that model, then the old default): the worker locks the
     * default last, so neither waits for the other in a circle.
     */
    public function testAModelMadeTheDefaultWhileTheWorkerCreditsAConversionWaitsInNoCircle(): void
    {
        $seen = $this->explore(
            'a model made the default while the worker credits a conversion: both answered, one default',
            $this->world(self::recompute('Y')),
            [
                'worker' => self::worker(),
                'default' => static fn (array $ids): array => self::api('B')->updateModel($ids['Y'], ['is_default' => true]),
            ],
            static function (array $ids, array $ended): void {
                self::assertSame(['returned', 'returned'], [$ended['worker'][0], $ended['default'][0]], 'neither is refused its lock');
                self::assertSame($ids['Y'], self::defaultId());
            }
        );
        self::assertGreaterThan(0, $seen['waits']);
    }

    /** SEQC-E04: an export queued while its model is deleted is refused, or deleted with it. */
    public function testAnExportQueuedWhileItsModelIsDeletedIsRefusedOrDeletedWithIt(): void
    {
        $seen = $this->explore(
            'an export queued while its model is deleted is refused or deleted with it',
            $this->world(),
            [
                'queue' => static fn (array $ids): array => self::api('A')->createExport(['model_id' => $ids['X'], 'period' => 'today']),
                'delete' => static fn (array $ids) => self::api('B')->deleteModel($ids['X']),
            ],
            static function (array $ids, array $ended): void {
                self::assertSame('returned', $ended['delete'][0], 'the delete is answered');
                if ($ended['queue'][0] === 'threw') {
                    self::assertInstanceOf(\Api\V3\Exception\ValidationException::class, $ended['queue'][1], 'refused as naming no model');
                    self::assertArrayHasKey('model_id', $ended['queue'][1]->getFieldErrors());
                }
                $left = (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_exports e LEFT JOIN 202_attribution_models m ON m.model_id = e.model_id WHERE m.model_id IS NULL');
                self::assertSame(0, $left, 'an export names a model that is gone');
            }
        );
        self::assertGreaterThan(0, $seen['waits']);
    }

    /** SEQC-E04's lock order: an export comparing with the model that is being made the default waits in no circle. */
    public function testAnExportQueuedWhileItsComparisonIsMadeTheDefaultWaitsInNoCircle(): void
    {
        $this->explore(
            'an export of the default compared with the model being made the default: both answered',
            $this->world(),
            [
                'queue' => static fn (array $ids): array => self::api('A')->createExport(['model_id' => $ids['D'], 'compare_model_id' => $ids['Y'], 'period' => 'today']),
                'default' => static fn (array $ids): array => self::api('B')->updateModel($ids['Y'], ['is_default' => true]),
            ],
            static function (array $ids, array $ended): void {
                self::assertSame(['returned', 'returned'], [$ended['queue'][0], $ended['default'][0]], 'neither is refused its lock');
                self::assertSame(1, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_exports'));
            }
        );
    }

    /** SEQC-M11: one name asked for twice at once is one model and one conflict, never a server failure. */
    public function testTwoModelsCreatedWithOneNameAreOneModelAndOneConflict(): void
    {
        $create = static fn (string $who): callable => static fn (array $ids): array => self::api($who)->createModel(['model_name' => 'Same name', 'model_type' => 'linear']);
        $seen = $this->explore(
            'two models created with one name are one model and one conflict',
            $this->world(),
            ['A' => $create('A'), 'B' => $create('B')],
            static function (array $ids, array $ended): void {
                self::assertSame(1, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_models WHERE model_slug = 'same-name'"));
                self::assertNameTakenOnce($ended);
            }
        );
        self::assertGreaterThan(0, $seen['waits'], 'some schedule has the second insert meet the first one\'s key');
    }

    /** SEQC-M11 for a rename: two models renamed to one name at once. */
    public function testTwoModelsRenamedToOneNameAreOneRenameAndOneConflict(): void
    {
        $rename = static fn (string $who, string $model): callable => static fn (array $ids): array => self::api($who)->updateModel($ids[$model], ['model_name' => 'Same name']);
        $this->explore(
            'two models renamed to one name are one rename and one conflict',
            $this->world(),
            ['A' => $rename('A', 'X'), 'B' => $rename('B', 'Y')],
            static function (array $ids, array $ended): void {
                self::assertSame(1, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_models WHERE model_slug = 'same-name'"));
                self::assertNameTakenOnce($ended);
            }
        );
    }

    /** @param array<string, array{0: string, 1: mixed}> $ended */
    private static function assertNameTakenOnce(array $ended): void
    {
        $refused = array_filter($ended, static fn (array $e): bool => $e[0] === 'threw');
        self::assertCount(1, $refused, 'one of the two is answered');
        $e = array_values($refused)[0][1];
        self::assertInstanceOf(\Api\V3\Exception\ConflictException::class, $e);
        self::assertSame(\Api\V3\ErrorCode::NAME_TAKEN, $e->errorCode());
        self::assertSame(409, $e->getHttpStatus());
    }

    /** SEQC-M13: a campaign linked to a model while it is deleted never names the deleted model. */
    public function testACampaignLinkedToAModelWhileItIsDeletedDoesNotNameIt(): void
    {
        $world = $this->world();
        $unlinked = static function () use ($world): array {
            $ids = $world();
            self::fixture('UPDATE 202_aff_campaigns SET attribution_model_id = NULL WHERE aff_campaign_id = 1');

            return $ids;
        };
        // The link alone (its own UPDATE), and with another field (the base's UPDATE, through writeRow()).
        foreach ([[], ['aff_campaign_name' => 'Renamed']] as $more) {
            $seen = $this->explore(
                'a campaign linked to a model' . ($more === [] ? '' : ' and renamed') . ' while it is deleted is refused, or unlinked with the delete',
                $unlinked,
                [
                    'link' => static fn (array $ids): array => (new \Api\V3\Controllers\CampaignsController(self::actor('A'), 1))->update(1, ['attribution_model_id' => $ids['X']] + $more),
                    'delete' => static fn (array $ids) => self::api('B')->deleteModel($ids['X']),
                ],
                static function (array $ids, array $ended): void {
                    self::assertSame('returned', $ended['delete'][0], 'the delete is answered');
                    if ($ended['link'][0] === 'threw') {
                        self::assertInstanceOf(\Api\V3\Exception\ValidationException::class, $ended['link'][1], 'refused as naming no model');
                        self::assertArrayHasKey('attribution_model_id', $ended['link'][1]->getFieldErrors());
                    }
                    $left = (int) self::scalar('SELECT COUNT(*) FROM 202_aff_campaigns c LEFT JOIN 202_attribution_models m ON m.model_id = c.attribution_model_id
                        WHERE c.attribution_model_id IS NOT NULL AND m.model_id IS NULL');
                    self::assertSame(0, $left, 'a campaign names a model that is gone');
                },
                // Also before the link's read of the model and its writes of the campaign.
                static fn (string $statement): bool => self::stops($statement)
                    || (str_contains($statement, '202_aff_campaigns') && !Connection::isPlainRead($statement))
                    || str_contains($statement, 'FROM 202_attribution_models WHERE user_id = ? AND model_id = ?')
            );
            self::assertGreaterThan(0, $seen['waits']);
        }
    }

    /**
     * SEQC-M14: the report rollup's re-sum of an hour, while a model is
     * switched off or deleted, leaves the model no rollup rows (the rule of
     * SEQC-M04 for the rollup's part of it).
     */
    public function testTheRollupResummedWhileAModelIsSwitchedOffOrDeletedLeavesItNoRows(): void
    {
        $future = time() + 40 * 86400;
        $built = function (array $ids) use ($future): array {
            (new \Prosper202\Attribution\AttributionRollup($this->conn, static fn (): int => $future))->run(60);

            return $ids;
        };
        $world = $this->world($built);
        $dirty = static function () use ($world): array {
            $ids = $world();
            self::fixture('DELETE FROM 202_attribution_rollup_dirty');
            $hour = intdiv(time(), 3600);
            \Prosper202\Report\RollupDirty::hours(new Connection(self::$db), 1, $hour - 3, $hour);

            return $ids;
        };
        $rollup = static fn (array $ids) => (new \Prosper202\Attribution\AttributionRollup(new Connection(self::actor('A')), static fn (): int => $future))->rebuildDirty(1, $future + 60);
        foreach ([
            'switched off' => static fn (array $ids): array => self::api('B')->updateModel($ids['X'], ['status' => 'inactive']),
            'deleted' => static fn (array $ids) => self::api('B')->deleteModel($ids['X']),
            // The lock order: the rollup locks the default last, as the worker does.
            'made the default' => static fn (array $ids): array => self::api('B')->updateModel($ids['Y'], ['is_default' => true]),
        ] as $what => $edit) {
            $seen = $this->explore(
                "the rollup re-summed while a model is $what: both answered, and a model not active has no rows",
                $dirty,
                ['rollup' => $rollup, 'edit' => $edit],
                static function (array $ids, array $ended) use ($what): void {
                    self::assertSame(['returned', 'returned'], [$ended['rollup'][0], $ended['edit'][0]], 'neither is refused its lock');
                    if ($what !== 'made the default') {
                        self::assertSame(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_rollup WHERE model_id = {$ids['X']}"), 'model X is not active and has rollup rows');
                    }
                }
            );
            self::assertGreaterThan(0, $seen['schedules']);
        }
    }
}
