<?php

declare(strict_types=1);

namespace Tests\Apps\Apple;

use Api\V3\Apps\Apple\PostbackReceiver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Property;

/**
 * Two postbacks share a dedupe hash only when they are the same postback
 * (documentation/invariants/click.md, CLICK-07): a later one whose hash is
 * taken is dropped as its retry, so a shared hash between different
 * (protocol, network, id, sequence, win, body) loses a genuine postback.
 *
 * Every field over texts of up to two characters from the serialization's
 * own delimiters, a digit (the length prefixes are digits) and the dash that
 * stands for "no sequence", crossed with every shape of the other fields.
 */
final class DedupeHashIsInjectiveTest extends TestCase
{
    private const ALPHABET = [':', '|', '1', '-'];

    public function testDifferentPostbacksNeverShareAHash(): void
    {
        $texts = [''];
        foreach (self::ALPHABET as $a) {
            $texts[] = $a;
            foreach (self::ALPHABET as $b) {
                $texts[] = $a . $b;
            }
        }
        /** @var array<string, true> $seen */
        $seen = [];
        $checked = Property::exhaust(
            'dedupeHash() is different for every different postback',
            (static function () use ($texts): iterable {
                foreach ($texts as $protocol) {
                    foreach ($texts as $network) {
                        foreach ($texts as $id) {
                            foreach ([null, 0, 1, -1, 11] as $sequence) {
                                foreach ([null, true, false] as $won) {
                                    foreach (['', '|'] as $body) {
                                        yield [$protocol, $network, $id, $sequence, $won, $body];
                                    }
                                }
                            }
                        }
                    }
                }
            })(),
            static function (array $postback) use (&$seen): void {
                $hash = PostbackReceiver::dedupeHash(...$postback);
                self::assertArrayNotHasKey($hash, $seen);
                $seen[$hash] = true;
            }
        );

        self::assertSame(21 ** 3 * 5 * 3 * 2, $checked);
    }
}
