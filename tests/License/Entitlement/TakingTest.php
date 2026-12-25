<?php

declare(strict_types=1);

namespace Tests\License\Entitlement;

use PHPUnit\Framework\TestCase;
use Prosper202\License\Entitlement\Bundle;
use Prosper202\License\Entitlement\Held;
use Prosper202\License\Entitlement\Identity;
use Prosper202\License\Entitlement\LicenceState;
use Prosper202\License\Entitlement\Standing;
use Prosper202\License\Entitlement\Taken;
use Prosper202\License\Entitlement\Taking;

/** What replaces what, when documents are taken; and what the clock can and cannot change. */
final class TakingTest extends TestCase
{
    private const int NOW = Vectors::NOW;
    private const int DAY = Vectors::DAY;

    public function testAFirstLicenceIsInstalled(): void
    {
        $taken = $this->take(new Held(), Vectors::licence(self::NOW));
        self::assertSame(Taken::INSTALLED, $taken->outcome);
        self::assertSame(Standing::Licensed, $this->state($taken->held)->standing);
        self::assertSame(self::NOW, $taken->held->lastSeen);
    }

    public function testOnlyANewerLicenceReplacesOneOfThisInstalls(): void
    {
        $held = $this->take(new Held(), $second = Vectors::licence(self::NOW + 10))->held;

        $replayed = $this->take($held, Vectors::licence(self::NOW));
        self::assertTrue($replayed->refused());
        self::assertStringContainsString('newer licence is already installed', $replayed->message);
        self::assertSame($second, $replayed->held->entitlement);

        self::assertTrue($this->take($held, Vectors::licence(self::NOW + 10, ['jti' => 'ent_' . str_repeat('b', 32)]))->refused(), 'same second, another licence');
        self::assertSame(Taken::SAME, $this->take($held, $second)->outcome);

        $renewed = $this->take($held, $third = Vectors::licence(self::NOW + 20));
        self::assertSame(Taken::INSTALLED, $renewed->outcome);
        self::assertSame($third, $renewed->held->entitlement);
    }

    /** A newer issue time is not enough to end a licence that still works. */
    public function testANewerLicenceThatIsWorthNothingDoesNotReplaceOneThatWorks(): void
    {
        $clock = self::NOW + 3 * self::DAY;
        $held = $this->take(new Held(), Vectors::licence(self::NOW))->held;
        $short = Vectors::licence(self::NOW + 10, ['exp' => self::NOW + self::DAY, 'grace_until' => self::NOW + self::DAY]);
        $taken = $this->take($held, $short, clock: $clock);
        self::assertTrue($taken->refused());
        self::assertStringContainsString('still works, so it stays', $taken->message);
        self::assertSame($held->entitlement, $taken->held->entitlement);

        $withdrawn = Vectors::licence(self::NOW + 20);
        $list = Vectors::revocationsAt(self::NOW + 30, [Vectors::claims($withdrawn)['jti']]);
        $taken = $this->take($held, $withdrawn, null, $list, $clock);
        self::assertTrue($taken->refused());
        self::assertSame($held->entitlement, $taken->held->entitlement);
        self::assertSame([Vectors::ISSUER => $list], $taken->held->revocations, 'the list that came with it is kept');

        $ended = self::NOW + 40 * self::DAY;
        self::assertSame(Taken::INSTALLED, $this->take($held, $withdrawn, clock: $ended)->outcome, 'the held one ran out too');
    }

    /** An older licence cannot come back after the newer one ran out either. */
    public function testReplayIsRefusedAfterTheNewerOneRanOut(): void
    {
        $held = $this->take(new Held(), Vectors::licence(self::NOW + 10, ['exp' => self::NOW + self::DAY, 'grace_until' => self::NOW + self::DAY]))->held;
        $clock = self::NOW + 2 * self::DAY;
        self::assertSame(Standing::Expired, $this->state($held, $clock)->standing);
        self::assertTrue($this->take($held, Vectors::licence(self::NOW), clock: $clock)->refused());
    }

    public function testALicenceForAnotherInstallOrDomainIsRefused(): void
    {
        foreach ([['sub' => 'ins_' . str_repeat('c', 32)], ['tracking_domain' => 'other.example.com']] as $other) {
            $taken = $this->take(new Held(), Vectors::licence(self::NOW, $other));
            self::assertTrue($taken->refused());
            self::assertStringContainsString('is for another install', $taken->message);
            self::assertNull($taken->held->entitlement);
        }
    }

