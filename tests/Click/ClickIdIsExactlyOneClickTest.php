<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Click\ClickRef;
use Prosper202\Click\PublicId;
use Prosper202\Click\PurLinkSubid;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * A click id read from text names exactly the click the text spells, or none
 * (documentation/invariants/click.md, CLICK-01 and CLICK-02): what parse()
 * answers prints back as what it was given, so no two texts name one click
 * and no text names a click it does not spell.
 */
final class ClickIdIsExactlyOneClickTest extends TestCase
{
    /** Every character a cast, is_numeric() or a regex's `$` reads leniently, and the digits around them. */
    private const ALPHABET = ['0', '1', '9', '.', 'e', ' ', '-', '+', "\n", 'x'];

    public function testEveryShortTextIsItsOwnClickOrNone(): void
    {
        $checked = Property::exhaust(
            'parse(s) is n exactly when s is n written in decimal with no sign, space or leading zero',
            self::texts(4),
            static function (string $text): void {
                $canonical = $text !== '' && strspn($text, '0123456789') === strlen($text) && $text[0] !== '0';
                $id = ClickId::parse($text);
                if (!$canonical) {
                    self::assertNull($id);
                    self::assertNull(PublicId::parse($text));

                    return;
                }
                self::assertIsInt($id);
                self::assertGreaterThan(0, $id);
                self::assertSame($text, (string) $id);
                self::assertSame($id, PublicId::parse($text));
                self::assertSame($id, ClickRef::parse($text)?->clickId);
            }
        );

        self::assertSame(1 + 10 + 100 + 1000 + 10000, $checked);
    }

    public function testTheLargestIdIsReadAndTheNextIsNoClick(): void
    {
        self::assertSame(PHP_INT_MAX, ClickId::parse('9223372036854775807'));
        foreach (['9223372036854775808', '9999999999999999999', '18446744073709551615', '10000000000000000000', '92233720368547758070'] as $past) {
            self::assertNull(ClickId::parse($past), $past);
        }
        foreach ([0, -1, PHP_INT_MIN, 1.0, '1.0', true, null, ['1'], '01', '1 ', "1\n", '+1', '0x1', '1e3'] as $not) {
            self::assertNull(ClickId::parse($not), var_export($not, true));
        }
        self::assertSame(1, ClickId::parse(1));
        self::assertSame(PHP_INT_MAX, ClickId::parse(PHP_INT_MAX));
    }

    public function testEveryIdReadsBackFromItsDecimal(): void
    {
        Property::forAll(
            'parse((string) n) is n for an id of any length',
            static function (Randomizer $r): int {
                $digits = $r->getInt(1, 19);

                return $r->getInt(1, $digits === 19 ? PHP_INT_MAX : 10 ** $digits - 1);
            },
            static function (int $id): void {
                self::assertSame($id, ClickId::parse((string) $id));
                self::assertNull(ClickId::parse('0' . $id));
                self::assertNull(ClickId::parse($id . '.0'));
                self::assertNull(ClickId::parse(' ' . $id));
            },
            500
        );
    }

    /** A signed SubID names the click and the offer its first two parts spell, and nothing else is one. */
    public function testASignedSubidNamesTheIdsItSpells(): void
    {
        $mac = str_repeat('a', 12);
        $checked = Property::exhaust(
            'PurLinkSubid::parse("a-b-mac") is (a, b) exactly when a and b are each one id',
            (static function (): iterable {
                $parts = iterator_to_array(self::texts(2), false);
                foreach ($parts as $click) {
                    foreach ($parts as $campaign) {
                        yield [$click, $campaign];
                    }
                }
            })(),
            static function (array $pair) use ($mac): void {
                [$click, $campaign] = $pair;
                $parsed = PurLinkSubid::parse($click . '-' . $campaign . '-' . $mac);
                $legacy = PurLinkSubid::legacy($click . '-' . $campaign);
                $ids = [ClickId::parse($click), PublicId::parse($campaign)];
                if ($ids[0] === null || $ids[1] === null) {
                    self::assertNull($parsed);
                    self::assertNull($legacy);

                    return;
                }
                self::assertSame(['click_id' => $ids[0], 'campaign_public_id' => $ids[1], 'mac' => $mac], $parsed);
                self::assertSame(['click_id' => $ids[0], 'campaign_public_id' => $ids[1]], $legacy);
            }
        );

        self::assertSame(111 * 111, $checked);
    }

    /** @return iterable<string> every text over ALPHABET up to $length characters */
    private static function texts(int $length): iterable
    {
        $level = [''];
        yield '';
        for ($n = 1; $n <= $length; $n++) {
            $next = [];
            foreach ($level as $prefix) {
                foreach (self::ALPHABET as $character) {
                    $next[] = $prefix . $character;
                    yield $prefix . $character;
                }
            }
            $level = $next;
        }
    }
}
