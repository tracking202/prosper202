<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A try block that calls fail() and is caught by a supertype of PHPUnit's
 * AssertionFailedError (RuntimeException, Exception, Throwable or
 * PHPUnit\Framework\Exception) catches its own failure, so the test passes
 * whatever the code under test does (Y7YK). The accepted shape is
 * `catch (AssertionFailedError $e) { throw $e; }` before the broad catch:
 * that type alone, and nothing but the rethrow in its body (G8RD). A catch
 * of ExpectationFailedException guards nothing, since fail() throws its parent.
 */
final class FailInBroadCatch
{
    /** AssertionFailedError and everything it extends or implements. */
    private const BROAD = [
        'PHPUnit\\Framework\\AssertionFailedError', 'PHPUnit\\Framework\\Exception', 'PHPUnit\\Exception',
        'PHPUnit\\Framework\\SelfDescribing', 'RuntimeException', 'Exception', 'Throwable', 'Stringable',
    ];
    private const FAILURE = 'PHPUnit\\Framework\\AssertionFailedError';
    /** A name of one word that no import explains is read as one of these, whatever the namespace. */
    private const SHORT = ['AssertionFailedError' => self::FAILURE];

    /**
     * The lines of the source's try blocks of that shape, each with the broad type that catches.
     *
     * @return list<array{int, string}>
     */
    public static function sites(string $source): array
    {
        $t = array_values(array_filter(\PhpToken::tokenize($source), static fn (\PhpToken $x): bool => !$x->isIgnorable()));
        $n = count($t);
        $sites = [];
        $imports = self::imports($t) + self::SHORT;
        for ($i = 0; $i < $n; $i++) {
            if ($t[$i]->id !== T_TRY || ($t[$i + 1]->text ?? '') !== '{') {
                continue;
            }
            [$end, $fails] = self::block($t, $i + 1);
            if (!$fails) {
                continue;
            }
            $broad = null;
            for ($m = $end + 1; $broad === null && $m < $n && $t[$m]->id === T_CATCH; $m = $close + 1) {
                $types = [];
                $variable = null;
                for ($p = $m + 2; $t[$p]->text !== ')'; $p++) {
                    if (in_array($t[$p]->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        $name = $t[$p]->text;
                        $types[] = $name[0] === '\\' ? substr($name, 1) : ($imports[$name] ?? $name);
                    } elseif ($t[$p]->id === T_VARIABLE) {
                        $variable = $t[$p]->text;
                    }
                }
                [$close] = self::block($t, $p + 1);
                $body = array_map(
                    static fn (\PhpToken $x): string => $x->text,
                    array_slice($t, $p + 2, $close - $p - 2)
                );
                if ($types === [self::FAILURE] && $body === ['throw', $variable, ';']) {
                    break;
                }
                $broad = array_values(array_intersect($types, self::BROAD))[0] ?? null;
            }
            if ($broad !== null) {
                $sites[] = [$t[$i]->line, $broad];
            }
        }

        return $sites;
    }

    /**
     * What each imported name stands for: `use A\B;`, `use A\B as C;` and `use A\{B, C as D};`.
     *
     * @param list<\PhpToken> $t
     * @return array<string, string>
     */
    private static function imports(array $t): array
    {
        $imports = [];
        foreach ($t as $i => $token) {
            if ($token->id !== T_USE || in_array($t[$i + 1]->text ?? '', ['(', ''], true)) {
                continue;
            }
            $prefix = '';
            for ($k = $i + 1; isset($t[$k]) && !in_array($t[$k]->text, [';', '}'], true); $k++) {
                if (!in_array($t[$k]->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }
                $name = ltrim($t[$k]->text, '\\');
                if (($t[$k + 1]->id ?? 0) === T_NS_SEPARATOR) {
                    $prefix = $name . '\\';
                    continue;
                }
                $alias = ($t[$k + 1]->id ?? 0) === T_AS ? $t[$k + 2]->text : substr(
                    $name,
                    (int) strrpos('\\' . $name, '\\')
                );
                $imports[$alias] = $prefix . $name;
                $k += ($t[$k + 1]->id ?? 0) === T_AS ? 2 : 0;
            }
        }

        return $imports;
    }

    /**
     * The index of the brace closing the block opened at $open, and whether fail() is called in it.
     *
     * @param list<\PhpToken> $t
     * @return array{int, bool}
     */
    private static function block(array $t, int $open): array
    {
        $depth = 0;
        $fails = false;
        $n = count($t);
        for ($k = $open; $k < $n; $k++) {
            if ($t[$k]->text === '{') {
                $depth++;
            } elseif ($t[$k]->text === '}' && --$depth === 0) {
                return [$k, $fails];
            }
            if ($t[$k]->text === 'fail' && in_array($t[$k - 1]->text, ['->', '::'], true) && ($t[$k + 1]->text ?? '') === '(') {
                $fails = true;
            }
        }

        return [$n - 1, $fails];
    }
}
