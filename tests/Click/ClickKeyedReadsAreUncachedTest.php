<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * A read of one click's row, by its id or its public id, is not cached,
 * anywhere in the served tree. p202PreparedRow() and memcache_mysql_fetch_assoc() keep a row
 * three minutes under its SQL, and a click's row changes under it: a redirector re-click keeps
 * the click's public id and rewrites where it goes, so cl.php sent the
 * visitor to the offer before while the click recorded the new one
 * (measured with memcached running), and off.php and offrtr.php rewrite the
 * rows they read. Each entry was per click, so it saved nothing but a reload.
 *
 * Read by the scan below: the SQL a call is handed (every assignment and
 * `.=` of its variable above the call in the file, since a branch may have
 * chosen any of them, or the string itself) names a click's id when one of
 * them holds click_id_public, `click_id =` or `click_id IN`; such a call
 * passes
 * 0, caching off (for a prepared read, its minutes). A cached call whose SQL the scan cannot find is refused by
 * name.
 */
final class ClickKeyedReadsAreUncachedTest extends TestCase
{
    /** The reads the scan finds today: a floor, so a scan that sees none fails. */
    private const KNOWN = [
        '202-config/connect2.php' => 1,
        'tracking202/redirect/off.php' => 1,
        'tracking202/redirect/offrtr.php' => 2,
        'tracking202/redirect/pci.php' => 1,
    ];

    public function testEveryReadOfOneClickIsUncached(): void
    {
        $found = [];
        $problems = [];
        // The whole served tree: a page that acts on a click is not always a click script.
        foreach (SourceScan::phpFiles() as $file => $source) {
            foreach (self::reads($source) as [$line, $keyed, $cached]) {
                if ($keyed === null) {
                    if ($cached) {
                        $problems[] = "$file:$line: a cached read whose SQL the scan cannot find";
                    }
                    continue;
                }
                if (!$keyed) {
                    continue;
                }
                $found[$file] = ($found[$file] ?? 0) + 1;
                if ($cached) {
                    $problems[] = "$file:$line reads one click's row through the cache";
                }
            }
        }
        ksort($found);

        self::assertSame(
            [],
            $problems,
            "Pass 0 (caching off) to a read of one click's row:\n  " . implode("\n  ", $problems)
        );
        self::assertSame(self::KNOWN, $found, 'the reads of one click the scan finds; list a new one');
    }

    /** @return iterable<string, array{string, list<array{int, ?bool, bool}>}> */
    public static function spellings(): iterable
    {
        yield 'cached, by public id' => [
            "<?php \$sql = \"SELECT a FROM t WHERE click_id_public='\" . \$p . \"'\";\n"
                . "\$r = memcache_mysql_fetch_assoc(\$db, \$sql);",
            [[2, true, true]],
        ];
        yield 'uncached, by id' => [
            "<?php \$sql = \"SELECT a FROM t WHERE c.click_id='\" . \$i . \"'\";\n"
                . "\$r = memcache_mysql_fetch_assoc(\$db, \$sql, 0);",
            [[2, true, false]],
        ];
        yield 'a list, cached' => [
            "<?php \$sql = 'SELECT a FROM t WHERE click_id = 5';\n"
                . "\$r = foreach_memcache_mysql_fetch_assoc(\$db, \$sql);",
            [[2, true, true]],
        ];
        yield 'an earlier assignment counts' => [
            "<?php \$sql = 'SELECT a FROM t WHERE click_id = 5';\n\$sql = 'SELECT b FROM u';\n"
                . "\$r = memcache_mysql_fetch_assoc(\$db, \$sql);",
            [[3, true, true]],
        ];
        yield 'either branch' => [
            "<?php if (\$p) { \$sql = 'SELECT a FROM t WHERE click_id_public = 5'; }\n"
                . "else { \$sql = 'SELECT a FROM t WHERE x = 1'; }\n\$r = memcache_mysql_fetch_assoc(\$db, \$sql);",
            [[3, true, true]],
        ];
        yield 'no assignment of another variable' => [
            "<?php \$other = 'SELECT a FROM t WHERE click_id = 5';\n\$sql = 'SELECT b FROM u';\n"
                . "\$r = memcache_mysql_fetch_assoc(\$db, \$sql);",
            [[3, false, true]],
        ];
        yield 'a string handed in' => [
            "<?php \$r = memcache_mysql_fetch_assoc(\$db, \"SELECT a FROM t WHERE click_id_public='1'\");",
            [[1, true, true]],
        ];
        yield 'another table' => [
            "<?php \$sql = 'SELECT a FROM 202_trackers WHERE tracker_id_public = 1';\n"
                . "\$r = memcache_mysql_fetch_assoc(\$db, \$sql);",
            [[2, false, true]],
        ];
        yield 'a prepared read, cached by default' => [
            "<?php \$sql = 'SELECT a FROM t WHERE click_id = ?';\n\$r = p202PreparedRow(\$db, \$sql, [\$id]);",
            [[2, true, true]],
        ];
        yield 'a prepared read of the rows, for no minutes' => [
            "<?php \$sql = 'SELECT a FROM t WHERE click_id = ?';\n\$r = \\p202PreparedRows(\$db, \$sql, [\$id], 0);",
            [[2, true, false]],
        ];
        yield 'SQL the scan cannot find' => ['<?php $r = memcache_mysql_fetch_assoc($db, build());', [[1, null, true]]];
        yield 'the older form, cached' => [
            "<?php \$sql = 'SELECT a WHERE click_id_public = 1';\n\$r = memcache_mysql_fetch_assoc(\$sql);",
            [[2, true, true]],
        ];
        yield 'the older form, uncached' => [
            "<?php \$sql = 'SELECT a WHERE click_id_public = 1';\n\$r = memcache_mysql_fetch_assoc(\$sql, 0);",
            [[2, true, false]],
        ];
        yield 'appended to' => [
            "<?php \$sql = 'SELECT a FROM t';\n\$sql .= ' WHERE click_id = 5';\n"
                . "\$r = memcache_mysql_fetch_assoc(\$db, \$sql);",
            [[3, true, true]],
        ];
        yield 'by a list of ids' => [
            "<?php \$sql = 'SELECT a FROM t WHERE click_id IN (1, 2)';\n"
                . "\$r = memcache_mysql_fetch_assoc(\$db, \$sql);",
            [[2, true, true]],
        ];
        yield 'appended to a start the scan cannot find' => [
            "<?php function f(\$db, \$sql) {\n\$sql .= ' WHERE a = 1';\n"
                . "return memcache_mysql_fetch_assoc(\$db, \$sql); }",
            [[3, null, true]],
        ];
        yield 'caching off by a variable' => [
            "<?php \$sql = 'SELECT a WHERE click_id = 1';\n\$r = memcache_mysql_fetch_assoc(\$db, \$sql, \$off);",
            [[2, true, true]],
        ];
    }

