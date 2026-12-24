<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * A test that takes a named lock on a session of its own and closes that
 * session waits for the server to let the lock go (FreedLock::await()), or
 * releases it by name first. Read per function: the lock taken through a
 * helper of another function is not seen.
 */
final class FreedLockIsAwaitedTest extends TestCase
{
    public function testNoTestReliesOnCloseToFreeALock(): void
    {
        $found = [];
        $taking = 0;
        foreach (SourceScan::phpFiles(true) as $file => $source) {
            if (!str_starts_with($file, 'tests/') || $file === 'tests/Support/FreedLockIsAwaitedTest.php' || !str_contains($source, 'GET_LOCK')) {
                continue;
            }
            $taking++;
            foreach (self::unawaited($source) as $function) {
                $found[] = "$file: $function()";
            }
        }
        self::assertGreaterThan(10, $taking, 'the scan read the tests that take a lock');
        self::assertSame([], $found, 'close() returns before the server frees the session\'s locks: call FreedLock::await() after it');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function shapes(): iterable
    {
        $take = '$o->query("SELECT GET_LOCK(\'$n\', 0)");';
        yield 'closed and not awaited' => ["function a() { $take \$o->close(); run(); }", ['a']];
        yield 'closed in a finally' => ["function a() { $take try { run(); } finally { \$o?->close(); } run(); }", ['a']];
        yield 'closed by the function' => ["function a() { $take \\mysqli_close(\$o); run(); }", ['a']];
        yield 'ended by unset' => ["function a() { $take unset(\$o); run(); }", ['a']];
        yield 'lower case' => ["function a() { \$o->query('select get_lock(1, 0)'); \$o->CLOSE(); }", ['a']];
        yield 'awaited before the close' => ["function a() { FreedLock::await(\$db, \$n); $take \$o->close(); run(); }", ['a']];
        yield 'awaited in another function' => ["function a() { $take \$o->close(); } function b() { FreedLock::await(\$db, \$n); }", ['a']];
        yield 'awaited' => ["function a() { $take \$o->close(); FreedLock::await(\$db, \$n); }", []];
        yield 'released' => ["function a() { $take \$o->query('SELECT RELEASE_LOCK(1)'); \$o->close(); }", []];
        yield 'all released' => ["function a() { $take \$o->query('DO RELEASE_ALL_LOCKS()'); \$o->close(); }", []];
        yield 'only named in a comment' => ['function a() { /* GET_LOCK */ $o->close(); }', []];
        yield 'not closed' => ["function a() { $take }", []];
    }

    /**
     * @dataProvider shapes
     * @param list<string> $functions
     */
    public function testEachShapeIsRead(string $code, array $functions): void
    {
        self::assertSame($functions, self::unawaited("<?php class T { $code }"));
    }

    /** @return list<string> the functions that take a lock and close a session without a release or a wait */
    private static function unawaited(string $source): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($source), static fn (\PhpToken $t): bool => !$t->isIgnorable()));
        $found = [];
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            if (!$tokens[$i]->is(T_FUNCTION) || !($tokens[$i + 1] ?? null)?->is(T_STRING)) {
                continue;
            }
            $name = $tokens[$i + 1]->text;
            $taken = $closed = false;
            for ($depth = 0; ++$i < $n;) {
                $token = $tokens[$i];
                if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;
                } elseif ($token->is('}') && --$depth === 0) {
                    break;
                } elseif ($token->is(';') && $depth === 0) {
                    break;
                }
                $text = strtolower($token->text);
                if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                    if (str_contains($text, 'release_lock(') || str_contains($text, 'release_all_locks(')) {
                        $closed = $taken = false;
                    } elseif (preg_match('/(?<!is_)get_lock\(/', $text) === 1) {
                        $taken = true;
                    }
                } elseif ($text === 'close' && $tokens[$i - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                    || $token->is(T_UNSET) || in_array(ltrim($text, '\\'), ['mysqli_close'], true)) {
                    $closed = $closed || $taken;
                } elseif ($text === 'await' && str_ends_with(strtolower($tokens[$i - 2]->text), 'freedlock')) {
                    $closed = $taken = false;
                }
            }
            if ($closed) {
                $found[] = $name;
            }
        }

        return $found;
    }
}
