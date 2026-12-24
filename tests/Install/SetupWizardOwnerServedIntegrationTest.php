<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;
use Prosper202\Install\DatabaseLogin;
use Prosper202\Install\SetupCode;
use Prosper202\Lock\FileLock;
use Tests\Support\OfflineRun;
use Tests\Support\ScratchDir;

/**
 * A copy of the code uploaded with no 202-config.php, opened in a browser:
 * whose settings the wizard writes (Prosper202\Install\SetupCode). Through
 * the real pages of a copy of this tree, served by `php -S`.
 *
 * @group integration
 */
final class SetupWizardOwnerServedIntegrationTest extends TestCase
{
    private const COPIED = ['202-config', '202-config-sample.php', 'vendor', 'api', 'tracking202', '202-account'];
    /** TEST-NET-3: nothing answers there, so connecting takes its whole time limit. */
    private const ELSEWHERE = '203.0.113.9';

    private static string $root = '';
    private static string $port = '';
    private static string $user = '';
    private static string $pass = '';
    private static string $base = '';
    /** @var resource|null */
    private static $server = null;
    private static ?\mysqli $admin = null;

    private string $name = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        self::$pass = (string) (getenv('P202_TEST_DB_PASS') ?: '');
        if (!in_array($host, ['localhost', '127.0.0.1'], true) || self::$pass === '') {
            self::markTestSkipped('Needs a test database on this server whose user has a password (P202_TEST_DB_*).');
        }
        self::$port = (string) (getenv('P202_TEST_DB_PORT') ?: '3306');
        self::$user = (string) (getenv('P202_TEST_DB_USER') ?: 'root');
        self::$admin = DatabaseLogin::open('test', '127.0.0.1:' . self::$port, self::$user, self::$pass);

        self::$root = sys_get_temp_dir() . '/p202-wizard-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir(self::$root));
        foreach (self::COPIED as $path) {
            $from = escapeshellarg(dirname(__DIR__, 2) . '/' . $path);
            exec("cp -R {$from} " . escapeshellarg(self::$root . "/{$path}"), $out, $status);
            self::assertSame(0, $status, "copying {$path}");
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1',
                '-d', 'error_log=' . self::$root . '/server.log', '-S', $address, '-t', self::$root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            self::$root,
            getenv() + OfflineRun::variables()
        );
        self::assertIsResource($server);
        self::$server = $server;
        self::$base = "http://{$address}/202-config/";
        for ($i = 0; $i < 50 && @file_get_contents("http://{$address}/202-config-sample.php") === false; $i++) {
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        self::$admin?->close();
        self::$admin = null;
        ScratchDir::remove(self::$root);
        self::$root = '';
    }

    protected function setUp(): void
    {
        $this->name = 'p202_wizard_test_' . bin2hex(random_bytes(3));
        foreach (['202-config.php', SetupCode::FILE] as $file) {
            if (is_file(self::$root . '/' . $file)) {
                self::assertTrue(unlink(self::$root . '/' . $file));
            }
        }
    }

    protected function tearDown(): void
    {
        if (self::$admin !== null && $this->name !== '') {
            self::$admin->query("DROP DATABASE IF EXISTS `{$this->name}`");
        }
    }

    public function testThePasswordOfThisServersDatabaseNeedsNoCodeAndGivesTheInstallToWhoTypedIt(): void
    {
        $owner = $this->visitor();
        self::assertStringNotContainsString('setup_code', $this->form($owner));

        $done = $this->submit($owner, []);

        self::assertStringContainsString('Database connected', $done['body']);
        self::assertStringContainsString($this->name, (string) file_get_contents(self::$root . '/202-config.php'));
        self::assertFileDoesNotExist(self::$root . '/' . SetupCode::FILE);
        self::assertStringContainsString('name="dbname"', $this->form($owner), 'and may still change it');

        $stranger = $this->request($this->visitor(), 'setup-config.php?step=1');
        self::assertSame(302, $stranger['status']);
        self::assertStringEndsWith('/202-config/claim.php', $stranger['location']);
    }

