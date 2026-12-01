<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\RequestContext;
use Api\V3\Support\IdempotencyAnswer;
use Api\V3\Support\IdempotencyRecordState;
use Api\V3\Support\IdempotentCreate;
use Api\V3\Support\ServerStateStore;
use Random\Randomizer;
use Tests\Support\Interleavings;
use Tests\Support\Property;
use Tests\Support\SteppedLedgerStore;
use Tests\TestCase;

/**
 * Sequences of everything that can be done to an Idempotency-Key's record,
 * against the real store in a directory of its own: first each store call on
 * its own (any caller, in any order), then the protocol a create follows
 * (IdempotentCreate), then two requests in every order their store calls can
 * be taken. A reference model says what the record should hold after each
 * operation (documentation/invariants/seq-a-staged-idempotency.md,
 * SEQ-A-31 to SEQ-A-39).
 *
 * Time passing is done past the store: a claim is aged by rewriting its
 * claimed_at, as IdempotencyRecordMovesTest does.
 */
final class IdempotencyKeySequencesTest extends TestCase
{
    private const SCOPE = 'idempotency:user:7';
    private const KEYS = ['key-a', 'key-b'];
    private const FINGERPRINTS = ['fp-a', 'fp-b', ''];

    /** @var list<string> */
    private array $dirs = [];
    private string $errorLog = '';

    protected function setUp(): void
    {
        parent::setUp();
        // A response not recorded over another is logged; not this test's output.
        $this->errorLog = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
        RequestContext::reset();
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
        $w->dir = sys_get_temp_dir() . '/p202-idem-seq-' . bin2hex(random_bytes(6));
        $this->dirs[] = $w->dir;
        $w->store = new SteppedLedgerStore($w->dir);
        /** @var array<string, array{s: string, fp?: string, old?: bool, response?: array<mixed>}> */
        $w->keys = [];
        /** @var array<string, int> how many times each key's operation wrote */
        $w->landed = [];

        return $w;
    }

    private static function path(\stdClass $w, string $key, string $scope = self::SCOPE): string
    {
        return $w->dir . '/idempotency/' . sha1($scope) . '-' . substr(sha1($key), 0, 2) . '.json';
    }

    /** The key's record as the file holds it; null when there is none. */
    private static function raw(\stdClass $w, string $key): mixed
    {
        $raw = @file_get_contents(self::path($w, $key));
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? ($data['items'][$key] ?? null) : null;
    }

    private static function force(\stdClass $w, string $key, mixed $record): void
    {
        $path = self::path($w, $key);
        $raw = @file_get_contents($path);
        $data = is_string($raw) ? (array) json_decode($raw, true) : ['items' => []];
        if ($record === null) {
            unset($data['items'][$key]);
        } else {
            $data['items'][$key] = $record;
        }
        file_put_contents($path, json_encode($data));
    }

    private static function age(\stdClass $w, string $key): void
    {
        $record = self::raw($w, $key);
        self::assertIsArray($record);
        $record['claimed_at'] = time() - ServerStateStore::IDEMPOTENCY_CLAIM_TTL_SECONDS - 5;
        self::force($w, $key, $record);
    }

    /**
     * Which state a record is in, read here from its fields and not through
     * the enum's own reader; 'unreadable' for one that says none of them.
     */
    private static function stateOf(mixed $record): string
    {
        return match (true) {
            $record === null => 'free',
            !is_array($record) => 'unreadable',
            is_array($record['response'] ?? null) => 'committed',
            ($record['indeterminate'] ?? false) === true => 'indeterminate',
            is_int($record['claimed_at'] ?? null) && $record['claimed_at'] > 0 => 'claimed',
            default => 'unreadable',
        };
    }

