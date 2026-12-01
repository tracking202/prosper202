<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;

/**
 * Recording an answer under its Idempotency-Key comes after the write it
 * answers, so a failure there is never the request's answer (CLAUDE.md #13):
 * every putIdempotent() call in served code sits in a try whose catches do
 * not throw. The caller then answers success and says `not_recorded`.
 */
final class KeyRecordFailureIsNotTheAnswerTest extends TestCase
{
    /**
     * Sites that still let the failure through, and why. This list only
     * shrinks; a listed site that no longer does is a failure here.
     */
    private const LISTED = [
        // Replaced by the claim-based createJob of 1.9.81-sm-sync-jobs-sequences.
        'api/v3/Controllers/SyncController.php' => 'sync job creation, rewritten on the sync jobs branch',
    ];

    public function testEveryRecordOfAnAnswerUnderItsKeyIsCaughtWithoutBeingThrown(): void
    {
        $root = dirname(__DIR__, 3);
        $found = 0;
        $through = [];
        foreach (['api', '202-config'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!str_ends_with((string) $file, '.php')) {
                    continue;
                }
                $rel = substr((string) $file, strlen($root) + 1);
                foreach (self::callsLettingAFailureThrough((string) file_get_contents((string) $file), $found) as $line) {
                    $through[$rel][] = $line;
                }
            }
        }
        self::assertGreaterThanOrEqual(3, $found, 'the scan found the known calls');
        $unlisted = array_diff_key($through, self::LISTED);
        self::assertSame([], $unlisted, 'a failure to record an answer under its key reaches the caller at: ' . json_encode($unlisted));
        self::assertSame([], array_keys(array_diff_key(self::LISTED, $through)), 'a listed site no longer needs listing');
    }

    public function testTheScanSeesACallWhoseFailureIsThrown(): void
    {
        $n = 0;
        $bare = "<?php\n\$this->store->putIdempotent(\$s, \$k, \$r);\n";
        $rethrown = "<?php\ntry {\n    \$this->store->putIdempotent(\$s, \$k, \$r);\n} catch (\\Throwable \$e) {\n    log(\$e);\n    throw \$e;\n}\n";
        $caught = "<?php\ntry {\n    \$this->store->putIdempotent(\$s, \$k, \$r);\n} catch (\\Throwable \$e) {\n    log(\$e);\n}\n";
        $inner = "<?php\ntry {\n    try {\n        \$x->putIdempotent(1);\n    } catch (\\Throwable) {\n    }\n} catch (\\Throwable \$e) {\n    throw \$e;\n}\n";
        self::assertSame([2], self::callsLettingAFailureThrough($bare, $n));
        self::assertSame([3], self::callsLettingAFailureThrough($rethrown, $n));
        self::assertSame([], self::callsLettingAFailureThrough($caught, $n));
        self::assertSame([], self::callsLettingAFailureThrough($inner, $n));
        self::assertSame(4, $n);
    }

    /** @return list<int> the lines of putIdempotent() calls whose innermost try is missing or rethrows */
    private static function callsLettingAFailureThrough(string $source, int &$found): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])
        ));
        $lines = [];
        $frames = [];
        $pendingTry = false;
        foreach ($tokens as $i => $t) {
            if ($t->is(T_TRY)) {
                $pendingTry = true;
            } elseif ($t->text === '{' || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $frames[] = $pendingTry ? $i : null;
                $pendingTry = false;
            } elseif ($t->text === '}') {
                array_pop($frames);
            } elseif ($t->text === 'putIdempotent'
                && ($tokens[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                && ($tokens[$i + 1] ?? null)?->text === '(') {
                $found++;
                $try = null;
                foreach (array_reverse($frames) as $open) {
                    if ($open !== null) {
                        $try = $open;
                        break;
                    }
                }
                if ($try === null || self::catchesThrow($tokens, $try)) {
                    $lines[] = $t->line;
                }
            }
        }

        return $lines;
    }

    /** @param list<\PhpToken> $tokens */
    private static function catchesThrow(array $tokens, int $open): bool
    {
        $at = self::closing($tokens, $open) + 1;
        while (($tokens[$at] ?? null)?->is(T_CATCH)) {
            while ($tokens[$at]->text !== '{') {
                $at++;
            }
            $close = self::closing($tokens, $at);
            for ($k = $at; $k < $close; $k++) {
                if ($tokens[$k]->is(T_THROW)) {
                    return true;
                }
            }
            $at = $close + 1;
        }

        return false;
    }

    /** @param list<\PhpToken> $tokens */
    private static function closing(array $tokens, int $open): int
    {
        $depth = 0;
        for ($k = $open; $k < count($tokens); $k++) {
            if ($tokens[$k]->text === '{' || $tokens[$k]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($tokens[$k]->text === '}' && --$depth === 0) {
                return $k;
            }
        }

        return count($tokens) - 1;
    }
}
