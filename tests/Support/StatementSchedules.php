<?php

declare(strict_types=1);

namespace Tests\Support;

use Fiber;
use PHPUnit\Framework\AssertionFailedError;
use Throwable;

/**
 * Every schedule of a few actors, each a real operation on its own real
 * connection, with no racing processes: an actor runs in a Fiber and stops
 * before each statement its SteppedMysqli is about to send, and explore()
 * decides who goes next, depth first, replaying from a fresh world for every
 * schedule.
 *
 * A statement that waits for another actor's lock is a step that did not
 * happen: the connections run with the shortest innodb_lock_wait_timeout the
 * server takes (none on MariaDB, a second on MySQL), the server rolls that
 * one statement back, and the actor tries it again once another actor has
 * let its locks go (SteppedMysqli says when). When every actor still
 * running is waiting, the one that began waiting last is given its lock
 * error, as the server would end one of them.
 *
 * What it does not show: a schedule inside one statement, and the server's
 * own choice of a deadlock victim.
 */
final class StatementSchedules
{
    /** @var null|callable(string): bool */
    private static $stopsBefore = null;
    private static bool $released = false;
    /** Whether a statement that meets a lock costs time on this server (MySQL waits a second; MariaDB answers at once). */
    public static bool $locksCostTime = false;

    /** Called by SteppedMysqli before a statement is sent. */
    public static function step(string $statement): void
    {
        if (Fiber::getCurrent() === null) {
            return;
        }
        if (self::$stopsBefore !== null && !(self::$stopsBefore)($statement)) {
            return;
        }
        Fiber::suspend(['at', $statement]);
    }

    /**
     * Called by SteppedMysqli when its connection let its locks go: a
     * transaction ended, or a statement ran outside one. Only then can a
     * statement that waited find its lock free.
     */
    public static function released(): void
    {
        self::$released = true;
    }

    /** Called when a statement met another actor's lock. True: try it again. False: the wait is over, fail. */
    public static function waited(string $statement): bool
    {
        if (Fiber::getCurrent() === null) {
            return false;
        }

        return Fiber::suspend(['waiting', $statement]) !== 'give up';
    }

