<?php

declare(strict_types=1);

namespace Tests\Preflight;

use PHPUnit\Framework\TestCase;

/**
 * PROSPER202_TESTED_VERSIONS is what CI runs: the PHP of the unit and
 * integration workflows and the matrix, the database images they start, and
 * the README's "Supported versions" table. install.sh reads its PHP floor and
 * its extensions from the same two files.
 */
final class TestedVersionsMatchCiTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private const WORKFLOWS = ['php-unit.yml', 'php-integration.yml', 'compat-matrix.yml'];

    private static function read(string $path): string
    {
        $source = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($source);

        return $source;
    }

    /** @return array{PHP: list<string>, MySQL: list<string>, MariaDB: list<string>} */
    private static function tested(): array
    {
        require_once self::ROOT . '/202-config/version.php';

        return PROSPER202_TESTED_VERSIONS;
    }

    public function testCiRunsExactlyTheTestedVersions(): void
    {
        $ran = ['PHP' => [], 'MySQL' => [], 'MariaDB' => []];
        foreach (self::WORKFLOWS as $workflow) {
            $source = self::read('.github/workflows/' . $workflow);
            foreach (explode("\n", $source) as $line) {
                if (
                    preg_match('/^\s*(?:- )?(php-version|php|image):\s*(.+?)\s*$/', $line, $m) !== 1
                    || str_contains($m[2], '${{') || str_starts_with($m[2], 'memcached:')
                ) {
                    continue;
                }
                if ($m[1] === 'image') {
                    $read = preg_match('/^(mysql|mariadb):(\d+\.\d+)$/', $m[2], $image);
                    self::assertSame(1, $read, "$workflow: $line");
                    $ran[$image[1] === 'mysql' ? 'MySQL' : 'MariaDB'][] = $image[2];
                } else {
                    self::assertGreaterThan(0, preg_match_all("/'(\d+\.\d+)'/", $m[2], $versions), "$workflow: $line");
                    array_push($ran['PHP'], ...$versions[1]);
                }
            }
        }
        foreach ($ran as $product => $versions) {
            $versions = array_values(array_unique($versions));
            usort($versions, version_compare(...));
            self::assertSame(self::tested()[$product], $versions, $product);
        }
    }

    public function testTheReadmeNamesThem(): void
    {
        $readme = self::read('README.md');
        foreach (self::tested() as $product => $versions) {
            self::assertSame(1, preg_match("/^\\| $product \\| ([^|]+) \\| ([0-9.]+) \\|/m", $readme, $m), $product);
            preg_match_all('/\d+\.\d+/', $m[1], $listed);
            self::assertSame($versions, $listed[0], $product);
            $floor = (string) constant('PROSPER202_MIN_' . strtoupper($product) . '_VERSION');
            self::assertStringStartsWith($m[2], $floor, "$product floor");
        }
    }

    public function testOnlyALineOfTheListIsTested(): void
    {
        self::tested();
        self::assertTrue(version_is_tested('PHP', '8.4.21'));
        self::assertTrue(version_is_tested('PHP', '8.4'));
        self::assertFalse(version_is_tested('PHP', '8.40.1'));
        self::assertFalse(version_is_tested('MariaDB', '8.4.1'));
        self::assertFalse(version_is_tested('MySQL', ''));
    }

    public function testInstallShReadsTheFloorAndTheExtensions(): void
    {
        $source = self::read('install.sh');
        self::assertSame(1, preg_match('/^PHP_FLOOR=.*?\nREQUIRED_EXTENSIONS=.*?\n.*?\n/ms', $source, $m));
        $out = shell_exec('SCRIPT_DIR=' . escapeshellarg(self::ROOT) . ' bash -c '
            . escapeshellarg($m[0] . 'echo "$PHP_FLOOR|$PHP_FLOOR_LINE" $REQUIRED_EXTENSIONS'));
        self::assertSame(
            '8.3.0|8.3 ' . implode(' ', \Prosper202\Setup\Preflight::REQUIRED_EXTENSIONS),
            trim((string) $out)
        );
        self::assertStringNotContainsString('php8.', $source, 'no PHP version is written out');
    }
}
