<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * What LtvCurrencies::of() answers (the account's currency, and whether it
 * has another) holds only at the moment it was read. A sum read later can
 * hold a sale the answer does not know, and shows it as the account's money.
 * So each call of it is inside a callback handed to Connection::atOneMoment(),
 * or in a private method that is called from such callbacks alone.
 *
 * It follows a call within one file, by the method's name. A callback handed
 * on in a variable is refused, not followed.
 */
final class LtvReadsAtOneMomentTest extends TestCase
{
    public function testTheCurrenciesAreReadAtTheMomentOfTheSums(): void
    {
        $calls = 0;
        $apart = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (stripos($source, 'LtvCurrencies') !== false && !str_ends_with($file, '/LtvCurrencies.php')) {
                [$found, $wrong] = self::scan($source);
                $calls += $found;
                foreach ($wrong as $line) {
                    $apart[] = "$file:$line";
                }
            }
        }
        self::assertSame([], $apart, 'LtvCurrencies::of() read outside Connection::atOneMoment()');
        self::assertGreaterThanOrEqual(12, $calls, 'the scan sees the calls');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function shapes(): iterable
    {
        $of = 'LtvCurrencies::of($c, 1)';
        yield 'an arrow function' => ["\$c->atOneMoment(fn () => $of);", true];
        yield 'a closure' => ["\$c->atOneMoment(static function () use (\$c) { \$cur = $of; return \$cur; });", true];
        yield 'a private method' => ["class A { function a() { return \$this->c->atOneMoment(fn () => \$this->b()); } private function b() { $of; } }", true];
        yield 'two private methods' => ["class A { function a() { return \$this->c->atOneMoment(fn () => \$this->b()); } private function b() { \$this->d(); } private function d() { $of; } }", true];
        yield 'bare' => ["$of;", false];
        yield 'fully named, in another case' => ['\Prosper202\Ltv\ltvcurrencies::OF($c, 1);', false];
        yield 'beside the callback' => ["\$c->atOneMoment(fn () => 1, $of);", false];
        yield 'in another call' => ["\$c->transaction(fn () => $of);", false];
        yield 'a private method also called apart' => ["class A { function a() { \$this->b(); return \$this->c->atOneMoment(fn () => \$this->b()); } private function b() { $of; } }", false];
        yield 'a private method nothing calls' => ["class A { private function b() { $of; } }", false];
        yield 'a public method' => ["class A { function a() { return \$this->c->atOneMoment(fn () => \$this->b()); } function b() { $of; } }", false];
        yield 'a private method handed on by name' => ["class A { function a() { \$this->c->atOneMoment(fn () => \$this->b()); return [\$this, 'b']; } private function b() { $of; } }", false];
        yield 'a callback in a variable' => ["\$f = fn () => $of; \$c->atOneMoment(\$f);", false];
        yield 'after an interpolation' => ["class A { private function b() { \$x = \"{\$y}\"; } function a() { $of; } }", false];
        yield 'the call as a value' => ['$f = LtvCurrencies::of(...);', false];
    }

    /** @dataProvider shapes */
    public function testTheScanReadsEachShape(string $code, bool $held): void
    {
        [$found, $wrong] = self::scan('<?php ' . $code);
        self::assertSame(1, $found);
        self::assertSame($held, $wrong === []);
    }

    /** @return array{int, list<int>} the calls of LtvCurrencies::of(), and the lines of those not held */
    private static function scan(string $source): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($source), static fn (\PhpToken $t): bool => !$t->isIgnorable()));
        [$held, $methods] = self::places($tokens);
        $calls = 0;
        $wrong = [];
        foreach ($tokens as $i => $token) {
            $class = explode('\\', $token->text);
            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && strcasecmp(end($class), 'LtvCurrencies') === 0
                && ($tokens[$i + 1] ?? null)?->is(T_DOUBLE_COLON) && strcasecmp($tokens[$i + 2]->text, 'of') === 0) {
                $calls++;
                if ($tokens[$i + 4]->is(T_ELLIPSIS) || !self::isHeld($i, $tokens, $held, $methods)) {
                    $wrong[] = $token->line;
                }
            }
        }

        return [$calls, $wrong];
    }

    /**
     * For each token, whether it is in a callback written as the first
     * argument of atOneMoment(), and the method it is in.
     *
     * @param list<\PhpToken> $tokens
     * @return array{list<bool>, list<?array{name: string, private: bool}>}
     */
    private static function places(array $tokens): array
    {
        $held = $methods = $open = [];
        $method = null;
        foreach ($tokens as $i => $token) {
            if ($token->is([')', ']', '}'])) {
                array_pop($open);
            }
            $held[] = in_array(true, array_column($open, 'held'), true);
            $methods[] = array_values(array_filter(array_column($open, 'method')))[0] ?? null;
            if ($token->is(T_FUNCTION) && ($tokens[$i + 1] ?? null)?->is(T_STRING)) {
                $private = false;
                for ($j = $i - 1; $j >= 0 && $tokens[$j]->is([T_PRIVATE, T_PROTECTED, T_PUBLIC, T_STATIC, T_FINAL, T_ABSTRACT]); $j--) {
                    $private = $private || $tokens[$j]->is(T_PRIVATE);
                }
                $method = ['name' => strtolower($tokens[$i + 1]->text), 'private' => $private];
            } elseif ($token->is(',') && $open !== []) {
                $open[array_key_last($open)]['held'] = false; // The next argument is no part of the callback.
            } elseif ($token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $callback = $tokens[$i + 1]->is(T_STATIC) ? $tokens[$i + 2] : $tokens[$i + 1];
                $body = $token->is('{') && $method !== null && array_filter(array_column($open, 'method')) === [];
                $open[] = [
                    'held' => $token->is('(') && $i > 1 && strcasecmp($tokens[$i - 1]->text, 'atOneMoment') === 0
                        && $tokens[$i - 2]->is(T_OBJECT_OPERATOR) && $callback->is([T_FN, T_FUNCTION]),
                    'method' => $body ? $method : null,
                ];
            }
        }

        return [$held, $methods];
    }

    /**
     * @param list<\PhpToken> $tokens
     * @param list<bool> $held
     * @param list<?array{name: string, private: bool}> $methods
     * @param list<string> $via the methods already followed
     */
    private static function isHeld(int $at, array $tokens, array $held, array $methods, array $via = []): bool
    {
        if ($held[$at]) {
            return true;
        }
        $method = $methods[$at];
        if ($method === null || !$method['private'] || in_array($method['name'], $via, true)) {
            return false;
        }
        $callers = 0;
        foreach ($tokens as $i => $token) {
            if (strcasecmp(trim($token->text, '\'"'), $method['name']) !== 0 || $tokens[$i - 1]->is(T_FUNCTION)) {
                continue;
            }
            // Named in any other way (a string, a first-class callable), it can be called from anywhere.
            if (!$tokens[$i - 1]->is(T_OBJECT_OPERATOR) || !$tokens[$i + 1]->is('(') || $tokens[$i + 2]->is(T_ELLIPSIS)
                || !self::isHeld($i, $tokens, $held, $methods, [...$via, $method['name']])) {
                return false;
            }
            $callers++;
        }

        return $callers > 0;
    }
}
