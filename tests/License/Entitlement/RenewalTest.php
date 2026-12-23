<?php

declare(strict_types=1);

namespace Tests\License\Entitlement;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookRefused;
use Prosper202\License\Entitlement\Bundle;
use Prosper202\License\Entitlement\CurlLicencePortal;
use Prosper202\License\Entitlement\Held;
use Prosper202\License\Entitlement\Identity;
use Prosper202\License\Entitlement\LicencePortal;
use Prosper202\License\Entitlement\LicenceState;
use Prosper202\License\Entitlement\LicenceView;
use Prosper202\License\Entitlement\PortalAnswer;
use Prosper202\License\Entitlement\Renewal;
use Prosper202\License\Entitlement\Standing;
use Prosper202\License\Entitlement\Taken;
use Prosper202\License\Entitlement\Taking;
use Prosper202\License\InstallLicence;

/** When the portal is asked, and what each of its answers does to a held licence: nothing, unless it is a good newer one. */
final class RenewalTest extends TestCase
{
    private const string KEY = 'customer-key-0123456789';

    private MemoryStore $store;
    private int $clock = Vectors::NOW;
    private string $key = self::KEY;
    private Identity $identity;
    /** @var list<string> */
    private array $asked = [];
    /** @var list<bool> whether each request for a licence asked for a later one */
    private array $reissues = [];
    /** @var array{int, string} */
    private array $answer = [500, ''];
    /** @var array{int, string}|null a request for the documents alone, where it is answered otherwise */
    private ?array $documents = null;
    private string $errorLog = '';
    private string $log;