    public function testAWrongPasswordForThisServersDatabaseWritesNothingAndCostsASecond(): void
    {
        $visitor = $this->visitor();
        $this->form($visitor);

        $before = microtime(true);
        $refused = $this->submit($visitor, ['dbpass' => 'not-it']);

        self::assertGreaterThanOrEqual(1.0, microtime(true) - $before);
        self::assertStringContainsString('Error establishing a database connection', $refused['body']);
        self::assertFileDoesNotExist(self::$root . '/202-config.php');
        self::assertFileDoesNotExist(self::$root . '/' . SetupCode::FILE);
    }

    public function testAGuessWhileAnotherIsCheckedIsNotChecked(): void
    {
        $visitor = $this->visitor();
        $this->form($visitor);
        $another = FileLock::take(self::$root . '/202-config/temp/claim.lock');
        self::assertNotNull($another);

        $refused = $this->submit($visitor, []);
        self::assertStringContainsString('Someone else is setting this up', $refused['body']);
        self::assertFileDoesNotExist(self::$root . '/202-config.php', 'the right password too');

        $another->release();
        self::assertStringContainsString('Database connected', $this->submit($visitor, [])['body']);
    }

    public function testADatabaseOnAnotherServerIsNotConnectedToWithoutTheCode(): void
    {
        $visitor = $this->visitor();
        $this->form($visitor);

        foreach ([null, '', 'AAAA-AAAA-AAAA', ['x']] as $typed) {
            $before = microtime(true);
            $asked = $this->submit(
                $visitor,
                ['dbhost' => self::ELSEWHERE, 'dbuser' => 'theirs'] + ($typed === null ? [] : ['setup_code' => $typed])
            );
            self::assertLessThan(5.0, microtime(true) - $before, 'it was connected to');
            self::assertStringContainsString('name="setup_code"', $asked['body']);
            self::assertStringContainsString('value="theirs"', $asked['body'], 'what was typed is kept');
            self::assertSame(
                is_string($typed) && $typed !== '',
                str_contains($asked['body'], 'That is not the code in the file.')
            );
            self::assertStringNotContainsString($this->code(), $asked['body']);
        }
        self::assertFileDoesNotExist(self::$root . '/202-config.php');
        $served = $this->request($visitor, '../' . SetupCode::FILE);
        self::assertSame('', $served['body'], 'the file answers nothing over the web');
    }

    public function testADatabaseWithoutAPasswordIsNotEnoughEither(): void
    {
        $visitor = $this->visitor();
        $this->form($visitor);
        $asked = $this->submit($visitor, ['dbhost' => 'localhost', 'dbpass' => '']);
        self::assertStringContainsString('name="setup_code"', $asked['body']);
        self::assertFileDoesNotExist(self::$root . '/202-config.php');
    }

    public function testTheCodeInTheFileOpensTheWizardForThatVisitorAndIsThenDeleted(): void
    {
        // 0.0.0.0 reaches this server's database and is not a name for this server.
        $elsewhere = '0.0.0.0:' . self::$port;
        $owner = $this->visitor();
        $this->form($owner);
        $this->submit($owner, ['dbhost' => $elsewhere]);
        $code = $this->code();

        $wrong = $this->submit($owner, ['dbhost' => $elsewhere, 'dbpass' => 'not-it', 'setup_code' => strtolower($code)]);
        self::assertStringContainsString('Error establishing a database connection', $wrong['body']);
        self::assertStringNotContainsString('setup_code', $this->form($owner));
        $stranger = $this->visitor();
        $this->form($stranger);
        self::assertStringContainsString(
            'name="setup_code"',
            $this->submit($stranger, ['dbhost' => $elsewhere])['body'],
            'another visitor is still asked'
        );

        $done = $this->submit($owner, ['dbhost' => $elsewhere]);
        self::assertStringContainsString('Database connected', $done['body'], 'the owner is not asked twice');
        self::assertFileExists(self::$root . '/202-config.php');
        self::assertFileDoesNotExist(self::$root . '/' . SetupCode::FILE);
        self::assertSame(302, $this->request($stranger, 'setup-config.php?step=1')['status']);
    }

