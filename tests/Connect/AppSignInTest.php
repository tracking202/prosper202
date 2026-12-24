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
        $label = AppSignIn::label(str_repeat('c', AppSignIn::CLIENT_LENGTH), str_repeat('d', ApiKeyStore::DEVICE_LENGTH));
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
