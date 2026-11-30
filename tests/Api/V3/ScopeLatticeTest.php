<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Auth;
use Api\V3\Support\AiConnect;
use PHPUnit\Framework\TestCase;
use Tests\Support\Property;

/**
 * The API key scope rule as a lattice, executed on every member of a finite
 * domain (documentation/invariants/auth.md, AUTH-01 to AUTH-05).
 *
 * The rule never names an area: Auth::scopesSatisfy() reads `<area>` only to
 * build `<area>:write`. So two areas that tokens are held in, and a third
 * that no token names, stand for all 25: every subset of the 11 tokens
 * (`*`, read, write, stage, three per area for two areas, and the marker of
 * an unreadable scope) against every check on the three areas.
 */
final class ScopeLatticeTest extends TestCase
{
    private const AREAS = ['campaigns', 'clicks'];
    private const UNHELD_AREA = 'reports';
    private const ACTIONS = ['read', 'write', 'stage'];

    /** @return list<string> */
    private static function tokens(): array
    {
        $tokens = ['*', 'read', 'write', 'stage', Auth::MALFORMED_SCOPE];
        foreach (self::AREAS as $area) {
            foreach (self::ACTIONS as $action) {
                $tokens[] = $area . ':' . $action;
            }
        }
        return $tokens;
    }

    /** @return list<string> */
    private static function checks(): array
    {
        $checks = [];
        foreach ([...self::AREAS, self::UNHELD_AREA] as $area) {
            foreach (self::ACTIONS as $action) {
                $checks[] = $area . ':' . $action;
            }
        }
        return $checks;
    }

    /** @return iterable<list<string>> every subset of tokens() */
    private static function subsets(): iterable
    {
        $tokens = self::tokens();
        $n = count($tokens);
        for ($mask = 0; $mask < (1 << $n); $mask++) {
            $set = [];
            for ($i = 0; $i < $n; $i++) {
                if (($mask >> $i) & 1) {
                    $set[] = $tokens[$i];
                }
            }
            yield $set;
        }
    }

    /**
     * The documented grammar for one token, written out here on its own:
     * `*` passes everything; read/write/stage pass every area's check of
     * that action, and write also read and stage; `<area>:<action>` the
     * same within its area.
     */
    private static function tokenGrants(string $token, string $check): bool
    {
        [$area, $action] = explode(':', $check);
        $implied = ['read' => ['read'], 'stage' => ['stage'], 'write' => ['read', 'write', 'stage']];
        if ($token === '*') {
            return true;
        }
        if (isset($implied[$token])) {
            return in_array($action, $implied[$token], true);
        }
        $parts = explode(':', $token);
        if (count($parts) !== 2 || $parts[0] !== $area || !isset($implied[$parts[1]])) {
            return false;
        }
        return in_array($action, $implied[$parts[1]], true);
    }

    /** @param list<string> $scopes */
    private static function key(array $scopes): Auth
    {
        $class = new \ReflectionClass(Auth::class);
        $auth = $class->newInstanceWithoutConstructor();
        $class->getConstructor()?->invoke($auth, 7, ['user'], $scopes);
        return $auth;
    }

    public function testAKeyPassesACheckExactlyWhenOneOfItsTokensGrantsIt(): void
    {
        $checks = self::checks();
        $count = Property::exhaust(
            'scopesSatisfy(S, c) is the union over S of the documented grant of each token',
            self::subsets(),
            static function (array $scopes) use ($checks): void {
                foreach ($checks as $check) {
                    $expected = false;
                    foreach ($scopes as $token) {
                        $expected = $expected || self::tokenGrants($token, $check);
                    }
                    self::assertSame($expected, Auth::scopesSatisfy($scopes, $check), $check);
                }
            }
        );
        self::assertSame(2048, $count);
    }

    public function testATokenMoreNeverTakesAnAnswerAway(): void
    {
        $checks = self::checks();
        $tokens = self::tokens();
        Property::exhaust(
            'S within S\' and scopesSatisfy(S, c) imply scopesSatisfy(S\', c)',
            self::subsets(),
            static function (array $scopes) use ($checks, $tokens): void {
                foreach ($tokens as $more) {
                    $wider = array_values(array_unique([...$scopes, $more]));
                    foreach ($checks as $check) {
                        if (Auth::scopesSatisfy($scopes, $check)) {
                            self::assertTrue(Auth::scopesSatisfy($wider, $check), "$check after adding $more");
                        }
                    }
                }
            }
        );
    }