    /** The facts that travel with a record's state (SEQ-A-33). */
    private static function assertRecordHoldsItsStatesFacts(mixed $record, string $key): void
    {
        $state = self::stateOf($record);
        self::assertNotSame('unreadable', $state, "$key holds a record that says no state: " . json_encode($record));
        if ($state === 'free') {
            return;
        }
        self::assertIsInt($record['stored_at'] ?? null, "$key's record has no time to be kept until");
        self::assertIsString($record['fingerprint'] ?? null, "$key's record names no request");
        if ($state === 'committed') {
            self::assertArrayNotHasKey('claimed_at', $record, "$key holds a response and a claim");
            self::assertArrayNotHasKey('indeterminate', $record, "$key holds a response and says its outcome is unknown");
        } else {
            self::assertIsInt($record['claimed_at'] ?? null, "$key is $state and was never claimed");
            self::assertArrayNotHasKey('response', $record);
        }
    }

    // ─── The model of one record ──────────────────────────────────────

    /** @param array{s: string, fp?: string} $m */
    private static function isAnotherRequests(array $m, string $fp): bool
    {
        return $m['s'] !== 'free' && $fp !== '' && ($m['fp'] ?? '') !== '' && $m['fp'] !== $fp;
    }

    /**
     * What a claim answers and leaves, by the model.
     *
     * @param array{s: string, fp?: string, old?: bool, response?: array<mixed>} $m
     * @return array{IdempotencyAnswer, array<string, mixed>}
     */
    private static function modelClaim(array $m, string $fp): array
    {
        if (self::isAnotherRequests($m, $fp)) {
            return [IdempotencyAnswer::Mismatch, $m];
        }

        return match ($m['s']) {
            'free' => [IdempotencyAnswer::Claimed, ['s' => 'claimed', 'fp' => $fp, 'old' => false]],
            'committed' => [IdempotencyAnswer::Replay, $m],
            'indeterminate' => [IdempotencyAnswer::Indeterminate, $m],
            'claimed' => [$m['old'] ? IdempotencyAnswer::Indeterminate : IdempotencyAnswer::InFlight, $m],
        };
    }

    /** Whether a record in $from can come to be in $to by moves the table holds. */
    private static function reaches(IdempotencyRecordState $from, IdempotencyRecordState $to): bool
    {
        $seen = [$from];
        for ($i = 0; $i < count($seen); $i++) {
            foreach ($seen[$i]->next() as $next) {
                if (!in_array($next, $seen, true)) {
                    $seen[] = $next;
                }
            }
        }

        return in_array($to, $seen, true);
    }

    /**
     * @param array<string, string> $before each key's state before the operation
     * @param bool $oneWrite the operation was one store call: one move at most
     */
    private function assertRecordsMatchTheModel(\stdClass $w, array $before, bool $oneWrite = true): void
    {
        foreach (self::KEYS as $key) {
            $m = $w->keys[$key] ?? ['s' => 'free'];
            $record = self::raw($w, $key);
            self::assertRecordHoldsItsStatesFacts($record, $key);
            self::assertSame($m['s'], self::stateOf($record), "$key is not where its lifecycle puts it");
            self::assertSame($m['s'], IdempotencyRecordState::ofRecord($record)->value, "$key is read as another state than it holds");
            if ($m['s'] !== 'free') {
                self::assertSame($m['fp'], $record['fingerprint'], "$key's record names another request");
            }
            if ($m['s'] === 'committed') {
                self::assertSame($m['response'], $record['response'], "$key replays another response");
            }
            // The move, read from the file before and after: one the table holds, or none.
            $from = IdempotencyRecordState::from($before[$key]);
            $to = IdempotencyRecordState::from($m['s']);
            self::assertTrue(
                $from === $to || ($oneWrite ? $from->canMoveTo($to) : self::reaches($from, $to)),
                "$key went from {$from->value} to {$to->value}"
            );
        }
    }

    // ─── Every store call, by any caller, in any order (SEQ-A-31, 32) ─

