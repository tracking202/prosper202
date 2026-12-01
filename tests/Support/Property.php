<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\AssertionFailedError;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

/**
 * Property tests without a library: a rule asserted over generated inputs.
 *
 * A failure names the seed and the smallest failing input found, and
 * `P202_PROPERTY_SEED=<seed>` replays exactly that case. The seed is fresh on
 * every run unless set. `P202_PROPERTY_RUNS` multiplies every run count (the
 * scheduled deep run sets it).
 *
 * `exhaust()` is the other kind of answer: the rule executed on every member
 * of a finite domain, which is a proof for that domain and nothing wider.
 */
final class Property
{
    /**
     * @template T
     * @param callable(Randomizer): T $generate
     * @param callable(T): void $check throws (an assertion) when the rule is broken
     * @param null|callable(T): iterable<T> $shrink smaller candidates, simplest first
     */
    public static function forAll(
        string $rule,
        callable $generate,
        callable $check,
        int $runs = 200,
        ?callable $shrink = null
    ): void {
        $seed = self::seed();
        $runs = self::runs($runs);
        for ($i = 0; $i < $runs; $i++) {
            $caseSeed = self::caseSeed($seed, $i);
            $input = $generate(new Randomizer(new Mt19937($caseSeed)));
            $failure = self::failureOf($check, $input);
            if ($failure === null) {
                continue;
            }
            [$input, $failure, $steps] = self::shrunk($check, $input, $failure, $shrink);
            throw new AssertionFailedError(sprintf(
                "Property broken: %s\n  replay: P202_PROPERTY_SEED=%d (case %d of %d%s)\n  input: %s\n  %s: %s",
                $rule,
                $caseSeed,
                $i + 1,
                $runs,
                $steps > 0 ? ", shrunk $steps times" : '',
                self::show($input),
                $failure::class,
                $failure->getMessage()
            ), 0, $failure);
        }
    }

    /**
     * Sequences of operations against one fresh subject: the stateful form.
     * A failing sequence is shrunk by dropping operations.
     *
     * @template S
     * @template O
     * @param callable(): S $fresh
     * @param callable(Randomizer, int): O $operation the nth operation
     * @param callable(S, O, int): void $apply runs one operation and asserts what must hold after it
     */
    public static function forAllSequences(
        string $rule,
        callable $fresh,
        callable $operation,
        callable $apply,
        int $runs = 100,
        int $maxLength = 12
    ): void {
        self::forAll(
            $rule,
            static function (Randomizer $r) use ($operation, $maxLength): array {
                $ops = [];
                for ($n = $r->getInt(1, $maxLength), $i = 0; $i < $n; $i++) {
                    $ops[] = $operation($r, $i);
                }
                return $ops;
            },
            static function (array $ops) use ($fresh, $apply): void {
                $subject = $fresh();
                foreach ($ops as $i => $op) {
                    $apply($subject, $op, $i);
                }
            },
            $runs,
            Shrink::list(...)
        );
    }

    /**
     * The rule on every member of a finite domain. Returns how many were
     * checked, so a test can assert the domain was the size it claims.
     *
     * @template T
     * @param iterable<T> $domain
     * @param callable(T): void $check
     */
    public static function exhaust(string $rule, iterable $domain, callable $check): int
    {
        $count = 0;
        foreach ($domain as $input) {
            $count++;
            $failure = self::failureOf($check, $input);
            if ($failure !== null) {
                throw new AssertionFailedError(sprintf(
                    "Counterexample (member %d of the domain): %s\n  input: %s\n  %s: %s",
                    $count,
                    $rule,
                    self::show($input),
                    $failure::class,
                    $failure->getMessage()
                ), 0, $failure);
            }
        }
        if ($count === 0) {
            throw new AssertionFailedError("Nothing was checked, the domain is empty: $rule");
        }
        return $count;
    }

    public static function seed(): int
    {
        $set = getenv('P202_PROPERTY_SEED');
        if ($set === false || $set === '') {
            return random_int(0, 0x7FFFFFFF);
        }
        if (preg_match('/^\d{1,10}$/', $set) !== 1 || (int) $set > 0xFFFFFFFF) {
            throw new AssertionFailedError("P202_PROPERTY_SEED is not a seed: '$set'");
        }
        return (int) $set;
    }

    private static function runs(int $runs): int
    {
        return $runs * self::multiplier();
    }

    /**
     * P202_PROPERTY_RUNS, or 1 when unset. Above 1 (the scheduled deep run),
     * a test may also take the members of a domain that a pull request's
     * run leaves to it (deep()).
     */
    public static function multiplier(): int
    {
        $set = getenv('P202_PROPERTY_RUNS');
        if ($set === false || $set === '') {
            return 1;
        }
        if (preg_match('/^[1-9]\d{0,3}$/', $set) !== 1) {
            throw new AssertionFailedError("P202_PROPERTY_RUNS is not a multiplier from 1 to 9999: '$set'");
        }
        return (int) $set;
    }

    /**
     * $always, and $deep too in the scheduled deep run: for data providers
     * whose further members are each a long exhaustion that a member of
     * $always already holds the rule's guard to.
     *
     * @template T
     * @param array<string, T> $always
     * @param array<string, T> $deep
     * @return array<string, T>
     */
    public static function deep(array $always, array $deep): array
    {
        return self::multiplier() > 1 ? $always + $deep : $always;
    }

    /** Case 0 runs on the seed itself, so the printed seed replays as case 1. */
    private static function caseSeed(int $seed, int $i): int
    {
        return ($seed + $i * 2654435761) & 0xFFFFFFFF;
    }

    private static function failureOf(callable $check, mixed $input): ?Throwable
    {
        try {
            $check($input);
        } catch (Throwable $e) {
            return $e;
        }
        return null;
    }

    /** @return array{mixed, Throwable, int} */
    private static function shrunk(callable $check, mixed $input, Throwable $failure, ?callable $shrink): array
    {
        $steps = 0;
        if ($shrink === null) {
            return [$input, $failure, $steps];
        }
        for ($budget = 2000; $budget > 0;) {
            $smaller = null;
            foreach ($shrink($input) as $candidate) {
                if (--$budget <= 0) {
                    break;
                }
                $again = self::failureOf($check, $candidate);
                if ($again !== null) {
                    $smaller = [$candidate, $again];
                    break;
                }
            }
            if ($smaller === null) {
                break;
            }
            [$input, $failure] = $smaller;
            $steps++;
        }
        return [$input, $failure, $steps];
    }

    private static function show(mixed $input): string
    {
        $text = var_export($input, true);
        return strlen($text) > 4000 ? substr($text, 0, 4000) . ' … (cut)' : $text;
    }
}
