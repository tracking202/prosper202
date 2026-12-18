<?php

declare(strict_types=1);

namespace Tests\Cron;

use PHPUnit\Framework\TestCase;
use Prosper202\Cron\AutoCronAnswer;
use Prosper202\Cron\AutoCronClient;
use Prosper202\Cron\AutoCronKeyStore;
use Prosper202\Cron\AutoCronKeyUnreadable;
use Prosper202\Security\MalformedSecretKey;

/**
 * The install's half of the AutoCron deregister token (SR12): the token the
 * service issues at register is stored, sent on every later call in a header
 * (never the URL), never logged; a damaged or unreadable stored token stops a
 * deregister before anything is sent; and an answer from a service that
 * issues no token stores nothing and is read as before.
 *
 * The transport and the store are stand-ins here; the store is held against
 * a real server by MysqlAutoCronKeyStoreIntegrationTest, and the whole path
 * (Settings, the Worker, the proof callback) was run end to end.
 */
final class AutoCronClientTest extends TestCase
{
    private const URL = 'https://my.tracking202.com/api/v2/autocron/register/aHR0cHM6Ly9leGFtcGxlLmNvbS8=';
    private const SUCCESS = '{"status":"success","data":{"code":"200","message":"Success"}}';

    private string $log = '';
    private string $previousLog = '';

