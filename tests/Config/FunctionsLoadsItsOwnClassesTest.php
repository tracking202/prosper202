<?php

declare(strict_types=1);

namespace Tests\Config;

use PHPUnit\Framework\TestCase;

/**
 * 202-config/functions.php is loaded without connect.php by the pages that
 * run before there is a database (the setup wizard, setup.php, index.php's
 * PHP check, 202-Mobile/), so it registers the Composer autoloader itself:
 * without it the wizard's first page dies on the first class it reaches
 * (info_top()'s wallpaper fetch is Http\FixedHostRoute's).
 *
 * A fresh PHP process with no autoloader requires functions.php alone, then
 * resolves every fully qualified class named before `::` or after `new` in
 * each 202-config file that the require loaded, in a namespace (a global
 * name such as \DB is the installer's 202-config.php, there only with a
 * database). Not seen: a class named through an import or a relative name,
 * or built at runtime.
 */
final class FunctionsLoadsItsOwnClassesTest extends TestCase
{
    private const PROBE = <<<'PHP'
        $root = $argv[1];
        if (spl_autoload_functions() !== []) {
            fwrite(STDERR, "an autoloader was registered before functions.php\n");
            exit(2);
        }
        require $root . '/202-config/functions.php';
        $missing = [];
        $read = 0;
        foreach (get_included_files() as $file) {
            if (!str_starts_with($file, $root . '/202-config/')) {
                continue;
            }
            $read++;
            $tokens = token_get_all((string) file_get_contents($file));
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_NAME_FULLY_QUALIFIED) {
                    continue;
                }
                $next = $i + 1;
                while ($next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
                    $next++;
                }
                $previous = $i - 1;
                while ($previous >= 0 && is_array($tokens[$previous]) && $tokens[$previous][0] === T_WHITESPACE) {
                    $previous--;
                }
                $named = ($next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_DOUBLE_COLON)
                    || ($previous >= 0 && is_array($tokens[$previous]) && $tokens[$previous][0] === T_NEW);
                if (!$named) {
                    continue;
                }
                $class = ltrim($tokens[$i][1], '\\');
                if (!str_contains($class, '\\')) {
                    continue;
                }
                if (!class_exists($class) && !interface_exists($class) && !enum_exists($class)) {
                    $missing[] = $class . ' (' . substr($file, strlen($root) + 1) . ':' . $tokens[$i][2] . ')';
                }
            }
        }
        echo json_encode(['read' => $read, 'missing' => array_values(array_unique($missing))]);
        PHP;

    public function testFunctionsPhpAloneLoadsEveryClassItsFilesName(): void
    {
        $root = dirname(__DIR__, 2);
        $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(self::PROBE) . ' ' . escapeshellarg($root);
        exec($command . ' 2>&1', $output, $status);
        $text = implode("\n", $output);
        self::assertSame(0, $status, $text);
        $answer = json_decode($text, true);
        self::assertIsArray($answer, $text);
        self::assertGreaterThanOrEqual(5, $answer['read'], 'functions.php loaded its files: ' . $text);
        self::assertSame(
            [],
            $answer['missing'],
            "functions.php, required without connect.php, cannot load classes its files name; the setup wizard"
            . " and the other pages that load it alone would die there:\n  " . implode("\n  ", $answer['missing'])
        );
    }
}
