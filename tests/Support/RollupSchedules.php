<?php

declare(strict_types=1);

namespace Tests\Support;

use Fiber;
use PHPUnit\Framework\AssertionFailedError;
use Throwable;

/**
 * Every schedule of two (or a few) actors, each a real operation on its own
 * RollupScheduledMysqli: an actor runs in a Fiber and stops before each
 * statement its connection is about to send, and explore() picks who goes
 * next, depth first, replaying from a fresh world for every schedule.
 *
 * A statement that meets another actor's lock is a step that did not
 * happen (the server answers at once and rolls back only that statement):
 * the actor waits and tries it again once another actor has let its locks
 * go. When every actor still running waits, the last to begin waiting is
 * given its lock error, as the server would end one of them.
 *
 * Not shown: a schedule inside one statement, and the server's choice of a
 * deadlock victim. The approach is StatementSchedules' (branch
 * 1.9.81-sm-attribution-adconnections-sequences), cut down to what
 * RollupRebuildEveryScheduleIntegrationTest needs.
 */
final class RollupSchedules
{
    private static bool $released = false;

    public static function step(string $statement): void
    {
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend(['at', $statement]);
        }
    }

    public static function released(): void
    {
        self::$released = true;
    }

    /** True: try the statement again. False: the wait is over, fail it. */
    public static function waited(string $statement): bool
    {
        if (Fiber::getCurrent() === null) {
            return false;
        }

        return Fiber::suspend(['waiting', $statement]) !== 'give up';
    }

    /**
     * @template C
     * @param callable(): C $fresh the world before the actors start
     * @param array<string, callable(C): mixed> $actors
     * @param callable(C, array<string, array{0: 'returned'|'threw', 1: mixed}>, list<string>): void $check
     * @return array{schedules: int, waits: int, longest: int}
     */
    public static function explore(string $rule, callable $fresh, array $actors, callable $check, int $atMost = 5000): array
    {
        $seen = ['schedules' => 0, 'waits' => 0, 'longest' => 0];
        $names = array_keys($actors);
        // P202_SCHEDULE=a,b,… replays that one schedule (the names a failure's trace gives, in order).
        $one = getenv('P202_SCHEDULE');
        $todo = [$one !== false && $one !== '' ? explode(',', $one) : []];
        while ($todo !== []) {
            $prefix = array_pop($todo);
            if (++$seen['schedules'] > $atMost) {
                throw new AssertionFailedError("More than $atMost schedules, so not every one was run: $rule");
            }
            $context = $fresh();
            $fibers = [];
            $state = array_fill_keys($names, 'ready');
            $ended = [];
            $trace = [];
            $choices = [];
            $lastWaiter = null;
            while (true) {
                $ready = array_keys($state, 'ready', true);
                $giveUp = false;
                if ($ready === []) {
                    $waiting = array_keys($state, 'waiting', true);
                    if ($waiting === []) {
                        break;
                    }
                    $who = in_array($lastWaiter, $waiting, true) ? $lastWaiter : $waiting[0];
                    $giveUp = true;
                } elseif (count($choices) < count($prefix)) {
                    $who = $prefix[count($choices)];
                    if (!in_array($who, $ready, true)) {
                        throw new AssertionFailedError("A replayed schedule met a different world (is something not reset?): $rule\n  "
                            . implode(' ', $prefix) . "\n  " . implode("\n  ", $trace));
                    }
                    $choices[] = $who;
                } else {
                    $who = $ready[0];
                    foreach ($one !== false && $one !== '' ? [] : array_slice($ready, 1) as $other) {
                        $todo[] = [...$choices, $other];
                    }
                    $choices[] = $who;
                }
                self::$released = false;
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
                } else {
                    $at = $fibers[$who]->resume($giveUp ? 'give up' : null);
                }
                if ($fibers[$who]->isTerminated()) {
                    $state[$who] = 'ended';
                    $ended[$who] = $fibers[$who]->getReturn();
                    $trace[] = "$who ends: " . ($ended[$who][0] === 'threw' ? $ended[$who][1]::class . ': ' . $ended[$who][1]->getMessage() : 'returned');
                } elseif ($at[0] === 'waiting') {
                    $state[$who] = 'waiting';
                    $lastWaiter = $who;
                    $seen['waits']++;
                    $trace[] = "$who waits for a lock at: " . self::shown($at[1]);
                } else {
                    $state[$who] = 'ready';
                    $trace[] = "$who, next: " . self::shown($at[1]);
                }
                if ($state[$who] === 'ended' || self::$released) {
                    foreach (array_keys($state, 'waiting', true) as $waiter) {
                        if ($waiter !== $who) {
                            $state[$waiter] = 'ready';
                        }
                    }
                }
            }
            $seen['longest'] = max($seen['longest'], count($trace));
            try {
                $check($context, $ended, $trace);
            } catch (Throwable $e) {
                throw new AssertionFailedError("Broken under a schedule: $rule\n  " . implode("\n  ", $trace)
                    . "\n  " . $e::class . ': ' . $e->getMessage(), 0, $e);
            }
        }

        return $seen;
    }

    private static function shown(string $statement): string
    {
        $one = trim((string) preg_replace('/\s+/', ' ', $statement));

        return strlen($one) > 100 ? substr($one, 0, 100) . '…' : $one;
    }
}
