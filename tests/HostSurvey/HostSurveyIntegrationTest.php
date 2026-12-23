<?php

declare(strict_types=1);

namespace Tests\HostSurvey;

use Api\V3\Controllers\AdministrationController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\HostSurvey\HostSurvey;
use Prosper202\HostSurvey\HostSurveyClient;
use Prosper202\HostSurvey\HostValues;

/**
 * The hosting survey on a real database, sent to a stand-in on 127.0.0.1:
 * nothing leaves without a yes, a yes leaves once with the values agreed to
 * and nothing of the install, and a receiver that is not there costs a try.
 *
 * @group integration
 */
final class HostSurveyIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const DAY = 86400;
    private const NOW = 1_797_900_000;

    /** @var resource|null */
    private static $server = null;
    private static string $url = '';
    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202-survey-');
        $port = self::freePort();
        self::$url = "http://127.0.0.1:$port/api/v3/host-survey";
        $server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", dirname(__DIR__) . '/fixtures/host-survey-receiver.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['P202_SURVEY_LOG' => self::$log, 'PATH' => (string) getenv('PATH')]
        );
        self::assertIsResource($server);
        self::$server = $server;
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        if (self::$log !== '') {
            unlink(self::$log);
        }
        if (self::$db !== null) {
            self::q('DELETE FROM 202_host_survey');
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_host_survey');
        file_put_contents(self::$log, '');
    }

    /**
     * @dataProvider damage
     */
    public function testAnInstallAlreadyOn1982GetsTheTable(string $damage): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        $shape = static fn (): string => (string) $db->query('SHOW CREATE TABLE 202_host_survey')->fetch_row()[1];
        $fresh = $shape();
        try {
            self::q($damage);
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => '1.9.82']);

            self::assertStringContainsString('RETURNED true', self::ladder('--needed'), 'the upgrade is offered');
            self::assertStringContainsString('RETURNED true', self::ladder());
            self::assertStringContainsString('RETURNED false', self::ladder('--needed'));
            self::assertSame($fresh, $shape());
        } finally {
            self::q(\Prosper202\Database\Tables\SecretTables::hostSurvey()->createStatement);
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function damage(): array
    {
        return [
            'no table' => ['DROP TABLE 202_host_survey'],
            'a column missing' => ['ALTER TABLE 202_host_survey DROP COLUMN sent_at'],
        ];
    }

    private static function ladder(string ...$args): string
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=',
                dirname(__DIR__) . '/Upgrade/fixtures/ladder-runner.php', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), "$out $err");

        return $out;
    }

    public function testNothingIsSentWithoutAYes(): void
    {
        $survey = $this->survey();
        self::assertNull($survey->read()['answer']);
        self::assertNull($survey->sendWhenDue($this->send(), self::NOW));

        $survey->decline(1, self::NOW);
        self::assertSame('no', $survey->read()['answer']);
        self::assertNull($survey->sendWhenDue($this->send(), self::NOW + self::DAY));

        // A yes taken back before it left: its values are gone too.
        $survey->agree(self::values(), 1, self::NOW);
        $survey->decline(1, self::NOW + 60);
        self::assertNull($survey->sendWhenDue($this->send(), self::NOW + self::DAY));
        $row = self::one('SELECT panel, container, php, db_server, answered_by FROM 202_host_survey');
        $text = static fn (mixed $v): ?string => $v === null ? null : (string) $v;
        self::assertSame([null, null, null, null, '1'], array_map($text, array_values($row)));

        self::assertSame([], self::received());
    }

    public function testAYesIsSentOnceWithNothingOfTheInstall(): void
    {
        $survey = $this->survey();
        $survey->agree(self::values(), 1, self::NOW);
        self::assertTrue($survey->sendWhenDue($this->send(), self::NOW + self::DAY));
        self::assertSame(self::NOW + self::DAY, $survey->read()['sent_at']);
        self::assertNull($survey->sendWhenDue($this->send(), self::NOW + 2 * self::DAY));

        // No, then yes again: this install is counted once.
        $survey->decline(1, self::NOW + 3 * self::DAY);
        $survey->agree(self::values(), 1, self::NOW + 4 * self::DAY);
        self::assertNull($survey->sendWhenDue($this->send(), self::NOW + 5 * self::DAY));

        $received = self::received();
        self::assertCount(1, $received);
        self::assertSame('POST', $received[0]['method']);
        self::assertSame('/api/v3/host-survey', $received[0]['uri']);
        self::assertSame(
            '{"version":1,"panel":"cpanel","container":"no","php":"8.3","database":"mysql-8.0"}',
            $received[0]['body']
        );
        $headers = $received[0]['headers'];
        unset($headers['Host']);
        ksort($headers);
        self::assertSame([
            'Accept' => 'application/json',
            'Content-Length' => (string) strlen($received[0]['body']),
            'Content-Type' => 'application/json',
            'User-Agent' => 'Prosper202',
        ], $headers, 'every header the request carries');
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        yield 'an error' => ['?answer=503'];
        yield 'a refusal' => ['?answer=422'];
        yield 'a page that is not the receiver' => ['?answer=html'];
        yield 'a 200 that does not say it was counted' => ['?answer=not-ok'];
        yield 'a redirect' => ['?answer=redirect'];
    }

    /** @dataProvider failures */
    public function testAnAnswerThatDoesNotCountItIsNotSent(string $query): void
    {
        $survey = $this->survey();
        $survey->agree(self::values(), 1, self::NOW);
        $send = static fn (string $m): bool => HostSurveyClient::send($m, self::$url . $query);
        self::assertFalse($survey->sendWhenDue($send, self::NOW));
        self::assertNull($survey->read()['sent_at']);
        self::assertCount(1, self::received(), 'asked once, and no redirect followed');
    }

    public function testAReceiverThatIsNotThereCostsATryADayAndThenNoMore(): void
    {
        $survey = $this->survey();
        $survey->agree(self::values(), 1, self::NOW);
        $dead = 'http://127.0.0.1:' . self::freePort() . '/';
        $started = microtime(true);
        $send = static fn (string $m): bool => HostSurveyClient::send($m, $dead);
        self::assertFalse($survey->sendWhenDue($send, self::NOW));
        self::assertLessThan(6.0, microtime(true) - $started);
        self::assertNull($survey->sendWhenDue($this->send(), self::NOW + 3600), 'not again the same day');

        $asked = 0;
        $down = static function () use (&$asked): bool {
            $asked++;

            return false;
        };
        for ($day = 1; $day < 40; $day++) {
            $survey->sendWhenDue($down, self::NOW + $day * self::DAY);
        }
        self::assertSame(HostSurvey::TRIES - 1, $asked);
        self::assertSame(HostSurvey::TRIES, $survey->read()['tries']);

        // Saying yes again starts over.
        $survey->agree(self::values(), 1, self::NOW + 41 * self::DAY);
        self::assertTrue($survey->sendWhenDue($this->send(), self::NOW + 41 * self::DAY));
    }

    /** The answer another connection is changing is waited for, so a no on its way is not sent as a yes. */
    public function testTheTryIsClaimedUnderTheRowsLock(): void
    {
        $this->survey()->agree(self::values(), 1, self::NOW);
        $other = self::connectAgain();
        $other->begin_transaction();
        $other->query("UPDATE 202_host_survey SET answer = 'no', panel = NULL, container = NULL, php = NULL,"
            . ' db_server = NULL');
        self::q('SET SESSION innodb_lock_wait_timeout = 1');
        $refused = '';
        try {
            $this->survey()->sendWhenDue($this->send(), self::NOW);
        } catch (\Throwable $e) {
            $refused = $e->getMessage() . $e->getPrevious()?->getMessage();
        } finally {
            self::q('SET SESSION innodb_lock_wait_timeout = 50');
        }
        self::assertStringContainsString('Lock wait timeout', $refused, 'it waits for the row');
        $other->commit();
        $other->close();
        self::assertNull($this->survey()->sendWhenDue($this->send(), self::NOW));
        self::assertSame([], self::received());
    }

    public function testANoGivenWhileItIsBeingSentIsNotOverwritten(): void
    {
        $survey = $this->survey();
        $survey->agree(self::values(), 1, self::NOW);
        self::assertTrue($survey->sendWhenDue(static function () use ($survey): bool {
            $survey->decline(2, self::NOW + 1);

            return true;
        }, self::NOW));
        $read = $survey->read();
        self::assertSame(['no', null, self::NOW], [$read['answer'], $read['values'], $read['sent_at']]);
    }

    public function testCleartextOffThisHostIsNotSent(): void
    {
        self::assertFalse(HostSurveyClient::send('{}', 'http://10.0.0.5/api/v3/host-survey'));
        self::assertFalse(HostSurveyClient::send('{}', 'http://my.tracking202.com/api/v3/host-survey'));
    }

    public function testTheApiAgreesOnlyToWhatItShows(): void
    {
        $api = new AdministrationController(self::$db, 5);
        $shown = $api->hostSurvey()['data'];
        self::assertNull($shown['answer']);
        self::assertSame(['panel', 'container', 'php', 'database'], array_keys($shown['values']));

        foreach (
            [
                'answer' => [[], ['answer' => true], ['answer' => 'maybe']],
                'values' => [
                    ['answer' => 'yes'],
                    ['answer' => 'yes', 'values' => 'all'],
                    ['answer' => 'no', 'values' => $shown['values']],
                ],
                'values.php' => [['answer' => 'yes', 'values' => ['php' => '7.4'] + $shown['values']]],
                'values.domain' => [['answer' => 'yes', 'values' => $shown['values'] + ['domain' => 'x']]],
                'email' => [['answer' => 'no', 'email' => 'a@b.example']],
            ] as $field => $bodies
        ) {
            foreach ($bodies as $body) {
                try {
                    $api->setHostSurvey($body);
                    self::fail('took ' . json_encode($body));
                } catch (ValidationException $e) {
                    self::assertArrayHasKey($field, $e->getFieldErrors(), (string) json_encode($body));
                }
            }
        }
        self::assertNull($api->hostSurvey()['data']['answer'], 'a refusal stores nothing');

        $yes = $api->setHostSurvey(['answer' => 'yes', 'values' => $shown['values']])['data'];
        self::assertSame(['yes', $shown['values'], null], [$yes['answer'], $yes['agreed_values'], $yes['sent_at']]);
        self::assertSame('5', (string) self::one('SELECT answered_by FROM 202_host_survey')['answered_by']);
        $no = $api->setHostSurvey(['answer' => 'no'])['data'];
        self::assertSame(['no', null], [$no['answer'], $no['agreed_values']]);
        self::assertSame([], self::received(), 'no route sends it');
    }

    /** Each list fits its column, so a value is stored as it was agreed to. */
    public function testEveryValueIsStoredWhole(): void
    {
        $survey = $this->survey();
        $first = array_map(static fn (array $list): string => (string) array_key_first($list[1]), HostValues::LISTS);
        foreach (HostValues::LISTS as $field => [, $list]) {
            foreach (array_keys($list) as $value) {
                $values = HostValues::of([$field => (string) $value] + $first);
                $survey->agree($values, 1, self::NOW);
                self::assertEquals($values, $survey->read()['values']);
            }
        }
    }

    private static function connectAgain(): \mysqli
    {
        $env = static fn (string $name): string => (string) getenv('P202_TEST_DB_' . $name);

        return new \mysqli($env('HOST'), $env('USER'), $env('PASS'), $env('NAME'), (int) $env('PORT'));
    }

    private static function values(): HostValues
    {
        return HostValues::of(['panel' => 'cpanel', 'container' => 'no', 'php' => '8.3', 'database' => 'mysql-8.0']);
    }

    private function survey(): HostSurvey
    {
        return new HostSurvey(new Connection(self::$db));
    }

    /** @return callable(string): bool */
    private function send(): callable
    {
        return static fn (string $message): bool => HostSurveyClient::send($message, self::$url);
    }

    /** @return list<array{method: string, uri: string, headers: array<string, string>, body: string}> */
    private static function received(): array
    {
        return array_map(
            static fn (string $line): array => json_decode($line, true, 8, JSON_THROW_ON_ERROR),
            file(self::$log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []
        );
    }

    /** @return array<string, mixed> */
    private static function one(string $sql): array
    {
        $found = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $found);

        return $found->fetch_assoc() ?? [];
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
