<?php

declare(strict_types=1);

namespace Tests\DataEngine;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\DirtyHours;
use Prosper202\DataEngine\DirtyHourState;
use Prosper202\DataEngine\QueueLock;
use Random\Randomizer;
use Tests\Support\StatementSchedules;
use Tests\Support\Property;
use Tests\Support\SteppedActors;

/**
 * The dirty hours (202_dirty_hours) under sequences of writers queuing
 * ranges and of the cron job's pass (DirtyHours::pass()) on real
 * connections, with a roll-up that fails, a writer that queues the range
 * while it is rolled up, a second pass that starts meanwhile, a statement
 * refused and a pass whose process dies. Then every order of the statements
 * of two actors (Tests\Support\StatementSchedules), and every operation from
 * every pair of flags a row can hold.
 *
 * What is held (documentation/invariants/seq-c-queues.md, SEQC-D*): no
 * queued change is lost: while a change has been queued and no roll-up of
 * its range that began after it has finished, the range has a row; a row's
 * flags name a state; one pass at a time rolls up; a pass's answer counts
 * what it deleted and what it left; a row is left taken only by a pass that
 * could not write, and the next pass queues it again.
 *
 * @group integration
 */
final class DirtyHoursSequencesIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use SteppedActors;

    private const USER = 990131;
    /** Traffic source account, campaign, from, to. */
    private const RANGES = [[0, 0, 3600, 7199], [5, 0, 3600, 7199], [0, 7, 7200, 10799]];

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            mysqli_report(MYSQLI_REPORT_STRICT);
            self::openActors('A', 'B', 'W');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DELETE FROM 202_dirty_hours');
        }
        self::closeActors();
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    /** @return \ArrayObject<string, mixed> per range, how many queued changes no finished roll-up has covered */
    private static function freshWorld(): \ArrayObject
    {
        self::restActors();
        self::q('DELETE FROM 202_dirty_hours');

        return new \ArrayObject(['uncovered' => [0, 0, 0], 'log' => []]);
    }

    private static function queue(string $who, int $k): void
    {
        [$ppc, $campaign, $from, $to] = self::RANGES[$k];
        (new DirtyHours(new Connection(self::actor($who))))->queue(self::USER, $from, $to, $ppc, $campaign);
    }

    /** @param array<string, int> $hour */
    private static function rangeOf(array $hour): int
    {
        self::assertSame(self::USER, $hour['user_id']);
        $k = array_search([$hour['ppc_account_id'], $hour['aff_campaign_id'], $hour['click_time_from'], $hour['click_time_to']], self::RANGES, true);
        self::assertIsInt($k, 'the pass rolls up a range nobody queued: ' . json_encode($hour));

        return $k;
    }

    /** @return array<int, string> range => 'queued' | 'taken' | a pair of flags no writer leaves, in the order the pass reads them */
    private static function stored(): array
    {
        $out = [];
        $rows = self::$db->query('SELECT ppc_account_id, aff_campaign_id, click_time_from, click_time_to, processed + 0 AS p, deleted + 0 AS d FROM 202_dirty_hours ORDER BY id');
        foreach ($rows->fetch_all(MYSQLI_ASSOC) as $row) {
            $k = array_search([(int) $row['ppc_account_id'], (int) $row['aff_campaign_id'], (int) $row['click_time_from'], (int) $row['click_time_to']], self::RANGES, true);
            self::assertIsInt($k);
            $out[$k] = match ($row['p'] . $row['d']) {
                '00' => DirtyHourState::Queued->value,
                '11' => DirtyHourState::Taken->value,
                default => 'processed ' . $row['p'] . ', deleted ' . $row['d'],
            };
        }

        return $out;
    }

    private static function passLockHolder(): ?string
    {
        $name = QueueLock::name(new Connection(self::$db), 'dirty hours pass');
        $owner = self::$db->query("SELECT IS_USED_LOCK('$name')")->fetch_row()[0];
        if ($owner === null) {
            return null;
        }
        foreach (self::$actors as $who => $db) {
            if (!$db->gone && (int) $owner === $db->thread_id) {
                return $who;
            }
        }

        return 'connection ' . $owner;
    }

    /** @return array<int|string, mixed> */
    private static function operation(Randomizer $r): array
    {
        $who = ['A', 'B'][$r->getInt(0, 1)];
        $op = match ($r->getInt(0, 9)) {
            0, 1, 2, 3 => ['queue', $r->getInt(0, 2)],
            // A writer holding the row makes the pass wait for its lock (a second, on MySQL): drawn rarely here,
            // and run from every pair of flags by testEveryOperationFromEveryPairOfFlags.
            4, 5, 6, 7, 8 => ['pass', $who, array_map(
                static fn (): string => $r->getInt(0, 39) === 0
                    ? ['writerHoldsThenCommits', 'writerHoldsThenRollsBack'][$r->getInt(0, 1)]
                    : ['ok', 'ok', 'ok', 'throw', 'queueSame', 'queueSame', 'queueOther', 'otherPass', 'die'][$r->getInt(0, 8)],
                range(1, 3)
            )],
            9 => ['die', $who],
        };
        if ($op[0] === 'pass' && $r->getInt(0, 3) === 0) {
            $op['fail'] = [$r->getInt(1, 12), ['refused', 'gone'][$r->getInt(0, 1)]];
        }

        return $op;
    }

    public function testNoQueuedChangeIsLostAndEveryAnswerIsTrueAfterEveryOperationOfASequence(): void
    {
        Property::forAllSequences(
            'no queued change is lost by any sequence of writers, passes, failed roll-ups and dead passes',
            static fn (): \ArrayObject => self::freshWorld(),
            static fn (Randomizer $r, int $i): array => self::operation($r),
            function (\ArrayObject $world, array $op): void {
                $this->apply($world, $op);
                $this->assertTheNextPassRollsUpEverythingLeft($world);
            },
            250,
            14
        );
    }

    /**
     * @param \ArrayObject<string, mixed> $world
     * @param array<int|string, mixed> $op
     */
    private function apply(\ArrayObject $world, array $op): void
    {
        /** @var array<int, int> $uncovered */
        $uncovered = $world['uncovered'];
        $before = self::stored();
        self::assertNull(self::passLockHolder(), 'no pass is running between two operations');

        if ($op[0] === 'queue') {
            self::queue('W', $op[1]);
            $uncovered[$op[1]]++;
            $world['uncovered'] = $uncovered;
            $after = self::stored();
            self::assertSame(DirtyHourState::Queued->value, $after[$op[1]] ?? null, 'a range queued is queued, whatever it was');
            self::assertSame(array_diff_key($before, [$op[1] => 0]), array_diff_key($after, [$op[1] => 0]), 'and no other range changed');
            $this->assertHolds($world, $after, false);

            return;
        }
        if ($op[0] === 'die') {
            $actor = self::actor($op[1]);
            $actor->failAt(1, 'gone', self::$killer);
            try {
                $actor->query('SELECT 1');
            } catch (\mysqli_sql_exception) {
            }
            self::reviveActors();
            self::assertSame($before, self::stored());

            return;
        }

        // A pass. What the lifecycle says it does, range by range, until the roll-up that ends it.
        $script = $op[2];
        $other = $op[1] === 'A' ? 'B' : 'A';
        $expected = ['rolled_up' => 0, 'queued_again' => 0];
        $expectedAfter = array_map(static fn (string $s): string => DirtyHourState::Queued->value, $before);
        $expectedThrow = null;
        $step = 0;
        foreach (array_keys($before) as $k) {
            $does = $script[$step++] ?? 'ok';
            if ($does === 'ok' || $does === 'otherPass' || $does === 'queueOther') {
                $expected['rolled_up']++;
                unset($expectedAfter[$k]);
                if ($does === 'queueOther') {
                    // Queued by a writer during the pass: not in the list the pass read, so the next pass's.
                    $expectedAfter[($k + 1) % 3] = DirtyHourState::Queued->value;
                }
            } elseif ($does === 'queueSame') {
                $expected['queued_again']++;
            } else {
                $expectedThrow = $does;
                // Left taken only where the pass could not write it back: its connection gone, or the row held by a writer that then rolled back.
                $expectedAfter[$k] = in_array($does, ['die', 'writerHoldsThenRollsBack'], true) ? DirtyHourState::Taken->value : DirtyHourState::Queued->value;
                break;
            }
        }

        $actor = self::actor($op[1]);
        $writer = self::actor('W');
        $rolled = 0;
        $writerHolds = null;
        $rollUp = function (array $hour) use (&$uncovered, &$rolled, &$writerHolds, $script, $other, $actor, $writer): void {
            $k = self::rangeOf($hour);
            self::assertSame($actor->gone ? null : array_search($actor, self::$actors, true), self::passLockHolder(), 'the pass holds the queue while it rolls up');
            self::assertSame(DirtyHourState::Taken->value, self::stored()[$k] ?? null, 'a range is taken while it is rolled up');
            $covered = $uncovered[$k];
            $does = $script[$rolled++] ?? 'ok';
            switch ($does) {
                case 'throw':
                    throw new \RuntimeException('the roll-up failed');
                case 'die':
                    $actor->failAt(1, 'gone', self::$killer);
                    try {
                        $actor->query('SELECT 1');
                    } catch (\mysqli_sql_exception) {
                    }
                    throw new \RuntimeException('the process died');
                case 'queueSame':
                    self::queue('W', $k);
                    $uncovered[$k]++;
                    break;
                case 'queueOther':
                    self::queue('W', ($k + 1) % 3);
                    $uncovered[($k + 1) % 3]++;
                    break;
                case 'otherPass':
                    $inner = (new DirtyHours(new Connection(self::actor($other))))->pass(static function (): void {
                        self::fail('a second pass rolled up while the first held the queue');
                    });
                    self::assertNull($inner, 'a pass that finds another holding the queue does nothing');
                    break;
                case 'writerHoldsThenCommits':
                case 'writerHoldsThenRollsBack':
                    // A writer queued the range in a transaction still open when the roll-up ends.
                    $writer->raw('BEGIN');
                    self::queue('W', $k);
                    $writerHolds = [$k, $does === 'writerHoldsThenCommits'];
                    break;
            }
            // The roll-up read the clicks after every change counted in $covered.
            $uncovered[$k] -= $covered;
        };

        if (isset($op['fail'])) {
            $actor->failAt($op['fail'][0], $op['fail'][1], self::$killer);
        }
        $threw = null;
        $got = null;
        try {
            $got = (new DirtyHours(new Connection($actor)))->pass($rollUp);
        } catch (\Throwable $e) {
            $threw = $e;
        }
        if ($writerHolds !== null) {
            $writer->raw($writerHolds[1] ? 'COMMIT' : 'ROLLBACK');
            $uncovered[$writerHolds[0]] += $writerHolds[1] ? 1 : 0;
        }
        $leftHolding = !$actor->gone && self::passLockHolder() !== null;
        if (!$actor->gone) {
            $actor->failAt(0, '');
            // The cron job's process ends after its pass, and its locks with it.
            $actor->raw('SELECT RELEASE_ALL_LOCKS()');
        }
        self::reviveActors();
        $world['uncovered'] = $uncovered;
        $after = self::stored();
        $said = $threw === null ? 'answered ' . json_encode($got) : 'threw ' . $threw::class . ': ' . $threw->getMessage();

        if (!isset($op['fail'])) {
            self::assertFalse($leftHolding, 'a pass that ended still held the queue');
            if ($expectedThrow === null) {
                self::assertNull($threw, "every roll-up worked, and the pass $said");
                self::assertSame($expected, $got, 'the pass counts what it deleted and what it left queued');
            } else {
                self::assertNotNull($threw, "a roll-up ended the pass ($expectedThrow), and it $said");
                if (in_array($expectedThrow, ['throw', 'die'], true)) {
                    self::assertSame('the ' . ($expectedThrow === 'die' ? 'process died' : 'roll-up failed'), $threw->getMessage(), 'the roll-up\'s failure is the one the caller hears');
                }
            }
            ksort($expectedAfter);
            $sorted = $after;
            ksort($sorted);
            self::assertSame($expectedAfter, $sorted, "the pass $said, and the queue is not what the lifecycle says");
        } elseif ($threw === null && $got !== null) {
            // A statement was made to fail and the pass still answered: what it counts is what it did.
            self::assertSame($rolled, $got['rolled_up'] + $got['queued_again'], "the pass $said after $rolled roll-ups");
        }
        $this->assertHolds($world, $after, true);
    }

    /**
     * @param \ArrayObject<string, mixed> $world
     * @param array<int, string> $after
     */
    private function assertHolds(\ArrayObject $world, array $after, bool $aPassRan): void
    {
        foreach ($after as $k => $state) {
            self::assertContains($state, [DirtyHourState::Queued->value, DirtyHourState::Taken->value], "range $k holds flags no writer leaves");
        }
        foreach ($world['uncovered'] as $k => $changes) {
            self::assertGreaterThanOrEqual(0, $changes);
            if ($changes > 0) {
                self::assertArrayHasKey($k, $after, "range $k has $changes queued change(s) that no finished roll-up read, and no row: lost");
            }
        }
    }

    /**
     * As if the sequence ended here: one more pass, whose roll-ups work.
     * Run inside a transaction on the test's own connection and rolled back,
     * so the sequence goes on from where it was.
     *
     * @param \ArrayObject<string, mixed> $world
     */
    private function assertTheNextPassRollsUpEverythingLeft(\ArrayObject $world): void
    {
        $left = self::stored();
        self::$db->begin_transaction();
        try {
            $rolled = [];
            $got = (new DirtyHours(new Connection(self::$db)))->pass(static function (array $hour) use (&$rolled): void {
                $rolled[] = self::rangeOf($hour);
            });
            self::assertSame(['rolled_up' => count($left), 'queued_again' => 0], $got);
            self::assertSame(array_keys($left), $rolled, 'every range left, taken or queued, is rolled up by the next pass, once, in the order queued');
            self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_dirty_hours')->fetch_row()[0]);
        } finally {
            self::$db->rollback();
            Connection::transactionsEnded(self::$db);
        }
        self::assertSame($left, self::stored());
    }

    /** Every operation on a row holding each of the four pairs of flags the two BIT(1) columns can hold. */
    public function testEveryOperationFromEveryPairOfFlags(): void
    {
        $pairs = [];
        foreach ([0, 1] as $processed) {
            foreach ([0, 1] as $deleted) {
                foreach (['queue', 'pass', 'passWhoseRollUpFails', 'passDuringWhichItIsQueuedAgain', 'passWhileAWriterHoldsItAndCommits', 'passWhileAWriterHoldsItAndRollsBack', 'passWhileAnotherHoldsTheQueue', 'passAfterTheHolderDied'] as $op) {
                    $pairs[] = [$processed, $deleted, $op];
                }
            }
        }

        $checked = Property::exhaust('every operation on a dirty hour whose row holds every pair of flags', $pairs, function (array $pair): void {
            [$processed, $deleted, $op] = $pair;
            self::freshWorld();
            self::queue('W', 0);
            self::q("UPDATE 202_dirty_hours SET processed = $processed, deleted = $deleted");
            $state = DirtyHourState::ofRow($processed);
            foreach (DirtyHourState::cases() as $case) {
                $n = (int) self::$db->query('SELECT COUNT(*) FROM 202_dirty_hours WHERE ' . $case->condition())->fetch_row()[0];
                self::assertSame($case === $state ? 1 : 0, $n, "flags $processed,$deleted and {$case->value}'s condition");
            }
            $flags = static function (): ?string {
                $row = self::$db->query('SELECT processed + 0, deleted + 0 FROM 202_dirty_hours')->fetch_row();

                return $row === null ? null : implode(',', $row);
            };
            $a = new DirtyHours(new Connection(self::actor('A')));
            $lock = QueueLock::name(new Connection(self::$db), 'dirty hours pass');
            $rolled = 0;
            $count = static function () use (&$rolled): void {
                $rolled++;
            };

            switch ($op) {
                case 'queue':
                    self::queue('W', 0);
                    self::assertSame('0,0', $flags(), 'queued, whatever it was');
                    break;
                case 'pass':
                    // No pass holds the queue, so a taken row was left by one that has gone: rolled up like a queued one.
                    self::assertSame(['rolled_up' => 1, 'queued_again' => 0], $a->pass($count));
                    self::assertSame([1, null], [$rolled, $flags()]);
                    break;
                case 'passWhoseRollUpFails':
                    try {
                        $a->pass(static function (): void {
                            throw new \RuntimeException('the roll-up failed');
                        });
                        self::fail('the pass answered');
                    } catch (\RuntimeException $e) {
                        self::assertSame('the roll-up failed', $e->getMessage());
                    }
                    self::assertSame('0,0', $flags(), 'queued again');
                    self::assertFalse(QueueLock::isHeldHere(new Connection(self::actor('A')), $lock));
                    break;
                case 'passDuringWhichItIsQueuedAgain':
                    self::assertSame(['rolled_up' => 0, 'queued_again' => 1], $a->pass(static function (): void {
                        self::queue('W', 0);
                    }));
                    self::assertSame('0,0', $flags(), 'a range queued while it is rolled up is left for the next pass');
                    break;
                case 'passWhileAWriterHoldsItAndCommits':
                case 'passWhileAWriterHoldsItAndRollsBack':
                    // The writer's transaction is open when the roll-up ends: the pass cannot delete the row and says so.
                    try {
                        $a->pass(static function (): void {
                            self::actor('W')->raw('BEGIN');
                            self::queue('W', 0);
                        });
                        self::fail('the pass answered over a row a writer holds');
                    } catch (\Throwable $e) {
                        self::assertTrue(Connection::isRetryableLockError($e), $e::class . ': ' . $e->getMessage());
                    } finally {
                        self::actor('W')->raw($op === 'passWhileAWriterHoldsItAndCommits' ? 'COMMIT' : 'ROLLBACK');
                    }
                    // Queued by the writer, or left taken for the next pass to queue: there either way.
                    self::assertSame($op === 'passWhileAWriterHoldsItAndCommits' ? '0,0' : '1,1', $flags());
                    self::assertFalse(QueueLock::isHeldHere(new Connection(self::actor('A')), $lock));
                    break;
                case 'passWhileAnotherHoldsTheQueue':
                    self::assertTrue(QueueLock::tryTake(new Connection(self::actor('B')), $lock));
                    self::assertNull($a->pass($count));
                    self::assertSame([0, "$processed,$deleted"], [$rolled, $flags()], 'nothing is touched by a pass that does not hold the queue');
                    break;
                case 'passAfterTheHolderDied':
                    self::assertTrue(QueueLock::tryTake(new Connection(self::actor('B')), $lock));
                    self::actor('B')->failAt(1, 'gone', self::$killer);
                    try {
                        self::actor('B')->query('SELECT 1');
                    } catch (\mysqli_sql_exception) {
                    }
                    self::assertSame(['rolled_up' => 1, 'queued_again' => 0], $a->pass($count));
                    self::assertSame([1, null], [$rolled, $flags()]);
                    break;
            }
        });
        self::assertSame(2 * 2 * 8, $checked);
    }

    /** @return callable(): \ArrayObject<string, mixed> range 0 with a row in each of $states (or none), and the actors' log */
    private static function world(?string ...$states): callable
    {
        return static function () use ($states): \ArrayObject {
            $world = self::freshWorld();
            foreach ($states as $k => $state) {
                if ($state !== null) {
                    self::queue('W', $k);
                    self::q('UPDATE 202_dirty_hours SET ' . DirtyHourState::from($state)->assignment() . ' WHERE ppc_account_id = ' . self::RANGES[$k][0] . ' AND aff_campaign_id = ' . self::RANGES[$k][1]);
                }
            }

            return $world;
        };
    }

    /** A pass that logs each roll-up's start and end, and fails the roll-ups $failing names. */
    private static function aPass(string $who, int ...$failing): callable
    {
        return static function (\ArrayObject $world) use ($who, $failing): ?array {
            return (new DirtyHours(new Connection(self::actor($who))))->pass(static function (array $hour) use ($world, $who, $failing): void {
                $k = self::rangeOf($hour);
                $world['log'] = [...$world['log'], "$who starts $k"];
                if (in_array($k, $failing, true)) {
                    $world['log'] = [...$world['log'], "$who fails $k"];
                    throw new \RuntimeException('the roll-up failed');
                }
                $world['log'] = [...$world['log'], "$who ends $k"];
            });
        };
    }

    /** A writer that queues range $k: one statement, or in a transaction of its own. */
    private static function aWriter(int $k, bool $inTransaction): callable
    {
        return static function (\ArrayObject $world) use ($k, $inTransaction): bool {
            if ($inTransaction) {
                (new Connection(self::actor('W')))->transaction(static function () use ($k): void {
                    self::queue('W', $k);
                });
            } else {
                self::queue('W', $k);
            }
            // No stop between the statement that makes the change visible and this line.
            $world['log'] = [...$world['log'], "W queued $k"];

            return true;
        };
    }

    private static function stops(string $statement): bool
    {
        return !str_contains($statement, 'SELECT DATABASE()');
    }

    /**
     * No two roll-ups at once, and every change queued is followed by a
     * roll-up of its range that finished, or its range still has a row.
     *
     * @param \ArrayObject<string, mixed> $world
     * @return array<int, int> range => roll-ups that finished
     */
    private static function assertNothingLostOrDoubled(\ArrayObject $world, bool $ended): array
    {
        $running = null;
        $finished = [];
        $owed = [];
        $reads = [];
        foreach ($world['log'] as $event) {
            [$who, $what, $k] = explode(' ', $event);
            $k = (int) $k;
            if ($what === 'starts') {
                self::assertNull($running, "$who rolls up while $running does: " . implode(', ', $world['log']));
                $running = $who;
                $reads[$k] = $owed[$k] ?? 0;
            } elseif ($what === 'ends') {
                $running = null;
                $finished[$k] = ($finished[$k] ?? 0) + 1;
                $owed[$k] = ($owed[$k] ?? 0) - ($reads[$k] ?? 0);
            } elseif ($what === 'fails') {
                $running = null;
            } else {
                $owed[$k] = ($owed[$k] ?? 0) + 1;
            }
        }
        $stored = self::stored();
        foreach ($owed as $k => $changes) {
            if ($changes > 0) {
                self::assertArrayHasKey($k, $stored, "range $k was queued and no roll-up that began after it finished, and it has no row: " . implode(', ', $world['log']));
            }
        }
        if ($ended) {
            self::assertNotContains(DirtyHourState::Taken->value, $stored, 'a range is left taken with no pass running: ' . implode(', ', $world['log']));
            self::assertNull(self::passLockHolder());
        }

        return $finished;
    }

    public function testTwoPassesRollEachRangeUpOnceUnderEverySchedule(): void
    {
        foreach ([['queued', 'queued'], ['taken', 'queued'], ['queued']] as $states) {
            $seen = StatementSchedules::explore(
                'two passes over ' . implode(' and ', $states) . ': one at a time, each range rolled up once, nothing left',
                self::world(...$states),
                ['A' => self::aPass('A'), 'B' => self::aPass('B')],
                static function (\ArrayObject $world, array $ended) use ($states): void {
                    self::assertSame(['returned', 'returned'], [$ended['A'][0], $ended['B'][0]]);
                    $finished = self::assertNothingLostOrDoubled($world, true);
                    self::assertSame(array_fill(0, count($states), 1), $finished, 'each range is rolled up exactly once');
                    self::assertSame([], self::stored());
                    $rolled = ($ended['A'][1]['rolled_up'] ?? 0) + ($ended['B'][1]['rolled_up'] ?? 0);
                    self::assertSame(count($states), $rolled, 'and counted by the pass that did it');
                },
                static function (\ArrayObject $world): void {
                    self::assertNothingLostOrDoubled($world, false);
                },
                self::stops(...)
            );
            self::assertGreaterThan(30, $seen['schedules'], implode(', ', $states));
        }
    }

    public function testAChangeQueuedWhileAPassRunsIsRolledUpOrStillQueuedUnderEverySchedule(): void
    {
        foreach ([[0, false, 'queued'], [0, true, 'queued'], [0, false, 'taken'], [1, false, 'queued'], [1, true, 'queued'], [0, true, null]] as [$k, $inTransaction, $state]) {
            $seen = StatementSchedules::explore(
                "a writer queues range $k" . ($inTransaction ? ' in a transaction' : '') . ' while a pass runs over a ' . ($state ?? 'missing') . ' range 0: its change is rolled up after it, or still queued',
                self::world($state),
                ['pass' => self::aPass('A'), 'writer' => self::aWriter($k, $inTransaction)],
                static function (\ArrayObject $world, array $ended): void {
                    self::assertSame(['returned', 'returned'], [$ended['pass'][0], $ended['writer'][0]], 'a wait ends when the other commits');
                    self::assertNothingLostOrDoubled($world, true);
                },
                static function (\ArrayObject $world): void {
                    self::assertNothingLostOrDoubled($world, false);
                },
                self::stops(...)
            );
            self::assertGreaterThan(5, $seen['schedules']);
        }
    }

    public function testAFailedRollUpLeavesItsRangeForTheNextPassUnderEverySchedule(): void
    {
        $seen = StatementSchedules::explore(
            'a pass whose roll-up of range 0 fails, and another pass: range 0 is rolled up by the other or queued, never taken, never gone',
            self::world('queued', 'queued'),
            ['fails' => self::aPass('A', 0), 'next' => self::aPass('B')],
            static function (\ArrayObject $world, array $ended): void {
                $finished = self::assertNothingLostOrDoubled($world, true);
                $stored = self::stored();
                foreach ([0, 1] as $k) {
                    self::assertSame(($finished[$k] ?? 0) === 0, isset($stored[$k]), "range $k is gone exactly when a roll-up of it finished");
                    self::assertLessThanOrEqual(1, $finished[$k] ?? 0);
                }
                self::assertContains($ended['fails'][0] . ' ' . json_encode($ended['fails'][0] === 'returned' ? $ended['fails'][1] : $ended['fails'][1]->getMessage()), [
                    'threw "the roll-up failed"', 'returned null', 'returned {"rolled_up":0,"queued_again":0}',
                ]);
            },
            static function (\ArrayObject $world): void {
                self::assertNothingLostOrDoubled($world, false);
            },
            self::stops(...)
        );
        self::assertGreaterThan(30, $seen['schedules']);
    }
}
