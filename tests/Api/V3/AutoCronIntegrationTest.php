<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\AutoCronController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\HttpException;
use PHPUnit\Framework\TestCase;
use Prosper202\Cron\AutoCronAnswer;
use Prosper202\Cron\AutoCronClient;
use Prosper202\Cron\MysqlAutoCronKeyStore;
use Prosper202\User\ShownSettings;
use Tests\Report\ScratchReportDatabase;

/**
 * GET and PUT /system/autocron over a scratch database, with the hosted
 * service's answer planted at the transport: what is sent, what is saved, and
 * what each way of stopping half-way answers.
 *
 * @group integration
 */
final class AutoCronIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 4311;
    private const OTHER = 4312;
    private const SUCCESS = '{"status":"success"}';
    private const SERVER = ['SERVER_NAME' => 'internal', 'SERVER_PORT' => '80', 'HTTP_HOST' => 'attacker.example'];

    /** @var list<array{0: string, 1: list<string>}> */
    private array $sent = [];
    private string $log = '';
    private string $previousLog = '';

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clean();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clean();
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, auto_cron = 0");
        }
        $this->sent = [];
        $this->log = (string) tempnam(sys_get_temp_dir(), 'autocron-api');
        $this->previousLog = (string) ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        if ($this->log !== '') {
            ini_set('error_log', $this->previousLog);
            unlink($this->log);
            $this->log = '';
        }
    }

    private static function clean(): void
    {
        self::q('DROP TRIGGER IF EXISTS autocron_it_refuse');
        self::q('DELETE FROM 202_cronjob_logs');
        self::q("DELETE FROM 202_deployment_secrets WHERE secret_name IN ('autocron_deregister', 'autocron_proof')");
        foreach ([self::USER, self::OTHER] as $user) {
            self::q("DELETE FROM 202_users_pref WHERE user_id = $user");
            self::q("DELETE FROM 202_users WHERE user_id = $user");
        }
    }

    private function controller(string|false $reply, ?\Closure $domain = null): AutoCronController
    {
        $db = self::requireScratch();
        $client = new AutoCronClient(
            new MysqlAutoCronKeyStore($db),
            function (string $url, array $headers) use ($reply): string|false {
                $this->sent[] = [$url, $headers];

                return $reply;
            }
        );

        return new AutoCronController($db, self::USER, $client, $domain ?? static fn (): string => 'https://owner.example');
    }

    private static function ran(int $secondsAgo): void
    {
        self::q('REPLACE INTO 202_cronjob_logs SET id = 1, last_execution_time = ' . (time() - $secondsAgo));
    }

    private static function stored(int $user = self::USER): string
    {
        $result = self::requireScratch()->query("SELECT auto_cron FROM 202_users_pref WHERE user_id = $user");
        self::assertInstanceOf(\mysqli_result::class, $result);

        return (string) $result->fetch_row()[0];
    }

    /**
     * @param array<string, mixed> $payload
     * @param class-string<HttpException> $class
     */
    private function refused(AutoCronController $controller, array $payload, string $class): HttpException
    {
        try {
            $answer = $controller->set($payload, self::SERVER);
        } catch (HttpException $e) {
            self::assertInstanceOf($class, $e, $e->getMessage());

            return $e;
        }
        self::fail('answered instead of refusing: ' . json_encode($answer));
    }

    public function testTheStateSaysWhetherTheInstallsOwnCronRan(): void
    {
        $controller = $this->controller(self::SUCCESS);
        self::assertSame([
            'enabled' => false,
            'cron_last_ran_at' => null,
            'cron_last_ran_seconds_ago' => null,
            'own_cron_job_ran_recently' => false,
        ], $controller->show()['data']);

        self::ran(60);
        $state = $controller->show()['data'];
        self::assertTrue($state['own_cron_job_ran_recently']);
        self::assertEqualsWithDelta(60, $state['cron_last_ran_seconds_ago'], 2);

        self::ran(900);
        self::assertFalse($controller->show()['data']['own_cron_job_ran_recently'], 'not in the last five minutes');

        self::ran(60);
        self::q('UPDATE 202_users_pref SET auto_cron = 1 WHERE user_id = ' . self::USER);
        $state = $controller->show()['data'];
        self::assertTrue($state['enabled']);
        self::assertNull($state['own_cron_job_ran_recently'], 'the run may be AutoCron\'s: not known, not false');
        self::assertSame([], $this->sent, 'a read asks the service nothing');
    }

    public function testOnRegistersTheOwnersAddressAndSavesTheCallersSwitch(): void
    {
        $token = bin2hex(random_bytes(32));
        $data = $this->controller('{"status":"success","deregister_token":"' . $token . '"}')
            ->set(['enabled' => true], self::SERVER)['data'];

        self::assertTrue($data['enabled']);
        self::assertNull($data['warning']);
        self::assertSame(['1', '0'], [self::stored(), self::stored(self::OTHER)]);
        self::assertCount(1, $this->sent);
        self::assertSame(
            'https://my.tracking202.com/api/v2/autocron/register/' . base64_encode('https://owner.example/'),
            $this->sent[0][0],
            'the stored address, not the request\'s Host'
        );
        self::assertSame($token, (new MysqlAutoCronKeyStore(self::requireScratch()))->token());
        self::assertStringNotContainsString($token, json_encode($data, JSON_THROW_ON_ERROR));

        self::ran(60);
        $data = $this->controller(self::SUCCESS)->set(['enabled' => false], self::SERVER)['data'];
        self::assertFalse($data['enabled']);
        self::assertNull($data['own_cron_job_ran_recently'], 'the run a minute ago may be AutoCron\'s');
        self::assertSame('0', self::stored());
        self::assertStringContainsString('/autocron/deregister/', $this->sent[1][0]);
        self::assertContains('X-AutoCron-Token: ' . $token, $this->sent[1][1]);
    }

    public function testARecentRunLeavesItOffUntilTheCallerSaysItIsNotTheirs(): void
    {
        self::ran(60);
        $e = $this->refused($this->controller(self::SUCCESS), ['enabled' => true], ConflictException::class);
        self::assertInstanceOf(ConflictException::class, $e);
        self::assertSame('cron_ran_recently', $e->getDetails()['reason']);
        self::assertFalse($e->getDetails()['enabled']);
        self::assertStringContainsString('no_own_cron_job', $e->getMessage());
        self::assertSame([], $this->sent, 'the service was not asked');
        self::assertSame('0', self::stored());

        $data = $this->controller(self::SUCCESS)
            ->set(['enabled' => true, 'no_own_cron_job' => true], self::SERVER)['data'];
        self::assertTrue($data['enabled']);
        self::assertSame('1', self::stored());

        // Already on: the run may be AutoCron's own, so On registers again.
        $this->controller(self::SUCCESS)->set(['enabled' => true], self::SERVER);
        self::assertCount(2, $this->sent);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function malformed(): iterable
    {
        yield 'nothing' => [[], 'enabled'];
        yield 'text' => [['enabled' => 'false'], 'enabled'];
        yield 'number' => [['enabled' => 1], 'enabled'];
        yield 'null' => [['enabled' => null], 'enabled'];
        yield 'an unknown key' => [['enabled' => true, 'autocron' => 1], 'autocron'];
        yield 'dry_run in the body' => [['enabled' => true, 'dry_run' => true], 'dry_run'];
        yield 'a word for the owner\'s answer' => [['enabled' => true, 'no_own_cron_job' => 'yes'], 'no_own_cron_job'];
        yield 'the owner\'s answer on the way off' => [['enabled' => false, 'no_own_cron_job' => true], 'no_own_cron_job'];
    }

    /**
     * @dataProvider malformed
     * @param array<string, mixed> $payload
     */
    public function testAMalformedBodyIsRefusedByNameAndAsksNothing(array $payload, string $field): void
    {
        $e = $this->refused($this->controller(self::SUCCESS), $payload, ValidationException::class);
        self::assertInstanceOf(ValidationException::class, $e);
        self::assertSame([$field], array_keys($e->getFieldErrors()));
        self::assertSame([], $this->sent);
        self::assertSame('0', self::stored());
    }

    /** @return iterable<string, array{0: string|false, 1: int, 2: string, 3: string}> */
    public static function refusals(): iterable
    {
        yield 'no answer' => [false, 503, 'no_answer', AutoCronAnswer::UNREACHABLE];
        yield 'not JSON' => ['<html>', 503, 'no_answer', AutoCronAnswer::UNREACHABLE];
        yield 'an address it will not call' => ['{"status":"fail","data":{"code":"402"}}', 409, 'address_refused', AutoCronAnswer::REFUSED_ADDRESS];
        yield 'no proof' => ['{"status":"fail","data":{"code":403}}', 409, 'switch_off_key_refused', AutoCronAnswer::TOKEN_REFUSED];
        yield 'turned away' => ['{"status":"fail"}', 503, 'turned_away', AutoCronAnswer::TURNED_AWAY];
    }

    /** @dataProvider refusals */
    public function testARefusalLeavesTheSettingAndSaysWhatItIs(string|false $reply, int $status, string $reason, string $said): void
    {
        foreach ([[true, '0'], [false, '1']] as [$enable, $before]) {
            self::q("UPDATE 202_users_pref SET auto_cron = $before WHERE user_id = " . self::USER);
            $e = $this->refused($this->controller($reply), ['enabled' => $enable], HttpException::class);
            self::assertSame($status, $e->getHttpStatus());
            self::assertTrue($e instanceof ConflictException || $e instanceof UpstreamUnavailableException);
            self::assertSame(['upstream' => 'autocron', 'reason' => $reason, 'enabled' => $before === '1'], $e->getDetails());
            self::assertStringStartsWith($said, $e->getMessage());
            self::assertSame($before, self::stored());
        }
    }

    public function testAServiceThatSwitchedAndASettingThatWasNotSavedIsSaidAsThat(): void
    {
        self::q('CREATE TRIGGER autocron_it_refuse BEFORE UPDATE ON 202_users_pref FOR EACH ROW'
            . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted'");
        $e = $this->refused(
            $this->controller('{"status":"success","deregister_token":"short"}'),
            ['enabled' => true],
            WriteCommittedException::class
        );
        self::assertSame('write_committed', $e->errorCode());
        self::assertStringContainsString('switched AutoCron on for this install', $e->getMessage());
        self::assertStringContainsString('still reads off', $e->getMessage());
        self::assertStringContainsString(AutoCronClient::TOKEN_UNREADABLE, $e->getMessage(), 'the key\'s loss is said too');
        self::assertStringNotContainsString('planted', $e->getMessage());
        self::assertSame('0', self::stored());
    }

    public function testAKeyThatCouldNotBeKeptIsAWarningOnASwitchThatIsOn(): void
    {
        $data = $this->controller('{"status":"success","deregister_token":"short"}')->set(['enabled' => true], self::SERVER)['data'];
        self::assertTrue($data['enabled']);
        self::assertSame(AutoCronClient::TOKEN_UNREADABLE, $data['warning']);
        self::assertSame('1', self::stored());
    }

    public function testADamagedKeyStopsTheSwitchOffBeforeAnythingIsSent(): void
    {
        self::q('UPDATE 202_users_pref SET auto_cron = 1 WHERE user_id = ' . self::USER);
        self::q("INSERT INTO 202_deployment_secrets SET secret_name = 'autocron_deregister', secret_value = 'damaged', created_at = 1");
        $e = $this->refused($this->controller(self::SUCCESS), ['enabled' => false], ConflictException::class);
        self::assertSame(AutoCronClient::KEY_MALFORMED, $e->getMessage());
        self::assertSame([], $this->sent);
        self::assertSame('1', self::stored());
    }

    public function testAnUnreadableAddressStopsTheSwitchBeforeAnythingIsSent(): void
    {
        $controller = $this->controller(self::SUCCESS, static function (): string {
            throw new \RuntimeException('Unable to read the tracking domain of account 1: planted');
        });
        $e = $this->refused($controller, ['enabled' => true], UpstreamUnavailableException::class);
        self::assertSame(503, $e->getHttpStatus());
        self::assertStringNotContainsString('planted', $e->getMessage());
        self::assertSame([], $this->sent);
        self::assertSame('0', self::stored());
    }

    public function testAnAccountWithNoPreferencesRowIsAFailureNotOff(): void
    {
        self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::USER);
        $controller = $this->controller(self::SUCCESS);
        $this->refused($controller, ['enabled' => true], DatabaseException::class);
        self::assertSame([], $this->sent, 'nothing is registered that could not be saved');
        $this->expectException(DatabaseException::class);
        $controller->show();
    }

    public function testASwitchTakesTheSettingsPagesLock(): void
    {
        $this->controller(self::SUCCESS)->set(['enabled' => true], self::SERVER);
        $db = self::requireScratch();
        $name = ShownSettings::lockName($db, self::USER);
        $held = $db->query("SELECT IS_USED_LOCK('$name') = CONNECTION_ID()");
        self::assertInstanceOf(\mysqli_result::class, $held);
        self::assertSame('1', (string) $held->fetch_row()[0]);
    }
}
