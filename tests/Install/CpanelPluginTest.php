<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;
use Prosper202\Install\AdminProvisioner;
use Tests\Install\fixtures\FakeCpanel;
use Tests\Support\ScratchDir;

require_once __DIR__ . '/../../build/cpanel/plugin/PanelInstall.php';

/** The cPanel plugin's own part, with FakeCpanel for cPanel and a script for the release's installer. */
final class CpanelPluginTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../build/cpanel';

    private string $directory = '';
    private FakeCpanel $cpanel;
    private \P202PanelInstall $panel;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/p202-cpanel-' . bin2hex(random_bytes(6));
        $bin = $this->directory . '/system/opt/cpanel/ea-php83/root/usr/bin';
        self::assertTrue(mkdir($bin, 0700, true) && mkdir("{$this->directory}/web/track/bin", 0700, true));
        self::assertTrue(symlink(PHP_BINARY, $bin . '/php'));
        $this->cpanel = new FakeCpanel($this->directory . '/web');
        $this->panel = new \P202PanelInstall($this->cpanel, $this->directory . '/kept', $this->directory . '/system');
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->directory);
    }

    /** A bin/p202-install that notes how it was called and answers $answer; $and runs first. */
    private function installer(string $answer, string $and = ''): void
    {
        $log = var_export($this->directory . '/calls', true);
        file_put_contents("{$this->directory}/web/track/bin/p202-install", <<<PHP
            <?php
            if (\$argv[1] === 'preflight') { echo '{"ok":true}'; exit; }
            file_put_contents({$log}, json_encode([\$argv, getenv('P202_DB_PASS')]) . "\\n", FILE_APPEND);
            {$and}
            echo '{$answer}';
            PHP);
    }

    /** @return list<string> */
    private function functions(): array
    {
        return array_column($this->cpanel->calls, 0);
    }

    private function refusal(string $domain = 'example.com', string $folder = 'track'): string
    {
        try {
            $this->panel->install($domain, $folder);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        self::fail('it was not refused');
    }

    public function testTheDatabaseUserGetsWhatTheTerminalInstallGivesAndItsPasswordIsInNoArgument(): void
    {
        self::assertSame(AdminProvisioner::PRIVILEGES, \P202PanelInstall::PRIVILEGES);
        $this->installer('{"ok":true,"claim_url":"https://example.com/x"}', "touch(dirname(__DIR__) . '/202-config.php');");
        $answer = $this->panel->install('example.com', 'track');
        self::assertSame('https://example.com/x', $answer['claim_url']);

        [$arguments, $password] = json_decode((string) file_get_contents($this->directory . '/calls'), true);
        $made = array_column($this->cpanel->calls, 1, 0);
        $name = $made['Mysql::create_database']['name'];
        self::assertSame($made['Mysql::create_user'], ['name' => $name, 'password' => $password]);
        self::assertSame(implode(',', AdminProvisioner::PRIVILEGES), $made['Mysql::set_privileges_on_database']['privileges']);
        self::assertStringNotContainsString($password, implode(' ', $arguments));
        self::assertContains("--db-name={$name}", $arguments);
        self::assertContains('--url=https://example.com/track', $arguments);
        self::assertNotContains('Mysql::delete_database', $this->functions());

        $this->cpanel->calls = [];
        $this->panel->install('example.com', 'track');
        self::assertSame(['DomainInfo::domains_data', 'LangPHP::php_get_vhost_versions'], $this->functions());
    }

    public function testADatabaseNoConfigurationNamesIsRemoved(): void
    {
        $this->installer('{"ok":false,"error":{"step":"connect","message":"no"}}');
        self::assertFalse($this->panel->install('example.com', 'track')['ok']);
        $made = array_column($this->cpanel->calls, 1, 0);
        self::assertSame($made['Mysql::create_database'], $made['Mysql::delete_database']);
        self::assertSame($made['Mysql::create_database'], $made['Mysql::delete_user']);

        $this->cpanel->calls = [];
        $this->cpanel->refuse = ['create_user' => 'Too many users.'];
        self::assertStringContainsString('Too many users.', $this->refusal());
        self::assertContains('Mysql::delete_database', $this->functions());
    }

    public function testNothingIsMadeForWhatIsRefused(): void
    {
        $this->installer('{"ok":true}');
        self::assertStringContainsString('not one of this account', $this->refusal('evil.com'));
        self::assertStringContainsString('not one of this account', $this->refusal('no-root.example.com'));
        foreach (['../up', '/etc', 'a/b', "track\n", '.git', 'Track'] as $folder) {
            self::assertStringContainsString('The folder may hold only', $this->refusal('example.com', $folder));
        }
        foreach (['ea-php82', 'ea-php74', 'inherit', ''] as $version) {
            $this->cpanel->version = $version;
            self::assertStringContainsString('needs PHP 8.3', $this->refusal());
        }
        $this->cpanel->version = 'ea-php84';
        self::assertStringContainsString('may not run ea-php84', $this->refusal());
        $this->cpanel->version = 'ea-php83';
        self::assertStringContainsString('has not put a Prosper202 release', $this->refusal('example.com', 'other'));
        $this->cpanel->refuse = ['get_restrictions' => 'You do not have the feature "mysql".'];
        self::assertStringContainsString('the feature "mysql"', $this->refusal());
        self::assertNotContains('Mysql::create_database', $this->functions());
        self::assertFileDoesNotExist($this->directory . '/calls');
    }

    public function testAnAccountWithoutCrontabIsToldTheCommand(): void
    {
        $this->installer(
            '{"ok":false,"claim_url":"https://example.com/x","error":{"step":"cron","message":"no crontab","hint":"h"}}',
            "touch(dirname(__DIR__) . '/202-config.php');"
        );
        for ($run = 0; $run < 2; $run++) {
            $answer = $this->panel->install('example.com', 'track');
            self::assertStringContainsString('/web/track/202-cronjobs/index.php', $answer['error']['hint']);
            self::assertSame('https://example.com/x', $answer['claim_url']);
        }
    }

    public function testAnInstallerThatSaysNothingIsNotASuccess(): void
    {
        $this->installer('Fatal error');
        self::assertStringContainsString('stopped without an answer', $this->refusal());
        self::assertContains('Mysql::delete_database', $this->functions());
    }

    public function testThePluginIsDescribedAsCpanelAsks(): void
    {
        $items = json_decode((string) file_get_contents(self::PLUGIN . '/install.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $items);
        foreach (['icon', 'name', 'order', 'type', 'id', 'uri', 'group_id'] as $required) {
            self::assertArrayHasKey($required, $items[0]);
        }
        self::assertStringEndsWith('.live.php', $items[0]['uri']);
        self::assertFileExists(self::PLUGIN . '/plugin/' . basename($items[0]['uri']));
        self::assertFileExists(self::PLUGIN . '/' . $items[0]['icon']);
        self::assertStringContainsString(
            "cpanelfeature('{$items[0]['feature']}')",
            (string) file_get_contents(self::PLUGIN . '/plugin/index.live.php'),
            'the page refuses an account whose feature is off'
        );
    }

    public function testTheHostsInstallerRefusesAnythingButANamedRelease(): void
    {
        $zip = $this->directory . '/release.zip';
        file_put_contents($zip, 'x');
        $run = static function (string ...$options): array {
            exec('bash ' . implode(' ', array_map(escapeshellarg(...), [self::PLUGIN . '/install.sh', ...array_values($options)]))
                . ' 2>&1', $said, $status);

            return [$status, implode("\n", $said)];
        };
        self::assertSame([1, "Error: '--force' is not an option. Use --zip=FILE --sha256=HEX."], $run('--force'));
        self::assertStringContainsString('--sha256 is not', $run("--zip={$zip}")[1]);
        self::assertStringContainsString('names no file', $run('--sha256=' . hash('sha256', 'x'), '--zip=/none')[1]);
    }
}
