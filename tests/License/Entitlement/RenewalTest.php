<?php

declare(strict_types=1);

namespace Tests\License\Entitlement;

use PHPUnit\Framework\TestCase;
use Prosper202\License\Entitlement\Bundle;
use Prosper202\License\Entitlement\CurlLicencePortal;
use Prosper202\License\Entitlement\Held;
use Prosper202\License\Entitlement\Identity;
use Prosper202\License\Entitlement\LicencePortal;
use Prosper202\License\Entitlement\LicenceState;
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
    /** @var array{int, string} */
    private array $answer = [500, ''];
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
        self::assertSame(['issue'], $this->asked);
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

    public function testARefusalWaitsADay(): void
    {
        $this->answer = [404, '{"code":404,"msg":"Key not found"}'];
        for ($hour = 0; $hour < 48; $hour++) {
            $this->renewal()->runIfDue();
            $this->clock += 3600;
        }
        self::assertCount(2, $this->asked);
        $this->store->askSoon();
        $this->renewal()->runIfDue();
        self::assertCount(3, $this->asked, 'a key saved since is asked about at once');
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
        self::assertSame(['issue' => 1, 'documents' => 16], array_count_values($this->asked));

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
        $this->clock += Vectors::DAY;
        $this->answer = $this->issued(Vectors::licence($this->clock), $this->clock + 17 * Vectors::DAY);
        $this->renewal()->runIfDue();
        self::assertSame(['issue', 'issue'], $this->asked);
        self::assertTrue($this->state()->isPro());
    }

    public function testAWithdrawnLicenceIsAskedAboutWithinTheHour(): void
    {
        $this->answer = $this->issued(Vectors::entitlement('pro install')['token'], Vectors::NOW + 17 * Vectors::DAY);
        $this->renewal()->runIfDue();
        $this->clock += Vectors::DAY;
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

    public function testATenantReadsOnlyTheDocuments(): void
    {
        $vector = Vectors::entitlement('partner tenant with 30 days of grace');
        $claims = Vectors::claims($vector['token']);
        $this->identity = new Identity($claims['sub'], $claims['deployment_id'], $claims['tracking_domain']);
        self::assertNull($this->renewal()->runIfDue());
        $this->hold($vector['token']);
        $this->answer = $this->issued(null, null);
        $this->renewal()->runIfDue();
        self::assertSame(['documents'], $this->asked);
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
        self::assertNull($licence->renewal('1.9.83', $this->portal())->runIfDue());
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
        return new class ($this->asked, $this->answer) implements LicencePortal {
            /**
             * @param list<string> $asked
             * @param array{int, string} $answer
             */
            public function __construct(private array &$asked, private readonly array $answer)
            {
            }

            #[\Override]
            public function issue(string $key, string $installId, string $trackingDomain, string $version): PortalAnswer
            {
                $this->asked[] = 'issue';

                return PortalAnswer::toIssue(...$this->answer);
            }

            #[\Override]
            public function documents(): PortalAnswer
            {
                $this->asked[] = 'documents';

                return PortalAnswer::toDocuments(...$this->answer);
            }
        };
    }
}