    protected function setUp(): void
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'autocron-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
    }

    /** No token or nonce (each 64 hex characters) reaches the log, on any path a test takes. */
    protected function assertPostConditions(): void
    {
        self::assertDoesNotMatchRegularExpression('/[0-9a-fA-F]{64}/', (string) file_get_contents($this->log));
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog);
        if (is_file($this->log)) {
            unlink($this->log);
        }
    }

    private static function hex(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** @return array{0: AutoCronClient, 1: \ArrayObject<int, array{0: string, 1: list<string>}>} */
    private static function client(?AutoCronKeyStore $keys, string|false $reply): array
    {
        /** @var \ArrayObject<int, array{0: string, 1: list<string>}> $sent */
        $sent = new \ArrayObject();
        $client = new AutoCronClient($keys, static function (string $url, array $headers) use ($sent, $reply) {
            $sent[] = [$url, $headers];

            return $reply;
        });

        return [$client, $sent];
    }

    public function testATokenInTheRegisterAnswerIsStoredAndNotLeftInTheAnswer(): void
    {
        $keys = new MemoryAutoCronKeys();
        $token = self::hex();
        [$client, $sent] = self::client($keys, substr(self::SUCCESS, 0, -1) . ',"deregister_token":"' . $token . '"}');
        $call = $client->call('register', self::URL, 1000);
        self::assertSame($token, $keys->token);
        self::assertNull($call->warning);
        self::assertNull(AutoCronAnswer::refusal($call->answer), 'the switch is on');
        self::assertIsArray($call->answer);
        self::assertArrayNotHasKey('deregister_token', $call->answer);
        self::assertCount(1, $sent);
        self::assertSame(self::URL, $sent[0][0], 'the URL carries the address only');
        self::assertStringNotContainsString($token, (string) file_get_contents($this->log));
    }

    public function testAnAnswerWithoutATokenStoresNothingAndKeepsTheOneThere(): void
    {
        $keys = new MemoryAutoCronKeys();
        [$client] = self::client($keys, self::SUCCESS);
        $call = $client->call('register', self::URL, 1000);
        self::assertNull($keys->token, 'the service before tokens: nothing stored');
        self::assertNull($call->warning);
        self::assertNull(AutoCronAnswer::refusal($call->answer));
        self::assertSame(0, $keys->stores);

        $held = self::hex();
        $keys->token = $held;
        [$client] = self::client($keys, self::SUCCESS);
        $client->call('register', self::URL, 1000);
        self::assertSame($held, $keys->token, 'a register the service answered with no new token keeps the token');
    }

    public function testEveryCallSendsANonceAndTheTokenInHeadersAndSpendsTheNonce(): void
    {
        $keys = new MemoryAutoCronKeys();
        $keys->token = self::hex();
        foreach (['register', 'deregister'] as $endpoint) {
            [$client, $sent] = self::client($keys, self::SUCCESS);
            $client->call($endpoint, self::URL, 1000);
            self::assertCount(1, $sent);
            $headers = $sent[0][1];
            self::assertContains('X-AutoCron-Token: ' . $keys->token, $headers, "$endpoint sends the token");
            self::assertSame(1, preg_match('/^X-AutoCron-Nonce: [0-9a-f]{64}$/', (string) ($headers[1] ?? '')), "$endpoint sends a nonce");
            self::assertSame($keys->lastMinted, substr((string) $headers[1], strlen('X-AutoCron-Nonce: ')));
            self::assertSame([$keys->lastMinted], $keys->spent, "$endpoint spends its nonce after the answer");
            self::assertStringNotContainsString((string) $keys->token, $sent[0][0]);
            $keys->spent = [];
        }
    }

    public function testWithoutAStoredTokenADeregisterSendsOnlyTheNonce(): void
    {
        $keys = new MemoryAutoCronKeys();
        [$client, $sent] = self::client($keys, self::SUCCESS);
        $client->call('deregister', self::URL, 1000);
        self::assertCount(1, $sent[0][1]);
        self::assertStringStartsWith('X-AutoCron-Nonce: ', $sent[0][1][0]);
    }

    public function testADamagedStoredTokenStopsADeregisterBeforeAnythingIsSent(): void
    {
        $keys = new MemoryAutoCronKeys();
        $keys->malformed = true;
        [$client, $sent] = self::client($keys, self::SUCCESS);
        try {
            $client->call('deregister', self::URL, 1000);
            self::fail('a damaged token was read as none');
        } catch (AutoCronKeyUnreadable $e) {
            self::assertSame(AutoCronClient::KEY_MALFORMED, $e->getMessage());
        }
        self::assertCount(0, $sent, 'nothing was sent');
        self::assertSame([], $keys->minted, 'no nonce was minted either');
    }

    public function testAStoredTokenThatCannotBeReadStopsADeregister(): void
    {
        $keys = new MemoryAutoCronKeys();
        $keys->readFails = true;
        [$client, $sent] = self::client($keys, self::SUCCESS);
        try {
            $client->call('deregister', self::URL, 1000);
            self::fail('a failed read was read as no token');
        } catch (AutoCronKeyUnreadable $e) {
            self::assertSame(AutoCronClient::KEY_UNREADABLE, $e->getMessage());
        }
        self::assertCount(0, $sent);

        [$client, $sent] = self::client(null, self::SUCCESS);
        $this->expectException(AutoCronKeyUnreadable::class);
        $client->call('deregister', self::URL, 1000);
    }

    public function testADamagedStoredTokenIsNotSentOnRegisterAndANewOneReplacesIt(): void
    {
        $keys = new MemoryAutoCronKeys();
        $keys->malformed = true;
        $token = self::hex();
        [$client, $sent] = self::client($keys, substr(self::SUCCESS, 0, -1) . ',"deregister_token":"' . $token . '"}');
        $call = $client->call('register', self::URL, 1000);
        self::assertCount(1, $sent);
        self::assertSame([], array_values(array_filter($sent[0][1], static fn (string $h): bool => str_starts_with($h, 'X-AutoCron-Token'))));
        self::assertStringStartsWith('X-AutoCron-Nonce: ', $sent[0][1][0], 'it asks for the proof instead');
        self::assertSame($token, $keys->token);
        self::assertNull($call->warning);
    }

    public function testAMalformedTokenInTheAnswerIsNotStoredAndIsSaid(): void
    {
        foreach (['ABC', strtoupper(self::hex()), self::hex() . '0', 12, null, ['x']] as $bad) {
            $keys = new MemoryAutoCronKeys();
            $held = self::hex();
            $keys->token = $held;
            $reply = json_encode(['status' => 'success', 'data' => ['code' => '200'], 'deregister_token' => $bad]);
            self::assertIsString($reply);
            [$client] = self::client($keys, $reply);
            $call = $client->call('register', self::URL, 1000);
            self::assertSame($held, $keys->token, 'nothing replaced the token: ' . json_encode($bad));
            self::assertSame(AutoCronClient::TOKEN_UNREADABLE, $call->warning);
            self::assertNull(AutoCronAnswer::refusal($call->answer), 'the switch itself is on');
        }
    }

    public function testATokenThatCannotBeStoredLeavesTheSwitchOnAndSaysSo(): void
    {
        $keys = new MemoryAutoCronKeys();
        $keys->storeFails = true;
        $token = self::hex();
        [$client] = self::client($keys, substr(self::SUCCESS, 0, -1) . ',"deregister_token":"' . $token . '"}');
        $call = $client->call('register', self::URL, 1000);
        self::assertNull(AutoCronAnswer::refusal($call->answer), 'the register landed (CLAUDE.md #13)');
        self::assertSame(AutoCronClient::TOKEN_NOT_KEPT, $call->warning);
        self::assertStringNotContainsString($token, (string) file_get_contents($this->log));
    }

    public function testARefusedDeregisterIsTheServicesAnswerAndChangesNothingStored(): void
    {
        $keys = new MemoryAutoCronKeys();
        $held = self::hex();
        $keys->token = $held;
        [$client] = self::client($keys, '{"status":"fail","data":{"code":"403","message":"Deregister Token Required"}}');
        $call = $client->call('deregister', self::URL, 1000);
        self::assertSame(AutoCronAnswer::TOKEN_REFUSED, AutoCronAnswer::refusal($call->answer));
        self::assertSame($held, $keys->token);
    }

    public function testATokenInADeregisterAnswerIsNotStored(): void
    {
        $keys = new MemoryAutoCronKeys();
        [$client] = self::client($keys, substr(self::SUCCESS, 0, -1) . ',"deregister_token":"' . self::hex() . '"}');
        $client->call('deregister', self::URL, 1000);
        self::assertNull($keys->token);
    }

    public function testAnUnreachableServiceIsSaidAsBefore(): void
    {
        foreach ([false, '', 'not json', '<html>'] as $reply) {
            [$client] = self::client(new MemoryAutoCronKeys(), $reply);
            self::assertSame(AutoCronAnswer::UNREACHABLE, AutoCronAnswer::refusal($client->call('register', self::URL, 1000)->answer));
        }
    }

    public function testWithoutAKeyStoreARegisterStillGoesAsBefore(): void
    {
        [$client, $sent] = self::client(null, self::SUCCESS);
        $call = $client->call('register', self::URL, 1000);
        self::assertSame([], $sent[0][1], 'no token, no nonce: the request old releases sent');
        self::assertNull(AutoCronAnswer::refusal($call->answer));
    }

    public function testWithoutAKeyStoreAnIssuedTokenIsSaidNotKeptAndADeregisterIsNotSent(): void
    {
        $token = self::hex();
        [$client] = self::client(null, substr(self::SUCCESS, 0, -1) . ',"deregister_token":"' . $token . '"}');
        $call = $client->call('register', self::URL, 1000);
        self::assertSame(AutoCronClient::TOKEN_NOT_KEPT, $call->warning);
        self::assertStringNotContainsString($token, (string) file_get_contents($this->log));

        [$client, $sent] = self::client(null, self::SUCCESS);
        try {
            $client->call('deregister', self::URL, 1000);
            self::fail('a deregister with no store for its token was sent');
        } catch (AutoCronKeyUnreadable $e) {
            self::assertSame(AutoCronClient::KEY_UNREADABLE, $e->getMessage());
        }
        self::assertCount(0, $sent);
    }

    public function testANonceThatCannotBeMintedSendsTheCallWithoutOne(): void
    {
        $keys = new MemoryAutoCronKeys();
        $keys->token = self::hex();
        $keys->mintFails = true;
        [$client, $sent] = self::client($keys, self::SUCCESS);
        $client->call('deregister', self::URL, 1000);
        self::assertSame(['X-AutoCron-Token: ' . $keys->token], $sent[0][1]);
    }

    public function testOnlyRegisterAndDeregisterAreAsked(): void
    {
        [$client, $sent] = self::client(new MemoryAutoCronKeys(), self::SUCCESS);
        $this->expectException(\InvalidArgumentException::class);
        try {
            $client->call('status', self::URL, 1000);
        } finally {
            self::assertCount(0, $sent);
        }
    }
}

