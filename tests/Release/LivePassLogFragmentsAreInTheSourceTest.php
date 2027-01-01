<?php

declare(strict_types=1);

namespace Tests\Release;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * A live pass that greps a log for a `p202 <subject>: …` sentence fails once
 * the code words it differently, and only when someone next runs that pass.
 * Each such fragment in tests/live/*.sh is found here in the served tree's
 * PHP: its literal pieces, split at the pass's shell variables and the
 * regex's own wildcards, in order within one statement, where adjacent
 * string literals joined by `.` read as one.
 *
 * A fragment is a grep pattern, or the needle of `has`/`hasnt`, starting
 * `p202 <subject>:`. Not seen: a sentence built by a function the
 * statement calls, a sentence greps match without that prefix, and other
 * scripts than tests/live/*.sh.
 */
final class LivePassLogFragmentsAreInTheSourceTest extends TestCase
{
    /** reclick-backfill-cron.sh's two, at least: fewer means the scan stopped finding them. */
    private const FLOOR = 2;

    public function testEveryLogFragmentALivePassGrepsForIsInTheSource(): void
    {
        $statements = [];
        foreach (SourceScan::phpFiles() as $source) {
            if (str_contains($source, 'p202 ')) {
                array_push($statements, ...self::statements($source));
            }
        }
        $found = 0;
        $missing = [];
        $passes = glob(SourceScan::repoRoot() . '/tests/live/*.sh');
        self::assertNotEmpty($passes);
        foreach ($passes as $pass) {
            $shell = file_get_contents($pass);
            self::assertIsString($shell, $pass);
            foreach (self::fragments($shell) as [$line, $quoted, $fixed]) {
                $found++;
                if (!self::inSource(self::pieces($quoted, $fixed), $statements)) {
                    $missing[] = 'tests/live/' . basename($pass) . ':' . $line . ': ' . $quoted;
                }
            }
        }

        self::assertGreaterThanOrEqual(self::FLOOR, $found, 'the live passes\' log fragments were found');
        self::assertSame([], $missing, "A live pass greps for a log sentence the code no longer says.\n"
            . 'Make the pass grep for what the code logs now, with a shell variable where the code puts a'
            . ' value.');
    }

    /** @return iterable<string, array{string, list<array{int, string, bool}>}> */
    public static function shellShapes(): iterable
    {
        yield 'grep -c, a variable inside' => [
            'eq "$(grep -c "p202 re-click backfill: click $BAD " "$OUT/cron.err")" 1 "the log names it"',
            [[1, '"p202 re-click backfill: click $BAD "', false]],
        ];
        yield 'grep -qF is a fixed string' => [
            'grep -qF "p202 goals: refused" "$LOG" || bad x',
            [[1, '"p202 goals: refused"', true]],
        ];
        yield 'grep -e' => ["grep -c -e 'p202 goals: x' \"\$LOG\"", [[1, "'p202 goals: x'", false]]];
        yield "has's needle, not its label" => [
            "x\n  hasnt \"\$LOG\" 'p202 goals: x' \"p202 goals: the label\"",
            [[2, "'p202 goals: x'", true]],
        ];
        yield 'a CLI hint is not a log sentence' => ['has "$OUT/cli.err" "p202 campaign list" "names it"', []];
        yield 'a label is not grepped' => ['eq "$(field x)" "stale" "p202 system info: stale"', []];
        yield 'a comment is not a grep' => ['  # grep -c "p202 goals: x" "$LOG"', []];
        yield 'another word first' => ['grep -c "the p202 goals: x" "$LOG"', []];
    }

    /**
     * @dataProvider shellShapes
     * @param list<array{int, string, bool}> $expected
     */
    public function testTheFragmentsTakenFromAPass(string $shell, array $expected): void
    {
        self::assertSame($expected, self::fragments($shell));
    }

    /** @return iterable<string, array{string, bool, list<string>}> */
    public static function pieceShapes(): iterable
    {
        yield 'split at variables and .*' => [
            '"p202 a: click $BAD .*stepped in ${RUNS} runs"',
            false,
            ['p202 a: click ', 'stepped in ', ' runs'],
        ];
        yield 'a command substitution' => ['"p202 a: $(date +%s) left"', false, ['p202 a: ', ' left']];
        yield "a regex's dot is a wildcard" => ['"p202 a: 1.5 \\.x [0-9]* y"', false, ['p202 a: 1', '5 .x ', ' y']];
        yield "a fixed string's dot is a dot" => ['"p202 a: 1.5 [0-9]*"', true, ['p202 a: 1.5 [0-9]*']];
        yield 'single quotes expand nothing' => ["'p202 a: \$X'", true, ['p202 a: $X']];
        yield 'escapes in double quotes' => ['"p202 a: \\"q\\" \\$X"', true, ['p202 a: "q" $X']];
    }

