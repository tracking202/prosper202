<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * The hand-built SQL left in the tree, counted release by release: it only
 * shrinks, and the pages of PAGES have none.
 *
 * New code reads and writes through a repository, Connection, or PageQueries
 * (a page's prepared statements). When the count falls, lower the last row of
 * REMAINING; a new version adds a row of its own.
 *
 * Read from the tokens, so a comment or a string that names a helper is not
 * counted, and case is not a way round. Not seen: a helper called through a
 * variable, and a raw query on a handle not named $db.
 */
final class LegacyDatabaseHelpersOnlyShrinkTest extends TestCase
{
    private const HELPERS = [
        'real_escape_string', '_mysqli_query', 'record_mysql_error', 'memcache_mysql_fetch_assoc', 'global $db', '$db->query',
    ];

    /** @var array<string, list<int>> uses of each of HELPERS, in its order, when the version was released */
    private const REMAINING = [
        '1.9.83' => [390, 126, 164, 3, 26, 141],
        '1.9.84' => [153, 58, 61, 3, 20, 87],
    ];

    /** Pages converted: none of HELPERS. */
    private const PAGES = ['202-account/', 'tracking202/setup/', 'tracking202/ajax/', 'tracking202/update/'];

    public function testTheCountIsTheReleasesOwnAndNeverGrows(): void
    {
        $files = SourceScan::phpFiles();
        self::assertGreaterThan(800, count($files), 'the scan walked the tree');
        $now = array_fill_keys(self::HELPERS, 0);
        foreach ($files as $source) {
            foreach (self::uses($source) as $helper => $count) {
                $now[$helper] += $count;
            }
        }

        $versions = array_keys(self::REMAINING);
        $current = self::version();
        self::assertSame($current, end($versions), "version.php names $current: give it its own row in REMAINING, no higher than the last");
        self::assertSame(
            array_combine(self::HELPERS, self::REMAINING[$current]),
            $now,
            'More than the row: use a repository, Connection or PageQueries. Fewer: lower the row.'
        );
        $last = null;
        foreach (self::REMAINING as $version => $row) {
            self::assertCount(count(self::HELPERS), $row, $version);
            foreach ($last === null ? [] : $row as $i => $count) {
                self::assertLessThanOrEqual($last[$i], $count, self::HELPERS[$i] . " grew in $version");
            }
            $last = $row;
        }
    }

    public function testTheConvertedPagesHoldNone(): void
    {
        $found = [];
        $scanned = array_fill_keys(self::PAGES, 0);
        foreach (SourceScan::phpFiles() as $path => $source) {
            foreach (self::PAGES as $dir) {
                if (str_starts_with($path, $dir)) {
                    $scanned[$dir]++;
                    $uses = array_filter(self::uses($source));
                    if ($uses !== []) {
                        $found[$path] = $uses;
                    }
                }
            }
        }
        self::assertGreaterThan(3, min($scanned), 'every directory of PAGES was read');
        self::assertSame([], $found, 'These pages use PageQueries, Connection or a repository');
    }

    /** @dataProvider spellings */
    public function testEverySpellingIsCounted(string $code, string $helper, int $count): void
    {
        $uses = self::uses("<?php\n" . $code);
        self::assertSame($count, $uses[$helper], $code);
        self::assertSame($count, array_sum($uses), 'and as nothing else');
    }

    /** @return array<string, array{string, string, int}> */
    public static function spellings(): array
    {
        return [
            'escape, a method' => ['$a = $db->real_escape_string($b);', 'real_escape_string', 1],
            'escape, nullsafe and any case' => ['$a = $this->db?->Real_Escape_String($b);', 'real_escape_string', 1],
            'escape, its alias' => ['$a = $db->escape_string($b);', 'real_escape_string', 1],
            'escape, the functions' => ['mysqli_real_escape_string($db, $b); \mysqli_escape_string($db, $b);', 'real_escape_string', 2],
            'escape, a first-class callable' => ['array_map($db->real_escape_string(...), $x);', 'real_escape_string', 1],
            '_mysqli_query, global' => ['\_mysqli_query($sql); _MYSQLI_QUERY ($db, $sql);', '_mysqli_query', 2],
            'its declaration is not a use' => ['function _mysqli_query($a) {}', '_mysqli_query', 0],
            'a method of its name is not it' => ['$x->_mysqli_query($sql);', '_mysqli_query', 0],
            'record_mysql_error' => ['$r = f() or record_mysql_error($sql);', 'record_mysql_error', 1],
            'memcache_mysql_fetch_assoc' => ['memcache_mysql_fetch_assoc($db, $sql);', 'memcache_mysql_fetch_assoc', 1],
            'global $db among others' => ['function f() { global $a, $db, $c; }', 'global $db', 1],
            'global without $db' => ['function f() { global $a; $db = 1; }', 'global $db', 0],
            'a raw query' => ['$db->query($sql); $this->db->query($sql); $db?->multi_query($sql); mysqli_query($db, $sql);', '$db->query', 4],
            'another object\'s query' => ['$pdo->query($sql);', '$db->query', 0],
            'a comment and a string' => ["// \$db->query() record_mysql_error()\n\$a = '_mysqli_query(\$sql)';", '_mysqli_query', 0],
        ];
    }

    /** @return array<string, int> by HELPERS */
    public static function uses(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn (array|string $t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $uses = array_fill_keys(self::HELPERS, 0);
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_GLOBAL) {
                for ($j = $i + 1; isset($tokens[$j]) && $tokens[$j] !== ';'; $j++) {
                    $uses['global $db'] += (int) (is_array($tokens[$j]) && $tokens[$j][1] === '$db');
                }
                continue;
            }
            $name = SourceScan::callableName($token[0], $token[1]);
            if ($name === null || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }
            $before = $tokens[$i - 1] ?? '';
            $before = is_array($before) ? $before[0] : $before;
            if (in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                $on = is_array($tokens[$i - 2] ?? null) ? ltrim($tokens[$i - 2][1], '$') : '';
                $helper = match (true) {
                    in_array($name, ['real_escape_string', 'escape_string'], true) => 'real_escape_string',
                    $on === 'db' && in_array($name, ['query', 'multi_query', 'real_query', 'execute_query'], true) => '$db->query',
                    default => null,
                };
            } elseif (in_array($before, [T_FUNCTION, T_DOUBLE_COLON, T_NEW], true)) {
                $helper = null;
            } else {
                $helper = match ($name) {
                    'mysqli_real_escape_string', 'mysqli_escape_string' => 'real_escape_string',
                    '_mysqli_query', 'record_mysql_error', 'memcache_mysql_fetch_assoc' => $name,
                    'mysqli_query', 'mysqli_multi_query', 'mysqli_real_query', 'mysqli_execute_query' => '$db->query',
                    default => null,
                };
            }
            if ($helper !== null) {
                $uses[$helper]++;
            }
        }

        return $uses;
    }

    private static function version(): string
    {
        $source = (string) file_get_contents(SourceScan::repoRoot() . '/202-config/version.php');
        self::assertSame(1, preg_match('/^\$version_string = \'([0-9.]+)\';$/m', $source, $m), 'version.php is read');

        return $m[1];
    }
}