    public function testAnInstallWithoutADomainIsToldToSaveOne(): void
    {
        $taken = $this->take(new Held(), Vectors::licence(self::NOW), identity: new Identity(Vectors::identity()->subject, null, '', Identity::NO_DOMAIN));
        self::assertTrue($taken->refused());
        self::assertSame(Identity::NO_DOMAIN, $taken->message);
    }

    /** The domain was changed and a licence for the new one came: the held one's issue time does not matter. */
    public function testALicenceForThisInstallReplacesOneThatIsNoLongerItsOwn(): void
    {
        $held = $this->take(new Held(), Vectors::licence(self::NOW + 10))->held;
        $moved = Vectors::identity('new.example.com');
        self::assertSame(Standing::NotThisInstall, $this->state($held, identity: $moved)->standing);

        $taken = $this->take($held, Vectors::licence(self::NOW, ['tracking_domain' => 'new.example.com']), identity: $moved);
        self::assertSame(Taken::INSTALLED, $taken->outcome);
        self::assertSame(Standing::Licensed, $this->state($taken->held, identity: $moved)->standing);
        self::assertTrue($this->take($held, Vectors::licence(self::NOW - 60 * self::DAY, ['tracking_domain' => 'new.example.com']), identity: $moved)->refused(), 'one that has run out does not');
    }

    public function testARotationKeepsTheOldLicenceAndTakesTheNew(): void
    {
        $old = Vectors::entitlement("a retired key's token is good until it runs out");
        $held = $this->take(new Held(), $old['token'], Vectors::document('current'))->held;
        $rotated = $this->take($held, null, Vectors::document('after_rotation'));
        self::assertSame(Taken::DOCUMENTS, $rotated->outcome);
        self::assertTrue($this->state($rotated->held)->admits());

        $new = Vectors::entitlement("a new key's token");
        $iat = Vectors::claims($new['token'])['iat'];
        self::assertSame(Taken::INSTALLED, $this->take($rotated->held, $new['token'], clock: $iat)->outcome);

        $back = $this->take($rotated->held, null, Vectors::document('current'));
        self::assertSame(Vectors::document('after_rotation'), $back->held->keyDocument, 'an older key document is not taken');
    }

    /** A dropped key: its licence is refused, and a good one of any issue time comes in. */
    public function testACompromiseDropsTheKeysLicencesAndLists(): void
    {
        $forged = Vectors::licence(self::NOW + 9 * self::DAY);
        $held = $this->take(new Held(), $forged, clock: self::NOW + 9 * self::DAY)->held;
        $held = $this->take($held, null, null, Vectors::revocationsAt(self::NOW + 900 * self::DAY, []))->held;

        $after = $this->take($held, null, Vectors::document('after_compromise'))->held;
        self::assertSame(Standing::Refused, $this->state($after)->standing);

        $issued = Vectors::claims(Vectors::document('after_compromise'))['iat'] + 60;
        $good = Vectors::licence($issued, [], 'licence_2');
        $list = Vectors::revocationsAt($issued, ['ent_' . str_repeat('9', 32)], 'licence_2');
        $taken = $this->take($after, $good, null, $list, $issued);
        self::assertSame(Taken::INSTALLED, $taken->outcome, $taken->message);
        self::assertSame($list, $taken->held->revocations[Vectors::ISSUER], 'the dropped key\'s far-future list does not keep it out');
        self::assertTrue($this->state($taken->held, $issued)->admits());
    }

    public function testAKeyDocumentAnotherRootSignedIsPassedOver(): void
    {
        $none = $this->take(new Held(), Vectors::licence(self::NOW), Vectors::document('wrong_root'));
        self::assertTrue($none->refused());
        self::assertEquals(new Held(), $none->held);

        $held = $this->take(new Held(), Vectors::licence(self::NOW))->held;
        $renewed = $this->take($held, Vectors::licence(self::NOW + 5), Vectors::document('wrong_root'));
        self::assertSame(Taken::INSTALLED, $renewed->outcome);
        self::assertSame(Vectors::document(), $renewed->held->keyDocument);
    }

