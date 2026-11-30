<?php

declare(strict_types=1);

namespace Tests\DataEngine;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\QueueLock;
use Prosper202\DataEngine\RebuildWindows;
use Prosper202\DataEngine\RebuildWindowState;
use Prosper202\Lifecycle\UnknownState;
use Random\Randomizer;
use Tests\Support\StatementSchedules;
use Tests\Support\Property;
use Tests\Support\SteppedActors;

/**
 * The report rebuild windows (202_dataengine_job) under sequences of
 * everything RebuildWindows does, by two runs on two real connections that
 * may fail at any statement or die, against a model of the lifecycle kept
 * beside the table: RebuildWindowState::next(), and who holds each window's
 * server lock. Then every order of two runs' statements
 * (Tests\Support\StatementSchedules), and every operation from every pair of
 * flags a row can hold.
 *
 * What is held (documentation/invariants/seq-c-queues.md, SEQC-W*): a row's
 * flags name a state and change by a listed move; an answer says what was
 * written; a window is in one run's hands at a time; a completed row is
 * never written again; no row is deleted, and once the runs that held
 * windows are gone every window can be taken and completed by the next.
 *
 * @group integration
 */
final class RebuildWindowsSequencesIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use SteppedActors;

    private const WINDOWS = [[3600, 7199], [7200, 10799], [10800, 14399]];

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            mysqli_report(MYSQLI_REPORT_STRICT);
            self::openActors('A', 'B');
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::closeActors();
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    /** @return \ArrayObject<string, mixed> the model: rows as [from, to, state], and the run holding each window's lock */
    private static function freshWorld(): \ArrayObject
    {
        self::restActors();
        self::q('DELETE FROM 202_dataengine_job');

        return new \ArrayObject(['rows' => [], 'held' => []]);
    }

    private static function key(int $w): string
    {
        return self::WINDOWS[$w][0] . '-' . self::WINDOWS[$w][1];
    }

    /** @return list<string> every row as "from-to state", in the order take() reads windows */
    private static function stored(): array
    {
        $out = [];
        $result = self::$db->query('SELECT time_from, time_to, processing, processed FROM 202_dataengine_job ORDER BY time_from, time_to, processed, processing');
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            $out[] = $row['time_from'] . '-' . $row['time_to'] . ' ' . RebuildWindowState::ofRow($row['processing'], $row['processed'])->value
                . ' ' . $row['processing'] . $row['processed'];
        }

        return $out;
    }

    /** @return array<string, string> window => the actor whose connection holds its lock */
    private static function locks(): array
    {
        $held = [];
        $conn = new Connection(self::$db);
        foreach (array_keys(self::WINDOWS) as $w) {
            $name = QueueLock::name($conn, 'rebuild window ' . self::key($w));
            $owner = self::$db->query("SELECT IS_USED_LOCK('$name')")->fetch_row()[0];
            foreach (self::$actors as $who => $db) {
                if ($owner !== null && !$db->gone && (int) $owner === $db->thread_id) {
                    $held[self::key($w)] = $who;
                }
            }
            if ($owner !== null && !isset($held[self::key($w)])) {
                $held[self::key($w)] = 'a connection that is no actor\'s: ' . $owner;
            }
        }
        ksort($held);

        return $held;
    }

    /**
     * The model as the table would show it.
     *
     * @param list<array{0: string, 1: string}> $rows
     * @return list<string>
     */
    private static function shown(array $rows): array
    {
        $flags = ['pending' => '00', 'processing' => '10', 'completed' => '01'];
        $out = array_map(static fn (array $r): string => $r[0] . ' ' . $r[1] . ' ' . $flags[$r[1]], $rows);
        usort($out, static function (string $a, string $b): int {
            [$wa, , $fa] = explode(' ', $a);
            [$wb, , $fb] = explode(' ', $b);

            return [(int) $wa, (int) explode('-', $wa)[1], $fa[1], $fa[0]] <=> [(int) $wb, (int) explode('-', $wb)[1], $fb[1], $fb[0]];
        });

        return $out;
    }

    /** @return array<int|string, mixed> */
    private static function operation(Randomizer $r): array
    {
        $who = ['A', 'B'][$r->getInt(0, 1)];
        $w = $r->getInt(0, 2);
        $op = match ($r->getInt(0, 11)) {
            0, 1, 2 => ['queue', $w],
            3, 4, 5, 6 => ['take', $who],
            7, 8 => ['complete', $who, $w],
            9 => ['release', $who, $w],
            10 => ['die', $who],
            11 => ['anyUnfinished'],
        };
        if (in_array($op[0], ['take', 'complete', 'release'], true) && $r->getInt(0, 3) === 0) {
            $op['fail'] = [$r->getInt(1, 9), ['refused', 'gone'][$r->getInt(0, 1)]];
        }

        return $op;
    }

    public function testEveryRuleHoldsAfterEveryOperationOfASequence(): void
    {
        Property::forAllSequences(
            'a rebuild window moves only as RebuildWindowState says and is in one run\'s hands at a time',
            static fn (): \ArrayObject => self::freshWorld(),
            static fn (Randomizer $r, int $i): array => self::operation($r),
            function (\ArrayObject $world, array $op): void {
                $this->apply($world, $op);
            },
            200,
            16
        );
    }

    /**
     * @param \ArrayObject<string, mixed> $world
     * @param array<int|string, mixed> $op
     */
    private function apply(\ArrayObject $world, array $op): void
    {
        /** @var list<array{0: string, 1: string}> $rows */
        $rows = $world['rows'];
        /** @var array<string, string> $held */
        $held = $world['held'];
        $before = self::stored();
        self::assertSame(self::shown($rows), $before, 'the model and the table agree before the operation');
        ksort($held);
        self::assertSame($held, self::locks(), 'the model and the server agree on who holds which window');

        // What the lifecycle says the operation does.
        $expected = $rows;
        $expectedHeld = $held;
        $answer = null;
        $move = static function (array &$all, string $window, string $from, string $to): int {
            $n = 0;
            foreach ($all as &$row) {
                if ($row[0] === $window && $row[1] === $from) {
                    $row[1] = $to;
                    $n++;
                }
            }

            return $n;
        };
        switch ($op[0]) {
            case 'queue':
                $expected[] = [self::key($op[1]), 'pending'];
                break;
            case 'take':
                foreach (array_keys(self::WINDOWS) as $w) {
                    $window = self::key($w);
                    $unfinished = array_filter($rows, static fn (array $r): bool => $r[0] === $window && $r[1] !== 'completed');
                    if ($unfinished === [] || isset($held[$window])) {
                        continue;
                    }
                    // Nobody holds it: a claim on it was left by a run that has gone.
                    $move($expected, $window, 'processing', 'pending');
                    $move($expected, $window, 'pending', 'processing');
                    $expectedHeld[$window] = $op[1];
                    $answer = ['from' => self::WINDOWS[$w][0], 'to' => self::WINDOWS[$w][1]];
                    break;
                }
                break;
            case 'complete':
            case 'release':
                $window = self::key($op[2]);
                $answer = false;
                if (($held[$window] ?? null) === $op[1]) {
                    $answer = $move($expected, $window, 'processing', $op[0] === 'complete' ? 'completed' : 'pending') > 0;
                    unset($expectedHeld[$window]);
                }
                break;
            case 'die':
                $expectedHeld = array_filter($held, static fn (string $who): bool => $who !== $op[1]);
                break;
            case 'anyUnfinished':
                $answer = array_filter($rows, static fn (array $r): bool => $r[1] !== 'completed') !== [];
                break;
        }

        $actor = self::actor(is_string($op[1] ?? null) ? $op[1] : 'A');
        $windows = new RebuildWindows(new Connection($actor));
        $bounds = isset($op[2]) ? ['from' => self::WINDOWS[$op[2]][0], 'to' => self::WINDOWS[$op[2]][1]] : null;
        if (isset($op['fail'])) {
            $actor->failAt($op['fail'][0], $op['fail'][1], self::$killer);
        }
        $threw = null;
        $got = null;
        try {
            $got = match ($op[0]) {
                'queue' => $windows->queue(self::WINDOWS[$op[1]][0], self::WINDOWS[$op[1]][1]),
                'take' => $windows->take(),
                'complete' => $windows->complete($bounds),
                'release' => $windows->release($bounds),
                'die' => $actor->failAt(1, 'gone', self::$killer) ?? $actor->query('SELECT 1'),
                'anyUnfinished' => $windows->anyUnfinished(),
            };
        } catch (\Throwable $e) {
            $threw = $e;
        }
        $died = $actor->gone;
        $actor->failAt(0, '');
        self::reviveActors();
        $after = self::stored();
        $locks = self::locks();
        $said = $threw === null ? 'answered ' . json_encode($got) : 'threw ' . $threw::class . ': ' . $threw->getMessage();

        if ($threw === null && !isset($op['fail'])) {
            self::assertSame($answer, $got, 'the answer is the lifecycle\'s');
            self::assertSame(self::shown($expected), $after, "it $said, and the table is not what the lifecycle says");
            ksort($expectedHeld);
            self::assertSame($expectedHeld, $locks, "it $said, and the windows are not held as the lifecycle says");
            $world['rows'] = $expected;
            $world['held'] = $expectedHeld;
        } else {
            self::assertTrue(isset($op['fail']) || $op[0] === 'die', "nothing was made to fail, and it $said");
            // A statement failed somewhere in it (or would have, past its last). What it answered is what it wrote,
            // it holds no window it was not handed, and no other run lost one to it.
            $handed = $op[0] === 'take' && is_array($got) ? $got['from'] . '-' . $got['to'] : null;
            foreach ($locks as $window => $who) {
                self::assertSame($window === $handed ? $op[1] : ($held[$window] ?? null), $who, "it $said, and $who now holds $window");
            }
            foreach ($held as $window => $who) {
                if ($who !== $op[1]) {
                    self::assertSame($who, $locks[$window] ?? null, "it $said, and $who lost $window");
                }
            }
            if ($handed !== null) {
                self::assertSame($op[1], $locks[$handed] ?? null, "it was handed $handed without its lock");
                self::assertNotSame([], array_filter($after, static fn (string $s): bool => str_starts_with($s, "$handed processing ")), "it was handed $handed, which is not processing");
            }
            if (in_array($op[0], ['complete', 'release'], true) && $got === true) {
                self::assertSame([], array_filter($after, static fn (string $s): bool => str_starts_with($s, self::key($op[2]) . ' processing ')), 'it answered true and the window is still processing');
            }
            if ($died) {
                self::assertNotContains($op[1], $locks, 'a run that died holds nothing');
            }
            // The model takes the table as it is: what must hold of it is asserted below and at the end.
            $world['rows'] = array_map(static fn (string $s): array => [explode(' ', $s)[0], explode(' ', $s)[1]], $after);
            $world['held'] = $locks;
        }

        // What holds whatever was done: no row is deleted, flags are a state's, a change is a listed move, completed stays.
        self::assertGreaterThanOrEqual(count($before), count($after), 'a window\'s row was deleted');
        $count = static fn (array $list, string $window, string $state): int => count(array_filter($list, static fn (string $s): bool => str_starts_with($s, "$window $state ")));
        foreach (array_keys(self::WINDOWS) as $w) {
            $window = self::key($w);
            self::assertGreaterThanOrEqual($count($before, $window, 'completed'), $count($after, $window, 'completed'), "a completed row of $window was written again");
            $rowsBefore = $count($before, $window, 'pending') + $count($before, $window, 'processing') + $count($before, $window, 'completed');
            $rowsAfter = $count($after, $window, 'pending') + $count($after, $window, 'processing') + $count($after, $window, 'completed');
            self::assertSame($rowsBefore + ($op[0] === 'queue' && $op[1] === $w && $threw === null ? 1 : 0), $rowsAfter, "$window has a row more or fewer than was queued");
        }
        foreach ($after as $row) {
            self::assertContains(substr($row, -2), ['00', '10', '01'], "a row holds flags no writer leaves: $row");
        }
    }

    public function testOnceTheRunsAreGoneEveryWindowIsTakenAndCompleted(): void
    {
        Property::forAllSequences(
            'whatever two runs did and wherever they stopped, the next run takes and completes every window that was queued',
            static fn (): \ArrayObject => self::freshWorld(),
            static fn (Randomizer $r, int $i): array => self::operation($r),
            function (\ArrayObject $world, array $op): void {
                $this->apply($world, $op);
                // As if the sequence ended here: both runs gone, and one run more.
                $queued = count(self::stored());
                $locksBefore = self::locks();
                $rowsBefore = self::$db->query('SELECT * FROM 202_dataengine_job')->fetch_all(MYSQLI_ASSOC);
                self::$db->begin_transaction();
                try {
                    // Rows are restored afterwards; locks cannot be, so the drain runs only where no run holds any.
                    if ($locksBefore === []) {
                        $next = new RebuildWindows(new Connection(self::$db));
                        for ($taken = 0; ($window = $next->take()) !== null; $taken++) {
                            self::assertTrue($next->complete($window));
                            self::assertLessThan(10, $taken, 'the next run never runs out of windows');
                        }
                        self::assertFalse($next->anyUnfinished());
                        self::assertSame($queued, (int) self::$db->query('SELECT COUNT(*) FROM 202_dataengine_job WHERE processed = 1 AND processing = 0')->fetch_row()[0], 'every row that was queued is completed');
                    }
                } finally {
                    self::$db->rollback();
                }
                self::assertSame($rowsBefore, self::$db->query('SELECT * FROM 202_dataengine_job')->fetch_all(MYSQLI_ASSOC));
            },
            100,
            12
        );
    }

    /** Every operation from every pair of flags the two TINYINT columns are given here, the ones no writer leaves included. */
    public function testEveryOperationFromEveryPairOfFlags(): void
    {
        $pairs = [];
        foreach ([-1, 0, 1, 2] as $processing) {
            foreach ([-1, 0, 1, 2] as $processed) {
                foreach (['take', 'complete', 'release', 'takeHeldByAnother', 'takeAfterTheHolderDied'] as $op) {
                    $pairs[] = [$processing, $processed, $op];
                }
            }
        }

        $checked = Property::exhaust('every operation on a window whose row holds every pair of flags', $pairs, function (array $pair): void {
            [$processing, $processed, $op] = $pair;
            self::freshWorld();
            [$from, $to] = self::WINDOWS[0];
            self::q("INSERT INTO 202_dataengine_job SET time_from = $from, time_to = $to, processing = $processing, processed = $processed");
            $state = RebuildWindowState::ofRow((string) $processing, (string) $processed);
            // The WHERE conditions agree with ofRow(): the row is in exactly the one state.
            foreach (RebuildWindowState::cases() as $case) {
                $n = (int) self::$db->query('SELECT COUNT(*) FROM 202_dataengine_job WHERE ' . $case->condition())->fetch_row()[0];
                self::assertSame($case === $state ? 1 : 0, $n, "flags $processing,$processed are {$state->value} to ofRow() and " . ($n === 1 ? '' : 'not ') . "{$case->value} to its condition");
            }
            $a = new RebuildWindows(new Connection(self::actor('A')));
            $window = ['from' => $from, 'to' => $to];
            $lock = QueueLock::name(new Connection(self::$db), 'rebuild window ' . self::key(0));
            $flags = static fn (): string => implode(',', self::$db->query('SELECT processing, processed FROM 202_dataengine_job')->fetch_row());
            $was = "$processing,$processed";

            switch ($op) {
                case 'take':
                    // No run holds it: a claim found on it was left by a run that has gone, so it is taken unless completed.
                    $got = $a->take();
                    self::assertSame($state === RebuildWindowState::Completed ? null : $window, $got);
                    self::assertSame($state === RebuildWindowState::Completed ? $was : '1,0', $flags());
                    self::assertSame($got !== null, QueueLock::isHeldHere(new Connection(self::actor('A')), $lock));
                    break;
                case 'complete':
                case 'release':
                    // Not held here: nothing is written whatever the flags.
                    self::assertFalse($op === 'complete' ? $a->complete($window) : $a->release($window));
                    self::assertSame($was, $flags());
                    // Held here (as take() leaves it): written exactly when the row is processing.
                    self::assertTrue(QueueLock::tryTake(new Connection(self::actor('A')), $lock));
                    $moved = $op === 'complete' ? $a->complete($window) : $a->release($window);
                    self::assertSame($state === RebuildWindowState::Processing, $moved);
                    self::assertSame($moved ? ($op === 'complete' ? '0,1' : '0,0') : $was, $flags());
                    self::assertFalse(QueueLock::isHeldHere(new Connection(self::actor('A')), $lock), 'the lock goes with the answer');
                    break;
                case 'takeHeldByAnother':
                    self::assertTrue(QueueLock::tryTake(new Connection(self::actor('B')), $lock));
                    self::assertNull($a->take(), 'a window another run holds is not taken, whatever its flags');
                    self::assertSame($was, $flags());
                    self::assertFalse($a->complete($window));
                    self::assertSame($was, $flags());
                    break;
                case 'takeAfterTheHolderDied':
                    self::assertTrue(QueueLock::tryTake(new Connection(self::actor('B')), $lock));
                    self::actor('B')->failAt(1, 'gone', self::$killer);
                    try {
                        self::actor('B')->query('SELECT 1');
                    } catch (\mysqli_sql_exception) {
                    }
                    $got = $a->take();
                    self::assertSame($state === RebuildWindowState::Completed ? null : $window, $got, 'a window whose run died is taken by the next');
                    self::assertSame($state === RebuildWindowState::Completed ? $was : '1,0', $flags());
                    break;
            }
        });
        self::assertSame(4 * 4 * 5, $checked);

        $this->expectException(UnknownState::class);
        RebuildWindowState::ofRow(null, '0');
    }

    /** @return callable(): \ArrayObject<string, mixed> one window, its rows in $states; the log the runs write */
    private static function oneWindow(string ...$states): callable
    {
        return static function () use ($states): \ArrayObject {
            self::restActors();
            self::q('DELETE FROM 202_dataengine_job');
            [$from, $to] = self::WINDOWS[0];
            foreach ($states as $state) {
                self::q("INSERT INTO 202_dataengine_job SET time_from = $from, time_to = $to, " . RebuildWindowState::from($state)->assignment());
            }

            return new \ArrayObject(['log' => []]);
        };
    }

    /** A run as the cron job's is: take a window, rebuild it, complete it, or release it when the rebuild failed. */
    private static function aRun(string $who, bool $rebuildFails = false, int $windows = 1): callable
    {
        return static function (\ArrayObject $world) use ($who, $rebuildFails, $windows): array {
            $queue = new RebuildWindows(new Connection(self::actor($who)));
            $done = [];
            for ($i = 0; $i < $windows; $i++) {
                $window = $queue->take();
                if ($window === null) {
                    continue;
                }
                $world['log'] = [...$world['log'], "$who holds"];
                // The rebuild is here: the window is this run's.
                $world['log'] = [...$world['log'], "$who ends"];
                $done[] = $rebuildFails ? ['released', $queue->release($window)] : ['completed', $queue->complete($window)];
            }

            return $done;
        };
    }

    /** No run was handed the window between another's take() returning and its complete() or release() being called. */
    private static function assertOneHolderAtATime(\ArrayObject $world): void
    {
        $holder = null;
        foreach ($world['log'] as $event) {
            [$who, $what] = explode(' ', $event);
            if ($what === 'holds') {
                self::assertNull($holder, "$who was handed a window $holder still held: " . implode(', ', $world['log']));
                $holder = $who;
            } else {
                $holder = null;
            }
        }
    }

    private static function stops(string $statement): bool
    {
        return !str_contains($statement, 'SELECT DATABASE()');
    }

    public function testExactlyOneOfTwoRunsTakesAWindowUnderEverySchedule(): void
    {
        foreach ([['pending'], ['processing'], ['pending', 'processing'], ['completed', 'pending']] as $states) {
            $seen = StatementSchedules::explore(
                'two runs and one window (' . implode(', ', $states) . '): one run at a time holds it, each answer is true, and it ends completed',
                self::oneWindow(...$states),
                ['A' => self::aRun('A'), 'B' => self::aRun('B')],
                static function (\ArrayObject $world, array $ended) use ($states): void {
                    self::assertOneHolderAtATime($world);
                    self::assertSame(['returned', 'returned'], [$ended['A'][0], $ended['B'][0]]);
                    $took = [...$ended['A'][1], ...$ended['B'][1]];
                    self::assertCount(1, $took, 'the window was rebuilt once: the run that found it held, or completed, takes nothing');
                    self::assertSame(['completed', true], $took[0]);
                    self::assertSame(array_fill(0, count($states), '0,1'), array_map(static fn (array $r): string => implode(',', $r), self::$db->query('SELECT processing, processed FROM 202_dataengine_job')->fetch_all()));
                    self::assertSame([], self::locks());
                },
                static function (\ArrayObject $world): void {
                    self::assertOneHolderAtATime($world);
                    foreach (self::stored() as $row) {
                        self::assertContains(substr($row, -2), ['00', '10', '01']);
                    }
                },
                self::stops(...)
            );
            self::assertGreaterThan(50, $seen['schedules'], implode(', ', $states));
        }
    }

    public function testAWindowReleasedByARunWhoseRebuildFailedIsTakenByTheOther(): void
    {
        $seen = StatementSchedules::explore(
            'a run whose rebuild failed releases its window, and a run that looks twice takes it unless it looked too early both times',
            self::oneWindow('pending'),
            ['fails' => self::aRun('A', true), 'next' => self::aRun('B', false, 2)],
            static function (\ArrayObject $world, array $ended): void {
                self::assertOneHolderAtATime($world);
                $failed = $ended['fails'][1];
                $next = $ended['next'][1];
                $state = implode(',', self::$db->query('SELECT processing, processed FROM 202_dataengine_job')->fetch_row());
                // A window is completed exactly when some run completed it, and is never left processing.
                self::assertSame($next === [] ? '0,0' : '0,1', $state, 'released, or completed by the run that took it');
                self::assertContains($failed, [[], [['released', true]]], 'the failing run released what it took');
                self::assertLessThanOrEqual(1, count($next));
                self::assertSame([], self::locks());
            },
            static function (\ArrayObject $world): void {
                self::assertOneHolderAtATime($world);
            },
            self::stops(...)
        );
        self::assertGreaterThan(50, $seen['schedules']);
    }

    public function testAWindowQueuedAgainWhileItIsRebuiltIsRebuiltAgain(): void
    {
        $seen = StatementSchedules::explore(
            'a window queued again while a run rebuilds it has a row left to rebuild, unless the queue came before the take',
            self::oneWindow('pending'),
            [
                'run' => self::aRun('A'),
                'queue' => static function (\ArrayObject $world): bool {
                    $held = in_array('A holds', $world['log'], true);
                    (new RebuildWindows(new Connection(self::actor('B'))))->queue(self::WINDOWS[0][0], self::WINDOWS[0][1]);

                    return $held;
                },
            ],
            static function (\ArrayObject $world, array $ended): void {
                self::assertSame([['completed', true]], $ended['run'][1]);
                $states = array_map(static fn (array $r): string => implode(',', $r), self::$db->query('SELECT processing, processed FROM 202_dataengine_job ORDER BY processed DESC')->fetch_all());
                // Queued once the run held the window: the rebuild may have read before the change, so the new row is still to do.
                if ($ended['queue'][1]) {
                    self::assertSame(['0,1', '0,0'], $states, 'a window queued during its rebuild was marked done with it');
                } else {
                    self::assertContains($states, [['0,1', '0,1'], ['0,1', '0,0']]);
                }
            },
            null,
            self::stops(...)
        );
        self::assertGreaterThan(5, $seen['schedules']);
    }
}
