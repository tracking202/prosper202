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
        self::assertTrue(mkdir($bin, 0700, true));
        foreach (['web', 'kept', 'home'] as $made) {
            self::assertTrue(mkdir("{$this->directory}/{$made}", 0700));
        }
        self::assertTrue(symlink(PHP_BINARY, $bin . '/php'));
        self::assertTrue(copy(self::PLUGIN . '/../../bin/p202-bootstrap', "{$this->directory}/kept/p202-bootstrap"));
        $this->cpanel = new FakeCpanel($this->directory . '/web');
        $this->panel = new \P202PanelInstall(
            $this->cpanel,
            $this->directory . '/kept',
            $this->directory . '/system',
            $this->directory . '/home'
        );
        $this->release();
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->directory);
    }

    /**
     * A release whose installer notes each call, writes the configuration and
     * answers; $answers replaces a command's answer, $during runs before it.
     *
     * @param array<string, string> $answers
     */
    private function release(array $answers = [], string $during = ''): void
    {
        $log = var_export($this->directory . '/calls', true);
        $answers = var_export($answers + [
            'preflight' => '{"ok":true}',
            'install' => '{"ok":true,"steps":[],"claim_url":"https://example.com/x"}',
            'cron' => '{"ok":true,"steps":[{"step":"cron","status":"done","detail":""}]}',
            'verify' => '{"ok":true,"steps":[]}',
        ], true);
        $zip = new \ZipArchive();
        $path = $this->directory . '/release.zip';
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('prosper202/202-config/version.php', '<?php');
        $zip->addFromString('prosper202/vendor/autoload.php', '<?php');
        $zip->addFromString('prosper202/bin/p202-install', <<<PHP
            <?php
            \$root = dirname(__DIR__);
            file_put_contents({$log}, json_encode([\$argv, getenv('P202_DB_PASS')]) . "\\n", FILE_APPEND);
            if (\$argv[1] === 'install') { touch(\$root . '/202-config.php'); }
            {$during}
            echo ({$answers})[\$argv[1]];
            PHP);
        self::assertTrue($zip->close());
        $digest = (string) hash_file('sha256', $path);
        self::assertTrue(rename($path, "{$this->directory}/kept/release-{$digest}.zip"));
        self::assertNotFalse(file_put_contents($this->directory . '/kept/current', $digest . "\n"));
    }

    /** @return list<array{list<string>, string|false}> each call's arguments and password */
    private function calls(): array
    {
        $lines = is_file($this->directory . '/calls') ? file($this->directory . '/calls') : [];

        return array_map(static fn (string $line): array => json_decode($line, true), $lines === false ? [] : $lines);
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

    /** Nothing in the site or the home directory, and every database made was removed. */
    private function assertNothingIsLeft(string $where = ''): void
    {
        self::assertSame(['.', '..'], scandir($this->directory . '/web'), $where);
        self::assertSame(['.', '..'], scandir($this->directory . '/home'), $where);
        $counts = array_count_values($this->functions());
        foreach (['delete_database', 'delete_user'] as $removed) {
            self::assertSame($counts['Mysql::create_database'] ?? 0, $counts["Mysql::{$removed}"] ?? 0, $where);
        }
    }

    public function testTheDatabaseUserGetsWhatTheTerminalInstallGivesAndItsPasswordIsInNoArgument(): void
    {
        self::assertSame(AdminProvisioner::PRIVILEGES, \P202PanelInstall::PRIVILEGES);
        $answer = $this->panel->install('example.com', 'track');
        self::assertSame('https://example.com/x', $answer['claim_url']);
        self::assertSame('done', array_column($answer['steps'], 'status', 'step')['cron']);

        [$arguments, $password] = $this->calls()[1];
        $made = array_column($this->cpanel->calls, 1, 0);
        $name = $made['Mysql::create_database']['name'];
        self::assertSame($made['Mysql::create_user'], ['name' => $name, 'password' => $password]);
        self::assertSame(implode(',', AdminProvisioner::PRIVILEGES), $made['Mysql::set_privileges_on_database']['privileges']);
        self::assertStringNotContainsString((string) $password, implode(' ', $arguments));
        self::assertContains("--db-name={$name}", $arguments);
        self::assertContains('--url=https://example.com/track', $arguments);
        self::assertNotContains('Mysql::delete_database', $this->functions());
        self::assertSame(['.', '..'], scandir($this->directory . '/home'));

        $this->cpanel->calls = [];
        $this->panel->install('example.com', 'track');
        self::assertNotContains('Mysql::create_database', $this->functions(), 'a second run keeps the first one\'s');
    }

    public function testTheSiteIsNeverThereWithoutItsConfiguration(): void
    {
        $seen = $this->directory . '/seen';
        $web = $this->directory . '/web';
        $this->release([], "if (\$argv[1] !== 'cron') { file_put_contents('{$seen}', count(scandir('{$web}')) . ' ', FILE_APPEND); }");
        $before = umask(0077);
        $this->panel->install('example.com', 'track');
        umask($before);
        self::assertSame(0755, fileperms("{$web}/track/202-config") & 0777, 'the web server can read it');
        self::assertSame('2 2 ', file_get_contents($seen), 'the site was empty while it was made');
        foreach (['202-config.php', '202-config/version.php', 'vendor/autoload.php', 'bin/p202-install'] as $file) {
            self::assertFileExists("{$web}/track/{$file}");
        }
        self::assertStringStartsWith($web, $this->calls()[2][0][0], 'the cron job is added for the final address');
    }

    public function testAFailureAtAnyStepLeavesNothing(): void
    {
        foreach (['get_restrictions', 'create_database', 'create_user', 'set_privileges_on_database'] as $function) {
            $this->cpanel->calls = [];
            $this->cpanel->refuse = [$function => "No {$function} here."];
            self::assertStringContainsString("No {$function} here.", $this->refusal());
            if ($function === 'create_database') {
                self::assertSame(['.', '..'], scandir($this->directory . '/web'));
                self::assertNotContains('Mysql::delete_database', $this->functions(), 'one it did not make');
                continue;
            }
            $this->assertNothingIsLeft($function);
        }
        $this->cpanel->refuse = [];
        foreach (['preflight', 'install'] as $command) {
            $this->cpanel->calls = [];
            $this->release([$command => '{"ok":false,"error":{"step":"x","message":"no"}}']);
            self::assertFalse($this->panel->install('example.com', 'track')['ok']);
            $this->assertNothingIsLeft($command);
        }
        $this->cpanel->calls = [];
        $this->release(['install' => 'Fatal error']);
        self::assertStringContainsString('stopped without an answer', $this->refusal());
        $this->assertNothingIsLeft('no answer');
    }

    public function testTheSecondOfTwoAtOnceTakesNothingFromTheFirst(): void
    {
        $track = $this->directory . '/web/track';
        $this->release([], "if (\$argv[1] === 'install') { @mkdir('{$track}'); file_put_contents('{$track}/202-config.php', 'theirs'); }");
        self::assertStringContainsString('files at that address already', $this->refusal());
        self::assertSame('theirs', file_get_contents($track . '/202-config.php'));
        self::assertContains('Mysql::delete_database', $this->functions());
        self::assertSame(['.', '..'], scandir($this->directory . '/home'));
    }

    public function testAnUnusedDocumentRootKeepsWhatCpanelPutThere(): void
    {
        $web = $this->directory . '/web';
        self::assertTrue(chmod($web, 0750) && mkdir($web . '/cgi-bin'));
        file_put_contents($web . '/.htaccess', '# php');
        self::assertTrue($this->panel->install('example.com', '')['ok']);
        self::assertSame('# php', file_get_contents($web . '/.htaccess'));
        self::assertSame(0750, fileperms($web) & 0777);
        self::assertFileExists($web . '/202-config.php');
    }

    public function testAnAddonDomainRunsOnItsVirtualHostsPhp(): void
    {
        self::assertTrue($this->panel->install('shop.net', '')['ok']);
        self::assertFileExists($this->directory . '/web/shop/202-config.php');
    }

    public function testNothingIsMadeForWhatIsRefused(): void
    {
        self::assertSame(['example.com', 'shop.net'], array_keys($this->panel->domains()));
        foreach (['evil.com', 'no-root.example.com', '*.example.com'] as $domain) {
            self::assertStringContainsString('not one of this account', $this->refusal($domain));
        }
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
        self::assertTrue(unlink($this->directory . '/kept/current'));
        self::assertStringContainsString('has not put a Prosper202 release', $this->refusal());
        $this->assertNothingIsLeft();
        self::assertSame([], $this->calls());
        file_put_contents($this->directory . '/web/index.html', 'theirs');
        self::assertStringContainsString('files at that address already', $this->refusal('example.com', ''));
        self::assertNotContains('Mysql::create_database', $this->functions());
    }

    public function testAnAccountWithoutCrontabIsToldTheCommand(): void
    {
        $this->release(['cron' => '{"ok":false,"steps":[],"error":{"step":"cron","message":"no crontab","hint":"h"}}']);
        for ($run = 0; $run < 2; $run++) {
            $answer = $this->panel->install('example.com', 'track');
            self::assertStringContainsString('/web/track/202-cronjobs/index.php', $answer['error']['hint']);
            self::assertSame('https://example.com/x', $answer['claim_url']);
        }
    }

    public function testASiteInUseIsLeftAlone(): void
    {
        $this->panel->install('example.com', 'track');
        $installer = $this->directory . '/web/track/bin/p202-install';
        $this->assertNotFalse(file_put_contents($installer, "<?php echo '{\"ok\":true,\"installed\":true}';"));
        self::assertSame(['ok' => true, 'installed' => true], $this->panel->install('example.com', 'track'), 'no cron job is added');
        self::assertTrue(unlink($installer));
        self::assertStringContainsString('An older Prosper202 is there', $this->refusal());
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
        self::assertSame(
            [1, "Error: '--force' is not an option. Use --zip=FILE --sha256=HEX, or --agent, or --remove."],
            $run('--force')
        );
        self::assertSame([1, 'Error: --agent goes alone.'], $run('--agent', '--zip=x'));
        self::assertSame([1, 'Error: --remove goes alone.'], $run("--zip={$zip}", '--remove'));
        self::assertStringContainsString('--sha256 is not', $run("--zip={$zip}")[1]);
        self::assertStringContainsString('names no file', $run('--sha256=' . hash('sha256', 'x'), '--zip=/none')[1]);
    }
}
