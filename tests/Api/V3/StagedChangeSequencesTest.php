<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Auth;
use Api\V3\Controllers\StagedChangesController;
use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\StagedChangeStatus;
use Random\Randomizer;
use Tests\Support\Interleavings;
use Tests\Support\Property;
use Tests\Support\SteppedLedgerStore;
use Tests\TestCase;

/**
 * Sequences of everything that can be done to a staged change, against the
 * real controller and the real state store in a directory of its own. A
 * reference model says where each change should stand after each operation
 * and how often its write was dispatched; the stored ledger is held to it
 * and to the facts that travel with a status
 * (documentation/invariants/seq-a-staged-idempotency.md, SEQ-A-41 to 49).
 *
 * Time passing is done through the store, by a write that sets one time and
 * no status: a proposal expires, a claim goes stale. An apply whose process
 * died is its claim and nothing after it.
 */
final class StagedChangeSequencesTest extends TestCase
{
    private const USER = 5;
    private const MISSING = 'chg_ffffffffffffffffffffffff';
    private const DISPATCHES = ['ok', 'fail', 'committed', 'ok, outlived', 'fail, outlived', 'committed, outlived', 'ok, not recorded'];
    private const FIXED = ['change_id', 'method', 'path', 'payload', 'created_at', 'created_at_epoch', 'created_by'];

    /** @var list<string> */
    private array $dirs = [];
    private ?Auth $auth = null;
    private string $errorLog = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->errorLog = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
        putenv('P202_STAGED_CHANGE_MAX_PENDING');
        $this->removeDirs();
        parent::tearDown();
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
        $w = new \stdClass();
        $w->dir = sys_get_temp_dir() . '/p202-staged-seq-' . bin2hex(random_bytes(6));
        $this->dirs[] = $w->dir;
        $w->store = new SteppedLedgerStore($w->dir);
        /** @var list<array{id: string, status: string, landed: int, expired: bool, stale: bool, was_closed: bool, error: bool}> */
        $w->changes = [];
        $w->frozen = [];
        $w->fixed = [];
        $w->dispatching = 0;
        $w->landedById = [];

