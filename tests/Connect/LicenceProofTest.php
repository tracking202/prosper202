<?php

declare(strict_types=1);

namespace Tests\Connect;

use Api\V3\Support\LicenceProof;
use PHPUnit\Framework\TestCase;

/** The string LicenceProof signs. my.tracking202.com's tests hold the same vector. */
final class LicenceProofTest extends TestCase
{
    private const KEY = ' Test-ClickServer-Key-0123456789 ';

    /** @param array<string, mixed> $over */
    private static function sign(array $over = []): string
    {
        $f = $over + ['key' => self::KEY, 'challenge' => str_repeat('c', 64), 'install' => 'https://track.example.com/p202/',
            'user' => 7, 'access' => 'propose', 'connection' => str_repeat('d', 64), 'expires' => 1800000000];

        return LicenceProof::sign($f['key'], $f['challenge'], $f['install'], $f['user'], $f['access'], $f['connection'], $f['expires']);
    }

    public function testTheVectorComputedOutsidePhp(): void
    {
        self::assertSame('e29ee0b3e1f89ca8b6736738e47e779f0ba84a2422fcbc9896c688c352dcd640', self::sign());
        self::assertSame(self::sign(), self::sign(['key' => 'test-clickserver-key-0123456789']), 'the key as its hash folds it');
    }

    public function testEveryFieldChangesTheProof(): void
    {
        $changed = ['key' => 'another', 'challenge' => str_repeat('b', 64), 'install' => 'https://track.example.com/',
            'user' => 8, 'access' => 'write', 'connection' => str_repeat('e', 64), 'expires' => 1800000001];
        $seen = [self::sign()];
        foreach ($changed as $field => $value) {
            $seen[] = self::sign([$field => $value]);
        }
        self::assertSame($seen, array_values(array_unique($seen)));
    }

    public function testMovingCharactersBetweenFieldsChangesTheProof(): void
    {
        self::assertNotSame(
            self::sign(['challenge' => 'ab', 'install' => 'c']),
            self::sign(['challenge' => 'a', 'install' => 'bc'])
        );
        // One field holding the separator and the next field's length.
        self::assertNotSame(
            self::sign(['access' => "read\n1:x", 'connection' => 'y']),
            self::sign(['access' => 'read', 'connection' => "x\n1:y"])
        );
    }
}
