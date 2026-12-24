<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\ErrorCode;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Tests\Report\ScratchReportDatabase;
use Tests\Support\ScratchDir;

/**
 * A bulk-upsert sent again under its Idempotency-Key, through
 * api/v3/index.php served by `php -S`: while the first request runs, after
 * its client gave up on it, and after its process was killed between two
 * hundreds. Each row is stored once, and every retry has an answer.
 *
 * A trigger holds a row named slow-… for a second, so the first request is
 * still running when the next arrives, at a second server: `php -S` answers
 * one request at a time, and its workers outlive it.
 *
 * @group integration
 */
final class BulkUpsertRetriesServedIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 3961;
    private const PATH = '/api/v3/aff-networks/bulk-upsert';

    private static string $key = '';
    private static string $state = '';
    private static string $log = '';

    /** @var list<resource> */
    private array $servers = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        if (!is_file(dirname(__DIR__, 3) . '/202-config.php')) {
            self::$db = null; // no config for the served tree: skipped, as without a database

            return;
        }
        self::cleanUp();
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER);
        $seeder = new DataSeeder(self::requireScratch());
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
        self::q('INSERT INTO 202_user_role (user_id, role_id) VALUES (' . self::USER . ', 1)');
        self::$key = bin2hex(random_bytes(32));
        self::q('INSERT INTO 202_api_keys (user_id, api_key, created_at) VALUES (' . self::USER . ', '
            . self::str(self::$key) . ', ' . time() . ')');
        self::q("CREATE TRIGGER p202_bulk_retry_slow BEFORE INSERT ON 202_aff_networks FOR EACH ROW
            BEGIN
                IF NEW.user_id = " . self::USER . " AND NEW.aff_network_name LIKE 'slow-%' THEN
                    SET @p202_bulk_retry_slept = SLEEP(1);
                END IF;
            END");
        self::$state = sys_get_temp_dir() . '/p202-bulk-retry-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$log !== '') {
            @unlink(self::$log);
        }
        if (self::$state !== '') {
            ScratchDir::remove(self::$state);
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_aff_networks WHERE user_id = ' . self::USER);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            if (is_resource($server)) {
                proc_terminate($server);
                proc_close($server);
            }
        }
        $this->servers = [];
    }

    private static function cleanUp(): void
    {
        self::q('DROP TRIGGER IF EXISTS p202_bulk_retry_slow');
        foreach (['202_api_keys', '202_user_role', '202_users_pref', '202_aff_networks', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    public function testTheSameBatchSentTwiceAtOnceIsStoredOnce(): void
    {
        [$base, $other] = [$this->serve(), $this->serve()];
        $rows = self::rows(['slow-a', 'b', 'c']);

        $answers = self::together([self::post($base, 'at-once', $rows), self::post($other, 'at-once', $rows)]);

        usort($answers, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        self::assertSame([200, 409], array_column($answers, 0), self::shown($answers));
        self::assertSame(3, $answers[0][1]['summary']['created'] ?? null, self::shown($answers));
        self::assertSame(ErrorCode::IDEMPOTENCY_IN_FLIGHT, $answers[1][1]['code'] ?? null, self::shown($answers));
        self::assertSame(['b' => 1, 'c' => 1, 'slow-a' => 1], self::stored());

        [[$status, $again]] = self::together([self::post($base, 'at-once', $rows)]);
        self::assertSame(200, $status);
        self::assertTrue($again['idempotent_replay'] ?? null);
        self::assertSame($answers[0][1]['data'], $again['data']);
        self::assertSame(['b' => 1, 'c' => 1, 'slow-a' => 1], self::stored());
    }

    public function testTwoBatchesUnderTwoKeysAtOnceAreBothStored(): void
    {
        [$base, $other] = [$this->serve(), $this->serve()];

        $answers = self::together([
            self::post($base, 'one', self::rows(['slow-a', 'b'])),
            self::post($other, 'two', self::rows(['slow-c', 'd'])),
        ]);

        self::assertSame([200, 200], array_column($answers, 0), self::shown($answers));
        self::assertSame(['b' => 1, 'd' => 1, 'slow-a' => 1, 'slow-c' => 1], self::stored());
    }

    public function testARetryAfterTheClientGaveUpWaitsForTheFirstAndThenReplaysIt(): void
    {
        [$base, $other] = [$this->serve(), $this->serve()];
        $rows = self::rows(['a', 'slow-b', 'slow-c']);

        $gaveUp = self::post($base, 'gave-up', $rows);
        curl_setopt($gaveUp, CURLOPT_TIMEOUT_MS, 700);
        self::assertFalse(curl_exec($gaveUp));
        self::assertSame(CURLE_OPERATION_TIMEDOUT, curl_errno($gaveUp), curl_error($gaveUp));

        [[$status, $early]] = self::together([self::post($other, 'gave-up', $rows)]);
        self::assertSame(409, $status, json_encode($early) . self::serverLog());
        self::assertSame(ErrorCode::IDEMPOTENCY_IN_FLIGHT, $early['code'] ?? null);

        for ($i = 0; $i < 100 && $status === 409; $i++) {
            usleep(100000);
            [[$status, $late]] = self::together([self::post($other, 'gave-up', $rows)]);
        }
        self::assertSame(200, $status, 'the first request finished without its client' . self::serverLog());
        self::assertTrue($late['idempotent_replay'] ?? null, json_encode($late));
        self::assertSame(3, $late['summary']['created'] ?? null);
        self::assertSame(['a' => 1, 'slow-b' => 1, 'slow-c' => 1], self::stored());
    }

    public function testARequestKilledBetweenTwoHundredsIsNeverRunAgainAndItsRestGoesUnderANewKey(): void
    {
        $base = $this->serve();
        $names = [...array_map(static fn (int $i): string => "first-$i", range(1, 100)), 'slow-101', 'slow-102'];
        $multi = curl_multi_init();
        $killed = self::post($base, 'killed', self::rows($names));
        curl_multi_add_handle($multi, $killed);
        for ($i = 0; $i < 200 && count(self::stored()) < 100; $i++) {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        }
        self::assertCount(100, self::stored(), 'the first hundred is stored and the next is not' . self::serverLog());
        self::assertTrue(proc_terminate($this->servers[0], 9));
        proc_close($this->servers[0]);
        curl_multi_remove_handle($multi, $killed);

        $base = $this->serve();
        [[$status, $soon]] = self::together([self::post($base, 'killed', self::rows($names))]);
        self::assertSame([409, ErrorCode::IDEMPOTENCY_IN_FLIGHT], [$status, $soon['code'] ?? null], json_encode($soon));

        self::ageTheClaim('killed');
        [[$status, $later]] = self::together([self::post($base, 'killed', self::rows($names))]);
        self::assertSame([409, ErrorCode::IDEMPOTENCY_INDETERMINATE], [$status, $later['code'] ?? null], json_encode($later));
        self::assertStringContainsString('which of its rows are stored', $later['message']);
        self::assertCount(100, self::stored());

        $missing = array_values(array_diff($names, array_keys(self::stored())));
        self::assertSame(['slow-101', 'slow-102'], $missing);
        [[$status, $rest]] = self::together([self::post($base, 'the-rest', self::rows($missing))]);
        self::assertSame([200, 2], [$status, $rest['summary']['created'] ?? null], json_encode($rest));
        self::assertSame(array_fill(0, 102, 1), array_values(self::stored()), 'every row once');
    }

    private function serve(): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        $env = ['P202_SERVER_STATE_DIR' => self::$state] + getenv();
        unset($env['PHP_CLI_SERVER_WORKERS']);
        $server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', dirname(__DIR__, 3)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($server);
        $this->servers[] = $server;
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);

                return "http://127.0.0.1:$port";
            }
            usleep(100000);
        }
        self::fail('the API could not be served' . self::serverLog());
    }

    /**
     * @param list<string> $names
     * @return list<array{aff_network_name: string}>
     */
    private static function rows(array $names): array
    {
        return array_map(static fn (string $name): array => ['aff_network_name' => $name], $names);
    }

    /** @param list<array<string, string>> $rows */
    private static function post(string $base, string $key, array $rows): \CurlHandle
    {
        $ch = curl_init($base . self::PATH);
        self::assertInstanceOf(\CurlHandle::class, $ch);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_POSTFIELDS => json_encode(['rows' => $rows], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json', 'Authorization: Bearer ' . self::$key, 'Idempotency-Key: ' . $key,
            ],
        ]);

        return $ch;
    }

    /**
     * Every request sent before any is waited for.
     *
     * @param list<\CurlHandle> $requests
     * @return list<array{int, array<string, mixed>}> each one's status and answer
     */
    private static function together(array $requests): array
    {
        $multi = curl_multi_init();
        foreach ($requests as $ch) {
            curl_multi_add_handle($multi, $ch);
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);

        return array_map(static function (\CurlHandle $ch): array {
            $body = (string) curl_multi_getcontent($ch);
            $answer = json_decode($body, true);
            self::assertIsArray($answer, $body . curl_error($ch) . self::serverLog());

            return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $answer];
        }, $requests);
    }

    /** Move the key's claim back past the time a claim is waited for. */
    private static function ageTheClaim(string $key): void
    {
        $aged = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::$state, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->getExtension() !== 'json') {
                continue;
            }
            $data = json_decode((string) file_get_contents($file->getPathname()), true);
            if (isset($data['items'][$key]['claimed_at'])) {
                $data['items'][$key]['claimed_at'] -= ServerStateStore::IDEMPOTENCY_CLAIM_TTL_SECONDS + 60;
                file_put_contents($file->getPathname(), json_encode($data, JSON_THROW_ON_ERROR));
                $aged++;
            }
        }
        self::assertSame(1, $aged, 'the killed request holds a claim on its key');
    }

    /** @return array<string, int> each name stored, and how many times */
    private static function stored(): array
    {
        $result = self::requireScratch()->query('SELECT aff_network_name, COUNT(*) FROM 202_aff_networks'
            . ' WHERE user_id = ' . self::USER . ' GROUP BY aff_network_name ORDER BY aff_network_name');
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_map(intval(...), array_column($result->fetch_all(MYSQLI_NUM), 1, 0));
    }

    /** @param list<array{int, array<string, mixed>}> $answers */
    private static function shown(array $answers): string
    {
        return json_encode($answers) . self::serverLog();
    }

    private static function serverLog(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$log);
    }
}
