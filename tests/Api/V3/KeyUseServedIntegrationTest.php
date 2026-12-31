<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\User\ApiKeyActivity;
use Prosper202\User\ApiKeyStore;
use Tests\Report\ScratchReportDatabase;
use Tests\Support\ServedInstall;

/**
 * What API v3 records of a key's request (Api\V3\Support\KeyUse) when the
 * request does not simply end well: the client leaves, the write lands and
 * the answer fails, PHP dies, another request holds the row.
 *
 * The ad campaign controller is stood in for by one whose pause ends in the
 * way its campaign id names.
 *
 * @group integration
 */
final class KeyUseServedIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use ServedInstall;

    private const USER = 3975;

    private const STAND_IN = <<<'PHP'
        <?php
        namespace {
            define('P202_EGRESS_PROXY', 'none: a test server sends nothing out');
            if (isset($_SERVER['HTTP_X_STAND_IN_FPM'])) {
                function fastcgi_finish_request(): bool { error_log('ANSWER FINISHED'); return true; }
            }
        }
        namespace Api\V3\Controllers {
            final class AdCampaignsController
            {
                public function __construct(private \mysqli $db, private int $userId) {}

                public function setStatus(int $connectionId, string $level, string $how): array
                {
                    switch ($how) {
                        case 'unconfirmed':
                            throw \Api\V3\Exception\UpstreamUnavailableException::forAdPlatform(
                                new \Prosper202\AdPlatforms\AdPlatformUnavailable('unconfirmed', 'The pause may have been made.'), 'openai');
                        case 'committed':
                            throw new \Api\V3\Exception\WriteCommittedException('campaign');
                        case 'refused':
                            throw new \Api\V3\Exception\ConflictException('Not now.');
                        case 'dies':
                            $this->db->begin_transaction();
                            $this->db->query("INSERT INTO 202_aff_networks SET user_id = {$this->userId}, aff_network_name = 'Half made', aff_network_time = 0");
                            str_repeat('x', 512 * 1024 * 1024);
                        case 'streams':
                            $handle = fopen('php://temp', 'w+');
                            fwrite($handle, 'x');
                            error_log('ABORT IGNORED BEFORE: ' . ignore_user_abort());
                            register_shutdown_function(static fn () => error_log('ABORT IGNORED AFTER: ' . ignore_user_abort()));
                            return ['_stream' => ['handle' => $handle, 'filename' => 'x.csv']];
                    }
                    throw new \LogicException($how);
                }
            }
        }
        PHP;

    public static function setUpBeforeClass(): void
    {
        if (self::serve()) {
            // Before the server's first request, so it has compiled nothing yet.
            self::assertNotFalse(file_put_contents(self::$dir . '/offline.php', self::STAND_IN));
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServing();
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireServed();
        self::cleanUp();
        self::served(self::USER, 2);
    }

    private static function cleanUp(): void
    {
        foreach (['202_aff_networks', '202_api_key_activity', '202_api_key_revocations'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::forget(self::USER);
    }

    /** @return array<string, list<string>> area => kinds */
    private static function recorded(string $key): array
    {
        return array_map('array_keys', ApiKeyActivity::ofUser(new Connection(self::requireScratch()), self::USER)[ApiKeyStore::hash($key)] ?? []);
    }

    private static function pause(string $key, string $how): array
    {
        return self::api('POST', "/ad-connections/1/campaigns/$how/pause", $key, []);
    }

    public function testAWriteWhoseClientHungUpIsRecorded(): void
    {
        $key = self::key(self::USER, '*', null);
        $rows = [];
        for ($i = 0; $i < 200; $i++) {
            $rows[] = ['aff_network_name' => "Bulk $i"];
        }
        $body = (string) json_encode(['rows' => $rows]);
        $port = (int) parse_url(self::$base, PHP_URL_PORT);
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        self::assertTrue(socket_connect($socket, '127.0.0.1', $port));
        // A close that resets the connection, so the server's first output fails.
        socket_set_option($socket, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
        $request = "POST /api/v3/aff-networks/bulk-upsert HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nAuthorization: Bearer $key\r\nIdempotency-Key: gone\r\n"
            . 'Content-Type: application/json' . "\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
        self::assertSame(strlen($request), socket_write($socket, $request));
        usleep(100000);
        socket_close($socket);

        // The server takes one request at a time: this one is answered after that one ended.
        self::assertSame(200, self::api('GET', '/me', $key)[0]);
        self::assertSame(200, (int) self::requireScratch()->query('SELECT COUNT(*) FROM 202_aff_networks WHERE user_id = ' . self::USER)->fetch_row()[0], self::serverLog());
        self::assertSame(['aff-networks' => ['write']], self::recorded($key), self::serverLog());
    }

    public function testAWriteThatMayStandIsRecordedAndARefusedOneIsNot(): void
    {
        foreach (['unconfirmed' => 502, 'committed' => 500] as $how => $answered) {
            $key = self::key(self::USER, '*', null);
            [$status, , $raw] = self::pause($key, $how);
            self::assertSame($answered, $status, $raw);
            self::assertSame(['ad-connections' => ['write']], self::recorded($key), $how);
        }
        $key = self::key(self::USER, '*', null);
        self::assertSame(409, self::pause($key, 'refused')[0]);
        self::assertSame([], self::recorded($key));
    }

    public function testARequestThatDiedIsRecordedAndItsOpenTransactionIsNotKept(): void
    {
        $key = self::key(self::USER, '*', null);
        [$status] = self::pause($key, 'dies');
        self::assertSame(500, $status);
        self::assertStringContainsString('Allowed memory size', self::serverLog());
        self::assertSame(['ad-connections' => ['write']], self::recorded($key), self::serverLog());
        self::assertSame([], self::requireScratch()->query('SELECT 1 FROM 202_aff_networks WHERE user_id = ' . self::USER)->fetch_all());
    }

    /** A stream whose client left stops at its next output, unless the request ignores that: only noting the use does. */
    public function testAStreamStillStopsWhenItsClientLeaves(): void
    {
        $key = self::key(self::USER, '*', null);
        self::assertSame(200, self::pause($key, 'streams')[0], self::serverLog());
        // A file's length is sent, so the client has it before the use is noted.
        self::assertSame(200, self::api('GET', '/me', $key)[0]);
        self::assertSame(['ad-connections' => ['write']], self::recorded($key));
        self::assertStringContainsString('ABORT IGNORED BEFORE: 0', self::serverLog());
        self::assertStringContainsString('ABORT IGNORED AFTER: 1', self::serverLog());
    }

    public function testARepeatedRequestIsNoChangeOfTheKeyThatRepeatsIt(): void
    {
        $first = self::key(self::USER, '*', null);
        $again = self::key(self::USER, '*', null);
        foreach ([['/aff-networks', '{"aff_network_name":"Once"}'], ['/aff-networks/bulk-upsert', '{"rows":[{"aff_network_name":"Once more"}]}']] as $i => [$path, $body]) {
            $send = static fn (string $key): array => self::call('POST', '/api/v3' . $path, '', ['Authorization: Bearer ' . $key, "Idempotency-Key: again-$i"], $body);
            self::assertContains($send($first)[0], [200, 201]);
            [$status, $answer, $raw] = $send($again);
            self::assertContains($status, [200, 201], $raw);
            self::assertTrue($answer['idempotent_replay'] ?? null, $raw);
        }
        self::assertSame(['aff-networks' => ['write']], self::recorded($first));
        self::assertSame([], self::recorded($again));
    }

    /** The answer has left before the row is written, and a held row costs a second at most. */
    public function testALockedRowDoesNotHoldTheAnswer(): void
    {
        $key = self::key(self::USER, '*', null);
        self::assertSame(200, self::api('GET', '/campaigns', $key)[0]);
        self::q('UPDATE 202_api_key_activity SET last_at = 5 WHERE user_id = ' . self::USER);
        $db = self::requireScratch();
        $db->begin_transaction();
        self::q('UPDATE 202_api_key_activity SET first_at = 5 WHERE user_id = ' . self::USER);
        try {
            $port = (int) parse_url(self::$base, PHP_URL_PORT);
            $socket = fsockopen('127.0.0.1', $port);
            stream_set_timeout($socket, 20);
            $asked = microtime(true);
            fwrite($socket, "GET /api/v3/campaigns HTTP/1.0\r\nHost: 127.0.0.1:$port\r\nAuthorization: Bearer $key\r\n\r\n");
            $answer = '';
            while (!str_contains($answer, '"data"') && !feof($socket)) {
                $answer .= (string) fread($socket, 8192);
            }
            $answered = microtime(true);
            while (!feof($socket)) {
                fread($socket, 8192);
            }
            $closed = microtime(true);
            fclose($socket);
            [$status] = self::call('GET', '/api/v3/campaigns', '', ['Authorization: Bearer ' . $key, 'X-Stand-In-Fpm: 1']);
        } finally {
            $db->rollback();
        }
        self::assertStringStartsWith('HTTP/1.0 200', $answer, self::serverLog());
        self::assertGreaterThan(0.9, $closed - $answered, 'the answer is there while the row is waited for');
        self::assertLessThan(8, $closed - $asked);
        self::assertSame(200, $status);
        $log = self::serverLog();
        self::assertStringContainsString('an API key\'s use of campaigns was not recorded: ', $log);
        self::assertMatchesRegularExpression('/ANSWER FINISHED(?!.*ANSWER FINISHED).*was not recorded: /s', $log, 'where PHP can end the answer first, it does');
        self::assertStringNotContainsString($key, $log);
    }

    public function testTheShortWaitIsPutBackAndAClockSetBackStopsNothing(): void
    {
        $db = self::requireScratch();
        $key = self::key(self::USER, '*', null);
        self::q('SET SESSION innodb_lock_wait_timeout = 37');
        $now = time();
        ApiKeyActivity::note($db, self::USER, $key, 'reports', 'read', $now + 86400);
        ApiKeyActivity::note($db, self::USER, $key, 'reports', 'read', $now);
        self::assertSame('37', (string) $db->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetch_row()[0]);
        self::assertSame(
            ['first_at' => $now, 'last_at' => $now],
            ApiKeyActivity::ofUser(new Connection($db), self::USER)[ApiKeyStore::hash($key)]['reports']['read']
        );
    }
}