    /** @param array<string, mixed> $op */
    private function applyStoreCall(\stdClass $w, array $op): void
    {
        $before = [];
        foreach (self::KEYS as $k) {
            $before[$k] = self::stateOf(self::raw($w, $k));
        }
        $key = $op['key'];
        $m = $w->keys[$key] ?? ['s' => 'free'];
        $fp = $op['fp'] ?? '';
        switch ($op['op']) {
            case 'claim':
                [$answer, $next] = self::modelClaim($m, $fp);
                $reply = $w->store->claimIdempotent(self::SCOPE, $key, $fp);
                self::assertSame($answer, $reply->answer, 'a claim answered ' . $reply->answer->value);
                self::assertSame($answer === IdempotencyAnswer::Replay ? $m['response'] : null, $reply->response);
                $w->keys[$key] = $next;
                break;

            case 'lookup':
                $expected = match (true) {
                    self::isAnotherRequests($m, $fp) => 'mismatch',
                    $m['s'] === 'committed' => 'replay',
                    default => 'miss',
                };
                $reply = $w->store->lookupIdempotent(self::SCOPE, $key, $fp);
                self::assertSame($expected, $reply['state']);
                self::assertSame($expected === 'replay' ? $m['response'] : null, $reply['response']);
                break;

            case 'put':
                $w->store->putIdempotent(self::SCOPE, $key, $op['response'], $fp);
                if ($m['s'] === 'free' || $m['s'] === 'claimed') {
                    $kept = ($m['fp'] ?? '') !== '' ? $m['fp'] : $fp;
                    $w->keys[$key] = ['s' => 'committed', 'fp' => $kept, 'response' => $op['response']];
                }
                break;

            case 'release':
                $w->store->releaseIdempotent(self::SCOPE, $key);
                if ($m['s'] === 'claimed') {
                    $w->keys[$key] = ['s' => 'free'];
                }
                break;

            case 'mark':
                $w->store->markIdempotentIndeterminate(self::SCOPE, $key);
                if ($m['s'] === 'claimed') {
                    $w->keys[$key] = ['s' => 'indeterminate', 'fp' => $m['fp']];
                }
                break;

            case 'age':
                if ($m['s'] === 'claimed') {
                    self::age($w, $key);
                    $w->keys[$key]['old'] = true;
                }
                break;

            default:
                self::fail('no such operation: ' . json_encode($op));
        }
        $this->assertRecordsMatchTheModel($w, $before);
    }

    /** @return array<string, mixed> */
    private static function storeCall(Randomizer $r): array
    {
        $key = self::KEYS[$r->getInt(0, 1)];
        $fp = self::FINGERPRINTS[$r->getInt(0, 2)];

        return match ($r->getInt(0, 9)) {
            0, 1, 2 => ['op' => 'claim', 'key' => $key, 'fp' => $fp],
            3 => ['op' => 'lookup', 'key' => $key, 'fp' => $fp],
            4, 5 => ['op' => 'put', 'key' => $key, 'fp' => $fp, 'response' => ['data' => ['id' => $r->getInt(1, 3)]]],
            6, 7 => ['op' => 'release', 'key' => $key],
            8 => ['op' => 'mark', 'key' => $key],
            9 => ['op' => 'age', 'key' => $key],
        };
    }

    public function testEverySequenceOfStoreCallsLeavesEachKeyWhereItsLifecyclePutsIt(): void
    {
        Property::forAllSequences(
            'after every store call each Idempotency-Key record is in the state its lifecycle gives it, with that state\'s facts',
            fn (): \stdClass => $this->world(),
            static fn (Randomizer $r): array => self::storeCall($r),
            fn (\stdClass $w, array $op) => $this->applyStoreCall($w, $op),
            300,
            14
        );
        $this->addToAssertionCount(1);
    }

