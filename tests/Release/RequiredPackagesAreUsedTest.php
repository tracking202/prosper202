<?php

declare(strict_types=1);

namespace Tests\Release;

use Tests\Support\SourceScan;
use Tests\TestCase;

/**
 * Every package composer.json requires is one the app's own code names. A
 * requirement nothing uses ships its code, and its security advisories, in
 * every release zip. Slim stayed one after the API that ran on it was deleted.
 *
 * Asked of composer.lock's PSR-4 prefixes, by the names in the code, so a
 * mention in a comment or a string is no use of a package. A package loaded
 * another way (functions, a classmap) has no prefix and fails, naming itself.
 */
final class RequiredPackagesAreUsedTest extends TestCase
{
    private const REPO = __DIR__ . '/../..';

    public function testEveryRequiredPackageIsNamedByTheApp(): void
    {
        $required = array_filter(
            array_keys(self::json('composer.json')['require']),
            static fn (string $name): bool => str_contains($name, '/')
        );
        self::assertNotSame([], $required);
        $prefixes = [];
        foreach (self::json('composer.lock')['packages'] as $package) {
            $prefixes[$package['name']] = array_keys($package['autoload']['psr-4'] ?? []);
        }

        $names = [];
        foreach (SourceScan::phpFiles() as $source) {
            $names += self::qualifiedNames($source);
        }

        $unused = [];
        foreach ($required as $package) {
            self::assertArrayHasKey($package, $prefixes, $package . ' is required and not locked');
            if (!self::anyStartsWith(array_keys($names), $prefixes[$package])) {
                $unused[] = $package;
            }
        }
        self::assertSame([], $unused, 'composer.json requires packages no file outside tests/ uses: remove them (composer remove).');
    }

    public function testAMentionInACommentOrAStringIsNoUse(): void
    {
        $names = array_keys(self::qualifiedNames(
            "<?php\n// Slim\\App\n\$a = 'Slim\\App';\nuse Acme\\Lib\\Thing;\nnew \\Other\\Kit();\nuse Group\\Of\\{One, Two};\n"
        ));
        self::assertFalse(self::anyStartsWith($names, ['Slim\\']));
        self::assertTrue(self::anyStartsWith($names, ['Acme\\Lib\\']));
        self::assertTrue(self::anyStartsWith($names, ['Other\\']));
        self::assertTrue(self::anyStartsWith($names, ['Group\\Of\\']), 'a group use names its prefix');
        self::assertFalse(self::anyStartsWith($names, ['Acme\\Library\\']));
    }

    /** @return array<string, true> every qualified name in the code, without its leading separator */
    private static function qualifiedNames(string $source): array
    {
        $names = [];
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $names[ltrim($token->text, '\\')] = true;
            }
        }

        return $names;
    }

    /**
     * @param list<string> $names
     * @param list<string> $prefixes
     */
    private static function anyStartsWith(array $names, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            foreach ($names as $name) {
                if (str_starts_with($name . '\\', $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private static function json(string $file): array
    {
        return json_decode((string) file_get_contents(self::REPO . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
    }
}
