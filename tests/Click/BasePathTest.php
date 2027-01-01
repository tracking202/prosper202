<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\TrackingBaseUrl;
use Tests\Support\OfflineRun;
use Tests\Support\ScratchDir;

/** Path mode: the install served under a configured path of the brand's own domain. */
final class BasePathTest extends TestCase
{
    private const HOST = 'brand.example.test';

    private string $dir = '';

    protected function setUp(): void
    {
        ini_set('error_log', '/dev/null');
        self::assertFileDoesNotExist(self::root() . '/202-config/' . TrackingBaseUrl::PATH_FILE, 'this checkout has a base path of its own');
    }

    protected function tearDown(): void
    {
        putenv(TrackingBaseUrl::PATH_ENV);
        ScratchDir::remove($this->dir);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return array<string, string> */
    private static function server(string $uri): array
    {
        return ['HTTP_HOST' => self::HOST, 'SERVER_NAME' => 'origin.internal', 'SERVER_PORT' => '80',
            'DOCUMENT_ROOT' => self::root(), 'REQUEST_URI' => $uri];
    }

    public function testAPathIsWrittenOneWay(): void
    {
        foreach (['t', '/t', 't/', '/t/', ' /t/ '] as $written) {
            self::assertSame('/t/', TrackingBaseUrl::parsePath($written));
        }
        self::assertSame('/go/ads/', TrackingBaseUrl::parsePath('go/ads'));
        self::assertSame('/', TrackingBaseUrl::parsePath('/'));
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        foreach (
            ['/t//x/', '/../t/', '/.t/', '/t x/', '/t?x', '/t#x', '/t;Domain=x/', "/t\r\nX: y/", '/%74/', '/t"/', 'https://x/t/',
            '/api/', '/tracking202/', '/202-config/', '/index.php/', '/' . str_repeat('a', 201) . '/'] as $path
        ) {
            yield substr((string) json_encode($path), 0, 40) => [$path];
        }
    }

    /** @dataProvider refused */
    public function testAPathThatIsNoneIsRefusedAndNeverUsed(string $path): void
    {
        putenv(TrackingBaseUrl::PATH_ENV . '=' . $path);
        self::assertNull(TrackingBaseUrl::configuredPath());
        self::assertStringContainsString(TrackingBaseUrl::PATH_ENV, (string) TrackingBaseUrl::pathProblem());
        self::assertSame('http://' . self::HOST . '/', TrackingBaseUrl::forRequest(self::server('/')));

        $this->expectException(\InvalidArgumentException::class);
        TrackingBaseUrl::parsePath($path);
    }

    /** With none configured every URL is what it was. */
    public function testAnInstallAtTheRootIsUnchanged(): void
    {
        $origin = 'http://' . self::HOST;
        foreach ([null, '', '/'] as $setting) {
            putenv($setting === null ? TrackingBaseUrl::PATH_ENV : TrackingBaseUrl::PATH_ENV . '=' . $setting);
            $server = self::server('/t/api/v3/clicks?limit=1');
            self::assertSame($origin . '/', TrackingBaseUrl::forRequest($server));
            self::assertSame('https://trk.example/', TrackingBaseUrl::build('https://trk.example', $server, self::root()));
            self::assertSame($origin . '/t/api/v3/clicks?limit=1', TrackingBaseUrl::requestUrl($server));
            self::assertSame('/t/api/v3/clicks?limit=1', TrackingBaseUrl::pathInInstall($server));
            self::assertSame('/', TrackingBaseUrl::cookiePath());
            self::assertNull(TrackingBaseUrl::pathProblem());
        }
        putenv(TrackingBaseUrl::PATH_ENV);
        self::assertSame('/' . basename(self::root()) . '/', TrackingBaseUrl::installPath(['DOCUMENT_ROOT' => dirname(self::root())], self::root()));
    }

    /** @return iterable<string, array{string, string, string, string}> request target, path in the install, what the browser asked for, the listener's path */
    public static function proxies(): iterable
    {
        yield 'passed through' => ['/t/api/v3/clicks?a=1', '/api/v3/clicks?a=1', '/t/api/v3/clicks?a=1', '/t/'];
        yield 'stripped' => ['/api/v3/clicks?a=1', '/api/v3/clicks?a=1', '/t/api/v3/clicks?a=1', '/'];
        yield 'passed through, the root' => ['/t/', '/', '/t/', '/t/'];
        yield 'passed through, no slash' => ['/t?x=1', '/?x=1', '/t?x=1', '/t/'];
        yield 'stripped, the root' => ['/', '/', '/t/', '/'];
        yield 'a longer name is not the prefix' => ['/tx/y', '/tx/y', '/t/tx/y', '/'];
    }

    /** @dataProvider proxies */
    public function testBothKindsOfProxyAreRead(string $target, string $inInstall, string $browser, string $listener): void
    {
        putenv(TrackingBaseUrl::PATH_ENV . '=/t/');
        $server = self::server($target);
        self::assertSame($inInstall, TrackingBaseUrl::pathInInstall($server));
        self::assertSame($browser, TrackingBaseUrl::requestTarget($server));
        self::assertSame('http://' . self::HOST . $browser, TrackingBaseUrl::requestUrl($server));
        self::assertSame('http://' . self::HOST . '/t/', TrackingBaseUrl::forRequest($server));
        self::assertSame('https://trk.example/t/', TrackingBaseUrl::buildForResponse('https://trk.example', $server, self::root()));
        self::assertSame('/t/', TrackingBaseUrl::cookiePath());
        self::assertSame($listener, TrackingBaseUrl::listenerPath($server, self::root()));
    }

    public function testNoForwardedHeaderNamesThePath(): void
    {
        $server = self::server('/x') + ['HTTP_X_FORWARDED_PREFIX' => '/evil', 'HTTP_X_SCRIPT_NAME' => '/evil', 'HTTP_X_ORIGINAL_URL' => '/evil/x'];
        self::assertSame('http://' . self::HOST . '/', TrackingBaseUrl::forRequest($server));
        self::assertSame('/x', TrackingBaseUrl::requestTarget($server));
        putenv(TrackingBaseUrl::PATH_ENV . '=/t/');
        self::assertSame('http://' . self::HOST . '/t/', TrackingBaseUrl::forRequest($server));
    }

    public function testThePathIsKeptInAFileAndTakenBack(): void
    {
        $this->dir = sys_get_temp_dir() . '/p202-base-path-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->dir));
        self::assertTrue(TrackingBaseUrl::savePath('t', $this->dir));
        self::assertSame([TrackingBaseUrl::PATH_FILE], array_values(array_diff((array) scandir($this->dir), ['.', '..'])), 'no part file is left');
        self::assertSame('/t/', include $this->dir . '/' . TrackingBaseUrl::PATH_FILE);
        self::assertTrue(TrackingBaseUrl::forgetPath($this->dir));
        self::assertFileDoesNotExist($this->dir . '/' . TrackingBaseUrl::PATH_FILE);
        self::assertTrue(TrackingBaseUrl::forgetPath($this->dir), 'nothing to forget');
        self::assertFalse(TrackingBaseUrl::savePath('t', $this->dir . '/missing'));
    }

    /** The sign-in's cookie stays on the path; at the root it is as it was. */
    public function testTheSessionCookieIsTheInstallsOwn(): void
    {
        $code = 'require ' . var_export(self::root() . '/202-config/session-settings.php', true) . ';'
            . ' $_SERVER = []; p202_session_settings(); echo json_encode([session_name(), ini_get("session.cookie_path")]);';
        $run = static function (string $path) use ($code): string {
            $process = proc_open([PHP_BINARY, '-d', 'session.name=PHPSESSID', '-r', $code], [1 => ['pipe', 'w']], $pipes, null, [TrackingBaseUrl::PATH_ENV => $path] + OfflineRun::variables());
            self::assertIsResource($process);
            $out = (string) stream_get_contents($pipes[1]);
            self::assertSame(0, proc_close($process));

            return $out;
        };
        self::assertSame('["PHPSESSID","\/"]', $run(''));
        self::assertSame('["P202SESSID","\/t\/"]', $run('/t/'));
    }
}
