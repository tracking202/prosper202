<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;
use Prosper202\Install\AdminProvisioner;
use Prosper202\Install\DatabaseLogin;
use Prosper202\Install\DatabaseTarget;
use Prosper202\Install\ExistingProvisioner;
use Prosper202\Install\InstallProblem;
use Prosper202\Install\InstallState;
use Prosper202\Setup\TestAccount;
use Tests\Support\OfflineRun;
use Tests\Support\ScratchDir;

/**
 * The install engine against a server: the user it makes, and bin/p202-install
 * run as a person runs it, on databases and users of its own made here.
 *
 * @group integration
 */
final class InstallEngineIntegrationTest extends TestCase
{
    private const COPIED = [
        '202-config', '202-cronjobs', '202-config-sample.php', 'bin', 'vendor', 'api', 'tracking202', '202-account',
    ];

    private ?\mysqli $admin = null;
    private string $host = '';
    private string $name = '';
    private string $user = '';
    private string $directory = '';

    protected function setUp(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        $this->host = ($host === 'localhost' ? '127.0.0.1' : $host) . ':' . (getenv('P202_TEST_DB_PORT') ?: '3306');
        $this->admin = DatabaseLogin::open(
            'test',
            $this->host,
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: '')
        );
        $suffix = bin2hex(random_bytes(3));
        $this->name = "p202_install_test_{$suffix}";
        $this->user = "p202t_{$suffix}";
    }

    protected function tearDown(): void
    {
        if ($this->admin !== null) {
            $this->admin->query("DROP DATABASE IF EXISTS `{$this->name}`");
            $this->admin->query('DROP DATABASE IF EXISTS `' . str_replace('_', 'x', $this->name) . '`');
            $this->admin->query("DROP USER IF EXISTS '{$this->user}'@'%'");
            $this->admin->close();
            $this->admin = null;
        }
        ScratchDir::remove($this->directory);
    }

    private function requireGrantOption(): void
    {
        $result = $this->admin?->query('SHOW GRANTS');
        $grants = $result instanceof \mysqli_result ? implode("\n", array_column($result->fetch_all(), 0)) : '';
        if (!str_contains($grants, 'WITH GRANT OPTION')) {
            self::markTestSkipped('The test database user may not make users (needs GRANT OPTION).');
        }
    }

    private function target(string $pass = 'Pw-1_aaaaaaaaaaaa'): DatabaseTarget
    {
        return new DatabaseTarget($this->host, $this->name, $this->user, $pass);
    }

    public function testTheUserMadeMayActOnItsDatabaseAlone(): void
    {
        $this->requireGrantOption();
        $admin = $this->admin;
        self::assertNotNull($admin);
        $lookalike = str_replace('_', 'x', $this->name);
        self::assertTrue($admin->query("CREATE DATABASE `{$lookalike}`"));

        $provisioner = new AdminProvisioner($admin, '%');
        self::assertTrue($provisioner->apply($this->target()));
        self::assertFalse($provisioner->apply($this->target()), 'a second run finds it done');

        $own = DatabaseLogin::open('test', $this->host, $this->user, $this->target()->pass, $this->name);
        self::assertTrue(DatabaseLogin::run($own, 'test', 'CREATE TABLE t (id INT)', 'making a table'));
        $refused = [
            "USE `{$lookalike}`" => 'an underscore in a grant is a wildcard unless escaped',
            'USE mysql' => 'the server\'s own tables',
            "CREATE USER 'x{$this->user}'@'%'" => 'making users',
            'CREATE DATABASE p202_install_test_other' => 'making databases',
            "GRANT SELECT ON `{$this->name}`.* TO '{$this->user}'@'%'" => 'giving on what it has',
        ];
        foreach ($refused as $sql => $what) {
            try {
                DatabaseLogin::run($own, 'test', $sql, $what);
                self::fail("the user may: {$what}");
            } catch (InstallProblem $e) {
                self::assertContains($e->errno, [1044, 1045, 1142, 1227, 1410], "{$what}: {$e->getMessage()}");
            }
        }
        $own->close();
    }

    /**
     * MariaDB answers for a user that does not exist as one of its accounts,
     * picked by the name: 1045 for most, 1698 where that account signs in
     * over the socket, as root does on Debian and Ubuntu.
     */
    public function testAUserIsMadeWhicheverWayTheServerSaysItIsNotThere(): void
    {
        $this->requireGrantOption();
        $admin = $this->admin;
        self::assertNotNull($admin);
        $errnos = [];
        for ($i = 0; $i < 60; $i++) {
            $name = $this->user . $i;
            try {
                DatabaseLogin::open('test', $this->host, $name, 'Pw-1_aaaaaaaaaaaa');
                self::fail("{$name} exists");
            } catch (InstallProblem $e) {
                $errnos[$e->errno] ??= $name;
            }
        }
        foreach ($errnos as $errno => $name) {
            $target = new DatabaseTarget($this->host, $this->name, $name, 'Pw-1_aaaaaaaaaaaa');
            try {
                self::assertTrue((new AdminProvisioner($admin, '%'))->apply($target), "refused with {$errno}");
                DatabaseLogin::open('test', $this->host, $name, $target->pass, $this->name)->close();
            } finally {
                $admin->query("DROP USER IF EXISTS '{$name}'@'%'");
            }
        }
    }

    public function testAUserThatExistsIsNotGivenAnotherPasswordAndNothingIsMade(): void
    {
        $this->requireGrantOption();
        $admin = $this->admin;
        self::assertNotNull($admin);
        self::assertTrue($admin->query("CREATE USER '{$this->user}'@'%' IDENTIFIED BY 'Theirs-1_aaaaaaa'"));

        try {
            (new AdminProvisioner($admin, '%'))->apply($this->target());
            self::fail('the user was taken over');
        } catch (InstallProblem $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
        }
        DatabaseLogin::open('test', $this->host, $this->user, 'Theirs-1_aaaaaaa')->close();
        $made = $admin->query("SHOW DATABASES LIKE '{$this->name}'");
        self::assertInstanceOf(\mysqli_result::class, $made);
        self::assertSame(0, $made->num_rows);
    }

    public function testRootIsNeverTheSitesUser(): void
    {
        self::assertNotNull($this->admin);
        $this->expectException(InstallProblem::class);
        $this->expectExceptionMessage('is not given the root database user');
        (new AdminProvisioner($this->admin, '%'))->apply(new DatabaseTarget($this->host, $this->name, 'Root', 'x'));
    }

    public function testAGivenUsersDatabaseIsMadeWhenItIsMissing(): void
    {
        $given = new DatabaseTarget(
            $this->host,
            $this->name,
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: '')
        );
        self::assertTrue((new ExistingProvisioner())->apply($given));
        self::assertFalse((new ExistingProvisioner())->apply($given));
        self::assertNotNull($this->admin);
        self::assertSame(InstallState::Empty, InstallState::of($this->admin, $this->name));
    }

    public function testATerminalInstallIsFinishedResumedAndThenLeftAlone(): void
    {
        $given = [
            'P202_DB_PASS' => (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            'PATH' => (string) getenv('PATH'),
        ];
        if ($given['P202_DB_PASS'] === '') {
            self::markTestSkipped('The test database user has no password.');
        }
        $options = [
            "--db-host={$this->host}",
            "--db-name={$this->name}",
            '--db-user=' . (getenv('P202_TEST_DB_USER') ?: 'root'),
        ];
        $this->directory = sys_get_temp_dir() . '/p202-install-cli-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory));
        foreach (self::COPIED as $path) {
            $from = escapeshellarg(dirname(__DIR__, 2) . '/' . $path);
            exec("cp -R {$from} " . escapeshellarg("{$this->directory}/{$path}"), $out, $status);
            self::assertSame(0, $status, "copying {$path}");
        }

        foreach (
            [
            [['P202_DB_PASS' => 'changeme'] + $given, 'The database password is a sample value'],
            [['P202_SECRETS_KEY' => str_repeat('0', 64)] + $given, 'P202_SECRETS_KEY is a sample key'],
            ] as [$env, $said]
        ) {
            $sample = $this->cli(['install', ...$options, '--url=https://t.example/x'], $env);
            self::assertSame(1, $sample['exit'], $sample['raw']);
            self::assertStringContainsString($said, $sample['json']['error']['message']);
            self::assertFileDoesNotExist($this->directory . '/202-config.php');
        }

        $first = $this->cli(['install', ...$options, '--url=https://t.example/x'], $given);
        self::assertSame(0, $first['exit'], $first['raw']);
        self::assertSame(
            ['done', 'done', 'done', 'done', 'done', 'skipped'],
            array_column($first['json']['steps'], 'status')
        );
        self::assertStringStartsWith(
            'https://t.example/x/202-config/claim.php#code=p202own_',
            $first['json']['claim_url']
        );
        if ($given['P202_DB_PASS'] !== getenv('P202_TEST_DB_USER')) {
            self::assertStringNotContainsString($given['P202_DB_PASS'], $first['raw']);
        }
        $config = (string) file_get_contents($this->directory . '/202-config.php');

        $other = $this->cli(['install', '--db-name=another'], []);
        self::assertSame(1, $other['exit']);
        self::assertStringContainsString('names another database name', $other['json']['error']['message']);

        $again = $this->cli(['install'], ['P202_SECRETS_KEY' => str_repeat('0', 64)]);
        self::assertSame(0, $again['exit'], $again['raw']);
        self::assertFalse($again['json']['installed'], 'a run before there is an owner carries on, a sample key or not');
        self::assertNotSame($first['json']['claim_code'], $again['json']['claim_code']);

        self::assertNotNull($this->admin);
        self::assertTrue($this->admin->query("SET SESSION sql_mode = ''"));
        self::assertTrue($this->admin->query(
            "INSERT INTO `{$this->name}`.`202_users` (user_name, user_pass, user_email)
             VALUES ('o', 'x', 'o@example.com')"
        ), $this->admin->error);
        $done = $this->cli(['install'], []);
        self::assertSame(0, $done['exit'], $done['raw']);
        self::assertTrue($done['json']['installed']);
        self::assertArrayNotHasKey('claim_code', $done['json']);
        self::assertSame(1, $this->cli(['invite'], [])['exit'], 'an install with an owner is not claimed again');
        self::assertSame($config, file_get_contents($this->directory . '/202-config.php'));

        $unused = $this->cli(['verify', '--cron-wait=0'], [])['json'];
        self::assertArrayHasKey('first_click_at', $unused);
        self::assertNull($unused['first_click_at']);
        $click = function (int $id, int $time): void {
            self::assertTrue($this->admin->query(
                "INSERT INTO `{$this->name}`.`202_clicks` (click_id, user_id, click_time)
                 VALUES ({$id}, {$id}, {$time})"
            ), $this->admin->error);
        };
        $click(TestAccount::idFor(1), 1690000000);
        $checked = $this->cli(['verify', '--cron-wait=0'], [])['json'];
        self::assertArrayHasKey('first_click_at', $checked);
        self::assertNull($checked['first_click_at'], 'a tracking check is not the install in use');
        $click(3, 1700003600);
        $click(7, 1700000000);
        self::assertSame(
            '2023-11-14T22:13:20Z',
            $this->cli(['verify', '--cron-wait=0'], [])['json']['first_click_at']
        );

        self::assertTrue(unlink($this->directory . '/202-config.php'));
        $second = $this->cli(['install', ...$options], $given);
        self::assertSame(1, $second['exit']);
        self::assertStringContainsString('already holds a Prosper202 install', $second['json']['error']['message']);
        self::assertFileDoesNotExist($this->directory . '/202-config.php');
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{exit: int, raw: string, json: array<string, mixed>}
     */
    private function cli(array $arguments, array $env): array
    {
        $process = proc_open(
            [PHP_BINARY, $this->directory . '/bin/p202-install', ...$arguments, '--json'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->directory,
            $env + OfflineRun::variables()
        );
        self::assertIsResource($process);
        $raw = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);
        $json = json_decode($raw, true);
        self::assertIsArray($json, "one JSON answer on stdout: {$raw} {$errors}");

        return ['exit' => $exit, 'raw' => $raw, 'json' => $json];
    }
}
