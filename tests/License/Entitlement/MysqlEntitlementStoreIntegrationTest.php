<?php

declare(strict_types=1);

namespace Tests\License\Entitlement;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\InstallId;
use Prosper202\License\Entitlement\Bundle;
use Prosper202\License\Entitlement\CurlLicencePortal;
use Prosper202\License\Entitlement\Identity;
use Prosper202\License\Entitlement\MysqlEntitlementStore;
use Prosper202\License\Entitlement\Renewal;
use Prosper202\License\Entitlement\Standing;
use Prosper202\License\Entitlement\Taken;
use Prosper202\License\Entitlement\Taking;
use Prosper202\License\InstallLicence;

/**
 * The held licence in a real database, and its renewal against a local
 * stand-in of the portal over TLS: two renewals at once keep the newer
 * licence, one of two processes gets to ask, and the key goes in the body.
 *
 * @group integration
 */
final class MysqlEntitlementStoreIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const string CONNECT = '$db = new mysqli(getenv("P202_TEST_DB_HOST"), getenv("P202_TEST_DB_USER"), getenv("P202_TEST_DB_PASS"),'
        . ' getenv("P202_TEST_DB_NAME"), (int) getenv("P202_TEST_DB_PORT"));';

    private static ?FakePortal $portal = null;

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            self::$portal = FakePortal::start();
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$portal?->stop();
        self::$portal = null;
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        self::user(1);
        self::q('UPDATE 202_users SET p202_customer_api_key = ' . self::str(FakePortal::KEY) . ' WHERE user_id = 1');
        self::row('202_users_pref', ['user_id' => 1, 'user_tracking_domain' => 'Track.Example.com']);
    }

    protected function tearDown(): void
    {
        putenv(CurlLicencePortal::ENV_ORIGIN);
        putenv(CurlLicencePortal::ENV_CA_FILE);
        putenv(Identity::TENANT);
        putenv(Identity::DEPLOYMENT);
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    public function testALicenceIsKeptAsItCame(): void
    {
        $now = time();
        $licence = $this->licence();
        self::assertSame(Standing::None, $licence->state()->standing);
        $taken = $licence->take(new Bundle($token = $this->token($now), Vectors::lastingDocument(), Vectors::revocationsAt($now, [])));
        self::assertSame(Taken::INSTALLED, $taken->outcome, $taken->message);

        $held = $this->store()->read();
        self::assertSame($token, $held->entitlement);
        self::assertSame(Vectors::lastingDocument(), $held->keyDocument);
        self::assertSame([Vectors::ISSUER], array_keys($held->revocations));
        self::assertSame($now, $held->lastSeen);
        self::assertTrue($licence->state()->isPro());
        self::assertSame(1, self::rowsOf('202_licence_entitlement'));

        self::q("UPDATE 202_users_pref SET user_tracking_domain = 'moved.example.com' WHERE user_id = 1");
        self::assertSame(Standing::NotThisInstall, $licence->state()->standing);
    }

    /** Pro is the held licence's word first, then the service's where it is the newer. */
    public function testTheClassDecidesProAndANewerAnswerCanAddIt(): void
    {
        // The settings that need Pro ask with the release's root, so this runs where the vectors' is one.
        $now = time();
        $paid = function (string $class, ?int $answeredAt) use ($now): string {
            self::q('DELETE FROM 202_licence_entitlement');
            self::q('DELETE FROM 202_licence_answers');
            if ($class !== '') {
                $this->licence()->take(new Bundle($this->token($now - 3600, ['license_class' => $class]), Vectors::lastingDocument(), null));
            }
            if ($answeredAt !== null) {
                self::row('202_licence_answers', [
                    'key_sha256' => hash('sha256', FakePortal::KEY), 'valid_yes' => 1, 'valid_at' => $answeredAt, 'paid_yes' => 1, 'paid_at' => $answeredAt,
                ]);
            }
            $process = $this->php('require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';' . self::rootKeys() . self::CONNECT
                . 'echo json_encode(Prosper202\License\PaidLicence::ofThisInstall($db));');

            return (string) stream_get_contents($process['out']) . stream_get_contents($process['err']);
        };
        self::assertSame('true', $paid('', $now - 86400), 'no signed licence: the service\'s answer, as before');
        self::assertSame('null', $paid('', null));
        self::assertSame('true', $paid('clickserver_pro', null));
        self::assertSame('false', $paid('clickserver', null));
        self::assertSame('false', $paid('clickserver', $now - 86400), 'the free licence is the newer word');
        self::assertSame('true', $paid('clickserver', $now - 60), 'bought since');
        self::q("UPDATE 202_users_pref SET user_tracking_domain = '' WHERE user_id = 1");
        self::assertSame('true', $paid('', $now - 86400), 'no tracking domain to be licensed for: the service\'s answer, as before');
    }

    /**
     * The first renewal has read what is held and waits; the second, with a
     * newer licence, starts. Without the row lock both would decide from the
     * same read, and the one that writes last would win, older or not.
     */
    public function testTwoRenewalsAtOnceKeepTheNewerLicence(): void
    {
        $now = time();
        $newer = $this->token($now);
        $older = $this->token($now - 100);
        $this->licence()->take(new Bundle($this->token($now - 200), Vectors::lastingDocument(), null));
        $identity = Identity::of(self::requireScratch());

        $other = null;
        $taken = $this->store()->change(function ($held) use ($newer, $older, $identity, $now, &$other): Taken {
            $other = $this->takeInAnotherProcess($newer);
            usleep(1500000);
            self::assertTrue(proc_get_status($other['process'])['running'], 'the other renewal waits for this one');

            return Taking::of($held, new Bundle($older, null, null), Vectors::roots(), $identity, $now);
        });
        self::assertSame(Taken::INSTALLED, $taken->outcome);
        self::assertSame(Taken::INSTALLED, trim((string) stream_get_contents($other['out'])), (string) stream_get_contents($other['err']));
        proc_close($other['process']);
        self::assertSame($newer, $this->store()->read()->entitlement);

        self::assertTrue($this->licence()->take(new Bundle($older, null, null))->refused(), 'and in the other order');
        self::assertSame($newer, $this->store()->read()->entitlement);
    }

    public function testOneOfTwoProcessesAsks(): void
    {
        $store = $this->store();
        $now = time();
        self::assertTrue($store->claimAttempt($now, 3600));
        self::assertFalse($store->claimAttempt($now, 3600));
        self::assertFalse($store->claimAttempt($now + 3599, 3600));
        self::assertFalse($store->claimAttempt($now + 3599, 3600, urgent: true));
        self::assertTrue($store->claimAttempt($now + 3600, 3600));
        $store->recordOutcome('renewed', 'x', $now + 86400);
        self::assertFalse($store->claimAttempt($now + 7000, 3600));
        self::assertTrue($store->claimAttempt($now + 7200, 3600, urgent: true));
        self::assertTrue($store->claimAttempt($now + 7201, 3600, asked: true));
        $store->recordOutcome('renewed', 'x', $now + 900 * 86400);
        self::assertTrue($store->claimAttempt($now + 9000, 3600), 'a wait a wrong clock set does not hold');
        $store->askSoon();
        self::assertTrue($store->claimAttempt($now + 9001, 3600));
    }

    public function testTheCronJobRenewsThroughThePortal(): void
    {
        require_once dirname(__DIR__, 3) . '/202-config/version.php';
        $portal = $this->portal();
        $portal->issues($token = $this->token(time()));

        $out = $this->cronRenewal();
        self::assertStringContainsString('Licence: The licence is installed.', $out);
        self::assertSame($token, $this->store()->read()->entitlement);

        $asked = $portal->requests();
        $sent = end($asked);
        self::assertSame(['POST', '/api/v2/entitlements/issue', ''], [$sent['method'], $sent['path'], $sent['query']]);
        parse_str($sent['body'], $form);
        self::assertSame([
            'key' => FakePortal::KEY,
            'install_id' => Identity::installSubject(InstallId::of(self::requireScratch())),
            'tracking_domain' => 'track.example.com',
            'p202_version' => \PROSPER202_VERSION,
        ], $form);
        self::assertStringNotContainsString(FakePortal::KEY, $sent['headers']);

        self::assertSame('', $this->cronRenewal(), 'the next run has nothing to ask');
        self::assertCount(count($asked), $portal->requests());
    }

    /** The clock jumped past the licence's end and was set right: the portal mints one to replace it, over the wire. */
    public function testALicenceTheClockEndedIsReplacedThroughThePortal(): void
    {
        require_once dirname(__DIR__, 3) . '/202-config/version.php';
        $portal = $this->portal();
        $now = time();
        $portal->issues($held = $this->token($now - 2 * 86400));
        $this->cronRenewal();
        self::assertSame($held, $this->store()->read()->entitlement);
        $ahead = new InstallLicence(self::requireScratch(), $this->store(), Vectors::roots(), null, static fn (): int => $now + 60 * 86400);
        self::assertSame(Standing::Expired, $ahead->state()->standing);
        self::assertTrue($this->licence()->state()->endedByTheClock());
        $portal->wouldReissue($new = $this->token($now));

        self::q('UPDATE 202_licence_entitlement SET last_attempt_at = last_attempt_at - 3600');
        self::assertStringContainsString('Licence: The licence is installed.', $this->cronRenewal());
        $asked = $portal->requests();
        parse_str(end($asked)['body'], $form);
        self::assertSame('1', $form['reissue'] ?? null);
        self::assertSame($new, $this->store()->read()->entitlement);
        self::assertSame(Standing::Licensed, $this->licence()->state()->standing);
        self::assertSame('', $this->cronRenewal(), 'and asks no more');

        // Again within the day: the portal gives the one it minted, and the state stays true.
        $ahead->state();
        $portal->wouldReissue($this->token($now + 1));
        self::q('UPDATE 202_licence_entitlement SET last_attempt_at = last_attempt_at - 3600');
        self::assertStringContainsString('already installed', $this->cronRenewal());
        self::assertSame($new, $this->store()->read()->entitlement);
        self::assertTrue($this->licence()->state()->endedByTheClock());
    }

    /** A partner's tenant: renewed by the cron job with the licence it holds, and withdrawn by the partner's list. */
    public function testTheCronJobRenewsATenantFromItsPartner(): void
    {
        require_once dirname(__DIR__, 3) . '/202-config/version.php';
        $portal = $this->portal();
        $tenant = Vectors::tenant('track.example.com');
        putenv(Identity::TENANT . '=' . $tenant->subject);
        putenv(Identity::DEPLOYMENT . '=' . $tenant->deploymentId);
        $now = time();
        $named = ['tracking_domain' => 'track.example.com'];
        $before = count($portal->requests());
        self::assertSame('', $this->cronRenewal(), 'nothing held, nobody asked');
        self::assertCount($before, $portal->requests());

        $held = Vectors::tenantLicence($now - 20 * 86400, $named);
        self::assertSame(Taken::INSTALLED, $this->licence()->take(new Bundle($held, Vectors::lastingDocument(), null))->outcome);
        $portal->partnerIssues($next = Vectors::tenantLicence($now, $named), $held);
        self::assertStringContainsString('Licence: The licence is installed.', $this->cronRenewal());
        self::assertSame($next, $this->store()->read()->entitlement);
        $asked = $portal->requests();
        self::assertCount($before + 1, $asked);
        $sent = end($asked);
        self::assertSame(['POST', '/entitlements/v1/renew', ''], [$sent['method'], $sent['path'], $sent['query']]);
        parse_str($sent['body'], $form);
        self::assertSame(['entitlement' => $held], $form, 'the licence alone, and no key');

        $portal->partnerIssues($next, $next, Vectors::revocationsAt($now, [Vectors::claims($next)['jti']], 'partner_1'));
        self::q('UPDATE 202_licence_entitlement SET last_attempt_at = last_attempt_at - 90000, next_attempt_at = 1');
        self::assertStringContainsString('withdrawn licences is up to date', $this->cronRenewal());
        $asked = $portal->requests();
        self::assertSame(['GET', '/entitlements/v1/documents'], [end($asked)['method'], end($asked)['path']]);
        self::assertSame(Standing::Revoked, $this->licence()->state()->standing);
    }

    /** @return iterable<string, array{int, string}> */
    public static function badAnswers(): iterable
    {
        yield 'server error' => [500, 'x'];
        yield 'malformed' => [200, '{"code":200,'];
        yield 'not found' => [404, '{"code":404,"msg":"Key not found"}'];
        yield 'a redirect' => [302, ''];
        yield 'too long' => [200, str_repeat('x', CurlLicencePortal::MAX_BYTES + 1)];
    }

    /** @dataProvider badAnswers */
    public function testABadAnswerKeepsTheHeldLicence(int $status, string $body): void
    {
        $portal = $this->portal();
        $iat = time() - 20 * 86400;
        $this->licence()->take(new Bundle($token = $this->token($iat), Vectors::lastingDocument(), null));
        $portal->override($status, $body);
        try {
            $before = count($portal->requests());
            self::assertNotSame('', $this->cronRenewal());
            self::assertSame('', $this->cronRenewal());
            // A refusal is followed by a read of the withdrawn list.
            self::assertCount($before + ($status === 404 ? 2 : 1), $portal->requests(), 'asked once, and no redirect followed');
        } finally {
            $portal->override(null);
        }
        self::assertSame($token, $this->store()->read()->entitlement);
        self::assertTrue($this->licence()->state()->isPro());
    }

    public function testAPortalThatCannotBeReachedKeepsTheHeldLicence(): void
    {
        $this->licence()->take(new Bundle($token = $this->token(time() - 20 * 86400), Vectors::lastingDocument(), null));
        putenv(CurlLicencePortal::ENV_ORIGIN . '=https://127.0.0.1:9');
        $result = $this->licence()->renewal()->runIfDue();
        self::assertSame(Renewal::NO_ANSWER, $result['outcome'] ?? null);
        self::assertSame($token, $this->store()->read()->entitlement);
    }

    /** RenewLicence() as 202-cronjobs/index.php has it, with the vectors' root for the release's. */
    private function cronRenewal(): string
    {
        $cron = (string) file_get_contents(dirname(__DIR__, 3) . '/202-cronjobs/index.php');
        self::assertSame(1, preg_match('/^function RenewLicence\(\).*?^\}\n/ms', $cron, $m));
        $code = 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . self::rootKeys()
            . 'mysqli_report(MYSQLI_REPORT_STRICT);'
            . 'function getDatabaseConnection(): mysqli { return new mysqli(getenv("P202_TEST_DB_HOST"), getenv("P202_TEST_DB_USER"),'
            . ' getenv("P202_TEST_DB_PASS"), getenv("P202_TEST_DB_NAME"), (int) getenv("P202_TEST_DB_PORT")); }'
            . 'function flushOutput(): void {}' . $m[0] . 'RenewLicence();';
        $process = $this->php($code);
        $out = (string) stream_get_contents($process['out']);
        $err = (string) stream_get_contents($process['err']);
        proc_close($process['process']);
        self::assertStringNotContainsString(FakePortal::KEY, $out . $err);
        self::assertStringNotContainsString('failed:', $err);

        return $out;
    }

    /** @return array{process: resource, out: resource, err: resource} */
    private function takeInAnotherProcess(string $token): array
    {
        return $this->php('require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . self::rootKeys()
            . self::CONNECT
            . 'echo Prosper202\License\InstallLicence::of($db)->take(new Prosper202\License\Entitlement\Bundle('
            . var_export($token, true) . ', null, null))->outcome;');
    }

    /** RootKeys as a release that ships the vectors' root would have it: the class replaced, since nothing in the product can. */
    private static function rootKeys(): string
    {
        $roots = Vectors::roots();

        return 'eval(' . var_export('namespace Prosper202\License\Entitlement; final class RootKeys {'
            . ' public static function usable(): array { return ["' . array_key_first($roots) . '" => hex2bin("'
            . bin2hex(current($roots)) . '")]; } }', true) . ');';
    }

    /** @return array{process: resource, out: resource, err: resource} */
    private function php(string $code): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'error_log=', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv());
        self::assertIsResource($process);

        return ['process' => $process, 'out' => $pipes[1], 'err' => $pipes[2]];
    }

    private function portal(): FakePortal
    {
        if (self::$portal === null) {
            self::markTestSkipped('python3 and openssl run the stand-in portal');
        }
        putenv(CurlLicencePortal::ENV_ORIGIN . '=' . self::$portal->origin);
        putenv(CurlLicencePortal::ENV_CA_FILE . '=' . self::$portal->caFile);

        return self::$portal;
    }

    /** @param array<string, mixed> $with */
    private function token(int $iat, array $with = []): string
    {
        return Vectors::licence($iat, ['sub' => Identity::installSubject(InstallId::of(self::requireScratch()))] + $with);
    }

    private function store(): MysqlEntitlementStore
    {
        return new MysqlEntitlementStore(new Connection(self::requireScratch()));
    }

    private function licence(): InstallLicence
    {
        return new InstallLicence(self::requireScratch(), $this->store(), Vectors::roots());
    }

    private static function rowsOf(string $table): int
    {
        return (int) self::requireScratch()->query("SELECT COUNT(*) FROM $table")->fetch_row()[0];
    }

    private static function cleanUp(): void
    {
        foreach (['202_licence_entitlement', '202_licence_revocations'] as $table) {
            self::q("DELETE FROM $table");
        }
        self::q('DELETE FROM 202_users_pref WHERE user_id = 1');
        self::q('DELETE FROM 202_users WHERE user_id = 1');
    }
}