    /** @return array<string, list<array<string, mixed>>> the store calls that leave key-a in each state */
    private static function waysIntoEachState(): array
    {
        $claim = ['op' => 'claim', 'key' => 'key-a', 'fp' => 'fp-a'];

        return [
            'free' => [],
            'claimed' => [$claim],
            'claimed, with no fingerprint' => [['op' => 'claim', 'key' => 'key-a', 'fp' => '']],
            'claimed, past its time' => [$claim, ['op' => 'age', 'key' => 'key-a']],
            'indeterminate' => [$claim, ['op' => 'mark', 'key' => 'key-a']],
            'committed' => [$claim, ['op' => 'put', 'key' => 'key-a', 'fp' => 'fp-a', 'response' => ['data' => ['id' => 1]]]],
            'committed, with no claim' => [['op' => 'put', 'key' => 'key-a', 'fp' => 'fp-a', 'response' => ['data' => ['id' => 1]]]],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function everyStoreCall(): array
    {
        $calls = [['op' => 'release', 'key' => 'key-a'], ['op' => 'mark', 'key' => 'key-a'], ['op' => 'age', 'key' => 'key-a']];
        foreach (self::FINGERPRINTS as $fp) {
            $calls[] = ['op' => 'claim', 'key' => 'key-a', 'fp' => $fp];
            $calls[] = ['op' => 'lookup', 'key' => 'key-a', 'fp' => $fp];
            $calls[] = ['op' => 'put', 'key' => 'key-a', 'fp' => $fp, 'response' => ['data' => ['id' => 2]]];
        }

        return $calls;
    }

    public function testEveryStoreCallOnAKeyInEveryStateLeavesItWhereItsLifecyclePutsIt(): void
    {
        $pairs = [];
        foreach (self::waysIntoEachState() as $into) {
            foreach (self::everyStoreCall() as $call) {
                $pairs[] = [...$into, $call];
            }
        }
        $checked = Property::exhaust(
            'each store call, on a key in each state, moves its record as the model says',
            $pairs,
            function (array $calls): void {
                $w = $this->world();
                foreach ($calls as $call) {
                    $this->applyStoreCall($w, $call);
                }
            }
        );
        self::assertSame(7 * 12, $checked);
    }

    public function testARecordThatSaysNoStateIsNeverReadAsFreeAndNeverWritten(): void
    {
        $now = time();
        $records = [
            'text', 7, true, [], ['stored_at' => $now], ['stored_at' => $now, 'fingerprint' => 'fp-a'],
            ['stored_at' => $now, 'fingerprint' => 'fp-a', 'claimed_at' => (string) $now],
            ['stored_at' => $now, 'fingerprint' => 'fp-a', 'claimed_at' => 0],
            ['stored_at' => $now, 'fingerprint' => 'fp-a', 'response' => 'ok'],
            ['stored_at' => $now, 'fingerprint' => 'fp-a', 'indeterminate' => 1],
            ['stored_at' => $now, 'fingerprint' => 'fp-a', 'claimed_at' => -5],
        ];
        $pairs = [];
        foreach ($records as $record) {
            foreach (self::everyStoreCall() as $call) {
                if ($call['op'] !== 'age') {
                    $pairs[] = [$record, $call];
                }
            }
        }
        $checked = Property::exhaust(
            'a key whose record is there and says no state is spent: it is claimed by nobody, replays nothing, and stays as it is',
            $pairs,
            function (array $pair): void {
                [$record, $call] = $pair;
                $w = $this->world();
                self::force($w, 'key-a', $record);
                $before = file_get_contents(self::path($w, 'key-a'));
                self::assertSame('unreadable', self::stateOf(self::raw($w, 'key-a')));
                $fp = $call['fp'] ?? '';
                $answer = match ($call['op']) {
                    'claim' => $w->store->claimIdempotent(self::SCOPE, 'key-a', $fp)->answer->value,
                    'lookup' => $w->store->lookupIdempotent(self::SCOPE, 'key-a', $fp)['state'],
                    'put' => $w->store->putIdempotent(self::SCOPE, 'key-a', $call['response'], $fp),
                    'release' => $w->store->releaseIdempotent(self::SCOPE, 'key-a'),
                    'mark' => $w->store->markIdempotentIndeterminate(self::SCOPE, 'key-a'),
                };
                self::assertSame($before, file_get_contents(self::path($w, 'key-a')), $call['op'] . ' wrote over a record it could not read');
                if ($call['op'] === 'claim') {
                    self::assertContains($answer, ['indeterminate', 'mismatch'], 'a record that could not be read was claimed or replayed');
                } elseif ($call['op'] === 'lookup') {
                    self::assertContains($answer, ['miss', 'mismatch']);
                }
            }
        );
        self::assertSame(11 * 11, $checked);
    }

    // ─── The protocol of a create (SEQ-A-34 to 36) ────────────────────

    /**
     * One create under a key: what it answered, or what it threw.
     *
     * @return array{returned?: array<string, mixed>, threw?: \Throwable}
     */
    private static function create(SteppedLedgerStore $store, int $body, \Closure $op): array
    {
        try {
            return ['returned' => (new IdempotentCreate($store, 7))('campaigns', ['name' => 'body-' . $body], $op)];
        } catch (\Throwable $e) {
            return ['threw' => $e];
        }
    }

    /** What a create's own operation does: 'ok', 'fail' (nothing written) or 'committed' (written, then failed). */
    private static function operationThat(string $how, \stdClass $w, string $key, array $response): \Closure
    {
        return static function () use ($how, $w, $key, $response): array {
            $w->inside = ($w->inside ?? 0) + 1;
            self::assertSame(1, $w->inside, 'two requests ran the operation of one key at once');
            Interleavings::step('operation');
            $w->inside--;
            if ($how === 'fail') {
                throw new ValidationException('name is required');
            }
            $w->landed[$key] = ($w->landed[$key] ?? 0) + 1;
            if ($how === 'committed') {
                throw new WriteCommittedException('campaign', new \RuntimeException('the read-back failed'));
            }

            return $response;
        };
    }

    /** @param array<string, mixed> $op */
    private function applyCreate(\stdClass $w, array $op): void
    {
        $before = [];
        foreach (self::KEYS as $k) {
            $before[$k] = self::stateOf(self::raw($w, $k));
        }
        $key = $op['key'];
        $m = $w->keys[$key] ?? ['s' => 'free'];
        if ($op['op'] === 'age') {
            if ($m['s'] === 'claimed') {
                self::age($w, $key);
                $w->keys[$key]['old'] = true;
            }
            $this->assertRecordsMatchTheModel($w, $before);

            return;
        }
        $fp = ServerStateStore::idempotencyFingerprint('create:campaigns', ['name' => 'body-' . $op['body']]);
        $response = ['data' => ['id' => $op['id']]];
        $w->store->failBefore = [];
        $w->store->failAfter = [];
        if ($op['how'] === 'put-fails') {
            $w->store->failBefore['putIdempotent'] = new \RuntimeException('the key could not be recorded');
        } elseif ($op['how'] === 'put-lands-and-fails') {
            $w->store->failAfter['putIdempotent'] = new \RuntimeException('the key was recorded and the write said otherwise');
        }
        $how = in_array($op['how'], ['fail', 'committed'], true) ? $op['how'] : 'ok';
        $ran = $w->landed[$key] ?? 0;
        RequestContext::setHeaders(['Idempotency-Key' => $key]);
        $out = self::create($w->store, $op['body'], self::operationThat($how, $w, $key, $response));
        RequestContext::reset();
        $w->store->failBefore = [];
        $w->store->failAfter = [];

        [$answer, $next] = self::modelClaim($m, $fp);
        if ($answer !== IdempotencyAnswer::Claimed) {
            self::assertSame($ran, $w->landed[$key] ?? 0, 'a key that was not free ran its operation');
        }
        switch ($answer) {
            case IdempotencyAnswer::Mismatch:
                self::assertInstanceOf(ValidationException::class, $out['threw'] ?? null);
                self::assertSame(ErrorCode::IDEMPOTENCY_KEY_REUSED, $out['threw']->errorCode());
                break;
            case IdempotencyAnswer::Replay:
                // The same answer for ever (SEQ-A-34).
                self::assertSame($m['response'] + ['idempotent_replay' => true], $out['returned'] ?? null);
                break;
            case IdempotencyAnswer::InFlight:
            case IdempotencyAnswer::Indeterminate:
                self::assertInstanceOf(ConflictException::class, $out['threw'] ?? null);
                self::assertSame(
                    $answer === IdempotencyAnswer::InFlight ? ErrorCode::IDEMPOTENCY_IN_FLIGHT : ErrorCode::IDEMPOTENCY_INDETERMINATE,
                    $out['threw']->errorCode()
                );
                break;
            case IdempotencyAnswer::Claimed:
                $next = match ($op['how']) {
                    'ok', 'put-lands-and-fails' => ['s' => 'committed', 'fp' => $fp, 'response' => $response],
                    'fail' => ['s' => 'free'],
                    // Written and not recorded: spent, never free (CLAUDE.md #13).
                    'committed', 'put-fails' => ['s' => 'indeterminate', 'fp' => $fp],
                };
                if (!in_array($op['how'], ['fail', 'committed'], true)) {
                    // The operation wrote: the request is answered with what it made (CLAUDE.md #13).
                    // When its key's record failed, the answer says so (SEQ-A-36).
                    $said = str_starts_with($op['how'], 'put-') ? ['not_recorded' => ['idempotency_key']] : [];
                    self::assertSame($response + $said, $out['returned'] ?? null, ($out['threw'] ?? null)?->getMessage() ?? '');
                } else {
                    self::assertArrayHasKey('threw', $out);
                }
                break;
            default:
                self::fail('a create was answered ' . $answer->value);
        }
        $w->keys[$key] = $next;
        $this->assertRecordsMatchTheModel($w, $before, false);
        self::assertLessThanOrEqual(1, $w->landed[$key] ?? 0, "the operation of $key wrote more than once");
    }

    public function testEverySequenceOfCreatesWritesOncePerKeyAndAnswersASpentKeyTheSame(): void
    {
        $hows = ['ok', 'ok', 'fail', 'fail', 'committed', 'put-fails', 'put-lands-and-fails'];
        Property::forAllSequences(
            'under one Idempotency-Key the operation writes at most once, and a spent key answers the same for ever',
            fn (): \stdClass => $this->world(),
            static fn (Randomizer $r): array => $r->getInt(0, 7) === 0
                ? ['op' => 'age', 'key' => self::KEYS[$r->getInt(0, 1)]]
                : [
                    'op' => 'create', 'key' => self::KEYS[$r->getInt(0, 1)], 'body' => $r->getInt(0, 1),
                    'how' => $hows[$r->getInt(0, count($hows) - 1)], 'id' => $r->getInt(1, 9),
                ],
            fn (\stdClass $w, array $op) => $this->applyCreate($w, $op),
            300,
            12
        );
        $this->addToAssertionCount(1);
    }

    // ─── Two requests under one key: every schedule (SEQ-A-37) ────────

    /** @return array<string, array{array{int, string}, array{int, string}}> body and operation of each request */
    public static function twoRequests(): array
    {
        $cases = [];
        foreach (['ok', 'fail', 'committed'] as $a) {
            foreach (['ok', 'fail', 'committed'] as $b) {
                $cases["one body: $a and $b"] = [[0, $a], [0, $b]];
            }
        }
        $cases['two bodies: ok and ok'] = [[0, 'ok'], [1, 'ok']];
        $cases['two bodies: fail and ok'] = [[0, 'fail'], [1, 'ok']];

        return $cases;
    }

    /**
     * @dataProvider twoRequests
     * @param array{int, string} $a
     * @param array{int, string} $b
     */
    public function testTwoRequestsUnderOneKeyWriteOnceInEverySchedule(array $a, array $b): void
    {
        RequestContext::setHeaders(['Idempotency-Key' => 'key-a']);
        $requests = ['a' => $a, 'b' => $b];
        $count = Interleavings::explore(
            'of two requests under one Idempotency-Key at most one writes, one at a time holds the key, and the other is told so',
            function (): \stdClass {
                $w = $this->world();
                $w->stores = ['a' => new SteppedLedgerStore($w->dir), 'b' => new SteppedLedgerStore($w->dir)];

                return $w;
            },
            static function (\stdClass $w) use ($requests): array {
                $actors = [];
                foreach ($requests as $name => [$body, $how]) {
                    $op = self::operationThat($how, $w, 'key-a', ['data' => ['by' => $name]]);
                    $actors[$name] = static fn (): array => self::create($w->stores[$name], $body, $op);
                }

                return $actors;
            },
            static function (\stdClass $w, array $outcomes) use ($requests): void {
                $record = self::raw($w, 'key-a');
                self::assertRecordHoldsItsStatesFacts($record, 'key-a');
                $landed = $w->landed['key-a'] ?? 0;
                self::assertLessThanOrEqual(1, $landed, 'both requests wrote');
                $state = self::stateOf($record);
                $answered = [];
                foreach ($outcomes as $name => $outcome) {
                    $out = $outcome['returned'];
                    if (isset($out['threw'])) {
                        $e = $out['threw'];
                        $answered[$name] = match (true) {
                            $e instanceof WriteCommittedException => 'wrote, then failed',
                            $e instanceof ConflictException => $e->errorCode(),
                            $e instanceof ValidationException && $e->errorCode() === ErrorCode::IDEMPOTENCY_KEY_REUSED => 'reused',
                            $e instanceof ValidationException => 'failed',
                            default => throw $e,
                        };
                    } else {
                        $answered[$name] = isset($out['returned']['idempotent_replay']) ? 'replayed' : 'wrote';
                    }
                }
                $wrote = array_keys(array_filter($answered, static fn (string $s): bool => str_starts_with($s, 'wrote')));
                self::assertCount($landed, $wrote, 'a write was answered as none, or none as a write: ' . json_encode($answered));
                // What the key says afterwards is what the request that wrote left.
                $expected = match (true) {
                    $landed === 0 => 'free',
                    $answered[$wrote[0]] === 'wrote' => 'committed',
                    default => 'indeterminate',
                };
                self::assertSame($expected, $state, json_encode($answered));
                foreach ($answered as $name => $said) {
                    if ($said === 'replayed') {
                        self::assertSame($record['response'], array_diff_key($outcomes[$name]['returned']['returned'], ['idempotent_replay' => 1]));
                        self::assertSame($requests[$name][0], $requests[$wrote[0]][0], 'a request was answered another request\'s response');
                    }
                    if ($said === 'reused') {
                        self::assertNotSame($requests['a'][0], $requests['b'][0], 'one request was told its key was another\'s');
                    }
                }
            }
        );
        self::assertGreaterThanOrEqual(6, $count);
    }

    // ─── Retention (SEQ-A-38) ─────────────────────────────────────────

    public function testAClaimThatIsStillHeldIsNotForgottenForTheShardsOtherKeys(): void
    {
        $w = $this->world();
        $shard = substr(sha1('held'), 0, 2);
        $others = [];
        for ($i = 0; count($others) < 520; $i++) {
            if (substr(sha1('other-' . $i), 0, 2) === $shard) {
                $others[] = 'other-' . $i;
            }
        }
        self::assertSame(IdempotencyAnswer::Claimed, $w->store->claimIdempotent(self::SCOPE, 'held', 'fp-a')->answer);
        foreach ($others as $other) {
            $w->store->putIdempotent(self::SCOPE, $other, ['data' => []], 'fp');
        }

        // The request holding 'held' is still running; its retry arrives.
        self::assertSame(
            IdempotencyAnswer::InFlight,
            $w->store->claimIdempotent(self::SCOPE, 'held', 'fp-a')->answer,
            'a key held by a running request was given to a second one'
        );
    }
}