    private function code(): string
    {
        $file = (string) file_get_contents(self::$root . '/' . SetupCode::FILE);
        self::assertSame(1, preg_match('/set-up code: (\S+)/', $file, $found), $file);

        return $found[1];
    }

    /** @return array{jar: string, token: string} */
    private function visitor(): array
    {
        $visitor = ['jar' => '', 'token' => ''];
        $first = $this->request($visitor, 'setup-config.php');
        self::assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID=[^;]+)/mi', $first['headers'], $cookie), $first['headers']);

        return ['jar' => $cookie[1], 'token' => ''];
    }

    /** @param array{jar: string, token: string} $visitor */
    private function form(array &$visitor): string
    {
        $page = $this->request($visitor, 'setup-config.php?step=1');
        self::assertSame(200, $page['status'], $page['body']);
        $this->follow($visitor, $page);

        return $page['body'];
    }

    /**
     * @param array{jar: string, token: string} $visitor
     * @param array<string, mixed> $changed
     * @return array{status: int, headers: string, location: string, body: string}
     */
    private function submit(array &$visitor, array $changed): array
    {
        $answer = $this->request($visitor, 'setup-config.php?step=2', $this->fields($visitor, $changed));
        $this->follow($visitor, $answer);

        return $answer;
    }

    /**
     * @param array{jar: string, token: string} $visitor
     * @param array<string, mixed> $changed
     * @return array<string, mixed>
     */
    private function fields(array &$visitor, array $changed): array
    {
        if ($visitor['token'] === '') {
            $this->form($visitor);
        }

        return $changed + [
            'token' => $visitor['token'],
            'dbname' => $this->name,
            'dbuser' => self::$user,
            'dbpass' => self::$pass,
            'dbhost' => '127.0.0.1:' . self::$port,
            'dbhostro' => '127.0.0.1:' . self::$port,
            'mchost' => '127.0.0.1',
        ];
    }

    /**
     * What a browser keeps: the session's new id and the page's token.
     *
     * @param array{jar: string, token: string} $visitor
     * @param array{headers: string, body: string} $page
     */
    private function follow(array &$visitor, array $page): void
    {
        if (preg_match_all('/^Set-Cookie: (PHPSESSID=[^;]+)/mi', $page['headers'], $cookies) > 0) {
            $visitor['jar'] = $cookies[1][count($cookies[1]) - 1];
        }
        if (preg_match('/name="token" value="([^"]+)"/', $page['body'], $token) === 1) {
            $visitor['token'] = $token[1];
        }
    }

    /**
     * @param array{jar: string, token: string} $visitor
     * @param array<string, mixed>|null $post
     * @return array{status: int, headers: string, location: string, body: string}
     */
    private function request(array $visitor, string $path, ?array $post = null): array
    {
        $request = curl_init(self::$base . $path);
        self::assertInstanceOf(\CurlHandle::class, $request);
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => ''];
        if ($visitor['jar'] !== '') {
            $options[CURLOPT_COOKIE] = $visitor['jar'];
        }
        if ($post !== null) {
            $options[CURLOPT_POSTFIELDS] = http_build_query($post);
        }
        self::assertTrue(curl_setopt_array($request, $options));
        $answer = curl_exec($request);
        self::assertIsString($answer, curl_error($request));
        $size = (int) curl_getinfo($request, CURLINFO_HEADER_SIZE);

        return [
            'status' => (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE),
            'headers' => str_replace("\r", '', substr($answer, 0, $size)),
            'location' => (string) curl_getinfo($request, CURLINFO_REDIRECT_URL),
            'body' => substr($answer, $size),
        ];
    }
}
