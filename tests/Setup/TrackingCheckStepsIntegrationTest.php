<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionWorker;
use Prosper202\Conversion\PostbackAuth\PostbackAuthGate;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\PostbackCredential;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;
use Prosper202\Setup\TestAccount;
use Prosper202\Setup\TrackingCheck\CheckTurn;
use Prosper202\Setup\TrackingCheck\HealthPanel;
use Prosper202\Setup\TrackingCheck\InstallRequests;
use Prosper202\Setup\TrackingCheck\TestFixtures;
use Prosper202\Setup\TrackingCheck\TrackingCheck;
use Prosper202\Setup\TrackingCheck\TrackingHealth;
use Tests\Api\V3\SetupScratchDatabase;
use Tests\Support\ScratchDir;

/**
 * Each way a tracking check stops, against a real database: the endpoints'
 * answers are given here, and the rows they should have written are written
 * or left out, so a 200 with nothing behind it is a failed step.
 *
 * The endpoints themselves run in TrackingCheckServedIntegrationTest.
 *
 * @group integration
 */
final class TrackingCheckStepsIntegrationTest extends TestCase
{
    use SetupScratchDatabase;

    private const USER = 5391;
    private const TEST_ACCOUNT = TestAccount::BASE + self::USER;
    private const OTHER = self::USER + 1;
    private const CLICK = 987650001;

    private static string $state = '';