    /**
     * @dataProvider pieceShapes
     * @param list<string> $expected
     */
    public function testThePiecesOfAFragment(string $quoted, bool $fixed, array $expected): void
    {
        self::assertSame($expected, self::pieces($quoted, $fixed));
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function sourceShapes(): iterable
    {
        $log = "<?php\nerror_log('p202 a: click ' . \$id . ' could not' . \"\\n\" . ' be had' . (\$n === null\n"
            . "    ? '; next' : '); stepped in ' . \$n . ' runs, so'));\n";
        yield 'pieces in order across a concatenation' => [$log, ['p202 a: click ', 'stepped in ', ' runs'], true];
        yield 'adjacent literals read as one' => [$log, ['p202 a: click ', " could not\n be had"], true];
        yield 'out of order' => [$log, [' runs', 'p202 a: click '], false];
        yield 'a piece across a value' => [$log, ['p202 a: click could not'], false];
        yield 'a piece the code does not say' => [$log, ['p202 a: click ', 'stepped over in '], false];
        yield 'interpolated' => [
            "<?php error_log(\"p202 b: user \$u, {\$x['y']} rows\");",
            ['p202 b: user ', ' rows'],
            true,
        ];
        yield 'pieces in two statements' => ["<?php f('p202 c: one'); g('two');", ['p202 c: one', 'two'], false];
        yield 'escaped quotes' => ["<?php f('p202 d: it\\'s');", ["p202 d: it's"], true];
    }

    /**
     * @dataProvider sourceShapes
     * @param list<string> $pieces
     */
    public function testWhatCountsAsInTheSource(string $source, array $pieces, bool $expected): void
    {
        self::assertSame($expected, self::inSource($pieces, self::statements($source)));
    }

    /**
     * The quoted fragments a pass greps for: line, the quoted pattern, and
     * whether it is a fixed string (`grep -F`, `has`, `hasnt`) or a regex.
     *
     * @return list<array{int, string, bool}>
     */
    private static function fragments(string $shell): array
    {
        $quoted = '("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\')';
        $found = [];
        foreach (explode("\n", $shell) as $i => $line) {
            if (preg_match('/^\s*#/', $line) === 1) {
                continue;
            }
            $hits = [];
            preg_match_all('/\bgrep((?:\s+-[A-Za-z]+)*)\s+' . $quoted . '/', $line, $greps, PREG_SET_ORDER);
            foreach ($greps as $g) {
                $hits[] = [$g[2], preg_match('/^-[A-Za-z]*F|\s-[A-Za-z]*F/', $g[1]) === 1];
            }
            if (preg_match('/^\s*(?:has|hasnt)\s+(?:' . $quoted . '|\S+)\s+' . $quoted . '/', $line, $h) === 1) {
                $hits[] = [$h[2], true];
            }
            foreach ($hits as [$pattern, $fixed]) {
                if (preg_match('/^["\']\^?p202 [A-Za-z][\w .\/-]*:/', $pattern) === 1) {
                    $found[] = [$i + 1, $pattern, $fixed];
                }
            }
        }

        return $found;
    }

    /**
     * What a fragment says literally: the pieces between its shell
     * expansions and, in a regex, its wildcards.
     *
     * @return list<string>
     */
    private static function pieces(string $quoted, bool $fixed): array
    {
        $cut = "\0";
        $body = substr($quoted, 1, -1);
        if ($quoted[0] === '"') {
            $body = strtr($body, ['\\\\' => "\1", '\\$' => "\2"]);
            $body = (string) preg_replace('/\$(?:\{[^}]*\}|\([^)]*\)|[A-Za-z_]\w*|[0-9@*#?$!-])/', $cut, $body);
            $body = strtr((string) preg_replace('/\\\\([`"])/', '$1', $body), ["\1" => '\\', "\2" => '$']);
        }
        if (!$fixed) {
            $body = (string) preg_replace('/^\^|\$$/', '', $body);
            $body = (string) preg_replace_callback(
                '/\\\\(.)|\[\^?\]?[^]]*\](?:\*|\\\\[+?])?|\.(?:\*|\\\\[+?])?|\*/',
                static fn (array $m): string => isset($m[1]) && $m[1] !== '' && str_contains('.[]*^$/', $m[1])
                    ? $m[1]
                    : $cut,
                $body
            );
        }

        return array_values(array_filter(explode($cut, $body), static fn (string $p): bool => trim($p) !== ''));
    }

    /**
     * Each statement of a PHP source as the text its string literals say:
     * literals joined by `.` run together, and anything else between them
     * (a variable, a call, a comma) is a NUL no piece can span.
     *
     * @return list<string>
     */
    private static function statements(string $source): array
    {
        $statements = [];
        $text = '';
        foreach (token_get_all($source) as $token) {
            $id = is_array($token) ? $token[0] : $token;
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $raw = substr($token[1], 1, -1);
                $text .= $token[1][0] === "'" ? strtr($raw, ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes($raw);
            } elseif ($id === T_ENCAPSED_AND_WHITESPACE) {
                $text .= stripcslashes($token[1]);
            } elseif ($id === ';') {
                $statements[] = $text;
                $text = '';
            } elseif (!in_array($id, ['.', '"', T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                $text .= "\0";
            }
        }
        $statements[] = $text;

        return $statements;
    }

    /**
     * @param list<string> $pieces
     * @param list<string> $statements
     */
    private static function inSource(array $pieces, array $statements): bool
    {
        if ($pieces === []) {
            return false;
        }
        $quoted = array_map(static fn (string $p): string => preg_quote($p, '/'), $pieces);
        $pattern = '/' . implode('.*?', $quoted) . '/s';
        foreach ($statements as $statement) {
            if (str_contains($statement, $pieces[0]) && preg_match($pattern, $statement) === 1) {
                return true;
            }
        }

        return false;
    }
}
