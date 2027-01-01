<?php

declare(strict_types=1);

namespace Tests\Release;

use P202Build\ReleaseTree;
use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * Every class of the app's own namespaces a shipped file imports or names
 * qualified is declared in a shipped file. A catch of a class that does not
 * exist never runs and says nothing, and release-tree verify, which refuses
 * one, runs only when a release is built.
 *
 * Not seen: unqualified names, functions, and names built at run time.
 */
final class OwnClassReferencesResolveTest extends TestCase
{
    private const string REPO = __DIR__ . '/../..';

    public static function setUpBeforeClass(): void
    {
        require_once self::REPO . '/build/scripts/ReleaseTree.php';
    }

    public function testEveryOwnClassNamedIsDeclared(): void
    {
        $tree = ReleaseTree::load(self::REPO . '/build/release-manifest.php');
        $files = [];
        $roots = ['202-account', '202-config', '202-cronjobs', '202-interfaces', 'api', 'cli', 'tracking202'];
        foreach ($roots as $root) {
            $found = new \RecursiveIteratorIterator(SourceScan::tree(self::REPO . '/' . $root));
            /** @var \SplFileInfo $file */
            foreach ($found as $file) {
                $path = substr($file->getPathname(), strlen(self::REPO) + 1);
                if ($file->getExtension() === 'php' && $tree->ships($path)) {
                    $files[$path] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        self::assertGreaterThan(1000, count($files), 'the scan has to have read the app');

        self::assertSame([], self::undeclared($files));
    }

    public function testAnImportOfAClassThatIsNotThereIsNamed(): void
    {
        $here = "<?php\nnamespace Api\\V3;\nclass HttpException extends \\RuntimeException {}\n";
        $uses = "<?php\nnamespace Api\\V3\\Controllers;\nuse Api\\V3\\%s;\ntry {} catch (HttpException \$e) {}\n";

        self::assertSame([], self::undeclared(['a.php' => $here, 'b.php' => sprintf($uses, 'HttpException')]));
        self::assertSame(
            ['Api\V3\Exception\HttpException' => 'b.php:3'],
            self::undeclared(['a.php' => $here, 'b.php' => sprintf($uses, 'Exception\HttpException')])
        );
        self::assertSame(
            ['Prosper202\Gone' => 'c.php:2'],
            self::undeclared(['c.php' => "<?php\nnew \\Prosper202\\Gone();\n"])
        );
        self::assertSame([], self::undeclared(['c.php' => "<?php\nnew \\Vendor\\Thing();\n"]), 'not ours to declare');
    }

    /**
     * @param array<string, string> $files path => source
     * @return array<string, string> name => first site
     */
    private static function undeclared(array $files): array
    {
        /** @var array{autoload: array{psr-4: array<string, string>}} $composer */
        $composer = json_decode(
            (string) file_get_contents(self::REPO . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $own = array_keys($composer['autoload']['psr-4']);
        $declared = [];
        foreach ($files as $source) {
            foreach (ReleaseTree::declarationsIn($source) as $name) {
                $declared[strtolower($name)] = true;
                // `use A\B;` may name the namespace A\B\C is declared in.
                for ($at = strrpos($name, '\\'); $at !== false; $at = strrpos($name, '\\')) {
                    $name = substr($name, 0, $at);
                    $declared[strtolower($name) . '\\'] = true;
                }
            }
        }
        $undeclared = [];
        foreach ($files as $path => $source) {
            foreach (ReleaseTree::referencesIn($source) as [$name, $kind, $line]) {
                $isOwn = array_filter($own, static fn (string $prefix): bool => str_starts_with($name, $prefix)) !== [];
                $key = strtolower($name);
                if (
                    !$isOwn || $kind === 'function' || $kind === 'const' || isset($declared[$key])
                    || ($kind === 'import' && isset($declared[$key . '\\'])) || ($kind === 'name' && defined($name))
                ) {
                    continue;
                }
                $undeclared[$name] ??= "{$path}:{$line}";
            }
        }
        ksort($undeclared);

        return $undeclared;
    }
}