    public static function setUpBeforeClass(): void
    {
        self::connectScratchDatabase();
        self::$state = sys_get_temp_dir() . '/p202-check-steps-' . bin2hex(random_bytes(6));
        putenv('P202_SERVER_STATE_DIR=' . self::$state);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::restoreScratchDatabase();
            self::$db->close();
        }
        self::$db = null;
        putenv('P202_SERVER_STATE_DIR');
        if (self::$state !== '') {
            ScratchDir::remove(self::$state);
        }
    }

    private static function cleanUp(): void
    {
        foreach (['202_clicks', '202_conversion_logs', '202_inbound_log', '202_trackers', '202_aff_campaigns', '202_aff_networks'] as $table) {
            self::$db->query("DELETE FROM $table WHERE user_id = " . self::TEST_ACCOUNT);
        }
        self::$db->query('DELETE FROM 202_setup_checks WHERE user_id = ' . self::USER);
        foreach (['202_postback_auth', '202_saved_postbacks', '202_integration_secrets', '202_integration_secret_events'] as $table) {
            self::$db->query("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    protected function setUp(): void
    {
        self::requireScratchDatabase();
        self::cleanUp();
    }

    /**
     * A check whose endpoints answer $click, then $postback; each may write rows first.
     *
     * @param callable(): array<string, mixed> $click
     * @param (callable(): array<string, mixed>)|null $postback
     * @return array<string, mixed>
     */
    private static function check(callable $click, ?callable $postback = null): array
    {
        $asked = [];
        $transport = static function (array $options) use (&$asked, $click, $postback): array {
            $asked[] = $options[CURLOPT_URL];
            self::assertFalse($options[CURLOPT_FOLLOWLOCATION], 'a redirect would leave the install');
            $answer = str_contains($options[CURLOPT_URL], '/dl.php') ? $click() : ($postback ?? static fn (): array => self::fail('no postback was due'))();

            return $answer + ['status' => 200, 'location' => null, 'body' => '', 'error' => null];
        };
        $server = ['REQUEST_METHOD' => 'POST', 'SERVER_NAME' => 'attacker.example', 'SERVER_ADDR' => '127.0.0.1', 'SERVER_PORT' => '8080'];
        $result = (new TrackingCheck(self::$db, new InstallRequests('', $server, dirname(__DIR__, 2), null, $transport), '1.9.82'))->run(self::USER);
        foreach ($asked as $url) {
            self::assertStringNotContainsString('tracking-check.invalid', $url, 'the test offer is never opened');
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private static function redirect(string $subid): array
    {
        return ['status' => 302, 'location' => TestFixtures::OFFER . $subid];
    }

    /** @return array<string, mixed> */
    private static function recordedClick(): array
    {
        self::exec('INSERT INTO 202_clicks SET click_id = ' . self::CLICK . ', user_id = ' . self::TEST_ACCOUNT . ', click_cpc = 0, click_payout = 0,'
            . ' click_bot = 0, click_time = ' . time() . ', aff_campaign_id = 0, landing_page_id = 0, ppc_account_id = 0');

        return self::redirect((string) self::CLICK);
    }

    private static function recordedConversion(string $amount, string $query): void
    {
        parse_str((string) parse_url($query, PHP_URL_QUERY), $sent);
        self::exec('INSERT INTO 202_conversion_logs SET click_id = ' . self::CLICK . ', user_id = ' . self::TEST_ACCOUNT . ", click_payout = $amount,"
            . " transaction_id = '" . self::$db->real_escape_string((string) $sent['txid']) . "', campaign_id = 0, click_time = " . time() . ', conv_time = ' . time()
            . ", time_difference = '', ip = '', pixel_type = 0, user_agent = '', deleted = 0, currency = 'EUR', dedupe_key = 'check-steps', match_method = 'subid', source = 'gpb'");
    }

    /** @param array<string, mixed> $result */
    private function assertStoppedAt(string $step, string $says, array $result): void
    {
        self::assertSame(['failed', $step], [$result['status'], $result['failed_step']], (string) json_encode($result));
        $at = array_search($step, TrackingCheck::STEPS, true);
        foreach ($result['steps'] as $i => $answered) {
            self::assertSame($i < $at ? 'passed' : ($i === $at ? 'failed' : 'skipped'), $answered['status'], $answered['id']);
        }
        self::assertStringContainsString($says, $result['steps'][$at]['message']);
        self::assertNull($result['evidence']['conversion_id'] ?? null);

        $health = TrackingHealth::read(new Connection(self::$db), self::USER, '', 'https://t.example/', time());
        self::assertSame(['broken', $result['steps'][$at]['message']], [$health['status'], $health['summary']]);
        self::assertSame($result, $health['last_check']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function clicksThatDoNotArrive(): array
    {
        return [
            'nothing answers' => [['status' => 0, 'error' => 'Connection refused'], 'did not answer this server: Connection refused'],
            'a login in front' => [['status' => 401], 'HTTP 401 instead of a redirect to the offer. A password, firewall'],
            'a page instead of a redirect' => [['status' => 200], 'HTTP 200 instead of a redirect'],
            'another site' => [['status' => 301, 'location' => 'https://parked.example/?subid=5'], 'redirected to parked.example instead of the test offer'],
            'a host that is no text' => [['status' => 301, 'location' => "https://caf\xe9.example/"], 'redirected to another address instead'],
            'an offer without its SubID' => [['status' => 302, 'location' => TestFixtures::OFFER], 'received no SubID'],
            'a SubID that is no click id' => [['status' => 302, 'location' => TestFixtures::OFFER . '12abc'], 'received no SubID'],
        ];
    }

    /**
     * @dataProvider clicksThatDoNotArrive
     * @param array<string, mixed> $answer
     */
    public function testALinkThatDoesNotSendTheClickOn(array $answer, string $says): void
    {
        $this->assertStoppedAt('click', $says, self::check(static fn (): array => $answer));
    }

    public function testARedirectWithNoClickBehindIt(): void
    {
        $this->assertStoppedAt('click_recorded', 'no click with SubID ' . self::CLICK, self::check(static fn (): array => self::redirect((string) self::CLICK)));
    }

    public function testAPostbackThatIsRefused(): void
    {
        $result = self::check(self::recordedClick(...), static function (): array {
            self::exec('INSERT INTO 202_inbound_log SET user_id = ' . self::TEST_ACCOUNT . ', received_at = ' . time() . ", endpoint = 'gpb', method = 'GET', http_status = 403,"
                . " outcome = 'refused', accepted = 0, reason = 'The postback token is wrong.', click_id = " . self::CLICK . ", auth = 'none'");

            return ['status' => 403];
        });
        $this->assertStoppedAt('postback', 'HTTP 403. The postback token is wrong.', $result);
    }

    /** @return array<string, array{0: PostbackAuthMode, 1: string, 2: string}> */
    public static function credentials(): array
    {
        return ['the token' => [PostbackAuthMode::TOKEN, 'token_sealed', 'postback token'], 'the signing secret' => [PostbackAuthMode::SIGNED, 'secret_sealed', 'postback signing secret']];
    }

    /** @dataProvider credentials */
    public function testACredentialThatCannotBeReadFailsTheCheckAndIsLeftAsItIs(PostbackAuthMode $mode, string $column, string $name): void
    {
        (new PostbackAuthStore(new Connection(self::$db)))->setMode(self::USER, $mode, time());
        self::exec("UPDATE 202_postback_auth SET $column = CONCAT('v1.', TO_BASE64(REPEAT('x', 60))) WHERE user_id = " . self::USER);
        $stored = self::storedCredentials();
        $this->assertStoppedAt('postback', 'Your ' . $name . ' is saved but cannot be read', self::check(self::recordedClick(...)));
        self::assertSame($stored, self::storedCredentials(), 'a check replaced a credential the networks hold');
    }

    /** The one the mode does not ask for is no part of the check, and an account in mode off presents none. */
    public function testACredentialTheModeDoesNotAskForIsLeftAlone(): void
    {
        foreach ([[PostbackAuthMode::TOKEN, 'secret_sealed'], [PostbackAuthMode::OFF, 'token_sealed']] as [$mode, $column]) {
            self::cleanUp();
            (new PostbackAuthStore(new Connection(self::$db)))->setMode(self::USER, $mode, time());
            self::exec("UPDATE 202_postback_auth SET $column = 'v1.unreadable' WHERE user_id = " . self::USER);
            $stored = self::storedCredentials();
            self::assertSame('passed', self::conversionCheck('1.00', true)['status'], $mode->value);
            self::assertSame($stored, self::storedCredentials(), $mode->value);
        }
    }

    public function testAnAccountThatNeverHadATokenGetsOneAndKeepsIt(): void
    {
        self::assertSame('passed', self::conversionCheck('1.00', true)['status']);
        $stored = self::storedCredentials();
        self::assertNotNull($stored['token_sealed']);
        self::exec('DELETE FROM 202_clicks WHERE user_id = ' . self::TEST_ACCOUNT);
        self::exec('DELETE FROM 202_conversion_logs WHERE user_id = ' . self::TEST_ACCOUNT);
        self::assertSame('passed', self::conversionCheck('1.00', true)['status']);
        self::assertSame($stored, self::storedCredentials());
    }

    /** A saved postback a test account's request names is looked for among its operator's, and no one else's. */
    public function testATestAccountsRequestIsHeldToTheSavedPostbackOfItsOperator(): void
    {
        $now = time();
        $conn = new Connection(self::$db);
        $saved = new SavedPostbackStore($conn);
        $gate = PostbackAuthGate::forConnection($conn);
        (new PostbackAuthStore($conn))->setMode(self::USER, PostbackAuthMode::OFF, $now);
        $mine = $saved->create(self::USER, 'Mine', PostbackAuthMode::TOKEN, self::USER, 'page', $now);
        $theirs = $saved->create(self::OTHER, 'Theirs', PostbackAuthMode::OFF, self::OTHER, 'page', $now);
        $token = (string) $saved->settings($mine, [PostbackCredential::TOKEN], $now)->token;

        foreach ([
            'its token' => ["p202_postback={$mine->publicId}&p202_token=$token", null, ['auth' => 'token', 'postback' => $mine->id]],
            'no token' => ["p202_postback={$mine->publicId}", 'token_required', ['auth' => 'none', 'postback' => $mine->id]],
            'another account\'s' => ["p202_postback={$theirs->publicId}", 'postback_unknown', ['auth' => 'invalid', 'postback' => 0]],
            'none named' => ['subid=1', null, ['auth' => 'none', 'postback' => null]],
        ] as $case => [$query, $refusal, $seen]) {
            self::assertSame($refusal, $gate->check(self::TEST_ACCOUNT, 'gpb', $query, $now)?->reason, $case);
            self::assertSame($seen, $gate->seen(self::TEST_ACCOUNT, 'gpb', $query, $now), $case);
        }
    }

    /** @return array<string, ?string> */
    private static function storedCredentials(): array
    {
        return (array) self::$db->query('SELECT auth_mode, token_sealed, previous_token_sealed, secret_sealed, previous_secret_sealed FROM 202_postback_auth WHERE user_id = ' . self::USER)->fetch_assoc();
    }

    public function testACheckOfLongAgoOrOfAnotherDomainSaysNothingAboutNow(): void
    {
        self::conversionCheck('1.00', true);
        $conn = new Connection(self::$db);
        $read = static fn (string $domain, int $now): array => array_column(TrackingHealth::read($conn, self::USER, $domain, 'https://t.example/', $now)['checks'], null, 'id')['test'];
        self::assertSame('ok', $read('', time())['status']);
        self::assertSame('ok', $read('', time() + (TrackingHealth::RECENT_DAYS - 1) * 86400)['status']);
        $old = $read('', time() + (TrackingHealth::RECENT_DAYS + 1) * 86400);
        self::assertSame(['waiting', 'The latest tracking check is more than 30 days old. Run another.'], [$old['status'], $old['message']]);
        $moved = $read('https://new.example', time());
        self::assertSame(['waiting', 'Your tracking domain changed after the latest tracking check. Run another.'], [$moved['status'], $moved['message']]);
        self::assertNotSame('working', TrackingHealth::read($conn, self::USER, 'https://new.example', 'https://t.example/', time())['status']);
    }

    public function testOneCheckRunsAtATimeOnAnInstall(): void
    {
        $other = self::secondConnection();
        try {
            $conn = new Connection(self::$db);
            $second = 'not asked';
            $first = CheckTurn::take($conn, static function () use ($other, &$second): array {
                $second = CheckTurn::take(new Connection($other), static fn (): array => self::fail('two checks ran at once'));

                return ['first' => true];
            });
            self::assertSame([['first' => true], null], [$first, $second]);
            try {
                CheckTurn::take($conn, static fn (): array => throw new \DomainException('stopped half way'));
                self::fail('what stopped the check was lost');
            } catch (\DomainException) {
                self::assertSame(['next' => true], CheckTurn::take(new Connection($other), static fn (): array => ['next' => true]), 'a check that stops frees the turn');
            }
        } finally {
            $other->close();
        }
    }

    private static function secondConnection(): \mysqli
    {
        return new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) self::$db->query('SELECT DATABASE()')->fetch_row()[0],
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    public function testAPassThatDidNotUseTheTrackingDomainDoesNotSayTrackingWorks(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-ui.php';
        $result = self::conversionCheck('1.00', true);
        self::assertStringContainsString('Your tracking works', HealthPanel::check($result));
        $html = HealthPanel::check(['domain' => 'typo.example', 'domain_problem' => 'typo.example does not resolve.'] + $result);
        self::assertStringNotContainsString('Your tracking works', $html);
        self::assertStringContainsString('did not go through your tracking domain', $html);
    }

    public function testConversionsStillDueAreNotCalledNone(): void
    {
        $now = time();
        self::exec("REPLACE INTO 202_cronjob_logs (id, last_execution_time) VALUES (1, $now)");
        self::exec("INSERT INTO 202_notification_pending SET conv_id = 1, user_id = " . self::USER . ", pixel_id = 1, destination = 0, kind = 'reached', generation = 0, status = 'pending', next_attempt_at = 1, url = '', created_at = 1");
        try {
            $queue = array_column(TrackingHealth::read(new Connection(self::$db), self::USER, '', 'https://t.example/', $now)['checks'], null, 'id')['queue'];
            self::assertSame(['ok', 1, 'Conversions are waiting to be sent to your traffic sources, and the cron job is running.'], [$queue['status'], $queue['overdue'], $queue['message']]);
        } finally {
            self::exec('DELETE FROM 202_notification_pending WHERE user_id = ' . self::USER);
        }
    }

    public function testA200WithNoConversionBehindItFails(): void
    {
        $this->assertStoppedAt('conversion', 'no conversion was written to the ledger', self::check(self::recordedClick(...), static fn (): array => ['status' => 200]));
    }

    public function testAConversionTheClickDoesNotCountFails(): void
    {
        $result = self::conversionCheck('1.00', false);
        self::assertSame(['failed', 'conversion'], [$result['status'], $result['failed_step']]);
        self::assertStringContainsString('the click does not count it', $result['steps'][3]['message']);
        self::cleanUp();
        $result = self::conversionCheck('7.00', true);
        self::assertStringContainsString('instead of 1.00', $result['steps'][3]['message']);
    }

    /** @return array<string, mixed> */
    private static function conversionCheck(string $amount, bool $counted): array
    {
        $server = ['REQUEST_METHOD' => 'POST', 'SERVER_NAME' => 'x', 'SERVER_ADDR' => '127.0.0.1', 'SERVER_PORT' => '8080'];
        $requests = new InstallRequests('', $server, dirname(__DIR__, 2), null, static function (array $options) use ($amount, $counted): array {
            $none = ['status' => 200, 'location' => null, 'body' => '', 'error' => null];
            if (str_contains($options[CURLOPT_URL], '/dl.php')) {
                return self::recordedClick() + $none;
            }
            self::recordedConversion($amount, $options[CURLOPT_URL]);
            if ($counted) {
                self::exec("UPDATE 202_clicks SET click_lead = 1, click_payout = $amount WHERE click_id = " . self::CLICK . ' AND user_id = ' . self::TEST_ACCOUNT);
            }

            return $none;
        });

        return (new TrackingCheck(self::$db, $requests, '1.9.82'))->run(self::USER);
    }

    public function testAConversionInTheLedgerPassesAndIsNeverAttributed(): void
    {
        $result = self::conversionCheck('1.00', true);
        self::assertSame('passed', $result['status'], (string) json_encode($result));
        $evidence = $result['evidence'];
        self::assertSame([self::CLICK, 1.0, 'EUR', self::TEST_ACCOUNT, false], [
            $evidence['click_id'], $evidence['conversion_amount'], $evidence['conversion_currency'], $evidence['test_account_id'], $evidence['signed'],
        ]);

        $conn = new Connection(self::$db);
        $said = $conn->transaction(static fn (): string => (new AttributionWorker($conn))->processConversion((int) $evidence['conversion_id'], 'ledger'));
        self::assertSame('user_deleted', $said);
        self::assertSame('0', self::$db->query('SELECT COUNT(*) FROM 202_attribution_journey_meta WHERE conv_id = ' . (int) $evidence['conversion_id'])->fetch_row()[0]);
        $health = TrackingHealth::read($conn, self::USER, '', 'https://t.example/', time());
        $byId = array_column($health['checks'], 'status', 'id');
        self::assertSame(['ok', 'waiting', 'waiting'], [$byId['test'], $byId['click'], $byId['conversion']], 'the test is not the account\'s own traffic');
    }
}