    protected function setUp(): void
    {
        $this->store = new MemoryStore();
        $this->identity = Vectors::identity();
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-renewal-');
        $this->errorLog = (string) ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
        @unlink($this->log);
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function answersThatChangeNothing(): iterable
    {
        $good = ['code' => 200, 'msg' => 'Issued', 'entitlement' => 'x', 'key_document' => Vectors::document(), 'revocations' => null, 'renew_after' => Vectors::NOW + 9];
        yield 'a server error' => [500, 'Whoops', Renewal::NO_ANSWER];
        yield 'a gateway' => [502, '<html>Bad gateway</html>', Renewal::NO_ANSWER];
        yield 'an empty body' => [200, '', Renewal::NO_ANSWER];
        yield 'cut short' => [200, substr((string) json_encode($good), 0, 80), Renewal::NO_ANSWER];
        yield 'a list' => [200, '[]', Renewal::NO_ANSWER];
        yield 'not checked' => [200, '{"code":200,"msg":"x","checked":false}', Renewal::NO_ANSWER];
        yield 'no entitlement' => [200, (string) json_encode(array_diff_key($good, ['entitlement' => 1])), Renewal::NO_ANSWER];
        yield 'a licence that does not verify' => [200, (string) json_encode($good), Renewal::NO_ANSWER];
        yield 'a good body under 500' => [500, (string) json_encode($good), Renewal::NO_ANSWER];
        yield 'a redirect' => [302, '', Renewal::NO_ANSWER];
        yield 'a router\'s 404' => [404, '{"message":"Not Found"}', Renewal::NO_ANSWER];
        yield 'key not found' => [404, '{"code":404,"msg":"Key not found"}', Renewal::REFUSED];
        yield 'a field refused' => [422, '{"code":422,"msg":"bad","field":"tracking_domain"}', Renewal::REFUSED];
        yield 'ended' => [404, '{"code":403,"msg":"This licence was ended"}', Renewal::REFUSED];
        yield 'too many' => [429, '{"code":429,"msg":"Slow down"}', Renewal::NO_ANSWER];
    }

    /** @dataProvider answersThatChangeNothing */
    public function testNoAnswerOrRefusalEndsAHeldLicence(int $status, string $body, string $outcome): void
    {
        $this->hold(Vectors::licence(Vectors::NOW));
        $before = $this->store->held;
        $this->clock += 20 * Vectors::DAY;
        $this->answer = [$status, $body];

        self::assertSame($outcome, $this->renewal()->runIfDue()['outcome'] ?? null);
        self::assertSame($outcome === Renewal::REFUSED ? ['issue', 'documents'] : ['issue'], $this->asked);
        self::assertSame($before->entitlement, $this->store->held->entitlement);
        self::assertSame($before->keyDocument, $this->store->held->keyDocument);
        self::assertSame(Standing::Licensed, $this->state()->standing);
        self::assertSame($outcome, $this->store->held->lastOutcome);
    }

    public function testItAsksAtMostHourlyWhileFailing(): void
    {
        for ($minute = 0; $minute < 180; $minute += 5) {
            $this->renewal()->runIfDue();
            $this->clock += 300;
        }
        self::assertCount(3, $this->asked);
    }

    /** From the first on, once a day at the install's own time. */
    public function testARefusalWaitsForTheInstallsOwnTimeOfDay(): void
    {
        $this->answer = [404, '{"code":404,"msg":"Key not found"}'];
        $at = [];
        for ($minute = 0; $minute < 4 * 1440; $minute++) {
            if ($this->renewal()->runIfDue() !== null) {
                $at[] = $this->clock;
            }
            $this->clock += 60;
        }
        $own = $at[0] + Renewal::untilDaily($this->identity->subject, $at[0]);
        self::assertContains($at[1] - $own, range(0, 59), 'the first run at or after its own time');
        self::assertGreaterThanOrEqual(4, count($at));
        for ($i = 2; $i < count($at); $i++) {
            self::assertSame(Vectors::DAY, $at[$i] - $at[$i - 1]);
        }
        $asked = count($this->asked);
        $this->store->askSoon();
        $this->renewal()->runIfDue();
        self::assertCount($asked + 1, $this->asked, 'a key saved since is asked about at once');
    }

    /** The day is cut into 24 hours: no hour gets more than a small share of the installs, at any time asked. */
    public function testInstallsAskAtDifferentTimes(): void
    {
        $hours = array_fill(0, 24, 0);
        for ($i = 0; $i < 2400; $i++) {
            $wait = Renewal::untilDaily('ins_' . md5((string) $i), Vectors::NOW);
            self::assertGreaterThanOrEqual(3600, $wait);
            self::assertLessThan(25 * 3600, $wait);
            $hours[intdiv((Vectors::NOW + $wait) % Vectors::DAY, 3600)]++;
        }
        self::assertGreaterThan(50, min($hours));
        self::assertLessThan(160, max($hours));
    }

    /** The daily requests fail into the same hourly limit as the rest: one request an hour, whatever it is for. */
    public function testAFailedDailyRequestCountsAgainstTheHourlyLimit(): void
    {
        $this->hold(Vectors::licence(Vectors::NOW));
        for ($minute = 0; $minute < 180; $minute++) {
            $this->renewal()->runIfDue();
            if ($minute === 90) {
                // Half way passed meanwhile: a licence is asked for now, still within the limit.
                $this->store->held = $this->store->held->with(
                    $this->store->held->entitlement,
                    $this->store->held->keyDocument,
                    [],
                    $this->store->held->lastSeen,
                    Vectors::NOW + 60
                );
            }
            $this->clock += 60;
        }
        self::assertSame(['documents', 'documents', 'issue'], $this->asked);
    }

    /** A clock that once ran past the licence's end is the one thing that asks for one to replace it. */
    public function testALicenceOnlyTheClockEndedIsAskedForAgain(): void
    {
        $held = Vectors::licence(Vectors::NOW);
        $this->hold($held);
        $this->answer = $this->issued($held, Vectors::NOW + 17 * Vectors::DAY);
        $this->clock += 20 * Vectors::DAY;
        $this->renewal()->runNow();
        self::assertSame([false], $this->reissues, 'licensed');

        $this->clock = Vectors::NOW + 40 * Vectors::DAY;
        self::assertFalse($this->state()->endedByTheClock());
        $this->renewal()->runNow();
        self::assertSame([false, false], $this->reissues, 'it did run out');

        $this->clock = Vectors::NOW + 2 * Vectors::DAY;
        $state = $this->state();
        self::assertSame(Standing::Expired, $state->standing);
        self::assertTrue($state->endedByTheClock());
        self::assertStringContainsString('clock was ahead', LicenceView::of($state)['headline']);
        self::assertStringContainsString('clock is right now', LicenceView::of($state)['what_to_do']);
        self::assertStringContainsString('my.tracking202.com/customers/licence-file', LicenceView::of($state)['what_to_do']);

        // The portal gives the held one again until it mints: asked hourly, and nothing is lost.
        $this->clock += 3600;
        self::assertSame(Renewal::RENEWED, $this->renewal()->runNow()['outcome']);
        self::assertTrue($this->state()->endedByTheClock());
        $this->clock += 60;
        self::assertNull($this->renewal()->runIfDue());
        $this->clock += 3600;
        $this->answer = $this->issued($new = Vectors::licence($this->clock), $this->clock + 17 * Vectors::DAY);
        self::assertSame(Renewal::RENEWED, $this->renewal()->runIfDue()['outcome'] ?? null);
        self::assertSame([false, false, true, true], $this->reissues);
        self::assertSame($new, $this->store->held->entitlement);
        self::assertSame(Standing::Licensed, $this->state()->standing);
    }

    public function testAnotherInstallsOrARefusedLicenceIsNotAskedForAgain(): void
    {
        $this->hold(Vectors::licence(Vectors::NOW));
        $this->clock += 40 * Vectors::DAY;
        $this->state();
        $this->clock -= 38 * Vectors::DAY;
        self::assertTrue($this->state()->endedByTheClock());
        $this->identity = Vectors::identity('moved.example.com');
        $this->renewal()->runNow();
        $this->identity = Vectors::identity();
        $this->store->held = $this->store->held->with('x.y.z', $this->store->held->keyDocument, [], $this->store->held->lastSeen, null);
        $this->renewal()->runNow();
        self::assertSame([false, false], $this->reissues);
    }

    public function testAProLicenceIsRenewedAtItsTimeAndTheListReadDaily(): void
    {
        $this->answer = $this->issued(Vectors::licence(Vectors::NOW), Vectors::NOW + 17 * Vectors::DAY);
        self::assertSame(Renewal::RENEWED, $this->renewal()->runIfDue()['outcome'] ?? null);
        for ($hour = 0; $hour < 16 * 24; $hour++) {
            $this->clock += 3600;
            $this->answer = $this->issued(null, null);
            $this->renewal()->runIfDue();
        }
        $asked = array_count_values($this->asked);
        self::assertSame(1, $asked['issue']);
        self::assertContains($asked['documents'], [15, 16]);

        $this->clock = Vectors::NOW + 18 * Vectors::DAY;
        $this->answer = $this->issued($next = Vectors::licence($this->clock), $this->clock + 17 * Vectors::DAY);
        $this->renewal()->runIfDue();
        self::assertSame($next, $this->store->held->entitlement);
    }

    /** A free licence is asked about daily: Pro may have been bought since. */
    public function testAFreeLicenceIsAskedAboutDaily(): void
    {
        $free = Vectors::licence(Vectors::NOW, ['license_class' => 'clickserver']);
        $this->answer = $this->issued($free, Vectors::NOW + 17 * Vectors::DAY);
        $this->renewal()->runIfDue();
        $this->clock += Vectors::DAY + 3600;
        $this->answer = $this->issued(Vectors::licence($this->clock), $this->clock + 17 * Vectors::DAY);
        $this->renewal()->runIfDue();
        self::assertSame(['issue', 'issue'], $this->asked);
        self::assertTrue($this->state()->isPro());
    }

    public function testAWithdrawnLicenceIsAskedAboutWithinTheHour(): void
    {
        $this->answer = $this->issued(Vectors::entitlement('pro install')['token'], Vectors::NOW + 17 * Vectors::DAY);
        $this->renewal()->runIfDue();
        $this->clock += Vectors::DAY + 3600;
        $this->answer = $this->issued(null, null, Vectors::revocations('list'));
        $this->renewal()->runIfDue();
        self::assertSame(Standing::Revoked, $this->state()->standing);
        $this->clock += 3600;
        $this->renewal()->runIfDue();
        self::assertSame(['issue', 'documents', 'issue'], $this->asked);
    }

    public function testAClockThatRanAheadDoesNotStopTheRenewals(): void
    {
        $this->clock += 400 * Vectors::DAY;
        $this->renewal()->runIfDue();
        $this->clock -= 400 * Vectors::DAY;
        $this->renewal()->runIfDue();
        self::assertCount(2, $this->asked);
    }

    public function testNothingIsAskedWithoutAKeyOrADomain(): void
    {
        $this->key = '';
        self::assertNull($this->renewal()->runIfDue());
        self::assertSame(Renewal::NOT_ASKED, $this->renewal()->runNow()['outcome']);
        $this->key = self::KEY;
        $this->identity = new Identity(Vectors::identity()->subject, null, '', Identity::NO_DOMAIN);
        self::assertNull($this->renewal()->runIfDue());
        self::assertSame(Identity::NO_DOMAIN, $this->renewal()->runNow()['message']);
        self::assertSame([], $this->asked);
    }

    /** Nobody is asked without a licence that is this tenant's and names a partner the key document lists. */
    public function testATenantAsksNobodyWithoutItsOwnLicenceFromAListedPartner(): void
    {
        $this->identity = Vectors::tenant();
        $held = [
            'none' => [null, null],
            'another tenant\'s' => [Vectors::tenantLicence(Vectors::NOW, ['sub' => 'ten_' . str_repeat('c', 32)]), Vectors::document()],
            'another deployment\'s' => [Vectors::tenantLicence(Vectors::NOW, ['deployment_id' => 'dep_' . str_repeat('c', 32)]), Vectors::document()],
            'an issuer nobody listed' => [Vectors::tenantLicence(Vectors::NOW, ['iss' => 'https://evil.example']), Vectors::document()],
            'an issuer of other classes' => [Vectors::tenantLicence(Vectors::NOW, ['iss' => Vectors::ISSUER]), Vectors::document()],
            'an issuer that is a list' => [Vectors::tenantLicence(Vectors::NOW, ['iss' => [Vectors::PARTNER]]), Vectors::document()],
            'no key document' => [Vectors::tenantLicence(Vectors::NOW), null],
            'a key document another root signed' => [Vectors::tenantLicence(Vectors::NOW), Vectors::document('wrong_root')],
            'not a licence' => ['x.y.z', Vectors::document()],
        ];
        foreach ($held as $what => [$token, $document]) {
            $this->store->held = (new Held())->with($token, $document, [], Vectors::NOW, null);
            self::assertNull($this->renewal()->runIfDue(), $what);
            $said = $this->renewal()->runNow();
            self::assertSame(Renewal::NOT_ASKED, $said['outcome'], $what);
            self::assertStringContainsString('company that hosts this install', $said['message'], $what);
        }
        self::assertSame([], $this->asked);
    }

    public function testATenantRenewsFromThePartnerThatIssuedItsLicence(): void
    {
        $this->identity = Vectors::tenant();
        $this->hold($held = Vectors::tenantLicence(Vectors::NOW));
        for ($hour = 0; $hour < 16 * 24; $hour++) {
            $this->clock += 3600;
            $this->answer = $this->issued(null, null);
            $this->renewal()->runIfDue();
        }
        self::assertSame(['documents ' . Vectors::PARTNER], array_values(array_unique($this->asked)));
        self::assertContains(count($this->asked), [16, 17], 'at once, then at its own time each day');

        $this->asked = [];
        $this->clock = Vectors::NOW + 18 * Vectors::DAY;
        $this->answer = $this->issued($next = Vectors::tenantLicence($this->clock), $this->clock + 17 * Vectors::DAY);
        self::assertSame(Renewal::RENEWED, $this->renewal()->runIfDue()['outcome'] ?? null);
        self::assertSame(['renew ' . Vectors::PARTNER . ' ' . $held], $this->asked);
        self::assertSame($next, $this->store->held->entitlement);
        self::assertSame(Standing::Licensed, $this->state()->standing);

        $this->asked = [];
        $this->renewal()->runNow();
        self::assertSame(['renew ' . Vectors::PARTNER . ' ' . $next], $this->asked, 'an administrator asks for a licence at any time');
    }

    /** The partner's key was replaced: its old licence is refused, and still says whom to ask. */
    public function testATenantWhoseLicenceNoLongerCountsStillAsks(): void
    {
        $moved = Vectors::tenant('moved.example.net');
        foreach (['a dropped key' => ['licence_2', Vectors::tenant()], 'another domain' => ['partner_1', $moved]] as $what => [$key, $identity]) {
            $this->identity = $identity;
            $this->store->held = (new Held())->with($held = Vectors::tenantLicence(Vectors::NOW, [], $key), Vectors::document(), [], Vectors::NOW, null);
            self::assertFalse($this->state()->admits(), $what);
            $this->asked = [];
            $this->renewal()->runNow();
            self::assertSame(['renew ' . Vectors::PARTNER . ' ' . $held], $this->asked, $what);
        }
    }

    /** @dataProvider answersThatChangeNothing */
    public function testATenantsLicenceOutlivesABadAnswer(int $status, string $body, string $outcome): void
    {
        $this->identity = Vectors::tenant();
        $this->hold(Vectors::tenantLicence(Vectors::NOW));
        $before = $this->store->held;
        $this->answer = [$status, $body];
        foreach ([20 => Standing::Licensed, 40 => Standing::Grace, 66 => Standing::Expired] as $day => $standing) {
            $this->clock = Vectors::NOW + $day * Vectors::DAY;
            self::assertSame($outcome, $this->renewal()->runNow()['outcome']);
            self::assertSame($before->entitlement, $this->store->held->entitlement);
            self::assertSame($before->revocations, $this->store->held->revocations);
            self::assertSame($standing, $this->state()->standing, "day $day");
            self::assertStringContainsString(' partners.example.test ', LicenceView::of($this->state())['what_to_do'], "day $day");
        }
    }

    /** A refusal alone ends nothing; the signed list that is read with it does. */
    public function testARefusalReadsTheWithdrawnList(): void
    {
        $installs = [
            [Vectors::identity(), Vectors::licence(Vectors::NOW), 'licence_1', 'documents'],
            [Vectors::tenant(), Vectors::tenantLicence(Vectors::NOW), 'partner_1', 'documents ' . Vectors::PARTNER],
        ];
        foreach ($installs as [$this->identity, $held, $key, $documents]) {
            $this->store = new MemoryStore();
            $this->clock = Vectors::NOW;
            $this->hold($held);
            $this->clock += 20 * Vectors::DAY;
            $this->answer = [404, '{"code":403,"msg":"This licence was ended"}'];
            $this->asked = [];
            $this->documents = $this->issued(null, null, Vectors::revocationsAt($this->clock, [Vectors::claims($held)['jti']], 'unlisted'));
            self::assertSame(Renewal::REFUSED, $this->renewal()->runNow()['outcome']);
            self::assertSame($documents, $this->asked[1]);
            self::assertTrue($this->state()->admits(), 'a list its issuer did not sign');

            $this->documents = $this->issued(null, null, Vectors::revocationsAt($this->clock, [Vectors::claims($held)['jti']], $key));
            $said = $this->renewal()->runNow();
            self::assertSame(Renewal::REFUSED, $said['outcome']);
            self::assertStringContainsString('This licence was ended', $said['message']);
            self::assertSame(Standing::Revoked, $this->state()->standing);
        }
    }

    public function testATenantsLicenceIsNotRepeatedOrLogged(): void
    {
        $this->identity = Vectors::tenant();
        $this->hold($held = Vectors::tenantLicence(Vectors::NOW));
        $this->answer = [404, (string) json_encode(['code' => 404, 'msg' => 'Not issued here: ' . $held . ' (ask again)'])];
        $said = $this->renewal()->runNow()['message'];
        self::assertStringContainsString('partners.example.test has no licence for this install: Not issued here: [licence] (ask again)', $said);
        foreach (explode('.', $held) as $part) {
            self::assertStringNotContainsString($part, $said . file_get_contents($this->log));
        }
    }

    public function testTheKeyAndTheLicenceAreNotLogged(): void
    {
        $this->answer = [404, (string) json_encode(['code' => 404, 'msg' => 'No key ' . self::KEY . "\n here"])];
        $said = $this->renewal()->runIfDue();
        self::assertStringNotContainsString(self::KEY, (string) json_encode($said) . json_encode($this->store->held));

        $token = Vectors::licence(Vectors::NOW, ['sub' => 'ins_' . str_repeat('c', 32)]);
        $this->answer = $this->issued($token, Vectors::NOW + 9);
        $this->renewal()->runNow();
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('the licence was not renewed', $log);
        self::assertStringNotContainsString(self::KEY, $log);
        foreach (explode('.', $token) as $part) {
            self::assertStringNotContainsString($part, $log);
        }
    }

    /** With no root key the release behaves as the one before it: nothing read, nothing asked, nothing taken. */
    public function testWithNoRootKeyNothingIsReadAskedOrTaken(): void
    {
        $this->hold(Vectors::licence(Vectors::NOW));
        $this->store->reads = 0;
        $licence = new InstallLicence(
            $this->createStub(\mysqli::class),
            $this->store,
            [],
            fn (): Identity => self::fail('the identity was read'),
            fn (): int => $this->clock
        );
        $state = $licence->state();
        self::assertSame(Standing::Unavailable, $state->standing);
        self::assertFalse($state->admits());
        self::assertNull($state->settledUntil());
        self::assertNull($licence->renewal($this->portal())->runIfDue());
        self::assertSame(0, $this->store->reads);
        self::assertSame([], $this->asked);
        self::assertTrue(Taking::of(new Held(), new Bundle(Vectors::licence(Vectors::NOW), Vectors::document(), null), [], $this->identity, $this->clock)->refused());
    }

    public function testAStoreThatFailsIsUnreadableAndDecidesNothing(): void
    {
        $this->store->fails = new \RuntimeException('gone away');
        $state = $this->state();
        self::assertSame(Standing::Unreadable, $state->standing);
        self::assertFalse($state->admits());
        self::assertNull($state->settledUntil());
    }

    public function testTheLatestTimeSeenMovesOnDaily(): void
    {
        $this->hold(Vectors::licence(Vectors::NOW));
        $this->clock += 3600;
        $this->state();
        self::assertSame(0, $this->store->saws);
        $this->clock += Vectors::DAY;
        $this->state();
        $this->state();
        self::assertSame(1, $this->store->saws);
        self::assertSame($this->clock, $this->store->held->lastSeen);
    }

    public function testTheTestOriginIsLoopbackOnly(): void
    {
        foreach (['https://evil.example', 'http://127.0.0.1', 'https://127.0.0.1@evil.example', 'https://127.0.0.1.evil.example', "https://127.0.0.1\n"] as $origin) {
            try {
                CurlLicencePortal::options('/x', $origin);
                self::fail("$origin was taken");
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString('only an https:// origin', $e->getMessage());
            }
        }
        $options = CurlLicencePortal::options('/x', 'https://127.0.0.1:8443');
        self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
    }

    /** A partner's service is called as my.tracking202.com is: pinned, over TLS, on port 443, and never at a private address. */
    public function testAPartnersServiceIsNeverCalledAtAPrivateAddress(): void
    {
        foreach (['https://127.0.0.1', 'https://10.1.2.3', 'https://169.254.169.254', 'https://[::1]', 'https://192.168.0.4', 'https://93.184.216.34:8443'] as $origin) {
            try {
                CurlLicencePortal::options('/x', origin: $origin);
                self::fail("$origin was taken");
            } catch (WebhookRefused) {
            }
            $said = (new CurlLicencePortal())->renew($origin, 'a.b.c');
            self::assertSame(PortalAnswer::NO_ANSWER, $said->kind);
            self::assertStringContainsString(substr($origin, 8) . ' was not asked: ', $said->message);
        }
        $options = CurlLicencePortal::options('/entitlements/v1/renew', origin: 'https://93.184.216.34');
        self::assertSame('https://93.184.216.34/entitlements/v1/renew', $options[CURLOPT_URL]);
        self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
    }

    /** @return array{int, string} */
    private function issued(?string $licence, ?int $renewAfter, ?string $revocations = null): array
    {
        return [200, (string) json_encode(['code' => 200, 'msg' => 'Issued', 'key_document' => Vectors::document(), 'revocations' => $revocations]
            + ($licence === null ? [] : ['entitlement' => $licence, 'renew_after' => $renewAfter]))];
    }

    private function hold(string $licence): void
    {
        $taken = $this->licence()->take(new Bundle($licence, Vectors::document(), null));
        self::assertSame(Taken::INSTALLED, $taken->outcome, $taken->message);
    }

    private function state(): LicenceState
    {
        return $this->licence()->state();
    }

    private function licence(): InstallLicence
    {
        return new InstallLicence(
            $this->createStub(\mysqli::class),
            $this->store,
            Vectors::roots(),
            fn (): Identity => $this->identity,
            fn (): int => $this->clock
        );
    }

    private function renewal(): Renewal
    {
        return new Renewal(
            $this->store,
            $this->portal(),
            $this->state(...),
            fn (): string => $this->key,
            $this->licence()->take(...),
            '1.9.83',
            fn (): int => $this->clock
        );
    }

    private function portal(): LicencePortal
    {
        return new class ($this->asked, $this->reissues, $this->answer, $this->documents ?? $this->answer) implements LicencePortal {
            /**
             * @param list<string> $asked
             * @param list<bool> $reissues
             * @param array{int, string} $answer
             * @param array{int, string} $documents
             */
            public function __construct(private array &$asked, private array &$reissues, private readonly array $answer, private readonly array $documents)
            {
            }

            #[\Override]
            public function issue(string $key, string $installId, string $trackingDomain, string $version, bool $reissue = false): PortalAnswer
            {
                $this->asked[] = 'issue';
                $this->reissues[] = $reissue;

                return PortalAnswer::toIssue(...$this->answer);
            }

            #[\Override]
            public function renew(string $issuer, string $entitlement): PortalAnswer
            {
                $this->asked[] = "renew $issuer $entitlement";

                return PortalAnswer::toIssue($this->answer[0], $this->answer[1], $issuer);
            }

            #[\Override]
            public function documents(?string $issuer = null): PortalAnswer
            {
                $this->asked[] = trim("documents $issuer");

                return PortalAnswer::toDocuments($this->documents[0], $this->documents[1], $issuer);
            }
        };
    }
}