    public function testWriteImpliesReadAndStageAndStageImpliesNeither(): void
    {
        Property::exhaust(
            'a key that passes <area>:write passes <area>:read and <area>:stage',
            self::subsets(),
            static function (array $scopes): void {
                foreach ([...self::AREAS, self::UNHELD_AREA] as $area) {
                    if (Auth::scopesSatisfy($scopes, $area . ':write')) {
                        self::assertTrue(Auth::scopesSatisfy($scopes, $area . ':read'), $area);
                        self::assertTrue(Auth::scopesSatisfy($scopes, $area . ':stage'), $area);
                    }
                }
            }
        );
        // The propose-only shape: stage alone reads nothing and writes nothing.
        foreach (['stage', 'campaigns:stage'] as $token) {
            self::assertFalse(Auth::scopesSatisfy([$token], 'campaigns:read'));
            self::assertFalse(Auth::scopesSatisfy([$token], 'campaigns:write'));
        }
        self::assertFalse(Auth::scopesSatisfy(['read'], 'campaigns:stage'));
    }

    public function testAnAreasTokensReachNoOtherArea(): void
    {
        $own = array_map(static fn (string $a): string => 'campaigns:' . $a, self::ACTIONS);
        foreach ([[], [$own[0]], [$own[1]], [$own[2]], $own, [...$own, Auth::MALFORMED_SCOPE]] as $scopes) {
            foreach (['clicks', self::UNHELD_AREA, 'users', 'system', 'sync'] as $other) {
                foreach (self::ACTIONS as $action) {
                    self::assertFalse(Auth::scopesSatisfy($scopes, $other . ':' . $action));
                }
            }
        }
    }

    /**
     * POST /users/{id}/api-keys lets a scoped key name a token only when
     * coversScopeToken() says so (UsersController::createApiKey()). What the
     * new key then passes is the union of what each of its tokens grants
     * (the first test), so the rule per token is the whole rule: nothing a
     * minted token passes is something its maker does not. The checks are
     * the route checks, and the three questions asked of the token list
     * itself: full scope (hasFullScope()), `write` or full
     * (StagedChangesController, AdConnectionKeyAccess), and `read`, `write`
     * or full (StagedChangesController's list of every area).
     */
    public function testAKeyNeverMintsATokenThatPassesWhatItDoesNot(): void
    {
        $checks = self::checks();
        $mintable = array_values(array_filter(self::tokens(), Auth::isValidScopeToken(...)));
        self::assertCount(10, $mintable);
        $questions = [
            'full' => static fn (array $s): bool => in_array('*', $s, true),
            'write anywhere' => static fn (array $s): bool => in_array('*', $s, true) || in_array('write', $s, true),
            'read anywhere' => static fn (array $s): bool => in_array('*', $s, true)
                || in_array('read', $s, true) || in_array('write', $s, true),
            'stage anywhere' => static fn (array $s): bool => in_array('*', $s, true)
                || in_array('stage', $s, true) || in_array('write', $s, true),
        ];
        $minted = 0;
        Property::exhaust(
            'coversScopeToken(S, t) implies every check [t] passes, S passes',
            self::subsets(),
            static function (array $scopes) use ($checks, $mintable, $questions, &$minted): void {
                $maker = self::key($scopes);
                foreach ($mintable as $token) {
                    if (!$maker->coversScopeToken($token)) {
                        continue;
                    }
                    $minted++;
                    foreach ($checks as $check) {
                        if (Auth::scopesSatisfy([$token], $check)) {
                            self::assertTrue(Auth::scopesSatisfy($scopes, $check), "$token passes $check");
                        }
                    }
                    foreach ($questions as $name => $asks) {
                        if ($asks([$token])) {
                            self::assertTrue($asks($scopes), "$token answers '$name'");
                        }
                    }
                }
            }
        );
        self::assertGreaterThan(1000, $minted);
    }

    /** A key covers every token it holds: it can always make a copy of itself. */
    public function testAKeyCoversItsOwnTokens(): void
    {
        Property::exhaust(
            't in S implies coversScopeToken(S, t)',
            self::subsets(),
            static function (array $scopes): void {
                $maker = self::key($scopes);
                foreach ($scopes as $token) {
                    self::assertTrue($maker->coversScopeToken($token), $token);
                }
            }
        );
    }