/** An AutoCronKeyStore in memory, with switches for each failure. */
final class MemoryAutoCronKeys implements AutoCronKeyStore
{
    public ?string $token = null;
    public bool $malformed = false;
    public bool $readFails = false;
    public bool $storeFails = false;
    public bool $mintFails = false;
    public int $stores = 0;
    /** @var list<string> */
    public array $minted = [];
    public ?string $lastMinted = null;
    /** @var list<string> */
    public array $spent = [];

    public function token(): ?string
    {
        if ($this->readFails) {
            throw new \RuntimeException('read failed (test)');
        }
        if ($this->malformed) {
            throw new MalformedSecretKey('malformed (test)');
        }

        return $this->token;
    }

    public function storeToken(string $token): void
    {
        if ($this->storeFails) {
            throw new \RuntimeException('store failed (test)');
        }
        $this->stores++;
        $this->malformed = false;
        $this->token = $token;
    }

    public function mintNonce(int $now): string
    {
        if ($this->mintFails) {
            throw new \RuntimeException('mint failed (test)');
        }
        $this->lastMinted = bin2hex(random_bytes(32));
        $this->minted[] = $this->lastMinted;

        return $this->lastMinted;
    }

    public function liveNonce(int $now): ?string
    {
        return $this->lastMinted;
    }

    public function spendNonce(string $nonce): void
    {
        $this->spent[] = $nonce;
    }
}
