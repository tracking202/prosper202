<?php

declare(strict_types=1);

namespace Tests\Release;

use Tests\Support\SourceScan;
use Tests\TestCase;

/**
 * wordpress/ holds two plugins and their test store's scripts. The release zip and the image leave it out, but a
 * checkout served as a web root serves it, so each file refuses a request before its first act. Test cases, which
 * only declare a class, are the exception.
 */
final class WordPressFilesDoNothingAloneTest extends TestCase
{
    private const DIRECTORY = __DIR__ . '/../../wordpress';

    private const REFUSES_FIRST = <<<'REGEX'
~^<\?php\s*(?:(?>/\*.*?\*/|//[^\n]*\n|(?:namespace|use)\s[^;(]+;|declare\(strict_types=1\);)\s*)*
(?:defined\('(?:ABSPATH|WP_UNINSTALL_PLUGIN)'\)\s\|\|\sexit(?:\(1\))?;
|if\s\((?:PHP_SAPI\s!==\s'cli(?:-server)?'|!in_array\(PHP_SAPI,\sarray\('cli',\s'cli-server'\),\strue\))\)\s\{\n\s+http_response_code\(404\);\n\s+exit;\n\})~xs
REGEX;

    private const ONLY_A_CLASS = '~^<\?php\s*(?:(?>/\*.*?\*/|//[^\n]*\n|(?:namespace|use)\s[^;(]+;|declare\(strict_types=1\);|require_once __DIR__ [^;(]+;)\s*)*'
        . '(?:abstract |final )?(?:class|trait) \w+[^{]*\{.*\n\}\s*$~s';

    public function testEveryFileRefusesARequestFirst(): void
    {
        $seen = 0;
        $wrong = [];
        $every = new \RecursiveIteratorIterator(SourceScan::tree(self::DIRECTORY));
        foreach ($every as $file) {
            self::assertDoesNotMatchRegularExpression('~\.(?:phtml|pht|phar|php\d|inc)$~i', $file->getFilename());
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $seen++;
            $path = substr($file->getPathname(), strlen(self::DIRECTORY) + 1);
            $isTest = preg_match('~^tests/(?:unit|integration)/(?!bootstrap)~', $path) === 1;
            if (!self::isSafe((string) file_get_contents($file->getPathname()), $isTest)) {
                $wrong[] = $path;
            }
        }
        sort($wrong);
        self::assertGreaterThan(40, $seen, "the plugins' files were not found");
        self::assertSame([], $wrong, "Begin these with: defined('ABSPATH') || exit;");
    }

    /** @dataProvider shapes */
    public function testTheReadingOfOneFile(string $source, bool $isTest, bool $safe): void
    {
        self::assertSame($safe, self::isSafe($source, $isTest));
    }

    public static function shapes(): array
    {
        $guard = "defined('ABSPATH') || exit;\n";
        $cli = "if (PHP_SAPI !== 'cli') {\n    http_response_code(404);\n    exit;\n}\n";
        return [
            'guard first' => ["<?php\n\nnamespace A;\n\nuse B\\C;\n\n/** Doc. */\n{$guard}act();\n", false, true],
            'command line only' => ["<?php\n// Doc.\n{$cli}act();\n", false, true],
            'a stand-in run by php -S' => ["<?php\n// Doc.\n" . str_replace("'cli'", "'cli-server'", $cli) . "act();\n", false, true],
            'the wrong way round' => ["<?php\n" . str_replace('!==', '===', $cli) . "act();\n", false, false],
            'uninstall' => ["<?php\n\ndefined('WP_UNINSTALL_PLUGIN') || exit;\n", false, true],
            'no guard' => ["<?php\nact();\n", false, false],
            'an act above the guard' => ["<?php\nact();\n{$guard}", false, false],
            'a guard in a comment' => ["<?php\n// {$guard}act();\n", false, false],
            'an act between comments' => ["<?php\n/* a */ act(); /* b */\n{$guard}", false, false],
            'the guard the other way round' => ["<?php\ndefined('ABSPATH') && exit;\nact();\n", false, false],
            'a class outside the tests' => ["<?php\nclass A\n{\n}\n", false, false],
            'a test case' => ["<?php\n\nnamespace A;\n\nfinal class ATest extends TestCase\n{\n    public function a()\n    {\n    }\n}\n", true, true],
            'a test case that acts after' => ["<?php\nclass ATest\n{\n}\nact();\n", true, false],
        ];
    }

    private static function isSafe(string $source, bool $isTest): bool
    {
        return preg_match(self::REFUSES_FIRST, $source) === 1 || ($isTest && preg_match(self::ONLY_A_CLASS, $source) === 1);
    }
}
