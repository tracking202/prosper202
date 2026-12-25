<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Tests\Support\AssembledStrings;
use Tests\Support\SourceScan;

/**
 * No served click-path file builds a read from a string: a value reaches a
 * statement through a placeholder. The files are every script of
 * tracking202/redirect and tracking202/static and what they share (SHARED).
 *
 * Asked four ways, each of which refuses what it cannot read:
 *  - nothing is escaped by hand;
 *  - nothing runs a statement unprepared (RUNNERS, by any spelling of the
 *    name, a string naming one included);
 *  - what is prepared is literal text: string literals, the visit fragments
 *    that check their own argument (FRAGMENTS), a variable every write of
 *    which in the file is that, or a function named here that returns it;
 *  - every string holding a SELECT, wherever it goes, is literal text too.
 *
 * LISTED holds the calls that are neither, by their text, each with why; it
 * only shrinks. Not seen: a class outside SHARED (its reads take a
 * Connection), a value an included file leaves in a variable, and a method
 * called by a name computed from parts that never form it.
 */
final class ClickPathReadsArePreparedTest extends TestCase
{
    private const SHARED = [
        '202-config/connect2.php', '202-config/functions-shared.php', '202-config/static-endpoint-helpers.php',
        '202-config/Click/ClickPathReads.php', '202-config/Lpo/ClickContext.php', '202-config/Rotator/RuleOrder.php',
    ];

    /** Run a statement as it stands; the value is where its SQL is among the arguments, from the end of an optional handle. */
    private const RUNNERS = [
        'query', 'real_query', 'multi_query', '_mysqli_query', 'mysqli_query', 'mysqli_real_query', 'mysqli_multi_query',
        'memcache_mysql_fetch_assoc', 'foreach_memcache_mysql_fetch_assoc', 'p202cachedread',
    ];

    /** Prepare a statement => which argument is its SQL. */
    private const PREPARES = [
        'prepare' => 0, 'prepareread' => 0, 'preparewrite' => 0, 'execute_query' => 0, 'mysqli_prepare' => 1,
        'mysqli_execute_query' => 1, 'p202preparedrow' => 1, 'p202preparedrows' => 1, 'p202preparedread' => 1,
    ];

    /** Static calls that answer a piece of SQL, and refuse an argument that is not a placeholder, digits or an alias. */
    private const FRAGMENTS = [
        'LatestVisit::of', 'LatestVisit::orderBy', 'LatestVisit::anyVisitIsLead', 'LatestVisit::isLatest',
        'FirstVisit::of', 'AdClickIdColumns::rowJoin', 'self::orderBy',
    ];

    /** Functions that return a read, whose own text the last question holds. */
    private const BUILDERS = ['p202PostbackClickSql()', 'p202ClickSourceSql()', 'p202PixelClickSql()'];

    /** @var array<string, array<string, string>> file => call => why */
    private const LISTED = [
        'tracking202/redirect/lp.php' => [
            'query($vars[\Prosper202\Click\PurLinkDestination::PARAM]??null)' => 'PurLinkDestination::query(), a URL\'s query',
        ],
        '202-config/static-endpoint-helpers.php' => [
            'prepareWrite($sql)' => 'the UPDATE of a click\'s cost, a write: one of four literals',
        ],
        '202-config/connect2.php' => [
            'query($user_sql)' => 'SET session sql_mode, one of two constants',
            'memcache_mysql_fetch_assoc($user_sql,false,0)' => 'the install\'s privacy setting, a constant statement',
        ],
        '202-config/functions-shared.php' => [
            'query($sql)' => '_mysqli_query() and p202CachedRead() themselves: this test holds their callers',
            'query($report_sql)' => 'the INSERT of 202_mysql_errors, a write',
            'p202CachedRead($connection,$sql,$allowCaching,$minutes,' => 'memcache_mysql_fetch_assoc() and its list'
                . ' twin themselves: this test holds their callers',
            'p202PreparedRead($db,$sql,$ids)' => 'p202PreparedRow() and p202PreparedRows() themselves, held above',
            'prepareRead($sql)' => 'p202PreparedRead() itself, held through those two',
        ],
        '202-config/Click/ClickPathReads.php' => [
            'prepareRead($sql)' => 'setupRow(), whose callers each hand it one literal SELECT',
        ],
        '202-config/Rotator/RuleOrder.php' => [
            'p202PreparedRows($db,$sql,$ids)' => 'activeRules()\'s default reader, handed the two texts built above it',
        ],
    ];

