<?php

declare(strict_types=1);

namespace Tests\Update;

use PHPUnit\Framework\TestCase;
use Prosper202\Update\ReleaseFiles;
use Tests\Support\ScratchDir;

/**
 * A downloaded release's files put in place (Prosper202\Update\ReleaseFiles),
 * on a small install in a temporary directory: all of them, or none when one
 * could not be written, and never a success after a failure.
 */
final class ReleaseFilesTest extends TestCase
{
    private const INSTALLED = [
        '202-config/version.php' => 'old version',
        '202-config/connect.php' => 'old connect',
        '202-account/index.php' => 'old index',
        'index.php' => 'old front',
    ];
    private const RELEASE = [
        '202-config/' => null,
        '202-config/version.php' => 'new version',
        '202-config/connect.php' => 'new connect',
        '202-account/index.php' => 'new index',
        '202-account/reports/' => null,
        '202-account/reports/week.php' => 'new week',
        'vendor/acme/autoload.php' => 'new autoload',
        'index.php' => 'new front',
        'empty.txt' => '',
    ];

    private string $root;
    private string $install;
    private string $zip;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/202-config/functions.php';
        $this->root = (string) realpath(sys_get_temp_dir()) . '/p202-release-files-' . bin2hex(random_bytes(4));
        $this->install = $this->root . '/install';
        $this->zip = $this->install . '/202-config/temp/prosper202_9.9.9.zip';
        mkdir($this->install . '/202-config/temp', 0755, true);
        mkdir($this->install . '/202-account', 0755);
        mkdir($this->root . '/outside', 0755);
        foreach (self::INSTALLED as $file => $contents) {
            file_put_contents($this->install . '/' . $file, $contents);
        }
        $this->release(self::RELEASE);
    }

    protected function tearDown(): void
    {
        @chmod($this->install . '/202-account', 0755);
        ScratchDir::remove($this->root);
        parent::tearDown();
    }

    /** @param array<string, ?string> $entries null for a directory */
    private function release(array $entries): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($entries as $name => $contents) {
            $contents === null ? $zip->addEmptyDir($name) : $zip->addFromString($name, $contents);
        }
        self::assertTrue($zip->close());
    }

    /** @return array<string, string> the install's files by path, the download aside */
    private function files(): array
    {
        $files = [];
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->install, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($entries as $entry) {
            if ($entry->isFile() && $entry->getPathname() !== $this->zip) {
                $path = substr($entry->getPathname(), strlen($this->install) + 1);
                $files[$path] = (string) file_get_contents($entry->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /** @param array<string, ?string> $files */
    private static function sorted(array $files): array
    {
        $files = array_filter($files, is_string(...));
        ksort($files);

        return $files;
    }

    private function skipAsRoot(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root may write to everything');
        }
    }

    /** @param array{installed: bool, changed: bool, problem: ?string, log: string} $result */
    private function assertRefusedUntouched(array $result, string $named): void
    {
        self::assertFalse($result['installed']);
        self::assertFalse($result['changed']);
        self::assertStringContainsString($named, (string) $result['problem']);
        self::assertStringContainsString('Nothing on this install was changed.', (string) $result['problem']);
        self::assertStringContainsString((string) $result['problem'], $result['log']);
        self::assertSame(self::sorted(self::INSTALLED), $this->files(), 'no file was replaced or added');
        self::assertDirectoryDoesNotExist($this->install . '/202-account/reports', 'and no directory');
        self::assertDirectoryDoesNotExist($this->install . '/vendor');
    }

    public function testEveryFileOfTheReleaseIsPutInPlace(): void
    {
        chmod($this->install . '/index.php', 0640);
        $result = ReleaseFiles::install($this->zip, $this->install);

        self::assertNull($result['problem']);
        self::assertTrue($result['installed']);
        self::assertSame(self::sorted(self::RELEASE), $this->files(), 'and nothing else is left behind');
        self::assertDirectoryExists($this->install . '/202-account/reports');
        self::assertStringContainsString("File: 202-config/connect.php......updated\n", $result['log']);
        self::assertStringContainsString("File: vendor/acme/autoload.php......created\n", $result['log']);
        clearstatcache();
        self::assertSame(0640, fileperms($this->install . '/index.php') & 0777, 'a file keeps its permissions');
    }

    public function testAFileThatCannotBeWrittenStopsTheUpgradeBeforeAnyIsReplaced(): void
    {
        $this->skipAsRoot();
        chmod($this->install . '/index.php', 0444);

        $result = ReleaseFiles::install($this->zip, $this->install);
        $this->assertRefusedUntouched($result, 'index.php');
        self::assertStringContainsString("let the web server's user write", (string) $result['problem']);

        // Once PHP may write to it, the same upgrade goes through.
        chmod($this->install . '/index.php', 0644);
        self::assertTrue(ReleaseFiles::install($this->zip, $this->install)['installed']);
        self::assertSame(self::sorted(self::RELEASE), $this->files());
    }

    public function testADirectoryANewFileCannotBeMadeInStopsItToo(): void
    {
        $this->skipAsRoot();
        chmod($this->install . '/202-account', 0555);

        $this->assertRefusedUntouched(ReleaseFiles::install($this->zip, $this->install), '202-account/reports/');
    }

    public function testEveryFileInTheWayIsNamedAtOnce(): void
    {
        $this->skipAsRoot();
        chmod($this->install . '/index.php', 0444);
        chmod($this->install . '/202-config/connect.php', 0444);

        $result = ReleaseFiles::install($this->zip, $this->install);
        $this->assertRefusedUntouched($result, '202-config/connect.php');
        self::assertStringContainsString('index.php', $result['log']);
    }

    /** @return array<string, array{0: callable(string, string): void, 1: string}> */
    public static function inTheWay(): array
    {
        return [
            'a file that is a symbolic link' => [static function (string $install, string $outside): void {
                file_put_contents("$outside/shared.php", 'shared');
                unlink("$install/index.php");
                symlink("$outside/shared.php", "$install/index.php");
            }, 'index.php'],
            'a directory linked elsewhere' => [static function (string $install, string $outside): void {
                symlink($outside, "$install/vendor");
            }, 'vendor/acme/autoload.php'],
            'a directory where the release has a file' => [static function (string $install): void {
                mkdir("$install/empty.txt");
            }, 'empty.txt'],
            'a file where the release has a directory' => [static function (string $install): void {
                file_put_contents("$install/vendor", 'mine');
            }, 'vendor/acme/autoload.php'],
        ];
    }

    /**
     * @dataProvider inTheWay
     * @param callable(string, string): void $arrange
     */
    public function testAFileThatHasNoSafePlaceStopsTheUpgradeBeforeAnyIsReplaced(callable $arrange, string $named): void
    {
        $arrange($this->install, $this->root . '/outside');
        $before = $this->files();

        $result = ReleaseFiles::install($this->zip, $this->install);

        self::assertFalse($result['installed']);
        self::assertFalse($result['changed']);
        self::assertStringContainsString($named, (string) $result['problem']);
        self::assertStringContainsString('Nothing on this install was changed.', (string) $result['problem']);
        self::assertSame($before, $this->files());
        self::assertSame([], array_diff((array) scandir($this->root . '/outside'), ['.', '..', 'shared.php']));
    }

    public function testAnEntryThatLeavesTheInstallStopsTheUpgrade(): void
    {
        $this->release(self::RELEASE + ['../outside/new.php' => 'x']);

        $this->assertRefusedUntouched(ReleaseFiles::install($this->zip, $this->install), '../outside/new.php');
        self::assertFileDoesNotExist($this->root . '/outside/new.php');
    }

    public function testADownloadThatCannotBeReadChangesNothing(): void
    {
        file_put_contents($this->zip, 'not a zip');
        $this->assertRefusedUntouched(ReleaseFiles::install($this->zip, $this->install), 'could not be opened');
    }

    public function testARoomlessDiskIsNoticedBeforeAnyFileIsReplaced(): void
    {
        $full = static fn (string $path, string $contents): bool => !str_contains($contents, 'new week');

        $result = ReleaseFiles::install($this->zip, $this->install, $full);
        $this->assertRefusedUntouched($result, '202-account/reports/week.php');
        self::assertStringContainsString('free disk space', (string) $result['problem']);
    }

    /**
     * Past every check a write can still fail. The first one stops the
     * upgrade, and version.php, which goes last, still names the old version:
     * the install is offered the same upgrade again, and no database step.
     */
    public function testAWriteThatFailsStopsTheUpgradeAndSaysHowFarItGot(): void
    {
        $target = $this->install . '/202-account/index.php';
        $write = static fn (string $path, string $contents): bool => $path !== $target
            && file_put_contents($path, $contents) === strlen($contents);

        $result = ReleaseFiles::install($this->zip, $this->install, $write);

        self::assertFalse($result['installed']);
        self::assertStringContainsString('202-account/index.php could not be written', (string) $result['problem']);
        self::assertStringContainsString('1 of 7 files', (string) $result['problem']);
        self::assertTrue($result['changed'], 'the old version is not what is left');
        self::assertStringNotContainsString('Nothing on this install was changed', (string) $result['problem']);
        self::assertSame(
            self::sorted(['202-config/connect.php' => 'new connect'] + self::INSTALLED),
            $this->files(),
            'the one file before it was replaced, none after it, and version.php is still the old one'
        );

        self::assertTrue(ReleaseFiles::install($this->zip, $this->install)['installed'], 'it can be run again');
        self::assertSame(self::sorted(self::RELEASE), $this->files());
    }

    /** A second run is refused by name while the first goes on, and takes nothing of the first's away. */
    public function testASecondUpgradeIsRefusedWhileOneIsRunning(): void
    {
        $first = ReleaseFiles::claim($this->install);
        self::assertNotNull($first['lock']);
        self::assertNull($first['problem']);
        $second = null;
        $result = ReleaseFiles::install($this->zip, $this->install, function (string $path, string $contents) use (&$second): bool {
            $second ??= ReleaseFiles::claim($this->install);

            return file_put_contents($path, $contents) === strlen($contents);
        });

        self::assertIsArray($second);
        self::assertNull($second['lock']);
        self::assertStringContainsString('Another upgrade of this install is running', (string) $second['problem']);
        self::assertStringContainsString('This run changed nothing', (string) $second['problem']);
        self::assertTrue($result['installed'], 'the first goes on');

        $first['lock']->release();
        self::assertNull(ReleaseFiles::claim($this->install)['problem'], 'and the next one may start');
    }

    public function testAnUpgradeThatCannotBeSureItIsAloneIsRefused(): void
    {
        rename($this->install . '/202-config/temp', $this->install . '/202-config/gone');
        $claim = ReleaseFiles::claim($this->install);
        self::assertNull($claim['lock']);
        self::assertStringContainsString('202-config/temp/upgrade.lock', (string) $claim['problem']);
        self::assertStringContainsString('This run changed nothing', (string) $claim['problem']);
    }

    /** The lock is taken before the download is saved where a running upgrade reads it, and never let go early. */
    public function testEveryUpdaterClaimsTheInstallBeforeItSavesTheDownload(): void
    {
        foreach (['202-account/auto-upgrade.php', '202-account/auto-upgrade-premium.php', '202-config/functions.php'] as $file) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            self::assertSame(1, substr_count($source, 'ReleaseFiles::claim('), $file);
            self::assertMatchesRegularExpression(
                '/\$claim = \\\\Prosper202\\\\Update\\\\ReleaseFiles::claim\(dirname\(__DIR__\)\);\s.*?'
                    . '\$downloadUpdate = \$\S+ === null\s+&& @file_put_contents\(/s',
                $source,
                $file
            );
            self::assertSame(1, preg_match_all('/\$claim\s*=(?!=)|unset\(\$claim/', $source), "$file keeps the lock");
        }
    }

    /**
     * Each updater puts files in place through ReleaseFiles, and only what it
     * answers decides whether the database step runs.
     */
    public function testEveryUpdaterStopsWhenTheFilesWereNotInstalled(): void
    {
        foreach (['202-account/auto-upgrade.php', '202-account/auto-upgrade-premium.php', '202-config/functions.php'] as $file) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            self::assertSame(1, substr_count($source, 'ReleaseFiles::install('), $file);
            self::assertStringContainsString("\$FilesUpdated = \$files['installed'];", $source, $file);
            self::assertStringNotContainsString('$FilesUpdated = true', $source, $file);
            self::assertStringNotContainsString("@fopen(\$", $source, "$file writes no release file itself");
            self::assertStringNotContainsString('zip_entry_read(', $source, $file);
        }
    }
}
