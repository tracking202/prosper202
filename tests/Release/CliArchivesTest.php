<?php

declare(strict_types=1);

namespace Tests\Release;

use Tests\Support\ScratchDir;
use Tests\TestCase;

/**
 * The CLI published on its own (package-cli.sh), and the Homebrew formula
 * written from its checksums (homebrew-formula.py).
 */
final class CliArchivesTest extends TestCase
{
    private const REPO = __DIR__ . '/../..';

    private const ARCHIVES = [
        'p202_1.9.99_linux_amd64.tar.gz', 'p202_1.9.99_linux_arm64.tar.gz',
        'p202_1.9.99_darwin_amd64.tar.gz', 'p202_1.9.99_darwin_arm64.tar.gz',
        'p202_1.9.99_windows_amd64.zip', 'p202_1.9.99_windows_arm64.zip',
    ];

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['bash', 'tar', 'zip', 'unzip', 'python3'] as $tool) {
            if (self::command(['bash', '-c', 'command -v ' . $tool])[0] !== 0) {
                self::markTestSkipped($tool . ' is not installed');
            }
        }
        $this->dir = sys_get_temp_dir() . '/p202-cli-archives-' . bin2hex(random_bytes(6));
        foreach (['linux', 'darwin', 'windows'] as $os) {
            foreach (['amd64', 'arm64'] as $arch) {
                mkdir("$this->dir/built/$os-$arch", 0755, true);
                file_put_contents("$this->dir/built/$os-$arch/p202" . ($os === 'windows' ? '.exe' : ''), "binary for $os $arch");
            }
        }
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->dir);
        parent::tearDown();
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    private static function command(array $argv): array
    {
        $process = proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    private function package(string $version = '1.9.99'): array
    {
        return self::command(['bash', self::REPO . '/build/scripts/package-cli.sh', "$this->dir/built", $version, self::REPO . '/LICENSE', "$this->dir/out"]);
    }

    public function testEachPlatformGetsItsOwnBinaryAndAChecksum(): void
    {
        [$code, , $err] = $this->package();
        self::assertSame(0, $code, $err);

        $made = array_values(array_diff((array) scandir("$this->dir/out"), ['.', '..']));
        $want = [...self::ARCHIVES, 'checksums.txt'];
        sort($want);
        sort($made);
        self::assertSame($want, $made);

        $sums = [];
        foreach (file("$this->dir/out/checksums.txt", FILE_IGNORE_NEW_LINES) as $line) {
            [$sum, $name] = explode('  ', $line);
            $sums[$name] = $sum;
        }
        self::assertSame(self::ARCHIVES, array_keys($sums));
        foreach (self::ARCHIVES as $archive) {
            $path = "$this->dir/out/$archive";
            self::assertSame(hash_file('sha256', $path), $sums[$archive], $archive);
            preg_match('/_([a-z]+)_([a-z0-9]+)\./', $archive, $m);
            $list = str_ends_with($archive, '.zip') ? ['unzip', '-Z1', $path] : ['tar', '-tzf', $path];
            $binary = $m[1] === 'windows' ? 'p202.exe' : 'p202';
            self::assertSame("$binary\nLICENSE\n", self::command($list)[1], $archive);
            $read = str_ends_with($archive, '.zip') ? ['unzip', '-p', $path, $binary] : ['tar', '-xzOf', $path, $binary];
            self::assertSame("binary for $m[1] $m[2]", self::command($read)[1], $archive);
        }
        self::assertStringContainsString('rwxr-xr-x', self::command(['tar', '-tvzf', "$this->dir/out/" . self::ARCHIVES[0], 'p202'])[1]);

        // A second build replaces the first.
        file_put_contents("$this->dir/built/windows-amd64/p202.exe", 'a later binary');
        self::assertSame(0, $this->package()[0]);
        self::assertSame('a later binary', self::command(['unzip', '-p', "$this->dir/out/p202_1.9.99_windows_amd64.zip", 'p202.exe'])[1]);
    }

    public function testAnIncompleteBuildPublishesNothing(): void
    {
        file_put_contents("$this->dir/built/darwin-arm64/p202", '');
        [$code, , $err] = $this->package();
        self::assertSame(1, $code);
        self::assertStringContainsString('darwin-arm64/p202 is missing or empty', $err);
        self::assertDirectoryDoesNotExist("$this->dir/out");

        [$code, , $err] = $this->package('1.9.99/../x');
        self::assertSame(1, $code);
        self::assertStringContainsString('is not a version', $err);
    }

    public function testTheFormulaNamesTheArchivesWithTheirChecksums(): void
    {
        self::assertSame(0, $this->package()[0]);
        $script = self::REPO . '/build/scripts/homebrew-formula.py';
        [$code, $formula, $err] = self::command(['python3', $script, '1.9.99', "$this->dir/out/checksums.txt"]);
        self::assertSame(0, $code, $err);
        preg_match_all('/on_(macos|linux) do|on_(arm|intel) do\s+url "([^"]+)"\s+sha256 "([0-9a-f]{64})"/', $formula, $m, PREG_SET_ORDER);
        $found = [];
        $os = '';
        foreach ($m as $hit) {
            if ($hit[1] !== '') {
                $os = $hit[1];
                continue;
            }
            $found["$os $hit[2]"] = [$hit[3], $hit[4]];
        }
        $want = [];
        foreach (['macos arm' => 'darwin_arm64', 'macos intel' => 'darwin_amd64', 'linux arm' => 'linux_arm64', 'linux intel' => 'linux_amd64'] as $on => $platform) {
            $archive = "p202_1.9.99_$platform.tar.gz";
            $want[$on] = ["https://github.com/tracking202/prosper202/releases/download/v1.9.99/$archive", hash_file('sha256', "$this->dir/out/$archive")];
        }
        self::assertSame($want, $found);

        // Checksums of another version, or cut short, give no formula.
        foreach (['1.9.98' => null, '1.9.99' => "abc  p202_1.9.99_linux_amd64.tar.gz\n"] as $version => $checksums) {
            if ($checksums !== null) {
                file_put_contents("$this->dir/out/checksums.txt", $checksums);
            }
            [$code, $out, $err] = self::command(['python3', $script, $version, "$this->dir/out/checksums.txt"]);
            self::assertSame(1, $code);
            self::assertSame('', $out);
            self::assertStringContainsString('homebrew-formula.py: ', $err);
        }
    }

    /** The Release attaches what the script makes, and the tap job is off until a tap is configured. */
    public function testTheReleaseWorkflowPublishesThem(): void
    {
        $workflow = (string) file_get_contents(self::REPO . '/.github/workflows/release.yml');
        foreach (['Keep the artifacts for the publish job', 'Publish GitHub Release'] as $step) {
            $body = explode("\n      - name: ", explode("      - name: $step\n", $workflow, 2)[1] ?? '', 2)[0];
            self::assertStringContainsString("            dist/p202_*\n", $body, $step);
            self::assertStringContainsString("            dist/checksums.txt\n", $body, $step);
        }
        self::assertMatchesRegularExpression("/^  homebrew:\n    if: vars\.P202_HOMEBREW_TAP != '' && /m", $workflow);

        $build = (string) file_get_contents(self::REPO . '/build/scripts/package-release.sh');
        self::assertMatchesRegularExpression('/^bash "\$TOOLS\/build\/scripts\/package-cli\.sh" "\$STAGE\/go-cli\/dist" "\$VERSION" /m', $build);
    }
}