    /**
     * @template C
     * @param callable(): C $fresh the world before the actors start: rows reset, connections idle
     * @param array<string, callable(C): mixed> $actors by name; each uses a connection of its own
     * @param callable(C, array<string, array{0: 'returned'|'threw', 1: mixed}>, list<string>): void $check
     *        after every actor has ended: the context, what each returned or threw, and the schedule
     * @param null|callable(C, list<string>): void $afterStep after each step, for what must hold at every moment
     * @param null|callable(string): bool $stopsBefore the statements an actor stops before; null is all of them
     * @return array{schedules: int, waits: int, standoffs: int, longest: int, foreseen: int, 'foreseen wrongly': int}
     */
    public static function explore(
        string $rule,
        callable $fresh,
        array $actors,
        callable $check,
        ?callable $afterStep = null,
        ?callable $stopsBefore = null,
        int $atMost = 20000
    ): array {
        $seen = ['schedules' => 0, 'waits' => 0, 'standoffs' => 0, 'longest' => 0, 'foreseen' => 0, 'foreseen wrongly' => 0];
        $trusting = self::$locksCostTime || getenv('P202_SCHEDULES_TRUST') === '1';
        $names = array_keys($actors);
        $todo = [[]];
        // The steps already seen to wait, by the choices that led to them: a replay of the same choices
        // meets the same lock, so it is not sent again (on a server that waits a second for a lock, that is the cost).
        $seenToWait = [];
        // The same by where every actor stands, whatever order brought them there: the locks held are those of
        // the statements run. This is a shortcut and could be wrong where a statement's locks depend on the
        // order, so it is only trusted on a server where a wait costs time; elsewhere the statement is sent all
        // the same and a wait foreseen wrongly fails the run.
        $seenToWaitAt = [];
        self::$stopsBefore = $stopsBefore;
        try {
            while ($todo !== []) {
                // The shallowest branch first, so that what a step met is known before the steps after it are run.
                $prefix = array_shift($todo);
                if (++$seen['schedules'] > $atMost) {
                    throw new AssertionFailedError("More than $atMost schedules, so not every one was run: $rule");
                }
                $context = $fresh();
                /** @var array<string, Fiber> $fibers */
                $fibers = [];
                $state = array_fill_keys($names, 'ready');
                $ended = [];
                $trace = [];
                $choices = [];
                $lastWaiter = null;
                // The actors whose fiber stands inside a statement that met a lock in this replay.
                $attempted = [];
                $done = array_fill_keys($names, 0);
                // The actors whose next statement is known to meet a lock nobody has let go since: InnoDB keeps
                // a transaction's locks until it ends, so the statement would wait again and is not sent.
                $stillLocked = [];
                $fail = static function (Throwable $e) use ($rule, &$trace): never {
                    throw new AssertionFailedError(
                        "Broken under a schedule: $rule\n  schedule:\n    " . implode("\n    ", $trace)
                        . "\n  " . $e::class . ': ' . $e->getMessage(),
                        0,
                        $e
                    );
                };
                while (true) {
                    $ready = array_keys($state, 'ready', true);
                    $giveUp = false;
                    if ($ready === []) {
                        $waiting = array_keys($state, 'waiting', true);
                        if ($waiting === []) {
                            break;
                        }
                        // Everyone left is waiting on someone: one of them is refused.
                        $seen['standoffs']++;
                        $who = in_array($lastWaiter, $waiting, true) ? $lastWaiter : $waiting[0];
                        $giveUp = true;
                    } elseif (count($choices) < count($prefix)) {
                        $who = $prefix[count($choices)];
                        if (!in_array($who, $ready, true)) {
                            throw new AssertionFailedError("A replayed schedule met a different world (is something not reset?): $rule");
                        }
                        $choices[] = $who;
                    } else {
                        $who = $ready[0];
                        foreach (array_slice($ready, 1) as $other) {
                            $todo[] = [...$choices, $other];
                        }
                        $choices[] = $who;
                    }

                    $here = implode(',', $choices);
                    self::$released = false;
                    if (!$giveUp) {
                        $before = array_slice($choices, 0, -1);
                        foreach ($ready as $one) {
                            if (isset($seenToWait[implode(',', [...$before, $one])])) {
                                $stillLocked[$one] = true;
                            }
                        }
                    }
                    $stands = json_encode($done) . $who;
                    $foreseen = !$giveUp && (isset($stillLocked[$who]) || isset($seenToWait[$here]) || isset($seenToWaitAt[$stands]));
                    if ($foreseen) {
                        $seen['foreseen']++;
                    }
                    if ($foreseen && $trusting) {
                        $seenToWait[$here] = true;
                        $state[$who] = 'waiting';
                        $lastWaiter = $who;
                        $stillLocked[$who] = true;
                        $trace[] = "$who would wait for a lock here, as it did where the actors stood the same before";
                        continue;
                    }
                    if (!isset($fibers[$who])) {
                        $actor = $actors[$who];
                        $fibers[$who] = new Fiber(static function () use ($actor, $context): array {
                            try {
                                return ['returned', $actor($context)];
                            } catch (Throwable $e) {
                                return ['threw', $e];
                            }
                        });
                        $at = $fibers[$who]->start();
                        $ran = 'starts';
                    } else {
                        $at = $fibers[$who]->resume($giveUp ? 'give up' : null);
                        $ran = $giveUp ? 'is refused its lock' : 'runs it';
                        if ($giveUp && !$fibers[$who]->isTerminated() && $at[0] === 'waiting' && !isset($attempted[$who])) {
                            // It had not sent the statement in this replay: now it has, and met the lock. Refuse it.
                            $at = $fibers[$who]->resume('give up');
                        }
                    }
                    unset($attempted[$who]);
                    $over = $fibers[$who]->isTerminated();
                    if ($over) {
                        $state[$who] = 'ended';
                        $ended[$who] = $fibers[$who]->getReturn();
                        $outcome = $ended[$who][0] === 'threw' ? 'threw ' . $ended[$who][1]::class . ': ' . $ended[$who][1]->getMessage() : 'returned';
                        $trace[] = "$who $ran, and $outcome";
                    } elseif ($at[0] === 'waiting') {
                        $state[$who] = 'waiting';
                        $lastWaiter = $who;
                        $attempted[$who] = true;
                        $seen['waits']++;
                        if (!$giveUp) {
                            $seenToWait[$here] = true;
                            $seenToWaitAt[$stands] = true;
                        }
                        $trace[] = "$who $ran, and waits for a lock at: " . self::shown($at[1]);
                    } else {
                        $state[$who] = 'ready';
                        $trace[] = "$who $ran, next: " . self::shown($at[1]);
                    }
                    if ($state[$who] === 'waiting') {
                        $stillLocked[$who] = true;
                    } else {
                        $done[$who]++;
                        if ($foreseen) {
                            $seen['foreseen wrongly']++;
                            $fail(new AssertionFailedError("$who was foreseen to wait here and did not: the shortcut for servers that wait is wrong for these actors"));
                        }
                    }
                    if ($over || self::$released) {
                        // Locks were let go: whoever waited may find its own free now.
                        $stillLocked = $state[$who] === 'waiting' ? [$who => true] : [];
                        foreach (array_keys($state, 'waiting', true) as $waiter) {
                            if ($waiter !== $who || $state[$who] !== 'waiting') {
                                $state[$waiter] = 'ready';
                            }
                        }
                    }
                    if ($afterStep !== null) {
                        try {
                            $afterStep($context, $trace);
                        } catch (Throwable $e) {
                            $fail($e);
                        }
                    }
                }
                $seen['longest'] = max($seen['longest'], count($trace));
                try {
                    $check($context, $ended, $trace);
                } catch (Throwable $e) {
                    $fail($e);
                }
            }
        } finally {
            self::$stopsBefore = null;
        }
        if (getenv('P202_SHOW_SCHEDULES') === '1') {
            // For the person reading a run: how much was explored. Not a test's output.
            fwrite(STDERR, sprintf(
                "%s: %d schedules, %d waits (%d foreseen and %s), %d standoffs, longest %d steps\n",
                $rule,
                $seen['schedules'],
                $seen['waits'],
                $seen['foreseen'],
                $trusting ? 'not sent' : 'sent all the same',
                $seen['standoffs'],
                $seen['longest']
            ));
        }

        return $seen;
    }

    private static function shown(string $statement): string
    {
        $one = trim((string) preg_replace('/\s+/', ' ', $statement));

        return strlen($one) > 110 ? substr($one, 0, 110) . '…' : $one;
    }
}
