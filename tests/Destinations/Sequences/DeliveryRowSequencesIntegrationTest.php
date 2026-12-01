<?php

declare(strict_types=1);

namespace Tests\Destinations\Sequences;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DeliveryRows;
use Prosper202\Destinations\DeliveryStatus;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\SendResult;
use Prosper202\Destinations\WithheldFor;
use Random\Randomizer;
use Tests\Apps\Android\AndroidDatabase;
use Tests\Support\Property;

/**
 * Sequences of every operation DeliveryRows exposes, and a destination's
 * delete, against a real server: after each one the table is what the
 * reference model says (DeliveryModel), the operation's answer is the
 * model's, and the rules of DeliveryFacts hold of the table itself.
 *
 * Operations are generated with picks that are resolved against the rows
 * there are when the operation runs, so a sequence stays meaningful when the
 * shrinker drops operations from it: a stale claim, another account, a row
 * that does not exist and a move the table refuses are all among them.
 *
 * @group integration
 */
final class DeliveryRowSequencesIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    private const UNKNOWN = 'sending';
    /** [user, destination]: two of one account and one of another. */
    private const DESTINATIONS = [[1, 10], [1, 11], [2, 20]];
    private const FINISHES = [DeliveryStatus::Sent, DeliveryStatus::Failed, DeliveryStatus::Withheld, DeliveryStatus::Cancelled];
    /** A planted claim's token, and one no claim holds. */
    private const CLAIMED = 4242;
    private const STALE = 777;
    private const OPERATOR = SendResult::FOR_OPERATOR . 'connect the account';

    protected function setUp(): void
    {
        $this->databaseSetUp();
        self::reset();
    }

    private static function reset(): void
    {
        self::fixture('DELETE FROM 202_destination_deliveries');
        self::fixture('DELETE FROM 202_destinations');
        foreach (self::DESTINATIONS as [$user, $destination]) {
            self::fixture("INSERT INTO 202_destinations SET destination_id=$destination, user_id=$user, type='ga4', name='d$destination', enabled=1,
                settings='{}', credentials='', created_at=1, updated_at=1");
        }
    }

    /** @param array<string, mixed> $row */
    private static function plant(int $id, array $row): void
    {
        $text = static fn (?string $v): string => $v === null ? 'NULL' : "'" . self::$db->real_escape_string($v) . "'";
        $int = static fn (?int $v): string => $v === null ? 'NULL' : (string) $v;
        self::fixture("INSERT INTO 202_destination_deliveries SET delivery_id=$id, user_id={$row['user']}, destination_id={$row['destination']},
            conv_id=" . $int($row['conv']) . ", kind='{$row['kind']}', status='{$row['status']}', attempts={$row['attempts']}, claim_token=" . $int($row['claim']) . ", next_attempt_at={$row['next']},
            last_status_code=" . $int($row['code']) . ', last_error=' . $text($row['error']) . ', sent_at=' . $int($row['sent_at']) . ", created_at={$row['created']}");
    }

    /**
     * One operation on the real owner and on the model, compared.
     *
     * @param array{0: string, 1?: mixed, 2?: mixed, 3?: mixed, 4?: mixed, 5?: mixed, 6?: mixed} $op resolved: every argument is a value
     * @param array<int, bool> $deleted the model's deleted destinations, written by a delete
     */
    private static function step(DeliveryModel $model, array $op, array &$deleted, string $what): void
    {
        $conn = new Connection(self::$db);
        $rows = new DeliveryRows($conn);
        $before = DeliveryFacts::read(self::$db);
        self::assertSame($model->rows, $before, "$what: the model and the table agree before the operation");
        $kind = $op[0];
        $a = array_slice($op, 1);
        $liveBefore = $kind === 'delete' && self::live($a[0], $a[1]);
        $token = null;
        $real = static fn (): mixed => match ($kind) {
            'queue' => $rows->queue($a[0], $a[1], $a[2], $a[3]),
            'claim' => $rows->claim($a[0], $a[1], $a[2], $a[3]),
            'wait' => $rows->wait($a[0], $a[1], $a[2], new SendResult(false, true, $a[3], $a[4], [], [], $a[5]), $a[5]),
            'retryLater' => $rows->retryLater($a[0], $a[1], $a[2], $a[3], $a[4], null),
            'finish' => $rows->finish($a[0], $a[1], $a[2], $a[3], $a[4], $a[5], null, $a[6]),
            'resendOne' => $rows->resendOne($a[0], $a[1], $a[2], $a[3]),
            'resendAll' => $rows->resendAll($a[0], $a[1], $a[2], $a[3], $a[4], $a[5]),
            'release' => $rows->release($a[0], WithheldFor::NoCurrency, $a[1]),
            'cancel' => $rows->cancelForDeletedDestination($a[0], $a[1]),
            'holdUntil' => $rows->holdUntil($a[0], $a[1], $a[2], $a[3], $a[4]),
            'makeDue' => $rows->makeDue($a[0], $a[1], $a[2]),
            'delete' => (new DestinationStore($conn))->delete($a[0], $a[1], $a[2]),
        };
        $expected = static function () use ($kind, $a, $model, &$deleted, &$token): mixed {
            return match ($kind) {
            'queue' => $model->queue($a[0], $a[1], $a[2], $a[3], (int) self::$db->query('SELECT COALESCE(MAX(delivery_id), 0) FROM 202_destination_deliveries')->fetch_row()[0]),
            'claim' => $model->claim($a[0], $a[1], $a[2], $a[3], $token),
            'wait' => $model->wait($a[0], $a[1], $a[2], $a[3], $a[4], $a[5]),
            'retryLater' => $model->retryLater($a[0], $a[1], $a[2], $a[3], $a[4]),
            'finish' => $model->finish($a[0], $a[1], $a[2], $a[3], $a[4], $a[5], $a[6]),
            'resendOne' => $model->resendOne($a[0], $a[1], $a[2], $a[3]),
            'resendAll' => $model->resendAll($a[0], $a[1], $a[2], $a[3], $a[4], $a[5]),
            'release' => $model->release($a[0], WithheldFor::NoCurrency, $a[1]),
            'cancel' => $model->cancelForDeletedDestination($a[0], $a[1]),
            'holdUntil' => $model->holdUntil($a[0], $a[1], $a[2], $a[3], $a[4]),
            'makeDue' => $model->makeDue($a[0], $a[1], $a[2]),
            'delete' => (static function () use ($model, $a, &$deleted): bool {
                if (!in_array([$a[0], $a[1]], self::DESTINATIONS, true) || isset($deleted[$a[1]])) {
                    return false;
                }
                $deleted[$a[1]] = true;
                $model->cancelForDeletedDestination($a[0], $a[1]);

                return true;
            })(),
            };
        };
        [$answer, $threw] = self::outcome($real);
        // The model is told the token the claim drew (an arrow fn could not hand it out: it captures by value).
        $token = $kind === 'claim' && is_int($answer) ? $answer : null;
        [$modelAnswer, $modelThrew] = self::outcome($expected);
        if ($kind === 'claim') {
            // The claim answers its token; the model whether there was one.
            $answer = $answer !== null;
        }
        $after = DeliveryFacts::read(self::$db);

        if ($threw !== null || $modelThrew !== null) {
            self::assertNotNull($threw, "$what: the model refuses this (" . ($modelThrew ?? '') . ') and the owner answered ' . var_export($answer, true));
            self::assertNotNull($modelThrew, "$what: the owner threw $threw and the model answers " . var_export($modelAnswer, true));
            self::assertSame($before, $after, "$what: an operation that threw ($threw) changed the table");
            self::assertSame($modelThrew, $threw, "$what: what was thrown");
            $model->rows = $before;

            return;
        }
        self::assertSame($modelAnswer, $answer, "$what: the answer");
        self::assertSame($model->rows, $after, "$what: the table after");
        DeliveryFacts::now($after, [self::UNKNOWN]);
        $moves = DeliveryFacts::between($before, $after, match ($kind) {
            'claim' => [DeliveryFacts::CLAIM],
            'wait' => [DeliveryFacts::WAIT],
            'makeDue' => [DeliveryFacts::MAKE_DUE],
            default => [],
        }, $what);

        // The answer agrees with what was stored (CLAUDE.md #13), asked of the table and not of the model.
        $changed = array_keys(array_filter($after, static fn (array $row, int $id): bool => ($before[$id] ?? null) !== $row, ARRAY_FILTER_USE_BOTH));
        $named = match ($kind) {
            'claim', 'wait', 'retryLater', 'finish' => $a[1],
            'resendOne' => $a[2],
            default => null,
        };
        if ($named !== null) {
            self::assertSame([], array_values(array_diff($changed, [$named])), "$what: a row the operation did not name was written");
        }
        foreach ($changed as $id) {
            if ($kind !== 'queue') {
                self::assertSame($a[0], $after[$id]['user'], "$what: a row of another account was written");
            }
            if (in_array($kind, ['resendOne', 'resendAll', 'cancel', 'holdUntil', 'makeDue', 'delete'], true)) {
                self::assertSame($a[1], $after[$id]['destination'], "$what: a row of another destination was written");
            }
        }
        match ($kind) {
            'queue' => self::assertSame($answer, count($after) - count($before), "$what: queued says how many rows were added"),
            'claim', 'wait', 'finish' => self::assertSame($answer, $changed === [$named], "$what: true exactly when the row was written"),
            'retryLater' => self::assertSame($answer, $changed === [$named] && ($before[$named]['claim'] ?? null) === $a[2] && $after[$named]['claim'] === null
                && $after[$named]['status'] === DeliveryStatus::Pending->value, "$what: true exactly when the row was this claim's and its answer ended the claim"),
            'resendOne', 'resendAll', 'release', 'cancel' => self::assertSame($answer, count($moves), "$what: the count is the rows that moved"),
            'delete' => self::assertSame($answer, $liveBefore && !self::live($a[0], $a[1]), "$what: true exactly when this delete is the one that deleted it"),
            default => null,
        };
        if ($kind === 'claim' && $answer) {
            self::assertGreaterThanOrEqual($a[3] + 60, $after[$named]['next'], "$what: a claimed row is not due again inside the first backoff");
        }
        if ($kind === 'delete' && $answer) {
            foreach ($after as $id => $row) {
                self::assertFalse($row['destination'] === $a[1] && $row['status'] === DeliveryStatus::Pending->value, "$what: delivery $id is still pending for a deleted destination");
            }
        }
    }

    private static function live(int $user, int $destination): bool
    {
        return self::$db->query("SELECT 1 FROM 202_destinations WHERE destination_id = $destination AND user_id = $user AND deleted_at IS NULL")->fetch_row() !== null;
    }

    /** @return array{0: mixed, 1: ?string} the answer, or the class of what was thrown */
    private static function outcome(callable $run): array
    {
        try {
            return [$run(), null];
        } catch (\Throwable $e) {
            return [null, $e::class];
        }
    }

    /** The operations from one stored state: every one the owner has, each held to the row's claim, a stale one and none. */
    private static function operationsOn(int $id, int $attempts, int $now): \Generator
    {
        foreach ([1, 2] as $user) {
            yield ['queue', $user, 10, 500, $now];
            foreach ([$attempts, $attempts + 1, max(0, $attempts - 1)] as $claim) {
                yield ['claim', $user, $id, $claim, $now];
            }
            foreach ([self::CLAIMED, self::STALE] as $claim) {
                yield ['wait', $user, $id, $claim, 429, 'wait', $now + 30];
                yield ['retryLater', $user, $id, $claim, 503, 'busy'];
            }
            foreach (self::FINISHES as $to) {
                foreach ([null, self::CLAIMED, self::STALE] as $claim) {
                    yield ['finish', $user, $id, $to, $claim, 400, $to === DeliveryStatus::Sent ? '' : 'why', $now];
                }
            }
            yield ['finish', $user, $id, DeliveryStatus::Pending, null, null, '', $now];
            foreach ([10, 11] as $destination) {
                yield ['resendOne', $user, $destination, $id, $now];
                foreach (DeliveryStatus::cases() as $from) {
                    yield ['resendAll', $user, $destination, $from, 0, 10, $now];
                }
                yield ['cancel', $user, $destination];
                yield ['holdUntil', $user, $destination, $now + 500, 401, self::OPERATOR];
                yield ['makeDue', $user, $destination, $now];
                yield ['delete', $user, $destination, $now];
            }
            yield ['resendAll', $user, 10, DeliveryStatus::Failed, $now + 1, 10, $now];
            yield ['release', $user, $now];
        }
        yield ['claim', 1, $id + 1000, $attempts, $now];
        yield ['finish', 1, $id + 1000, DeliveryStatus::Sent, null, 204, '', $now];
        yield ['resendOne', 1, 10, $id + 1000, $now];
    }

    /**
     * Every operation from a row forced into every state, a stored value no
     * case names among them: (6 statuses) x (never tried, tried three times;
     * a waiting row also tried three times with its send out) x (no reason,
     * the reason a release looks for, a wait for the operator) x (due, not
     * due) x the operations above.
     */
    public function testEveryOperationFromEveryStoredState(): void
    {
        $now = 1_800_000_000;
        $domain = (static function () use ($now): \Generator {
            foreach ([...DeliveryStatus::values(), self::UNKNOWN] as $status) {
                $tries = [[0, null], [3, null]];
                if (in_array($status, [DeliveryStatus::Pending->value, self::UNKNOWN], true)) {
                    $tries[] = [3, self::CLAIMED];
                }
                foreach ($tries as [$attempts, $claim]) {
                    foreach ([null, WithheldFor::NoCurrency->value, self::OPERATOR] as $error) {
                        foreach ([$now - 10, $now + 100] as $next) {
                            foreach (self::operationsOn(7, $attempts, $now) as $op) {
                                yield ['status' => $status, 'attempts' => $attempts, 'claim' => $claim, 'error' => $error, 'next' => $next, 'op' => $op];
                            }
                        }
                    }
                }
            }
        })();

        $checked = Property::exhaust('every owner operation from every stored state leaves what the model says', $domain, static function (array $case): void {
            self::reset();
            $model = new DeliveryModel();
            $row = ['user' => 1, 'destination' => 10, 'conv' => 500, 'kind' => 'conversion', 'status' => $case['status'], 'attempts' => $case['attempts'],
                'claim' => $case['claim'], 'next' => $case['next'], 'code' => null, 'error' => $case['error'], 'sent_at' => $case['status'] === 'sent' ? 1_799_999_000 : null, 'created' => 1_799_990_000];
            // The bystanders: the same conversion at the account's other destination, and another account's row.
            foreach ([7 => $row, 8 => array_replace($row, ['destination' => 11, 'status' => 'pending', 'attempts' => 0, 'claim' => null, 'sent_at' => null]),
                9 => array_replace($row, ['user' => 2, 'destination' => 20, 'status' => 'failed', 'claim' => null, 'sent_at' => null])] as $id => $r) {
                self::plant($id, $r);
                $model->put($id, $r);
            }
            $deleted = [];
            self::step($model, $case['op'], $deleted, $case['status'] . '/' . $case['attempts'] . '/' . ($case['claim'] ?? '-') . ' ' . $case['op'][0]);
        });

        self::assertSame((6 * 2 + 2) * 3 * 2 * 89, $checked);
    }

    /** @return array{0: string, 1: list<int>} an operation's kind and its picks */
    private static function generate(Randomizer $r): array
    {
        $kinds = ['queue', 'queue', 'claim', 'claim', 'claim', 'wait', 'retryLater', 'finish', 'finish', 'finish', 'resendOne', 'resendAll',
            'release', 'cancel', 'holdUntil', 'makeDue', 'delete', 'tick'];

        return [$kinds[$r->getInt(0, count($kinds) - 1)], [$r->getInt(0, 99), $r->getInt(0, 99), $r->getInt(0, 99), $r->getInt(0, 99), $r->getInt(0, 99)]];
    }

    /**
     * Picks made into arguments, against the rows there are now. Most name a
     * real row, its account and the claim it holds; some do not.
     *
     * @param array{0: string, 1: list<int>} $op
     * @return array<int, mixed>
     */
    private static function resolve(array $op, DeliveryModel $model, int $now): array
    {
        [$kind, $p] = $op;
        $ids = array_keys($model->rows);
        $id = $ids === [] || $p[0] % 10 === 9 ? 9000 + $p[0] : $ids[$p[0] % count($ids)];
        $row = $model->rows[$id] ?? ['user' => 1, 'destination' => 10, 'attempts' => 0, 'claim' => null];
        $user = $p[1] % 8 === 7 ? 3 - $row['user'] : $row['user'];
        $claim = max(0, $row['attempts'] + [0, 0, 0, 0, -1, 1][$p[2] % 6]);
        // Most answers name the row's own claim; some a claim no longer the row's.
        $token = $p[2] % 6 < 4 && $row['claim'] !== null ? $row['claim'] : self::STALE;
        [$dUser, $destination] = self::DESTINATIONS[$p[0] % 3];
        // A conversion is queued only for a destination its account owns: both callers read the destination under the account.
        $owner = $dUser;
        $dUser = $p[1] % 8 === 7 ? 3 - $dUser : $dUser;
        $reasons = ['', 'no', WithheldFor::NoCurrency->value, str_repeat('é', 300), self::OPERATOR];

        return match ($kind) {
            'queue' => ['queue', $owner, $destination, 500 + $p[3] % 3, $now],
            'claim' => ['claim', $user, $id, $claim, $now],
            'wait' => ['wait', $user, $id, $token, 429, $reasons[$p[3] % 5], $now + $p[4] * 10 - 200],
            'retryLater' => ['retryLater', $user, $id, $token, [503, null][$p[4] % 2], $reasons[$p[3] % 5]],
            'finish' => ['finish', $user, $id, [...self::FINISHES, DeliveryStatus::Sent, DeliveryStatus::Withheld, DeliveryStatus::Pending][$p[3] % 7],
                [null, $token, $token][$p[4] % 3], [null, 204, 400][$p[4] % 3], $reasons[$p[2] % 4], $now],
            'resendOne' => ['resendOne', $user, $p[2] % 6 === 5 ? 11 : $row['destination'], $id, $now],
            'resendAll' => ['resendAll', $dUser, $destination, DeliveryStatus::cases()[$p[3] % 5 === 4 ? $p[4] % 5 : 2 + $p[3] % 2], $p[2] % 4 === 3 ? $now - 50 : 0, 1 + $p[4] % 3, $now],
            'release' => ['release', $dUser, $now],
            'cancel' => ['cancel', $dUser, $destination],
            'holdUntil' => ['holdUntil', $dUser, $destination, $now + $p[3] * 10 - 300, [401, null][$p[4] % 2], self::OPERATOR],
            'makeDue' => ['makeDue', $dUser, $destination, $now],
            'delete' => ['delete', $dUser, $destination, $now],
        };
    }

    public function testSequencesOfOwnerOperationsLeaveWhatTheModelSays(): void
    {
        Property::forAllSequences(
            'after every operation of DeliveryRows the table is the model\'s, the answer is the model\'s, and the lifecycle\'s side facts hold',
            static function (): \ArrayObject {
                self::reset();

                return new \ArrayObject(['model' => new DeliveryModel(), 'now' => 1_800_000_000, 'deleted' => []]);
            },
            static fn (Randomizer $r, int $i): array => self::generate($r),
            static function (\ArrayObject $world, array $op, int $i): void {
                if ($op[0] === 'tick') {
                    $world['now'] += [1, 59, 61, 3600][$op[1][0] % 4];

                    return;
                }
                $resolved = self::resolve($op, $world['model'], $world['now']);
                $deleted = $world['deleted'];
                self::step($world['model'], $resolved, $deleted, 'operation ' . ($i + 1) . ' (' . $resolved[0] . ')');
                $world['deleted'] = $deleted;
            },
            150,
            25
        );
        $this->addToAssertionCount(1);
    }
}
