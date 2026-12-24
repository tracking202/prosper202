<?php

declare(strict_types=1);

namespace Tests\Release;

use Tests\Support\ScratchDir;
use Tests\TestCase;

/**
 * install.sh installs composer.lock's set as the image and the entrypoint
 * do: `composer validate` first, since install only warns when the lock has
 * drifted from composer.json and the installer hides install's output; and in
 * the Docker stack the set the container's APP_ENV names, as the entrypoint's
 * startup install does (docker-compose.yaml defaults it to development, whose
 * dev set a --no-dev install used to remove).
 *
 * install.sh is run as it is, in a scratch copy of the files it reads, with
 * `composer` and `docker` stubs on PATH: composer runs the real validate and
 * stands in for install; docker runs what install.sh executes in the web
 * container here, with APP_ENV as the container would have it.
 */
final class InstallScriptInstallsTheLockedSetTest extends TestCase
{
    private const REPO = __DIR__ . '/../..';

    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            ScratchDir::remove($dir);
        }
        parent::tearDown();
    }

    public function testTheManualInstallValidatesTheLockFirst(): void
    {
        $run = $this->install(['--ci'], self::file('composer.json'));

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertSame(['validate', 'install'], self::subcommands($run['calls']), $run['output']);
        self::assertContains('--no-dev', $run['calls'][1], 'the manual install without --dev');
    }

    public function testTheManualInstallShowsALockThatHasDriftedAndStops(): void
    {
        $run = $this->install(['--ci'], self::drifted());

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertStringContainsString('lock file is not up to date', $run['output']);
        self::assertSame(['validate'], self::subcommands($run['calls']), 'nothing is installed from the old lock');
    }

    public function testAnIncompleteDownloadIsRefusedByName(): void
    {
        $root = sys_get_temp_dir() . '/p202-install-sh-' . bin2hex(random_bytes(6));
        $this->tempDirs[] = $root;
        self::assertTrue(mkdir($root, 0755));
        self::write("{$root}/install.sh", self::file('install.sh'));
        exec('cd ' . escapeshellarg($root) . ' && bash install.sh --quick < /dev/null 2>&1', $lines, $exit);

        self::assertSame(1, $exit);
        self::assertStringContainsString('202-config/version.php or 202-config/Setup', implode("\n", $lines));
        self::assertSame(['.', '..', 'install.sh'], scandir($root), 'nothing was installed');
    }

    public function testAQuickInstallStopsOnALockThatHasDriftedBeforeConfiguring(): void
    {
        $run = $this->install(['--quick'], self::drifted());

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertStringContainsString('lock file is not up to date', $run['output']);
        self::assertStringContainsString('Installation Failed', $run['output']);
        self::assertStringNotContainsString('Installation Complete', $run['output']);
        self::assertFileDoesNotExist("{$run['app']}/202-config.php", 'no config is written over a refused lock');
        self::assertSame(['validate'], self::subcommands($run['calls']));
    }

    public function testTheDockerStackInstallsTheSetItsAppEnvNames(): void
    {
        $development = $this->install(['--docker', '--ci'], self::file('composer.json'), 'development');
        self::assertSame(0, $development['exit'], $development['output']);
        self::assertSame(['validate', 'install'], self::subcommands($development['calls']), $development['output']);
        self::assertNotContains('--no-dev', $development['calls'][1], 'the dev stack keeps the dev set');

        $production = $this->install(['--docker', '--ci'], self::file('composer.json'), 'production');
        self::assertSame(0, $production['exit'], $production['output']);
        self::assertSame(['validate', 'install'], self::subcommands($production['calls']), $production['output']);
        self::assertContains('--no-dev', $production['calls'][1]);
    }

    public function testTheDockerStackStopsOnALockThatHasDrifted(): void
    {
        foreach (['development', 'production'] as $appEnv) {
            $run = $this->install(['--docker', '--ci'], self::drifted(), $appEnv);

            self::assertSame(1, $run['exit'], $run['output']);
            self::assertStringContainsString('lock file is not up to date', $run['output']);
            self::assertStringContainsString('Installation Failed', $run['output']);
            self::assertStringNotContainsString('Installation Complete', $run['output']);
            self::assertFileDoesNotExist("{$run['app']}/202-config.php", 'no config is written over a refused lock');
            self::assertSame(['validate'], self::subcommands($run['calls']));
        }
    }

    /**
     * composer.json with a locked package required by name: the lock still
     * satisfies it, so install would only warn; only the content hash moved.
     */
    private static function drifted(): string
    {
        $json = json_decode(self::file('composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $locked = json_decode(self::file('composer.lock'), true, 512, JSON_THROW_ON_ERROR)['packages'];
        $extra = array_values(array_diff(array_column($locked, 'name'), array_keys($json['require'])))[0];
        $json['require'][$extra] = '*';

        return json_encode($json, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, output: string, calls: list<list<string>>, app: string}
     */
    private function install(array $args, string $composerJson, ?string $appEnv = null): array
    {
        $composer = trim((string) shell_exec('command -v composer 2>/dev/null'));
        if ($composer === '') {
            self::markTestSkipped('composer is not on PATH; install.sh is tested against its real validate');
        }
        $root = sys_get_temp_dir() . '/p202-install-sh-' . bin2hex(random_bytes(6));
        $this->tempDirs[] = $root;
        $dirs = [
            "{$root}/app/tracking202", "{$root}/app/202-config/Setup",
            "{$root}/bin", "{$root}/home", "{$root}/tmp",
        ];
        foreach ($dirs as $dir) {
            self::assertTrue(mkdir($dir, 0755, true), "cannot create {$dir}");
        }
        $files = [
            'install.sh', 'composer.lock', '202-config-sample.php', 'docker-compose.yaml',
            // What it reads the PHP version and the extensions it needs from.
            '202-config/version.php', '202-config/Setup/Preflight.php',
        ];
        foreach ($files as $file) {
            self::write("{$root}/app/{$file}", self::file($file));
        }
        self::write("{$root}/app/composer.json", $composerJson);
        self::write("{$root}/bin/composer", "#!/bin/bash\n"
            . "if [ \"\$1\" = --version ]; then echo 'Composer version 2 (stub)'; exit 0; fi\n"
            . "printf '%s\\n' \"\$*\" >> \"\$P202_TEST_COMPOSER_LOG\"\n"
            . "if [ \"\$1\" = validate ]; then exec \"\$P202_TEST_REAL_COMPOSER\" \"\$@\"; fi\n"
            . "if [ \"\$1\" = install ]; then mkdir -p vendor && : > vendor/autoload.php; exit 0; fi\n"
            . "echo \"the stub does not run composer \$1\" >&2\nexit 97\n");
        self::write("{$root}/bin/docker", "#!/bin/bash\n"
            . "[ \"\$1\" = compose ] || exit 97\nshift\n"
            . "case \"\$1\" in\n"
            . "    version|up) exit 0 ;;\n"
            . "    exec) shift; [ \"\$1\" = -T ] && shift; service=\$1; shift\n"
            . "        [ \"\$service\" = db ] && exit 0\n"
            . "        [ \"\$service\" = web ] && { cd \"\$P202_TEST_APP_DIR\" || exit 98; exec \"\$@\"; } ;;\n"
            . "esac\n"
            . "echo \"the stub does not run docker compose \$*\" >&2\nexit 97\n");
        self::assertTrue(chmod("{$root}/bin/composer", 0755));
        self::assertTrue(chmod("{$root}/bin/docker", 0755));

        $env = [
            'PATH' => "{$root}/bin:" . (string) getenv('PATH'),
            'HOME' => "{$root}/home",
            'TMPDIR' => "{$root}/tmp",
            'COMPOSER_HOME' => "{$root}/home",
            'MYSQL_ROOT_PASSWORD' => 'not-a-real-password',
            'P202_TEST_APP_DIR' => "{$root}/app",
            'P202_TEST_COMPOSER_LOG' => "{$root}/calls.log",
            'P202_TEST_REAL_COMPOSER' => $composer,
        ] + \Tests\Support\OfflineRun::variables();
        if ($appEnv !== null) {
            $env['APP_ENV'] = $appEnv;
        }
        $process = proc_open(
            ['bash', "{$root}/app/install.sh", ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            "{$root}/app",
            $env
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);

        $log = is_file("{$root}/calls.log") ? (string) file_get_contents("{$root}/calls.log") : '';
        $calls = [];
        foreach (preg_split('/\n/', $log, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $calls[] = preg_split('/\s+/', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return ['exit' => $exit, 'output' => $output, 'calls' => $calls, 'app' => "{$root}/app"];
    }

    /**
     * @param list<list<string>> $calls
     * @return list<string>
     */
    private static function subcommands(array $calls): array
    {
        return array_map(static fn (array $call): string => $call[0] ?? '', $calls);
    }

    private static function file(string $path): string
    {
        $contents = file_get_contents(self::REPO . '/' . $path);
        self::assertIsString($contents, "cannot read {$path}");

        return $contents;
    }

    private static function write(string $path, string $contents): void
    {
        self::assertNotFalse(file_put_contents($path, $contents), "cannot write {$path}");
    }
}
