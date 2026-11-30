<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;
use Prosper202\Security\SealedSecret;
use Tests\Support\Property;

/**
 * The sealing scheme opens what it sealed and nothing else
 * (documentation/invariants/auth.md, AUTH-16).
 *
 * For one sealed value, every single-bit change of the envelope (nonce, tag
 * and ciphertext), every single-bit change of the key, every truncation and
 * a changed associated data are each tried: none opens. That is every member
 * of those sets for this value, not a proof of AES-GCM.
 */
final class SealedSecretEveryBitTest extends TestCase
{
    private const PLAINTEXT = 'the secret, 28 bytes of it..';
    private const AAD = 'destination:7';

    private static function opens(string $sealed, string $key, string $aad): ?string
    {
        try {
            return SealedSecret::open($sealed, $key, $aad, 'not a sealed value', 'does not open');
        } catch (\RuntimeException $e) {
            self::assertContains($e->getMessage(), ['not a sealed value', 'does not open']);

            return null;
        }
    }

    public function testEveryPlaintextLengthOpensAsItWasSealed(): void
    {
        $key = random_bytes(32);
        $count = Property::exhaust(
            'open(seal(p)) = p',
            (static function (): iterable {
                for ($length = 0; $length <= 300; $length++) {
                    yield $length === 0 ? '' : random_bytes($length);
                }
            })(),
            static function (string $plaintext) use ($key): void {
                $sealed = SealedSecret::seal($plaintext, $key, self::AAD, 'failed');
                self::assertSame($plaintext, self::opens($sealed, $key, self::AAD));
            }
        );
        self::assertSame(301, $count);
        // The empty secret's envelope is a nonce and a tag: still opened only under its key and associated data.
        $empty = SealedSecret::seal('', $key, self::AAD, 'failed');
        self::assertNull(self::opens($empty, random_bytes(32), self::AAD));
        self::assertNull(self::opens($empty, $key, 'destination:8'));
    }

    public function testNoSingleBitChangeOfTheEnvelopeOpens(): void
    {
        $key = random_bytes(32);
        $sealed = SealedSecret::seal(self::PLAINTEXT, $key, self::AAD, 'failed');
        $raw = (string) base64_decode(substr($sealed, 3), true);
        self::assertSame(12 + 16 + strlen(self::PLAINTEXT), strlen($raw));
        self::assertSame(self::PLAINTEXT, self::opens($sealed, $key, self::AAD));

        $count = Property::exhaust(
            'an envelope with one bit changed does not open',
            (static function () use ($raw): iterable {
                for ($bit = 0; $bit < strlen($raw) * 8; $bit++) {
                    yield $bit;
                }
            })(),
            static function (int $bit) use ($raw, $key): void {
                $changed = $raw;
                $changed[intdiv($bit, 8)] = chr(ord($changed[intdiv($bit, 8)]) ^ (1 << ($bit % 8)));
                self::assertNull(self::opens('v1.' . base64_encode($changed), $key, self::AAD), "bit $bit");
            }
        );
        self::assertSame(strlen($raw) * 8, $count);
    }

    public function testNoSingleBitChangeOfTheKeyOpens(): void
    {
        $key = random_bytes(32);
        $sealed = SealedSecret::seal(self::PLAINTEXT, $key, self::AAD, 'failed');
        $count = Property::exhaust(
            'a key with one bit changed does not open',
            range(0, 255),
            static function (int $bit) use ($sealed, $key): void {
                $other = $key;
                $other[intdiv($bit, 8)] = chr(ord($other[intdiv($bit, 8)]) ^ (1 << ($bit % 8)));
                self::assertNull(self::opens($sealed, $other, self::AAD), "bit $bit");
            }
        );
        self::assertSame(256, $count);
    }

    public function testNoTruncationAndNoOtherAssociatedDataOpens(): void
    {
        $key = random_bytes(32);
        $sealed = SealedSecret::seal(self::PLAINTEXT, $key, self::AAD, 'failed');
        $raw = (string) base64_decode(substr($sealed, 3), true);
        for ($length = 0; $length < strlen($raw); $length++) {
            self::assertNull(self::opens('v1.' . base64_encode(substr($raw, 0, $length)), $key, self::AAD), "cut to $length");
        }
        foreach (['', 'destination:8', 'destination:70', self::AAD . "\0", strtoupper(self::AAD)] as $aad) {
            self::assertNull(self::opens($sealed, $key, $aad), var_export($aad, true));
        }
        // The same bytes under another version mark, or none.
        self::assertNull(self::opens('v2.' . substr($sealed, 3), $key, self::AAD));
        self::assertNull(self::opens(substr($sealed, 3), $key, self::AAD));
    }
}