    /** Hand escapes left, each a write's. */
    private const ESCAPES = ['202-config/functions-shared.php' => [3, 'the row of 202_mysql_errors']];

    /** @return array<string, string> */
    private static function files(): array
    {
        $files = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (preg_match('~^tracking202/(?:redirect|static)/~', $path) === 1 || in_array($path, self::SHARED, true)) {
                $files[$path] = $source;
            }
        }

        return $files;
    }

    public function testNoClickPathFileBuildsAReadFromAString(): void
    {
        $files = self::files();
        self::assertSame([], array_diff(self::SHARED, array_keys($files)));
        $reads = 0;
        $problems = [];
        $used = [];
        foreach ($files as $path => $source) {
            [$found, $read] = self::problems($source);
            $reads += $read;
            foreach ($found as [$line, $what, $call]) {
                if ($call !== null) {
                    foreach (array_keys(self::LISTED[$path] ?? []) as $listed) {
                        if (str_starts_with($call, $listed)) {
                            $used["$path $listed"] = true;
                            continue 2;
                        }
                    }
                }
                $problems[] = "$path:$line $what";
            }
        }
        self::assertSame([], $problems, "Bind the value: p202PreparedRow(), p202PreparedRows() or ClickPathReads:\n  "
            . implode("\n  ", $problems));
        self::assertGreaterThan(40, $reads, 'the reads the scan sees');
        $listed = [];
        foreach (self::LISTED as $path => $calls) {
            foreach (array_keys($calls) as $call) {
                $listed["$path $call"] = true;
            }
        }
        self::assertSame([], array_diff_key($listed, $used), 'listed calls the files no longer make: remove them');
    }

    public function testNothingOnTheClickPathIsEscapedByHand(): void
    {
        $found = [];
        foreach (self::files() as $path => $source) {
            $count = self::escapes($source);
            if ($count > 0) {
                $found[$path] = $count;
            }
        }
        self::assertSame(array_map(static fn (array $entry): int => $entry[0], self::ESCAPES), $found);
    }

    /** @return iterable<string, array{string}> */
    public static function built(): iterable
    {
        yield 'a quoted value' => ['$r = p202PreparedRow($db, "SELECT a FROM t WHERE id=\'" . $id . "\'", [], 0);'];
        yield 'a cast one' => ['$r = p202PreparedRow($db, \'SELECT a FROM t WHERE id=\' . (int) $id, []);'];
        yield 'interpolated' => ['$r = p202PreparedRow($db, "SELECT a FROM t WHERE id=$id", []);'];
        yield 'in a heredoc' => ["\$r = p202PreparedRow(\$db, <<<SQL\nSELECT a FROM t WHERE id={\$row['id']}\nSQL, []);"];
        yield 'appended' => ['$sql = "SELECT a FROM t"; $sql .= " WHERE id=" . $id; $r = p202PreparedRow($db, $sql, []);'];
        yield 'through another variable' => ['$w = " WHERE id=$id"; $sql = "SELECT a FROM t" . $w; $s = $conn->prepareRead($sql);'];
        yield 'formatted' => ['$s = $conn->prepareRead(sprintf("SELECT a FROM t WHERE id=%d", $id));'];
        yield 'imploded' => ['$s = $conn->prepareRead("SELECT a FROM t WHERE id IN (" . implode(",", $ids) . ")");'];
        yield 'one branch of two' => ['if ($x) { $sql = "SELECT a FROM t"; } else { $sql = f($id); } $s = $db->prepare($sql);'];
        yield 'by reference' => ['$sql = "SELECT a FROM t"; $p = &$sql; $p .= $id; $s = $db->prepare($sql);'];
        yield 'by foreach' => ['$sql = "SELECT a FROM t"; foreach ($all as $sql) { $s = $db->prepare($sql); }'];
        yield 'destructured' => ['$sql = "SELECT a FROM t"; [$sql] = f($id); $s = $db->prepare($sql);'];
        yield 'coalesced' => ['$sql ??= "SELECT a FROM t" . $id; $s = $db->prepare($sql);'];
        yield 'an index of an array' => ['$s = $db->prepare($sql["read"]);'];
        yield 'a parameter' => ['function read($db, $sql) { return $db->prepare($sql); }'];
        yield 'a fragment handed a variable' => ['$s = $db->prepare("SELECT a FROM " . LatestVisit::of($id) . " AS c");'];
        yield 'a fragment of another class' => ['$s = $db->prepare("SELECT a FROM " . Other::of("?") . " AS c");'];
        yield 'a constant statement run unprepared with a value' => ['$r = $db->query("SELECT a FROM t WHERE id=$id");'];
        yield 'run unprepared' => ['$r = $db->query($sql);'];
        yield 'run nullsafe' => ['$r = $db?->Query($sql);'];
        yield 'run by the global function' => ['$r = \_mysqli_query($db, $sql);'];
        yield 'run by mysqli\'s function' => ['$r = MYSQLI_QUERY($db, $sql);'];
        yield 'read through the cache' => ['$r = memcache_mysql_fetch_assoc($db, $sql, 0);'];
        yield 'a list through the cache' => ['$r = foreach_memcache_mysql_fetch_assoc($db, $sql);'];
        yield 'as a first-class callable' => ['$run = $db->query(...); $r = $run($sql);'];
        yield 'as a callable array' => ['$r = call_user_func([$db, "query"], $sql);'];
        yield 'as a name joined up' => ['$f = "mysqli_" . \'query\'; $r = $f($db, $sql);'];
        yield 'as a braced name' => ['$r = $db->{"query"}($sql);'];
        yield 'as a method in a variable' => ['$r = $db->$method($sql);'];
        yield 'built and handed on' => ['return "SELECT a FROM t WHERE id=" . $id;'];
        yield 'in lower case' => ['return "select a from t where id=" . $id;'];
        yield 'the verb joined up' => ['return "SEL" . "ECT a FROM t WHERE id=" . $id;'];
        yield 'with a leading CTE' => ['return "WITH x AS (SELECT 1) SELECT a FROM x WHERE id=" . $id;'];
        yield 'evaluated' => ['eval("return 1;");'];
        yield 'extracted' => ['extract($_GET);'];
        yield 'a variable variable' => ['$$name = 1;'];
    }

    /** @dataProvider built */
    public function testTheScanRefusesEverySpelling(string $code): void
    {
        self::assertNotSame([], self::problems("<?php\nuse Prosper202\\Click\\LatestVisit;\n" . $code)[0], $code);
    }

    /** @return iterable<string, array{string}> */
    public static function prepared(): iterable
    {
        yield 'a literal' => ['$r = p202PreparedRow($db, "SELECT a FROM t WHERE id = ?", [$id], 0);'];
        yield 'joined literals' => ['$s = $conn->prepareRead("SELECT a FROM t" . \' WHERE id = ?\');'];
        yield 'a nowdoc' => ["\$s = \$conn->prepareRead(<<<'SQL'\nSELECT a FROM t WHERE id = ?\nSQL);"];
        yield 'a variable written once' => ['$sql = "SELECT a FROM t WHERE id = ?"; $r = p202PreparedRows($db, $sql, [$id]);'];
        yield 'a variable of a variable' => ['$sql = "SELECT a FROM t"; $o = $sql . " ORDER BY a"; $s = $conn->prepareRead($o);'];
        yield 'a visit' => ['$s = $c->prepareRead("SELECT a FROM " . \Prosper202\Click\LatestVisit::of("?") . " AS c");'];
        yield 'a builder' => ['$r = p202PreparedRow($db, p202PostbackClickSql(), [$id, $id], 0);'];
        yield 'a write' => ['$s = $c->prepareWrite("INSERT INTO t SET a = ?");'];
        yield 'a select box' => ['if (tag === "SELECT") { return "a"; }'];
        yield 'a method that is not a runner' => ['$a = $this->queryString($sql); $b = $url->build($query);'];
    }

    /** @dataProvider prepared */
    public function testTheScanPassesAPreparedRead(string $code): void
    {
        self::assertSame([], self::problems("<?php\nuse Prosper202\\Click\\LatestVisit;\n" . $code)[0], $code);
    }

    public function testATypedIdIsReadOnlyFromItsOwnParameter(): void
    {
        $builder = static fn (string $type): string => "<?php function p202X($type \$clickId = null): string"
            . " { return 'SELECT a FROM t WHERE id = ' . (\$clickId ?? '?'); }";
        self::assertSame([], self::problems($builder('?int'))[0]);
        self::assertNotSame([], self::problems($builder('?string'))[0]);
        self::assertNotSame([], self::problems(str_replace('$clickId =', '$other =', $builder('?int')))[0]);
        self::assertNotSame([], self::problems(str_replace('{ return', "{ \$clickId = \$_GET['id'];\nreturn", $builder('?int')))[0]);
    }

    public function testAHandEscapeIsCountedInEverySpelling(): void
    {
        self::assertSame(5, self::escapes('<?php $db->real_escape_string($a); $db?->Real_Escape_String($a);'
            . ' mysqli_real_escape_string($db, $a); array_map([$db, "real_escape_string"], $a); $db->escape_string($a);'
            . ' // real_escape_string($a)' . "\n"));
    }

    private static function escapes(string $source): int
    {
        $count = 0;
        foreach (\PhpToken::tokenize($source) as $token) {
            if (!$token->isIgnorable() && stripos($token->text, 'escape_string') !== false) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array{list<array{int, string, ?string}>, int} [line, what, the call it is, if it is one], and the reads seen
     */
    private static function problems(string $source): array
    {
        $code = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $t): bool => !$t->isIgnorable()
        ));
        $keys = [];
        $problems = [];
        $reads = 0;
        foreach ($code as $i => $token) {
            $next = $code[$i + 1] ?? null;
            $before = $code[$i - 1] ?? null;
            $member = $before !== null && $before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]);
            if ($token->is([T_EVAL]) || $token->text === '$' || ($token->is(T_STRING) && strtolower($token->text) === 'extract' && !$member)) {
                $problems[] = [$token->line, 'writes variables the scan cannot name (' . $token->text . ')', null];
            }
            if ($member && !$token->is(T_STRING) && self::isCalled($code, $i)) {
                $problems[] = [$token->line, 'calls a method the scan cannot name', null];
            }
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && $before?->text === '[' && $next?->text === ']'
                && ($code[$i - 2] ?? null)?->is(T_VARIABLE)) {
                $keys[$token->line . strtolower(trim($token->text, '\'"'))] = true;
            }
            $name = SourceScan::callableName($token->id, $token->text);
            if ($name === null || $next?->text !== '(' || $before?->is(T_FUNCTION)) {
                continue;
            }
            $call = ltrim($token->text, '\\') . '(' . implode(',', array_map(self::text(...), self::arguments($code, $i + 1))) . ')';
            if (in_array($name, self::RUNNERS, true)) {
                $problems[] = [$token->line, "runs a statement unprepared: $call", $call];
            } elseif (isset(self::PREPARES[$name])) {
                $reads++;
                $why = self::unread($code, self::arguments($code, $i + 1)[self::PREPARES[$name]] ?? [], []);
                if ($why !== null) {
                    $problems[] = [$token->line, "prepares text the scan cannot vouch for ($why): $call", $call];
                }
            }
        }
        foreach (AssembledStrings::of($source) as $string) {
            $text = strtolower($string['text']);
            if (in_array($text, self::RUNNERS, true) && !isset($keys[$string['line'] . $text])) {
                $problems[] = [$string['line'], 'names a function that runs a statement unprepared', null];
            }
            if (preg_match('/\bSELECT\b.*\S/is', $string['text']) !== 1) {
                continue;
            }
            foreach ($string['holes'] as $hole) {
                if ($hole !== '' && !self::isFragment(self::typedId($hole, $source, $string['line']))) {
                    $problems[] = [$string['line'], "builds a SELECT with $hole", null];
                }
            }
        }

        return [$problems, $reads];
    }

    /** @param list<\PhpToken> $code */
    private static function isCalled(array $code, int $i): bool
    {
        if ($code[$i]->text === '{') {
            for ($depth = 0; isset($code[$i]); $i++) {
                $depth += ['{' => 1, '}' => -1][$code[$i]->text] ?? 0;
                if ($depth === 0) {
                    break;
                }
            }
        }

        return ($code[$i + 1] ?? null)?->text === '(';
    }

    /**
     * A hole with `($id ?? '?')` read as the placeholder, where the function
     * the line is in declares `?int $id` and names it nowhere before the line.
     */
    private static function typedId(string $hole, string $source, int $line): string
    {
        $above = implode("\n", array_slice(explode("\n", $source), 0, $line));
        $function = substr($above, (int) strrpos($above, 'function '));

        return (string) preg_replace_callback(
            '/(?:\(string\))?\(\$(\w+)\?\?\'\?\'\)/',
            static fn (array $m): string => preg_match('/\?int \$' . $m[1] . ' = null\b/', $function) === 1
                && preg_match_all('/\$' . $m[1] . '\b(?!\s*\?\?\s*[\'"]\?)/', $function) === 1 ? "'?'" : $m[0],
            $hole
        );
    }

    private static function isFragment(string $source): bool
    {
        if ($source === "'?'") {
            return true;
        }
        $literal = '(?:\'[^\'\\\\]*\'|"[^"\\\\$]*")';

        return preg_match('/^(?:\\\\?Prosper202\\\\Click\\\\)?([A-Za-z]+::[A-Za-z]+)\((?:' . $literal . '(?:,' . $literal . ')*)?\)\z/', $source, $m) === 1
            && in_array($m[1], self::FRAGMENTS, true);
    }

    /**
     * Why an expression is not literal text, or null when it is.
     *
     * @param list<\PhpToken> $code the file
     * @param list<\PhpToken> $of the expression
     * @param list<string> $seen variables being followed
     */
    private static function unread(array $code, array $of, array $seen): ?string
    {
        if ($of === []) {
            return 'no argument';
        }
        foreach (self::operands($of) as $operand) {
            $text = self::text($operand);
            $first = $operand[0] ?? null;
            if ($first === null) {
                return 'an empty operand';
            }
            if (count($operand) === 1 && $first->is(T_CONSTANT_ENCAPSED_STRING)) {
                continue;
            }
            if ($first->is(T_START_HEREDOC) && count(array_filter($operand, static fn (\PhpToken $t): bool
                => !$t->is([T_START_HEREDOC, T_ENCAPSED_AND_WHITESPACE, T_END_HEREDOC]))) === 0) {
                continue;
            }
            if (in_array($text, self::BUILDERS, true) || self::isFragment($text) || preg_match('/^self::[A-Z_]+\z/', $text) === 1) {
                continue;
            }
            if (count($operand) !== 1 || !$first->is(T_VARIABLE)) {
                return $text;
            }
            if (in_array($first->text, $seen, true)) {
                continue;
            }
            $why = self::unreadVariable($code, $first->text, [...$seen, $first->text]);
            if ($why !== null) {
                return $why;
            }
        }

        return null;
    }

    /**
     * Every occurrence of a variable in the file is a write of literal text
     * (`=`, `.=`, `??=`) or a read of its value; any other is refused.
     *
     * @param list<\PhpToken> $code
     * @param list<string> $seen
     */
    private static function unreadVariable(array $code, string $variable, array $seen): ?string
    {
        $written = false;
        foreach ($code as $i => $token) {
            if (!$token->is(T_VARIABLE) || $token->text !== $variable) {
                continue;
            }
            $before = $code[$i - 1]->text ?? '';
            $after = $code[$i + 1]->text ?? '';
            if (in_array($after, ['=', '.=', '??='], true) && in_array($before, [';', '{', '}', '(', ')', ':', 'else'], true)) {
                $value = [];
                for ($j = $i + 2, $depth = 0; isset($code[$j]); $j++) {
                    $depth += ['(' => 1, '[' => 1, '{' => 1, ')' => -1, ']' => -1, '}' => -1][$code[$j]->text] ?? 0;
                    if ($depth < 0 || ($depth === 0 && in_array($code[$j]->text, [';', ','], true))) {
                        break;
                    }
                    $value[] = $code[$j];
                }
                $why = self::unread($code, $value, $seen);
                if ($why !== null) {
                    return "$variable, written at line $token->line with $why";
                }
                $written = true;
            } elseif (!in_array($before, ['(', ',', '.', '=', '.=', 'return', '?', ':'], true)
                || !in_array($after, [')', ',', ';', '.', ':'], true)) {
                return "$variable, at line $token->line, in a place that may write it";
            }
        }

        return $written ? null : "$variable, which nothing here writes";
    }

    /**
     * An expression's operands, split at each `.` outside brackets.
     *
     * @param list<\PhpToken> $of
     * @return list<list<\PhpToken>>
     */
    private static function operands(array $of): array
    {
        return self::split($of, '.');
    }

    /**
     * @param list<\PhpToken> $code
     * @return list<list<\PhpToken>> the arguments of the call whose `(` is at $open
     */
    private static function arguments(array $code, int $open): array
    {
        $inside = [];
        for ($i = $open + 1, $depth = 0; isset($code[$i]); $i++) {
            $depth += ['(' => 1, '[' => 1, '{' => 1, ')' => -1, ']' => -1, '}' => -1][$code[$i]->text] ?? 0;
            $depth += $code[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) ? 1 : 0;
            if ($depth < 0) {
                break;
            }
            $inside[] = $code[$i];
        }

        return self::split($inside, ',');
    }

    /**
     * @param list<\PhpToken> $of
     * @return list<list<\PhpToken>>
     */
    private static function split(array $of, string $at): array
    {
        $parts = [[]];
        $depth = 0;
        foreach ($of as $token) {
            $depth += ['(' => 1, '[' => 1, '{' => 1, ')' => -1, ']' => -1, '}' => -1][$token->text] ?? 0;
            // `"{$x}"` opens with a token of its own (T_CURLY_OPEN, whose text is the brace counted above, or `${`).
            $depth += $token->is(T_DOLLAR_OPEN_CURLY_BRACES) ? 1 : 0;
            if ($depth === 0 && $token->text === $at) {
                $parts[] = [];
                continue;
            }
            $parts[count($parts) - 1][] = $token;
        }

        return $parts;
    }

    /** @param list<\PhpToken> $of */
    private static function text(array $of): string
    {
        return implode('', array_map(static fn (\PhpToken $t): string => $t->text, $of));
    }
}
