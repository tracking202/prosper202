<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * CLAUDE.md #34: a MySQL failure is decided by the errno the server set,
 * never by its words, which follow the server's lc_messages and repeat
 * values as sent (a German server answers `Doppelter Eintrag … für
 * Schlüssel …`). Which key a duplicate met is asked of the table (a locking
 * read of the holder), and which table or column is missing of the schema
 * (Prosper202\Database\SchemaFacts).
 *
 * This refuses, in every served PHP file, a string match (str_contains,
 * strpos, preg_match, …) whose arguments read a failure's text: a
 * getMessage() call, an `->error` property, or a variable assigned from one
 * anywhere in the file. A match whose pattern reads the `[errno N]` tag
 * Connection and QueryException::of() append is reading the errno. Anything
 * else is listed below with why its text is not a MySQL failure's.
 *
 * A floor: a text that reaches a match through a parameter, a property or a
 * call is not seen (p202FailedQueryMessage() reads its $message parameter to
 * redact values out of it before it is logged, and decides nothing), nor a
 * comparison by `===`.
 */
final class MysqlErrorsAreReadByErrnoTest extends TestCase
{
    private const MATCHERS = ['str_contains', 'strpos', 'stripos', 'strrpos', 'str_starts_with', 'str_ends_with', 'strstr', 'stristr',
        'preg_match', 'preg_match_all', 'substr_count', 'in_array'];

    /** file => [matches, why the text is not a MySQL failure's] */
    private const NOT_MYSQL = [
        '202-config/AdPlatforms/OpenAiAds/OpenAiAdsCampaigns.php' => [1, 'the ad platform client\'s own answer'],
        'api/v3/Controllers/ConversionsController.php' => [1, 'a ledger exception\'s own words'],
        'tracking202/setup/_includes/app_goals.php' => [1, 'GoalEngineException\'s own words'],
        'tracking202/setup/_includes/campaign_goals.php' => [1, 'GoalEngineException\'s own words'],
        '202-account/attribution.php' => [1, 'the API\'s conflict answer'],
    ];

    /**
     * @return list<string> "file: matcher(...)" for each match that reads a failure's text and not its errno tag
     */
    public static function findings(string $file, string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        // Variables a failure's text is assigned to, anywhere in the file.
        $carriers = [];
        foreach ($tokens as $i => $t) {
            if (is_array($t) && $t[0] === T_VARIABLE && ($tokens[$i + 1] ?? null) === '=') {
                $end = self::statementEnd($tokens, $i + 2);
                // A variable given the errno read from the tag carries a number, not the words.
                if (self::readsText($tokens, $i + 2, $end, []) && !self::readsErrnoTag($tokens, $i + 2, $end)) {
                    $carriers[$t[1]] = true;
                }
            }
        }
        $out = [];
        foreach ($tokens as $i => $t) {
            if (!is_array($t) || !in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                || !in_array(strtolower(ltrim($t[1], '\\')), self::MATCHERS, true) || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }
            $before = $tokens[$i - 1] ?? null;
            if (is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }
            $end = self::closing($tokens, $i + 1);
            if (!self::readsText($tokens, $i + 2, $end, $carriers)) {
                continue;
            }
            if (self::readsErrnoTag($tokens, $i + 2, $end)) {
                continue;
            }
            $out[] = $file . ':' . $t[2] . ': ' . $t[1] . '()';
        }

        return $out;
    }

