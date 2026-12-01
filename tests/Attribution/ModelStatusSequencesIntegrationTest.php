<?php

declare(strict_types=1);

namespace Tests\Attribution;

use Api\V3\Controllers\AttributionController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\DefaultModel;
use Prosper202\Attribution\DefaultModelNotComputed;
use Prosper202\Attribution\ExportStore;
use Prosper202\Attribution\InvalidModelConfig;
use Prosper202\Attribution\ModelRepository;
use Prosper202\Attribution\ModelStatus;
use Prosper202\Database\Connection;
use Random\Randomizer;
use Tests\Attribution\Support\AttributionDatabase;
use Tests\Support\Property;
use Tests\Support\SteppedActors;

/**
 * Sequences of everything that moves an attribution model, through the API's
 * controller and the engine's ModelRepository on a real database, with a
 * statement refused or the connection ended part way. After every operation
 * (documentation/invariants/seq-c-attribution.md, SEQC-M*):
 *
 * - every stored status is a ModelStatus, and a status that changed took a
 *   move ModelStatus::next() lists;
 * - the account has exactly one default model, and it is active or invalid;
 * - only an active model has credits or report rollup rows;
 * - a model has a reason exactly while it is invalid;
 * - an active model the API wrote has a definition the engine can read;
 * - an operation that threw changed nothing, and one that returned stored
 *   what it was asked (CLAUDE.md #13);
 * - a report with no model named is refused exactly while the default is
 *   not computed;
 * - an export names a model that exists, and a model with a running export
 *   is not deleted.
 *
 * @group integration
 */
final class ModelStatusSequencesIntegrationTest extends TestCase
{
    use AttributionDatabase {
        setUpBeforeClass as private openDatabase;
        tearDownAfterClass as private closeDatabase;
        setUp as private resetDatabase;
    }
    use SteppedActors;

