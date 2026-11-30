<?php

declare(strict_types=1);

namespace Tests\AdPlatforms;

use PHPUnit\Framework\TestCase;
use Prosper202\AdPlatforms\AdConnectionStatus;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\Database\Connection;
use Random\Randomizer;
use Tests\Apps\Android\AndroidDatabase;
use Tests\Support\StatementSchedules;
use Tests\Support\Property;
use Tests\Support\SteppedActors;

/**
 * Sequences of everything AdConnectionStore does to a connection's status,
 * against a model kept beside the table: AdConnectionStatus::next(), and
 * what travels with a status (the error shown and when the key was last
 * checked). Then every operation from every stored status, one no case
 * names included, and two writers at once under every order of their
 * statements.
 *
 * What is held (documentation/invariants/seq-c-attribution.md, SEQC-A*): a
 * stored status is one the enum names and changes by a listed move; another
 * account's call and a call on a deleted connection write nothing; a check
 * the platform did not answer leaves the status; keyAnswered() answers true
 * exactly when it undid a refusal; and what recordCheck() answers is whether
 * the connection is there, which is not whether the check was recorded.
 *
 * @group integration
 */
final class AdConnectionStatusSequencesIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUpBeforeClass as private openDatabase;
        tearDownAfterClass as private closeDatabase;
        setUp as private resetDatabase;
    }
    use SteppedActors;

    private const ACCOUNT = ['ref' => 'adacct_123', 'name' => 'Northwind', 'currency' => 'USD', 'timezone' => 'America/New_York'];
    private const MISSING = 900000;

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
    }

    /** @return \ArrayObject<string, mixed> the model: connections by id */
    private function freshWorld(): \ArrayObject
    {
        self::restActors();
        self::fixture('DELETE FROM 202_ad_connections');
        self::fixture("DELETE FROM 202_deployment_secrets WHERE secret_name = 'ad_connection_credential'");

        return new \ArrayObject(['rows' => [], 'clock' => 100]);
    }

    /** @return array<int, array{status: string, error: ?string, checked: int, name: string, deleted: bool}> */
    private static function stored(): array
    {
        $out = [];
        foreach (self::$db->query('SELECT connection_id, status, last_error, checked_at, name, deleted_at FROM 202_ad_connections ORDER BY connection_id')->fetch_all(MYSQLI_ASSOC) as $row) {
            $out[(int) $row['connection_id']] = ['status' => (string) $row['status'], 'error' => $row['last_error'], 'checked' => (int) $row['checked_at'],
                'name' => (string) $row['name'], 'deleted' => $row['deleted_at'] !== null];
        }

        return $out;
    }

    /** @return list<mixed> */
    private static function operation(Randomizer $r): array
    {
        $ref = $r->getInt(0, 3);
        $user = $r->getInt(0, 5) === 0 ? 2 : 1;

        return match ($r->getInt(0, 12)) {
            0, 1 => ['create'],
            2, 3, 4, 5 => ['recordCheck', $user, $ref, ['connected', 'key_refused'][$r->getInt(0, 1)], [null, 'same', 'same', 'other'][$r->getInt(0, 3)]],
            6, 7 => ['recordUnansweredCheck', $user, $ref],
            8, 9, 10 => ['keyAnswered', $user, $ref],
            11 => ['delete', $user, $ref],
            12 => ['age', $ref],
        };
    }

    public function testTheTableIsTheLifecyclesAfterEveryOperationOfASequence(): void
    {
        Property::forAllSequences(
            'an ad connection\'s status moves only as AdConnectionStatus says, and only for its own account while it is not deleted',
            fn (): \ArrayObject => $this->freshWorld(),
            static fn (Randomizer $r, int $i): array => self::operation($r),
            function (\ArrayObject $world, array $op): void {
                $this->apply($world, $op, self::$db);
            },
            150,
            14
        );
    }

    /**
     * What the lifecycle says an operation leaves and answers.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<mixed> $op
     * @return array{0: array<int, array<string, mixed>>, 1: mixed}
     */
    private static function expect(array $rows, array $op, int $id, int $now): array
    {
        $row = $rows[$id] ?? null;
        $there = $row !== null && !$row['deleted'] && ($op[1] ?? 1) === 1;
        $named = $row !== null && AdConnectionStatus::tryFrom($row['status']) !== null;
        switch ($op[0]) {
            case 'recordCheck':
                // Recorded for a status the enum names, and, when the account is described, only for the connection's own.
                if ($there && $named && $op[4] !== 'other') {
                    $error = $op[3] === 'key_refused' ? 'refused at ' . $now : null;
                    $rows[$id] = array_replace($row, ['status' => $op[3], 'error' => $error, 'checked' => $now], $op[4] === 'same' ? ['name' => 'Northwind ' . $now] : []);
                }

                return [$rows, $there];
            case 'recordUnansweredCheck':
                if ($there) {
                    $rows[$id] = array_replace($row, ['error' => 'no answer at ' . $now, 'checked' => $now]);
                }

                return [$rows, $there];
            case 'keyAnswered':
                $undone = $there && $row['status'] === AdConnectionStatus::KeyRefused->value;
                if ($undone) {
                    $rows[$id] = array_replace($row, ['status' => 'connected', 'error' => null, 'checked' => $now]);
                }

                return [$rows, $undone];
            case 'delete':
                if ($there) {
                    $rows[$id]['deleted'] = true;
                }

                return [$rows, $there];
        }
        throw new \LogicException('no such operation');
    }

    /** @param list<mixed> $op */
    private static function call(AdConnectionStore $store, array $op, int $id, int $now): mixed
    {
        $account = match ($op[4] ?? null) {
            'same' => ['name' => 'Northwind ' . $now] + self::ACCOUNT,
            'other' => ['ref' => 'adacct_999', 'name' => 'Another'] + self::ACCOUNT,
            default => null,
        };

        return match ($op[0]) {
            'recordCheck' => $store->recordCheck($op[1], $id, $account, AdConnectionStatus::from($op[3]), $op[3] === 'key_refused' ? 'refused at ' . $now : null, $now),
            'recordUnansweredCheck' => $store->recordUnansweredCheck($op[1], $id, 'no answer at ' . $now, $now),
            'keyAnswered' => $store->keyAnswered($op[1], $id, $now),
            'delete' => $store->delete($op[1], $id, $now),
        };
    }

    /**
     * @param \ArrayObject<string, mixed> $world
     * @param list<mixed> $op
     */
    private function apply(\ArrayObject $world, array $op, \mysqli $on): void
    {
        $rows = $world['rows'];
        $before = self::stored();
        self::assertSame($rows, $before, 'the model and the table agree before the operation');
        $now = $world['clock'] = $world['clock'] + 100;
        $ids = array_keys($rows);
        $store = new AdConnectionStore(new Connection($on));

        if ($op[0] === 'create') {
            // One connection an ad account: the next is refused by name while the first is not deleted.
            $live = array_filter($rows, static fn (array $row): bool => !$row['deleted']);
            try {
                $id = (int) $store->create(1, 'openai_ads', null, self::ACCOUNT, ['advertiser_api_key' => 'sk-ads-live-Z9q7Xc2Vb8Nm4Lk1'], $now)['connection_id'];
                self::assertSame([], $live, 'a second connection to one ad account was made');
                $rows[$id] = ['status' => 'connected', 'error' => null, 'checked' => $now, 'name' => 'Northwind', 'deleted' => false];
            } catch (\Prosper202\AdPlatforms\AdConnectionInputException $e) {
                self::assertNotSame([], $live, $e->getMessage());
            }
        } elseif ($op[0] === 'age') {
            // A value no case names, as a hand-written row or a later version's would be.
            $id = $ids === [] ? self::MISSING : $ids[$op[1] % count($ids)];
            if (isset($rows[$id])) {
                self::fixture("UPDATE 202_ad_connections SET status = 'paused' WHERE connection_id = $id");
                $rows[$id]['status'] = 'paused';
            }
        } else {
            $id = $op[2] === 3 || $ids === [] ? self::MISSING : $ids[$op[2] % count($ids)];
            [$rows, $answer] = self::expect($rows, $op, $id, $now);
            $log = ini_set('error_log', '/dev/null');
            try {
                self::assertSame($answer, self::call($store, $op, $id, $now), $op[0] . '\'s answer');
            } finally {
                ini_set('error_log', (string) $log);
            }
        }
        $after = self::stored();
        self::assertSame($rows, $after, 'the table after ' . $op[0] . ' is what the lifecycle says');
        $world['rows'] = $rows;

        foreach ($after as $id => $row) {
            $was = $before[$id] ?? null;
            if ($was === null || $was['status'] === $row['status'] || $op[0] === 'age') {
                continue;
            }
            self::assertFalse($was['deleted'], "connection $id was deleted and its status was written");
            self::assertTrue(
                AdConnectionStatus::from($was['status'])->canMoveTo(AdConnectionStatus::from($row['status'])),
                "connection $id went {$was['status']} -> {$row['status']}, which AdConnectionStatus::next() does not list"
            );
        }
    }

    public function testEveryOperationFromEveryStoredStatus(): void
    {
        $ops = [['recordUnansweredCheck'], ['keyAnswered'], ['delete']];
        foreach (['connected', 'key_refused'] as $to) {
            foreach ([null, 'same', 'other'] as $account) {
                $ops[] = ['recordCheck', $to, $account];
            }
        }
        $pairs = [];
        foreach (['connected', 'key_refused', 'paused'] as $status) {
            foreach ([false, true] as $deleted) {
                foreach ([1, 2] as $user) {
                    foreach ($ops as $op) {
                        $pairs[] = [$status, $deleted, $op[0] === 'recordCheck' ? [$op[0], $user, 0, $op[1], $op[2]] : [$op[0], $user, 0]];
                    }
                }
            }
        }

        $checked = Property::exhaust('every method of AdConnectionStore on a connection holding every status', $pairs, function (array $pair): void {
            [$status, $deleted, $op] = $pair;
            $world = $this->freshWorld();
            $this->apply($world, ['create'], self::$db);
            $id = array_key_first($world['rows']);
            self::fixture("UPDATE 202_ad_connections SET status = '$status', last_error = " . ($status === 'connected' ? 'NULL' : "'as it was'")
                . ', deleted_at = ' . ($deleted ? '150' : 'NULL') . " WHERE connection_id = $id");
            $world['rows'] = self::stored();
            $this->apply($world, $op, self::$db);
        });
        self::assertSame(3 * 2 * 2 * 9, $checked);
    }

    public function testTwoWritersAtOnceLeaveWhatOneOrderOfThemWould(): void
    {
        $pairs = [
            [['recordCheck', 1, 0, 'key_refused', null], ['keyAnswered', 1, 0]],
            [['recordCheck', 1, 0, 'connected', 'same'], ['recordCheck', 1, 0, 'key_refused', null]],
            [['delete', 1, 0], ['recordCheck', 1, 0, 'key_refused', null]],
            [['recordUnansweredCheck', 1, 0], ['keyAnswered', 1, 0]],
        ];
        foreach (['connected', 'key_refused'] as $status) {
            foreach ($pairs as [$a, $b]) {
                $fresh = function () use ($status): \ArrayObject {
                    $world = $this->freshWorld();
                    $this->apply($world, ['create'], self::$db);
                    $world['id'] = array_key_first($world['rows']);
                    self::fixture("UPDATE 202_ad_connections SET status = '$status' WHERE connection_id = {$world['id']}");
                    $world['rows'] = self::stored();

                    return $world;
                };
                $actor = static fn (string $who, array $op, int $now): callable
                    => static fn (\ArrayObject $world): mixed => self::call(new AdConnectionStore(new Connection(self::actor($who))), $op, $world['id'], $now);
                $seen = StatementSchedules::explore(
                    "$status: {$a[0]} and {$b[0]} at once leave the table and the answers one after the other would",
                    $fresh,
                    ['A' => $actor('A', $a, 1000), 'B' => $actor('B', $b, 2000)],
                    static function (\ArrayObject $world, array $ended, array $trace) use ($a, $b): void {
                        self::assertSame(['returned', 'returned'], [$ended['A'][0], $ended['B'][0]]);
                        $id = $world['id'];
                        [$ab, $first] = self::expect($world['rows'], $a, $id, 1000);
                        [$ab, $second] = self::expect($ab, $b, $id, 2000);
                        [$ba, $firstB] = self::expect($world['rows'], $b, $id, 2000);
                        [$ba, $secondA] = self::expect($ba, $a, $id, 1000);
                        $got = [self::stored(), $ended['A'][1], $ended['B'][1]];
                        // A check answers whether the connection is there once it has written (SEQC-A05): a delete
                        // that lands between its write and its read makes that false for a check that was recorded.
                        $wrote = static fn (string $who): int => (int) array_key_first(array_filter($trace, static fn (string $step): bool => str_starts_with($step, "$who runs it")));
                        if ($a[0] === 'delete' && $got === [$ba, true, false] && $wrote('B') < $wrote('A')) {
                            return;
                        }
                        self::assertContains($got, [[$ab, $first, $second], [$ba, $secondA, $firstB]], 'neither order of the two leaves this: ' . json_encode($got));
                    },
                    null,
                    static fn (string $statement): bool => str_contains($statement, '202_ad_connections')
                );
                self::assertGreaterThanOrEqual(6, $seen['schedules']);
            }
        }
    }
}
