<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;
use Prosper202\Install\ConfigFile;
use Prosper202\Install\ContainerInstall;
use Prosper202\Install\CronSchedule;
use Prosper202\Install\CronSighting;
use Prosper202\Install\DatabaseTarget;
use Prosper202\Install\InstallOwner;
use Prosper202\Install\InstallProblem;
use Prosper202\Install\OwnerInvitation;
use Prosper202\Install\ReleaseCheck;
use Prosper202\Install\SetupCode;
use Prosper202\Install\WebUser;
use Tests\Support\ScratchDir;

/** The parts of Prosper202\Install that need no database. */
final class InstallEngineTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/p202-install-engine-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->root . '/202-config/temp', 0755, true));
        self::assertTrue(copy(dirname(__DIR__, 2) . '/202-config-sample.php', $this->root . '/202-config-sample.php'));
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->root);
    }

    private static function target(string $pass = "p'a\\ss"): DatabaseTarget
    {
        return new DatabaseTarget('db.example:3307', 'track', 'tracker', $pass, '', 'cache');
    }

    /** @param callable(): mixed $act */
    private static function problem(callable $act): InstallProblem
    {
        try {
            $act();
        } catch (InstallProblem $e) {
            return $e;
        }
        self::fail('nothing was refused');
    }

    public function testTheConfigurationIsWrittenPrivatelyAndReadBackAsItWas(): void
    {
        $config = new ConfigFile($this->root);
        self::assertFalse($config->exists());
        $config->create(self::target(), WebUser::none());

        self::assertSame(0640, fileperms($config->path) & 0777);
        self::assertSame(self::target()->toConfig(), $config->read()->toConfig());
        self::assertSame(
            ['202-config', '202-config-sample.php', '202-config.php'],
            array_values(array_diff((array) scandir($this->root), ['.', '..'])),
            'no copy of the password is left behind'
        );
    }

    public function testAConfigurationThatIsThereIsNeverReplaced(): void
    {
        $config = new ConfigFile($this->root);
        self::assertNotFalse(file_put_contents($config->path, 'mine'));

        $problem = self::problem(fn () => $config->create(self::target(), WebUser::none()));

        self::assertStringContainsString('left as it is', $problem->getMessage());
        self::assertSame('mine', file_get_contents($config->path));
        self::assertStringNotContainsString(self::target()->pass, $problem->getMessage());
    }

    public function testABrokenLinkCountsAsAConfiguration(): void
    {
        $config = new ConfigFile($this->root);
        self::assertTrue(symlink($this->root . '/nowhere', $config->path));

        self::assertTrue($config->exists());
        self::problem(fn () => $config->create(self::target(), WebUser::none()));
        self::assertFileDoesNotExist($this->root . '/nowhere');
    }

    public function testSettingsThatCannotGoIntoAGrantAreRefused(): void
    {
        $bad = [
            'name' => ['x`; DROP', "a'b", '', str_repeat('a', 65), 'a b'],
            'user' => ["u'@'%", '', str_repeat('u', 33), "u\n"],
            'host' => ['h;x', '-h', '', 'h:0x', "h\n"],
        ];
        foreach ($bad as $setting => $values) {
            foreach ($values as $value) {
                $settings = ['host' => 'localhost', 'name' => 'track', 'user' => 'tracker'];
                $settings[$setting] = $value;
                $target = new DatabaseTarget($settings['host'], $settings['name'], $settings['user'], 'p');
                self::assertStringContainsString(
                    "database {$setting}",
                    self::problem(fn () => $target->checked())->getMessage()
                );
            }
        }
        self::target()->checked();
    }

    public function testAnInvitationWorksUntilItExpiresIsReplacedOrIsDiscarded(): void
    {
        $invitation = new OwnerInvitation($this->root);
        $code = $invitation->issue(WebUser::none(), self::NOW, 2);
        $file = $this->root . '/202-config/install-invitation.php';

        self::assertSame(0640, fileperms($file) & 0777);
        self::assertStringNotContainsString($code, (string) file_get_contents($file), 'only its hash is kept');
        self::assertStringStartsWith('<?php http_response_code(404); exit;', (string) file_get_contents($file));
        self::assertTrue($invitation->accepts($code, self::NOW + 7199));
        self::assertFalse($invitation->accepts($code, self::NOW + 7200), 'expired');
        self::assertFalse($invitation->accepts($code . 'x', self::NOW));
        self::assertFalse($invitation->accepts('', self::NOW));

        $second = $invitation->issue(WebUser::none(), self::NOW, 2);
        self::assertFalse($invitation->accepts($code, self::NOW), 'replaced');
        self::assertTrue($invitation->accepts($second, self::NOW));

        $invitation->discard();
        self::assertFalse($invitation->accepts($second, self::NOW));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function containerAddresses(): iterable
    {
        yield 'none known' => [[], 'http://<this site>'];
        yield 'none known, under a path' => [['P202_BASE_PATH' => '/t/'], 'http://<this site>/t'];
        yield 'an address' => [['P202_PUBLIC_ORIGIN' => 'https://a.example/'], 'https://a.example'];
        yield 'an address and a path' => [['P202_PUBLIC_ORIGIN' => 'https://a.example', 'P202_BASE_PATH' => 't'], 'https://a.example/t'];
        yield 'an address with the path in it' => [['SERVICE_URL_WEB' => 'https://a.example/t', 'P202_BASE_PATH' => '/t/'], 'https://a.example/t'];
    }

    /**
     * @dataProvider containerAddresses
     * @param array<string, string> $env
     */
    public function testTheContainersInvitationNamesTheSitesOwnAddress(array $env, string $address): void
    {
        self::assertSame($address, self::containerAddress($env));
    }

    public function testAContainersBasePathThatIsNoPathIsRefused(): void
    {
        $this->expectException(InstallProblem::class);
        $this->expectExceptionMessage('P202_BASE_PATH');
        self::containerAddress(['P202_BASE_PATH' => '/api/']);
    }

    /** @param array<string, string> $env */
    private static function containerAddress(array $env): string
    {
        $install = new ContainerInstall('/nowhere', $env, static function (string $line): void {
        });

        return (new \ReflectionMethod($install, 'siteUrl'))->invoke($install);
    }

    public function testAnInvitationThatCannotBeReadAcceptsNothing(): void
    {
        $invitation = new OwnerInvitation($this->root);
        foreach (['', '{}', "<?php ?>\n{\"hash\":\"\",\"expires\":9999999999}", "<?php ?>\n[]"] as $content) {
            file_put_contents($this->root . '/202-config/install-invitation.php', $content);
            self::assertFalse($invitation->accepts('', self::NOW), $content);
            self::assertFalse($invitation->accepts('p202own_x', self::NOW), $content);
        }
    }

    public function testASessionOwnsOnlyTheInstallItProvedItOwns(): void
    {
        $before = $_SESSION ?? null;
        try {
            $_SESSION = [];
            self::assertFalse(InstallOwner::holds($_SESSION, $this->root));
            InstallOwner::grant($this->root);
            self::assertTrue(InstallOwner::holds($_SESSION, $this->root . '/'));
            self::assertFalse(
                InstallOwner::holds($_SESSION, $this->root . '/202-config'),
                'another install on this server'
            );
            self::assertFalse(InstallOwner::holds(['p202_install_owner' => true], $this->root));
        } finally {
            $_SESSION = $before;
        }
    }

    public function testTheDatabasePasswordProvesOwnershipOnlyWhenThereIsOne(): void
    {
        $config = new ConfigFile($this->root);
        self::assertFalse(InstallOwner::knowsDatabasePassword($config, ''), 'no configuration');
        $config->create(self::target(), WebUser::none());
        self::assertTrue(InstallOwner::knowsDatabasePassword($config, self::target()->pass));
        self::assertFalse(InstallOwner::knowsDatabasePassword($config, 'other'));
        self::assertTrue(unlink($config->path));
        $config->create(self::target(''), WebUser::none());
        self::assertFalse(InstallOwner::knowsDatabasePassword($config, ''), 'an empty password is known to everyone');
    }

    /** @dataProvider wizardSettings */
    public function testTheWizardAsksForItsCodeUnlessThisServersOwnDatabaseTakesAPassword(
        string $host,
        string $pass,
        bool $needed
    ): void {
        self::assertSame($needed, SetupCode::neededFor(new DatabaseTarget($host, 'track', 'tracker', $pass)));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function wizardSettings(): iterable
    {
        foreach (
            ['localhost', 'LocalHost', 'localhost:3307', '127.0.0.1', '127.0.0.1:3306', '127.1.2.3', '::1', '[::1]', '[::1]:3306'] as $host
        ) {
            yield "{$host}, a password" => [$host, 'x', false];
            yield "{$host}, none" => [$host, '', true];
        }
        foreach (
            ['db.example', '203.0.113.9', '10.0.0.1', '0.0.0.0', 'db', 'localhost.example', '127.0.0.1.example', '127.0.0.1@example',
                'p:localhost', "localhost\n", ' localhost', 'localhost:x', 'localhost:3306:x', '[::1', '::2', ''] as $host
        ) {
            yield json_encode($host) . ', a password' => [$host, 'x', true];
        }
    }

    public function testTheSetUpCodeIsTheOneInTheFileAndIsKeptUntilItIsUsed(): void
    {
        $code = new SetupCode($this->root);
        $file = $this->root . '/' . SetupCode::FILE;
        self::assertFalse($code->accepts(''), 'no file, no code');
        self::assertTrue($code->isReady());
        $content = (string) file_get_contents($file);
        self::assertSame(1, preg_match('/code: ([A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4})\n/', $content, $found), $content);
        self::assertTrue($code->isReady());
        self::assertSame($content, file_get_contents($file), 'the one the owner is reading is not replaced');
        self::assertSame(0644, fileperms($file) & 0777);
        self::assertSame([], array_values(array_filter(
            scandir($this->root) ?: [],
            static fn (string $name): bool => str_starts_with($name, SetupCode::FILE . '.')
        )), 'nothing is left beside it');

        self::assertTrue($code->accepts($found[1]));
        self::assertTrue($code->accepts(' ' . strtolower(str_replace('-', ' ', $found[1]))));
        foreach (['', '-', substr($found[1], 0, -1), $found[1] . 'A', 'AAAA-AAAA-AAAA', $content] as $typed) {
            self::assertFalse($code->accepts($typed), $typed);
        }
        $code->discard();
        self::assertFileDoesNotExist($file);
        self::assertFalse($code->accepts($found[1]));
        self::assertTrue($code->isReady());
        self::assertNotSame($content, file_get_contents($file));
    }

    public function testAFileWithoutACodeIsReplacedAndAcceptsNothing(): void
    {
        $code = new SetupCode($this->root);
        foreach (['', '<?php', "// Prosper202 set-up code: \n", "// Prosper202 set-up code: AAAA-AAAA\n"] as $content) {
            file_put_contents($this->root . '/' . SetupCode::FILE, $content);
            self::assertFalse($code->accepts(''), $content);
            self::assertFalse($code->accepts('AAAA-AAAA'), $content);
            self::assertTrue($code->isReady(), $content);
            self::assertNotSame($content, file_get_contents($this->root . '/' . SetupCode::FILE));
        }
    }

    public function testTheSetUpCodeFileServedAsAPageAnswersNothing(): void
    {
        self::assertTrue((new SetupCode($this->root))->isReady());
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->root . '/' . SetupCode::FILE), $said, $status);
        self::assertSame([0, []], [$status, $said]);
    }

    public function testACodeThatCannotBeWrittenIsNotReady(): void
    {
        self::assertFalse((new SetupCode($this->root . '/not-there'))->isReady());
    }

    public function testOnlyTheMarkThatRanIsSeen(): void
    {
        $mark = str_repeat('ab', 16);
        CronSighting::record($this->root, $mark, self::NOW);
        self::assertSame(self::NOW, CronSighting::lastRun($this->root, $mark));
        self::assertNull(CronSighting::lastRun($this->root, str_repeat('cd', 16)));

        CronSighting::record($this->root, "../{$mark}", self::NOW + 1);
        CronSighting::record($this->root, false, self::NOW + 1);
        self::assertSame(self::NOW, CronSighting::lastRun($this->root, $mark), 'what is not a mark is not written');
    }

    /** A crontab whose table is a file. */
    private function crontab(string $extra = ''): string
    {
        $path = $this->root . '/crontab';
        file_put_contents($path, "#!/bin/bash\nT=" . escapeshellarg($this->root . '/table') . "\n{$extra}\n"
            . 'case $1 in -l) [ -f "$T" ] && cat "$T" || { echo "no crontab for x" >&2; exit 1; };; '
            . '-) cat > "$T";; esac');
        chmod($path, 0755);

        return $path;
    }

    public function testTheCronLineIsAddedOnceAndTheOtherLinesStay(): void
    {
        $schedule = new CronSchedule($this->root, WebUser::none(), '/usr/bin/php', $this->crontab());
        self::assertNull($schedule->installedMark());
        file_put_contents($this->root . '/table', "# mine\n5 5 * * * /bin/true % x\n");

        $first = $schedule->install();
        $again = $schedule->install();

        self::assertTrue($first['added']);
        self::assertSame(['added' => false, 'mark' => $first['mark']], $again);
        $lines = explode("\n", rtrim((string) file_get_contents($this->root . '/table'), "\n"));
        self::assertSame(['# mine', '5 5 * * * /bin/true % x'], array_slice($lines, 0, 2));
        self::assertCount(3, $lines);
        self::assertStringContainsString(
            "{$first['mark']} /usr/bin/php {$this->root}/202-cronjobs/index.php >",
            $lines[2]
        );

        $other = new CronSchedule($this->root, WebUser::none(), '/usr/bin/php8', $this->root . '/crontab');
        self::assertTrue($other->install()['added'], 'our line for another PHP is replaced');
        self::assertCount(3, explode("\n", rtrim((string) file_get_contents($this->root . '/table'), "\n")));
    }

    public function testACrontabThatCannotBeReadIsNotWritten(): void
    {
        file_put_contents($this->root . '/table', "5 5 * * * /bin/true\n");
        $broken = $this->crontab('[ "$1" = -l ] && { echo "permission denied" >&2; exit 1; }');

        $problem = self::problem(
            fn () => (new CronSchedule($this->root, WebUser::none(), '/usr/bin/php', $broken))->install()
        );

        self::assertStringContainsString('was not changed', $problem->getMessage());
        self::assertSame("5 5 * * * /bin/true\n", file_get_contents($this->root . '/table'));
    }

    public function testAPathAShellWouldReadIsNotScheduled(): void
    {
        foreach (['/srv/a b', '/srv/a;id', '/srv/$(id)', '/srv/50%', "/srv/a\n"] as $path) {
            self::assertStringContainsString(
                'crontab line',
                self::problem(fn () => new CronSchedule($path, WebUser::none(), '/usr/bin/php'))->getMessage()
            );
        }
    }

    public function testACronLineThatWasNotSeenIsNotReportedAsRun(): void
    {
        $schedule = new CronSchedule($this->root, WebUser::none(), '/usr/bin/php', $this->crontab());
        $mark = $schedule->install()['mark'];
        self::assertFalse($schedule->waitUntilRun($mark, self::NOW, 0));
        CronSighting::record($this->root, $mark, self::NOW - 1);
        self::assertFalse($schedule->waitUntilRun($mark, self::NOW, 0), 'an earlier run is not this one');
        CronSighting::record($this->root, $mark, self::NOW);
        self::assertTrue($schedule->waitUntilRun($mark, self::NOW, 0));
    }

    public function testAReleaseIsCheckedByItsDigestOrItsSignatureAndNeverByNeither(): void
    {
        $zip = $this->root . '/release.zip';
        file_put_contents($zip, 'the release');
        $sha256 = hash('sha256', 'the release');
        $pair = sodium_crypto_sign_keypair();
        $key = base64_encode(sodium_crypto_sign_publickey($pair));
        $good = base64_encode(sodium_crypto_sign_detached('the release', sodium_crypto_sign_secretkey($pair)));
        $bad = base64_encode(sodium_crypto_sign_detached('another', sodium_crypto_sign_secretkey($pair)));

        self::assertSame('Checked by its SHA-256', ReleaseCheck::verify($zip, $sha256, null));
        self::assertStringContainsString('signature', ReleaseCheck::verify($zip, null, $good, $key));
        self::assertStringContainsString(
            'not checked',
            self::problem(fn () => ReleaseCheck::verify($zip, null, null))->getMessage()
        );
        self::assertStringContainsString(
            'differs',
            self::problem(fn () => ReleaseCheck::verify($zip, hash('sha256', 'x'), null))->getMessage()
        );
        self::assertStringContainsString(
            '64',
            self::problem(fn () => ReleaseCheck::verify($zip, strtoupper($sha256), null))->getMessage()
        );
        self::assertStringContainsString(
            'not signed',
            self::problem(fn () => ReleaseCheck::verify($zip, $sha256, $bad, $key))->getMessage()
        );
        self::assertStringContainsString(
            'no release signing key',
            self::problem(fn () => ReleaseCheck::verify($zip, $sha256, $good))->getMessage(),
            'the key is a placeholder'
        );
    }
}
