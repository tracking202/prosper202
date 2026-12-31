<?php

declare(strict_types=1);

namespace Tests\License\Entitlement;

use PHPUnit\Framework\TestCase;
use Prosper202\License\Entitlement\Entitlement;
use Prosper202\License\Entitlement\Held;
use Prosper202\License\Entitlement\Identity;
use Prosper202\License\Entitlement\Jws;
use Prosper202\License\Entitlement\KeyDocument;
use Prosper202\License\Entitlement\LicenceState;
use Prosper202\License\Entitlement\RootKeys;
use Prosper202\License\Entitlement\TokenRefused;

/** Every vector of the format, run through the code that reads licences. */
final class EntitlementVectorsTest extends TestCase
{
    /** The vectors the file is known to hold: a shorter file must not pass as a whole one. */
    private const array COUNTS = ['keys' => 6, 'key_documents' => 4, 'revocations' => 2, 'entitlements' => 24, 'standings' => 13];

    public function testTheFileIsTheWholeSet(): void
    {
        foreach (self::COUNTS as $part => $count) {
            self::assertCount($count, Vectors::all()[$part], $part);
        }
    }

    /** The hard stop: these keys' private halves are published. */
    public function testNoVectorKeyIsATrustedRoot(): void
    {
        $shipped = array_merge(RootKeys::SHIPPED, array_map(static fn (string $raw): string => Vectors::b64($raw), RootKeys::usable()));
        foreach (Vectors::all()['keys'] as $name => $key) {
            self::assertNotContains($key['x'], $shipped, "$name is a published test key and may never be shipped");
            self::assertArrayNotHasKey($key['kid'], RootKeys::usable(), $name);
        }
    }

    public function testThePlaceholderIsNoKey(): void
    {
        self::assertSame([], RootKeys::usable(['PLACEHOLDER: set the licence root public key', '', 'x']));
        self::assertCount(1, Vectors::roots());
    }

    public function testTheKeyIdsAndTheSubject(): void
    {
        foreach (Vectors::all()['keys'] as $name => $key) {
            self::assertSame($key['kid'], Jws::kid($key['x']), $name);
        }
        $install = Vectors::all()['install'];
        self::assertSame($install['sub'], Identity::installSubject($install['install_id_secret']));
    }

    public function testTheSigningInput(): void
    {
        $input = Vectors::all()['signing_input'];
        self::assertSame($input['signed_bytes'], Vectors::b64($input['header_json']) . '.' . Vectors::b64($input['payload_json']));
        self::assertStringStartsWith($input['signed_bytes'] . '.', Vectors::entitlement()['token']);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function entitlements(): iterable
    {
        foreach (Vectors::all()['entitlements'] as $vector) {
            yield $vector['name'] => [$vector];
        }
    }

    /**
     * @dataProvider entitlements
     * @param array<string, string> $vector
     */
    public function testEntitlement(array $vector): void
    {
        $refused = null;
        try {
            // A document no usable root signed refuses all it lists.
            $entitlement = Entitlement::open(
                $vector['token'],
                KeyDocument::open(Vectors::document($vector['document']), Vectors::roots())
            );
        } catch (TokenRefused $e) {
            $refused = $e;
        }
        if (isset($vector['refused'])) {
            self::assertNotNull($refused, $vector['name'] . ' is refused');
            self::assertSame($vector['refused'], $refused->reason);
            self::assertStringNotContainsString($vector['token'], $refused->getMessage());

            return;
        }
        self::assertNull($refused, (string) $refused?->getMessage());
        $claims = Vectors::claims($vector['token']);
        self::assertSame($claims['jti'], $entitlement->id);
        self::assertSame($claims['license_class'], $entitlement->class->value);
        self::assertSame($claims['exp'], $entitlement->expiresAt);
        self::assertSame($claims['grace_until'] ?? $claims['exp'], $entitlement->graceUntil);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function standings(): iterable
    {
        foreach (Vectors::all()['standings'] as $i => $vector) {
            yield $i . ': ' . $vector['of'] . ' is ' . $vector['is'] => [$vector];
        }
    }

    /**
     * @dataProvider standings
     * @param array<string, mixed> $vector
     */
    public function testStanding(array $vector): void
    {
        $token = Vectors::entitlement($vector['of']);
        $held = new Held(
            $token['token'],
            Vectors::document($token['document']),
            isset($vector['revocations']) ? [Vectors::ISSUER => Vectors::revocations($vector['revocations'])] : []
        );
        // The vectors name a deployment only inside the token.
        $identity = new Identity($vector['sub'], Vectors::claims($token['token'])['deployment_id'] ?? null, $vector['domain']);

        self::assertSame($vector['is'], LicenceState::of($held, Vectors::roots(), $identity, $vector['now'])->standing->value);
    }
}
