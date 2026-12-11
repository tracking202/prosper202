<?php

declare(strict_types=1);

namespace Tests\Support;

use LogicException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A test deletes what glob() matched only through ScratchFiles, which refuses
 * a directory outside the temp directory and reads '' as nothing made.
 *
 * Three V3 teardowns ran `glob(self::$state . '/{,.}[!.]*')` after a setUp
 * that had returned before setting `$state`, and unlinked every entry of `/`.
 * This reads `array_map('unlink'|'rmdir', glob(...))` and a `foreach` over
 * `glob(...)` whose body unlinks or removes the loop's variable. It does not
 * see glob's answer kept in a variable first, a delete of a named file under
 * a directory that may be '', or `rm -rf` (which refuses '').
 */
final class ScratchFilesOnlyDeleteInsideTheTempDirTest extends TestCase
{
    public function testNoTestDeletesWhatGlobMatchedByHand(): void
    {
        $found = [];
        $root = dirname(__DIR__);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = (string) $file;
            if (!str_ends_with($path, '.php') || $path === __DIR__ . '/ScratchFiles.php' || $path === __FILE__ || str_contains($path, '/fixtures/')) {
                continue;
            }
            $source = file_get_contents($path);
            self::assertIsString($source, $path);
            foreach (self::handDeletes($source) as $line) {
                $found[] = substr($path, strlen($root) + 1) . ':' . $line;
            }
        }

