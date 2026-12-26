<?php

declare(strict_types=1);

namespace Tests\Connect;

use Api\V3\Exception\ConflictException;
use Api\V3\Support\AiConnect;
use Api\V3\Support\AppSignIn;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Prosper202\User\ApiKeyStore;
use Tests\Support\FakeMysqliConnection;
use Tests\Support\ScratchDir;

/**
 * An app's sign-in where no server is needed: what a link may say, and what
 * the exchange does with an approval it must not act on. The sign-in itself
 * is AppSignInServedIntegrationTest's.
 */
final class AppSignInTest extends TestCase
{
    private const VERIFIER = 'vvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvv';
    private const REQUEST = [
        'redirect_uri' => 'http://[::1]:49152/callback',
        'state' => 'ssssssssssssssssssssss',
        'code_challenge_method' => 'S256',
        'client_name' => 'Prosper202 Desktop',
        'device_name' => 'Test computer',
        'install' => 'https://track.example/p202/',
    ];

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/p202-app-sign-in-unit-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->dir, 0700));
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->dir);
    }

    private static function challenge(): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '=');
    }

    private static function db(bool $device = true): FakeMysqliConnection
    {
        $db = new FakeMysqliConnection();
        foreach (['key_hash' => true, 'scope' => true, 'label' => true, 'device_name' => $device] as $column => $there) {
            $db->whenQueryContainsReturnRows("SHOW COLUMNS FROM 202_api_keys LIKE '$column'", $there ? [['Field' => $column]] : []);
        }

        return $db;
    }

    /** @return array{code: string, code_verifier: string, redirect_uri: string} */
    private static function payload(string $code): array
    {
        return ['code' => $code, 'code_verifier' => self::VERIFIER, 'redirect_uri' => self::REQUEST['redirect_uri']];
    }

    public function testOnlyTheTwoLoopbackAddressesAtAnyPortAreAcceptedAsACallback(): void
    {
        foreach (['127.0.0.1', '[::1]'] as $host) {
            foreach ([1, 80, 49152, 65535] as $port) {
                self::assertTrue(AppSignIn::isLoopbackCallback("http://$host:$port/callback"));
            }
            foreach (['', ':', ':0', ':080', ':65536', ':99999', ':123456', ':8o'] as $port) {
                self::assertFalse(AppSignIn::isLoopbackCallback("http://$host$port/callback"), $port);
            }
        }
        foreach (['[::]', '[0:0:0:0:0:0:0:1]', '0.0.0.0', '127.1', '0x7f.0.0.1', '127.0.0.1.', '127x0x0x1'] as $host) {
            self::assertFalse(AppSignIn::isLoopbackCallback("http://$host:49152/callback"), $host);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function notTheHostedCallback(): iterable
    {
        yield 'http' => ['http://app.prosper202.com/callback'];
        yield 'the name on tracking202.com' => ['https://app.tracking202.com/callback'];
        yield 'upper-case scheme' => ['HTTPS://app.prosper202.com/callback'];
        yield 'upper-case host' => ['https://App.prosper202.com/callback'];
        yield 'upper-case path' => ['https://app.prosper202.com/Callback'];
        yield 'a trailing slash' => ['https://app.prosper202.com/callback/'];
        yield 'its own port' => ['https://app.prosper202.com:443/callback'];
        yield 'another port' => ['https://app.prosper202.com:8443/callback'];
        yield 'a trailing dot' => ['https://app.prosper202.com./callback'];
        yield 'a query' => ['https://app.prosper202.com/callback?next=https://evil.example'];
        yield 'an empty query' => ['https://app.prosper202.com/callback?'];
        yield 'a fragment' => ['https://app.prosper202.com/callback#x'];
        yield 'a longer path' => ['https://app.prosper202.com/callback/../x'];
        yield 'a longer name' => ['https://app.prosper202.com/callbacks'];
        yield 'an encoded path' => ['https://app.prosper202.com/%63allback'];
        yield 'no path' => ['https://app.prosper202.com'];
        yield 'another path' => ['https://app.prosper202.com/'];
        yield 'a double slash' => ['https://app.prosper202.com//callback'];
        yield 'a backslash' => ['https:\\\\app.prosper202.com\\callback'];
        yield 'credentials' => ['https://user@app.prosper202.com/callback'];
        yield 'credentials before another host' => ['https://app.prosper202.com@evil.example/callback'];
        yield 'as a name\'s start' => ['https://app.prosper202.com.evil.example/callback'];
        yield 'as a name\'s end' => ['https://evil-app.prosper202.com/callback'];
        yield 'a host under it' => ['https://x.app.prosper202.com/callback'];
        yield 'the host above it' => ['https://prosper202.com/callback'];
        yield 'the MCP server' => ['https://mcp.tracking202.com/callback'];
        yield 'a dot that is any character' => ['https://app-prosper202.com/callback'];
        yield 'a letter that looks the same' => ["https://\u{0430}pp.prosper202.com/callback"];
        yield 'a space before' => [' https://app.prosper202.com/callback'];
        yield 'a line break after' => ["https://app.prosper202.com/callback\n"];
        yield 'a header after' => ["https://app.prosper202.com/callback\r\nSet-Cookie: a=b"];
        yield 'a zero byte after' => ["https://app.prosper202.com/callback\0"];
        yield 'on loopback' => ['https://127.0.0.1:49152/callback'];
    }

    /** @dataProvider notTheHostedCallback */
    public function testTheOneWebCallbackIsComparedWhole(string $redirect): void
    {
        self::assertTrue(AppSignIn::isHostedCallback('https://app.prosper202.com/callback'));
        self::assertFalse(AppSignIn::isHostedCallback($redirect));
        $read = AppSignIn::readRequest(['redirect_uri' => $redirect] + self::hostedRequest());
        self::assertIsString($read);
        self::assertStringStartsWith('This link would send the sign-in somewhere other than an app on this computer', $read);
        [$status, $body] = AppSignIn::exchange(self::db(), new ServerStateStore($this->dir), ['redirect_uri' => $redirect] + self::payload(str_repeat('c', 43)));
        self::assertSame([400, 'invalid_request'], [$status, $body['code']]);
    }

    /** @return array<string, string> a sign-in to the app Tracking202 hosts */
    private static function hostedRequest(): array
    {
        return ['redirect_uri' => 'https://app.prosper202.com/callback'] + self::REQUEST + ['code_challenge' => self::challenge()];
    }

    public function testTheHostedAppSignsInOnlyToAnHttpsAddressAndALoopbackAppToEither(): void
    {
        $https = self::hostedRequest();
        $http = ['install' => 'http://track.example/p202/'] + $https;
        $read = AppSignIn::readRequest($https);
        self::assertIsArray($read);
        self::assertSame('https://app.prosper202.com/callback', $read['redirect_uri']);
        $refused = AppSignIn::readRequest($http);
        self::assertIsString($refused);
        self::assertStringStartsWith('This link is for http://track.example/p202/, and the app Tracking202 hosts', $refused);
        foreach (['http://127.0.0.1:49152/callback', 'http://[::1]:49152/callback'] as $loopback) {
            self::assertIsArray(AppSignIn::readRequest(['redirect_uri' => $loopback] + $http), $loopback);
            self::assertIsArray(AppSignIn::readRequest(['redirect_uri' => $loopback] + $https), $loopback);
        }
        // Another spelling of http or of no scheme is no install address at all.
        foreach (['HTTPS://track.example/', 'https:/track.example/', 'track.example/', "https://track.example/\n"] as $install) {
            $refused = AppSignIn::readRequest(['install' => $install] + $https);
            self::assertIsString($refused, $install);
            self::assertStringContainsString('(install)', $refused);
        }
    }

    public function testAHostedSignInsNamesFitItsLabelWithTheHost(): void
    {
        $client = str_repeat('c', AppSignIn::CLIENT_LENGTH);
        $device = str_repeat('d', AppSignIn::HOSTED_DEVICE_LENGTH);
        $label = AppSignIn::label($client, $device, AppSignIn::HOSTED_CALLBACK);
        self::assertSame("$client on $device via app.prosper202.com", $label);
        self::assertLessThanOrEqual(ApiKeyStore::LABEL_LENGTH, strlen($label));

        $longest = ['client_name' => $client, 'device_name' => $device] + self::hostedRequest();
        self::assertIsArray(AppSignIn::readRequest($longest));
        $refused = AppSignIn::readRequest(['device_name' => $device . 'd'] + $longest);
        self::assertIsString($refused);
        self::assertStringContainsString('in up to 40 characters (device_name)', $refused);
        self::assertIsArray(
            AppSignIn::readRequest(['device_name' => $device . 'd', 'redirect_uri' => self::REQUEST['redirect_uri']] + $longest),
            'a device beside a loopback app keeps its 64'
        );
    }

    public function testALinkIsReadWholeAndSaysNothingAboutAccess(): void
    {
        $read = AppSignIn::readRequest(self::REQUEST + ['code_challenge' => self::challenge(), 'access' => 'full', 'scope' => '*']);
        self::assertIsArray($read);
        self::assertSame(
            ['redirect_uri', 'state', 'code_challenge', 'client_name', 'device_name', 'install'],
            array_keys($read)
        );
        self::assertSame('http://[::1]:49152/callback', $read['redirect_uri']);
    }

    /** The page posts back what it showed: read again, it is the same request. */
    public function testReadingWhatWasShownChangesNothing(): void
    {
        $first = AppSignIn::readRequest(['device_name' => " Mac\u{202E}\n"] + self::REQUEST + ['code_challenge' => self::challenge()]);
        self::assertIsArray($first);
        self::assertSame('Mac[U+202E][U+000A]', $first['device_name']);
        self::assertSame($first, AppSignIn::readRequest($first + ['code_challenge_method' => 'S256']));
    }

    public function testTheLongestNamesMakeALabelThatFitsItsColumn(): void
    {
        $label = AppSignIn::label(str_repeat('c', AppSignIn::CLIENT_LENGTH), str_repeat('d', ApiKeyStore::DEVICE_LENGTH), self::REQUEST['redirect_uri']);
        self::assertSame(ApiKeyStore::LABEL_LENGTH, strlen($label));
        self::assertFalse(AiConnect::isConnectionLabel($label));
    }

    public function testAnApprovalNamesOneOfTheTwoAccesses(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AppSignIn::approve(new ServerStateStore($this->dir), 7, 0, 'write', self::REQUEST + ['code_challenge' => self::challenge()]);
    }

    public function testAnApprovalStoredWithAnotherAccessMakesNoKey(): void
    {
        $store = new ServerStateStore($this->dir);
        $code = str_repeat('c', 43);
        $store->issueConnectCode(AppSignIn::codeHash($code), [
            'user_id' => 7, 'generation' => 0, 'access' => 'write', 'redirect_uri' => self::REQUEST['redirect_uri'],
            'code_challenge' => self::challenge(), 'client_name' => 'App', 'device_name' => 'Device',
        ], 60);
        $db = self::db();
        try {
            AppSignIn::exchange($db, $store, self::payload($code));
            self::fail('an access that is neither made a key');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('no known access', $e->getMessage());
        }
        self::assertSame([], $db->statementsContaining('INSERT INTO 202_api_keys'));
    }

    public function testBeforeTheUpgradeTheExchangeNamesItAndLeavesTheCodeGood(): void
    {
        $store = new ServerStateStore($this->dir);
        $code = AppSignIn::approve($store, 7, 0, 'full', self::REQUEST + ['code_challenge' => self::challenge()]);
        try {
            AppSignIn::exchange(self::db(device: false), $store, self::payload($code));
            self::fail('a device\'s key was made with nowhere to name the device');
        } catch (ConflictException $e) {
            self::assertStringContainsString('/202-config/upgrade.php', $e->getMessage());
        }
        self::assertTrue($store->hasConnectCode(AppSignIn::codeHash($code)));
    }

    public function testACodeIsNotStoredAsAnAiConnectionsIs(): void
    {
        self::assertNotSame(hash('sha256', 'x'), AppSignIn::codeHash('x'));
    }
}