    /** A licence and a list signed by a key only the refused document lists are refused with it. */
    public function testNothingThatDependsOnARefusedKeyDocumentIsTaken(): void
    {
        $held = $this->take(new Held(), Vectors::licence(self::NOW))->held;
        $forged = Vectors::sign('p202-key-document+jws', Vectors::claims(Vectors::document('after_rotation')), 'other_root');
        $taken = $this->take(
            $held,
            Vectors::licence(self::NOW + 5, [], 'licence_2'),
            $forged,
            Vectors::revocationsAt(self::NOW + 5, [Vectors::claims((string) $held->entitlement)['jti']], 'licence_2')
        );
        self::assertTrue($taken->refused());
        self::assertStringContainsString('key document was refused too', $taken->message);
        self::assertEquals($held, $taken->held);
        self::assertTrue($this->state($taken->held)->admits());
    }

    public function testAWithdrawnLicenceIsRevokedAndNotReplacedByAnOlderList(): void
    {
        $pro = Vectors::entitlement('pro install')['token'];
        $held = $this->take(new Held(), $pro, null, Vectors::revocations('list'), self::NOW)->held;
        self::assertNull($held->entitlement, 'a withdrawn licence is not installed as a first one');

        $held = $this->take(new Held(), $pro)->held;
        $held = $this->take($held, null, null, Vectors::revocations('list'))->held;
        self::assertSame(Standing::Revoked, $this->state($held)->standing);
        $held = $this->take($held, null, null, Vectors::revocations('empty'))->held;
        self::assertSame(Standing::Revoked, $this->state($held)->standing, 'the older, empty list does not undo it');
        $broken = $this->take($held, null, null, 'x.y.z');
        self::assertTrue($broken->refused());
        self::assertStringContainsString('list of withdrawn licences was refused', $broken->message);
        self::assertEquals($held, $broken->held, 'nor does a broken one');
        self::assertSame(Taken::INSTALLED, $this->take($held, Vectors::licence(self::NOW + 1))->outcome);
    }

    /** A refused licence still leaves the newer key document and list behind. */
    public function testDocumentsAreKeptThoughTheLicenceIsRefused(): void
    {
        $taken = $this->take(new Held(), 'not.a.licence', null, Vectors::revocations('list'));
        self::assertTrue($taken->refused());
        self::assertSame(Vectors::document(), $taken->held->keyDocument);
        self::assertArrayHasKey(Vectors::ISSUER, $taken->held->revocations);
        self::assertNull($taken->held->entitlement);
    }

    public function testAClockSetBackDoesNotExtendALicence(): void
    {
        $held = $this->take(new Held(), Vectors::licence(self::NOW))->held;
        $end = self::NOW + 35 * self::DAY;
        $seen = $held->with($held->entitlement, $held->keyDocument, [], $end, null);
        self::assertSame(Standing::Expired, $this->state($seen, self::NOW + self::DAY)->standing);
        self::assertSame(Standing::Licensed, $this->state($held, self::NOW - 900 * self::DAY)->standing, 'a clock behind the issue time reads as it');
        self::assertSame(self::NOW, $this->state($held, 5)->now);

        // A clock that ran ahead and was put right: the next licence says the time.
        $renewed = $this->take($seen, Vectors::licence(self::NOW + self::DAY), clock: self::NOW + self::DAY)->held;
        self::assertSame(Standing::Licensed, $this->state($renewed, self::NOW + self::DAY)->standing);
    }

    public function testOnlyThePaidClassIsPro(): void
    {
        $classes = ['clickserver' => [false, true], 'clickserver_pro' => [true, true]];
        foreach ($classes as $class => [$pro, $admits]) {
            $state = $this->state($this->take(new Held(), Vectors::licence(self::NOW, ['license_class' => $class]))->held);
            self::assertSame([$pro, $admits], [$state->isPro(), $state->admits()], $class);
        }
        $vector = Vectors::entitlement('partner tenant with 30 days of grace');
        $claims = Vectors::claims($vector['token']);
        foreach (['customer', 'agency'] as $class) {
            $token = Vectors::sign('p202-entitlement+jws', ['license_class' => $class] + $claims, 'partner_1');
            $state = LicenceState::of(
                new Held($token, Vectors::document()),
                Vectors::roots(),
                new Identity($claims['sub'], $claims['deployment_id'], $claims['tracking_domain']),
                $claims['iat']
            );
            self::assertSame([false, true], [$state->isPro(), $state->admits()], $class . ' ' . $state->problem);
        }
    }