        self::assertSame([], $found, "Delete what glob() matched with ScratchFiles::removeMatching() or removeDirectory():\n" . implode("\n", $found));
    }

    /** @dataProvider plantedDeletes */
    public function testTheScanSeesEverySpelling(string $code, int $expected): void
    {
        self::assertCount($expected, self::handDeletes("<?php\n" . $code), $code);
    }

    /** @return iterable<string, array{string, int}> */
    public static function plantedDeletes(): iterable
    {
        yield 'array_map unlink' => ["array_map('unlink', glob(\$d . '/*') ?: []);", 1];
        yield 'array_map rmdir, double quotes, case' => ["ARRAY_MAP(\"RmDir\", glob(\$d . '/*'));", 1];
        yield 'array_map, qualified' => ["\\array_map('\\\\unlink', \\glob(\$d . '/*'));", 1];
        yield 'foreach unlink' => ["foreach (glob(\$d . '/*') ?: [] as \$f) { @unlink(\$f); }", 1];
        yield 'foreach braceless' => ["foreach (\\glob(\$d . '/*') as \$f) \\unlink(\$f);", 1];
        yield 'foreach key and value' => ["foreach (glob(\$d . '/*') as \$k => \$f) { if (is_file(\$f)) { unlink(\$f); } }", 1];
        yield 'foreach rmdir in a ternary' => ["foreach (glob(\$d . '/*') ?: [] as \$f) { is_dir(\$f) ? rmdir(\$f) : unlink(\$f); }", 1];
        yield 'foreach alternative syntax' => ["foreach (glob(\$d . '/*') as \$f): unlink(\$f); endforeach;", 1];
        yield 'foreach that only reads' => ["foreach (glob(\$d . '/*') as \$f) { echo file_get_contents(\$f); }", 0];
        yield 'foreach that deletes another file' => ["foreach (glob(\$d . '/*') as \$f) { unlink(\$other); }", 0];
        yield 'array_map of a read' => ["array_map('file_get_contents', glob(\$d . '/*'));", 0];
        yield 'method named unlink' => ["foreach (glob(\$d . '/*') as \$f) { \$fs->unlink(\$f); }", 0];
    }

    public function testTheHelperRefusesAnythingOutsideTheTempDirectory(): void
    {
        $decoy = self::decoy();
        try {
            foreach (['relative/dir', $decoy, $decoy . '/../' . basename($decoy)] as $dir) {
                self::assertRefused(static fn () => ScratchFiles::removeDirectory($dir), $dir);
            }
            // A pattern nothing matches: were the refusal missing, still nothing goes.
            foreach (['/', sys_get_temp_dir() . '/..'] as $dir) {
                self::assertRefused(static fn () => ScratchFiles::removeMatching($dir, 'p202-scratch-no-such-entry-*'), $dir);
            }
            self::assertFileExists($decoy . '/canary', 'a refusal deletes nothing');
        } finally {
            @unlink($decoy . '/canary');
            @rmdir($decoy);
        }

        // '' is a directory never made: the teardown after a skipped setUp.
        ScratchFiles::removeDirectory('', '{,.}[!.]*', GLOB_BRACE);
        self::assertNull(ScratchFiles::removeMatching(sys_get_temp_dir() . '/p202-scratch-never-made-' . bin2hex(random_bytes(4))));
    }

    public function testTheHelperRefusesAPatternThatLeavesTheDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/p202-scratch-pattern-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            foreach (['', '/p202-scratch-no-such-entry-*', '../p202-scratch-no-such-entry-*', 'a/../../p202-scratch-no-such-entry-*'] as $pattern) {
                self::assertRefused(static fn () => ScratchFiles::removeMatching($dir, $pattern), $pattern);
            }
        } finally {
            rmdir($dir);
        }
    }

    public function testTheHelperRefusesALinkOutOfTheTempDirectory(): void
    {
        $target = sys_get_temp_dir() . '/p202-scratch-target-' . bin2hex(random_bytes(4));
        $link = sys_get_temp_dir() . '/p202-scratch-link-' . bin2hex(random_bytes(4));
        $decoy = self::decoy();
        mkdir($target);
        try {
            // A link inside temp to a directory inside temp is followed.
            symlink($target, $link);
            self::assertSame(realpath($target), ScratchFiles::removeMatching($link, 'nothing-matches-*'));
            unlink($link);

            symlink($decoy, $link);
            self::assertRefused(static fn () => ScratchFiles::removeDirectory($link), $link);
            self::assertFileExists($decoy . '/canary');
        } finally {
            @unlink($link);
            @rmdir($target);
            @unlink($decoy . '/canary');
            @rmdir($decoy);
        }
    }

    public function testTheHelperRemovesWhatItIsAsked(): void
    {
        $dir = sys_get_temp_dir() . '/p202-scratch-remove-' . bin2hex(random_bytes(4));
        mkdir($dir . '/empty', 0777, true);
        touch($dir . '/a.txt');
        touch($dir . '/.hidden');
        touch($dir . '/keep.log');

        self::assertSame(realpath($dir), ScratchFiles::removeMatching($dir, '*.txt'));
        self::assertFileDoesNotExist($dir . '/a.txt');
        self::assertFileExists($dir . '/keep.log');

        ScratchFiles::removeDirectory($dir, '{,.}[!.]*', GLOB_BRACE);
        self::assertDirectoryDoesNotExist($dir);
    }

    /** A directory outside the temp directory, holding one file that must survive. */
    private static function decoy(): string
    {
        $decoy = __DIR__ . '/p202-scratch-decoy-' . bin2hex(random_bytes(4));
        mkdir($decoy);
        touch($decoy . '/canary');
        $temp = realpath(sys_get_temp_dir());
        if ($temp !== false && str_starts_with((string) realpath($decoy), $temp . '/')) {
            unlink($decoy . '/canary');
            rmdir($decoy);
            self::markTestSkipped('The checkout is inside the temp directory, so it has no directory outside it to refuse.');
        }

        return $decoy;
    }

    private static function assertRefused(callable $delete, string $what): void
    {
        try {
            $delete();
            self::fail("'$what' was not refused");
        } catch (LogicException $e) {
            self::assertStringContainsString('Refusing', $e->getMessage());
        }
    }

    /**
     * The lines of $source that delete glob()'s answer by hand.
     *
     * @return list<int>
     */
    private static function handDeletes(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $lines = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (self::isCall($tokens, $i, 'array_map')) {
                $arg = $tokens[$i + 2] ?? null;
                if (is_array($arg) && $arg[0] === T_CONSTANT_ENCAPSED_STRING
                    && in_array(ltrim(strtolower(stripslashes(substr($arg[1], 1, -1))), '\\'), ['unlink', 'rmdir'], true)
                    && ($tokens[$i + 3] ?? null) === ','
                    && self::isCall($tokens, $i + 4, 'glob')) {
                    $lines[] = $tokens[$i][2];
                }
                continue;
            }
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FOREACH || ($tokens[$i + 1] ?? null) !== '(' || !self::isCall($tokens, $i + 2, 'glob')) {
                continue;
            }
            $close = self::matching($tokens, $i + 1);
            $variable = null;
            for ($j = $close - 1; $j > $i; $j--) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_VARIABLE) {
                    $variable = $tokens[$j][1];
                    break;
                }
            }
            if ($variable === null) {
                continue;
            }
            [$from, $to] = self::body($tokens, $close + 1);
            for ($j = $from; $j < $to; $j++) {
                foreach (['unlink', 'rmdir'] as $name) {
                    if (self::isCall($tokens, $j, $name)
                        && is_array($tokens[$j + 2] ?? null) && $tokens[$j + 2][1] === $variable
                        && in_array($tokens[$j + 3] ?? null, [')', ','], true)) {
                        $lines[] = $tokens[$i][2];
                        break 3;
                    }
                }
            }
        }

        return $lines;
    }

    /** @param list<mixed> $tokens */
    private static function isCall(array $tokens, int $i, string $name): bool
    {
        $t = $tokens[$i] ?? null;
        if (!is_array($t) || !in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
            || ltrim(strtolower($t[1]), '\\') !== $name || ($tokens[$i + 1] ?? null) !== '(') {
            return false;
        }
        $before = $tokens[$i - 1] ?? null;

        return !is_array($before) || !in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true);
    }

    /** @param list<mixed> $tokens */
    private static function matching(array $tokens, int $open): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $open; $i < $count; $i++) {
            $t = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if (in_array($t, ['(', '{', '['], true) || (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif (in_array($t, [')', '}', ']'], true)) {
                if (--$depth === 0) {
                    return $i;
                }
            }
        }

        return $count - 1;
    }

    /**
     * The token range of a loop body starting at $start: a block, the
     * alternative syntax up to `endforeach`, or one statement.
     *
     * @param list<mixed> $tokens
     * @return array{int, int}
     */
    private static function body(array $tokens, int $start): array
    {
        if (($tokens[$start] ?? null) === '{') {
            return [$start + 1, self::matching($tokens, $start)];
        }
        $count = count($tokens);
        if (($tokens[$start] ?? null) === ':') {
            for ($i = $start + 1; $i < $count; $i++) {
                if (is_array($tokens[$i]) && $tokens[$i][0] === T_ENDFOREACH) {
                    return [$start + 1, $i];
                }
            }

            return [$start + 1, $count];
        }
        $depth = 0;
        for ($i = $start; $i < $count; $i++) {
            $t = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if (in_array($t, ['(', '{', '['], true)) {
                $depth++;
            } elseif (in_array($t, [')', '}', ']'], true)) {
                $depth--;
            } elseif ($t === ';' && $depth === 0) {
                return [$start, $i];
            }
        }

        return [$start, $count];
    }
}