    /** @param array<int, mixed> $tokens @param array<string, true> $carriers */
    private static function readsText(array $tokens, int $from, int $to, array $carriers): bool
    {
        for ($k = $from; $k < $to; $k++) {
            $t = $tokens[$k];
            if (!is_array($t)) {
                continue;
            }
            if ($t[0] === T_STRING && strtolower($t[1]) === 'getmessage' && ($tokens[$k + 1] ?? null) === '(') {
                return true;
            }
            if ($t[0] === T_STRING && $t[1] === 'error' && is_array($tokens[$k - 1] ?? null)
                && in_array($tokens[$k - 1][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true) && ($tokens[$k + 1] ?? null) !== '(') {
                return true;
            }
            if ($t[0] === T_VARIABLE && isset($carriers[$t[1]])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, mixed> $tokens */
    private static function readsErrnoTag(array $tokens, int $from, int $to): bool
    {
        for ($k = $from; $k < $to; $k++) {
            $t = $tokens[$k];
            if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('/\\\\?\[errno /', $t[1]) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, mixed> $tokens */
    private static function closing(array $tokens, int $open): int
    {
        $depth = 0;
        for ($k = $open, $n = count($tokens); $k < $n; $k++) {
            $t = $tokens[$k];
            if ($t === '(' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) || $t === '[' || $t === '{') {
                $depth++;
            } elseif ($t === ')' || $t === ']' || $t === '}') {
                $depth--;
                if ($depth === 0) {
                    return $k;
                }
            }
        }

        return count($tokens);
    }

    /** @param array<int, mixed> $tokens */
    private static function statementEnd(array $tokens, int $from): int
    {
        $depth = 0;
        for ($k = $from, $n = count($tokens); $k < $n; $k++) {
            $t = $tokens[$k];
            if ($t === '(' || $t === '[' || $t === '{') {
                $depth++;
            } elseif ($t === ')' || $t === ']' || $t === '}') {
                if ($depth === 0) {
                    return $k;
                }
                $depth--;
            } elseif (($t === ';' || $t === ',') && $depth === 0) {
                return $k;
            }
        }

        return count($tokens);
    }

    public function testNoServedFileReadsAMysqlFailuresWords(): void
    {
        $found = [];
        $lines = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (str_starts_with($file, 'vendor/') || str_starts_with($file, 'go-cli/')) {
                continue;
            }
            foreach (self::findings($file, $source) as $finding) {
                $found[$file] = ($found[$file] ?? 0) + 1;
                $lines[] = $finding;
            }
        }
        $listed = array_map(static fn (array $entry): int => $entry[0], self::NOT_MYSQL);
        ksort($found);
        ksort($listed);
        self::assertSame($listed, $found, 'A match reads a failure\'s text. Decide a MySQL failure by Connection::isMysqlError() '
            . '(the errno); which key a duplicate met by a locking read of the holder; which table or column is missing by '
            . 'Prosper202\\Database\\SchemaFacts. A text that is no MySQL failure\'s is listed with why. Found: ' . implode('; ', $lines));
    }

    /** @return iterable<string, array{string, int}> */
    public static function shapes(): iterable
    {
        yield 'getMessage() in str_contains' => ['<?php if (str_contains($e->getMessage(), "uniq_user_domain")) {}', 1];
        yield 'a handle\'s error in preg_match' => ['<?php preg_match("/Duplicate/", $db->error);', 1];
        yield 'a nullsafe handle' => ['<?php str_contains($db?->error, "x");', 1];
        yield 'through a variable' => ['<?php $message = $current->getMessage(); if (preg_match("/for key/", $message) === 1) {}', 1];
        yield 'fully qualified' => ['<?php \\str_contains($e->getMessage(), "x");', 1];
        yield 'in any case' => ['<?php STR_CONTAINS($e->getMessage(), "x");', 1];
        yield 'the errno tag' => ['<?php preg_match(\'/ \[errno (\d+)\]\z/\', $e->getMessage(), $m);', 0];
        yield 'a method of the same name' => ['<?php $x->str_contains($e->getMessage());', 0];
        yield 'an error() call' => ['<?php str_contains($logger->error(), "x");', 0];
        yield 'no text' => ['<?php str_contains($name, "x");', 0];
    }

    /** @dataProvider shapes */
    public function testTheScanReadsEveryShape(string $code, int $findings): void
    {
        self::assertCount($findings, self::findings('x.php', $code));
    }
}