        return $w;
    }

    private function controller(ServerStateStore $store): StagedChangesController
    {
        $this->auth ??= Auth::fromRequest(['Authorization' => 'Bearer key'], $this->createMysqliMock([
            "SHOW COLUMNS FROM 202_api_keys LIKE 'scope'" => ['Field' => 'scope'],
            '202_api_keys' => ['user_id' => self::USER, 'user_active' => 1, 'scope' => '*'],
            '202_user_role' => [['role_name' => 'user']],
        ]));

        return new StagedChangesController($store, $this->auth);
    }

    /** @return array<string, array<string, mixed>> the user's ledger as the file holds it, by change id */
    private static function ledger(\stdClass $w): array
    {
        $raw = @file_get_contents($w->dir . '/staged_changes/user-' . self::USER . '.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) && is_array($data['items'] ?? null) ? $data['items'] : [];
    }

    // ─── The facts that travel with a status (SEQ-A-43) ───────────────

    /** @param array<string, mixed> $change a change as stored */
    private static function assertRecordHoldsItsStatusFacts(array $change): void
    {
        $id = (string) ($change['change_id'] ?? '?');
        $status = StagedChangeStatus::tryFrom(is_string($change['status'] ?? null) ? $change['status'] : '');
        self::assertNotNull($status, "change $id is stored in a status no case names: " . json_encode($change['status'] ?? null));
        self::assertSame(
            $status === StagedChangeStatus::Applied,
            ($change['applied_at'] ?? null) !== null,
            "change $id is {$status->value} and its applied_at says otherwise"
        );
        self::assertSame($status === StagedChangeStatus::Applied, ($change['applied_by'] ?? null) !== null);
        self::assertSame(
            $status === StagedChangeStatus::Discarded,
            ($change['discarded_at'] ?? null) !== null,
            "change $id is {$status->value} and its discarded_at says otherwise"
        );
        self::assertSame($status === StagedChangeStatus::Discarded, ($change['discarded_by'] ?? null) !== null);
        if (isset($change['interrupted_at'])) {
            self::assertContains(
                $status,
                [StagedChangeStatus::ApplyInterrupted, StagedChangeStatus::Applied],
                "change $id was closed as interrupted and is {$status->value}"
            );
        }
        match ($status) {
            StagedChangeStatus::Applying => self::assertIsInt($change['applying_since'] ?? null, "change $id is claimed since no time"),
            StagedChangeStatus::ApplyInterrupted => [
                self::assertIsString($change['interrupted_at'] ?? null, "change $id is interrupted at no time"),
                self::assertIsString($change['last_error'] ?? null, "change $id is interrupted and does not say why"),
            ],
            StagedChangeStatus::Applied => self::assertNull($change['last_error'] ?? null, "change $id is applied with an error"),
            StagedChangeStatus::Staged, StagedChangeStatus::Discarded => null,
        };
    }

    private function assertLedgerMatchesItsModel(\stdClass $w): void
    {
        $ledger = self::ledger($w);
        self::assertSame(array_column($w->changes, 'id'), array_keys($ledger), 'the changes stored are the changes staged');
        self::assertSame(0, $w->dispatching, 'a dispatch was left running');
        foreach ($w->changes as $model) {
            $id = $model['id'];
            $change = $ledger[$id];
            self::assertRecordHoldsItsStatusFacts($change);
            self::assertSame($model['status'], $change['status'], "change $id is not where its lifecycle puts it");
            self::assertSame($model['was_closed'], isset($change['interrupted_at']), "change $id's interrupted_at");
            self::assertSame($model['error'], ($change['last_error'] ?? null) !== null, "change $id's last_error");
            // The write of a change is dispatched to its end at most once (SEQ-A-42).
            self::assertLessThanOrEqual(1, $model['landed'], "change $id's write landed {$model['landed']} times");
            match ($model['status']) {
                'applied' => self::assertSame(1, $model['landed'], "change $id is applied and its write did not land"),
                'staged', 'discarded' => self::assertSame(0, $model['landed'], "change $id is {$model['status']} and its write landed"),
                default => null,
            };
            $fixed = array_intersect_key($change, array_flip(self::FIXED));
            $w->fixed[$id] ??= $fixed;
            self::assertSame($w->fixed[$id], $fixed, "what change $id proposes was rewritten");
            if (in_array($model['status'], ['applied', 'discarded'], true)) {
                $w->frozen[$id] ??= $change;
                self::assertSame($w->frozen[$id], $change, "change $id changed after it was {$model['status']}");
            }
            $shown = $this->controller($w->store)->get($id)['data'];
            self::assertSame($model['status'], $shown['status']);
            self::assertSame($model['status'] === 'staged' && $model['expired'], $shown['expired']);
        }
    }

    // ─── Operations ───────────────────────────────────────────────────

    /** What "another caller" does while a dispatch is still running: its claim goes stale and is closed. */
    private function closeTheStaleClaim(\stdClass $w, string $id): void
    {
        $w->store->updateStagedChange(self::USER, $id, static function (array $c): array {
            $c['applying_since'] = time() - StagedChangesController::STALE_APPLYING_SECONDS - 60;

            return $c;
        });
        try {
            $this->controller($w->store)->apply($id, static fn () => self::fail('a stale claim was dispatched again'));
            self::fail('a stale claim was not refused');
        } catch (ConflictException $e) {
            self::assertStringContainsString('never finished', $e->getMessage());
        }
    }

    /** The dispatch of one apply: what the write handler does, by name. */
    private function dispatchThat(\stdClass $w, string $how, string $id, ?int $n): \Closure
    {
        return function () use ($w, $how, $id, $n): array {
            $w->dispatching++;
            self::assertSame(1, $w->dispatching, 'two applies dispatched one change at once');
            Interleavings::step('dispatch');
            if (str_ends_with($how, ', outlived')) {
                $this->closeTheStaleClaim($w, $id);
            }
            $w->dispatching--;
            if (str_starts_with($how, 'fail')) {
                throw new ValidationException('aff_campaign_name is required');
            }
            if ($n !== null) {
                $w->changes[$n]['landed']++;
            }
            $w->landedById[$id] = ($w->landedById[$id] ?? 0) + 1;
            if (str_starts_with($how, 'committed')) {
                throw new WriteCommittedException('campaign', new \RuntimeException('the read-back failed'));
            }
            if ($how === 'ok, not recorded') {
                $w->store->failBefore['updateStagedChange'] = new \RuntimeException('the ledger could not be written');
            }

            return ['data' => ['aff_campaign_id' => 7]];
        };
    }

    /** @param array<string, mixed> $op */
    private function apply(\stdClass $w, array $op): void
    {
        $w->store->failBefore = [];
        $w->store->failAfter = [];
        $n = null;
        if (isset($op['change']) && $op['change'] >= 0 && $w->changes !== []) {
            $n = $op['change'] % count($w->changes);
        }
        $id = $n === null ? self::MISSING : $w->changes[$n]['id'];
        $c = $this->controller($w->store);

        switch ($op['op']) {
            case 'stage':
                $answer = $c->stage('POST', '/campaigns', ['aff_campaign_name' => 'n' . count($w->changes)], null);
                self::assertSame('staged', $answer['data']['status']);
                $w->changes[] = [
                    'id' => $answer['data']['change_id'], 'status' => 'staged', 'landed' => 0,
                    'expired' => false, 'stale' => false, 'was_closed' => false, 'error' => false,
                ];
                break;

            case 'apply':
            case 'discard':
                $threw = null;
                $answer = null;
                try {
                    $answer = $op['op'] === 'apply'
                        ? $c->apply($id, $this->dispatchThat($w, $op['dispatch'], $id, $n))
                        : $c->discard($id);
                } catch (\Throwable $e) {
                    $threw = $e;
                }
                $w->dispatching = 0;
                if ($n === null) {
                    self::assertInstanceOf(NotFoundException::class, $threw);
                    break;
                }
                $m = &$w->changes[$n];
                $landed = $m['landed'];
                if ($m['status'] === 'applying' && $m['stale']) {
                    // Closed, never reopened: whether its write landed is unknown.
                    $m = ['status' => 'apply_interrupted', 'was_closed' => true, 'error' => true] + $m;
                    self::assertInstanceOf(ConflictException::class, $threw);
                    self::assertStringContainsString('never finished', $threw->getMessage());
                } elseif ($m['status'] !== 'staged') {
                    self::assertInstanceOf(ConflictException::class, $threw, 'a change that is ' . $m['status'] . ' was taken');
                } elseif ($op['op'] === 'discard') {
                    self::assertNull($threw, $threw?->getMessage() ?? '');
                    self::assertSame('discarded', $answer['data']['status']);
                    $m['status'] = 'discarded';
                } elseif ($m['expired']) {
                    self::assertInstanceOf(ConflictException::class, $threw);
                    self::assertStringContainsString('expired', $threw->getMessage());
                } else {
                    $landed = -1;
                    $this->modelDispatch($m, $op['dispatch'], $answer, $threw);
                }
                if ($landed !== -1) {
                    self::assertSame($landed, $m['landed'], 'a change that could not be applied was dispatched');
                }
                unset($m);
                break;

            case 'expire':
                if ($n !== null && $w->changes[$n]['status'] === 'staged') {
                    $w->store->updateStagedChange(self::USER, $id, static fn (array $c): array => ['expires_at_epoch' => time() - 5] + $c);
                    $w->changes[$n]['expired'] = true;
                }
                break;

            case 'dies':
                // The claim of an apply, and then nothing: its process is gone.
                if ($n !== null && $w->changes[$n]['status'] === 'staged' && !$w->changes[$n]['expired']) {
                    $claimed = $w->store->moveStagedChange(
                        self::USER,
                        $id,
                        StagedChangeStatus::Applying,
                        static fn (array $c): array => ['applying_since' => time()] + $c
                    );
                    self::assertNotNull($claimed);
                    $w->changes[$n] = ['status' => 'applying', 'stale' => false] + $w->changes[$n];
                }
                break;

            case 'age':
                if ($n !== null && $w->changes[$n]['status'] === 'applying') {
                    $w->store->updateStagedChange(self::USER, $id, static fn (array $c): array => [
                        'applying_since' => time() - StagedChangesController::STALE_APPLYING_SECONDS - 60,
                    ] + $c);
                    $w->changes[$n]['stale'] = true;
                }
                break;

            case 'list':
                $listed = array_column($c->list([])['data'], 'status', 'change_id');
                self::assertEqualsCanonicalizing(array_column($w->changes, 'status', 'id'), $listed);
                break;

            default:
                self::fail('no such operation: ' . json_encode($op));
        }
        $w->store->failBefore = [];
        $w->store->failAfter = [];
        $this->assertLedgerMatchesItsModel($w);
    }

    /**
     * A staged, unexpired change was claimed and dispatched: where that
     * leaves it, and what the apply answered.
     *
     * @param array<string, mixed> $m
     * @param ?array<string, mixed> $answer
     */
    private function modelDispatch(array &$m, string $how, ?array $answer, ?\Throwable $threw): void
    {
        $outlived = str_ends_with($how, ', outlived');
        $m['was_closed'] = $m['was_closed'] || $outlived;
        switch (explode(',', $how)[0]) {
            case 'ok':
                if ($how === 'ok, not recorded') {
                    // The write landed and the ledger could not say so: it is
                    // answered as applied, saying what was not recorded, with
                    // the change as it stands; the claim stays, and is closed
                    // as unknown when it goes stale. Never staged again (SEQ-A-47).
                    self::assertNull($threw, 'a write that landed was answered as failed: ' . ($threw?->getMessage() ?? ''));
                    self::assertSame(['staged_change_status'], $answer['not_recorded'] ?? null);
                    self::assertSame('applying', $answer['data']['change']['status'], 'the answer names a status the change does not hold');
                    self::assertSame(['aff_campaign_id' => 7], $answer['data']['result']);
                    $m = ['status' => 'applying', 'stale' => false] + $m;
                    break;
                }
                self::assertArrayNotHasKey('not_recorded', $answer ?? []);
                self::assertNull($threw, $threw?->getMessage() ?? '');
                self::assertSame('applied', $answer['data']['change']['status'], 'the write landed and the answer names another status');
                self::assertSame(['aff_campaign_id' => 7], $answer['data']['result']);
                $m = ['status' => 'applied', 'error' => false] + $m;
                break;
            case 'fail':
                self::assertInstanceOf(ValidationException::class, $threw);
                // Nothing was written: applicable again, unless it was closed meanwhile.
                $m = ['status' => $outlived ? 'apply_interrupted' : 'staged', 'error' => true] + $m;
                break;
            case 'committed':
                self::assertInstanceOf(WriteCommittedException::class, $threw);
                $m = ['status' => 'apply_interrupted', 'was_closed' => true, 'error' => true] + $m;
                break;
        }
    }

    /** @return array<string, mixed> */
    private static function operation(Randomizer $r, int $i): array
    {
        if ($i === 0) {
            return ['op' => 'stage'];
        }
        $change = $r->getInt(-1, 2);

        return match ($r->getInt(0, 13)) {
            0, 1 => ['op' => 'stage'],
            2, 3, 4, 5, 6 => ['op' => 'apply', 'change' => $change, 'dispatch' => self::DISPATCHES[$r->getInt(0, count(self::DISPATCHES) - 1)]],
            7, 8 => ['op' => 'discard', 'change' => $change],
            9 => ['op' => 'expire', 'change' => $change],
            10, 11 => ['op' => 'dies', 'change' => $change],
            12 => ['op' => 'age', 'change' => $change],
            13 => ['op' => 'list'],
        };
    }

    public function testEverySequenceOfOperationsLeavesEachChangeWhereItsLifecyclePutsIt(): void
    {
        Property::forAllSequences(
            'after every operation each staged change has the status its lifecycle gives it, that status\'s facts, and a write that landed at most once',
            fn (): \stdClass => $this->world(),
            self::operation(...),
            fn (\stdClass $w, array $op) => $this->apply($w, $op),
            200,
            12
        );
        $this->addToAssertionCount(1);
    }

    // ─── Exhaustion: every status, every operation (SEQ-A-44) ─────────

    /** @return array<string, list<array<string, mixed>>> */
    private static function waysIntoEachStatus(): array
    {
        $stage = ['op' => 'stage'];
        $apply = static fn (string $how): array => ['op' => 'apply', 'change' => 0, 'dispatch' => $how];
        $dies = ['op' => 'dies', 'change' => 0];

        return [
            'staged' => [$stage],
            'staged, expired' => [$stage, ['op' => 'expire', 'change' => 0]],
            'staged, after an apply that failed' => [$stage, $apply('fail')],
            'applying' => [$stage, $dies],
            'applying, its claim stale' => [$stage, $dies, ['op' => 'age', 'change' => 0]],
            'applying, its write landed and not recorded' => [$stage, $apply('ok, not recorded')],
            'applied' => [$stage, $apply('ok')],
            'applied, after being closed' => [$stage, $apply('ok, outlived')],
            'discarded' => [$stage, ['op' => 'discard', 'change' => 0]],
            'apply_interrupted, its write landed' => [$stage, $apply('committed')],
            'apply_interrupted, by a stale claim' => [$stage, $dies, ['op' => 'age', 'change' => 0], ['op' => 'discard', 'change' => 0]],
            'apply_interrupted, its late apply failed' => [$stage, $apply('fail, outlived')],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function everyOperation(): array
    {
        $ops = [
            ['op' => 'stage'], ['op' => 'discard', 'change' => 0], ['op' => 'expire', 'change' => 0],
            ['op' => 'dies', 'change' => 0], ['op' => 'age', 'change' => 0], ['op' => 'list'],
        ];
        foreach (self::DISPATCHES as $how) {
            $ops[] = ['op' => 'apply', 'change' => 0, 'dispatch' => $how];
        }

        return $ops;
    }

    public function testEveryOperationOnAChangeInEveryStatusLeavesItWhereItsLifecyclePutsIt(): void
    {
        $pairs = [];
        foreach (self::waysIntoEachStatus() as $into) {
            foreach (self::everyOperation() as $op) {
                $pairs[] = [...$into, $op];
            }
        }
        $checked = Property::exhaust(
            'each operation, on a change in each status, moves it as the model says and dispatches its write at most once',
            $pairs,
            function (array $ops): void {
                $w = $this->world();
                foreach ($ops as $op) {
                    $this->apply($w, $op);
                }
            }
        );
        self::assertSame(12 * (6 + count(self::DISPATCHES)), $checked);
    }

    public function testAStoredMoveIsMadeExactlyWhenTheTableHoldsIt(): void
    {
        $ways = [
            'staged' => StagedChangeStatus::Staged, 'applying' => StagedChangeStatus::Applying,
            'applied' => StagedChangeStatus::Applied, 'discarded' => StagedChangeStatus::Discarded,
            'apply_interrupted, its write landed' => StagedChangeStatus::ApplyInterrupted,
        ];
        $pairs = [];
        foreach ($ways as $way => $from) {
            foreach (StagedChangeStatus::cases() as $to) {
                $pairs[] = [$way, $from, $to];
            }
        }
        $checked = Property::exhaust(
            'moveStagedChange() writes a status exactly when the lifecycle holds the move, and nothing otherwise',
            $pairs,
            function (array $pair): void {
                [$way, $from, $to] = $pair;
                $w = $this->world();
                foreach (self::waysIntoEachStatus()[$way] as $op) {
                    $this->apply($w, $op);
                }
                $id = $w->changes[0]['id'];
                $before = self::ledger($w);
                $moved = $w->store->moveStagedChange(self::USER, $id, $to, static fn (array $c): array => $c);
                if ($from->canMoveTo($to)) {
                    self::assertSame($to->value, $moved['status'] ?? null, "{$from->value} to {$to->value} is in the table and was refused");
                    self::assertSame($to->value, self::ledger($w)[$id]['status']);
                } else {
                    self::assertNull($moved, "{$from->value} became {$to->value}");
                    self::assertSame($before, self::ledger($w), 'a refused move wrote');
                }
            }
        );
        self::assertSame(25, $checked);
    }

    /**
     * SEQ-A-50: an apply whose dispatch outlives its claim, while the claim
     * is closed as interrupted and then pruned from the ledger by another
     * stage (it keeps the newest 5000 resolved changes). The write landed:
     * the answer is a success that says the ledger was not told, and the
     * change it carries is the last this request wrote, never the copy read
     * before its claim (`staged`).
     */
    public function testAnApplyWhoseChangeWasPrunedMeanwhileNamesNoStatusTheChangeDidNotHold(): void
    {
        $w = $this->world();
        $this->apply($w, ['op' => 'stage']);
        $id = $w->changes[0]['id'];
        $dispatched = 0;
        $answer = $this->controller($w->store)->apply($id, function () use ($w, $id, &$dispatched): array {
            $dispatched++;
            $this->closeTheStaleClaim($w, $id);
            // 5000 resolved changes newer than this one, then a stage: the
            // ledger's retention drops the oldest resolved, which is this.
            $path = $w->dir . '/staged_changes/user-' . self::USER . '.json';
            $data = json_decode((string) file_get_contents($path), true);
            for ($i = 0; $i < 5000; $i++) {
                $other = sprintf('chg_%024x', $i + 1);
                $data['items'][$other] = ['change_id' => $other, 'status' => 'discarded', 'created_at_epoch' => time() + 1];
            }
            file_put_contents($path, json_encode($data));
            $this->controller($w->store)->stage('POST', '/campaigns', ['aff_campaign_name' => 'later'], null);
            self::assertArrayNotHasKey($id, self::ledger($w), 'the change was not pruned: this case did not happen');

            return ['data' => ['aff_campaign_id' => 7]];
        });

        self::assertSame(1, $dispatched);
        self::assertSame(['staged_change_status'], $answer['not_recorded'] ?? null);
        self::assertSame(['aff_campaign_id' => 7], $answer['data']['result']);
        self::assertSame('applying', $answer['data']['change']['status'], 'the answer named a status the change never held after its claim');
    }

    public function testAStoredStatusNoCaseNamesIsNeverMovedAndNeverActedOn(): void
    {
        $values = ['', 'done', 'APPLIED', ' staged', 7, null, true, ['staged']];
        $ops = ['get', 'list', 'apply', 'discard', 'stage', 'note', ...array_map(
            static fn (StagedChangeStatus $to): string => 'move:' . $to->value,
            StagedChangeStatus::cases()
        )];
        $pairs = [];
        foreach ($values as $value) {
            foreach ($ops as $op) {
                $pairs[] = [$value, $op];
            }
        }
        $checked = Property::exhaust(
            'a change whose stored status no case names is left as it is: nothing applies, discards or moves it',
            $pairs,
            function (array $pair): void {
                [$value, $op] = $pair;
                $w = $this->world();
                $this->apply($w, ['op' => 'stage']);
                $id = $w->changes[0]['id'];
                $path = $w->dir . '/staged_changes/user-' . self::USER . '.json';
                $data = json_decode((string) file_get_contents($path), true);
                $data['items'][$id]['status'] = $value;
                file_put_contents($path, json_encode($data));
                $before = self::ledger($w)[$id];
                $c = $this->controller($w->store);

                $refused = false;
                $answer = null;
                try {
                    $answer = match (true) {
                        $op === 'get' => $c->get($id)['data']['status'],
                        $op === 'list' => array_column($c->list([])['data'], 'status', 'change_id')[$id],
                        $op === 'apply' => $c->apply($id, static fn () => self::fail('a change in no known status was dispatched')),
                        $op === 'discard' => $c->discard($id),
                        $op === 'stage' => $c->stage('POST', '/campaigns', ['aff_campaign_name' => 'x'], null)['data']['status'],
                        $op === 'note' => $w->store->updateStagedChange(self::USER, $id, static fn (): ?array => null),
                        default => $w->store->moveStagedChange(
                            self::USER,
                            $id,
                            StagedChangeStatus::from(substr($op, 5)),
                            static fn (array $change): array => $change
                        ),
                    };
                } catch (ConflictException $e) {
                    $refused = true;
                    // A 409 with a stable code, naming the record and the value as stored.
                    self::assertSame(ErrorCode::UNKNOWN_STATE, $e->errorCode(), "$op refused without naming the status");
                    self::assertStringContainsString('Staged change ' . $id, $e->getMessage());
                    self::assertSame(['stored_status' => is_array($value) ? 'array' : $value], $e->getDetails());
                }
                self::assertSame($before, self::ledger($w)[$id], "$op changed a change in no known status");
                match (true) {
                    $op === 'get', $op === 'list' => self::assertSame($value, $answer),
                    $op === 'apply', $op === 'discard' => self::assertTrue($refused, "$op answered for a change in no known status"),
                    $op === 'stage' => self::assertSame('staged', $answer),
                    default => self::assertNull($answer, "$op moved a change in no known status"),
                };
            }
        );
        self::assertSame(8 * 11, $checked);
    }

    // ─── Two requests on one change: every schedule (SEQ-A-45, 46) ────

    /**
     * @param list<array<string, mixed>> $into what is done before the two meet
     * @param array{string, string} $kinds each request: discard, apply:<dispatch>, stage
     * @param \Closure(\stdClass, array<string, string>, array<string, mixed>): void $check
     *        given what each request was answered ('done', or the exception's short class name) and the change as stored
     */
    private function exploreTwo(string $rule, array $into, array $kinds, \Closure $check): int
    {
        return Interleavings::explore(
            $rule,
            function () use ($into): \stdClass {
                $w = $this->world();
                foreach ($into as $op) {
                    $this->apply($w, $op);
                }
                $w->id = $w->changes[0]['id'] ?? self::MISSING;
                $w->landedById = [];
                $w->stores = ['a' => new SteppedLedgerStore($w->dir), 'b' => new SteppedLedgerStore($w->dir)];

                return $w;
            },
            function (\stdClass $w) use ($kinds): array {
                $actors = [];
                foreach (['a', 'b'] as $i => $name) {
                    [$what, $how] = explode(':', $kinds[$i] . ':ok');
                    $c = $this->controller($w->stores[$name]);
                    $actors[$name] = match ($what) {
                        'apply' => fn (): array => $c->apply($w->id, $this->dispatchThat($w, $how, $w->id, null)),
                        'discard' => static fn (): array => $c->discard($w->id),
                        'stage' => static fn (): array => $c->stage('POST', '/campaigns', ['aff_campaign_name' => 'more'], null),
                    };
                }

                return $actors;
            },
            static function (\stdClass $w, array $outcomes) use ($check): void {
                self::assertSame(0, $w->dispatching);
                $answered = [];
                foreach ($outcomes as $name => $outcome) {
                    $answered[$name] = isset($outcome['threw'])
                        ? substr(strrchr('\\' . $outcome['threw']::class, '\\'), 1)
                        : 'done';
                    if (isset($outcome['threw']) && $outcome['threw'] instanceof \PHPUnit\Framework\Exception) {
                        throw $outcome['threw'];
                    }
                }
                $ledger = self::ledger($w);
                foreach ($ledger as $change) {
                    self::assertRecordHoldsItsStatusFacts($change);
                }
                $landed = $w->landedById[$w->id] ?? 0;
                self::assertLessThanOrEqual(1, $landed, 'the change\'s write landed twice');
                $change = $ledger[$w->id] ?? [];
                if ($change !== []) {
                    match ($change['status']) {
                        'applied' => self::assertSame(1, $landed, 'applied, and its write did not land'),
                        'staged', 'discarded' => self::assertSame(0, $landed, $change['status'] . ', and its write landed'),
                        default => null,
                    };
                }
                $check($w, $answered, $change);
            }
        );
    }

    /** @return array<string, array{string, string}> */
    public static function twoApplies(): array
    {
        $cases = [];
        foreach (['ok', 'fail', 'committed'] as $a) {
            foreach (['ok', 'fail', 'committed'] as $b) {
                $cases["$a and $b"] = [$a, $b];
            }
        }

        return $cases;
    }

    /** @dataProvider twoApplies */
    public function testTwoAppliesOfOneChangeDispatchItOnceAtATime(string $a, string $b): void
    {
        $this->exploreTwo(
            'of two applies of one change one at a time holds its claim, and its write lands at most once',
            [['op' => 'stage']],
            ['apply:' . $a, 'apply:' . $b],
            static function (\stdClass $w, array $answered, array $change): void {
                $landed = $w->landedById[$w->id] ?? 0;
                $done = count(array_keys($answered, 'done', true));
                $wrote = $done + count(array_keys($answered, 'WriteCommittedException', true));
                self::assertSame($landed, $wrote, 'a write was answered as none, or none as a write: ' . json_encode($answered));
                self::assertSame(match (true) {
                    $done === 1 => 'applied',
                    $wrote === 1 => 'apply_interrupted',
                    default => 'staged',
                }, $change['status'], json_encode($answered));
            }
        );
    }

    public function testAnApplyAndADiscardOfOneChangeEndItOneWay(): void
    {
        foreach (['ok', 'fail', 'committed'] as $how) {
            $this->exploreTwo(
                'an apply and a discard of one change: it is discarded with nothing written, or the discard is refused',
                [['op' => 'stage']],
                ['apply:' . $how, 'discard'],
                static function (\stdClass $w, array $answered, array $change) use ($how): void {
                    if ($answered['b'] === 'done') {
                        self::assertSame('discarded', $change['status']);
                        self::assertSame(0, $w->landedById[$w->id] ?? 0, 'a change was discarded and its write landed');
                        // The apply came first and failed with nothing written, or came second and was refused.
                        self::assertContains($answered['a'], $how === 'fail' ? ['ValidationException', 'ConflictException'] : ['ConflictException']);
                    } else {
                        self::assertSame('ConflictException', $answered['b']);
                        self::assertSame(
                            ['ok' => 'applied', 'fail' => 'staged', 'committed' => 'apply_interrupted'][$how],
                            $change['status']
                        );
                    }
                }
            );
        }
        $this->addToAssertionCount(1);
    }

    public function testTwoDiscardsOfOneChangeDiscardItOnce(): void
    {
        $this->exploreTwo(
            'two discards of one change: one discards it, the other is refused',
            [['op' => 'stage']],
            ['discard', 'discard'],
            static function (\stdClass $w, array $answered, array $change): void {
                self::assertSame('discarded', $change['status']);
                $said = array_values($answered);
                sort($said);
                self::assertSame(['ConflictException', 'done'], $said);
            }
        );
    }

    /** @return array<string, array{string, string}> */
    public static function requestsThatFindAStaleClaim(): array
    {
        return [
            'two applies' => ['apply:ok', 'apply:ok'],
            'an apply and a discard' => ['apply:ok', 'discard'],
            'two discards' => ['discard', 'discard'],
        ];
    }

    /** @dataProvider requestsThatFindAStaleClaim */
    public function testAStaleClaimIsClosedOnceAndNeverDispatchedAgain(string $a, string $b): void
    {
        $this->exploreTwo(
            'a change whose claim is stale is closed as interrupted by whoever finds it, and both are refused',
            self::waysIntoEachStatus()['applying, its claim stale'],
            [$a, $b],
            static function (\stdClass $w, array $answered, array $change): void {
                self::assertSame('apply_interrupted', $change['status']);
                self::assertEquals(['a' => 'ConflictException', 'b' => 'ConflictException'], $answered);
                self::assertSame(0, $w->landedById[$w->id] ?? 0);
            }
        );
    }

    public function testTwoStagesAtTheLastPendingPlaceStageOne(): void
    {
        putenv('P202_STAGED_CHANGE_MAX_PENDING=2');
        $this->exploreTwo(
            'the pending limit is counted under the lock that writes: of two stages at its last place, one is refused',
            [['op' => 'stage']],
            ['stage', 'stage'],
            static function (\stdClass $w, array $answered): void {
                self::assertCount(2, self::ledger($w), 'the pending limit was passed');
                $said = array_values($answered);
                sort($said);
                self::assertSame(['ConflictException', 'done'], $said);
            }
        );
    }
}
