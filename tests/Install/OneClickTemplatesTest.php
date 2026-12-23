<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchDir;

/** build/one-click/make.py fills every template in, and every setting they pass is one the app reads. */
final class OneClickTemplatesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    /** Read by the platform or by another image, not by the app. */
    private const NOT_THE_APPS = ['PORT', 'APP_ENV'];

    private string $out = '';

    protected function tearDown(): void
    {
        ScratchDir::remove($this->out);
    }

    public function testTheTemplatesAreFilledIn(): void
    {
        $this->out = sys_get_temp_dir() . '/p202-one-click-' . bin2hex(random_bytes(8));
        $sha = str_repeat('ab', 32);
        self::assertSame(0, $this->make("--version 1.9.83 --sha256 {$sha} --out " . escapeshellarg($this->out)));

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->out, \FilesystemIterator::SKIP_DOTS)
        );
        $seen = 0;
        foreach ($files as $file) {
            $text = (string) file_get_contents((string) $file);
            self::assertDoesNotMatchRegularExpression('/@[A-Z0-9]+@/', $text, (string) $file);
            $seen++;
        }
        self::assertSame(11, $seen);
        foreach (['render/render.yaml', 'railway/railway.ts', 'docker/docker-compose.yaml'] as $template) {
            $text = (string) file_get_contents("{$this->out}/{$template}");
            self::assertStringContainsString('ghcr.io/tracking202/prosper202:1.9.83', $text);
            $this->assertSettingsAreRead($template, $text);
        }
        $cloud = (string) file_get_contents("{$this->out}/hetzner/cloud-init.yaml");
        self::assertStringContainsString('"' . $sha . '"', $cloud);
        self::assertSame(1, preg_match('#setup\.sh\n.*\n.*\n    content: (\S+)#', $cloud, $m));
        self::assertSame(
            file_get_contents(self::ROOT . '/build/one-click/server/setup.sh'),
            gzdecode((string) base64_decode($m[1], true))
        );
    }

    public function testAVersionOrDigestThatIsNotOneIsRefused(): void
    {
        $out = escapeshellarg(sys_get_temp_dir() . '/p202-one-click-refused');
        self::assertSame(2, $this->make('--version latest --sha256 ' . str_repeat('ab', 32) . " --out {$out}"));
        self::assertSame(2, $this->make("--version 1.9.83 --sha256 abc --out {$out}"));
        self::assertDirectoryDoesNotExist(sys_get_temp_dir() . '/p202-one-click-refused');
    }

    private function assertSettingsAreRead(string $template, string $text): void
    {
        $readers = '';
        foreach (
            ['202-config/Install/ContainerInstall.php', '202-config/Attribution/ExportFiles.php',
            '202-config/connect2.php', 'build/scripts/docker-entrypoint.sh'] as $file
        ) {
            $readers .= (string) file_get_contents(self::ROOT . '/' . $file);
        }
        $readers .= (string) shell_exec('grep -rhoE "P202_[A-Z_]+" --include=*.php '
            . escapeshellarg(self::ROOT . '/202-config') . ' ' . escapeshellarg(self::ROOT . '/api'));
        preg_match_all('/\b((?:P202|DB|MC|MYSQL)_[A-Z_]+)\b/', $text, $named);
        self::assertGreaterThan(8, count(array_unique($named[1])));
        foreach (array_diff(array_unique($named[1]), self::NOT_THE_APPS, ['P202_PORT']) as $name) {
            self::assertMatchesRegularExpression(
                '/\b' . $name . '\b/',
                $readers,
                "{$template} sets {$name}, which nothing reads"
            );
        }
    }

    private function make(string $arguments): int
    {
        exec(
            'python3 ' . escapeshellarg(self::ROOT . '/build/one-click/make.py') . " {$arguments} 2>/dev/null",
            $output,
            $status
        );

        return $status;
    }
}
