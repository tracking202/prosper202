<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\AssertionFailedError;

/**
 * Every schedule of a few actors, run one after another in one process: an
 * explicit-state explorer, not a race. Each actor is a Fiber, and gives way
 * wherever its code calls step() (an instrumented store calls it before each
 * locked read or write, so what runs between two calls is one atomic step).
 * explore() then runs the actors once per order in which their steps can be
 * taken, each time against a fresh world.
 *
 * The orders are found as they are run (a depth-first walk over "which actor
 * steps next"), so an actor whose steps depend on what the other did is
 * followed down every branch. Locks an actor holds across a step stay held
 * while it waits, as they would between two processes.
 */
final class Interleavings
{
    /**
     * Called by instrumented code before a step. Outside explore() it does
     * nothing, so an instrumented store works as the plain one.
     */
    public static function step(string $name): void
    {
        if (\Fiber::getCurrent() !== null) {
            \Fiber::suspend($name);
        }
    }

    /**
     * @template W
     * @param callable(): W $fresh a new world, for one schedule
     * @param callable(W): array<string, callable(): mixed> $actors the actors of that world, by name
     * @param callable(W, array<string, array{returned?: mixed, threw?: \Throwable}>, string): void $check
     *        what must hold once every actor has finished; given the schedule as text
     * @param null|callable(W): void $dispose
     * @return int how many schedules were run
     */
    public static function explore(
        string $rule,
        callable $fresh,
        callable $actors,
        callable $check,
        ?callable $dispose = null,
        int $maxSchedules = 50000
    ): int {
        $pending = [[]];
        $count = 0;
        while ($pending !== []) {
            $prefix = array_pop($pending);
            if (++$count > $maxSchedules) {
                throw new AssertionFailedError("More than $maxSchedules schedules: $rule");
            }
            $world = $fresh();
            try {
                [$trace, $outcomes, $shown] = self::run($actors($world), $prefix);
                try {
                    $check($world, $outcomes, $shown);
                } catch (\Throwable $e) {
                    throw new AssertionFailedError(sprintf(
                        "Counterexample (schedule %d): %s\n  schedule: %s\n  %s: %s",
                        $count,
                        $rule,
                        $shown,
                        $e::class,
                        $e->getMessage()
                    ), 0, $e);
                }
            } finally {
                if ($dispose !== null) {
                    $dispose($world);
                }
            }
            for ($i = count($trace) - 1; $i >= count($prefix); $i--) {
                [$taken, $runnable] = $trace[$i];
                foreach ($runnable as $other) {
                    if ($other !== $taken && array_search($other, $runnable, true) > array_search($taken, $runnable, true)) {
                        $pending[] = [...array_column(array_slice($trace, 0, $i), 0), $other];
                    }
                }
            }
        }

        return $count;
    }

    /**
     * One schedule: the actors in the order $prefix names, then the first
     * runnable one until all are done.
     *
     * @param array<string, callable(): mixed> $actors
     * @param list<string> $prefix
     * @return array{list<array{string, list<string>}>, array<string, array{returned?: mixed, threw?: \Throwable}>, string}
     */
    private static function run(array $actors, array $prefix): array
    {
        $fibers = [];
        foreach ($actors as $name => $body) {
            $fibers[(string) $name] = new \Fiber($body);
        }
        $trace = [];
        $outcomes = [];
        $shown = [];
        $next = array_fill_keys(array_keys($fibers), 'start');
        for ($at = 0; ; $at++) {
            $runnable = array_values(array_filter(
                array_keys($fibers),
                static fn (string $name): bool => !array_key_exists($name, $outcomes)
            ));
            if ($runnable === []) {
                break;
            }
            $name = $prefix[$at] ?? $runnable[0];
            if (!in_array($name, $runnable, true)) {
                throw new \LogicException("The schedule names $name, which is not runnable: the actors are not deterministic.");
            }
            $trace[] = [$name, $runnable];
            $shown[] = $name . ':' . $next[$name];
            $fiber = $fibers[$name];
            try {
                $step = $fiber->isStarted() ? $fiber->resume() : $fiber->start();
                if ($fiber->isTerminated()) {
                    $outcomes[$name] = ['returned' => $fiber->getReturn()];
                } else {
                    $next[$name] = (string) $step;
                }
            } catch (\Throwable $e) {
                $outcomes[$name] = ['threw' => $e];
            }
        }

        return [$trace, $outcomes, implode(' ', $shown)];
    }
}