    public function testWhatTheHeldLicenceSettled(): void
    {
        $held = $this->take(new Held(), Vectors::entitlement('pro install')['token'])->held;
        $end = self::NOW + 35 * self::DAY;
        self::assertNull($this->state($held)->settledUntil());
        self::assertSame($end, $this->state($held, $end)->settledUntil());
        $revoked = $this->take($held, null, null, Vectors::revocations('list'))->held;
        self::assertSame(Vectors::claims(Vectors::revocations('list'))['iat'], $this->state($revoked)->settledUntil());
        self::assertNull($this->state($held, identity: Vectors::identity('other.example.com'))->settledUntil());
    }

    public function testTheLicenceFile(): void
    {
        $file = ['p202_licence' => 1, 'entitlement' => 'a', 'key_document' => 'b', 'revocations' => null];
        $bundle = Bundle::fromText("\u{FEFF} " . json_encode($file) . "\n");
        self::assertSame(['a', 'b', null], [$bundle->entitlement, $bundle->keyDocument, $bundle->revocations]);

        $secret = 'eyJhbGciOiJFZERTQSJ9.SECRET.SIGNATURE';
        foreach (
            [
            '' => 'Paste the licence file first',
            $secret => 'is not a licence file',
            '[]' => 'is not a licence file',
            json_encode(['entitlement' => [$secret]] + $file) => 'entitlement must be',
            json_encode(['p202_licence' => 2, 'entitlement' => $secret] + $file) => 'p202_licence must be 1',
            json_encode($file + ['extra' => $secret]) => 'extra is not a field',
            json_encode(array_diff_key($file, ['revocations' => 1])) => 'revocations must be',
            str_repeat('x', Bundle::MAX_FILE_BYTES + 1) => 'too long',
            ] as $text => $why
        ) {
            try {
                Bundle::fromText((string) $text);
                self::fail("taken: $why");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($why, $e->getMessage());
                self::assertStringNotContainsString('SECRET', $e->getMessage());
            }
        }
    }

    public function testTheDomainIsTheStoredHostAlone(): void
    {
        foreach (
            [
            'Track.Example.com' => 'track.example.com',
            'https://track.example.com:8443/tracking202/' => 'track.example.com',
            'track.example.com.' => 'track.example.com',
            ] as $stored => $host
        ) {
            self::assertSame([$host, null], Identity::domain($stored), $stored);
        }
        foreach (['' => Identity::NO_DOMAIN, 'localhost' => Identity::NOT_A_DOMAIN, '10.0.0.4' => Identity::NOT_A_DOMAIN, '[::1]:80' => Identity::NOT_A_DOMAIN] as $stored => $why) {
            self::assertSame(['', $why], Identity::domain((string) $stored), (string) $stored);
        }
    }

    public function testATenantsIdsGoTogether(): void
    {
        $ten = 'ten_' . str_repeat('a', 32);
        $dep = 'dep_' . str_repeat('b', 32);
        self::assertSame([null, null], Identity::tenant('', ''));
        self::assertSame([$ten, $dep], Identity::tenant($ten, $dep));
        foreach ([[$ten, ''], ['', $dep], [$dep, $ten], ['ten_A', $dep]] as [$tenant, $deployment]) {
            try {
                Identity::tenant($tenant, $deployment);
                self::fail("$tenant / $deployment was taken");
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString('go together', $e->getMessage());
            }
        }
    }

    private function take(
        Held $held,
        ?string $licence,
        ?string $document = null,
        ?string $revocations = null,
        int $clock = self::NOW,
        ?Identity $identity = null,
    ): Taken {
        $bundle = new Bundle($licence, $document ?? ($held->keyDocument === null ? Vectors::document() : null), $revocations);

        return Taking::of($held, $bundle, Vectors::roots(), $identity ?? Vectors::identity(), $clock);
    }

    private function state(Held $held, int $clock = self::NOW, ?Identity $identity = null): LicenceState
    {
        return LicenceState::of($held, Vectors::roots(), $identity ?? Vectors::identity(), $clock);
    }
}