    /**
     * What createApiKey() stores (the tokens joined by commas) is what
     * fromRequest() reads back: every valid token, alone and in pairs.
     */
    public function testAStoredScopeIsReadBackAsWritten(): void
    {
        $valid = ['*', 'read', 'write', 'stage'];
        foreach (Auth::KNOWN_SCOPE_AREAS as $area) {
            foreach (self::ACTIONS as $action) {
                $valid[] = $area . ':' . $action;
            }
        }
        self::assertCount(79, $valid);
        $pairs = static function () use ($valid): iterable {
            foreach ($valid as $a) {
                yield [$a];
                foreach ($valid as $b) {
                    if ($a !== $b) {
                        yield [$a, $b];
                    }
                }
            }
        };
        $count = Property::exhaust(
            'parseScopes(implode(",", T)) = T for valid tokens T',
            $pairs(),
            static function (array $tokens): void {
                foreach ($tokens as $token) {
                    self::assertTrue(Auth::isValidScopeToken($token));
                }
                self::assertSame($tokens, Auth::parseScopes(implode(',', $tokens)));
                self::assertSame($tokens, Auth::parseScopes((string) json_encode($tokens)));
            }
        );
        self::assertSame(79 + 79 * 78, $count);
    }

    /**
     * Full access is read only from a blank scope (a key from before scopes)
     * or one that spells `*`: every string of up to five characters over the
     * characters the parser treats specially.
     */
    public function testNoStoredScopeReadsAsFullAccessUnlessBlankOrStar(): void
    {
        $alphabet = ['*', ',', '[', ']', '"', ' ', 'a', ':'];
        $strings = static function () use ($alphabet): iterable {
            $level = [''];
            for ($length = 1; $length <= 5; $length++) {
                $next = [];
                foreach ($level as $prefix) {
                    foreach ($alphabet as $char) {
                        $next[] = $prefix . $char;
                        yield $prefix . $char;
                    }
                }
                $level = $next;
            }
        };
        $count = Property::exhaust(
            '"*" in parseScopes(raw) implies raw is blank or holds "*"; and the list is never empty',
            $strings(),
            static function (string $raw): void {
                $scopes = Auth::parseScopes($raw);
                self::assertNotSame([], $scopes);
                if (in_array('*', $scopes, true)) {
                    self::assertTrue(trim($raw) === '' || str_contains($raw, '*'));
                }
            }
        );
        self::assertSame(8 + 64 + 512 + 4096 + 32768, $count);
    }

    /**
     * An AI connection's three accesses are a chain, and the access offered
     * for approving again passes the refused check and keeps what the key
     * has: every check on every known area, for a key of each access.
     */
    public function testAnAiConnectionsAccessesAreAChain(): void
    {
        $scopesOf = static fn (string $access): array => explode(',', (string) AiConnect::scopeFor($access));
        $rank = array_flip(AiConnect::ACCESSES);
        $cases = static function (): iterable {
            foreach (Auth::KNOWN_SCOPE_AREAS as $area) {
                foreach (self::ACTIONS as $action) {
                    yield $area . ':' . $action;
                }
            }
        };
        $count = Property::exhaust(
            'read within propose within write, and accessToApprove covers the check and the key',
            $cases(),
            static function (string $check) use ($scopesOf, $rank): void {
                [$read, $propose, $write] = array_map($scopesOf, AiConnect::ACCESSES);
                if (Auth::scopesSatisfy($read, $check)) {
                    self::assertTrue(Auth::scopesSatisfy($propose, $check));
                }
                if (Auth::scopesSatisfy($propose, $check)) {
                    self::assertTrue(Auth::scopesSatisfy($write, $check));
                }
                foreach (AiConnect::ACCESSES as $held) {
                    $offer = AiConnect::accessToApprove($check, $scopesOf($held));
                    if ($offer === null) {
                        self::assertFalse(Auth::scopesSatisfy($write, $check));
                        continue;
                    }
                    self::assertTrue(Auth::scopesSatisfy($scopesOf($offer), $check));
                    self::assertGreaterThanOrEqual($rank[$held], $rank[$offer]);
                }
            }
        );
        self::assertSame(75, $count);
    }
}
