<?php

declare(strict_types=1);

namespace Tests\Auth;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * One account's sign-in attempts are counted, checked and logged one at a
 * time (documentation/invariants/auth.md, AUTH-19;
 * SignInThrottleHoldsUnderABurstIntegrationTest runs it under a burst). A
 * page that asked AUTH::is_rate_limited() outside the account's sign-in lock
 * would let every request in flight together through the count, so: the
 * throttle is asked only through AUTH::begin_sign_in_attempt(), every page
 * that checks a sign-in password begins the attempt first, and lets the lock
 * go only after the attempt's log row.
 */
final class SignInCountsBeforeItChecksTest extends TestCase
{
    /** Files that check a sign-in password with AUTH::authenticate(). */
    private const CHECKERS = ['202-login.php'];

    /**
     * Calls of $method (after `::` or `->`) in $source, as token positions.
     *
     * @return list<int>
     */
    private static function calls(string $source, string $method): array
    {
        $tokens = \PhpToken::tokenize($source);
        $at = [];
        foreach ($tokens as $i => $token) {
            if (!$token->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                continue;
            }
            $name = $tokens[$i + 1] ?? null;
            if ($name !== null && $name->is(T_STRING) && strtolower($name->text) === strtolower($method)) {
                $at[] = $i;
            }
        }

        return $at;
    }

    public function testTheThrottleIsAskedOnlyThroughTheAttempt(): void
    {
        $askers = [];
        $checkers = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (!str_contains(strtolower($source), 'is_rate_limited') && !str_contains(strtolower($source), 'authenticate')) {
                continue;
            }
            if (self::calls($source, 'is_rate_limited') !== []) {
                $askers[] = $file;
            }
            foreach (self::calls($source, 'authenticate') as $at) {
                $tokens = \PhpToken::tokenize($source);
                if (strtolower($tokens[$at - 1]->text) === 'auth') {
                    $checkers[] = $file;
                }
            }
        }

        self::assertSame(['202-config/functions-auth.php'], $askers, 'is_rate_limited() is asked by AUTH alone');
        self::assertSame(self::CHECKERS, array_values(array_unique($checkers)));
    }

    public function testEveryPasswordCheckBeginsTheAttemptFirstAndStopsWhenRefused(): void
    {
        foreach (self::CHECKERS as $file) {
            $source = (string) file_get_contents(SourceScan::repoRoot() . '/' . $file);
            $begin = self::calls($source, 'begin_sign_in_attempt');
            $check = self::calls($source, 'authenticate');
            self::assertCount(1, $begin, $file);
            self::assertCount(1, $check, $file);
            self::assertLessThan($check[0], $begin[0], "$file begins the attempt before it checks the password");
            $between = implode('', array_map(
                static fn (\PhpToken $t): string => $t->text,
                array_slice(\PhpToken::tokenize($source), $begin[0], $check[0] - $begin[0])
            ));
            self::assertMatchesRegularExpression(
                '/\$rate_limited = \$begun\[\'throttled\'\];.*if \(\$rate_limited\) \{\s*\$error\[\'user\'\] =/s',
                $between,
                "$file sets an error when the attempt is refused"
            );
            self::assertStringContainsString('if (!$error) {', substr($between, (int) strrpos($between, '$login_result = null;')),
                "$file checks the password only when there is no error");
            $end = self::calls($source, 'end_sign_in_attempt');
            $append = self::calls($source, 'append');
            self::assertCount(1, $end, $file);
            self::assertCount(1, $append, $file);
            self::assertLessThan($end[0], $append[0], "$file writes the attempt's row before it lets the lock go");
            self::assertLessThan($end[0], $check[0], $file);
        }
    }
}
