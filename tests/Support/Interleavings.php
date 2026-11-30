<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\AssertionFailedError;

/**
 * Every schedule of a few actors, run one after another against the real
 * code: an explicit-state explorer, not a race. Each actor runs in a Fiber
 * and gives control back at its seams (step(), which SteppingMysqli calls
 * before the statements a test names), so an actor is cut into segments and
 * a schedule is an order of segments. The explorer replays from a fresh
 * world for every schedule, depth first, until none is left.
 *
 * A statement that would wait for the other actor's lock ends the schedule
 * as blocked (the sessions wait no time at all): on a server it would wait
 * and then run, which is the schedule where the lock's holder went first,
 * and that one is explored too.
 *
 * Two actors of a and b segments have C(a+b, a) schedules: 20 for three
 * each. An actor that makes more segments than $maxSegments fails the run,
 * so the bound a test states is the bound that ran.
 */
final class Interleavings
{
    private static bool $exploring = false;
    private static bool $blocked = false;

    /** A seam: inside an explored actor, hand control to the explorer. Anywhere else, nothing. */
    public static function step(string $label): void
    {
        if (self::$exploring && \Fiber::getCurrent() !== null) {
            \Fiber::suspend($label);
        }
    }

    /** The statement just run met the other actor's lock: this schedule cannot run as ordered. */
    public static function blocked(): void
    {
        if (self::$exploring) {
            self::$blocked = true;
        }
    }

    /**
     * @template W
     * @param callable(): W $fresh a new world: every schedule starts from one
     * @param array<string, callable(W): mixed> $actors by name
     * @param callable(W, array<string, mixed>, list<string>): void $check after a schedule ran to its end:
     *        the world, each actor's answer (a Throwable when it threw) and the schedule as "actor:seam" steps
     * @param null|callable(W, list<string>): void $afterStep after every segment
     * @return array{schedules: int, blocked: int, segments: array<string, int>} what ran; segments is the most any schedule cut each actor into
     */
    public static function explore(callable $fresh, array $actors, callable $check, int $maxSegments = 3, ?callable $afterStep = null): array
    {
        if (self::$exploring) {
            throw new \LogicException('An exploration is already running.');
        }
        $names = array_keys($actors);
        $out = ['schedules' => 0, 'blocked' => 0, 'segments' => array_fill_keys($names, 0)];
        $todo = [[]];
        self::$exploring = true;
        try {
            while ($todo !== []) {
                $prefix = array_pop($todo);
                $world = $fresh();
                $fibers = [];
                foreach ($actors as $name => $actor) {
                    $fibers[$name] = new \Fiber($actor);
                }
                $answers = [];
                $segments = array_fill_keys($names, 0);
                $trace = [];
                $taken = [];
                self::$blocked = false;
                for ($i = 0; count($answers) < count($names); $i++) {
                    $alive = array_values(array_filter($names, static fn (string $n): bool => !array_key_exists($n, $answers)));
                    if ($i < count($prefix)) {
                        $choice = $prefix[$i];
                        if (!in_array($choice, $alive, true)) {
                            throw new AssertionFailedError('The actors are not deterministic: replaying ' . implode(' ', $prefix) . " found $choice already ended at step " . ($i + 1) . '.');
                        }
                    } else {
                        $choice = $alive[0];
                        foreach (array_slice($alive, 1) as $other) {
                            $todo[] = [...$taken, $other];
                        }
                    }
                    $taken[] = $choice;
                    $fiber = $fibers[$choice];
                    $seam = null;
                    try {
                        $seam = $fiber->isStarted() ? $fiber->resume() : $fiber->start($world);
                        if ($fiber->isTerminated()) {
                            $answers[$choice] = $fiber->getReturn();
                        }
                    } catch (\Throwable $e) {
                        $answers[$choice] = $e;
                    }
                    $segments[$choice]++;
                    $trace[] = $choice . ':' . (array_key_exists($choice, $answers) ? 'end' : (string) $seam);
                    if (self::$blocked) {
                        break;
                    }
                    if ($segments[$choice] > $maxSegments) {
                        throw new AssertionFailedError("Actor $choice was cut into more than $maxSegments segments (" . implode(' ', $trace) . '): the bound stated is not the bound run.');
                    }
                    if ($afterStep !== null) {
                        self::held($afterStep, [$world, $trace], $trace);
                    }
                }
                // A suspended actor is dropped here; $fresh() ends whatever it left open.
                $fibers = [];
                if (self::$blocked) {
                    $out['blocked']++;
                    continue;
                }
                $out['schedules']++;
                foreach ($segments as $name => $n) {
                    $out['segments'][$name] = max($out['segments'][$name], $n);
                }
                $inOrder = [];
                foreach ($names as $name) {
                    $inOrder[$name] = $answers[$name];
                }
                self::held($check, [$world, $inOrder, $trace], $trace);
            }
        } finally {
            self::$exploring = false;
            self::$blocked = false;
        }
        if ($out['schedules'] === 0) {
            throw new AssertionFailedError('No schedule ran to its end: nothing was checked.');
        }

        return $out;
    }

    /**
     * @param list<mixed> $args
     * @param list<string> $trace
     */
    private static function held(callable $check, array $args, array $trace): void
    {
        try {
            $check(...$args);
        } catch (\Throwable $e) {
            throw new AssertionFailedError('Broken under the schedule [' . implode(' ', $trace) . ']: ' . $e::class . ': ' . $e->getMessage(), 0, $e);
        }
    }
}