    private const MISSING = 900000;
    /** How many operations answered that their write was committed and the request then failed. */
    private int $committedThenFailed = 0;
    private const TYPES = ['last_touch', 'first_touch', 'linear'];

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
        // One sale, so a computed model has credits to keep or lose.
        $this->campaign(1);
        $now = time();
        $this->click(10, 1, $now - 3600);
        $this->click(11, 1, $now - 600);
        $this->convert(11, '5.00', 'sale');
        $this->work();
    }

    /** @return \ArrayObject<string, mixed> what the test knows that no row says: which definitions it broke */
    private function freshWorld(): \ArrayObject
    {
        self::restActors();
        foreach (['202_attribution_credits', '202_attribution_exports', '202_attribution_rollup', '202_attribution_audit', '202_attribution_models'] as $table) {
            self::fixture('DELETE FROM ' . $table);
        }
        self::fixture('UPDATE 202_aff_campaigns SET attribution_model_id = NULL');
        DefaultModel::ensureFor($this->conn, 1);
        // The seed is for an account with no conversions yet; this one has its sale, as a model the API creates would find it.
        self::fixture('UPDATE 202_attribution_models SET recompute_requested_at = ' . time() . ', recompute_cursor = 0');
        $this->work();

        return new \ArrayObject(['broken' => []]);
    }

    /** @return array<int, array{status: string, reason: ?string, default: bool, type: string, config: string, lookback: int, name: string, credits: int, rollup: int}> */
    private static function models(): array
    {
        $out = [];
        $rows = self::all('SELECT m.*, (SELECT COUNT(*) FROM 202_attribution_credits c WHERE c.model_id = m.model_id) AS credits,
                (SELECT COUNT(*) FROM 202_attribution_rollup r WHERE r.model_id = m.model_id AND r.part IN (1, 4)) AS rollup
            FROM 202_attribution_models m WHERE m.user_id = 1 ORDER BY m.model_id');
        foreach ($rows as $row) {
            $out[(int) $row['model_id']] = [
                'status' => (string) $row['status'],
                'reason' => $row['status_reason'],
                'default' => $row['is_default'] !== null && (int) $row['is_default'] === 1,
                'type' => (string) $row['model_type'],
                'config' => (string) $row['weighting_config'],
                'lookback' => (int) $row['lookback_days'],
                'name' => (string) $row['model_name'],
                'credits' => (int) $row['credits'],
                'rollup' => (int) $row['rollup'],
            ];
        }

        return $out;
    }

    /** @return array<int, array{model: int, status: string}> */
    private static function exports(): array
    {
        $out = [];
        foreach (self::all('SELECT export_id, model_id, status FROM 202_attribution_exports ORDER BY export_id') as $row) {
            $out[(int) $row['export_id']] = ['model' => (int) $row['model_id'], 'status' => (string) $row['status']];
        }

        return $out;
    }

    /** @return array<int|string, mixed> */
    private static function operation(Randomizer $r): array
    {
        $ref = $r->getInt(0, 5);
        $op = match ($r->getInt(0, 19)) {
            0, 1, 2 => ['create', $r->getInt(0, 3), ['active', 'active', 'inactive', 'invalid', 'paused'][$r->getInt(0, 4)], $r->getInt(0, 2) === 0],
            3, 4, 5, 6, 7, 8 => ['update', $ref, self::changes($r)],
            9, 10 => ['delete', $ref],
            11, 12 => ['break', $ref],
            13 => ['engine'],
            14 => ['markInvalid', $ref, $r->getInt(0, 1) === 1],
            15, 16 => ['work'],
            17 => ['report'],
            18 => ['queueExport', $ref],
            19 => ['claimExport'],
        };
        if (in_array($op[0], ['create', 'update', 'delete', 'engine', 'markInvalid'], true) && $r->getInt(0, 3) === 0) {
            $op['fail'] = [$r->getInt(1, 12), ['refused', 'gone'][$r->getInt(0, 1)]];
        }

        return $op;
    }

    /** @return array<string, mixed> */
    private static function changes(Randomizer $r): array
    {
        $changes = [];
        if ($r->getInt(0, 1) === 1) {
            $changes['status'] = ['active', 'inactive', 'inactive', 'invalid', 'paused'][$r->getInt(0, 4)];
        }
        if ($r->getInt(0, 2) === 0) {
            $changes['is_default'] = $r->getInt(0, 3) !== 0;
        }
        if ($r->getInt(0, 3) === 0) {
            $changes['model_type'] = self::TYPES[$r->getInt(0, 2)];
        }

        return $changes;
    }

    public function testEveryRuleHoldsAfterEveryOperationOfASequence(): void
    {
        Property::forAllSequences(
            'an attribution model moves only as ModelStatus says, with one computed-or-refused default and no credits off an active model',
            fn (): \ArrayObject => $this->freshWorld(),
            static fn (Randomizer $r, int $i): array => self::operation($r),
            function (\ArrayObject $world, array $op): void {
                $this->apply($world, $op);
            },
            150,
            14
        );
    }

    /**
     * A second model beside the seeded default, both computed, and then
     * model $subject (0 the default, 1 the other) forced into $status.
     *
     * @return \ArrayObject<string, mixed>
     */
    private function worldWith(int $subject, string $status, bool $broken): \ArrayObject
    {
        $world = $this->freshWorld();
        $this->addModel('Other', \Prosper202\Attribution\ModelType::LINEAR);
        $this->work();
        $id = array_keys(self::models())[$subject];
        if ($status !== 'active') {
            self::fixture("UPDATE 202_attribution_models SET status = '$status', status_reason = " . ($status === 'invalid' ? "'forced'" : 'NULL') . " WHERE model_id = $id");
            self::fixture("DELETE FROM 202_attribution_credits WHERE model_id = $id");
            self::fixture("DELETE FROM 202_attribution_rollup WHERE model_id = $id");
        }
        if ($broken) {
            self::fixture("UPDATE 202_attribution_models SET weighting_config = '{\"half_life\": 3}' WHERE model_id = $id");
            $world['broken'] = [$id => true];
        }

        return $world;
    }

    /** @return list<array<int|string, mixed>> every operation on model $subject, legal or not */
    private static function everyOperationOn(int $subject): array
    {
        $ops = [['delete', $subject], ['markInvalid', $subject, true], ['markInvalid', $subject, false], ['engine'], ['report'], ['work']];
        foreach ([null, 'active', 'inactive', 'invalid', 'paused'] as $status) {
            foreach ([null, true, false] as $default) {
                foreach ([null, 'first_touch'] as $type) {
                    $ops[] = ['update', $subject, array_filter(['status' => $status, 'is_default' => $default, 'model_type' => $type], static fn ($v): bool => $v !== null)];
                }
            }
        }

        return $ops;
    }

    public function testEveryOperationFromEveryStateAModelCanBeIn(): void
    {
        $pairs = [];
        // The default is never inactive (SEQC-M03), so that state is not one to start from.
        foreach ([[0, 'active'], [0, 'invalid'], [1, 'active'], [1, 'inactive'], [1, 'invalid']] as [$subject, $status]) {
            foreach ([false, true] as $broken) {
                foreach (self::everyOperationOn($subject) as $op) {
                    $pairs[] = [$subject, $status, $broken, $op];
                }
            }
        }

        $checked = Property::exhaust(
            'every operation on a model in every state it can be in leaves every rule standing',
            $pairs,
            function (array $pair): void {
                [$subject, $status, $broken, $op] = $pair;
                $this->apply($this->worldWith($subject, $status, $broken), $op);
            }
        );

        self::assertSame(5 * 2 * 36, $checked);
    }

    /**
     * A write that fails at each of its statements in turn, refused or with
     * the connection ended: what apply() asserts is that an answer other
     * than "committed, then failed" left nothing written (CLAUDE.md #13).
     */
    public function testAWriteThatFailsAtAnyOfItsStatementsIsAllOrNothing(): void
    {
        $writes = [
            ['create', 2, 'active', true],
            ['create', 2, 'inactive', false],
            ['update', 1, ['is_default' => true]],
            ['update', 1, ['status' => 'inactive']],
            ['update', 1, ['model_type' => 'first_touch']],
            ['delete', 1],
            ['engine'],
            ['markInvalid', 1, true],
        ];
        $cases = [];
        foreach ($writes as $op) {
            foreach (['refused', 'gone'] as $how) {
                for ($nth = 1; $nth <= 12; $nth++) {
                    $cases[] = $op + ['fail' => [$nth, $how]];
                }
            }
        }
        $this->committedThenFailed = 0;

        $checked = Property::exhaust(
            'a write that fails at any statement is answered as failed only when nothing was written',
            $cases,
            function (array $op): void {
                $this->apply($this->worldWith(1, 'active', $op[0] === 'engine'), $op);
            }
        );

        self::assertSame(8 * 2 * 12, $checked);
        // The positions reach past the commit: the read after it failed for a create and for each update, both ways.
        self::assertGreaterThanOrEqual(10, $this->committedThenFailed);
    }

    /** The column is an ENUM, so the one stored value no case names is '' (what a non-strict write of anything else leaves). */
    public function testAStatusNoCaseNamesIsMovedByNothingAndComputesNothing(): void
    {
        foreach ([0, 1] as $subject) {
            $this->worldWith($subject, 'active', false);
            $id = array_keys(self::models())[$subject];
            self::fixture("UPDATE 202_attribution_models SET status = '' WHERE model_id = $id");
            $before = self::models();
            self::assertSame('', $before[$id]['status']);
            $a = self::actor('A');
            $conn = new Connection($a);
            $repo = new ModelRepository($conn);

            foreach ([['status' => 'active'], ['status' => 'inactive'], ['model_type' => 'linear'], ['is_default' => true]] as $changes) {
                try {
                    (new AttributionController($a, 1))->updateModel($id, $changes);
                    self::fail('an update was written over a status that is not one');
                } catch (\Prosper202\Lifecycle\UnknownState $e) {
                    self::assertStringContainsString('attribution model ' . $id, $e->getMessage());
                }
                self::assertSame($before, self::models());
            }
            self::assertFalse($conn->transaction(static fn (): bool => $repo->markInvalid(1, $id, 'x')));
            self::assertNotContains($id, array_map(static fn ($m): int => $m->id, $repo->activeModels(1)), 'it is not computed');
            self::assertSame($before, self::models());
            if ($subject === 0) {
                try {
                    $repo->defaultThatComputes(1);
                    self::fail('a report was handed a default whose status is not one');
                } catch (DefaultModelNotComputed) {
                }
            } else {
                (new AttributionController($a, 1))->deleteModel($id);
                self::assertArrayNotHasKey($id, self::models(), 'it can still be deleted');
            }
        }
    }

    /**
     * @param \ArrayObject<string, mixed> $world
     * @param array<int|string, mixed> $op
     */
    private function apply(\ArrayObject $world, array $op): void
    {
        $before = self::models();
        $exportsBefore = self::exports();
        $ids = array_keys($before);
        // A reference is a model that exists, in turn; 5 is one that does not.
        $id = isset($op[1]) && is_int($op[1]) && $op[0] !== 'create' ? ($op[1] === 5 ? self::MISSING : $ids[$op[1] % count($ids)]) : 0;
        $was = $before[$id] ?? null;
        $broken = $world['broken'];

        $a = self::actor('A');
        $api = new AttributionController($a, 1);
        $conn = new Connection($a);
        $repo = new ModelRepository($conn);
        $failing = isset($op['fail']);
        if ($failing) {
            $a->failAt($op['fail'][0], $op['fail'][1], self::$killer);
        }
        $threw = null;
        $answer = null;
        try {
            $answer = match ($op[0]) {
                'create' => $api->createModel(['model_name' => 'Model ' . $op[1], 'model_type' => 'linear', 'status' => $op[2], 'is_default' => $op[3]]),
                'update' => $api->updateModel($id, $op[2]),
                'delete' => $api->deleteModel($id),
                'break' => $was !== null ? self::fixture("UPDATE 202_attribution_models SET weighting_config = '{\"half_life\": 3}' WHERE model_id = $id") : null,
                'engine' => $conn->transaction(static fn (): array => array_map(static fn ($m): int => $m->id, $repo->activeModels(1))),
                'markInvalid' => $conn->transaction(static fn (): bool => $repo->markInvalid(1, $id, 'said by the test', $op[2] ? $repo->row(1, $id) : null)),
                'work' => $this->work(),
                'report' => $api->breakdown(['group_by' => 'campaign']),
                // The store takes any id (the controller asks first); the sequence queues for models that exist.
                'queueExport' => $was !== null ? (new ExportStore($conn))->insert(1, $id, null, 'campaign', 0, 10, null, null, 1000) : null,
                'claimExport' => array_map(static fn (int $e): bool => (new ExportStore($conn))->claim($e, 2000) !== null, array_keys($exportsBefore)),
            };
        } catch (\Throwable $e) {
            $threw = $e;
        } finally {
            self::restActors();
        }
        if ($op[0] === 'break' && $was !== null) {
            $broken[$id] = true;
        }

        $after = self::models();
        $exports = self::exports();
        $said = $threw === null ? 'returned' : 'threw ' . $threw::class . ': ' . $threw->getMessage();

        // The answer and what is stored (CLAUDE.md #13).
        $this->committedThenFailed += $threw instanceof WriteCommittedException ? 1 : 0;
        if ($threw !== null && !$threw instanceof WriteCommittedException && !in_array($op[0], ['work', 'break'], true)) {
            self::assertSame($before, $after, "it $said, and the models are not as they were");
            self::assertSame($exportsBefore, $exports, "it $said, and the exports are not as they were");
        }
        if ($threw !== null && !$failing && !$threw instanceof \Api\V3\HttpException) {
            self::fail("nothing was made to fail, and it $said");
        }

        switch ($op[0]) {
            case 'create':
                $refusal = match (true) {
                    !in_array($op[2], ['active', 'inactive'], true) => ValidationException::class,
                    $op[3] && $op[2] !== 'active' => ValidationException::class,
                    in_array('Model ' . $op[1], array_column($before, 'name'), true) => ConflictException::class,
                    default => null,
                };
                self::assertAnswered($refusal, $threw, $failing, $said);
                if ($threw === null || $threw instanceof WriteCommittedException) {
                    $new = array_values(array_diff(array_keys($after), $ids));
                    self::assertCount(1, $new, 'a model was created');
                    self::assertSame([$op[2], $op[3]], [$after[$new[0]]['status'], $after[$new[0]]['default']], 'created as asked');
                    self::assertSame($new[0], (int) ($answer['data']['model_id'] ?? $new[0]));
                    self::assertOthersKept($before, $after, $new[0], $op[3]);
                }
                break;

            case 'update':
                $changes = $op[2];
                $toStatus = $changes['status'] ?? ($was !== null && $was['status'] === 'invalid' ? 'active' : $was['status'] ?? '');
                $toDefault = $changes['is_default'] ?? ($was['default'] ?? false);
                $refusal = match (true) {
                    $changes === [] => ValidationException::class,
                    $was === null => NotFoundException::class,
                    isset($changes['status']) && !in_array($changes['status'], ['active', 'inactive'], true) => ValidationException::class,
                    $was['default'] && !$toDefault => ValidationException::class,
                    $toDefault && $toStatus !== 'active' => ValidationException::class,
                    // A definition that no longer validates is not written back: a new one has to be sent.
                    isset($broken[$id]) && !(isset($changes['model_type']) && $changes['model_type'] !== $was['type']) => ValidationException::class,
                    default => null,
                };
                self::assertAnswered($refusal, $threw, $failing, $said);
                if ($threw === null || $threw instanceof WriteCommittedException) {
                    self::assertSame([$toStatus, $toDefault], [$after[$id]['status'], $after[$id]['default']], 'updated as asked');
                    self::assertSame($changes['model_type'] ?? $was['type'], $after[$id]['type']);
                    self::assertSame($toStatus, $answer['data']['status'] ?? $toStatus, 'the answer is the stored row');
                    self::assertOthersKept($before, $after, $id, $toDefault);
                    unset($broken[$id]);
                }
                break;

            case 'delete':
                $running = array_filter($exportsBefore, static fn (array $e): bool => $e['model'] === $id && $e['status'] === 'running');
                $refusal = match (true) {
                    $was === null => NotFoundException::class,
                    $was['default'] => ConflictException::class,
                    $running !== [] => ConflictException::class,
                    default => null,
                };
                self::assertAnswered($refusal, $threw, $failing, $said);
                if ($threw === null) {
                    self::assertArrayNotHasKey($id, $after, 'deleted');
                    self::assertSame(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_credits WHERE model_id = $id"), 'its credits went with it');
                    self::assertOthersKept($before, $after, $id, false);
                    unset($broken[$id]);
                }
                break;

            case 'engine':
                if ($threw === null) {
                    $computable = array_keys(array_filter($before, static fn (array $m): bool => $m['status'] === 'active'));
                    $computable = array_values(array_filter($computable, static fn (int $m): bool => !isset($broken[$m])));
                    self::assertSame($computable, $answer, 'the engine computes the active models whose definition reads');
                    foreach ($before as $m => $row) {
                        $expected = $row['status'] === 'active' && isset($broken[$m]) ? 'invalid' : $row['status'];
                        self::assertSame($expected, $after[$m]['status'], "model $m after the engine read it");
                    }
                }
                break;

            case 'markInvalid':
                self::assertNull($threw === null || $failing ? null : $threw, "it $said");
                if ($threw === null) {
                    self::assertSame($was !== null && $was['status'] === 'active', $answer, 'marked exactly when it was active');
                    if ($answer) {
                        self::assertSame(['invalid', 'said by the test'], [$after[$id]['status'], $after[$id]['reason']]);
                        self::assertOthersKept($before, $after, $id, false);
                    } else {
                        self::assertSame($before, $after, 'not marked, so nothing changed');
                    }
                }
                break;

            case 'work':
                self::assertNull($threw, "the worker $said");
                foreach ($after as $m => $row) {
                    self::assertSame($row['status'] === 'active', $row['credits'] > 0, "model $m is {$row['status']} with {$row['credits']} credits after the worker ran");
                }
                break;

            case 'report':
                $default = array_values(array_filter($before, static fn (array $m): bool => $m['default']))[0];
                if ($default['status'] === 'active') {
                    self::assertNull($threw, "the default is computed and the report $said");
                } else {
                    self::assertInstanceOf(ConflictException::class, $threw, "the default is {$default['status']} and the report $said");
                    self::assertStringContainsString($default['status'], $threw->getMessage());
                }
                break;
        }
        $world['broken'] = $broken;

        // What holds whatever was done.
        $defaults = 0;
        foreach ($after as $m => $row) {
            $status = ModelStatus::tryFrom($row['status']);
            self::assertNotNull($status, "model $m holds a status that is not one: '{$row['status']}'");
            if (isset($before[$m]) && $before[$m]['status'] !== $row['status']) {
                self::assertTrue(
                    ModelStatus::from($before[$m]['status'])->canMoveTo($status),
                    "model $m went {$before[$m]['status']} -> {$row['status']}, which ModelStatus::next() does not list"
                );
            }
            if ($row['default']) {
                $defaults++;
                self::assertContains($row['status'], ['active', 'invalid'], "the default model $m is {$row['status']}");
            }
            if (!$status->computes()) {
                self::assertSame([0, 0], [$row['credits'], $row['rollup']], "model $m is {$row['status']} and still has credits or rollup rows");
            }
            self::assertSame($status === ModelStatus::Invalid, $row['reason'] !== null, "model $m is {$row['status']} with reason " . var_export($row['reason'], true));
            if ($status === ModelStatus::Active && !isset($broken[$m])) {
                try {
                    ModelRepository::fromRow(['model_id' => $m, 'user_id' => 1, 'model_name' => $row['name'], 'model_slug' => 'x', 'model_type' => $row['type'],
                        'weighting_config' => $row['config'], 'lookback_days' => $row['lookback'], 'status' => $row['status'], 'is_default' => $row['default'] ? 1 : null]);
                } catch (InvalidModelConfig $e) {
                    self::fail("model $m is active with a definition the engine cannot read: " . $e->getMessage());
                }
            }
        }
        self::assertSame(1, $defaults, 'the account has exactly one default model');

        $default = array_keys(array_filter($after, static fn (array $m): bool => $m['default']))[0];
        try {
            $row = (new ModelRepository($this->conn))->defaultThatComputes(1);
            self::assertSame(['active', $default], [$after[$default]['status'], (int) ($row['model_id'] ?? 0)], 'a default handed to a report is the computed one');
        } catch (DefaultModelNotComputed $e) {
            self::assertSame('invalid', $after[$default]['status'], 'a default was refused that is computed');
        }

        foreach ($exports as $e => $export) {
            self::assertArrayHasKey($export['model'], $after, "export $e names model {$export['model']}, which is gone");
        }
    }

    /** $refusal when the request must be refused, and an answer when nothing was made to fail. */
    private static function assertAnswered(?string $refusal, ?\Throwable $threw, bool $failing, string $said): void
    {
        if ($refusal !== null) {
            // The refusal is decided before a write; a statement made to fail first is the other thing it may say.
            if (!$failing || $threw instanceof \Api\V3\HttpException) {
                self::assertInstanceOf($refusal, $threw, "it must be refused, and it $said");
            }
            self::assertNotNull($threw, "it must be refused, and it $said");

            return;
        }
        if (!$failing) {
            self::assertNull($threw, "it is a request the lifecycle allows, and it $said");
        }
    }

    /**
     * Every model but $changed is as it was, except that the old default
     * stops being it when $changed took the default.
     *
     * @param array<int, array<string, mixed>> $before
     * @param array<int, array<string, mixed>> $after
     */
    private static function assertOthersKept(array $before, array $after, int $changed, bool $tookDefault): void
    {
        foreach ($before as $m => $row) {
            if ($m === $changed) {
                continue;
            }
            if ($tookDefault) {
                $row['default'] = false;
            }
            self::assertSame($row, $after[$m] ?? null, "model $m was not the one written");
        }
    }
}
