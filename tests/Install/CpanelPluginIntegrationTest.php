<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;
use Prosper202\Install\DatabaseLogin;
use Tests\Install\fixtures\FakeCpanel;
use Tests\Support\ScratchDir;

require_once __DIR__ . '/../../build/cpanel/plugin/PanelInstall.php';

/**
 * The cPanel plugin with the release's own installer and a real database.
 * What stands in is cPanel (FakeCpanel) and crontab, which would be the
 * test user's own.
 *
 * @group integration
 */
final class CpanelPluginIntegrationTest extends TestCase
{
    private const COPIED = [
        '202-config', '202-cronjobs', '202-config-sample.php', 'bin', 'vendor', 'api', 'tracking202', '202-account',
    ];

    private ?\mysqli $admin = null;
    private ?FakeCpanel $cpanel = null;
    private string $directory = '';

    protected function tearDown(): void
    {
        foreach ($this->cpanel->calls ?? [] as [$function, $arguments]) {
            if ($function === 'Mysql::create_database') {
                $this->admin?->query("DROP DATABASE IF EXISTS `{$arguments['name']}`");
                $this->admin?->query("DROP USER IF EXISTS '{$arguments['name']}'@'%'");
            }
        }
        $this->admin?->close();
        ScratchDir::remove($this->directory);
    }

    public function testAnAccountGetsADatabaseTablesALinkAndACronJobAndASecondRunKeepsThem(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        $host = ($host === 'localhost' ? '127.0.0.1' : $host) . ':' . (getenv('P202_TEST_DB_PORT') ?: '3306');
        $this->admin = DatabaseLogin::open(
            'test',
            $host,
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: '')
        );
        $grants = $this->admin->query('SHOW GRANTS');
        self::assertInstanceOf(\mysqli_result::class, $grants);
        if (!str_contains(implode("\n", array_column($grants->fetch_all(), 0)), 'WITH GRANT OPTION')) {
            self::markTestSkipped('The test database user may not make users (needs GRANT OPTION).');
        }

        $this->directory = sys_get_temp_dir() . '/p202-cpanel-it-' . bin2hex(random_bytes(6));
        $bin = $this->directory . '/system/opt/cpanel/ea-php83/root/usr/bin';
        $site = $this->directory . '/web/track';
        self::assertTrue(mkdir($bin, 0700, true) && mkdir($site, 0700, true));
        foreach (self::COPIED as $path) {
            exec('cp -a ' . escapeshellarg(dirname(__DIR__, 2) . '/' . $path) . ' ' . escapeshellarg($site), $said, $status);
            self::assertSame(0, $status, implode("\n", $said));
        }
        $tab = $this->directory . '/crontab.txt';
        $this->script($bin . '/crontab', "if [ \"\$1\" = -l ]; then [ -f {$tab} ] && cat {$tab} || { echo 'no crontab for x' >&2; exit 1; }; else cat > {$tab}; fi");
        $this->script($bin . '/php', "PATH={$bin}:\$PATH exec " . PHP_BINARY . ' "$@"');

        $this->cpanel = new FakeCpanel($this->directory . '/web', $this->admin, $host);
        $panel = new \P202PanelInstall($this->cpanel, $this->directory . '/kept', $this->directory . '/system');
        $first = $panel->install('example.com', 'track');
        self::assertTrue($first['ok'], (string) json_encode($first));
        self::assertStringStartsWith('https://example.com/track/202-config/claim.php#code=', $first['claim_url']);
        self::assertSame(1, substr_count((string) file_get_contents($tab), "{$site}/202-cronjobs/index.php"));

        $second = $panel->install('example.com', 'track');
        self::assertTrue($second['ok'], (string) json_encode($second));
        self::assertNotSame($first['claim_url'], $second['claim_url']);
        self::assertSame(1, substr_count((string) file_get_contents($tab), "{$site}/202-cronjobs/index.php"));
        self::assertCount(1, array_keys(array_column($this->cpanel->calls, 0), 'Mysql::create_database', true));

        $steps = array_column($panel->verify('example.com', 'track')['steps'], 'status', 'step');
        self::assertSame('done', $steps['database-user'], 'the user has nothing on the whole server');
        self::assertSame('unconfirmed', $steps['cron-run'], 'a job that was not seen to run is not said to have');
    }

    private function script(string $path, string $body): void
    {
        self::assertNotFalse(file_put_contents($path, "#!/bin/sh\n{$body}\n"));
        self::assertTrue(chmod($path, 0700));
    }
}
