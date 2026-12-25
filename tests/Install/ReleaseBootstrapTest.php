<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;
use Prosper202\Update\ReleaseSignature;
use Tests\Support\ScratchDir;

/** bin/p202-bootstrap, run as a person runs it: alone, on a zip and a directory. */
final class ReleaseBootstrapTest extends TestCase
{
    private const RELEASE = [
        '202-config/version.php' => '<?php',
        'vendor/autoload.php' => '<?php',
        'bin/p202-install' => '<?php',
    ];

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/p202-bootstrap-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory));
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->directory);
    }

    /** @param array<string, string> $files */
    private function zip(array $files, string $prefix = 'prosper202/'): string
    {
        $path = $this->directory . '/' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE));
        foreach ($files as $name => $content) {
            self::assertTrue($zip->addFromString($prefix . $name, $content));
        }
        self::assertTrue($zip->close());

        return $path;
    }

    /** @return array{int, string} */
    private function bootstrap(string ...$options): array
    {
        exec(implode(' ', array_map(
            escapeshellarg(...),
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/p202-bootstrap', ...array_values($options)]
        )) . ' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    /** Refused with $why, with nothing at the target and nothing left beside it. */
    private function assertRefused(string $why, string $zip, string ...$options): void
    {
        [$status, $output] = $this->bootstrap("--zip={$zip}", "--target={$this->directory}/site", ...$options);
        self::assertNotSame(0, $status, $output);
        self::assertStringContainsString($why, $output);
        self::assertFileDoesNotExist($this->directory . '/site');
        self::assertSame([], glob($this->directory . '/.p202-*'));
        self::assertFileDoesNotExist(dirname($this->directory) . '/p202-escape');
    }

    public function testACheckedReleaseIsUnpackedOnceAndNeverOverAnything(): void
    {
        $zip = $this->zip(self::RELEASE);
        $options = ["--zip={$zip}", '--sha256=' . hash_file('sha256', $zip), "--target={$this->directory}/site"];
        [$status, $output] = $this->bootstrap(...$options);
        self::assertSame(0, $status, $output);
        self::assertFileExists($this->directory . '/site/202-config/version.php');
        self::assertSame(0755, fileperms($this->directory . '/site/bin/p202-install') & 0777);
        self::assertFileExists($this->directory . '/site/202-config/terminal-install', 'the setup wizard is closed');
        self::assertSame([], glob($this->directory . '/.p202-*'));

        file_put_contents($this->directory . '/site/202-config.php', 'mine');
        [$status, $output] = $this->bootstrap(...$options);
        self::assertSame(1, $status);
        self::assertStringContainsString('not empty', $output);
        self::assertSame('mine', file_get_contents($this->directory . '/site/202-config.php'));
    }

    public function testAReleaseThatDoesNotCheckIsNotUnpacked(): void
    {
        $zip = $this->zip(self::RELEASE);
        $sha256 = (string) hash_file('sha256', $zip);
        $this->assertRefused('are needed', $zip);
        $this->assertRefused('differs', $zip, '--sha256=' . hash('sha256', 'another'));
        $this->assertRefused('64 lowercase', $zip, '--sha256=' . substr($sha256, 1));
        $signature = $this->directory . '/release.sig';
        file_put_contents($signature, base64_encode(str_repeat('x', 64)));
        $this->assertRefused('not signed yet', $zip, "--sha256={$sha256}", "--signature-file={$signature}");
    }

    public function testAnEntryOutsideTheReleaseStopsTheUnpacking(): void
    {
        foreach (['../../p202-escape', '..', 'a/../../../p202-escape', 'a//b', "a\\..\\b", './x'] as $entry) {
            $zip = $this->zip([...self::RELEASE, $entry => 'x']);
            $this->assertRefused('not a Prosper202 release', $zip, '--sha256=' . hash_file('sha256', $zip));
        }
        $zip = $this->zip(self::RELEASE, '/');
        $this->assertRefused('not a Prosper202 release', $zip, '--sha256=' . hash_file('sha256', $zip));
        $zip = $this->zip(['202-config/version.php' => '<?php']);
        $this->assertRefused('not a complete', $zip, '--sha256=' . hash_file('sha256', $zip));
    }

    public function testItChecksWithTheAppsReleaseKey(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/p202-bootstrap');
        self::assertSame(1, preg_match("/^const P202_RELEASE_PUBLIC_KEY = '([^']+)';$/m", $source, $m));
        self::assertSame(ReleaseSignature::PUBLIC_KEY, $m[1]);
    }
}