    /**
     * @dataProvider spellings
     * @param list<array{int, ?bool, bool}> $expected
     */
    public function testTheScanReadsEverySpelling(string $source, array $expected): void
    {
        self::assertSame($expected, self::reads($source));
    }

    /**
     * Each cached-read call in a source: its line, whether its SQL names one
     * click (null: the SQL could not be found), and whether it caches (any
     * third argument but 0 does).
     *
     * @return list<array{int, ?bool, bool}>
     */
    private static function reads(string $source): array
    {
        $code = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])
        ));
        $out = [];
        foreach ($code as $i => $t) {
            // How far after the SQL the argument that turns caching off stands.
            $switch = [
                'memcache_mysql_fetch_assoc' => 1, 'foreach_memcache_mysql_fetch_assoc' => 1,
                'p202PreparedRow' => 2, 'p202PreparedRows' => 2,
            ][ltrim($t->text, '\\')] ?? 0;
            $call = $t->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                && $switch !== 0
                && ($code[$i + 1] ?? null)?->text === '('
                && !($code[$i - 1] ?? null)?->is(T_FUNCTION);
            if (!$call) {
                continue;
            }
            $arguments = self::arguments($code, $i + 1);
            // ($db, $sql, $allowCaching) or the older ($sql, $allowCaching)
            $offset = $switch === 2 || (count($arguments[0]) === 1 && $arguments[0][0]->text === '$db') ? 1 : 0;
            $sql = $arguments[$offset] ?? [];
            $caching = $arguments[$offset + $switch] ?? null;
            $cached = $caching === null || array_map(static fn (\PhpToken $a): string => $a->text, $caching) !== ['0'];
            $text = null;
            if (count($sql) === 1 && $sql[0]->is(T_VARIABLE)) {
                $text = self::assignments($code, $i, $sql[0]->text);
            } elseif ($sql !== [] && $sql[0]->is([T_CONSTANT_ENCAPSED_STRING, T_START_HEREDOC, '"'])) {
                $text = implode(' ', array_map(static fn (\PhpToken $a): string => $a->text, $sql));
            }
            $keyed = $text === null ? null : preg_match('/click_id_public|\bclick_id\s*(?:=|IN\b)/i', $text) === 1;
            $out[] = [$t->line, $keyed, $cached];
        }

        return $out;
    }

    /**
     * The tokens of each argument of the call whose '(' is at $open.
     *
     * @param list<\PhpToken> $code
     * @return list<list<\PhpToken>>
     */
    private static function arguments(array $code, int $open): array
    {
        $arguments = [[]];
        $depth = 0;
        for ($j = $open, $n = count($code); $j < $n; $j++) {
            $text = $code[$j]->text;
            if (in_array($text, ['(', '[', '{'], true) || $code[$j]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
                if ($depth === 1) {
                    continue;
                }
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } elseif ($text === ',' && $depth === 1) {
                $arguments[] = [];
                continue;
            }
            $arguments[count($arguments) - 1][] = $code[$j];
        }

        return $arguments;
    }

    /**
     * The source of every assignment and `.=` of $variable above $before in
     * the file, each to its statement's end; null when there is no plain
     * assignment (appends alone are not the whole statement). Which one
     * reaches the call is a question of branches the scan does not follow,
     * so all of them are read: the loud direction.
     *
     * @param list<\PhpToken> $code
     */
    private static function assignments(array $code, int $before, string $variable): ?string
    {
        $sources = [];
        $plain = false;
        for ($j = $before - 1; $j >= 0; $j--) {
            $operator = $code[$j + 1] ?? null;
            if (!$code[$j]->is(T_VARIABLE) || $code[$j]->text !== $variable || $operator === null) {
                continue;
            }
            if ($operator->text !== '=' && !$operator->is(T_CONCAT_EQUAL)) {
                continue;
            }
            $plain = $plain || $operator->text === '=';
            $parts = [];
            for ($k = $j + 2, $n = count($code); $k < $n && $code[$k]->text !== ';'; $k++) {
                $parts[] = $code[$k]->text;
            }
            $sources[] = implode(' ', $parts);
        }

        return $plain ? implode(' ', $sources) : null;
    }
}
